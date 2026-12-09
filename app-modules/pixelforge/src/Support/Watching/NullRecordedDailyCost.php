<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support\Watching;

use Carbon\CarbonImmutable;
use PromptEdit\Pixelforge\Contracts\ProvidesRecordedDailyCost;

/**
 * The Phase 2 answer to "what have we recorded?": nothing, because nothing has been recorded yet.
 *
 * An empty map rather than a zero-per-day one, so the reconciliation command can say out loud that it
 * is printing one side of a comparison. Binding the ledger query is a container change; the command
 * that consumes it is already written against this shape.
 */
final class NullRecordedDailyCost implements ProvidesRecordedDailyCost
{
    /**
     * @return array<string, int>
     */
    public function dailyNanodollars(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [];
    }
}
