<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Jobs;

use App\Models\User;
use Closure;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Tests\Feature\CreditIntegrityTestCase;
use PromptEdit\Finance\Tests\Support\CreditFixture;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Jobs\StoreGenerationImage;
use PromptEdit\Generations\Jobs\SubmitGenerationToProvider;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\GenerationStateRecorder;
use PromptEdit\Generations\Support\ImageGenerationRequest;
use PromptEdit\Generations\Tests\Support\GenerationPayload;
use PromptEdit\Pixelforge\Exceptions\Generation\IdempotencyReused;

uses(CreditIntegrityTestCase::class);

/**
 * The only place this app spends money it has not yet been allowed to spend.
 *
 * A queued submission is the risky half of the lifecycle: the hold is already taken, the provider has
 * not yet answered, and the job will run again on its own if anything goes wrong. So the rules here are
 * all about not asking twice - the SDK call happens behind an account-wide lock because Pixelforge
 * throttles by key rather than by worker, every request carries the row's own idempotency key, and a
 * row that has already finished is never resubmitted at all.
 *
 * Retry advice comes from the provider rather than from guesswork: a `Retry-After` longer than the local
 * curve is honoured, a shorter one is raised to the curve, and neither ever parks a worker for more than
 * a minute. Anything permanent fails on the first attempt instead of holding credits for five.
 *
 * The one thing no attempt may do is declare a generation over that Pixelforge has already accepted.
 * A refund the provider then contradicts is worse than a row that waits, so an accepted generation is
 * left in progress for the webhook or the stale sync to finish, and only a request the provider never
 * took is ever written off.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', [
        'driver' => 'pixelforge',
        'key' => 'pk_test_0123456789abcdef',
        'url' => 'https://pixelforge.test/v1',
        'webhook_secret' => 'whsec_test_0123456789abcdef',
        'model' => 'pixelforge-image-1',
    ]);

    // The gateway's wait loop would otherwise sleep for real between looks.
    Sleep::fake();

    // A finished submission queues a copy of the picture; the queue itself is not what these tests are
    // about, and letting it run would write real files into storage on every succeeded submit.
    Queue::fake();
});

function pngBytes(): string
{
    return "\x89PNG\r\n\x1a\n" . str_repeat('p', 24);
}

/**
 * A row whose hold is real money, which is the only state a submission can legitimately be retried from.
 */
function heldRow(User $user, array $overrides = []): Generation
{
    $generation = Generation::factory()->for($user, 'user')->create([
        'provider_generation_id' => null,
        'estimated_charged_cents' => 16,
        'max_charged_cents' => 16,
        'hold_cents' => 16,
        ...$overrides,
    ]);

    app(HoldCredits::class)($user, 16, "{$generation->uuid}:hold", $generation->getKey());

    return $generation;
}

function jobFor(Generation $generation, int $attempt = 1): SubmitGenerationToProvider
{
    $job = new SubmitGenerationToProvider($generation);

    $job->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    return $job;
}

function perform(SubmitGenerationToProvider $job): void
{
    $job->handle(app(ImageGenerationRequest::class), app(GenerationStateRecorder::class));
}

/**
 * A scripted Pixelforge: the submit accepts (or refuses with $refusal), every poll walks $poll, and the
 * signed url serves a few bytes of png.
 *
 * The metadata is echoed back the way the provider does, because that is how a row whose submit
 * response was lost still resolves to itself.
 *
 * @param  list<string>  $poll
 * @param  array{status: int, body: array<string, mixed>, headers?: array<string, string>}|null  $refusal
 * @param  array<string, mixed>  $metadata
 */
