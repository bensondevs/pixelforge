<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Feature\Gateway\Http;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use PromptEdit\Pixelforge\Exceptions\PixelforgeDateRangeTooLong;
use PromptEdit\Pixelforge\Exceptions\PixelforgeRateLimited;
use PromptEdit\Pixelforge\Exceptions\PixelforgeValidationFailed;
use PromptEdit\Pixelforge\Models\PixelforgeOutbound;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeClients;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;
use RuntimeException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The mapping has to happen inside the client, not above it.
 *
 * Every caller of these clients - the image gateway, the pricing snapshot, the reconcile command -
 * needs the same translation, and the one that has to get it right is the code that opens the
 * socket. Two things are worth pinning here: that a provider failure reaches the caller as an SDK
 * exception the failover logic can classify, and that the outbound row still holds the raw
 * transport failure, because the log is what an engineer reads to see the status and body Pixelforge
 * actually returned rather than the paraphrase the application threw.
 */
beforeEach(function () {
    config()->set('ai.providers.pixelforge', PixelforgeClients::provider());
});

it('raises a rate limit the queue can back off from and logs the raw failure', function () {
    Http::fake([
        'https://pixelforge.test/v1/generations' => Http::response(
            PixelforgeFixture::raw('error_rate_limited'),
            429,
            ['Retry-After' => '7'],
        ),
    ]);

    try {
        PixelforgeClients::generations()->create(['prompt' => 'A lighthouse at dawn'], 'idem_01JC2Z8Q4N');
        $this->fail('the client should have raised the throttle');
    } catch (PixelforgeRateLimited $exception) {
        expect($exception)->toBeInstanceOf(FailoverableException::class)
            ->and($exception->retryAfterSeconds())->toBe(7);
    }

    $row = PixelforgeOutbound::sole();

    expect($row->response_status)->toBe(429)
        ->and($row->exception)->toStartWith(RequestException::class)
        ->and($row->request_headers['Authorization'])->toBe('Bearer ***cdef');
});

it('raises the sdk key error for a rejected credential, which is not worth failing over', function () {
    Http::fake([
        'https://pixelforge.test/v1/pricing' => Http::response(
            PixelforgeFixture::raw('error_invalid_api_key'),
            401,
        ),
    ]);

    // Pricing sends no api key at all, so a 401 here is the provider rejecting the host; the
    // exception still has to be the one the SDK recognizes, and still not failoverable.
    try {
        PixelforgeClients::pricing()->current();
        $this->fail('the client should have raised the key error');
    } catch (InvalidApiKeyException $exception) {
        expect($exception)->not->toBeInstanceOf(FailoverableException::class)
            ->and($exception->provider)->toBe('pixelforge');
    }
});

it('raises a provider date-range rejection as the local guard would have', function () {
    Http::fake([
        'https://pixelforge.test/v1/usage*' => Http::response(
            '{"error":{"type":"invalid_request_error","code":"date_range_too_long","message":"The range may not span more than 92 days."}}',
            422,
        ),
    ]);

    // A one-day window clears the local guard, so this can only be the provider's own answer.
    $day = CarbonImmutable::parse('2026-11-01');

    try {
        PixelforgeClients::usage()->daily($day, $day);
        $this->fail('the client should have raised the range error');
    } catch (PixelforgeDateRangeTooLong $exception) {
        expect($exception)->toBeInstanceOf(PixelforgeValidationFailed::class)
            ->and($exception->providerMessage())->toBe('The range may not span more than 92 days.');
    }
});

it('turns an unreachable provider into a failoverable connection error', function () {
    Http::fake(function () {
        throw new ConnectionException('Could not resolve host: pixelforge.test');
    });

    try {
        PixelforgeClients::generations()->retrieve('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');
        $this->fail('the client should have raised the connection error');
    } catch (ProviderConnectionException $exception) {
        expect($exception)->toBeInstanceOf(FailoverableException::class)
            ->and($exception->getPrevious())->toBeInstanceOf(ConnectionException::class);
    }

    expect(PixelforgeOutbound::sole()->exception)->toStartWith(ConnectionException::class);
});

it('leaves a bug alone instead of blaming it on the provider', function () {
    Http::fake(function () {
        throw new RuntimeException('a test double blew up');
    });

    try {
        PixelforgeClients::generations()->list();
        $this->fail('the client should have rethrown the bug');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('a test double blew up')
            ->and($exception)->not->toBeInstanceOf(FailoverableException::class);
    }

    expect(PixelforgeOutbound::sole()->exception)->toStartWith(RuntimeException::class);
});
