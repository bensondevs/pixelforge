<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

beforeEach(fn () => $this->seed());

/**
 * The landing page tells a reviewer to run `php artisan migrate --seed` and sign in as test@example.com
 * with the password password, which makes the seeder documentation. Documentation is worth a test,
 * because the sentence and the code drift apart in exactly the way this one had.
 */
it('seeds the account the handbook names, with the password the handbook names', function () {
    $user = User::firstWhere('email', 'test@example.com');

    expect($user)->not->toBeNull()
        ->and(Hash::check('password', (string) $user?->password))->toBeTrue()
        ->and((bool) $user?->isAdmin())->toBeFalse();
});

it('seeds an account that can pay for a generation without buying credits first', function () {
    $user = User::firstWhere('email', 'test@example.com');

    $this->assertSame((int) config('finance.signup_credits'), $user->getCreditBalance()->available());
});
