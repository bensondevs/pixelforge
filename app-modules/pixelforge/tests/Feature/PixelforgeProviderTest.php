<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Ai\AiManager;
use Laravel\Ai\Image;
use Laravel\Ai\Responses\ImageResponse;
use PromptEdit\Pixelforge\Exceptions\PixelforgeGenerationFailed;
use PromptEdit\Pixelforge\Gateway\PixelforgeImageGateway;
use PromptEdit\Pixelforge\PixelforgeProvider;
use PromptEdit\Pixelforge\Support\PixelforgeConfig;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The provider is the SDK's whole view of Pixelforge.
 *
 * Nothing here re-tests the wire - the gateway suite owns that. What would break silently if this
 * file did not exist is the registration itself: `config/ai.php` naming a driver the module forgot
 * to declare, a fluent `->landscape()` that reaches Pixelforge as the string `3:2`, or a default
 * model that leaks into a request body the provider would 422 on.
 */
function providerApi(array $states = ['generation_queued', 'generation_succeeded']): Closure
{
    return function (Request $request) use ($states) {
        static $poll = 0;

        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($request->method() === 'POST' && str_ends_with($path, '/generations')) {
            return Http::response(PixelforgeFixture::raw('generation_queued'), 202);
        }

        if (str_contains($path, '/images/')) {
            return Http::response("\x89PNG\r\n\x1a\n" . str_repeat('p', 24), 200, ['Content-Type' => 'image/png']);
        }

        $fixture = $states[min($poll, count($states) - 1)] ?? 'generation_succeeded';
        $poll++;

        return Http::response(PixelforgeFixture::raw($fixture), 200);
    };
}

beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());

    Sleep::fake();

    $this->provider = app(AiManager::class)->instance('pixelforge');
});

it('registers pixelforge as a driver the ai manager can hand out', function () {
    expect($this->provider)->toBeInstanceOf(PixelforgeProvider::class)
        ->and($this->provider->name())->toBe('pixelforge')
        ->and($this->provider->driver())->toBe('pixelforge')
        ->and($this->provider->imageGateway())->toBeInstanceOf(PixelforgeImageGateway::class);
});

it('keeps the api key out of the resolved instance but exposes it as a credential', function () {
    expect($this->provider->providerCredentials())->toBe(['key' => PixelforgeClients::API_KEY])
        ->and($this->provider->additionalConfiguration())
        ->not->toHaveKey('key')
        ->and($this->provider->additionalConfiguration())->toHaveKey('webhook_secret');
});

it('calls the configured model the default, without ever sending it', function () {
    expect($this->provider->defaultImageModel())->toBe('pixelforge-image-1');

    config()->set('ai.providers.pixelforge.model', null);

    expect(app(AiManager::class)->forgetInstance('pixelforge')->instance('pixelforge')->defaultImageModel())
        ->toBe(PixelforgeConfig::DEFAULT_MODEL);

    Http::fake(providerApi());

    Image::of('a quiet harbour')->generate('pixelforge');

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('model', $request->data()));
});

it('translates the sdk aspect ratios into the dimensions pixelforge accepts', function (?string $size, ?string $expected) {
    expect($this->provider->defaultImageOptions($size, null))->toBe($expected === null ? [] : ['size' => $expected]);
})->with([
    ['1:1', '1024x1024'],
    ['3:2', '1536x1024'],
    ['2:3', '1024x1536'],
    ['1024x1024', '1024x1024'],
    [null, null],
]);

it('generates an image through the fluent builder', function () {
    Http::fake(providerApi());

    $response = Image::of('A lighthouse on a cliff at dawn, oil painting')
        ->size('3:2')
        ->quality('high')
        ->generate('pixelforge');

    expect($response)->toBeInstanceOf(ImageResponse::class)
        ->and($response->firstImage()->content())->toBe("\x89PNG\r\n\x1a\n" . str_repeat('p', 24))
        ->and($response->meta->provider)->toBe('pixelforge')
        ->and($response->meta->model)->toBe('pixelforge-image-1')
        ->and($response->usage->inputTokens)->toBe(777)
        ->and($response->usage->outputTokens)->toBe(6_450);

    Http::assertSent(function (Request $request): bool {
        return $request->method() !== 'POST'
            || (($request->data()['size'] ?? null) === '1536x1024'
                && ($request->data()['quality'] ?? null) === 'high');
    });

    // queued on the first look, succeeded on the second: one sleep between two polls.
    Sleep::assertSleptTimes(1);
});

it('lets the fluent builder default both model and options', function () {
    Http::fake(providerApi());

    Image::of('A lighthouse on a cliff at dawn, oil painting')->landscape()->generate('pixelforge');

    Http::assertSent(function (Request $request): bool {
        if ($request->method() !== 'POST') {
            return true;
        }

        return ($request->data()['size'] ?? null) === '1536x1024';
    });
});

it('raises a failed generation instead of failing over to another provider', function () {
    Http::fake(providerApi(['generation_failed']));

    // PixelforgeGenerationFailed is not failoverable: PendingImageGeneration::generate() would
    // otherwise swallow it and report the whole attempt as a provider outage.
    expect(fn () => Image::of('a picture that will not happen')->generate('pixelforge'))
        ->toThrow(PixelforgeGenerationFailed::class);
});
