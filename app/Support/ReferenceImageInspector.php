<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Whether an address a user typed actually serves a picture, answered by looking at the picture.
 *
 * The bytes outrank the header on purpose. A host can say anything about itself - the case this exists
 * for is a login page behind a url ending in `.png`, serving `text/html` and cheerfully accepting the
 * request - and only the first twelve bytes of a file are the provider's problem, because Pixelforge
 * fetches the whole thing and charges for it whether or not it decodes.
 *
 * The host guard runs before anything is fetched. `filter_var()` with both the private and reserved
 * flags refuses loopback, RFC1918, link-local - which is where `169.254.169.254` lives - and the other
 * reserved blocks, so this app never becomes a way to reach its own network. Redirects are followed
 * because real image hosts use them, three at most, and the address they land on is put through the same
 * guard: a public host that hops to an internal one is the bypass the guard would otherwise be there to
 * invite. It does not refuse the carrier-grade NAT range `100.64.0.0/10`.
 *
 * The names are turned into addresses by {@see HostResolver()}, which is a seam rather than a convenience:
 * what a resolver answers says something about this machine, not about the url somebody pasted.
 */
final readonly class ReferenceImageInspector
{
    /** Enough bytes for every signature below; the longest one needs twelve. */
    private const HEAD = 32;

    private const TIMEOUT = 6;

    private const REDIRECTS = 3;

    /** The ISO-BMFF still-image brands. The video ones (`isom`, `mp41`, `qt`) are not references. */
    private const CONTAINER_BRANDS = ['avif', 'avis', 'mif1'];

    public function __construct(private readonly HostResolver $hosts) {}

    /**
     * @return array{status: string, format: string|null, contentType: string|null, message: string}
     */
    public function inspect(string $url): array
    {
        if (($refusal = $this->internalAddress($url)) !== null) {
            return $refusal;
        }

        try {
            $response = Http::timeout(self::TIMEOUT)
                ->withOptions(['allow_redirects' => ['max' => self::REDIRECTS]])
                ->withHeaders(['Range' => 'bytes=0-' . (self::HEAD - 1)])
                ->get($url);
        } catch (ConnectionException) {
            return $this->verdict(
                'unreachable',
                'Nothing answered at that address, so this app cannot tell what it serves.',
            );
        }

        // Where the transport actually ended up. `null` is what a test double reports, and no double has
        // redirected, so this only ever runs against a real host.
        $landed = $response->effectiveUri();
        $landedUrl = $landed === null ? '' : (string) $landed;

        if ($landedUrl !== '' && $landedUrl !== $url && $this->internalAddress($landedUrl) !== null) {
            return $this->verdict(
                'blocked',
                'That address redirects into a private or reserved network, which Pixelforge could not fetch either.',
            );
        }

        $contentType = $response->header('Content-Type');

        if ($response->failed()) {
            return $this->verdict(
                'unreachable',
                'That host answered ' . $response->status() . ', so there is no file to look at.',
                contentType: $contentType,
            );
        }

        $head = substr($response->body(), 0, self::HEAD);

        if ($head === '') {
            return $this->verdict(
                'not-an-image',
                'That address answered with no bytes at all.',
                contentType: $contentType,
            );
        }

        $format = $this->signature($head) ?? $this->declaredImage($contentType);

        if ($format !== null) {
            return $this->verdict(
                'ok',
                'A ' . $format . ' image.',
                format: $format,
                contentType: $contentType,
            );
        }

        return $this->verdict(
            'not-an-image',
            'That address serves ' . ($this->mediaType($contentType) ?? 'something with no type at all')
                . ', not an image.',
            contentType: $contentType,
        );
    }

    /**
     * The refusal when an address belongs to a network this app should not read from, or null when the
     * address is public enough to ask.
     *
     * @return array{status: string, format: string|null, contentType: string|null, message: string}|null
     */
    private function internalAddress(string $url): ?array
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return $this->verdict('blocked', 'That is not an address anything could be fetched from.');
        }

        $host = trim($host, '[]');

        // A name that resolves to nothing is not a refusal: the fetch below fails and says so, which is
        // the answer the user needs and keeps the outcome in the requester's hands rather than a resolver's.
        foreach ($this->hosts->addresses($host) as $address) {
            $public = filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            );

            if ($public === false) {
                return $this->verdict(
                    'blocked',
                    'That address is inside a private or reserved network, which Pixelforge could not fetch either.',
                );
            }
        }

        return null;
    }

    /**
     * The format named by the file's own first bytes, or null when they say nothing.
     */
    private function signature(string $head): ?string
    {
        if (str_starts_with(substr($head, 4, 4), 'ftyp')) {
            return in_array(substr($head, 8, 4), self::CONTAINER_BRANDS, true) ? 'AVIF' : null;
        }

        return match (true) {
            str_starts_with($head, "\x89PNG") => 'PNG',
            str_starts_with($head, "\xFF\xD8\xFF") => 'JPEG',
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => 'GIF',
            str_starts_with($head, 'RIFF') && str_starts_with(substr($head, 8, 4), 'WEBP') => 'WEBP',
            str_starts_with($head, 'BM') => 'BMP',
            str_starts_with($head, "II\x2A\x00"), str_starts_with($head, "MM\x00\x2A") => 'TIFF',
            str_starts_with($head, "\x00\x00\x01\x00") => 'ICO',
            default => null,
        };
    }

    /**
     * The last resort: a container this app does not know a signature for, claimed as an image by the
     * host's own `image/*` header.
     */
    private function declaredImage(string $contentType): ?string
    {
        $media = $this->mediaType($contentType);

        return $media !== null && str_starts_with($media, 'image/')
            ? strtoupper(substr($media, strlen('image/')))
            : null;
    }

    /**
     * The type without its parameters: `text/html; charset=UTF-8` is the same kind of thing as
     * `text/html`, and the sentence is about the kind.
     */
    private function mediaType(string $contentType): ?string
    {
        $media = trim(explode(';', $contentType)[0]);

        return $media === '' ? null : $media;
    }

    /**
     * @return array{status: string, format: string|null, contentType: string|null, message: string}
     */
    private function verdict(
        string $status,
        string $message,
        ?string $format = null,
        ?string $contentType = null,
    ): array {
        return [
            'status' => $status,
            'format' => $format,
            'contentType' => $contentType === '' ? null : $contentType,
            'message' => $message,
        ];
    }
}
