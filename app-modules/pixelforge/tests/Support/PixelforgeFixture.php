<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Support;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * The provider payloads captured from the API reference, shared by the module's tests.
 *
 * Every DTO test asserts against these files rather than a hand-written array, because the
 * whole point of the module is that it matches what Pixelforge actually sends - a fixture
 * typed from memory would let a wrong key name pass while the live API rejected it.
 *
 * Not a *Test.php file, so the Modules suite does not collect it.
 */
final class PixelforgeFixture
{
    /**
     * @return array<string, mixed>
     */
    public static function payload(string $name): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode(self::raw($name), true, 512, JSON_THROW_ON_ERROR);

        return $payload;
    }

    /**
     * The bytes as sent, which is what a webhook signature has to be computed over.
     */
    public static function raw(string $name): string
    {
        $path = dirname(__DIR__) . '/fixtures/' . $name . '.json';

        if (! is_readable($path)) {
            throw new RuntimeException("Pixelforge fixture [{$name}] is missing from {$path}.");
        }

        return (string) file_get_contents($path);
    }

    /**
     * A fixture as the response object a client would have received.
     *
     * `Http::response()` hands back a promise in Laravel 13 - right for a fake, wrong for the
     * recorder, which is called with the concrete response. Building it here keeps that difference
     * in one place instead of in every test that wants a row recorded.
     */
    public static function response(string $body, int $status = 200, array $headers = []): Response
    {
        return new Response(Factory::psr7Response($body, $status, $headers));
    }
}
