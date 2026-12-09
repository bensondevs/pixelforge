<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
| Every test under tests/ boots the framework and starts from a migrated database, which is
| what the classes they replace already did. The app-modules suites are deliberately absent
| here: Pest only loads this file for the directory it is in, and a directory binding that
| collides with a file's own uses() call is a hard error (TestCaseAlreadyInUse). Each module
| test file therefore declares the case it needs.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * A user whose credit wallet already holds the given cents, which is the state
 * every ledger test needs before it can hold, capture or release anything.
 */
function creditUser(int $balanceCents = 1_000): User
{
    $user = User::factory()->create();

    if ($balanceCents > 0) {
        app(TopUpCredits::class)($user, $balanceCents, "purchase:{$user->id}");
    }

    return $user;
}
