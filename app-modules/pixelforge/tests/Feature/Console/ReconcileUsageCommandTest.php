<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Console;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PromptEdit\Pixelforge\Contracts\ProvidesRecordedDailyCost;
use PromptEdit\Pixelforge\Models\UsageCheck;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * `pixelforge:reconcile-usage` - what the provider says it billed, against what we said it billed.
 *
 * The provider's account is the only number that can settle an argument about a bill, and the local
 * ledger is the only number a user ever saw. Printing both for the same UTC days is half the command;
 * keeping them is the other half, because a report nobody can read at 00:20 tomorrow is an argument
 * that has to be had with the api again. How the local half is produced is somebody else's business,
 * which is why it arrives through `ProvidesRecordedDailyCost` and why Phase 2 - with no local records
 * to compare yet - still gets a useful report instead of a stub that exits zero.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());
});

/**
 * A stand-in for the ledger Phase 3 binds: nanodollars per UTC day, keyed the way the api keys its rows.
 *
 * @param  array<string, int>  $nanodollarsByDay
 */
function recordedDailyCost(array $nanodollarsByDay): ProvidesRecordedDailyCost
{
    return new class($nanodollarsByDay) implements ProvidesRecordedDailyCost
    {
        /**
         * @param  array<string, int>  $nanodollarsByDay
         */
        public function __construct(private readonly array $nanodollarsByDay) {}

        public function dailyNanodollars(CarbonImmutable $from, CarbonImmutable $to): array
        {
            return $this->nanodollarsByDay;
        }
    };
}

function usageEndpoint(): void
{
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('usage'), 200)]);
}

it('reports the provider totals and admits it has nothing to compare them with', function () {
    usageEndpoint();

    $status = Artisan::call('pixelforge:reconcile-usage');
    $output = Artisan::output();

    // Silence would be the wrong answer: with no local records the provider's numbers are still the
    // truth about what was spent, and claiming a clean reconciliation would be a lie.
    expect($status)->toBe(0)
        ->and($output)->toContain('no local records yet')
        ->and($output)->toContain('0.169080000')
        ->and($output)->toContain('3 generations');
});

it('asks the api for the window it was given', function () {
    usageEndpoint();

    Artisan::call('pixelforge:reconcile-usage', ['--start' => '2026-11-01', '--end' => '2026-11-02']);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/usage'
        . '?start_date=2026-11-01&end_date=2026-11-02');

    expect(Artisan::output())->toContain('2026-11-01');
});

it('defaults to the last thirty utc days', function () {
    usageEndpoint();

    Artisan::call('pixelforge:reconcile-usage');

    $end = CarbonImmutable::now('UTC');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/usage'
        . '?start_date=' . $end->subDays(29)->format('Y-m-d')
        . '&end_date=' . $end->format('Y-m-d'));
});

it('shows the difference once a local ledger is bound', function () {
    usageEndpoint();
    app()->instance(ProvidesRecordedDailyCost::class, recordedDailyCost([
        '2026-11-01' => 100_000_000,
        '2026-11-02' => 0,
    ]));

    $status = Artisan::call('pixelforge:reconcile-usage');
    $output = Artisan::output();

    // 0.169080000 billed, 0.100000000 recorded: the 69,080,000 nanodollars in between are what an
    // admin would be investigating, so the command says so and exits non-zero the way a check does.
    expect($status)->not->toBe(0)
        ->and($output)->toContain('drift')
        ->and($output)->toContain('0.069080000')
        ->and($output)->not->toContain('no local records yet');
});

it('reports no drift when the two sides agree to the nanodollar', function () {
    usageEndpoint();
    app()->instance(ProvidesRecordedDailyCost::class, recordedDailyCost([
        '2026-11-01' => 169_080_000,
        '2026-11-02' => 0,
    ]));

    expect(Artisan::call('pixelforge:reconcile-usage'))->toBe(0)
        ->and(Artisan::output())->toContain('no drift');
});

it('counts a day we recorded but the provider never billed', function () {
    usageEndpoint();
    app()->instance(ProvidesRecordedDailyCost::class, recordedDailyCost([
        '2026-11-01' => 169_080_000,
        '2026-11-02' => 0,
        '2026-11-03' => 25_000_000,
    ]));

    expect(Artisan::call('pixelforge:reconcile-usage'))->not->toBe(0)
        ->and(Artisan::output())->toContain('2026-11-03');
});

it('prints machine readable totals', function () {
    usageEndpoint();
    app()->instance(ProvidesRecordedDailyCost::class, recordedDailyCost(['2026-11-01' => 100_000_000]));

    Artisan::call('pixelforge:reconcile-usage', [
        '--start' => '2026-11-01',
        '--end' => '2026-11-02',
        '--json' => true,
    ]);

    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($payload['start'])->toBe('2026-11-01')
        ->and($payload['end'])->toBe('2026-11-02')
        ->and($payload['local_records'])->toBeTrue()
        ->and($payload['provider']['cost_usd'])->toBe('0.169080000')
        ->and($payload['provider']['generations'])->toBe(3)
        ->and($payload['drift_usd'])->toBe('0.069080000')
        ->and($payload['days'])->toHaveCount(2)
        ->and($payload['days'][0]['date'])->toBe('2026-11-01');
});

