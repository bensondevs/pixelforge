<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Support;

use PromptEdit\Pixelforge\Exceptions\PixelforgeNotConfigured;

/**
 * Decides whether a webhook delivery really came from Pixelforge.
 *
 * The scheme is the one the api reference documents - a `Pixelforge-Signature` header of
 * `t=<unix seconds>,v1=<hex hmac>` computed over `"{$t}.{$raw body}"`. Two details carry all the
 * security in this file, and both are easy to lose in a refactor: the input is the request's raw
 * bytes, never a decoded-and-re-encoded payload (a json round trip does not preserve the bytes, and
 * verifying against one would accept any body that happens to parse), and the comparison is
 * `hash_equals`, never `===`, because a digest compared byte-by-byte leaks itself to anybody who
 * can time the endpoint.
 *
 * The timestamp is checked before any hmac is computed, so a replay of an old delivery is rejected
 * cheaply, and both directions of clock skew count - a stamp from the future is as unverifiable as
 * one from last week.
 */
final class PixelforgeSignatureVerifier
{
    public function __construct(private readonly PixelforgeConfig $config) {}

    /**
     * @param  string  $signatureHeader  the `Pixelforge-Signature` header, exactly as received
     * @param  string  $rawBody  the request body as bytes, before any decoding
     * @param  string|null  $secret  overrides the configured signing secret, for a key rotation
     * @param  int|null  $timestamp  the current time, injectable so a test need not race the clock
     */
    public function verify(string $signatureHeader, string $rawBody, ?string $secret = null, ?int $timestamp = null): bool
    {
        $secret = $secret ?? $this->config->webhookSecret();

        if ($secret === null || $secret === '') {
            // Nothing to check against means nothing may be trusted - a missing secret is a reason
            // to refuse deliveries, never a reason to wave them through.
            return false;
        }

        $signedAt = self::timestampOf($signatureHeader);

        if ($signedAt === null) {
            return false;
        }

        if (abs(($timestamp ?? time()) - $signedAt) > $this->config->webhookToleranceSeconds()) {
            return false;
        }

        $expected = hash_hmac('sha256', $signedAt . '.' . $rawBody, $secret);

        // A delivery can legitimately carry more than one digest while a secret is being rotated,
        // so every candidate gets the same constant-time comparison and none of them is a shortcut.
        foreach (self::signaturesOf($signatureHeader) as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The header a delivery would have to carry, which is how the tests and a replay tool produce one
     * without re-implementing this class's expectations in two places.
     *
     * Signing refuses to invent a digest it cannot back up: a header computed against a null secret
     * would look valid in a log and fail in `verify()`.
     */
    public function sign(string $rawBody, int $timestamp, ?string $secret = null): string
    {
        $secret = $secret ?? $this->config->webhookSecret();

        if ($secret === null || $secret === '') {
            throw PixelforgeNotConfigured::missing(['webhook_secret']);
        }

        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }

    /**
     * The stamp the digest was computed over, or null for a header that does not describe one.
     */
    private static function timestampOf(string $header): ?int
    {
        foreach (self::fields($header) as [$key, $value]) {
            if ($key === 't' && ctype_digit($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function signaturesOf(string $header): array
    {
        $signatures = [];

        foreach (self::fields($header) as [$key, $value]) {
            if ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        return $signatures;
    }

    /**
     * The header split on `,` and `=`, keeping the first `=` of each pair as the separator.
     *
     * Deliberately strict: no trimming, no tolerance for other separators, no forgiving spelling of
     * a field name. A header this class cannot read is a header this class did not verify. Pairs are
     * returned as a list rather than a map because a rotating secret appears in the same header twice,
     * and the second one must not overwrite the first.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function fields(string $header): array
    {
        $fields = [];

        foreach (explode(',', $header) as $piece) {
            $key = strstr($piece, '=', true);

            if ($key === false || $key === '') {
                continue;
            }

            $fields[] = [$key, substr($piece, strlen($key) + 1)];
        }

        return $fields;
    }
}
