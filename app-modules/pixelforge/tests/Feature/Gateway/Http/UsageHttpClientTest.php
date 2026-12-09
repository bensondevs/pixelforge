<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Gateway\Http;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeUsageReport;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;
use PromptEdit\Pixelforge\Exceptions\PixelforgeDateRangeTooLong;
use PromptEdit\Pixelforge\Gateway\Http\UsageHttpClient;
use PromptEdit\Pixelforge\Models\PixelforgeOutbound;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * GET /v1/usage, the number the reconciliation command compares the ledger against.
 *
 * The dates have to go out as plain UTC `Y-m-d` strings - a full ISO timestamp would be a
 * different, narrower window than the caller asked for, which is precisely the kind of bug that
 * makes a reconciliation look like a money bug. The window itself gets checked locally, because
 * the documented limit is 92 days and finding that out from a 422 means the request already
 * happened, with the retry and the log row that come with it.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());

    $this->usage = app(UsageHttpClient::class);
});

it('asks for the range as utc dates', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('usage'), 200)]);

    $report = $this->usage->daily(
        CarbonImmutable::parse('2026-11-01 00:00:00+00:00'),
        CarbonImmutable::parse('2026-11-02 23:59:59+00:00'),
    );

    expect($report)->toBeInstanceOf(PixelforgeUsageReport::class)
        ->and($report->startDate)->toBe('2026-11-01')
        ->and($report->endDate)->toBe('2026-11-02')
        ->and($report->total()->cost->toInt())->toBe(169_080_000);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/usage?start_date=2026-11-01&end_date=2026-11-02'
        && $request->header('Authorization') === ['Bearer pk_live_0123456789abcdef']);
});

it('sends a timestamp as the date the caller meant', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('usage'), 200)]);

    $this->usage->daily(CarbonImmutable::parse('2026-11-01 09:30:00+00:00'), CarbonImmutable::parse('2026-11-01 18:00:00+00:00'));

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/usage?start_date=2026-11-01&end_date=2026-11-01');
});

it('refuses a window wider than the documented 92 days before sending anything', function () {
    Http::fake();

    $from = CarbonImmutable::parse('2026-01-01 00:00:00+00:00');

    expect(fn () => $this->usage->daily($from, $from->addDays(92)))
        ->toThrow(PixelforgeDateRangeTooLong::class, '92');

    Http::assertNothingSent();

    expect(PixelforgeOutbound::count())->toBe(0);
});

it('accepts a window that is exactly as wide as the documented limit', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('usage'), 200)]);

    $from = CarbonImmutable::parse('2026-01-01 00:00:00+00:00');

    $this->usage->daily($from, $from->addDays(91));

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/usage?start_date=2026-01-01&end_date=2026-04-02');
});

it('refuses a range that runs backwards', function () {
    Http::fake();

    expect(fn () => $this->usage->daily(
        CarbonImmutable::parse('2026-11-02 00:00:00+00:00'),
        CarbonImmutable::parse('2026-11-01 00:00:00+00:00'),
    ))->toThrow(PixelforgeDateRangeTooLong::class);

    Http::assertNothingSent();
});

it('honours a narrower limit from the module configuration', function () {
    Http::fake();

    expect(fn () => PixelforgeClients::usage(module: ['max_usage_days' => 7])->daily(
        CarbonImmutable::parse('2026-11-01 00:00:00+00:00'),
        CarbonImmutable::parse('2026-11-30 00:00:00+00:00'),
    ))->toThrow(PixelforgeDateRangeTooLong::class);
});

it('records the call as usage', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('usage'), 200)]);

    $this->usage->daily(
        CarbonImmutable::parse('2026-11-01 00:00:00+00:00'),
        CarbonImmutable::parse('2026-11-02 00:00:00+00:00'),
    );

    $row = PixelforgeOutbound::sole();

    expect($row->kind)->toBe(PixelforgeOutboundKind::Usage)
        ->and($row->provider_generation_id)->toBeNull()
        ->and($row->url)->toBe('https://pixelforge.test/v1/usage?start_date=2026-11-01&end_date=2026-11-02');
});