it('keeps the comparison it printed, one row per utc day', function () {
    usageEndpoint();
    app()->instance(ProvidesRecordedDailyCost::class, recordedDailyCost([
        '2026-11-01' => 100_000_000,
        '2026-11-02' => 0,
    ]));

    Artisan::call('pixelforge:reconcile-usage', ['--start' => '2026-11-01', '--end' => '2026-11-02']);

    // The numbers written down are the ones on the printed row, in nanodollars rather than in a string
    // somebody would have to re-parse: this table is what an admin report reads when the api is not
    // reachable and the question is about last Tuesday.
    $checks = UsageCheck::query()->orderBy('date')->get();

    expect($checks)->toHaveCount(2)
        ->and($checks[0]->date->format('Y-m-d'))->toBe('2026-11-01')
        ->and($checks[0]->provider_generations)->toBe(3)
        ->and($checks[0]->provider_cost_nanodollars->toInt())->toBe(169_080_000)
        ->and($checks[0]->recorded_cost_nanodollars->toInt())->toBe(100_000_000)
        ->and($checks[0]->drift_nanodollars->toInt())->toBe(69_080_000)
        ->and($checks[0]->provider_tokens)->toBe([
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
        ])
        ->and($checks[1]->drift_nanodollars->toInt())->toBe(0)
        ->and($checks[0]->checked_at->timezone->getName())->toBe('UTC');
});

it('revises a day it has already reported on instead of appending a second opinion', function () {
    usageEndpoint();

    $window = ['--start' => '2026-11-01', '--end' => '2026-11-02'];

    app()->instance(ProvidesRecordedDailyCost::class, recordedDailyCost(['2026-11-01' => 100_000_000]));
    Artisan::call('pixelforge:reconcile-usage', $window);

    // A provider that restates a day, or a ledger that gets backfilled, is the normal case: the api can
    // revise a usage row and this side only learns the truth when somebody else writes it. Two rows for
    // one day would make every report that sums this table wrong, silently.
    app()->instance(ProvidesRecordedDailyCost::class, recordedDailyCost(['2026-11-01' => 169_080_000]));
    Artisan::call('pixelforge:reconcile-usage', $window);

    $check = UsageCheck::query()->whereDate('date', '2026-11-01')->sole();

    expect(UsageCheck::query()->count())->toBe(2)
        ->and($check->recorded_cost_nanodollars->toInt())->toBe(169_080_000)
        ->and($check->drift_nanodollars->toInt())->toBe(0);
});

it('writes nothing when it had no second number to compare with', function () {
    usageEndpoint();
    app()->instance(ProvidesRecordedDailyCost::class, recordedDailyCost([]));

    Artisan::call('pixelforge:reconcile-usage', ['--start' => '2026-11-01', '--end' => '2026-11-02']);

    // A row of zeros is a claim that the two sides agreed, and it is indistinguishable from the claim
    // that nothing was ever recorded. The command prints that difference; the table has to keep it.
    expect(UsageCheck::query()->count())->toBe(0);
});

it('keeps a day the provider never billed as the negative drift it is', function () {
    usageEndpoint();
    app()->instance(ProvidesRecordedDailyCost::class, recordedDailyCost([
        '2026-11-01' => 169_080_000,
        '2026-11-03' => 25_000_000,
    ]));

    Artisan::call('pixelforge:reconcile-usage', ['--start' => '2026-11-01', '--end' => '2026-11-03']);

    // Zero and not-mentioned are different facts, and only one of them can be told with a row: this day
    // says we charged somebody for a picture Pixelforge's bill does not contain.
    $check = UsageCheck::query()->whereDate('date', '2026-11-03')->sole();

    expect($check->provider_generations)->toBe(0)
        ->and($check->provider_cost_nanodollars->toInt())->toBe(0)
        ->and($check->provider_tokens)->toBeNull()
        ->and($check->drift_nanodollars->toInt())->toBe(-25_000_000);
});

it('refuses a window the api would refuse, before asking for it', function () {
    usageEndpoint();

    $status = Artisan::call('pixelforge:reconcile-usage', ['--start' => '2020-01-01']);

    expect($status)->not->toBe(0)
        ->and(Artisan::output())->toContain('92');

    Http::assertNothingSent();
});

it('refuses an option that is not a date', function () {
    usageEndpoint();

    // Not a relative phrase either: a window the command guessed at would report on dates nobody
    // asked for, which is the one thing a reconciliation is not allowed to do.
    $status = Artisan::call('pixelforge:reconcile-usage', ['--start' => 'not-a-date']);

    expect($status)->not->toBe(0)
        ->and(Artisan::output())->toContain('start');

    Http::assertNothingSent();
});
