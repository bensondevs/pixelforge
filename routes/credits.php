<?php

use App\Http\Controllers\Credits\CreditController;
use Illuminate\Support\Facades\Route;

/**
 * The credits page and its till.
 *
 * Both routes sit behind `verified`, which is a deliberate departure from the usual split between
 * "looking" and "buying". A real store would let an unverified account pay; this build has no payment
 * provider, so `credits.store` mints credits out of nothing. Letting an address-confirmation email that
 * was never opened raise a five-figure balance would make the verification gate on every spending
 * route decorative - and an unverified user cannot generate anything anyway, so nothing is lost.
 */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('credits', [CreditController::class, 'index'])->name('credits.index');
    Route::post('credits/purchase', [CreditController::class, 'store'])->name('credits.store');
});
