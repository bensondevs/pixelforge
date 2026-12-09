<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Models;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Files\RemoteImage;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;
use PromptEdit\Generations\Enums\GenerationSource;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Enums\WebhookOutcome;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Models\GenerationWebhookEvent;
use PromptEdit\Generations\Scopes\InProgress;
use PromptEdit\Generations\Scopes\Terminal;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The row that everything else in the module is written against.
 *
 * A generation is the only place this app's money and the provider's answer meet, so the model's
 * job is to make both sides unambiguous when they are read back: statuses and sizes come home as
 * enums rather than strings somebody has to compare, the two nanodollar columns come home as
 * NanoMoney so a sum cannot drift into float, and the timestamps say which half of the lifecycle
 * actually ran. The scopes exist because three different writers - submit, webhook, poller - all
 * need to ask "what is still moving?" and must get the same set of rows.
 */
it('round trips the lifecycle columns back into the types the module uses', function () {
    $generation = Generation::factory()
        ->for($user = User::factory()->create(), 'user')
        ->create([
            'status' => GenerationStatus::Processing,
            'source' => GenerationSource::Retry,
            'size' => GenerationSize::Portrait,
            'quality' => GenerationQuality::Low,
            'estimated_provider_cost_nanodollars' => NanoMoney::fromUsdString('0.373875000'),
            'estimated_charged_cents' => 47,
            'max_charged_cents' => 47,
            'hold_cents' => 47,
            'usage' => ['input_text_tokens' => 120, 'output_tokens' => 0],
            'rates' => ['input_text_tokens' => '0.000000125', 'output_tokens' => '0.000008000'],
            'reference_images' => ['https://pixelforge.test/ref/fox.png'],
            'metadata' => ['app_generation_uuid' => 'uuid-from-metadata'],
            'image_url_expires_at' => now()->addDay(),
        ]);

    $fresh = $generation->fresh();

    expect($fresh->status)->toBe(GenerationStatus::Processing)
        ->and($fresh->source)->toBe(GenerationSource::Retry)
        ->and($fresh->size)->toBe(GenerationSize::Portrait)
        ->and($fresh->quality)->toBe(GenerationQuality::Low)
        ->and($fresh->estimated_provider_cost_nanodollars)->toBeInstanceOf(NanoMoney::class)
        ->and($fresh->estimated_provider_cost_nanodollars->toInt())->toBe(373_875_000)
        ->and($fresh->estimated_charged_cents)->toBe(47)
        ->and($fresh->max_charged_cents)->toBe(47)
        ->and($fresh->usage)->toBe(['input_text_tokens' => 120, 'output_tokens' => 0])
        ->and($fresh->rates['input_text_tokens'])->toBe('0.000000125')
        ->and($fresh->reference_images)->toBe(['https://pixelforge.test/ref/fox.png'])
        ->and($fresh->metadata['app_generation_uuid'])->toBe('uuid-from-metadata')
        ->and($fresh->user_id)->toBe($user->id)
        ->and($fresh->image_url_expires_at)->toBeInstanceOf(\DateTimeInterface::class)
        ->and($fresh->image_url_expires_at?->isFuture())->toBeTrue();
});

it('keeps a settled zero as money instead of losing it to null', function () {
    // A failed generation genuinely costs the provider nothing. If zero read back as null, the
    // reconciliation command would report a missing row rather than a row that was free, which is
    // the difference between "nothing to check" and "money went out that nobody accounted for".
    $generation = Generation::factory()->failed()->create(['provider_cost_nanodollars' => NanoMoney::zero()]);

    expect($generation->fresh()->provider_cost_nanodollars)->toBeInstanceOf(NanoMoney::class)
        ->and($generation->fresh()->provider_cost_nanodollars->isZero())->toBeTrue()
        ->and($generation->fresh()->charged_cents)->toBeNull();
});

it('gives each factory state the shape its name promises', function () {
    $queued = Generation::factory()->queued()->create();

    expect($queued->status)->toBe(GenerationStatus::Queued)
        ->and($queued->provider_generation_id)->toBeString()
        ->and($queued->submitted_at)->not->toBeNull()
        ->and($queued->completed_at)->toBeNull()
        ->and($queued->isInProgress())->toBeTrue();

    $succeeded = Generation::factory()->succeeded()->create();

    expect($succeeded->status)->toBe(GenerationStatus::Succeeded)
        ->and($succeeded->isTerminal())->toBeTrue()
        ->and($succeeded->completed_at)->not->toBeNull()
        ->and($succeeded->charged_cents)->toBeInt()
        ->and($succeeded->usage)->toBeArray();

    $failed = Generation::factory()->failed()->create();

    expect($failed->status)->toBe(GenerationStatus::Failed)
        ->and($failed->isTerminal())->toBeTrue()
        ->and($failed->provider_error_code)->toBeString()
        ->and($failed->image_path)->toBeNull();
});