function providerApi(array $poll = ['succeeded'], ?array $refusal = null, array $metadata = [], string $image = 'png'): Closure
{
    return function (Request $request) use ($poll, $refusal, $metadata, $image) {
        static $look = 0;

        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($request->method() === 'POST' && str_ends_with($path, '/generations')) {
            if ($refusal !== null) {
                return Http::response($refusal['body'], $refusal['status'], $refusal['headers'] ?? []);
            }

            return Http::response(GenerationPayload::queued(['metadata' => $metadata]), 202);
        }

        if (str_contains($path, '/images/')) {
            return $image === 'png'
                ? Http::response(pngBytes(), 200, ['Content-Type' => 'image/png'])
                : Http::response('the link has expired', 404);
        }

        $state = $poll[min($look, count($poll) - 1)];
        $look++;

        return Http::response(GenerationPayload::{$state}(['metadata' => $metadata]), 200);
    };
}

it('submits through the sdk and records the answer on the row it was held for', function () {
    $generation = heldRow($user = $this->fundedUser(1_000));

    Http::fake(providerApi(metadata: ['app_generation_uuid' => $generation->uuid]));

    perform(jobFor($generation));

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Succeeded)
        ->and($fresh?->provider_generation_id)->toBe(GenerationPayload::PROVIDER_GENERATION_ID)
        ->and($fresh?->usage)->toBe(GenerationPayload::succeeded()['usage'])
        ->and($fresh?->rates)->toBe(GenerationPayload::RATES)
        ->and($fresh?->image_url)->toBe(GenerationPayload::imageUrl())
        ->and($fresh?->charged_cents)->toBe(39)
        ->and($fresh?->settled_at)->not->toBeNull();

    // The wait loop hands the finished generation to the same writer a webhook would, so the hold comes
    // back and the provider's own numbers are billed before this job returns.
    $this->assertSame(961, CreditFixture::availableCents($user));
    $this->assertSame(
        [['top_up', 1_000], ['hold', -16], ['hold_release', 16], ['capture', -39]],
        CreditFixture::ledger($user),
    );

    Queue::assertPushed(StoreGenerationImage::class);

    Http::assertSent(function (Request $request) use ($generation): bool {
        if ($request->method() !== 'POST') {
            // Only the submission is under test here. Returning true would let the polls satisfy the
            // assertion on their own and leave the body nobody checked.
            return false;
        }

        return $request->url() === 'https://pixelforge.test/v1/generations'
            && $request->data() === [
                'prompt' => $generation->prompt,
                'size' => '1024x1024',
                'quality' => 'medium',
                'metadata' => [
                    'app_generation_uuid' => $generation->uuid,
                    'user_id' => (string) $generation->user_id,
                ],
            ]
            && $request->header('Idempotency-Key') === [$generation->idempotency_key];
    });
});

it('keeps the row tied to one attempt by sending the uuid the provider will echo back', function () {
    $generation = heldRow($this->fundedUser(1_000), ['provider_generation_id' => null]);

    // The submit answer is never seen - the poll that ends the wait is what carries the metadata, and
    // it is the only reason a row with no provider id can still be identified.
    Http::fake(providerApi(['queued', 'succeeded'], metadata: ['app_generation_uuid' => $generation->uuid]));

    perform(jobFor($generation));

    Sleep::assertSleptTimes(1);

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->fresh()?->provider_generation_id)->toBe(GenerationPayload::PROVIDER_GENERATION_ID);
});

it('remembers which generation it was waiting on when its own patience runs out', function () {
    config(['generations.wait_timeout' => 10]);

    $generation = heldRow($user = $this->fundedUser(1_000));

    Http::fake(providerApi(['processing'], metadata: ['app_generation_uuid' => $generation->uuid]));

    $job = jobFor($generation);

    // A faked sleep leaves the clock where it was, and this test is about the wait running out: the
    // gateway ends polling on its own deadline, so the two have to be tied together.
    Sleep::syncWithCarbon();

    $this->freezeTime(fn () => perform($job));

    // The wait gave up, the provider did not. Nothing failed and nothing was charged, so the row keeps
    // its hold - and keeps the provider's id, which is the only way a webhook or the stale sync can
    // find this generation once this attempt has stopped caring.
    $job->assertReleased(2)->assertNotFailed();

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Submitting)
        ->and($fresh?->provider_generation_id)->toBe(GenerationPayload::PROVIDER_GENERATION_ID)
        ->and($fresh?->settled_at)->toBeNull();

    $this->assertSame([['top_up', 1_000], ['hold', -16]], CreditFixture::ledger($user));
});

