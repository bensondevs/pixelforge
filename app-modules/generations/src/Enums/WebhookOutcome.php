<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;

/**
 * What this app decided to do about one delivered event.
 *
 * The row is written before any of those decisions are made, so the outcome is the only record of why
 * an event that Pixelforge swears it sent produced nothing. Each value names a different answer, and
 * they need to stay distinguishable: `ignored_duplicate` means the dedupe worked, `ignored_stale`
 * means a late delivery lost a race against a writer that got here first, and `unmatched` means the
 * event belongs to a generation this app never recorded - three very different things to find in a
 * support ticket.
 */
enum WebhookOutcome: string
{
    use EnumExtension;

    case Received = 'received';

    case Applied = 'applied';

    case IgnoredDuplicate = 'ignored_duplicate';

    case IgnoredStale = 'ignored_stale';

    case Unmatched = 'unmatched';

    public function label(): string
    {
        return match ($this) {
            self::Received => 'Received',
            self::Applied => 'Applied',
            self::IgnoredDuplicate => 'Duplicate',
            self::IgnoredStale => 'Stale',
            self::Unmatched => 'Unmatched',
        };
    }
}
