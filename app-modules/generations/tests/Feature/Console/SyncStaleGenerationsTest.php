<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Console;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Tests\Feature\CreditIntegrityTestCase;
use PromptEdit\Finance\Tests\Support\CreditFixture;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Tests\Support\GenerationPayload;

uses(CreditIntegrityTestCase::class);

/**
 * `generations:sync-stale` - the safety net under a webhook that never arrived.
 *
 * Pixelforge says deliveries are at-least-once, which is a polite way of saying some of them are lost.
 * A generation left `queued` with a hold against it is the worst kind of bug this app can have: the user
 * can neither spend the held cents nor get them back, and nothing will ever move the row again on its
 * own. So a scheduled command asks the provider about every row that should have moved by now and feeds
 * the answer to the same writer a webhook would use.
 *
 * It asks with `GET /v1/generations/{id}` and nothing else. A row that has not finished is not this
 * command's business to finish - re-running a generation would bill for a second picture to answer a
 * question that one GET settles.
 *
 * The window matters as much as the query. A row touched a second ago is not stale, so the command costs
 * one request per stuck generation rather than one per generation, and it can run every minute without
 * becoming the reason the provider's rate limit trips.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', [
        'driver' => 'pixelforge',
        'key' => 'pk_test_0123456789abcdef',
        'url' => 'https://pixelforge.test/v1',
        'webhook_secret' => 'whsec_test_0123456789abcdef',
        'model' => 'pixelforge-image-1',
    ]);

    // Settling queues a copy of the picture; this command is about the state and the money, not storage.
    Queue::fake();
});

/**
 * A row the provider has taken but this app has never heard more about.
 *
 * @param  array<string, mixed>  $overrides
 */
function staleRow(User $user, array $overrides = []): Generation
{
    $generation = Generation::factory()->for($user, 'user')->queued()->create([
        'provider_generation_id' => GenerationPayload::PROVIDER_GENERATION_ID,
        'estimated_charged_cents' => 16,
        'max_charged_cents' => 16,
        'hold_cents' => 16,
        'last_synced_at' => null,
        ...$overrides,
    ]);

    app(HoldCredits::class)($user, 16, "{$generation->uuid}:hold", (int) $generation->getKey());

    return $generation;
}

function finishedAtProvider(): void
{
    Http::fake([
        'https://pixelforge.test/v1/generations/*' => Http::response(GenerationPayload::succeeded(), 200),
    ]);
}

/**
 * A second generation the provider knows a different id for.
 *
 * `[provider, provider_generation_id]` is unique the way the docs require it, so a test that needs two
 * stuck rows cannot hand them the same one - and a second row with the same id would silently mean one
 * generation asked about twice.
 */
const SECOND_PROVIDER_GENERATION_ID = 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B2K';

it('settles a generation whose webhook never arrived, for exactly one request', function () {
    $generation = staleRow($user = $this->fundedUser(1_000));

    finishedAtProvider();

    $this->travel(121)->seconds();

    expect(Artisan::call('generations:sync-stale'))->toBe(0);

    Http::assertSentCount(1);

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Succeeded)
        ->and($fresh?->charged_cents)->toBe(39)
        ->and($fresh?->settled_at)->not->toBeNull();

    // The same money path every other writer takes: the hold comes back, the picture's cost is captured,
    // and the ledger says so in four entries rather than in a note somebody has to trust.
    $this->assertSame(1_000 - 39, CreditFixture::availableCents($user));
    $this->assertSame(
        [['top_up', 1_000], ['hold', -16], ['hold_release', 16], ['capture', -39]],
        CreditFixture::ledger($user),
    );

    // A settled row is not stale, so the next minute's run leaves it alone instead of re-asking.
    expect(Artisan::call('generations:sync-stale'))->toBe(0);

    Http::assertSentCount(1);
});

