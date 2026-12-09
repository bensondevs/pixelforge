<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\RecordedDailyGenerationCost;
use PromptEdit\Pixelforge\Contracts\ProvidesRecordedDailyCost;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The local half of `pixelforge:reconcile-usage`, which until now had nothing to compare against.
 *
 * The command was written in Phase 2 against `ProvidesRecordedDailyCost` and bound to a null object
 * that honestly reported "nothing recorded". The generations module owns the table that makes the
 * sentence false, so it owns the query - and the two sides only line up if this one groups the same
 * way the api does: by UTC day, keyed `Y-m-d`, with a day that has no rows left out instead of being
 * reported as zero. A fabricated zero is indistinguishable from "the provider billed us and we wrote
 * nothing down", which is the exact drift the command exists to catch.
 *
 * The summed column is `provider_cost_nanodollars`, not `charged_cents`: the provider's number has to
 * be compared with the provider's number. The markup this app adds on top is a pricing decision, and
 * reconciling it against a bill would report a difference on every single day, forever.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', [
        'driver' => 'pixelforge',
        'key' => 'pk_test_0123456789abcdef',
        'url' => 'https://pixelforge.test/v1',
        'webhook_secret' => 'whsec_test_0123456789abcdef',
        'model' => 'pixelforge-image-1',
    ]);
});

/**
 * `GET /v1/usage` for two days: three generations on the first, none on the second.
 *
 * Written out here rather than read from the pixelforge module's fixtures, for the reason
 * `GenerationPayload` spells out: this module's contract is the wire format, and a borrowed fixture
 * would keep passing while the documented shape drifted.
 *
 * @return array<string, mixed>
 */
function usageReport(): array
{
    return [
        'object' => 'usage',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-02',
        'data' => [
            [
                'date' => '2026-11-01',
                'generations' => 3,
                'input_text_tokens' => 41,
                'input_image_tokens' => 0,
                'output_tokens' => 3_300,
                'reasoning_tokens' => 2_950,
                'cost_usd' => '0.169080000',
            ],
            [
                'date' => '2026-11-02',
                'generations' => 0,
                'input_text_tokens' => 0,
                'input_image_tokens' => 0,
                'output_tokens' => 0,
                'reasoning_tokens' => 0,
                'cost_usd' => '0.000000000',
            ],
        ],
        'total' => [
            'generations' => 3,
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3_300,
            'reasoning_tokens' => 2_950,
            'cost_usd' => '0.169080000',
        ],
    ];
}

/**
 * A finished, billed generation the provider says cost `$nanodollars` on the utc day `$day`.
 */
function billedOn(string $day, int $nanodollars): Generation
{
    return Generation::factory()->succeeded()->create([
        'completed_at' => "{$day} 14:03:29",
        'provider_cost_nanodollars' => NanoMoney::of($nanodollars),
    ]);
}

it('sums what the provider billed, per utc day, in the shape the command can diff', function () {
    billedOn('2026-11-01', 100_000_000);
    billedOn('2026-11-01', 69_080_000);
    billedOn('2026-11-03', 5_000_000);

    $days = app(RecordedDailyGenerationCost::class)
        ->dailyNanodollars(CarbonImmutable::parse('2026-11-01', 'UTC'), CarbonImmutable::parse('2026-11-02', 'UTC'));

    // Two rows on one day become one entry, the day outside the window is absent rather than zero, and
    // the sum is the provider's nanodollars - so `array_diff_key` against the api's rows finds nothing
    // except a genuine disagreement.
    expect($days)->toBe([
        '2026-11-01' => 169_080_000,
    ]);
});

it('leaves a generation that never finished out of the total, because nothing was ever billed for it', function () {
    // A running row carries no provider cost, and the day it was started must not pick up a guess: an
    // in-progress generation counted as spend would look like drift on the busiest day of the month.
    Generation::factory()->create([
        'status' => GenerationStatus::Processing,
        'completed_at' => null,
        'created_at' => CarbonImmutable::parse('2026-11-01 09:00:00', 'UTC'),
        'provider_cost_nanodollars' => NanoMoney::of(50_000_000),
    ]);

    billedOn('2026-11-01', 169_080_000);

    expect(app(RecordedDailyGenerationCost::class)
        ->dailyNanodollars(CarbonImmutable::parse('2026-11-01', 'UTC'), CarbonImmutable::parse('2026-11-01', 'UTC')))
        ->toBe(['2026-11-01' => 169_080_000]);
});

it('claims the local half of the seam the reconcile command was written against', function () {
    expect(app(ProvidesRecordedDailyCost::class))->toBeInstanceOf(RecordedDailyGenerationCost::class);
});

it('finishes the comparison the command could only half make, and calls it a clean reconciliation', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(usageReport(), 200)]);

    billedOn('2026-11-01', 100_000_000);
    billedOn('2026-11-01', 69_080_000);

    $status = Artisan::call('pixelforge:reconcile-usage', [
        '--start' => '2026-11-01',
        '--end' => '2026-11-02',
    ]);

    $output = Artisan::output();

    expect($status)->toBe(0)
        ->and($output)->toContain('no drift')
        ->and($output)->not->toContain('no local records yet');
});

it('turns an unrecorded bill into a non-zero exit, which is the only thing a scheduled check can act on', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(usageReport(), 200)]);

    // The provider billed 0.169080000 on the first of November; this installation wrote down 0.100000000.
    // The 69,080,000 nanodollars in between are a generation whose cost never reached a row - the hole
    // a webhook can leave, and the reason the local half had to stop reporting nothing.
    billedOn('2026-11-01', 100_000_000);

    $status = Artisan::call('pixelforge:reconcile-usage', [
        '--start' => '2026-11-01',
        '--end' => '2026-11-02',
        '--json' => true,
    ]);

    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($status)->not->toBe(0)
        ->and($payload['local_records'])->toBeTrue()
        ->and($payload['recorded']['cost_usd'])->toBe('0.100000000')
        ->and($payload['drift_usd'])->toBe('0.069080000');
});

it('says so when a day has records on one side only, rather than matching a blank against a zero', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(usageReport(), 200)]);

    billedOn('2026-11-01', 169_080_000);
    billedOn('2026-11-02', 25_000_000);

    // The provider's second day is empty, so a local row there is the loudest kind of drift: this app
    // charged a user for something Pixelforge says never happened.
    $status = Artisan::call('pixelforge:reconcile-usage', [
        '--start' => '2026-11-01',
        '--end' => '2026-11-02',
        '--json' => true,
    ]);

    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($status)->not->toBe(0)
        ->and($payload['days'][1]['date'])->toBe('2026-11-02')
        ->and($payload['days'][1]['recorded_cost_usd'])->toBe('0.025000000')
        ->and($payload['days'][1]['drift_usd'])->toBe('-0.025000000');
});
