<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Ai\AiManager;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Responses\ImageResponse;
use PromptEdit\Pixelforge\Contracts\ObservesTerminalGeneration;
use PromptEdit\Pixelforge\Contracts\ProvidesRetryAfterSeconds;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeGeneration;
use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;
use PromptEdit\Pixelforge\Exceptions\PixelforgeGenerationFailed;
use PromptEdit\Pixelforge\Exceptions\PixelforgeTimedOutWaitingForGeneration;
use PromptEdit\Pixelforge\Exceptions\PixelforgeValidationFailed;
use PromptEdit\Pixelforge\Gateway\PixelforgeImageGateway;
use PromptEdit\Pixelforge\Models\PixelforgeOutbound;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The gateway is where an asynchronous provider meets a synchronous contract.
 *
 * `Laravel\Ai` expects one call to return an image; Pixelforge returns a generation id and finishes
 * the picture some seconds later. Everything in this file is about that seam: the submit body has to
 * be the documented five keys, the wait has to stay interruptible by the webhook path of Phase 3,
 * and the money decisions have to be visible - a reference image Pixelforge would have to fetch and
 * bill 765 input-image tokens for is refused before any request goes out, and a generation that ran
 * but timed out locally must not be resubmitted as if nothing had been charged.
 */
function pngBytes(): string
{
    return "\x89PNG\r\n\x1a\n" . str_repeat('p', 24);
}

/**
 * A scripted provider: the submit answers with the queued object, every poll walks $states, and the
 * signed image url serves a few bytes of png (or whatever $image says).
 *
 * @param  list<string>  $states
 */
function pixelforgeApi(array $states = ['generation_succeeded'], string $image = 'png'): Closure
{
    return function (Request $request) use ($states, $image) {
        static $poll = 0;

        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($request->method() === 'POST' && str_ends_with($path, '/generations')) {
            return Http::response(PixelforgeFixture::raw('generation_queued'), 202);
        }

        if (str_contains($path, '/images/')) {
            return $image === 'png'
                ? Http::response(pngBytes(), 200, ['Content-Type' => 'image/png'])
                : Http::response($image, 404);
        }

        $fixture = $states[min($poll, count($states) - 1)] ?? 'generation_succeeded';
        $poll++;

        return Http::response(PixelforgeFixture::raw($fixture), 200);
    };
}

/**
 * An observer that records what the gateway handed over, so a test can prove the settlement seam
 * saw the authoritative DTO rather than a re-parsed webhook.
 */
function recordingObserver(): object
{
    return new class implements ObservesTerminalGeneration
    {
        /** @var list<PixelforgeGeneration> */
        public array $seen = [];

        public function observe(PixelforgeGeneration $generation): void
        {
            $this->seen[] = $generation;
        }
    };
}

beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());

    Sleep::fake();

    $this->provider = app(AiManager::class)->instance('pixelforge');
    $this->gateway = app(PixelforgeImageGateway::class);
});

it('submits, waits for the terminal state and returns an sdk image response', function () {
    Http::fake(pixelforgeApi(['generation_queued', 'generation_succeeded']));

    $response = $this->gateway->generateImage(
        provider: $this->provider,
        model: 'pixelforge-image-1',
        prompt: 'A lighthouse on a cliff at dawn, oil painting',
        size: '1536x1024',
        quality: 'high',
        providerOptions: ['idempotency_key' => 'generation:1042'],
    );

    expect($response)->toBeInstanceOf(ImageResponse::class)
        ->and($response->images)->toHaveCount(1)
        ->and($response->firstImage()->content())->toBe(pngBytes())
        ->and($response->firstImage()->mime())->toBe('image/png')
        ->and($response->meta->provider)->toBe('pixelforge')
        ->and($response->meta->model)->toBe('pixelforge-image-1')
        ->and($response->usage->inputTokens)->toBe(777)
        ->and($response->usage->outputTokens)->toBe(6_450)
        ->and($response->usage->reasoningTokens)->toBe(3_184)
        ->and($response->usage->imageInputTokens)->toBe(765)
        // The raw response is the poll that ended the wait, not the png download.
        ->and($response->raw)->not->toBeNull()
        ->and($response->raw->json('status'))->toBe('succeeded');

    // It polled until the second answer was terminal, slept once between the two, and then fetched
    // the image while the signed url was still alive.
    Sleep::assertSleptTimes(1);

    expect(PixelforgeOutbound::pluck('kind')
        ->map(fn (PixelforgeOutboundKind $kind): string => $kind->value)
        ->all()
    )->toBe([
        'generation_create',
        'generation_retrieve',
        'generation_retrieve',
        'image_download',
    ]);
});

it('posts the documented body and nothing the provider would 422 on', function () {
    Http::fake(pixelforgeApi());

    $this->gateway->generateImage(
        provider: $this->provider,
        model: 'pixelforge-image-1',
        prompt: 'A lighthouse on a cliff at dawn, oil painting',
        size: '1024x1536',
        quality: 'medium',
        attachments: [Image::fromUrl('https://example.com/style.png')],
        providerOptions: [
            'metadata' => ['order_id' => '1042'],
            'idempotency_key' => 'generation:1042',
            'temperature' => 0.7,
        ],
    );

    Http::assertSent(function (Request $request) {
        if ($request->method() !== 'POST') {
            return true;
        }

        return $request->url() === 'https://pixelforge.test/v1/generations'
            && $request->data() === [
                'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
                'size' => '1024x1536',
                'quality' => 'medium',
                'reference_images' => ['https://example.com/style.png'],
                'metadata' => ['order_id' => '1042'],
            ]
            && $request->header('Idempotency-Key') === ['generation:1042'];
    });
});

