<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\Support;

use PromptEdit\Pixelforge\Exceptions\PixelforgeNotConfigured;
use PromptEdit\Pixelforge\Support\PixelforgeSignatureVerifier;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;

/**
 * The one check that stands between a public endpoint and somebody else's image credits.
 *
 * A webhook body is attacker-controllable text, so the two ways this can be wrong are both
 * catastrophic and both silent: a comparison that accepts a re-encoded payload accepts anything, and
 * a comparison that leaks timing leaks the signature one byte at a time. Every test here is written
 * against a signature produced by `sign()` rather than a hard-coded digest, so the expected value
 * comes from an independent path and the format is pinned by the same code that reads it.
 */
function verifier(array $provider = [], array $module = []): PixelforgeSignatureVerifier
{
    return new PixelforgeSignatureVerifier(PixelforgeClients::config($provider, $module));
}

function webhookBody(): string
{
    return PixelforgeFixture::raw('event_succeeded');
}

/**
 * A stamp offset from the local clock, which is what the tolerance window is measured against.
 * The offsets stay well clear of the boundary: sign() and verify() read the clock a moment
 * apart, so a test balanced on 300 seconds would fail once a minute.
 */
function deliveredAt(int $offsetSeconds = 0): int
{
    return time() + $offsetSeconds;
}

it('accepts a signature over the exact bytes it received', function () {
    $verifier = verifier();

    $header = $verifier->sign(webhookBody(), deliveredAt());

    expect($verifier->verify($header, webhookBody()))->toBeTrue();
});

it('rejects a body that changed on the way in', function () {
    $verifier = verifier();
    $tampered = str_replace('"user_id": "42"', '"user_id": "99"', webhookBody());

    expect($tampered)->not->toBe(webhookBody())
        ->and($verifier->verify($verifier->sign(webhookBody(), deliveredAt()), $tampered))->toBeFalse();
});

it('rejects a payload that was decoded and re-encoded first', function () {
    $verifier = verifier();

    // The signature is over bytes. Whoever handles the event may parse the json however they like,
    // but the check has to happen before that, against the string as it arrived.
    $reEncoded = (string) json_encode(json_decode(webhookBody(), true), JSON_PRETTY_PRINT);

    expect($reEncoded)->not->toBe(webhookBody())
        ->and($verifier->verify($verifier->sign(webhookBody(), deliveredAt()), $reEncoded))->toBeFalse();
});

it('rejects a signature made with another key', function () {
    $header = verifier()->sign(webhookBody(), deliveredAt());

    expect(verifier(['webhook_secret' => 'whsec_ffffffffffffffff'])
        ->verify($header, webhookBody()))->toBeFalse();
});

it('rejects a delivery older than the tolerance window', function () {
    $verifier = verifier();

    expect($verifier->verify($verifier->sign(webhookBody(), deliveredAt(-330)), webhookBody()))->toBeFalse()
        ->and($verifier->verify($verifier->sign(webhookBody(), deliveredAt(-100)), webhookBody()))->toBeTrue();
});

it('rejects a delivery stamped in the future', function () {
    $verifier = verifier();

    expect($verifier->verify($verifier->sign(webhookBody(), deliveredAt(330)), webhookBody()))->toBeFalse();
});

it('honours a tolerance configured for the module', function () {
    $verifier = verifier(module: ['webhook_tolerance_seconds' => 30]);

    expect($verifier->verify($verifier->sign(webhookBody(), deliveredAt(-60)), webhookBody()))->toBeFalse()
        ->and($verifier->verify($verifier->sign(webhookBody(), deliveredAt(-10)), webhookBody()))->toBeTrue();
});

it('accepts any signature the provider is publishing, which is how a key rotation survives', function () {
    $verifier = verifier();
    $timestamp = deliveredAt();

    $rotating = 't=' . $timestamp
        . ',v1=' . hash_hmac('sha256', $timestamp . '.' . webhookBody(), 'whsec_old_wholeheartedly')
        . ',v1=' . hash_hmac('sha256', $timestamp . '.' . webhookBody(), PixelforgeClients::WEBHOOK_SECRET);

    expect($verifier->verify($rotating, webhookBody()))->toBeTrue();
});

it('refuses a header that is not a signature', function (string $header) {
    expect(verifier()->verify($header, webhookBody()))->toBeFalse();
})->with([
    'an empty header' => '',
    'no timestamp' => 'v1=' . str_repeat('a', 64),
    'no signature' => 't=' . deliveredAt(),
    'a timestamp that is not a number' => 't=soon,v1=' . str_repeat('a', 64),
    'a negative timestamp' => 't=-1,v1=' . str_repeat('a', 64),
    'semicolons instead of commas' => 't=' . deliveredAt() . ';v1=' . str_repeat('a', 64),
    'spaces after separators' => 't= ' . deliveredAt() . ', v1=' . str_repeat('a', 64),
    'the bare digest' => str_repeat('a', 64),
]);

it('fails closed when no webhook secret is configured', function () {
    $verifier = verifier(['webhook_secret' => null]);
    $header = verifier()->sign(webhookBody(), deliveredAt());

    expect($verifier->verify($header, webhookBody()))->toBeFalse();
});

it('refuses to sign without a secret rather than producing an unverifiable header', function () {
    expect(fn () => verifier(['webhook_secret' => null])->sign(webhookBody(), deliveredAt()))
        ->toThrow(PixelforgeNotConfigured::class);
});

it('writes the header the same way it reads it', function () {
    $timestamp = deliveredAt();

    expect(verifier()->sign(webhookBody(), $timestamp))
        ->toMatch('/^t=' . $timestamp . ',v1=[0-9a-f]{64}$/')
        ->and(verifier()->verify(verifier()->sign(webhookBody(), $timestamp), webhookBody(), timestamp: $timestamp))
        ->toBeTrue();
});
