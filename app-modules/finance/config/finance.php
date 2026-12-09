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
    | Fallback Rates
    |--------------------------------------------------------------------------
    |
    | Never used in production: the live rate table always comes from the
    | provider's pricing endpoint (cached). These exist so tests and offline
    | development can price a generation without HTTP. Keys mirror the
    | provider's payload exactly, and values are USD per 1M tokens.
    |
    */

    'fallback_rates' => [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ],

    'characters_per_text_token' => 4,

    'text_token_variance' => 0.15,

    'tokens_per_reference_image' => 765,

    /*
    |--------------------------------------------------------------------------
    | Pricing Cache
    |--------------------------------------------------------------------------
    */

    'pricing_cache_key' => 'ai:pricing:pixelforge',

];
