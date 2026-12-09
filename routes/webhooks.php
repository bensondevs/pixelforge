<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use PromptEdit\Generations\Http\Controllers\PixelforgeWebhookController;
use PromptEdit\Generations\Http\Middleware\RecordPixelforgeWebhook;

/*
|--------------------------------------------------------------------------
| Webhook routes
|--------------------------------------------------------------------------
|
| Provider deliveries arrive on their own terms: no session, no CSRF token, no authenticated user, and
| a ten second budget before Pixelforge calls the delivery failed and starts retrying. They therefore
| cannot live in the web group, and `bootstrap/app.php` keeps them out of the CSRF check as well.
|
| The `api` group is the one that fits, and in this app it is nothing but binding substitution - no
| rate limiter, which matters because a limiter would turn the provider's retry curve into dropped
| terminal events. Verification happens in the route's own middleware, since a delivery has to be
| recorded and authenticated before anything reads its body.
|
*/

Route::prefix('webhooks')->middleware('api')->group(function (): void {
    Route::post('pixelforge', PixelforgeWebhookController::class)
        ->middleware(RecordPixelforgeWebhook::class)
        ->name('webhooks.pixelforge');
});
