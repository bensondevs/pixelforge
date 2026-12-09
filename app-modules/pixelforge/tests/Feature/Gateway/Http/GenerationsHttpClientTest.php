<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Gateway\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeGenerationPage;
use PromptEdit\Pixelforge\Enums\PixelforgeGenerationStatus;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;
use PromptEdit\Pixelforge\Exceptions\PixelforgeNotConfigured;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
use PromptEdit\Pixelforge\Models\PixelforgeOutbound;
use PromptEdit\Pixelforge\Support\OutboundRecorder;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * POST /v1/generations and its read siblings, against a faked provider.
 *
 * These are the only lines of the integration that talk to Pixelforge, so they are where the
 * documented shape has to be honoured exactly: the create body carries the five documented
 * keys and nothing else (a stray `model` is not a documented field, and the model is configured
 * rather than per-request), `Idempotency-Key` has to ride on the submit because a retried job
 * must replay instead of double-billing, and the pre-signed image URL has to be fetched as-is,
 * without the API credentials attached to a host that need not be the API host at all.
 *
 * The outbound log assertions live here rather than only in the recorder's own test because the
 * interesting question is what the *client* hands over: the final absolute URL including the
 * query string, and which generation the call was about.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());

    $this->generations = app(GenerationsHttpClient::class);
});

it('is wired into the container as one scoped client per request', function () {
    expect(app(GenerationsHttpClient::class))->toBeInstanceOf(GenerationsHttpClient::class)
        ->and(app(OutboundRecorder::class))->toBe(app(OutboundRecorder::class));
});

it('posts exactly the documented body keys', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('generation_queued'), 202)]);

    $this->generations->create([
        'model' => 'pixelforge-image-1',
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/style.png'],
        'metadata' => ['order_id' => '1042'],
        'n' => 2,
    ], 'idem_01JC2Z8Q4N');

    Http::assertSent(fn (Request $request): bool => $request->data() === [
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/style.png'],
        'metadata' => ['order_id' => '1042'],
    ]);
});

it('leaves out the optional keys the caller did not set', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('generation_queued'), 202)]);

    $this->generations->create(['prompt' => 'A red fox', 'model' => 'pixelforge-image-1'], 'idem_02');

    Http::assertSent(fn (Request $request): bool => $request->data() === ['prompt' => 'A red fox']);
});

it('authenticates the submit and pins it to an idempotency key', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('generation_queued'), 202)]);

    $this->generations->create(['prompt' => 'A red fox'], 'idem_03');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/generations'
        && $request->method() === 'POST'
        && $request->header('Authorization') === ['Bearer pk_live_0123456789abcdef']
        && $request->header('Idempotency-Key') === ['idem_03']
        && $request->header('Accept') === ['application/json']);
});

it('hands back the generation the provider queued', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('generation_queued'), 202)]);

    $generation = $this->generations->create(['prompt' => 'A red fox'], 'idem_04');

    expect($generation)->toBeInstanceOf(PixelforgeGeneration::class)
        ->and($generation->id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($generation->status)->toBe(PixelforgeGenerationStatus::Queued)
        ->and($generation->isTerminal())->toBeFalse();
});

it('retrieves one generation by its provider id', function () {
    Http::fake([
        'https://pixelforge.test/v1/generations/gen_*' => Http::response(PixelforgeFixture::raw('generation_succeeded'), 200),
    ]);

    $generation = $this->generations->retrieve('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

    expect($generation->succeeded())->toBeTrue()
        ->and($generation->cost()->toUsdString(9))->toBe('0.305510000');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://pixelforge.test/v1/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

    $row = PixelforgeOutbound::sole();

    expect($row->kind)->toBe(PixelforgeOutboundKind::GenerationRetrieve)
        ->and($row->provider_generation_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($row->request_headers['Authorization'])->toBe('Bearer ***cdef');
});

it('lists generations with the documented filters', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('generation_list'), 200)]);

    $page = $this->generations->list(['status' => 'queued', 'limit' => 2]);

    expect($page)->toBeInstanceOf(PixelforgeGenerationPage::class)
        ->and($page->data)->toHaveCount(2)
        ->and($page->hasMore)->toBeTrue()
        ->and($page->nextCursor)->toBe('cur_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/generations?status=queued&limit=2');
});

it('passes the cursor back untouched for the next page', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('generation_list'), 200)]);

    $this->generations->list(['cursor' => 'cur_01JC2Z8Q4N6V0M3H7X5T9R2B1K', 'limit' => 50]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/generations?cursor=cur_01JC2Z8Q4N6V0M3H7X5T9R2B1K&limit=50');

    expect(PixelforgeOutbound::sole()->url)->toBe('https://pixelforge.test/v1/generations?cursor=cur_01JC2Z8Q4N6V0M3H7X5T9R2B1K&limit=50');
});

it('drops a filter the api does not take', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('generation_list'), 200)]);

    $this->generations->list(['model' => 'pixelforge-image-1', 'status' => 'queued']);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/generations?status=queued');
});

it('asks for a bare list when no filter survives', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('generation_list'), 200)]);

    $this->generations->list(['model' => 'pixelforge-image-1']);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/generations');
});

it('downloads the bytes from the signed url without the api credentials', function () {
    $png = "\x89PNG\r\n\x1a\n" . str_repeat('p', 24);
    $url = 'https://cdn.test/images/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K.png?expires=1762351409&signature=abc123';

    Http::fake(['https://cdn.test/*' => Http::response($png, 200, ['Content-Type' => 'image/png'])]);

    expect($this->generations->download($url))->toBe($png);

    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->method() === 'GET'
        && ! $request->hasHeader('Authorization'));

    $row = PixelforgeOutbound::sole();

    expect($row->kind)->toBe(PixelforgeOutboundKind::ImageDownload)
        ->and($row->url)->toBe($url)
        ->and($row->request_headers)->toBe([])
        ->and($row->request_body)->toBeNull()
        ->and($row->provider_generation_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and(json_decode((string) $row->response_body, true))->toBe(['binary' => true, 'bytes' => 32]);
});

it('records one row per call, in the order they happened', function () {
    Http::fake([
        'https://pixelforge.test/*' => Http::sequence()
            ->push(PixelforgeFixture::raw('generation_queued'), 202)
            ->push(PixelforgeFixture::raw('generation_succeeded'), 200)
            ->push(PixelforgeFixture::raw('generation_list'), 200),
    ]);

    $this->generations->create(['prompt' => 'A red fox'], 'idem_05');
    $this->generations->retrieve('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');
    $this->generations->list(['limit' => 10]);

    expect(PixelforgeOutbound::orderBy('id')
        ->get()
        ->map(fn (PixelforgeOutbound $row): string => $row->kind->value)
        ->all())
        ->toBe([
            'generation_create',
            'generation_retrieve',
            'generation_list',
        ]);
});

it('still calls the provider when recording is switched off', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('generation_queued'), 202)]);

    $client = PixelforgeClients::generations(module: ['record_outbounds' => false]);

    expect($client->create(['prompt' => 'A red fox'], 'idem_06')->id)
        ->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

    expect(PixelforgeOutbound::count())->toBe(0);
});

it('refuses to call the provider without an api key', function () {
    Http::fake();

    expect(fn () => PixelforgeClients::generations(provider: ['key' => null])->create(['prompt' => 'A red fox'], 'idem_07'))
        ->toThrow(PixelforgeNotConfigured::class);

    Http::assertNothingSent();
});
