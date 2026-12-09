<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Support\Usage;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PromptEdit\Pixelforge\Models\UsageCheck;
use PromptEdit\Pixelforge\Support\Usage\UsageCheckRecorder;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The writer behind `pixelforge_usage_checks`.
 *
 * The reconcile command works out what the provider billed against what this installation recorded; this
 * class is the only thing that puts that answer in a table, so the two properties that make the table
 * worth reading are pinned here: a day is keyed, not appended, and a fact one side never stated stays
 * null instead of becoming a zero that looks like an agreement.
 */

/**
 * One day as the reconcile command hands it over: the diff, already worked out.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function reconciledDay(array $overrides = []): array
{
    return [
        'date' => '2026-11-01',
        'generations' => 3,
        'provider_tokens' => [
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
        ],
        'provider_cost_nanodollars' => 169_080_000,
        'recorded_cost_nanodollars' => 100_000_000,
        'drift_nanodollars' => 69_080_000,
        // The money spelled out for a terminal travels with the row but is never stored: a column per
        // spelling is a column that can disagree with the one that is summed.
        'provider_cost_usd' => '0.169080000',
        'recorded_cost_usd' => '0.100000000',
        'drift_usd' => '0.069080000',
        ...$overrides,
    ];
}

it('keeps a day and answers with how many days it was given', function () {
    expect((new UsageCheckRecorder)([reconciledDay()]))->toBe(1);

    $check = UsageCheck::query()->sole();

    expect($check->date->format('Y-m-d'))->toBe('2026-11-01')
        ->and($check->provider_generations)->toBe(3)
        ->and($check->provider_cost_nanodollars->toInt())->toBe(169_080_000)
        ->and($check->recorded_cost_nanodollars->toInt())->toBe(100_000_000)
        ->and($check->drift_nanodollars->toInt())->toBe(69_080_000)
        ->and($check->provider_tokens)->toBe([
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
        ])
        ->and($check->checked_at->timezone->getName())->toBe('UTC');
});

it('revises a day it has kept before and leaves the first look alone', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 00:20:00', 'UTC'));
    (new UsageCheckRecorder)([reconciledDay()]);

    // A restated bill or a backfilled ledger is the ordinary case, and the row has to be able to change
    // its mind. `created_at` may not: it is when this day was first reconciled, which is the one fact a
    // second run cannot overwrite.
    $this->travelTo(CarbonImmutable::parse('2026-12-11 00:20:00', 'UTC'));
    expect((new UsageCheckRecorder)([reconciledDay([
        'recorded_cost_nanodollars' => 169_080_000,
        'drift_nanodollars' => 0,
    ])]))->toBe(1);

    $check = UsageCheck::query()->sole();

    expect(UsageCheck::query()->count())->toBe(1)
        ->and($check->drift_nanodollars->toInt())->toBe(0)
        ->and($check->created_at->format('Y-m-d H:i:s'))->toBe('2026-12-10 00:20:00')
        ->and($check->checked_at->format('Y-m-d H:i:s'))->toBe('2026-12-11 00:20:00');
});

it('leaves a day the provider never mentioned without token counts', function () {
    (new UsageCheckRecorder)([reconciledDay([
        'date' => '2026-11-03',
        'generations' => 0,
        'provider_tokens' => null,
        'provider_cost_nanodollars' => 0,
        'recorded_cost_nanodollars' => 25_000_000,
        'drift_nanodollars' => -25_000_000,
    ])]);

    // A map of zeros would say the provider billed the day and it came free. Null says it said nothing,
    // and the negative drift beside it is what the admin is meant to notice.
    $check = UsageCheck::query()->sole();

    expect($check->provider_tokens)->toBeNull()
        ->and($check->drift_nanodollars->toInt())->toBe(-25_000_000);
});

it('writes nothing for a comparison that had no second side', function () {
    expect((new UsageCheckRecorder)([]))->toBe(0)
        ->and(UsageCheck::query()->count())->toBe(0);
});