it('refuses an attachment it cannot forward before spending a request', function () {
    Http::fake(pixelforgeApi());

    // Pixelforge takes reference images by url only. Uploading a local file is a different endpoint,
    // and quietly dropping it would bill the user for a picture that is not the one they attached.
    expect(fn () => $this->gateway->generateImage(
        provider: $this->provider,
        model: 'pixelforge-image-1',
        prompt: 'blend with this',
        attachments: [Image::fromPath('/tmp/style.png')],
    ))->toThrow(PixelforgeValidationFailed::class);

    Http::assertNothingSent();
});

it('refuses more reference images than the key allows', function () {
    Http::fake(pixelforgeApi());

    $attachments = array_map(
        fn (int $i): Image => Image::fromUrl("https://example.com/style-{$i}.png"),
        range(1, 5),
    );

    expect(fn () => $this->gateway->generateImage(
        provider: $this->provider,
        model: 'pixelforge-image-1',
        prompt: 'blend with these',
        attachments: $attachments,
    ))->toThrow(PixelforgeValidationFailed::class);

    Http::assertNothingSent();
});

it('raises a generation the provider accepted and then lost', function () {
    Http::fake(pixelforgeApi(['generation_failed']));

    $observer = recordingObserver();
    app()->instance(ObservesTerminalGeneration::class, $observer);
    $this->gateway = app(PixelforgeImageGateway::class);

    try {
        $this->gateway->generateImage(
            provider: $this->provider,
            model: 'pixelforge-image-1',
            prompt: 'A lighthouse on a cliff at dawn, oil painting [fail]',
        );

        $this->fail('a failed generation has to reach the caller as a failure');
    } catch (PixelforgeGenerationFailed $exception) {
        expect($exception->errorCode())->toBe(PixelforgeErrorCode::InternalError)
            ->and($exception->providerMessage())->toStartWith('Something went wrong on our side')
            ->and($exception->providerGenerationId())->toBe('gen_01JC2ZBF5T8V0M3H7X5T9R2B1L');
    }

    // The settlement seam still sees the object, because the provider charged for the attempt.
    expect($observer->seen[0]->id)->toBe('gen_01JC2ZBF5T8V0M3H7X5T9R2B1L')
        ->and($observer->seen[0]->failed())->toBeTrue();
});

it('gives up waiting and leaves the webhook to settle it', function () {
    Http::fake(pixelforgeApi(['generation_queued']));

    try {
        // timeout 0 means the deadline has passed by the time the first poll says "still queued".
        $this->gateway->generateImage(
            provider: $this->provider,
            model: 'pixelforge-image-1',
            prompt: 'A lighthouse on a cliff at dawn, oil painting [slow]',
            timeout: 0,
        );

        $this->fail('an unfinished generation has to be a failure, not an empty response');
    } catch (PixelforgeTimedOutWaitingForGeneration $exception) {
        // Retryable in the "keep waiting" sense, but not failoverable: resubmitting would buy a
        // second generation the user has already paid for.
        expect($exception)->toBeInstanceOf(ProvidesRetryAfterSeconds::class)
            ->and($exception->retryAfterSeconds())->toBeNull()
            // ... and it says which generation is still owed a terminal state.
            ->and($exception->providerGenerationId())->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');
    }

    Sleep::assertSleptTimes(0);

    // It never got as far as fetching an image it does not have yet.
    Http::assertSent(fn (Request $request): bool => ! str_contains(
        (string) parse_url($request->url(), PHP_URL_PATH),
        '/images/',
    ));
});

it('treats an expired image url as a retryable connection failure', function () {
    // The generation succeeded and was charged, so a download that cannot be answered has to look
    // like a transport failure: the settle path is idempotent and a later attempt can fetch the
    // same png.
    Http::fake(pixelforgeApi(
        ['generation_succeeded'],
        image: '{"error":{"type":"invalid_request_error","code":"not_found","message":"Image has expired."}}',
    ));

    expect(fn () => $this->gateway->generateImage(
        provider: $this->provider,
        model: 'pixelforge-image-1',
        prompt: 'A lighthouse on a cliff at dawn, oil painting',
    ))->toThrow(ProviderConnectionException::class);
});

it('hands the settlement observer the terminal object it was built from', function () {
    Http::fake(pixelforgeApi(['generation_succeeded']));

    $observer = recordingObserver();
    app()->instance(ObservesTerminalGeneration::class, $observer);
    $this->gateway = app(PixelforgeImageGateway::class);

    $this->gateway->generateImage(
        provider: $this->provider,
        model: 'pixelforge-image-1',
        prompt: 'A lighthouse on a cliff at dawn, oil painting',
    );

    expect($observer->seen[0])->toBeInstanceOf(PixelforgeGeneration::class)
        ->and($observer->seen[0]->succeeded())->toBeTrue()
        ->and($observer->seen[0]->cost()->toInt())->toBe(305_510_000);
});
