<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\SavedCardController;
use Illuminate\Support\Facades\Route;

Route::post('payments/initialize', [PaymentController::class, 'initialize'])->middleware('throttle:20,1')->name('payments.initialize');
Route::get('payments/socket', [PaymentController::class, 'socket'])->middleware('throttle:60,1')->name('payments.socket');
Route::post('payments/socket/auth', [PaymentController::class, 'authorizeSocket'])->middleware('throttle:60,1')->name('payments.socket.auth');
Route::get('payments/reference/{reference}/status', [PaymentController::class, 'status'])->middleware('throttle:30,1')->name('payments.status');
Route::post('payments/{payment}/retry', [PaymentController::class, 'retry'])->middleware('throttle:15,1')->name('payments.retry');
Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');

// ── Named saved-card actions ────────────────────────────────────────────────
// Set a card as the user's default payment method.
Route::patch('saved-cards/{savedCard}/set-default', [SavedCardController::class, 'setDefault'])
    ->name('saved-cards.set-default');

// ── Standard CRUD ───────────────────────────────────────────────────────────
Route::apiResource('saved-cards', SavedCardController::class);

// ── Wallet / Account ────────────────────────────────────────────────────────
Route::apiResource('accounts', AccountController::class);
Route::post('accounts/{account}/deposit', [AccountController::class, 'deposit'])->name('accounts.deposit');
Route::post('accounts/{account}/withdraw', [AccountController::class, 'withdraw'])->name('accounts.withdraw');