it('keeps a generation Pixelforge is still working on alive when an answer cannot be explained', function () {
    $generation = heldRow($user = $this->fundedUser(1_000));

    Http::fake(function (Request $request) use ($generation) {
        if ($request->method() === 'POST') {
            return providerApi(metadata: ['app_generation_uuid' => $generation->uuid])($request);
        }

        return Http::response(
            GenerationPayload::error('api_error', 'internal_error', 'The request could not be completed.'),
            500,
        );
    });

    $job = jobFor($generation, attempt: 3);
    perform($job);

    // An answer this app cannot map says more about the provider tripping over itself mid-wait than it
    // does about the generation. Failing the row here would hand the credits back on a picture that is
    // still coming, and a finished generation never transitions, so the truth could not get back in.
    $job->assertReleased(8)->assertNotFailed();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Submitting)
        ->and($generation->fresh()?->event_sequence)->toBe(0);

    $this->assertSame([['top_up', 1_000], ['hold', -16]], CreditFixture::ledger($user));
});

it('holds the account-wide create lock while a generation is in flight', function () {
    $generation = heldRow($this->fundedUser(1_000));
    $lockWasHeld = null;

    Http::fake(function (Request $request) use (&$lockWasHeld) {
        if ($request->method() === 'POST') {
            // A second worker could not get in here, so it is the job that owns the lock.
            $lockWasHeld = ! Cache::lock('pixelforge:create', 5)->get();
        }

        return providerApi()($request);
    });

    perform(jobFor($generation));

    expect($lockWasHeld)->toBeTrue()
        ->and(Cache::lock('pixelforge:create', 5)->get())->toBeTrue();
});

it('waits out the interval the provider asked for rather than the local curve', function () {
    $generation = heldRow($user = $this->fundedUser(1_000));

    Http::fake(providerApi(refusal: [
        'status' => 429,
        'body' => GenerationPayload::error('rate_limit_error', 'rate_limit_exceeded', 'Too many requests. Please retry later.'),
        'headers' => ['Retry-After' => '30'],
    ]));

    $job = jobFor($generation);
    perform($job);

    // Retried, not failed: the row is still owed an answer and the hold is still owed to somebody.
    $job->assertReleased(30)->assertNotFailed();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Submitting)
        ->and($generation->fresh()?->event_sequence)->toBe(0);

    $this->assertSame(984, CreditFixture::availableCents($user));
});

it('raises a wait the provider made too short to the local curve', function () {
    $generation = heldRow($this->fundedUser(1_000));

    Http::fake(providerApi(refusal: [
        'status' => 503,
        'body' => GenerationPayload::error('api_error', 'overloaded', 'The service is temporarily overloaded.'),
        'headers' => ['Retry-After' => '1'],
    ]));

    $job = jobFor($generation, attempt: 4);
    perform($job);

    $job->assertReleased(16);
});

it('falls back to the curve when a throttle carries no number at all', function () {
    $generation = heldRow($this->fundedUser(1_000));

    Http::fake(providerApi(refusal: [
        'status' => 429,
        'body' => GenerationPayload::error('rate_limit_error', 'rate_limit_exceeded', 'Too many requests. Please retry later.'),
    ]));

    $job = jobFor($generation, attempt: 3);
    perform($job);

    $job->assertReleased(8);
});

it('never parks a worker on a wait longer than a minute', function () {
    $generation = heldRow($this->fundedUser(1_000));

    Http::fake(providerApi(refusal: [
        'status' => 429,
        'body' => GenerationPayload::error('rate_limit_error', 'daily_limit_exceeded', 'Daily limit reached.'),
        'headers' => ['Retry-After' => '86400'],
    ]));

    $job = jobFor($generation);
    perform($job);

    // A day-long header is the provider's answer, not ours: the row stays held and the schedule keeps
    // trying, which is what lets a quota reset pick the generation up instead of losing it.
    $job->assertReleased(60);
});

