<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\DailyTargetController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DebtController;
use App\Http\Controllers\Api\V1\DriverProfileController;
use App\Http\Controllers\Api\V1\EarningController;
use App\Http\Controllers\Api\V1\FinancialGoalsController;
use App\Http\Controllers\Api\V1\FinancialSettingsController;
use App\Http\Controllers\Api\V1\MaintenanceController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MeiController;
use App\Http\Controllers\Api\V1\OperatingExpenseController;
use App\Http\Controllers\Api\V1\PersonalExpenseController;
use App\Http\Controllers\Api\V1\RentalController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\TenantContextController;
use App\Http\Controllers\Api\V1\VehicleController;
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

            Route::prefix('mei')->name('mei.')->group(function (): void {
                Route::get('/', [MeiController::class, 'index'])->name('index');
                Route::put('limit', [MeiController::class, 'saveLimit'])->name('limit');
                Route::put('{month}', [MeiController::class, 'saveRecord'])->name('records.save');
                Route::delete('{month}', [MeiController::class, 'destroyRecord'])->name('records.destroy');
            });

            Route::apiResource('profiles', DriverProfileController::class)->only(['index', 'store', 'show']);

            Route::scopeBindings()->group(function (): void {
                Route::apiResource('profiles.earnings', EarningController::class);
                Route::apiResource('profiles.operating-expenses', OperatingExpenseController::class);
                Route::apiResource('profiles.personal-expenses', PersonalExpenseController::class)->except(['show']);
                Route::post('profiles/{profile}/personal-expenses/{personal_expense}/payment', [PersonalExpenseController::class, 'pay'])->name('profiles.personal-expenses.pay');
                Route::delete('profiles/{profile}/personal-expenses/{personal_expense}/payment', [PersonalExpenseController::class, 'unpay'])->name('profiles.personal-expenses.unpay');
                Route::apiResource('profiles.debts', DebtController::class);
                Route::post('profiles/{profile}/debts/{debt}/installments/{number}/payment', [DebtController::class, 'pay'])->name('profiles.debts.installments.pay');
                Route::delete('profiles/{profile}/debts/{debt}/installments/{number}/payment', [DebtController::class, 'unpay'])->name('profiles.debts.installments.unpay');
                Route::delete('profiles/{profile}/rental/payments/{rental_payment}', [RentalController::class, 'destroyPayment'])->name('profiles.rental.payments.destroy');
                Route::apiResource('profiles.maintenance-records', MaintenanceController::class)->only(['update', 'destroy']);
            });

            Route::prefix('profiles/{profile}')->name('profiles.')->group(function (): void {
                Route::get('dashboard', DashboardController::class)->name('dashboard');
                Route::get('daily-target', DailyTargetController::class)->name('daily-target');
                Route::get('financial-settings', [FinancialSettingsController::class, 'show'])->name('financial-settings.show');
                Route::put('financial-settings', [FinancialSettingsController::class, 'update'])->name('financial-settings.update');
                Route::get('goals', [FinancialGoalsController::class, 'show'])->name('goals.show');
                Route::put('goals', [FinancialGoalsController::class, 'update'])->name('goals.update');
                Route::get('rental', [RentalController::class, 'show'])->name('rental.show');
                Route::put('rental/settings', [RentalController::class, 'saveSettings'])->name('rental.settings');
                Route::post('rental/payments', [RentalController::class, 'storePayment'])->name('rental.payments.store');
                Route::get('vehicle', [VehicleController::class, 'show'])->name('vehicle.show');
                Route::put('vehicle', [VehicleController::class, 'update'])->name('vehicle.update');
                Route::get('maintenance-records', [MaintenanceController::class, 'index'])->name('maintenance-records.index');
                Route::post('maintenance-records', [MaintenanceController::class, 'store'])->name('maintenance-records.store');
                Route::get('reports/monthly', [ReportController::class, 'monthly'])->name('reports.monthly');
                Route::get('reports/monthly.csv', [ReportController::class, 'monthlyCsv'])->name('reports.monthly.csv');
            });
        });
    });
});
