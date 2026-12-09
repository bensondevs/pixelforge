<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Markup
    |--------------------------------------------------------------------------
    |
    | Every user-facing charge is the provider cost plus this markup, rounded up
    | to whole cents. Provider costs themselves are stored as integer
    | nanodollars (1 USD = 1,000,000,000) so they reconcile exactly with the
    | Pixelforge usage endpoint.
    |
    */

    'markup_percent' => (int) env('CREDIT_MARKUP_PERCENT', 25),

    'charge_rounding' => 'ceil',

    'credit_unit' => 'cents',

    /*
    |--------------------------------------------------------------------------
    | Starting Balance
    |--------------------------------------------------------------------------
    |
    | Cents granted to a brand new account so the demo flow is usable before a
    | (fake) purchase happens.
    |
    */

    'signup_credits' => (int) env('CREDIT_SIGNUP_AMOUNT', 1_000),

    /*
    |--------------------------------------------------------------------------
    | Low Balance Threshold
    |--------------------------------------------------------------------------
    |
    | Below this many cents the UI starts nudging the user towards the credits
    | page, because one high-quality generation is roughly this expensive.
    |
    */

    'low_balance_cents' => (int) env('CREDIT_LOW_BALANCE_THRESHOLD', 200),

    /*
    |--------------------------------------------------------------------------
    | Preset Purchase Amounts
    |--------------------------------------------------------------------------
    */

    'purchase_presets' => [500, 2_000, 5_000],

    /*
    |--------------------------------------------------------------------------
    | Fallback Pricing
    |--------------------------------------------------------------------------
    |
    | Never used in production: the live rate and token tables always come from
    | the provider's pricing endpoint (cached, refreshed every ten minutes). This
    | block exists so the estimator works with no HTTP at all - in tests, in
    | offline development, and on a cold cache during a provider outage - and it is
    | a verbatim copy of the documented GET /v1/pricing payload. Values are US
    | dollars per 1M tokens; the token tables are the provider's counting rules.
    |
    */

    'fallback_pricing' => [
        'object' => 'pricing',
        'currency' => 'usd',
        'unit' => 'per_1m_tokens',
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'tokens' => [
            'characters_per_text_token' => 4,
            'text_token_variance' => 0.15,
            'per_reference_image' => 765,
            'output' => [
                'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
            ],
            'reasoning' => [
                'low' => ['min' => 0, 'max' => 500],
                'medium' => ['min' => 200, 'max' => 2000],
                'high' => ['min' => 1000, 'max' => 8000],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pricing Cache
    |--------------------------------------------------------------------------
    |
    | Where the fetched price table is memoised. The key names the provider because
    | the value is provider data, and it is written forever: the refresh command is
    | what replaces it, so an outage leaves the last good table in place.
    |
    */

    'pricing_cache_key' => 'ai:pricing:pixelforge',

];
