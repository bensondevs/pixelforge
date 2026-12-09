<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Console\Commands;

use Bavix\Wallet\Models\Wallet;
use Bavix\Wallet\Services\BookkeeperServiceInterface;
use Illuminate\Console\Command;
use PromptEdit\Finance\Enums\CreditWalletSlug;
use PromptEdit\Finance\Support\Money\CreditFormatter;

/**
 * Proof that nobody was charged wrongly without anyone noticing.
 *
 * bavix/laravel-wallet stores the running balance on the wallet row and keeps the
 * transaction ledger as the history. If the two ever disagree - a crash between
 * the ledger insert and the balance write, a hand-edited row, a migration that
 * moved money by hand - then somebody is spending credits that do not exist or
 * cannot spend credits that do. This walks every credit wallet, compares the row
 * with the sum of its confirmed movements and reports the difference.
 *
 * The repair is the package's own (Wallet::refreshBalance), so the command stays
 * correct if the storage layout ever changes; it only has to detect the drift and
 * drop the balance the package cached for this process so that refreshBalance()
 * re-reads the row instead of the figure it remembers.
 */
final class VerifyCreditIntegrity extends Command
{
    protected $signature = 'finance:verify-integrity {--fix : Rewrite the balance of any wallet that disagrees with its ledger}';

    protected $description = 'Check that every credit wallet still agrees with its own transaction history';

    public function handle(BookkeeperServiceInterface $bookkeeper): int
    {
        /** @var bool $fix */
        $fix = (bool) $this->option('fix');
        $checked = 0;
        $drifted = 0;

        Wallet::query()
            ->where('slug', CreditWalletSlug::Credits->value)
            ->whereNull('deleted_at')
            ->each(function (Wallet $wallet) use ($bookkeeper, $fix, &$checked, &$drifted): void {
                $checked++;
                $stored = (int) $wallet->getOriginalBalanceAttribute();
                $fromLedger = (int) $wallet->getAvailableBalanceAttribute();

                if ($stored === $fromLedger) {
                    return;
                }

                $drifted++;
                $this->error(sprintf(
                    'Wallet %d (holder %s#%s): balance says %s but the ledger says %s.',
                    (int) $wallet->getKey(),
                    $wallet->holder_type,
                    $wallet->holder_id,
                    CreditFormatter::usd($stored),
                    CreditFormatter::usd($fromLedger),
                ));

                if ($fix) {
                    $bookkeeper->forget($wallet);
                    $wallet->refreshBalance();
                    $this->line(sprintf(
                        'Wallet %d re-synced from the ledger: %s.',
                        (int) $wallet->getKey(),
                        CreditFormatter::usd($wallet->balanceInt),
                    ));
                }
            });

        if ($drifted === 0) {
            $this->info("Checked {$checked} credit wallet(s): no drift between the ledger and the stored balance.");

            return self::SUCCESS;
        }

        if ($fix) {
            $this->info("Re-synced {$drifted} wallet(s) from the ledger.");

            return self::SUCCESS;
        }

        $this->warn("drift detected in {$drifted} wallet(s); run with --fix to rewrite them from the ledger.");

        return self::FAILURE;
    }
}
