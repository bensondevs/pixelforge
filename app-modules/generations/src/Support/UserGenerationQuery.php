<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Support;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;

/**
 * The one way this app asks "what has this user generated?".
 *
 * The history page, the credits page and the admin's per-user view all need the same two numbers -
 * the rows on this page and how much they cost - and they need them to agree. Putting both behind one
 * class with one private filter is what guarantees that: a page that listed five generations and
 * reported a total from all fifty is the kind of bug that looks like a billing error.
 *
 * Statuses are passed as enums, never as raw strings, so a filter that stopped matching cannot fail
 * silently into "no rows".
 */
final readonly class UserGenerationQuery
{
    /**
     * @param  list<GenerationStatus>|null  $statuses  null or empty for every state this user has reached
     * @return LengthAwarePaginator<int, Generation>
     */
    public function paginate(User $user, ?array $statuses = null, int $perPage = 20): LengthAwarePaginator
    {
        return $this->filtered($user, $statuses)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * What the filtered set actually cost, in cents - unsettled rows contribute nothing.
     *
     * @param  list<GenerationStatus>|null  $statuses
     */
    public function chargedCents(User $user, ?array $statuses = null): int
    {
        return (int) $this->filtered($user, $statuses)->sum('charged_cents');
    }

    /**
     * @param  list<GenerationStatus>|null  $statuses
     * @return Builder<Generation>
     */
    private function filtered(User $user, ?array $statuses): Builder
    {
        $query = Generation::query()->ownedBy($user);

        if ($statuses !== null && $statuses !== []) {
            $query->whereIn('status', array_map(
                static fn (GenerationStatus $status): string => $status->value,
                $statuses,
            ));
        }

        return $query;
    }
}
