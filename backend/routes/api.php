<?php

use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DriverProfileController;
use App\Http\Controllers\Api\V1\EarningController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\TenantContextController;
use App\Http\Middleware\EnsureGuest;
use App\Http\Middleware\RequireStatefulSession;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::middleware([RequireStatefulSession::class, EnsureGuest::class])
        ->prefix('auth')
        ->name('auth.')
        ->group(function (): void {
            Route::post('register', RegisterController::class)->middleware('throttle:register')->name('register');
            Route::post('login', [SessionController::class, 'store'])->middleware('throttle:login')->name('login');
        });

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('auth/logout', [SessionController::class, 'destroy'])
            ->middleware(RequireStatefulSession::class)
            ->name('auth.logout');
        Route::get('me', MeController::class)->name('me');

        Route::middleware('tenant')->group(function (): void {
            Route::get('tenant-context', TenantContextController::class)->name('tenant-context');

            Route::apiResource('profiles', DriverProfileController::class)->only(['index', 'store', 'show']);

            Route::scopeBindings()->group(function (): void {
                Route::apiResource('profiles.earnings', EarningController::class);
                Route::get('profiles/{profile}/dashboard', DashboardController::class)->name('profiles.dashboard');
            });
        });
    });
});
