<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Gateway\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgePriceTable;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;
use PromptEdit\Pixelforge\Gateway\Http\PricingHttpClient;
use PromptEdit\Pixelforge\Models\PixelforgeOutbound;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * GET /v1/pricing, the endpoint that decides what every estimate in the app means.
 *
 * The docs list it as unauthenticated, which is the one endpoint where that is not an oversight:
 * finance needs the rate table to answer "what would this cost?" for a signed-out pricing page,
 * and a fetch that requires a key would make that depend on credentials nobody has yet. So this
 * client deliberately sends no Authorization header - and the test says so, because a future
 * refactor that hands it the shared authenticated request would quietly break that page.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());

    $this->pricing = app(PricingHttpClient::class);
});

it('reads the price list without credentials', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    $table = $this->pricing->current();

    expect($table)->toBeInstanceOf(PixelforgePriceTable::class)
        ->and($table->currency)->toBe('usd')
        ->and($table->rates['output_tokens'])->toBe('40.00');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/pricing'
        && $request->method() === 'GET'
        && ! $request->hasHeader('Authorization')
        && $request->header('Accept') === ['application/json']);
});

it('still works when no api key is configured', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    $table = PixelforgeClients::pricing(provider: ['key' => null])->current();

    expect($table->toSnapshot()->outputTokens('high', '1536x1024'))->toBe(6450)
        ->and($table->toSnapshot()->perReferenceImage)->toBe(765);
});

it('carries the rates in the form finance consumes', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    $snapshot = $this->pricing->current()->toSnapshot();

    expect($snapshot->rate('input_text_tokens'))->toBe('5.00')
        ->and($snapshot->rate('reasoning_tokens'))->toBe('12.50');
});

it('records the call as pricing and links it to nothing', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    $this->pricing->current();

    $row = PixelforgeOutbound::sole();

    expect($row->kind)->toBe(PixelforgeOutboundKind::Pricing)
        ->and($row->provider_generation_id)->toBeNull()
        ->and($row->response_status)->toBe(200)
        ->and($row->response_body)->toContain('per_1m_tokens')
        ->and($row->duration_ms)->toBeGreaterThanOrEqual(0);
});
