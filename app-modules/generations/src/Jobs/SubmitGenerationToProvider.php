<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use PromptEdit\Finance\Actions\Wallet\ReleaseHold;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\GenerationStateRecorder;
use PromptEdit\Generations\Support\ImageGenerationRequest;
use PromptEdit\Pixelforge\Contracts\ProvidesRetryAfterSeconds;
use PromptEdit\Pixelforge\Enums\ErrorCode;
use PromptEdit\Pixelforge\Exceptions\Configuration\NotConfigured;
use PromptEdit\Pixelforge\Exceptions\Generation\ContentBlocked;
use PromptEdit\Pixelforge\Exceptions\Generation\GenerationFailed;
use PromptEdit\Pixelforge\Exceptions\Generation\IdempotencyReused;
use PromptEdit\Pixelforge\Exceptions\Generation\TimedOutWaitingForGeneration;
use PromptEdit\Pixelforge\Exceptions\ProviderException;
use PromptEdit\Pixelforge\Exceptions\Transport\Overloaded;
use PromptEdit\Pixelforge\Exceptions\Transport\RateLimited;
use PromptEdit\Pixelforge\Exceptions\Validation\ValidationFailed;
use Throwable;

/**
 * Turns a held row into a generation the provider has actually accepted.
 *
 * This is the risky half of the lifecycle: the credits are already reserved, Pixelforge has not yet
 * answered, and the job runs again on its own whenever anything goes wrong. Three rules keep that from
 * becoming three bills for one picture. The SDK call happens behind an account-wide lock, because
 * Pixelforge throttles by key rather than by worker and a second concurrent submit is a second
 * charge. Every request carries the row's own idempotency key, so a retry after a lost response
 * replays the submission instead of repeating it. And a row that has already finished is never
 * submitted at all - a webhook may have settled it while this job sat in the queue.
 *
 * Retry advice comes from the provider when it has any to give: a `Retry-After` longer than the local
 * curve is honoured, a shorter one is raised to the curve, and neither parks a worker for more than a
 * minute. Anything permanent fails on the first attempt rather than holding credits for five.
 *
 * The one thing no attempt may do is declare a generation over that Pixelforge has accepted. A wait
 * that ran out, an answer this app cannot put a rule on, a worker that simply gave up - all three
 * leave the row in progress with its hold intact, because a refund the provider then contradicts is
 * worse than a row that keeps waiting, and a finished generation never transitions, so the truth could
 * not get back in.
 */
final class SubmitGenerationToProvider implements ShouldQueue
{
    use Queueable;

    /**
     * Pixelforge's create endpoint is throttled per key, not per worker, so concurrent submissions
     * from this account queue behind each other instead of bouncing off the provider as throttles.
     */
    private const string CREATE_LOCK = 'pixelforge:create';

    /**
     * One attempt's wall clock: the capped SDK wait plus room for the calls around it - the create,
     * the poll that trips over the deadline, the picture download - and still short enough that the
     * queue's own `retry_after` never hands this submission to a second worker while it is running.
     */
    public const int TIMEOUT_SECONDS = 75;

    /**
     * The lease has to outlive the call it guards: a lock that expired while the first worker was still
     * waiting on Pixelforge would let a second one ask for the same picture, which is the one mistake
     * this class exists not to make.
     */
    public const int LOCK_LEASE_SECONDS = self::TIMEOUT_SECONDS + 15;

    private const int CREATE_LOCK_WAIT_SECONDS = 30;

    /**
     * The ceiling on any wait this job will accept, from itself or from the provider. A `Retry-After`
     * of a day is the provider's answer about its quota, not ours about this user's credits: the row
     * stays held and the stale sync keeps asking, which is what lets a quota reset pick the generation
     * up instead of losing it.
     */
    private const int MAX_WAIT_SECONDS = 60;

    public int $tries = 5;

    public int $timeout = self::TIMEOUT_SECONDS;

    public function __construct(public Generation $generation) {}

    public function handle(ImageGenerationRequest $request, GenerationStateRecorder $recorder): void
    {
        if ($this->generation->isTerminal()) {
            return;
        }

        Cache::lock(self::CREATE_LOCK, self::LOCK_LEASE_SECONDS)->block(
            self::CREATE_LOCK_WAIT_SECONDS,
            function () use ($request, $recorder): void {
                try {
                    try {
                        $recorder->fromResponse($request->send($this->generation));
                    } catch (TimedOutWaitingForGeneration $stillRunning) {
                        // Local patience ran out, the generation did not. The provider is still working
                        // and will still post the picture, so the row keeps its hold and gains the one
                        // thing that makes it findable afterwards: the id Pixelforge gave it, which the
                        // webhook, the stale sync and this job's next attempt all look it up by.
                        $this->remember($stillRunning->providerGenerationId());

                        $this->release(self::waitSeconds(retryAfter: null, attempt: $this->attempts()));
                    } catch (IdempotencyReused $reused) {
                        $this->replayOrStop($recorder, $reused);
                    } catch (GenerationFailed $failure) {
                        // The provider ran the job and produced nothing. Re-reading it is not a second
                        // attempt at the prompt: it is how the failure's own numbers and timestamps reach
                        // the row, which the settle path needs in order to charge nothing.
                        $recorder->fromRow($failure->providerGenerationId());
                    }
                } catch (ProvidesRetryAfterSeconds $throttle) {
                    // Reached from the recovery reads as well as from the submission: a `Retry-After`
                    // on the way back is still the provider asking us to wait.
                    $this->release(self::waitSeconds(
                        retryAfter: $throttle->retryAfterSeconds(),
                        attempt: $this->attempts(),
                    ));
                } catch (ValidationFailed | ContentBlocked | NotConfigured | InvalidApiKeyException $refusal) {
                    $this->fail($refusal);
                } catch (ProviderException $unexplained) {
                    // The bucket for an answer this app has no rule for, which is usually the provider
                    // tripping over itself mid-wait rather than a verdict on the picture. Trying again
                    // costs one look at a submission the idempotency key already deduplicates; failing
                    // the row would refund work that may still arrive and lock the answer out.
                    $this->release(self::waitSeconds(retryAfter: null, attempt: $this->attempts()));
                }
            },
        );
    }

