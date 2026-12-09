<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\DataTransferObjects;

use Carbon\CarbonImmutable;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeUsageReport;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;

/**
 * GET /v1/usage, the provider's own account of what it billed per UTC day.
 *
 * This is the number the admin report is reconciled against, so the nine-decimal
 * `cost_usd` strings have to arrive unrounded. A float anywhere in here would make the
 * reconciliation drift and the whole exercise meaningless.
 */
it('keeps the range it was asked for', function () {
    $report = PixelforgeUsageReport::fromPayload(PixelforgeFixture::payload('usage'));

    expect($report->startDate)->toBe('2026-11-01')
        ->and($report->endDate)->toBe('2026-11-02')
        ->and($report->days)->toHaveCount(2);
});

it('carries the exact amount the provider billed', function () {
    $report = PixelforgeUsageReport::fromPayload(PixelforgeFixture::payload('usage'));

    expect($report->days[0]->cost->toUsdString(9))->toBe('0.169080000')
        ->and($report->days[0]->cost->toInt())->toBe(169_080_000)
        ->and($report->days[1]->cost->isZero())->toBeTrue()
        ->and($report->total()->cost->toInt())->toBe(169_080_000);
});

it('reads the days as dates rather than strings', function () {
    $report = PixelforgeUsageReport::fromPayload(PixelforgeFixture::payload('usage'));

    expect($report->days[0]->date)->toBeInstanceOf(CarbonImmutable::class)
        ->and($report->days[0]->date?->format('Y-m-d'))->toBe('2026-11-01');
});

it('sums the days when the payload left the total out', function () {
    $payload = PixelforgeFixture::payload('usage');
    unset($payload['total']);

    $report = PixelforgeUsageReport::fromPayload($payload);

    expect($report->total()->generations)->toBe(3)
        ->and($report->total()->cost->toInt())->toBe(169_080_000);
});
