<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Ai\AiManager;
use PromptEdit\Pixelforge\Exceptions\PixelforgeNotConfigured;
use PromptEdit\Pixelforge\Gateway\Http\PricingHttpClient;
use PromptEdit\Pixelforge\PixelforgeProvider;
use PromptEdit\Pixelforge\Support\PixelforgeConfig;
use Throwable;

/**
 * Answers "is this installation actually able to talk to Pixelforge?" without generating an image.
 *
 * Every line is a thing that is configured somewhere else and can therefore be wrong without anything
 * saying so: a key read from the wrong environment, a base url with a stray slash, a provider block
 * the SDK never heard of because the module is installed but did not register. Finding those out from
 * a queue worker's stack trace is slow, and finding them out during a deploy is not.
 *
 * The api key is printed redacted on purpose. A command whose output lands in a support ticket or a
 * screenshot should still be answerable, and the last four characters are enough to tell two keys
 * apart.
 */
final class VerifyConfig extends Command
{
    protected $signature = 'pixelforge:verify-config';

    protected $description = 'Report how this installation would talk to Pixelforge';

    public function handle(PixelforgeConfig $config, PricingHttpClient $pricing, AiManager $ai): int
    {
        $this->line('  base url        ' . $config->baseUrl());
        $this->line('  api key         ' . self::redacted($config->apiKey()));
        $this->line('  model           ' . $config->model());
        $this->line('  wait timeout    ' . $config->waitTimeout() . 's');
        $this->line('  poll interval   ' . $config->pollInterval() . 's');
        $this->line('  driver          ' . $this->driverStatus($ai));

        // Readiness before reachability: with a missing credential the request cannot be made, and a
        // successful probe would report an installation that is not usable. The exit code says which
        // of the two problems whoever ran this has, because the fixes are not the same fix.
        try {
            $config->assertReady();
        } catch (PixelforgeNotConfigured $notConfigured) {
            $this->components->error($notConfigured->getMessage());

            return self::FAILURE;
        }

        try {
            $rates = $pricing->current()->toSnapshot()->rates;
        } catch (Throwable $failure) {
            $this->components->error('Pixelforge is unreachable: ' . $failure->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Pixelforge is configured and reachable (' . count($rates) . ' published rates).');

        return self::SUCCESS;
    }

    /**
     * Whether the AI SDK can build this module's provider, which is the one claim `config/ai.php`
     * makes that only this module can honour.
     */
    private function driverStatus(AiManager $ai): string
    {
        try {
            $provider = $ai->instance('pixelforge');
        } catch (Throwable $failure) {
            return 'could not be resolved: ' . $failure->getMessage();
        }

        return $provider instanceof PixelforgeProvider
            ? 'pixelforge registered'
            : 'pixelforge resolved to ' . get_class($provider);
    }

    private static function redacted(?string $key): string
    {
        if ($key === null || $key === '') {
            return 'not set';
        }

        // Short enough that any visible slice is most of the secret, so nothing is shown but its shape.
        return strlen($key) > 12
            ? substr($key, 0, 8) . '…' . substr($key, -4)
            : str_repeat('*', strlen($key));
    }
}
