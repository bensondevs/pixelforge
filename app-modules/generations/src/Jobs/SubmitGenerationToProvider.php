<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PromptEdit\Finance\Actions\Wallet\ReleaseHold;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\GenerationStateRecorder;
use PromptEdit\Generations\Support\ImageGenerationRequest;
use PromptEdit\Pixelforge\Contracts\ProvidesRetryAfterSeconds;
use PromptEdit\Pixelforge\Exceptions\ProviderException;
use PromptEdit\Pixelforge\Exceptions\Generation\GenerationFailed;
use PromptEdit\Pixelforge\Exceptions\Generation\IdempotencyReused;
use PromptEdit\Pixelforge\Exceptions\Transport\Overloaded;
use PromptEdit\Pixelforge\Exceptions\Transport\RateLimited;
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
 */
final class SubmitGenerationToProvider implements ShouldQueue
{
    use Queueable;

    /**
     * Pixelforge's create endpoint is throttled per key, not per worker, so concurrent submissions
     * from this account queue behind each other instead of bouncing off the provider as throttles.
     */
    private const CREATE_LOCK = 'pixelforge:create';

    private const CREATE_LOCK_SECONDS = 10;

    private const CREATE_LOCK_WAIT_SECONDS = 30;

    /**
     * The ceiling on any wait this job will accept, from itself or from the provider. A `Retry-After`
     * of a day is the provider's answer about its quota, not ours about this user's credits: the row
     * stays held and the stale sync keeps asking, which is what lets a quota reset pick the generation
     * up instead of losing it.
     */
    private const MAX_WAIT_SECONDS = 60;

    public int $tries = 5;

    public function __construct(public Generation $generation) {}

    public function handle(ImageGenerationRequest $request, GenerationStateRecorder $recorder): void
    {
        if ($this->generation->isTerminal()) {
            return;
        }

        Cache::lock(self::CREATE_LOCK, self::CREATE_LOCK_SECONDS)->block(
            self::CREATE_LOCK_WAIT_SECONDS,
            function () use ($request, $recorder): void {
                try {
                    $recorder->fromResponse($request->send($this->generation));
                } catch (IdempotencyReused $reused) {
                    $this->replayOrStop($recorder, $reused);
                } catch (GenerationFailed $failure) {
                    // The provider ran the job and produced nothing. Re-reading it is not a second
                    // attempt at the prompt: it is how the failure's own numbers and timestamps reach
                    // the row, which the settle path needs in order to charge nothing.
                    $recorder->fromRow($failure->providerGenerationId());
                } catch (ProvidesRetryAfterSeconds $throttle) {
                    $this->release(self::waitSeconds($throttle->retryAfterSeconds(), $this->attempts()));
                } catch (ProviderException $refusal) {
                    $this->fail($refusal);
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
            static fn (int $attempt): int => self::waitSeconds(null, $attempt),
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
     */
    public function failed(Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $row = Generation::query()->whereKey($this->generation->getKey())->lockForUpdate()->first();

            if ($row === null || $row->isTerminal()) {
                return;
            }

            $cents = (int) $row->hold_cents;
            $releasedAt = null;

            if ($cents > 0 && $row->user !== null) {
                app(ReleaseHold::class)($row->user, $cents, "{$row->uuid}:release", (int) $row->getKey());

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
     */
    private function replayOrStop(GenerationStateRecorder $recorder, IdempotencyReused $reused): void
    {
        $providerGenerationId = $this->generation->provider_generation_id;

        if (blank($providerGenerationId)) {
            $this->fail($reused);

            return;
        }

        if (! $recorder->fromRow((string) $providerGenerationId)) {
            $this->fail($reused);
        }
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
     * things to reconcile.
     */
    private static function failureCode(Throwable $exception): string
    {
        $code = match (true) {
            $exception instanceof ProviderException,
            $exception instanceof RateLimited,
            $exception instanceof Overloaded => $exception->errorCode(),
            default => null,
        };

        return $code === null ? 'submission_failed' : $code->value;
    }

    private static function failureMessage(Throwable $exception): ?string
    {
        $message = trim($exception->getMessage());

        return blank($message) ? null : $message;
    }
}
