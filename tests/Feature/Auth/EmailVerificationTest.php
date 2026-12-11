<?php

/**
 * Nothing in this build waits on an email verification.
 *
 * The account has to be usable the minute it exists: a reviewer who registers on the deployed app
 * should reach `/generate`, not a message about an inbox this installation cannot deliver to. So the
 * Fortify feature is switched off rather than merely unenforced - which also means no verification
 * mail is sent on registration and no route exists to redirect anybody to.
 *
 * The column stays and stays meaningful: editing an address still clears `email_verified_at`
 * (tests/Feature/Settings/ProfileUpdateTest.php:33), because an unproven address is not a proven one.
 * What was removed is the gate in front of it.
 */

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

it('does not enable the Fortify email verification feature', function () {
    expect(Features::enabled(Features::emailVerification()))->toBeFalse();
});

it('registers no verification route for anyone to be redirected to', function () {
    foreach (['verification.notice', 'verification.verify', 'verification.send'] as $name) {
        $this->assertFalse(Route::has($name), "Route [{$name}] should not exist.");
    }
});

it('lets an account that never verified an email reach every route a paying customer needs', function () {
    $this->actingAs(User::factory()->unverified()->create());

    foreach (['dashboard', 'generations.create', 'generations.index', 'credits.index', 'profile.edit'] as $name) {
        $this->get(route($name))->assertOk();
    }
});

it('opens the spend report to an admin who never verified an email, since the group now runs auth then can:admin', function () {
    $this->actingAs(User::factory()->admin()->unverified()->create())
        ->get(route('admin.report'))
        ->assertOk();
});

it('signs a fresh registration straight into the app without asking for a click in an inbox', function () {
    Notification::fake();

    $this->post(route('register.store'), [
        'name' => 'No Verify User',
        'email' => 'no-verify@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticated();

    Notification::assertNothingSentTo(User::firstWhere('email', 'no-verify@example.com'));
});
