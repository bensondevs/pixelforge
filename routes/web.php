<?php

use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Home\HomeController;
use Illuminate\Support\Facades\Route;

// The landing route keeps its name and its uri - the signed-out redirects and the shared credit prop are
// written against `home` - but it answers with the reviewer's handbook instead of the framework's splash.
Route::get('/', HomeController::class)->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    // The name and the url stay exactly as the inertia shorthand had them, so the sidebar, the breadcrumb
    // and every `route('dashboard')` in the suite keep working with a controller behind them.
    Route::get('dashboard', DashboardController::class)->name('dashboard');
});

require __DIR__ . '/admin.php';
require __DIR__ . '/credits.php';
require __DIR__ . '/generations.php';
require __DIR__ . '/settings.php';
