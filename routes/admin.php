<?php

use App\Http\Controllers\Admin\SpendReportController;
use Illuminate\Support\Facades\Route;

/**
 * The screens that show one person's data to somebody else.
 *
 * `can:admin` is the only reason this file exists as a separate group: a route that lists every user's
 * spend and every email address cannot be reached by an account that merely signed up. The gate behind
 * it is `Gate::define('admin')`, and `Gate::before()` is what lets an admin through the owner-only
 * policies elsewhere in the app - both are wired in `AppServiceProvider::configureAuthorization()`, not
 * here, so there is one place to look when the question is who can see what.
 */
Route::middleware(['auth', 'verified', 'can:admin'])->group(function () {
    Route::get('admin/report', SpendReportController::class)->name('admin.report');
});
