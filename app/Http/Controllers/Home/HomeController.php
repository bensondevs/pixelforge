<?php

namespace App\Http\Controllers\Home;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;
use PromptEdit\Pixelforge\Support\Config;

/**
 * The landing page: the handbook somebody evaluating this build reads before they touch anything.
 *
 * The route keeps the name and the URI the starter kit gave it, because the signed-out redirects, the
 * shared credit prop and the profile save all point at `home` - only what it answers with has changed.
 *
 * Everything under `facts` is read from this installation rather than written into the page, because a
 * handbook that quotes an endpoint or a markup figure by hand is a handbook that quietly goes wrong on
 * the deployed box: the webhook URL a reviewer has to paste into the Pixelforge dashboard is different
 * per host, and the budgets are environment variables. Nothing else about the connection is published.
 * The API key and the signing secret are reported as configured or not, never in any form that could be
 * pasted back into a request - `pixelforge:verify-config` prints a redacted tail, and that is deliberate
 * for a command run on a server you own, not for a page the whole internet can fetch.
 */
class HomeController extends Controller
{
    public function __construct(private readonly Config $config) {}

    public function __invoke(): Response
    {
        return Inertia::render('Home', [
            'facts' => $this->facts(),
        ]);
    }

    /**
     * The connection, the money rules and the budgets, as this installation actually has them.
     *
     * The Pixelforge values come through {@see Config} rather than a direct config read because that is
     * the class deciding precedence between `config/ai.php`, `config/services.php` and the module's own
     * file - a second opinion on that order is exactly how a page ends up showing a base URL the app
     * never uses. The finance and generations values are plain config reads because those modules own
     * their numbers outright.
     *
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        return [
            'environment' => app()->environment(),
            'queueConnection' => (string) config('queue.default', 'sync'),

            'provider' => (string) config('generations.provider', 'pixelforge'),
            'model' => (string) config('generations.model', Config::DEFAULT_MODEL),
            'baseUrl' => $this->config->baseUrl(),
            'apiKeyConfigured' => filled($this->config->apiKey()),
            'webhookSecretConfigured' => filled($this->config->webhookSecret()),
            'webhookUrl' => (string) route('webhooks.pixelforge'),
            'webhookToleranceSeconds' => $this->config->webhookToleranceSeconds(),
            'waitTimeoutSeconds' => (int) config('generations.wait_timeout', Config::DEFAULT_WAIT_TIMEOUT),
            'pollIntervalSeconds' => (int) config('generations.poll_interval', Config::DEFAULT_POLL_INTERVAL),
            'staleAfterSeconds' => (int) config('generations.stale_after_seconds', 120),
            'maxReferenceImages' => (int) config('generations.max_reference_images', 4),

            'markupPercent' => (int) config('finance.markup_percent', 25),
            'chargeRounding' => (string) config('finance.charge_rounding', 'ceil'),
            'creditUnit' => (string) config('finance.credit_unit', 'cents'),
            'signupCreditsCents' => (int) config('finance.signup_credits', 0),
            'lowBalanceCents' => (int) config('finance.low_balance_cents', 0),
            'purchasePresets' => self::cents(config('finance.purchase_presets')),

            'pricingCached' => Cache::has($this->config->pricingCacheKey()),
            'pricingRates' => self::rates(),
        ];
    }

    /**
     * The published rate table this app prices an estimate from, in US dollars per 1M tokens.
     *
     * Read from the fallback block rather than the live cache on purpose: it is the same table the
     * provider publishes, it needs no request to render a page, and it is the copy of the numbers a
     * reviewer can check the printed estimate against by hand.
     *
     * @return array<string, string>
     */
    private static function rates(): array
    {
        $rates = (array) config('finance.fallback_pricing.rates', []);

        return array_map(static fn (mixed $rate): string => (string) $rate, $rates);
    }

    /**
     * @return list<int>
     */
    private static function cents(mixed $amounts): array
    {
        return array_values(array_map(static fn (mixed $amount): int => (int) $amount, (array) $amounts));
    }
}
