<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Support;

use Illuminate\Support\Str;
use PromptEdit\Pixelforge\Support\SignatureVerifier;

/**
 * A webhook delivery built the way Pixelforge builds one: the event envelope, the four documented
 * headers, and a signature over exactly the bytes the request will carry.
 *
 * The digest comes from the pixelforge module's own `SignatureVerifier::sign()` rather than a second
 * `hash_hmac` call here, so that a change to the wire format has to break one file instead of every
 * webhook test in the suite.
 *
 * `body()` matters as much as `headers()`. A signature covers raw bytes, never an equivalent document,
 * and `postJson()` encodes with no flags - so the bytes signed here and the bytes sent have to be
 * produced the same way, or every delivery would read as tampered.
 *
 * Not a *Test.php file, so the Modules suite does not collect it.
 */
final class SignedDelivery
{
    public const string SECRET = 'whsec_test_0123456789abcdef';

    /**
     * A well formed secret that is not ours, standing in for the key of another Pixelforge account.
     */
    public const string WRONG_SECRET = 'whsec_rotated_out_0123456789';

    /**
     * The event body around a generation payload.
     *
     * @param  array<string, mixed>  $generation
     * @return array<string, mixed>
     */
    public static function event(array $generation, string $type = 'generation.succeeded', ?string $id = null): array
    {
        return [
            'id' => $id ?? self::eventId(),
            'object' => 'event',
            'type' => $type,
            'created_at' => '2026-11-04T14:03:29Z',
            'data' => ['object' => $generation],
        ];
    }

    /**
     * The dashboard's connectivity test: an envelope with a message where a generation would be.
     *
     * @return array<string, mixed>
     */
    public static function ping(?string $id = null): array
    {
        return [
            'id' => $id ?? self::eventId(),
            'object' => 'event',
            'type' => 'ping',
            'created_at' => '2026-11-04T14:03:29Z',
            'data' => ['object' => ['message' => 'Pixelforge can reach your endpoint']],
        ];
    }

    /**
     * The documented id shape - `evt_` plus an unordered token, thirty characters and deliberately not
     * a uuid, which is why the column is a plain string.
     */
    public static function eventId(): string
    {
        return 'evt_' . Str::upper(Str::random(26));
    }

    /**
     * The four headers a delivery arrives with. Pass a null `$secret` for one that carries no signature
     * at all, which is what somebody probing the url without a key would send.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, string>
     */
    public static function headers(array $event, int $attempt = 1, ?string $secret = self::SECRET): array
    {
        $headers = [
            'Pixelforge-Event-Id' => (string) ($event['id'] ?? ''),
            'Pixelforge-Event-Type' => (string) ($event['type'] ?? ''),
            'Pixelforge-Delivery-Attempt' => (string) $attempt,
        ];

        if ($secret !== null) {
            $headers['Pixelforge-Signature'] = app(SignatureVerifier::class)->sign(self::body($event), time(), $secret);
        }

        return $headers;
    }

    /**
     * The bytes the harness will put on the wire, which is what the signature has to cover.
     *
     * @param  array<string, mixed>  $event
     */
    public static function body(array $event): string
    {
        return (string) json_encode($event);
    }

    /**
     * The same delivery with one number in it changed after signing - the shape of somebody who has our
     * url but not our secret.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public static function tampered(array $event): array
    {
        // Written out rather than through `Arr::set()`, which takes the array by reference and hands back
        // the deepest level it touched - a helper that returned `['output_tokens' => …]` instead of the
        // event would look like a tamper while testing nothing but the shape rules.
        $event['data']['object']['usage']['output_tokens'] = 999_999;

        return $event;
    }
}
