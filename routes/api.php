<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BeneficiaryController;
use App\Http\Controllers\Api\CollectionAccountOnboardingController;
use App\Http\Controllers\Api\FinancialActivityController;
use App\Http\Controllers\Api\FinancialNotificationController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PayoutTransferController;
use App\Http\Controllers\Api\PaystackWebhookController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SplitRuleController;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('/health', [HealthController::class, 'live'])->name('health');
    Route::get('/ready', [HealthController::class, 'ready'])->name('ready');
    Route::post('/webhooks/paystack', PaystackWebhookController::class)
        ->middleware('throttle:120,1')->name('webhooks.paystack');

    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1')->name('auth.register');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');
    Route::post('/auth/password/forgot', [PasswordResetController::class, 'requestLink'])->middleware('throttle:password-reset')->name('auth.password.forgot');
    Route::post('/auth/password/reset', [PasswordResetController::class, 'reset'])->middleware('throttle:6,1')->name('auth.password.reset');
    Route::get('/email/verify/{id}/{hash}', [VerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:6,1'])->name('verification.verify');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::post('/email/verification-notification', [VerificationController::class, 'resend'])
            ->middleware('throttle:verification')->name('email.verification.resend');

        Route::middleware('verified')->group(function (): void {
            Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
            Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::apiResource('wallets', WalletController::class);
            Route::post('/beneficiaries/{beneficiary}/resolve', [BeneficiaryController::class, 'resolve'])->name('beneficiaries.resolve');
            Route::apiResource('beneficiaries', BeneficiaryController::class);
            Route::apiResource('payout-transfers', PayoutTransferController::class)->only(['index', 'store', 'show']);
            Route::get('/notifications', [FinancialNotificationController::class, 'index'])->name('notifications.index');
            Route::get('/notification-preferences', [FinancialNotificationController::class, 'preferences'])->name('notification-preferences.show');
            Route::patch('/notification-preferences', [FinancialNotificationController::class, 'updatePreferences'])->name('notification-preferences.update');
            Route::patch('/notifications/{notification}/read', [FinancialNotificationController::class, 'markRead'])->name('notifications.read');
            Route::get('/collection-account/onboarding/notice', [CollectionAccountOnboardingController::class, 'notice'])
                ->name('collection-account.onboarding.notice');
            Route::post('/collection-account/onboarding', [CollectionAccountOnboardingController::class, 'store'])
                ->middleware('throttle:5,1')->name('collection-account.onboarding');
            Route::get('/collection-account', [FinancialActivityController::class, 'collectionAccount'])->name('collection-account.show');
            Route::get('/dashboard/summary', [FinancialActivityController::class, 'dashboardSummary'])->name('dashboard.summary');
            Route::get('/statements.csv', [FinancialActivityController::class, 'statementCsv'])->name('statements.csv');
            Route::get('/account/data-export', [FinancialActivityController::class, 'dataExport'])->name('account.data-export');
            Route::get('/salary-payments', [FinancialActivityController::class, 'salaryPayments'])->name('salary-payments.index');
            Route::get('/salary-payments/{salaryPayment}', [FinancialActivityController::class, 'showSalaryPayment'])->name('salary-payments.show');
            Route::get('/salary-payments/{salaryPayment}/receipt', [FinancialActivityController::class, 'salaryPaymentReceipt'])->name('salary-payments.receipt');
            Route::get('/split-executions', [FinancialActivityController::class, 'splitExecutions'])->name('split-executions.index');
            Route::get('/split-executions/{splitExecution}', [FinancialActivityController::class, 'showSplitExecution'])->name('split-executions.show');
            Route::get('/wallets/{wallet}/balance', [FinancialActivityController::class, 'walletBalance'])->name('wallets.balance');
            Route::get('/beneficiaries/{beneficiary}/balance', [FinancialActivityController::class, 'beneficiaryBalance'])->name('beneficiaries.balance');
            Route::apiResource('split-rules', SplitRuleController::class);
        });
    });
});
