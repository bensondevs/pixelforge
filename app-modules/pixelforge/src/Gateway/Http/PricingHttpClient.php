<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Gateway\Http;

use PromptEdit\Pixelforge\DataTransferObjects\PixelforgePriceTable;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;

/**
 * GET /v1/pricing.
 *
 * The documented rate list carries no credentials, and that is the point: finance has to be able
 * to quote a price before anybody has a key, and a cached refresh should not fail because a
 * deployment forgot to set one. It is also the only reason the estimate for a generation can be
 * checked against the provider rather than against a number typed into a config file.
 */
final class PricingHttpClient extends AbstractHttpClient
{
    protected bool $authenticated = false;

    /**
     * @throws \Illuminate\Http\Client\RequestException on a non-2xx response
     */
    public function current(): PixelforgePriceTable
    {
        $response = $this->send(
            kind: PixelforgeOutboundKind::Pricing,
            method: 'GET',
            uri: 'pricing',
        );

        return PixelforgePriceTable::fromPayload($this->json($response));
    }
}
