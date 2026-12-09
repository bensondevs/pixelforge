<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\Support;

use PromptEdit\Pixelforge\Exceptions\PixelforgeNotConfigured;
use PromptEdit\Pixelforge\Support\PixelforgeConfig;
use Tests\TestCase;

uses(TestCase::class);

/**
 * One place decides where Pixelforge settings come from.
 *
 * The SDK reads `ai.providers.pixelforge` because that is how a driver is configured,
 * `services.pixelforge` is reserved for Phase 4's raw HTTP calls, and the module's own
 * non-secret knobs live in `config/pixelforge.php`. The resolution order matters most in
 * tests, where the ai block is often empty: silently reading only one source would make a
 * provider call hit the live API instead of a fake.
 *
 * The documented defaults (120 s wait, 2 s poll, 20 s HTTP) are repeated here on purpose -
 * they are the numbers the API reference prints, and a typo in one of them changes how the
 * gateway behaves against a real queue.
 */
const PIXELFORGE_PROVIDER = [
    'driver' => 'pixelforge',
    'key' => 'pk_live_0123456789abcdef',
    'url' => 'https://pixelforge.promptedit.dev/v1',
    'webhook_secret' => 'whsec_0123456789abcdef',
    'model' => 'pixelforge-image-1',
    'wait_timeout' => 90,
    'poll_interval' => 3,
    'timeout' => 15,
];

it('reads the sdk provider block as the primary source', function () {
    $config = new PixelforgeConfig(provider: PIXELFORGE_PROVIDER);

    expect($config->baseUrl())->toBe('https://pixelforge.promptedit.dev/v1')
        ->and($config->apiKey())->toBe('pk_live_0123456789abcdef')
        ->and($config->webhookSecret())->toBe('whsec_0123456789abcdef')
        ->and($config->model())->toBe('pixelforge-image-1')
        ->and($config->waitTimeout())->toBe(90)
        ->and($config->pollInterval())->toBe(3)
        ->and($config->httpTimeout())->toBe(15);
});

it('never turns a trailing slash into a double slashed url', function () {
    $config = new PixelforgeConfig(provider: ['url' => 'https://pixelforge.promptedit.dev/v1/']);

    expect($config->baseUrl())->toBe('https://pixelforge.promptedit.dev/v1');
});

it('falls back to the services block for a key the provider block omits', function () {
    $config = new PixelforgeConfig(
        provider: ['key' => 'pk_from_ai'],
        services: [
            'key' => 'pk_from_services',
            'url' => 'https://legacy.test/v1',
            'webhook_secret' => 'whsec_from_services',
            'model' => 'pixelforge-image-0',
        ],
    );

    // The provider block wins wherever both carry the key...
    expect($config->apiKey())->toBe('pk_from_ai')
        // ...and the services block fills the gaps, which is what lets Phase 4 point the
        // raw HTTP client and the SDK at the same installation.
        ->and($config->baseUrl())->toBe('https://legacy.test/v1')
        ->and($config->webhookSecret())->toBe('whsec_from_services')
        ->and($config->model())->toBe('pixelforge-image-0');
});

it('keeps the documented defaults when no configuration exists', function () {
    $config = new PixelforgeConfig(provider: [], services: [], module: []);

    expect($config->baseUrl())->toBe('https://pixelforge.promptedit.dev/v1')
        ->and($config->apiKey())->toBeNull()
        ->and($config->webhookSecret())->toBeNull()
        ->and($config->model())->toBe('pixelforge-image-1')
        ->and($config->waitTimeout())->toBe(120)
        ->and($config->pollInterval())->toBe(2)
        ->and($config->httpTimeout())->toBe(20)
        ->and($config->connectTimeout())->toBe(5)
        ->and($config->maxReferenceImages())->toBe(4)
        ->and($config->maxUsageDays())->toBe(92)
        ->and($config->webhookToleranceSeconds())->toBe(300)
        ->and($config->outboundBodyLimit())->toBe(20_000)
        ->and($config->pricingCacheKey())->toBe('ai:pricing:pixelforge');
});

it('lets the module file override the http timeout but the provider block beat the default', function () {
    expect((new PixelforgeConfig(provider: ['timeout' => 15], module: ['http_timeout' => 7]))->httpTimeout())
        ->toBe(7)
        ->and((new PixelforgeConfig(provider: ['timeout' => 15]))->httpTimeout())->toBe(15);
});

it('switches recording off without touching anything else', function () {
    expect((new PixelforgeConfig(provider: [], module: []))->recordsOutbounds())->toBeTrue()
        ->and((new PixelforgeConfig(provider: [], module: ['record_outbounds' => false]))->recordsOutbounds())->toBeFalse();
});

it('reads the running application config when given nothing', function () {
    config()->set('ai.providers.pixelforge', ['key' => 'pk_config', 'url' => 'https://config.test/v1']);
    config()->set('services.pixelforge', []);
    config()->set('pixelforge.record_outbounds', false);

    $config = new PixelforgeConfig;

    expect($config->apiKey())->toBe('pk_config')
        ->and($config->baseUrl())->toBe('https://config.test/v1')
        ->and($config->recordsOutbounds())->toBeFalse();
});

it('names everything that is missing rather than the first thing it hit', function () {
    $config = new PixelforgeConfig(provider: [], services: [], module: []);

    expect($config->missingKeys())->toBe(['key'])
        ->and(fn () => $config->assertReady())->toThrow(PixelforgeNotConfigured::class, 'PIXELFORGE_API_KEY');
});

it('is ready once the key is present', function () {
    $config = new PixelforgeConfig(provider: PIXELFORGE_PROVIDER);

    expect($config->missingKeys())->toBe([]);

    $config->assertReady();
});
