<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Which Provider and Model a Generation Uses
    |--------------------------------------------------------------------------
    |
    | The AI SDK resolves a provider name to a gateway, so `provider` is what makes
    | a generation go to Pixelforge rather than to whatever else config/ai.php has
    | registered. It falls back to AI_PROVIDER - and leaving GENERATIONS_PROVIDER blank is
    | how you ask for that fallback - because the generate page and the estimate endpoint
    | have to agree on one answer, and two knobs that can disagree is a bug that only shows
    | up when someone switches providers. `model` is the default for rows that do not name
    | one; the provider's model is stored per generation because a user's history must keep
    | saying what actually ran.
    |
    */

    'provider' => env('GENERATIONS_PROVIDER') ?: env('AI_PROVIDER', 'pixelforge'),

    'model' => env('PIXELFORGE_MODEL', 'pixelforge-image-1'),

    /*
    |--------------------------------------------------------------------------
    | Waiting and Polling
    |--------------------------------------------------------------------------
    |
    | wait_timeout is how long the SDK's synchronous wait may block a request before
    | it gives up and leaves the row to the watcher; it mirrors the provider's own
    | documented ceiling, so it reads from the same variable rather than being set
    | twice. poll_interval is what the terminal observer sleeps between looks at a
    | generation nobody is watching. stale_after_seconds is the cut-off for the
    | sync command: a row that has not moved in that long is worth a GET, because
    | either the webhook was lost or the provider never accepted the job at all.
    |
    */

    'wait_timeout' => (int) env('PIXELFORGE_WAIT_TIMEOUT', 120),

    'poll_interval' => (int) env('PIXELFORGE_POLL_INTERVAL', 2),

    'stale_after_seconds' => (int) env('GENERATIONS_STALE_AFTER_SECONDS', 120),

    /*
    |--------------------------------------------------------------------------
    | Stored Images
    |--------------------------------------------------------------------------
    |
    | Pixelforge's own image URL stops working about a day after the generation
    | finishes, so the app keeps its own copy and the history page can still show a
    | picture a month later. image_disk is where that copy lives - public, because
    | the page links to it directly rather than streaming it through a controller.
    | It deliberately does not follow FILESYSTEM_DISK: that knob picks where uploads
    | go, the private default has no url root to hand out, and a generation whose
    | copy cannot be linked at is a history page that throws. image_path is the
    | directory within it, keyed by the generation's own uuid so two generations can
    | never overwrite each other.
    |
    */

    'image_disk' => env('GENERATIONS_IMAGE_DISK', 'public'),

    'image_path' => env('GENERATIONS_IMAGE_PATH', 'generations'),

    /*
    |--------------------------------------------------------------------------
    | Reference Images
    |--------------------------------------------------------------------------
    |
    | The provider accepts several reference pictures but bills 765 tokens for each,
    | so the count is capped here as well as in the form: the cap is what the hold is
    | estimated against, and a request that slipped past the form could otherwise be
    | billed for images nobody priced.
    |
    */

    'max_reference_images' => (int) env('GENERATIONS_MAX_REFERENCE_IMAGES', 4),

];
