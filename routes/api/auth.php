<?php

use App\Http\Controllers\Api\Auth\PasswordlessOtpController;
use App\Http\Controllers\Api\Auth\SocialAuthController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ConnectedAccountController;
use App\Http\Controllers\Api\CustomerAccountController;
use App\Http\Controllers\Api\ProfileController;
use Illuminate\Support\Facades\Route;

// ── Public auth routes ──────────────────────────────────────────────────────
Route::post('signup', [AuthController::class, 'signup'])->middleware('throttle:10,1')->name('auth.signup');
Route::post('verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:10,1')->name('auth.verify-email');
Route::post('resend-verification', [AuthController::class, 'resendVerification'])
    ->middleware('throttle:3,15')
    ->name('auth.resend-verification');
Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('auth.login');
Route::post('auth/session/refresh', [AuthController::class, 'refreshSession'])->middleware('throttle:30,1')->name('auth.session.refresh');
Route::post('forgot-password', [AuthController::class, 'forgotPassword'])
    ->middleware('throttle:5,1')
    ->name('auth.forgot-password');
Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1')->name('auth.reset-password');

// Passwordless OTP login
Route::prefix('auth/otp')->name('auth.otp.')->group(function (): void {
    Route::post('request', [PasswordlessOtpController::class, 'requestOtp'])
        ->middleware('throttle:passwordless-otp-request')
        ->name('request');
    Route::post('verify', [PasswordlessOtpController::class, 'verifyOtp'])
        ->middleware('throttle:passwordless-otp-verify')
        ->name('verify');
});

// Social authentication
Route::prefix('auth/social/{provider}')
    ->middleware('throttle:social-auth')
    ->name('auth.social.')
    ->group(function (): void {
        Route::get('redirect', [SocialAuthController::class, 'redirect'])->name('redirect');
        Route::post('callback', [SocialAuthController::class, 'callback'])->name('callback');
    });

// ── Protected auth routes ───────────────────────────────────────────────────
Route::middleware(['auth:api', 'active.session'])->group(function () {
    Route::post('logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::post('refresh', [AuthController::class, 'refresh'])->name('auth.refresh');
    Route::get('me', [AuthController::class, 'me'])->name('auth.me');

    // Profile management (own profile only)
    Route::get('profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('profile/avatar', [ProfileController::class, 'uploadAvatar'])->name('profile.avatar.store');
    Route::delete('profile/avatar', [ProfileController::class, 'deleteAvatar'])->name('profile.avatar.destroy');
    Route::post('profile/email/verify', [ProfileController::class, 'verifyEmailChange'])->middleware('throttle:10,1')->name('profile.email.verify');

    Route::get('account/dashboard', [CustomerAccountController::class, 'dashboard'])->name('account.dashboard');
    Route::post('account/password/change', [CustomerAccountController::class, 'changePassword'])->middleware('throttle:10,1')->name('account.password.change');
    Route::get('account/sessions', [CustomerAccountController::class, 'sessions'])->name('account.sessions.index');
    Route::delete('account/sessions/{session}', [CustomerAccountController::class, 'revokeSession'])->name('account.sessions.destroy');

    Route::get('account/connected-accounts', [ConnectedAccountController::class, 'index'])->name('account.connected-accounts.index');
    Route::delete('account/connected-accounts/{platform}', [ConnectedAccountController::class, 'destroy'])->name('account.connected-accounts.destroy');
});
