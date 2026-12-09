<?php

namespace App\Policies;

use App\Models\User;
use PromptEdit\Generations\Models\Generation;

/**
 * Who may look at and act on a generation: its owner, and nobody else.
 *
 * A generation row carries the prompt, the attached reference images and the money moved, so it is
 * closer to a bank statement than to a photo album. There is no admin override and no shared link -
 * the admin's spend report reads aggregates in its own commit precisely so that this rule never has
 * to be widened to make a report work.
 *
 * Ownership is compared as a key rather than through the relation: a policy that reached for
 * `$generation->user` would run one query per row on every page that lists generations, and the
 * history page shows twenty.
 */
class GenerationPolicy
{
    /**
     * Whether the user may see the generation at all.
     */
    public function view(User $user, Generation $generation): bool
    {
        return $this->owns($user, $generation);
    }

    /**
     * Whether the user may change the generation.
     *
     * Nothing edits a generation today - the row is written once and then only ever moved forward by
     * the provider's own reports - so this exists to make sure the day an edit route appears it cannot
     * appear without an owner check attached to it.
     */
    public function update(User $user, Generation $generation): bool
    {
        return $this->owns($user, $generation);
    }

    /**
     * Whether the user may spend their credits on this generation a second time.
     *
     * Only the owner, and only because a retry holds money: acting on someone else's row would move
     * someone's credits for a picture they never asked for.
     */
    public function retry(User $user, Generation $generation): bool
    {
        return $this->owns($user, $generation);
    }

    private function owns(User $user, Generation $generation): bool
    {
        return $generation->user()->is($user);
    }
}
