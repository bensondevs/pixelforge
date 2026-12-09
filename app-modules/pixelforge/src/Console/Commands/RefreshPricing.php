<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Console\Commands;

use Illuminate\Console\Command;
use PromptEdit\Finance\Support\Pricing\CachedPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\PricingSnapshot;
use Throwable;

/**
 * Puts the provider's current price list where the estimator will read it.
 *
 * Rates change without the application changing, so this is the half of the pricing story that runs on
 * a schedule as well as by hand. It goes through `CachedPricingSnapshot` rather than fetching a table
 * itself: the command and production traffic must share one cache write, or a refresh could publish a
 * price list that nothing reads and the stale one would survive the deployment that "fixed" it.
 *
 * Printing the rates is not decoration. An admin who is told pricing was refreshed should be able to
 * see the numbers that were refreshed to, because the failure this command can have that still exits
 * zero is a provider that changed its table overnight.
 */
final class RefreshPricing extends Command
{
    protected $signature = 'pixelforge:refresh-pricing';

    protected $description = 'Fetch the Pixelforge price list and publish it to the cache estimates use';

    public function handle(CachedPricingSnapshot $pricing): int
    {
        try {
            $snapshot = $pricing->refresh();
        } catch (Throwable $failure) {
            $this->components->error('Pixelforge pricing could not be refreshed: ' . $failure->getMessage());
            $this->line($pricing->cached() === null
                ? '  Nothing is cached, so estimates cannot be priced until the provider answers.'
                : '  The previously cached price list is untouched, so estimates keep working.');

            return self::FAILURE;
        }

        $this->components->info('Pixelforge pricing refreshed.');

        $this->table(
            ['token type', 'usd per 1m tokens'],
            self::rateRows($snapshot),
        );

        $this->table(
            ['quality', 'size', 'output tokens'],
            self::outputRows($snapshot),
        );

        return self::SUCCESS;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private static function rateRows(PricingSnapshot $snapshot): array
    {
        $rows = [];

        foreach ($snapshot->rates as $tokenType => $rate) {
            $rows[] = [$tokenType, $rate];
        }

        return $rows;
    }

    /**
     * The quality/size table the docs publish, one row per combination a user can actually ask for.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function outputRows(PricingSnapshot $snapshot): array
    {
        $rows = [];

        foreach ($snapshot->output as $quality => $sizes) {
            foreach ($sizes as $size => $tokens) {
                $rows[] = [(string) $quality, (string) $size, (string) $tokens];
            }
        }

        return $rows;
    }
}
