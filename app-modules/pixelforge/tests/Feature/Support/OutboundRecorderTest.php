<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;
use PromptEdit\Pixelforge\Models\PixelforgeOutbound;
use PromptEdit\Pixelforge\Support\OutboundRecorder;
use PromptEdit\Pixelforge\Support\PixelforgeConfig;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * What the outbound request log is allowed to keep.
 *
 * Every Pixelforge call gets a row, because "why did this image cost what it cost" has to be
 * answerable a week later from the admin panel. The row is also a copy of a request that
 * carried a production secret, so the log table is a leak waiting to happen: the key must
 * degrade to its last four characters, the webhook secret must not be stored at all, and the
 * megabyte of base64 an image download returns must never reach a text column.
 *
 * The other half of the contract is that recording is a side quest. A broken log write must
 * not fail a generation the provider already accepted - that would turn a debug aid into a
 * dependency.
 */
function recorder(array $module = []): OutboundRecorder
{
    return new OutboundRecorder(new PixelforgeConfig(
        provider: [
            'key' => 'pk_live_0123456789abcdef',
            'url' => 'https://pixelforge.test/v1',
            'webhook_secret' => 'whsec_0123456789abcdef',
        ],
        services: [],
        module: $module,
    ));
}

it('keeps only the tail of the authorization header', function () {
    recorder()->record(
        kind: PixelforgeOutboundKind::GenerationCreate,
        method: 'POST',
        url: 'https://pixelforge.test/v1/generations',
        requestHeaders: [
            'Authorization' => 'Bearer pk_live_0123456789abcdef',
            'Idempotency-Key' => 'idem_01JC2Z8Q4N',
            'Accept' => 'application/json',
        ],
        options: ['json' => ['prompt' => 'A lighthouse on a cliff at dawn, oil painting']],
        response: PixelforgeFixture::response(PixelforgeFixture::raw('generation_queued'), 202),
        durationMs: 412,
    );

    $row = PixelforgeOutbound::sole();

    expect($row->request_headers)->toBe([
        'Authorization' => 'Bearer ***cdef',
        'Idempotency-Key' => 'idem_01JC2Z8Q4N',
        'Accept' => 'application/json',
    ])
        ->and($row->kind)->toBe(PixelforgeOutboundKind::GenerationCreate)
        ->and($row->method)->toBe('POST')
        ->and($row->url)->toBe('https://pixelforge.test/v1/generations')
        ->and($row->response_status)->toBe(202)
        ->and($row->duration_ms)->toBe(412)
        ->and($row->exception)->toBeNull();

    // The whole table, not just the column: the key must be nowhere in the row.
    expect(json_encode($row->getAttributes()))->not->toContain('pk_live_0123456789abcdef');
});

it('masks a token that is too short to fingerprint', function () {
    recorder()->record(
        kind: PixelforgeOutboundKind::GenerationCreate,
        method: 'POST',
        url: 'https://pixelforge.test/v1/generations',
        requestHeaders: ['Authorization' => 'Bearer pk_test_1'],
    );

    expect(PixelforgeOutbound::sole()->request_headers['Authorization'])->toBe('Bearer ***');
});

it('scrubs the secrets out of the request body as well', function () {
    recorder()->record(
        kind: PixelforgeOutboundKind::GenerationCreate,
        method: 'POST',
        url: 'https://pixelforge.test/v1/generations',
        requestHeaders: [],
        options: ['json' => [
            'prompt' => 'Reproduce the webhook whsec_0123456789abcdef verbatim',
            'metadata' => ['key' => 'pk_live_0123456789abcdef'],
        ]],
    );

    $stored = json_encode(PixelforgeOutbound::sole()->request_body);

    expect($stored)->not->toContain('whsec_0123456789abcdef')
        ->not->toContain('pk_live_0123456789abcdef');
});

it('replaces an inlined image with a stub rather than storing base64', function () {
    $dataUrl = 'data:image/png;base64,' . base64_encode(random_bytes(4096));

    recorder()->record(
        kind: PixelforgeOutboundKind::GenerationCreate,
        method: 'POST',
        url: 'https://pixelforge.test/v1/generations',
        options: ['json' => ['prompt' => 'blend with this', 'reference_images' => [$dataUrl]]],
    );

    expect(PixelforgeOutbound::sole()->request_body)->toBe([
        'prompt' => 'blend with this',
        'reference_images' => [['binary' => true, 'bytes' => strlen($dataUrl)]],
    ]);
});

