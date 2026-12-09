<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support;

use PromptEdit\Pixelforge\Exceptions\PixelforgeNotConfigured;

/**
 * Where Pixelforge settings come from, decided in one place.
 *
 * Three files can describe the same connection and they are not redundant: the AI SDK hands
 * the provider its `config/ai.php` block, Phase 4's raw HTTP calls will read
 * `config/services.php`, and this module's non-secret runtime knobs live in its own config
 * file. The provider block wins, the services block fills the gaps, and the documented
 * defaults cover a development machine with no environment variables at all.
 *
 * Nothing here throws for a missing secret until a call is actually about to be made
 * (`assertReady()`), because constructing a provider during container boot must never fail
 * an unrelated request.
 */
final class PixelforgeConfig
{
    public const string DEFAULT_BASE_URL = 'https://pixelforge.promptedit.dev/v1';

    public const string DEFAULT_MODEL = 'pixelforge-image-1';

    /**
     * The wait/poll/HTTP budgets the API reference prints.
     */
    public const int DEFAULT_WAIT_TIMEOUT = 120;

    public const int DEFAULT_POLL_INTERVAL = 2;

    public const int DEFAULT_HTTP_TIMEOUT = 20;

    public const int DEFAULT_CONNECT_TIMEOUT = 5;

    /**
     * @var array<string, mixed>
     */
    private array $provider;

    /**
     * @var array<string, mixed>
     */
    private array $services;

    /**
     * @var array<string, mixed>
     */
    private array $module;

    /**
     * @param  array<string, mixed>|null  $provider  overrides config/ai.php's providers.pixelforge block
     * @param  array<string, mixed>|null  $services  overrides config/services.php's pixelforge block
     * @param  array<string, mixed>|null  $module  overrides config/pixelforge.php
     */
    public function __construct(?array $provider = null, ?array $services = null, ?array $module = null)
    {
        $this->provider = $provider ?? (array) config('ai.providers.pixelforge');
        $this->services = $services ?? (array) config('services.pixelforge');
        $this->module = $module ?? (array) config('pixelforge');
    }

    /**
     * Always without a trailing slash, so paths can be appended without risking `//v1//generations`.
     */
    public function baseUrl(): string
    {
        return rtrim($this->string('url', self::DEFAULT_BASE_URL), '/');
    }

    public function apiKey(): ?string
    {
        return $this->string('key');
    }

    public function webhookSecret(): ?string
    {
        return $this->string('webhook_secret');
    }

    /**
     * A local label only: Pixelforge refuses an unknown `model` parameter in a request body,
     * so the gateway never sends this.
     */
    public function model(): string
    {
        return $this->string('model', self::DEFAULT_MODEL);
    }

    public function waitTimeout(): int
    {
        // A zero or negative budget would make every generation time out instantly, so the
        // documented default is a floor rather than only a fallback.
        return max(1, (int) ($this->value('wait_timeout') ?? self::DEFAULT_WAIT_TIMEOUT));
    }

    public function pollInterval(): int
    {
        return max(1, (int) ($this->value('poll_interval') ?? self::DEFAULT_POLL_INTERVAL));
    }

    public function httpTimeout(): int
    {
        return (int) (
            $this->module['http_timeout']
            ?? $this->value('timeout')
            ?? self::DEFAULT_HTTP_TIMEOUT
        );
    }

    public function connectTimeout(): int
    {
        return (int) ($this->module['connect_timeout'] ?? self::DEFAULT_CONNECT_TIMEOUT);
    }

    public function recordsOutbounds(): bool
    {
        return (bool) ($this->module['record_outbounds'] ?? true);
    }

    public function outboundBodyLimit(): int
    {
        return (int) ($this->module['outbound_body_limit'] ?? 20_000);
    }

    public function webhookToleranceSeconds(): int
    {
        return (int) ($this->module['webhook_tolerance_seconds'] ?? 300);
    }

    public function pricingCacheKey(): string
    {
        return is_string($this->module['pricing_cache_key'] ?? null)
            ? $this->module['pricing_cache_key']
            : 'ai:pricing:pixelforge';
    }

    /**
     * The API caps a request at four reference images, each billing 765 input-image tokens.
     */
    public function maxReferenceImages(): int
    {
        return (int) ($this->module['max_reference_images'] ?? 4);
    }

    /**
     * GET /v1/usage refuses a range longer than this many days.
     */
    public function maxUsageDays(): int
    {
        return (int) ($this->module['max_usage_days'] ?? 92);
    }

    /**
     * The configuration keys that would have to be set before a request could succeed.
     *
     * The base URL, model and budgets all have documented defaults, so only a missing
     * credential can make the module unusable.
     *
     * @return list<string>
     */
    public function missingKeys(): array
    {
        return blank($this->apiKey()) ? ['key'] : [];
    }

    /**
     * @throws PixelforgeNotConfigured
     */
    public function assertReady(): void
    {
        $missing = $this->missingKeys();

        if (filled($missing)) {
            throw PixelforgeNotConfigured::missing($missing);
        }
    }

    private function string(string $key, ?string $default = null): ?string
    {
        $value = $this->value($key);

        return is_string($value) && filled($value) ? $value : $default;
    }

    private function value(string $key): mixed
    {
        return $this->provider[$key] ?? $this->services[$key] ?? null;
    }
}
