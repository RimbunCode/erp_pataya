<?php
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\LegacySsoController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\SetupUserController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Middleware\NoReferrer;
use Illuminate\Support\Facades\Route;

Route::middleware(['guest', 'lang'])->group(function () {
    // Tidak ada pendaftaran bebas: akun hanya diaktifkan lewat tautan bertanda tangan di email undangan.
    Route::middleware(NoReferrer::class)->group(function () {
        Route::get('invitation/{user}/{hash}', [InvitationController::class, 'show'])
            ->name('invitation.show');

        Route::post('invitation/{user}/{hash}', [InvitationController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('invitation.accept');
    });

    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('login', [AuthenticatedSessionController::class, 'store']);

    Route::get('/auth/{driver}/redirect', [AuthenticatedSessionController::class, 'redirectToProvider'])->name('auth.login-provider');

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');

    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});

Route::get('/auth/{driver}/callback', [AuthenticatedSessionController::class, 'handleProviderCallback']);

Route::post('/auth/legacy-sso', [LegacySsoController::class, 'login'])->name('auth.legacy-sso');

Route::middleware(['auth', 'lang'])->group(function () {
    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    Route::get('setup', [SetupUserController::class, 'show'])->name('setup.show');
    Route::put('setup', [SetupUserController::class, 'update'])
        ->middleware('throttle:6,1,setup')
        ->name('setup.update');

    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');
});
