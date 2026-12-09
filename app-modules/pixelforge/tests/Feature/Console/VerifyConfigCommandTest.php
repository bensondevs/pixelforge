<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * `pixelforge:verify-config` - the answer to "is this install wired up?".
 *
 * The command exists because the failure it describes is invisible from the outside: a missing key
 * surfaces as an exception inside a queue worker, and a wrong base url surfaces as a generation that
 * never comes back. It has to be runnable by whoever is deploying, so what it prints matters more than
 * what it returns - and one of its lines must never be the secret it is checking.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());
});

it('names the missing key instead of failing the way a request would', function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider(['key' => null]));
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    $status = Artisan::call('pixelforge:verify-config');
    $output = Artisan::output();

    expect($status)->not->toBe(0)
        ->and($output)->toContain('PIXELFORGE_API_KEY')
        ->and($output)->toContain('not set');

    // A keyless installation is a configuration problem, not a connectivity problem: the probe it
    // would otherwise run tells nobody anything and puts a request on the wire under an unanswered
    // question.
    Http::assertNothingSent();
});

it('prints how it resolved the provider and keeps the key off the screen', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    $status = Artisan::call('pixelforge:verify-config');
    $output = Artisan::output();

    expect($status)->toBe(0)
        ->and($output)->toContain('https://pixelforge.test/v1')
        ->and($output)->toContain('pixelforge')
        ->and($output)->not->toContain(PixelforgeClients::API_KEY);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://pixelforge.test/v1/pricing'
        && $request->method() === 'GET'
        && ! $request->hasHeader('Authorization'));
});

it('shows the budgets a generation will actually run on', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('pricing'), 200)]);

    config()->set('ai.providers.pixelforge', PixelforgeClients::provider([
        'wait_timeout' => 7,
        'poll_interval' => 3,
    ]));

    Artisan::call('pixelforge:verify-config');

    // 7s of patience polled every 3s is two looks at the provider - the kind of budget a deploy
    // should be able to see before the first generation starts timing out.
    expect(Artisan::output())
        ->toContain('7s')
        ->toContain('3s');
});

it('says the provider is unreachable rather than that the configuration is fine', function () {
    Http::fake(['https://pixelforge.test/*' => Http::response(PixelforgeFixture::raw('error_overloaded'), 503)]);

    $status = Artisan::call('pixelforge:verify-config');

    expect($status)->not->toBe(0)
        ->and(Artisan::output())->toContain('unreachable');
});
