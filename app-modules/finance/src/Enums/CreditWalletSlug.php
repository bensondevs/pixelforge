<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;

/**
 * Slugs of the wallets a user owns. One wallet is enough for this app: credits
 * are a single pool measured in whole cents, and holds are ordinary ledger
 * entries inside it (see CreditTransactionType), not a second bucket.
 */
enum CreditWalletSlug: string
{
    use EnumExtension;

    case Credits = 'credits';
}