it('retries a submission that never got an answer five times on a bounded curve', function () {
    $job = jobFor(heldRow($this->fundedUser(1_000)));

    expect($job->tries)->toBe(5)
        ->and($job->backoff())->toBe([2, 4, 8, 16, 32]);
});

it('treats a reused idempotency key as a replay of the generation it already paid for', function () {
    $generation = heldRow($this->fundedUser(1_000), [
        'provider_generation_id' => GenerationPayload::PROVIDER_GENERATION_ID,
        'status' => GenerationStatus::Queued,
    ]);

    Http::fake(providerApi(
        ['succeeded'],
        refusal: [
            'status' => 409,
            'body' => GenerationPayload::error('invalid_request_error', 'idempotency_key_reused', 'This idempotency key was already used with a different body.'),
        ],
        metadata: ['app_generation_uuid' => $generation->uuid],
    ));

    $job = jobFor($generation, attempt: 3);
    perform($job);

    // Success without a second charge: the answer came from a GET, and the row moved on.
    $job->assertNotReleased()->assertNotFailed();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded);

    Http::assertSentCount(2);
});

it('replays against the row as it stands rather than as the job remembered it', function () {
    $generation = heldRow($this->fundedUser(1_000));

    // The submission was accepted and its answer lost, so the id only ever reached the database - a
    // webhook wrote it there while this attempt sat in the queue. Reading the instance the job carries
    // would call that "no id" and fail a generation that is sitting in Pixelforge's queue.
    Generation::query()->whereKey($generation->getKey())->update([
        'provider_generation_id' => GenerationPayload::PROVIDER_GENERATION_ID,
    ]);

    expect($generation->provider_generation_id)->toBeNull();

    Http::fake(providerApi(
        ['succeeded'],
        refusal: [
            'status' => 409,
            'body' => GenerationPayload::error('invalid_request_error', 'idempotency_key_reused', 'This idempotency key was already used with a different body.'),
        ],
        metadata: ['app_generation_uuid' => $generation->uuid],
    ));

    $job = jobFor($generation, attempt: 3);
    perform($job);

    $job->assertNotReleased()->assertNotFailed();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded);
});

it('fails a replay it cannot resolve, because a second submit would be a second charge', function () {
    $generation = heldRow($this->fundedUser(1_000));

    Http::fake(providerApi(refusal: [
        'status' => 409,
        'body' => GenerationPayload::error('invalid_request_error', 'idempotency_key_reused', 'This idempotency key was already used with a different body.'),
    ]));

    $job = jobFor($generation);
    perform($job);

    // No provider id on the row and no way to ask for it: the only safe answer is to stop and let a
    // human decide, never to submit again under a new key.
    $job->assertFailedWith(IdempotencyReused::class)->assertNotReleased();

    Http::assertSentCount(1);

    $job->failed(new IdempotencyReused('replayed', 409));

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Failed);
});

it('does not resubmit a generation that has already finished', function () {
    $generation = heldRow($this->fundedUser(1_000), ['status' => GenerationStatus::Succeeded]);

    Http::fake(providerApi());

    perform(jobFor($generation));

    // The money question this answers: a webhook settled this row while the job sat in the queue, and
    // submitting again would bill the user for a picture they already have.
    Http::assertNothingSent();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded);
});

it('refuses to retry a request Pixelforge turned down for a reason that will not change', function () {
    $generation = heldRow($this->fundedUser(1_000));

    Http::fake(providerApi(refusal: [
        'status' => 422,
        'body' => GenerationPayload::error('invalid_request_error', 'validation_failed', 'Invalid model for this account.'),
    ]));

    $job = jobFor($generation);
    perform($job);

    $job->assertFailed()->assertNotReleased();

    Http::assertSentCount(1);
});