it('leaves a row alone until its own stale window has passed', function () {
    $generation = staleRow($user = $this->fundedUser(1_000));

    finishedAtProvider();

    expect(Artisan::call('generations:sync-stale'))->toBe(0);

    Http::assertNothingSent();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Queued)
        ->and($generation->fresh()?->settled_at)->toBeNull();

    $this->assertSame([['top_up', 1_000], ['hold', -16]], CreditFixture::ledger($user));
});

it('revisits a finished row this app never managed to bill, and captures it once the numbers arrive', function () {
    // The narrow hole commit 1's settle guard deliberately left open: a payload that says succeeded but
    // carries no usage cannot be priced, so the row stays finished-but-unsettled rather than being billed
    // a guess. Without this second look, that row would hold 16 cents forever.
    $generation = staleRow($user = $this->fundedUser(1_000), [
        'status' => GenerationStatus::Succeeded,
        'usage' => null,
        'rates' => null,
        'provider_cost_nanodollars' => null,
        'charged_cents' => null,
        'settled_at' => null,
    ]);

    finishedAtProvider();

    $this->travel(121)->seconds();

    expect(Artisan::call('generations:sync-stale'))->toBe(0);

    $fresh = $generation->fresh();

    expect($fresh?->status)->toBe(GenerationStatus::Succeeded)
        ->and($fresh?->usage)->toBe(GenerationPayload::succeeded()['usage'])
        ->and($fresh?->charged_cents)->toBe(39)
        ->and($fresh?->settled_at)->not->toBeNull();

    $this->assertSame(
        [['top_up', 1_000], ['hold', -16], ['hold_release', 16], ['capture', -39]],
        CreditFixture::ledger($user),
    );
});

it('skips a row the provider was never told about, and says why', function () {
    // A row still carrying no provider id is a submission that has not been accepted yet - or one whose
    // job is retrying on its own. Either way a GET has nothing to ask for, and the job that owns this row
    // will settle it without help.
    $generation = staleRow($user = $this->fundedUser(1_000), ['provider_generation_id' => null]);

    finishedAtProvider();

    $this->travel(121)->seconds();

    expect(Artisan::call('generations:sync-stale'))->toBe(0);

    Http::assertNothingSent();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Queued);

    expect(Artisan::output())->toContain('no Pixelforge generation id');
});

it('asks for the rows it was given a limit on, and no more', function () {
    staleRow($user = $this->fundedUser(1_000));
    staleRow($user, ['provider_generation_id' => SECOND_PROVIDER_GENERATION_ID]);

    finishedAtProvider();

    $this->travel(121)->seconds();

    expect(Artisan::call('generations:sync-stale', ['--limit' => 1]))->toBe(0);

    Http::assertSentCount(1);
});

it('keeps working through the other rows when the api refuses to talk about one', function () {
    // A generation that was deleted at the provider, or a request that failed on the way. Aborting the
    // batch over it would leave every other stuck row held, and exiting non-zero would make one dead
    // generation look like an outage - so the run reports it and carries on.
    $gone = staleRow($user = $this->fundedUser(1_000), ['provider_generation_id' => 'gen_deleted']);
    $waiting = staleRow($user, ['provider_generation_id' => SECOND_PROVIDER_GENERATION_ID]);

    Http::fake([
        'https://pixelforge.test/v1/generations/gen_deleted' => Http::response(
            GenerationPayload::error('invalid_request_error', 'generation_not_found', 'No such generation.'),
            404,
        ),
        'https://pixelforge.test/v1/generations/*' => Http::response(GenerationPayload::succeeded(), 200),
    ]);

    $this->travel(121)->seconds();

    expect(Artisan::call('generations:sync-stale'))->toBe(0)
        ->and($gone->fresh()?->status)->toBe(GenerationStatus::Queued)
        ->and($waiting->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and(Artisan::output())->toContain('could not be read');

    $this->assertSame(
        [['top_up', 1_000], ['hold', -16], ['hold', -16], ['hold_release', 16], ['capture', -39]],
        CreditFixture::ledger($user),
    );
});
