<?php

use App\Models\User;
use Laravel\Fortify\Features;

beforeEach(fn () => $this->skipUnlessFortifyHas(Features::registration()));

it('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

it('new users can register', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

/**
 * The part of registering that the landing page promises a reviewer: an account that starts at zero
 * cannot generate anything until it has found the credits page, so `finance.signup_credits` has to be
 * spent on the way in. The grant is keyed to the user's id, which is why a second registration of the
 * same address - or a re-run of the seeder - cannot double it.
 */
it('opens a new account with the credit the configuration promises', function () {
    $this->post(route('register.store'), [
        'name' => 'Fresh User',
        'email' => 'fresh@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $user = User::firstWhere('email', 'fresh@example.com');

    expect($user)->not->toBeNull();

    $this->assertSame((int) config('finance.signup_credits'), $user->getCreditBalance()->available());
    $this->assertSame(
        [['signup', (int) config('finance.signup_credits')]],
        array_map(
            static fn ($entry): array => [$entry->type?->value, $entry->amountCents],
            $user->getCreditLedger()->entries(),
        ),
    );
});
