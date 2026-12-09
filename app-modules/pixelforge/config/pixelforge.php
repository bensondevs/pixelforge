<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | HTTP Timeouts
    |--------------------------------------------------------------------------
    |
    | Secrets and the base URL deliberately do not live here: they belong to
    | config/ai.php's providers.pixelforge block, which is what the AI SDK hands to
    | the provider. This file only carries the runtime knobs that are not secrets.
    |
    | http_timeout is how long a single request may take. Null means "whatever the
    | provider block says", which is PIXELFORGE_HTTP_TIMEOUT or the documented 20
    | seconds, so the timeout stays configured in one place. connect_timeout is kept
    | short because the API is a public host and a stalled socket should fail over to
    | a retry long before a worker times out.
    |
    */

    'http_timeout' => null,

    'connect_timeout' => (int) env('PIXELFORGE_CONNECT_TIMEOUT', 5),

    /*
    |--------------------------------------------------------------------------
    | Outbound Request Recording
    |--------------------------------------------------------------------------
    |
    | Every provider call is written to the pixelforge_outbounds table so the admin
    | can see what was actually sent. Secrets are redacted and bodies truncated on
    | the way in. The limit is characters of body stored per row, not bytes on the
    | wire: an image download is recorded as a stub regardless.
    |
    */

    'record_outbounds' => (bool) env('PIXELFORGE_RECORD_OUTBOUNDS', true),

    'outbound_body_limit' => (int) env('PIXELFORGE_OUTBOUND_BODY_LIMIT', 20_000),

    /*
    |--------------------------------------------------------------------------
    | Webhook Signature Tolerance
    |--------------------------------------------------------------------------
    |
    | The docs specify 300 seconds between the `t=` signature timestamp and receipt
    | before a delivery is rejected, which bounds replay attacks without failing a
    | retry that queued for a few minutes behind an outage.
    |
    */

    'webhook_tolerance_seconds' => (int) env('PIXELFORGE_WEBHOOK_TOLERANCE', 300),

    /*
    |--------------------------------------------------------------------------
    | Pricing Cache Key
    |--------------------------------------------------------------------------
    |
    | Must match finance's pricing_cache_key: the refreshed snapshot is the price
    | list the estimator uses, so one key has to be shared rather than two.
    |
    */

    'pricing_cache_key' => 'ai:pricing:pixelforge',

    /*
    |--------------------------------------------------------------------------
    | Provider Limits We Enforce Before Asking
    |--------------------------------------------------------------------------
    |
    | Reference images each bill 765 input-image tokens and the API caps a request at
    | four; the usage endpoint refuses a range longer than 92 days. Checking locally
    | turns those into instant, explainable failures instead of a 422 after a request
    | has already been recorded and billed against our retry budget.
    |
    */

    'max_reference_images' => 4,

    'max_usage_days' => 92,

];