    /**
     * The wait between attempts, as a curve rather than a number: the queue reads this once, when the
     * job is pushed, and indexes it by attempt, so a scalar here would freeze the first value in.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return array_map(
            static fn (int $attempt): int => self::waitSeconds(
                retryAfter: null,
                attempt: $attempt,
            ),
            range(1, $this->tries),
        );
    }

    /**
     * Gives the hold back when the submission is finished failing.
     *
     * Called for both ends of the queue's failure path - the last allowed attempt and a permanent
     * refusal that skipped the rest - so there is no way for a user to be left paying for a request
     * that produced no generation. A row somebody else already settled is left exactly as it is: the
     * money there has already been decided on better evidence than a dead job.
     *
     * And a row Pixelforge already took is left in progress rather than written off. Five exhausted
     * attempts are a statement about this queue, not about the picture: it may still arrive, and a
     * failed generation never transitions, so declaring it over would both refund work that is coming
     * and lock the real answer out. The stale sync is what resolves a row like that.
     */
    public function failed(Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $row = Generation::query()
                ->whereKey($this->generation->getKey())
                ->lockForUpdate()
                ->first();

            if (! $row instanceof Generation || $row->isTerminal()) {
                return;
            }

            if (filled($row->provider_generation_id)) {
                return;
            }

            $cents = (int) $row->hold_cents;
            $releasedAt = null;

            if ($cents > 0 && $row->user instanceof User) {
                app(ReleaseHold::class)(
                    user: $row->user,
                    amountCents: $cents,
                    idempotencyKey: "{$row->uuid}:release",
                    generationId: (int) $row->getKey(),
                );

                $releasedAt = now();
            }

            $row->forceFill([
                'status' => GenerationStatus::Failed,
                'provider_error_code' => self::failureCode($exception),
                'provider_error_message' => self::failureMessage($exception),
                'completed_at' => now(),
                'hold_released_at' => $releasedAt,
                'event_sequence' => $row->event_sequence + 1,
            ])->save();
        });
    }

    /**
     * A reused key is the one answer that must never become a second submission. The generation it
     * refers to already exists and already costs money, so the job replays it by reading it back. Only
     * when there is no id to read - the original response was lost before it named one - is stopping
     * the right answer, because the alternative is asking for the picture twice.
     *
     * The id is read from the row rather than from the instance this job was constructed with: a
     * webhook may have written it while this attempt sat in the queue, and treating the stale copy as
     * the truth would fail a generation that is sitting in Pixelforge's queue and can be looked up.
     */
    private function replayOrStop(GenerationStateRecorder $recorder, IdempotencyReused $reused): void
    {
        $providerGenerationId = Generation::query()
            ->whereKey($this->generation->getKey())
            ->value('provider_generation_id');

        if (blank($providerGenerationId)) {
            $this->fail($reused);

            return;
        }

        if (! $recorder->fromRow((string) $providerGenerationId)) {
            $this->fail($reused);
        }
    }

    /**
     * Writes the id Pixelforge gave the generation, and nothing else.
     *
     * The row's state is still unknown - which is exactly why this attempt is ending - but a generation
     * with no provider id cannot be looked up by anybody afterwards. A row that already has one is left
     * alone rather than colliding with its own unique index.
     */
    private function remember(string $providerGenerationId): void
    {
        Generation::query()
            ->whereKey($this->generation->getKey())
            ->whereNull('provider_generation_id')
            ->update(['provider_generation_id' => $providerGenerationId]);
    }

    /**
     * The provider's number when it gave one and it is longer, the exponential curve otherwise, and
     * never more than a minute.
     */
    private static function waitSeconds(?int $retryAfter, int $attempt): int
    {
        $curve = 2 ** $attempt;

        return (int) min(max($retryAfter ?? $curve, $curve), self::MAX_WAIT_SECONDS);
    }

    /**
     * The code a failure leaves on the row. A refusal that never reached Pixelforge gets a code of our
     * own rather than a provider one, because "we could not ask" and "they said no" are different
     * things to reconcile. A rejected key is the exception: the SDK names it, and it never carries a
     * provider code this app could read.
     */
    private static function failureCode(Throwable $exception): string
    {
        $code = match (true) {
            $exception instanceof InvalidApiKeyException => ErrorCode::InvalidApiKey,
            $exception instanceof ProviderException,
            $exception instanceof RateLimited,
            $exception instanceof Overloaded => $exception->errorCode(),
            default => null,
        };

        if (! $code instanceof ErrorCode) {
            return 'submission_failed';
        }

        return (string) $code->getKey();
    }

    private static function failureMessage(Throwable $exception): ?string
    {
        $message = trim($exception->getMessage());

        return blank($message) ? null : $message;
    }
}