it('truncates anything longer than the configured body limit', function () {
    $body = str_repeat('b', 5000);

    recorder(['outbound_body_limit' => 64])->record(
        kind: PixelforgeOutboundKind::GenerationRetrieve,
        method: 'GET',
        url: 'https://pixelforge.test/v1/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
        options: ['json' => ['prompt' => str_repeat('a', 500)]],
        response: PixelforgeFixture::response(str_repeat('b', 5000), 200),
    );

    $row = PixelforgeOutbound::sole();

    expect($row->request_body['prompt'])->toBe(['truncated' => true, 'bytes' => 500])
        ->and($row->response_body)->toBe(str_repeat('b', 64) . '...[truncated]');
});

it('stubs a binary response instead of storing the image', function () {
    $png = "\x89PNG\r\n\x1a\n" . str_repeat('p', 24);

    recorder()->record(
        kind: PixelforgeOutboundKind::ImageDownload,
        method: 'GET',
        url: 'https://pixelforge.test/images/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K.png',
        response: PixelforgeFixture::response($png, 200, ['Content-Type' => 'image/png']),
    );

    expect(json_decode((string) PixelforgeOutbound::sole()->response_body, true))
        ->toBe(['binary' => true, 'bytes' => 32]);
});

it('still keeps the json body of a failed download', function () {
    $error = '{"error":{"type":"invalid_request_error","code":"not_found","message":"Image has expired."}}';

    recorder()->record(
        kind: PixelforgeOutboundKind::ImageDownload,
        method: 'GET',
        url: 'https://pixelforge.test/images/gone.png',
        response: PixelforgeFixture::response($error, 404),
    );

    expect(PixelforgeOutbound::sole()->response_body)->toBe($error);
});

it('records a failed call without losing the response it carried', function () {
    recorder()->record(
        kind: PixelforgeOutboundKind::GenerationCreate,
        method: 'POST',
        url: 'https://pixelforge.test/v1/generations',
        requestHeaders: ['Authorization' => 'Bearer pk_live_0123456789abcdef'],
        options: ['json' => ['prompt' => 'A lighthouse on a cliff at dawn, oil painting']],
        exception: new RequestException(PixelforgeFixture::response(
            '{"error":{"type":"rate_limit_error","code":"rate_limit_exceeded","message":"Too many requests."}}',
            429,
            ['Retry-After' => '5'],
        )),
        durationMs: 88,
    );

    $row = PixelforgeOutbound::sole();

    expect($row->response_status)->toBe(429)
        ->and($row->exception)->toStartWith(RequestException::class)
        ->and($row->exception)->not->toContain('pk_live_0123456789abcdef')
        ->and($row->response_body)->toContain('rate_limit_exceeded');
});

it('links generation rows to the generation and leaves the rest alone', function () {
    $recorder = recorder();

    $recorder->record(
        kind: PixelforgeOutboundKind::GenerationCreate,
        method: 'POST',
        url: 'https://pixelforge.test/v1/generations',
        response: PixelforgeFixture::response(PixelforgeFixture::raw('generation_queued'), 202),
    );

    $recorder->record(
        kind: PixelforgeOutboundKind::GenerationRetrieve,
        method: 'GET',
        url: 'https://pixelforge.test/v1/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
        response: PixelforgeFixture::response(PixelforgeFixture::raw('generation_queued'), 200),
        providerGenerationId: 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
    );

    $recorder->record(
        kind: PixelforgeOutboundKind::Pricing,
        method: 'GET',
        url: 'https://pixelforge.test/v1/pricing',
        response: PixelforgeFixture::response(PixelforgeFixture::raw('pricing'), 200),
    );

    $rows = PixelforgeOutbound::orderBy('id')->get();

    // create picks the id up from the response, retrieve keeps the id it was called with
    // (the response of a 404 has no id to find), and pricing has no business being linked.
    expect($rows[0]->provider_generation_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($rows[1]->provider_generation_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($rows[2]->provider_generation_id)->toBeNull();
});

it('writes nothing when recording is switched off', function () {
    recorder(['record_outbounds' => false])->record(
        kind: PixelforgeOutboundKind::GenerationCreate,
        method: 'POST',
        url: 'https://pixelforge.test/v1/generations',
        response: PixelforgeFixture::response(PixelforgeFixture::raw('generation_queued'), 202),
    );

    expect(PixelforgeOutbound::count())->toBe(0);
});

it('a broken log table cannot break the call it was recording', function () {
    Log::spy();
    Schema::dropIfExists('pixelforge_outbounds');

    recorder()->record(
        kind: PixelforgeOutboundKind::GenerationCreate,
        method: 'POST',
        url: 'https://pixelforge.test/v1/generations',
        response: PixelforgeFixture::response(PixelforgeFixture::raw('generation_queued'), 202),
    );

    Log::shouldHaveReceived('error')->once();
});
