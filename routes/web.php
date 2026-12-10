<?php

use App\Http\Controllers\Dashboard\DashboardController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    // The name and the url stay exactly as the inertia shorthand had them, so the sidebar, the breadcrumb
    // and every `route('dashboard')` in the suite keep working with a controller behind them.
    Route::get('dashboard', DashboardController::class)->name('dashboard');
});

require __DIR__ . '/admin.php';
require __DIR__ . '/credits.php';
require __DIR__ . '/generations.php';
require __DIR__ . '/settings.php';
