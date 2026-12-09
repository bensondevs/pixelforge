<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Scopes;

use Illuminate\Database\Eloquent\Builder;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;

/**
 * Keeps a query to the generations that have finished.
 *
 * Succeeded and failed share a rank in the status ordering - both simply mean the row
 * is settled - so a caller that wants the billed half of a user's history asks for this
 * set rather than listing cases it happens to expect. A hand-written status list is the
 * version of this filter that silently misses the next terminal state.
 *
 * The lookup is passed as cases, not as the strings behind them: the query
 * builder unwraps each one to its value, which is what the status column holds.
 *
 * @example Generation::query()->tap(new Terminal)->get()
 */
final readonly class Terminal
{
    /**
     * @param  Builder<Generation>  $query
     */
    public function __invoke(Builder $query): void
    {
        $query->whereIn('status', GenerationStatus::terminalCases());
    }
}
