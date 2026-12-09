<?php

use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
});

require __DIR__ . '/admin.php';
require __DIR__ . '/credits.php';
require __DIR__ . '/generations.php';
require __DIR__ . '/settings.php';
