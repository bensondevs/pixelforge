<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Scopes;

use Illuminate\Database\Eloquent\Builder;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;

/**
 * Keeps a query to the generations that may still move.
 *
 * Whether a row can change is a property of the status enum's ordering rather than of
 * any caller's opinion, and the same question gets asked by writers that never
 * coordinate: the sync command polls what is still running, the history page marks
 * those same rows as in flight. Asking the enum is what makes both name one set.
 *
 * The set is asked for as cases: the query builder unwraps each one to its
 * value, which is what the status column holds, so this filter never carries a
 * list of raw strings of its own.
 *
 * @example Generation::query()->tap(new InProgress)->get()
 */
final readonly class InProgress
{
    /**
     * @param  Builder<Generation>  $query
     */
    public function __invoke(Builder $query): void
    {
        $query->whereIn('status', GenerationStatus::inProgressCases());
    }
}
