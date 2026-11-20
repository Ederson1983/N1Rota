<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\Admin\AdminAccountController;
use App\Http\Controllers\Api\V1\Admin\AdminAuditController;
use App\Http\Controllers\Api\V1\Admin\AdminEvaluationController;
use App\Http\Controllers\Api\V1\Admin\AdminFinanceController;
use App\Http\Controllers\Api\V1\Admin\AdminFunnelController;
use App\Http\Controllers\Api\V1\Admin\AdminLegalDocumentController;
use App\Http\Controllers\Api\V1\Admin\AdminNoteController;
use App\Http\Controllers\Api\V1\Admin\AdminOverviewController;
use App\Http\Controllers\Api\V1\Admin\AdminPlanController;
use App\Http\Controllers\Api\V1\Admin\AdminSessionController;
use App\Http\Controllers\Api\V1\Admin\AdminSettingsController;
use App\Http\Controllers\Api\V1\Admin\AdminSsoController;
use App\Http\Controllers\Api\V1\Admin\AdminSubscriptionController;
use App\Http\Controllers\Api\V1\Admin\AdminSupportController;
use App\Http\Controllers\Api\V1\Auth\EmailVerificationController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\BillingController;
use App\Http\Controllers\Api\V1\BillingWebhookController;
use App\Http\Controllers\Api\V1\CentralStaffEventController;
use App\Http\Controllers\Api\V1\CentralSupportUpdateController;
use App\Http\Controllers\Api\V1\DailyTargetController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DebtController;
use App\Http\Controllers\Api\V1\DriverProfileController;
use App\Http\Controllers\Api\V1\EarningController;
use App\Http\Controllers\Api\V1\EvaluationController;
use App\Http\Controllers\Api\V1\FinancialGoalsController;
use App\Http\Controllers\Api\V1\FinancialSettingsController;
use App\Http\Controllers\Api\V1\LegalController;
use App\Http\Controllers\Api\V1\MaintenanceController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MeiController;
use App\Http\Controllers\Api\V1\OperatingExpenseController;
use App\Http\Controllers\Api\V1\PersonalExpenseController;
use App\Http\Controllers\Api\V1\PrivacyController;
use App\Http\Controllers\Api\V1\RentalController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\Sales\ActivationController;
use App\Http\Controllers\Api\V1\Sales\CheckoutIntentController;
use App\Http\Controllers\Api\V1\Sales\FunnelBeaconController;
use App\Http\Controllers\Api\V1\Sales\MarketingConfigController;
use App\Http\Controllers\Api\V1\Sales\SimulatedCheckoutController;
use App\Http\Controllers\Api\V1\SupportController;
use App\Http\Controllers\Api\V1\TenantContextController;
use App\Http\Controllers\Api\V1\VehicleController;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Middleware\EnsureActiveAdmin;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureGuest;
use App\Http\Middleware\RequireStatefulSession;
use App\Http\Middleware\RequireVerifiedEmail;
use App\Http\Middleware\RequireWritableSubscription;
use App\Http\Middleware\RevalidateStaffFederation;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::middleware([RequireStatefulSession::class, EnsureGuest::class])
        ->prefix('auth')
        ->name('auth.')
        ->group(function (): void {
            Route::post('register', RegisterController::class)->middleware('throttle:register')->name('register');
            Route::post('login', [SessionController::class, 'store'])->middleware('throttle:login')->name('login');
        });

    // Recuperação de senha e confirmação de e-mail: respostas sem enumeração de contas.
    Route::middleware(RequireStatefulSession::class)
        ->prefix('auth')
        ->name('auth.')
        ->group(function (): void {
            Route::post('forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:password-reset-request')->name('password.forgot');
            Route::post('reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('password.reset');
            Route::post('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
                ->whereUuid('id')
                ->where('hash', '[0-9a-f]{40}')
                ->middleware('throttle:verification-link')
                ->name('email.verify');
            Route::post('account-deletion/confirm', [PrivacyController::class, 'confirmDeletion'])->middleware('throttle:verification-link')->name('account-deletion.confirm');
        });

    // Funil comercial (página de vendas → identificação → checkout → ativação).
    // Documentos legais publicados (leitura pública).
    Route::get('legal/documents', [LegalController::class, 'index'])->middleware('throttle:sales-public')->name('legal.index');
    Route::get('legal/documents/{type}', [LegalController::class, 'show'])->middleware('throttle:sales-public')->name('legal.show');

    Route::prefix('sales')->name('sales.')->group(function (): void {
        Route::post('recover', [CheckoutIntentController::class, 'recover'])->middleware([RequireStatefulSession::class, 'throttle:verification-resend-public'])->name('recover');
        Route::get('offer', [CheckoutIntentController::class, 'offer'])->middleware('throttle:sales-public')->name('offer');
        Route::post('intents', [CheckoutIntentController::class, 'store'])
            ->middleware([RequireStatefulSession::class, 'throttle:sales-intent'])
            ->name('intents.store');
        Route::get('intents/{publicId}', [CheckoutIntentController::class, 'show'])->middleware('throttle:sales-public')->name('intents.show');
        Route::post('intents/{publicId}/checkout', [CheckoutIntentController::class, 'checkout'])
            ->middleware([RequireStatefulSession::class, 'throttle:sales-checkout'])
            ->name('intents.checkout');
        Route::post('intents/{publicId}/activation-resend', [CheckoutIntentController::class, 'resendActivation'])
            ->middleware([RequireStatefulSession::class, 'throttle:verification-resend-public'])
            ->name('intents.activation-resend');
        Route::get('simulated-checkout/{reference}', [SimulatedCheckoutController::class, 'show'])->middleware('throttle:sales-public')->name('simulated.show');
        Route::post('simulated-checkout/{reference}/{outcome}', [SimulatedCheckoutController::class, 'complete'])
            ->where('outcome', '[a-z]{1,10}')
            ->middleware([RequireStatefulSession::class, 'throttle:sales-checkout'])
            ->name('simulated.complete');
        Route::post('beacon', FunnelBeaconController::class)->middleware('throttle:sales-beacon')->name('beacon');
    });
    Route::get('marketing/config', MarketingConfigController::class)->middleware('throttle:sales-public')->name('marketing.config');
    Route::middleware([RequireStatefulSession::class, 'throttle:verification-link'])->prefix('activation')->name('activation.')->group(function (): void {
        Route::post('inspect', [ActivationController::class, 'inspect'])->name('inspect');
        Route::post('/', [ActivationController::class, 'activate'])->name('activate');
    });

    // Retorno do atendimento da Nissitech Central (HMAC da integração, sem sessão).
    Route::post('integrations/central/support-updates', CentralSupportUpdateController::class)
        ->middleware('throttle:central-support-update')
        ->name('integrations.central.support-updates');
    // Encerramento de acesso federado da equipe avisado pela Central (HMAC da integração).
    Route::post('integrations/central/staff-events', CentralStaffEventController::class)
        ->middleware('throttle:central-support-update')
        ->name('integrations.central.staff-events');

    // Webhooks dos provedores de pagamento: autenticados pela assinatura do provedor, sem sessão.
    Route::post('billing/webhooks/{provider}', BillingWebhookController::class)
        ->where('provider', '[a-z_]{1,30}')
        ->middleware('throttle:billing-webhook')
        ->name('billing.webhook');

    // Painel Nissitech: guard "admin", independente dos tenants dos motoristas.
    Route::prefix('admin')->name('admin.')->middleware(RequireStatefulSession::class)->group(function (): void {
        Route::post('auth/login', [AdminSessionController::class, 'store'])->middleware('throttle:admin-login')->name('login');
        // Acesso pela Nissitech Central: estado e confirmação única da conta local (sem sessão autenticada ainda).
        Route::get('sso/status', [AdminSsoController::class, 'status'])->name('sso.status');
        Route::get('sso/pending', [AdminSsoController::class, 'pending'])->name('sso.pending');
        Route::post('sso/link', [AdminSsoController::class, 'link'])->middleware('throttle:admin-login')->name('sso.link');

        Route::middleware(['auth:admin', EnsureActiveAdmin::class, EnforceIdleTimeout::class.':admin', RevalidateStaffFederation::class])->group(function (): void {
            Route::post('auth/logout', [AdminSessionController::class, 'destroy'])->name('logout');
            Route::get('me', [AdminSessionController::class, 'show'])->name('me');
            Route::get('accounts', [AdminAccountController::class, 'index'])->name('accounts.index');
            Route::get('accounts/{user}', [AdminAccountController::class, 'show'])->whereUuid('user')->name('accounts.show');
            Route::put('accounts/{user}/status', [AdminAccountController::class, 'updateStatus'])->whereUuid('user')->name('accounts.status');
            Route::get('overview', AdminOverviewController::class)->name('overview');
            Route::get('finance', AdminFinanceController::class)->name('finance');
            Route::get('subscriptions', [AdminSubscriptionController::class, 'index'])->name('subscriptions.index');
            Route::get('subscriptions/{subscription}', [AdminSubscriptionController::class, 'show'])->name('subscriptions.show');
            Route::middleware('throttle:admin-action')->group(function (): void {
                Route::post('subscriptions/{subscription}/cancellation', [AdminSubscriptionController::class, 'cancel'])->name('subscriptions.cancel');
                Route::delete('subscriptions/{subscription}/cancellation', [AdminSubscriptionController::class, 'revokeCancellation'])->name('subscriptions.revoke-cancellation');
                Route::post('subscriptions/{subscription}/simulate', [AdminSubscriptionController::class, 'simulate'])->name('subscriptions.simulate');
                Route::post('subscriptions/{subscription}/reconcile', [AdminSubscriptionController::class, 'reconcile'])->name('subscriptions.reconcile');
                Route::post('notes', [AdminNoteController::class, 'store'])->name('notes.store');
                Route::post('plans', [AdminPlanController::class, 'store'])->name('plans.store');
                Route::put('plans/{plan}', [AdminPlanController::class, 'update'])->whereUuid('plan')->name('plans.update');
                Route::put('plans/{plan}/status', [AdminPlanController::class, 'updateStatus'])->whereUuid('plan')->name('plans.status');
            });
            Route::get('notes', [AdminNoteController::class, 'index'])->name('notes.index');
            Route::get('plans', [AdminPlanController::class, 'index'])->name('plans.index');
            Route::get('settings', AdminSettingsController::class)->name('settings');
            Route::get('legal-documents', [AdminLegalDocumentController::class, 'index'])->name('legal.index');
            Route::get('legal-documents/{document}', [AdminLegalDocumentController::class, 'show'])->whereUuid('document')->name('legal.show');
            Route::middleware('throttle:admin-action')->group(function (): void {
                Route::post('legal-documents', [AdminLegalDocumentController::class, 'store'])->name('legal.store');
                Route::put('legal-documents/{document}', [AdminLegalDocumentController::class, 'update'])->whereUuid('document')->name('legal.update');
                Route::post('legal-documents/{document}/approve', [AdminLegalDocumentController::class, 'approve'])->whereUuid('document')->name('legal.approve');
                Route::post('legal-documents/{document}/publish', [AdminLegalDocumentController::class, 'publish'])->whereUuid('document')->name('legal.publish');
            });
            Route::get('funnel', AdminFunnelController::class)->name('funnel');
            Route::get('evaluation', [AdminEvaluationController::class, 'index'])->name('evaluation.index');
            Route::get('evaluation/lookup', [AdminEvaluationController::class, 'lookup'])->name('evaluation.lookup');
            Route::middleware('throttle:admin-action')->group(function (): void {
                Route::post('evaluation/grants', [AdminEvaluationController::class, 'grant'])->name('evaluation.grant');
                Route::put('evaluation/grants/{grant}', [AdminEvaluationController::class, 'update'])->whereUuid('grant')->name('evaluation.update');
                Route::post('evaluation/grants/{grant}/revoke', [AdminEvaluationController::class, 'revoke'])->whereUuid('grant')->name('evaluation.revoke');
                Route::post('evaluation/revocations/{revocation}/cancel', [AdminEvaluationController::class, 'cancelRevocation'])->whereUuid('revocation')->name('evaluation.revocation.cancel');
            });
            Route::get('audit', AdminAuditController::class)->name('audit');
            // Suporte (somente leitura): o atendimento é feito na Nissitech Central (fila única).
            Route::get('support', [AdminSupportController::class, 'index'])->name('support.index');
            Route::get('support/{protocol}', [AdminSupportController::class, 'show'])->name('support.show');
        });
    });

    Route::middleware(['auth:sanctum', EnsureActiveUser::class, EnforceIdleTimeout::class.':web'])->group(function (): void {
        Route::post('auth/logout', [SessionController::class, 'destroy'])
            ->middleware(RequireStatefulSession::class)
            ->name('auth.logout');
        Route::post('auth/email/verification-notification', [EmailVerificationController::class, 'resend'])
            ->middleware([RequireStatefulSession::class, 'throttle:verification-resend'])
            ->name('auth.email.resend');
        Route::get('me', MeController::class)->name('me');

        // Ajuda e suporte: disponível também com a assinatura em leitura (o titular sempre pede ajuda).
        Route::middleware([RequireVerifiedEmail::class, 'tenant'])->prefix('support')->name('support.')->group(function (): void {
            Route::get('tickets', [SupportController::class, 'index'])->name('tickets.index');
            Route::get('tickets/{ticket}', [SupportController::class, 'show'])->whereUuid('ticket')->name('tickets.show');
            // Anexo de resposta da equipe: baixado do próprio N1Rota (nunca da Central).
            Route::get('tickets/{ticket}/attachments/{attachment}', [SupportController::class, 'attachment'])->whereUuid('ticket')->name('tickets.attachments.show');
            Route::middleware('throttle:support-action')->group(function (): void {
                Route::post('tickets', [SupportController::class, 'store'])->name('tickets.store');
                Route::post('tickets/{ticket}/messages', [SupportController::class, 'reply'])->whereUuid('ticket')->name('tickets.reply');
                Route::post('tickets/{ticket}/close', [SupportController::class, 'close'])->whereUuid('ticket')->name('tickets.close');
                Route::post('contact-requests', [SupportController::class, 'contact'])->name('contact');
            });
        });

        Route::middleware([RequireVerifiedEmail::class, 'tenant', RequireWritableSubscription::class])->group(function (): void {
            Route::get('billing/subscription', [BillingController::class, 'show'])->name('billing.subscription.show');
            Route::get('billing/subscription/pix', [BillingController::class, 'pixCode'])->middleware('throttle:billing-action')->name('billing.subscription.pix');
            Route::post('billing/subscription', [BillingController::class, 'subscribe'])->name('billing.subscription.store');
            Route::post('billing/subscription/cancellation', [BillingController::class, 'cancel'])->middleware('throttle:billing-action')->name('billing.subscription.cancel');
            Route::delete('billing/subscription/cancellation', [BillingController::class, 'revokeCancellation'])->middleware('throttle:billing-action')->name('billing.subscription.revoke-cancellation');
            Route::put('billing/subscription/payment-method', [BillingController::class, 'changePaymentMethod'])->middleware('throttle:billing-action')->name('billing.subscription.payment-method');
            Route::post('billing/subscription/withdrawal', [BillingController::class, 'withdraw'])->middleware('throttle:billing-action')->name('billing.subscription.withdraw');

            Route::get('tenant-context', TenantContextController::class)->name('tenant-context');

            // Programa de Avaliação (a avaliação final é aceita após o fim do acesso, por prazo curto).
            Route::get('evaluation', [EvaluationController::class, 'show'])->name('evaluation.show');
            Route::post('evaluation/feedback', [EvaluationController::class, 'storeFeedback'])->middleware('throttle:evaluation-feedback')->name('evaluation.feedback');

            Route::put('account', [AccountController::class, 'update'])->name('account.update');
            Route::get('account/export', [PrivacyController::class, 'export'])->middleware('throttle:data-export')->name('account.export');
            Route::get('account/privacy', [PrivacyController::class, 'state'])->name('account.privacy');
            Route::get('account/legal-acceptances', [LegalController::class, 'acceptances'])->name('account.legal-acceptances');
            Route::get('account/legal-acceptances/receipt.pdf', [LegalController::class, 'receipt'])->middleware('throttle:report-pdf')->name('account.legal-receipt');
            Route::get('account/data-copy.pdf', [PrivacyController::class, 'dataCopy'])->middleware('throttle:data-export')->name('account.data-copy');
            Route::post('account/deletion-request', [PrivacyController::class, 'requestDeletion'])->middleware('throttle:password-reset')->name('account.deletion-request');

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
                Route::get('reports/monthly.pdf', [ReportController::class, 'monthlyPdf'])->middleware('throttle:report-pdf')->name('reports.monthly.pdf');
            });
        });
    });
});
