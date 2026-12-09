<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Support;

use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
use PromptEdit\Pixelforge\Gateway\Http\PricingHttpClient;
use PromptEdit\Pixelforge\Gateway\Http\UsageHttpClient;
use PromptEdit\Pixelforge\Support\OutboundRecorder;
use PromptEdit\Pixelforge\Support\PixelforgeConfig;

/**
 * Builders for the classes that talk to a faked Pixelforge.
 *
 * Most HTTP tests resolve the client out of the container, which is how the app runs them and
 * what proves the module's bindings exist. The tests that need a *different* configuration -
 * no api key, recording switched off - cannot do that, because the bindings are scoped and
 * beforeEach has already frozen one PixelforgeConfig for the scope. Those build the client by
 * hand, which keeps the constructor signature honest as a side effect.
 *
 * `pixelforge.test` instead of the documented host means a test that forgets to fake the
 * client fails loudly instead of reaching for the network.
 */
final class PixelforgeClients
{
    public const API_KEY = 'pk_live_0123456789abcdef';

    public const WEBHOOK_SECRET = 'whsec_0123456789abcdef';

    public const BASE_URL = 'https://pixelforge.test/v1';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function provider(array $overrides = []): array
    {
        return [
            'driver' => 'pixelforge',
            'key' => self::API_KEY,
            'url' => self::BASE_URL,
            'webhook_secret' => self::WEBHOOK_SECRET,
            'model' => 'pixelforge-image-1',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $provider
     * @param  array<string, mixed>  $module
     */
    public static function config(array $provider = [], array $module = []): PixelforgeConfig
    {
        return new PixelforgeConfig(
            provider: self::provider($provider),
            services: [],
            module: ['outbound_body_limit' => 20_000] + $module,
        );
    }

    /**
     * @param  array<string, mixed>  $provider
     * @param  array<string, mixed>  $module
     */
    public static function generations(array $provider = [], array $module = []): GenerationsHttpClient
    {
        $config = self::config($provider, $module);

        return new GenerationsHttpClient($config, new OutboundRecorder($config));
    }

    /**
     * @param  array<string, mixed>  $provider
     * @param  array<string, mixed>  $module
     */
    public static function pricing(array $provider = [], array $module = []): PricingHttpClient
    {
        $config = self::config($provider, $module);

        return new PricingHttpClient($config, new OutboundRecorder($config));
    }

    /**
     * @param  array<string, mixed>  $provider
     * @param  array<string, mixed>  $module
     */
    public static function usage(array $provider = [], array $module = []): UsageHttpClient
    {
        $config = self::config($provider, $module);

        return new UsageHttpClient($config, new OutboundRecorder($config));
    }
}
