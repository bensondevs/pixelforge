<?php

use App\Http\Controllers\Generations\EstimateController;
use App\Http\Controllers\Generations\GenerateController;
use App\Http\Controllers\Generations\GenerationController;
use App\Http\Controllers\Generations\InspectReferenceImageController;
use Illuminate\Support\Facades\Route;

/**
 * The generation screens, and the one thing every route here has in common: they either move money or
 * reveal someone's pictures, so they require a signed-in account. Nothing waits on a confirmed email
 * address - ownership is what protects a wallet and a gallery, and both are enforced downstream by the
 * policy and by the ledger.
 *
 * The estimate sits under the same group even though it writes nothing. It prices a prompt using the
 * same numbers as a submission, and an anonymous visitor with a script could otherwise ask Pixelforge's
 * price list as often as they liked.
 *
 * The image probe is under it for the same reason and carries its own throttle: it makes this server
 * fetch from an address a user typed, so thirty checks a minute per account is the limit the feature
 * needs and the ceiling the box can live with.
 */
Route::middleware(['auth'])->group(function () {
    Route::get('generate', GenerateController::class)->name('generations.create');
    Route::post('generate', [GenerateController::class, 'store'])->name('generations.store');
    Route::post('generate/estimate', EstimateController::class)->name('generations.estimate');
    Route::post('generate/inspect-image', InspectReferenceImageController::class)
        ->name('generations.inspect')
        ->middleware('throttle:30,1');

    Route::get('generations', [GenerationController::class, 'index'])->name('generations.index');
    Route::get('generations/{generation:uuid}', [GenerationController::class, 'show'])->name('generations.show');
    Route::post('generations/{generation:uuid}/retry', [GenerationController::class, 'retry'])
        ->name('generations.retry');
});
