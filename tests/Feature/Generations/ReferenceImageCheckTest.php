<?php

use App\Models\User;
use App\Support\HostResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * The one endpoint in this app that is told where to go, which is why it is tested this hard.
 *
 * Two of these cases carry more than the feature. Nothing may be fetched at an internal address -
 * `169.254.169.254` answers on every cloud host, and `assertNothingSent()` is the only way a test can
 * say the guard ran before the request rather than after it. And the magic bytes have to outrank the
 * Content-Type, because the situation the endpoint exists for is an html page sitting behind a url that
 * ends in `.png`: the header is the lie, and the bytes are the answer.
 */
const INSPECT_URL = 'https://images.example.test/reference.png';

const JPEG_URL = 'https://images.example.test/shot.jpg';

/**
 * The thirty-two bytes the inspector asks for; the rest of a real file never arrives.
 */
function inspectPng(): string
{
    return "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 24);
}

function inspectJpeg(): string
{
    return "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 28);
}

beforeEach(function () {
    // Each case below names what it wants served; anything else is a bug, not a network call.
    Http::preventStrayRequests();

    // What a resolver answers is a fact about this machine, and this machine answers every name with
    // loopback, which would report every public picture as internal. Names resolve to a documentation
    // range instead: public enough to pass the guard, and never actually reached.
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function addresses(string $host): array
        {
            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                return [$host];
            }

            return str_ends_with($host, '.internal.test') ? ['10.0.0.5'] : ['203.0.113.10'];
        }
    });
});

it('refuses to look at an address for somebody who is not signed in', function () {
    $this->post(route('generations.inspect'), ['url' => INSPECT_URL])
        ->assertRedirect(route('login'));
});

it('keeps an unverified account out of the probe, as out of every other generation route', function () {
    $this->actingAs(User::factory()->unverified()->create())
        ->post(route('generations.inspect'), ['url' => INSPECT_URL])
        ->assertRedirect(route('verification.notice'));

    Http::assertNothingSent();
});

it('refuses to fetch a scheme it was never given, or a string that is not an address', function () {
    $user = creditUser();

    $this->actingAs($user)
        ->postJson(route('generations.inspect'), ['url' => 'ftp://example.test/a.png'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('url');

    $this->actingAs($user)
        ->postJson(route('generations.inspect'), ['url' => 'not an address at all'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('url');

    $this->actingAs($user)
        ->postJson(route('generations.inspect'), [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('url');

    Http::assertNothingSent();
});

it('reads the bytes, not the header, and names the picture it found', function () {
    Http::fake([
        INSPECT_URL => Http::response(inspectPng(), 200, ['Content-Type' => 'image/png']),
        JPEG_URL => Http::response(inspectJpeg(), 200, ['Content-Type' => 'application/octet-stream']),
    ]);

    $this->actingAs(creditUser())
        ->postJson(route('generations.inspect'), ['url' => INSPECT_URL])
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('format', 'PNG')
        ->assertJsonPath('url', INSPECT_URL);

    // A host that mislabels a JPEG still gets read correctly, because the signature came first.
    $this->actingAs(creditUser())
        ->postJson(route('generations.inspect'), ['url' => JPEG_URL])
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('format', 'JPEG');
});

it('trusts an image content type when the container is one it does not recognise', function () {
    Http::fake([
        INSPECT_URL => Http::response(str_repeat('A', 32), 200, ['Content-Type' => 'image/heic']),
    ]);

    $this->actingAs(creditUser())
        ->postJson(route('generations.inspect'), ['url' => INSPECT_URL])
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('format', 'HEIC');
});

it('says a page is a page even when the url ends in .png', function () {
    Http::fake([
        INSPECT_URL => Http::response(
            '<!DOCTYPE html><html><head><title>Not an image</title></head></html>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8'],
        ),
    ]);

    $this->actingAs(creditUser())
        ->postJson(route('generations.inspect'), ['url' => INSPECT_URL])
        ->assertOk()
        ->assertJsonPath('status', 'not-an-image')
        // The message is what the user reads instead of a Generate button, so it has to name what the
        // host actually served rather than repeat the complaint in the title.
        ->assertJsonPath(
            'message',
            fn (string $message) => str_contains(strtolower($message), 'text/html'),
        )
        ->assertJsonPath('contentType', 'text/html; charset=UTF-8');
});

it('reports what it could not reach instead of guessing, and says so in its own words', function () {
    Http::fake([
        'https://gone.example.test/x.png' => Http::response('nope', 404),
    ]);

    $this->actingAs(creditUser())
        ->postJson(route('generations.inspect'), ['url' => 'https://gone.example.test/x.png'])
        ->assertOk()
        ->assertJsonPath('status', 'unreachable')
        ->assertJsonPath('message', fn (string $message) => str_contains($message, '404'));

    Http::fake(fn () => throw new ConnectionException('connection refused'));

    $this->actingAs(creditUser())
        ->postJson(route('generations.inspect'), ['url' => INSPECT_URL])
        ->assertOk()
        ->assertJsonPath('status', 'unreachable');
});

it('asks a name that resolves nowhere instead of refusing it, because a dead host is not a forbidden one', function () {
    // Without this case the guard could report every dead host as internal and nobody would notice: the
    // request still goes out, and the transport is what says nothing answered.
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function addresses(string $host): array
        {
            return [];
        }
    });

    Http::fake(fn () => throw new ConnectionException('no answer'));

    $this->actingAs(creditUser())
        ->postJson(route('generations.inspect'), ['url' => INSPECT_URL])
        ->assertOk()
        ->assertJsonPath('status', 'unreachable');
});

it('will not be pointed at the machine it runs on, or at the address a cloud host keeps its secrets at', function () {
    // A catch-all fake is here on purpose: it would happily answer all three of these, so the only proof
    // that the host guard runs first is that nothing was sent at all.
    Http::fake();

    $addresses = [
        'http://127.0.0.1/x.png',
        'http://169.254.169.254/latest/meta-data/',
        'http://db.internal.test/x.png',
    ];

    foreach ($addresses as $internal) {
        $this->actingAs(creditUser())
            ->postJson(route('generations.inspect'), ['url' => $internal])
            ->assertOk()
            ->assertJsonPath('status', 'blocked')
            ->assertJsonPath('url', $internal);
    }

    Http::assertNothingSent();
});

it('answers the same address twice, because a url can change what it serves between the two', function () {
    Http::fake([INSPECT_URL => Http::response(inspectPng(), 200, ['Content-Type' => 'image/png'])]);

    $user = creditUser();

    $this->actingAs($user)->postJson(route('generations.inspect'), ['url' => INSPECT_URL])->assertOk();
    $this->actingAs($user)->postJson(route('generations.inspect'), ['url' => INSPECT_URL])->assertOk();

    Http::assertSentCount(2);
});

it('throttles the probe, since every call spends this server asking a stranger for bytes', function () {
    $route = collect(Route::getRoutes())
        ->first(fn ($route) => $route->getName() === 'generations.inspect');

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('throttle:30,1');
});
