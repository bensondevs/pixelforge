<?php

use App\Http\Controllers\Credits\CreditController;
use Illuminate\Support\Facades\Route;

/**
 * The credits page and its till.
 *
 * Both routes need only a signed-in account. The gate that used to sit beside `auth` - a confirmed email
 * address - was protecting nothing here: there is no payment provider, so `credits.store` mints credits
 * out of nothing and every cent on this page is test money whether or not anybody opened an inbox. A real
 * checkout would still put confirmation in front of the purchase, but it would belong to the provider's
 * signed webhook rather than to this group. `tests/Feature/Credits/CreditTest.php` pins the till open.
 */
Route::middleware(['auth'])->group(function () {
    Route::get('credits', [CreditController::class, 'index'])->name('credits.index');
    Route::post('credits/purchase', [CreditController::class, 'store'])->name('credits.store');
});