it('splits the rows still moving from the rows that have settled', function () {
    $stillGoing = Generation::factory()->count(2)->queued()->create();
    $submitting = Generation::factory()->create(['status' => GenerationStatus::Submitting]);
    $done = Generation::factory()->count(2)->succeeded()->create();
    $broken = Generation::factory()->failed()->create();

    // Neither scope promises an order - the history page sorts, these two only select - so the
    // comparison is a set. Asserting the raw order would pin whichever index sqlite happened to use.
    expect(Generation::query()->tap(new InProgress)->pluck('id')->all())
        ->toEqualCanonicalizing($stillGoing->pluck('id')->merge([$submitting->id])->all())
        ->and(Generation::query()->tap(new Terminal)->pluck('id')->all())
        ->toEqualCanonicalizing($done->pluck('id')->merge([$broken->id])->all());
});

it('only ever hands a user their own generations', function () {
    $mine = Generation::factory()->for(User::factory()->create(), 'user')->create();
    $theirs = Generation::factory()->for(User::factory()->create(), 'user')->create();

    $rows = Generation::query()->whereBelongsTo($mine->user)->pluck('id')->all();

    expect($rows)->toBe([$mine->id])->and($rows)->not->toContain($theirs->id);
});

it('knows its own progress without every caller comparing status by hand', function () {
    $generation = Generation::factory()->create(['status' => GenerationStatus::Submitting]);

    expect($generation->isInProgress())->toBeTrue()
        ->and($generation->isTerminal())->toBeFalse();

    $generation->forceFill(['status' => GenerationStatus::Succeeded])->save();

    expect($generation->fresh()->isInProgress())->toBeFalse()
        ->and($generation->fresh()->isTerminal())->toBeTrue();
});

it('turns stored reference urls into attachments without a second read', function () {
    $generation = Generation::factory()->create([
        'reference_images' => ['https://pixelforge.test/ref/a.png', 'https://pixelforge.test/ref/b.png'],
    ]);

    expect($generation->referenceImageUrls())
        ->toBe(['https://pixelforge.test/ref/a.png', 'https://pixelforge.test/ref/b.png'])
        ->and($generation->referenceImages())
        ->each->toBeInstanceOf(RemoteImage::class)
        ->and($generation->referenceImages()[0]->url)->toBe('https://pixelforge.test/ref/a.png');

    expect(Generation::factory()->create()->referenceImages())->toBe([]);
});

it('only waits as long as the config says it may', function () {
    config(['generations.wait_timeout' => 300]);

    expect(Generation::factory()->create()->waitTimeoutSeconds())->toBe(300);

    config(['generations.wait_timeout' => null]);

    expect(Generation::factory()->create()->waitTimeoutSeconds())->toBeNull();
});

it('refuses a second row for the same provider generation id', function () {
    $generation = Generation::factory()->create(['provider_generation_id' => 'gen_shared']);

    expect(fn () => Generation::factory()->create([
        'provider_generation_id' => 'gen_shared',
        'provider' => $generation->provider,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('keeps the webhook events that wrote it, even after the row is gone', function () {
    $generation = Generation::factory()->create();

    $applied = GenerationWebhookEvent::factory()->for($generation)->create([
        'outcome' => WebhookOutcome::Applied,
        'signature_valid' => true,
    ]);
    $unmatched = GenerationWebhookEvent::factory()->create([
        'outcome' => WebhookOutcome::Unmatched,
        'generation_id' => null,
    ]);

    expect($generation->webhookEvents()->pluck('id')->all())->toBe([$applied->id])
        ->and($unmatched->generation_id)->toBeNull();

    // An event that could not be matched is still evidence, and a deleted generation must not take
    // the audit trail with it - so the relation is nullable and the row survives.
    $generation->delete();

    expect(GenerationWebhookEvent::query()->find($applied->id)->generation_id)->toBeNull()
        ->and(GenerationWebhookEvent::query()->find($applied->id))->not->toBeNull()
        ->and(GenerationWebhookEvent::query()->find($unmatched->id))->not->toBeNull();
});

it('starts a row with nothing recorded against it', function () {
    $generation = Generation::factory()->create();

    // event_sequence is a write counter, not a version stamp: a fresh row has had exactly zero
    // writers, and the sync command's whole job is to keep that number low for rows still moving.
    expect($generation->event_sequence)->toBe(0)
        ->and($generation->fresh()->event_sequence)->toBe(0)
        ->and($generation->last_synced_at)->toBeNull();
});