it('gives up on the first attempt when the account key itself is wrong', function () {
    $generation = heldRow($user = $this->fundedUser(1_000));

    Http::fake(providerApi(refusal: [
        'status' => 401,
        'body' => GenerationPayload::error('authentication_error', 'invalid_api_key', 'This key is not valid.'),
    ]));

    $job = jobFor($generation);
    perform($job);

    // The SDK's own key error is neither failoverable nor fixable by waiting. Running it through five
    // attempts would only hold the credits hostage for five backoffs before saying the same thing.
    $job->assertFailedWith(InvalidApiKeyException::class)->assertNotReleased();

    Http::assertSentCount(1);

    // A fake queue records the decision to fail without running the failure path the worker would have
    // called on the way out, so ask for it the way the worker does to see what the row ends up saying.
    $job->failed(new InvalidApiKeyException('pixelforge', new Response(new Psr7Response(401))));

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Failed)
        ->and($fresh?->provider_error_code)->toBe('invalid_api_key');

    $this->assertSame(1_000, CreditFixture::availableCents($user));
});

it('records the failure the provider reported instead of trying the prompt again', function () {
    $generation = heldRow($this->fundedUser(1_000));

    Http::fake(providerApi(['failed'], metadata: ['app_generation_uuid' => $generation->uuid]));

    $job = jobFor($generation);
    perform($job);

    $job->assertNotReleased()->assertNotFailed();

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Failed)
        ->and($fresh?->provider_error_code)->toBe('internal_error')
        ->and($fresh?->provider_generation_id)->toBe(GenerationPayload::PROVIDER_GENERATION_ID);
});

it('lets a transport failure bubble so the worker applies its own backoff', function () {
    $generation = heldRow($this->fundedUser(1_000));

    Http::fake(fn () => throw new ConnectionException);

    $job = jobFor($generation);

    expect(fn () => perform($job))->toThrow(ProviderConnectionException::class);

    $job->assertNotReleased()->assertNotFailed();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Submitting);
});

it('gives the credits back when the submission is finished failing', function () {
    $generation = heldRow($user = $this->fundedUser(1_000));

    $job = jobFor($generation);
    $job->failed(new ConnectionException('Pixelforge never answered'));

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Failed)
        ->and($fresh?->provider_error_code)->toBe('submission_failed')
        ->and($fresh?->hold_released_at)->not->toBeNull()
        ->and($fresh?->charged_cents)->toBeNull();

    // The refund is the point: five failed attempts must not leave a user paying for nothing.
    $this->assertSame(1_000, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 1_000], ['hold', -16], ['hold_release', 16]], CreditFixture::ledger($user));
});

it('leaves a generation Pixelforge already accepted in progress when the job stops trying', function () {
    $generation = heldRow($user = $this->fundedUser(1_000), [
        'provider_generation_id' => GenerationPayload::PROVIDER_GENERATION_ID,
        'status' => GenerationStatus::Processing,
    ]);

    jobFor($generation, attempt: 5)->failed(new ConnectionException('Pixelforge never answered'));

    // Five exhausted attempts are not evidence about the picture: the provider has the job and may
    // still finish it. Writing it off here would refund a generation that is on its way and lock the
    // answer out, because a finished generation never transitions - the sync is what resolves this one.
    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Processing)
        ->and($fresh?->hold_released_at)->toBeNull()
        ->and($fresh?->settled_at)->toBeNull();

    $this->assertSame([['top_up', 1_000], ['hold', -16]], CreditFixture::ledger($user));
});

it('says nothing about a row that somebody else already settled', function () {
    $generation = heldRow($user = $this->fundedUser(1_000), ['status' => GenerationStatus::Succeeded]);

    jobFor($generation)->failed(new ConnectionException('Pixelforge never answered'));

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded);

    $this->assertSame(984, CreditFixture::availableCents($user));
    $this->assertSame([['top_up', 1_000], ['hold', -16]], CreditFixture::ledger($user));
});
