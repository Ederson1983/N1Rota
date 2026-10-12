<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\DailyTargetController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DriverProfileController;
use App\Http\Controllers\Api\V1\EarningController;
use App\Http\Controllers\Api\V1\FinancialGoalsController;
use App\Http\Controllers\Api\V1\FinancialSettingsController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OperatingExpenseController;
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

            Route::put('account', [AccountController::class, 'update'])->name('account.update');

            Route::apiResource('profiles', DriverProfileController::class)->only(['index', 'store', 'show']);

            Route::scopeBindings()->group(function (): void {
                Route::apiResource('profiles.earnings', EarningController::class);
                Route::apiResource('profiles.operating-expenses', OperatingExpenseController::class);
            });

            Route::prefix('profiles/{profile}')->name('profiles.')->group(function (): void {
                Route::get('dashboard', DashboardController::class)->name('dashboard');
                Route::get('daily-target', DailyTargetController::class)->name('daily-target');
                Route::get('financial-settings', [FinancialSettingsController::class, 'show'])->name('financial-settings.show');
                Route::put('financial-settings', [FinancialSettingsController::class, 'update'])->name('financial-settings.update');
                Route::get('goals', [FinancialGoalsController::class, 'show'])->name('goals.show');
                Route::put('goals', [FinancialGoalsController::class, 'update'])->name('goals.update');
            });
        });
    });
});
