<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Support;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\UserGenerationQuery;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The read side of the history page, where two numbers have to agree.
 *
 * A page that lists one user's generations and prints a spent-total beside them is making a promise
 * that both came from the same filter. These tests hold that promise, and hold the line that another
 * user's rows never appear in either number.
 */
it('lists a user their own generations, newest first', function () {
    $user = User::factory()->create();
    $older = Generation::factory()->for($user, 'user')->succeeded()->create();
    $newer = Generation::factory()->for($user, 'user')->succeeded()->create();
    Generation::factory()->for(User::factory()->create(), 'user')->succeeded()->create();

    $page = (new UserGenerationQuery)->paginate($user);

    expect($page->pluck('id')->all())->toBe([$newer->id, $older->id])
        ->and($page->total())->toBe(2);
});

it('keeps the total and the page describing the same rows', function () {
    $user = User::factory()->create();
    Generation::factory()->count(2)->for($user, 'user')->succeeded()->create();
    Generation::factory()->for($user, 'user')->queued()->create();

    $query = new UserGenerationQuery;

    // The queued row is held, not charged, so it must not move the sum either way.
    expect($query->chargedCents($user))->toBe($query->chargedCents($user, [GenerationStatus::Succeeded]))
        ->and($query->chargedCents($user))->toBe(14)
        ->and($query->paginate($user, [GenerationStatus::Queued])->total())->toBe(1);
});

it('treats an empty status filter as no filter at all', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user, 'user')->queued()->create();
    Generation::factory()->for($user, 'user')->failed()->create();

    expect((new UserGenerationQuery)->paginate($user, [])->total())->toBe(2)
        ->and((new UserGenerationQuery)->paginate($user, [GenerationStatus::Failed])->total())->toBe(1);
});
