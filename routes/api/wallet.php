<?php

use App\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;

Route::get('wallet', [WalletController::class, 'show'])->name('wallet.show');
Route::get('wallet/transactions', [WalletController::class, 'transactions'])->name('wallet.transactions.index');
Route::post('wallet/deposits/initialize', [WalletController::class, 'initializeDeposit'])->middleware('throttle:15,1')->name('wallet.deposits.initialize');
Route::post('wallet/deposits/{reference}/verify', [WalletController::class, 'verifyDeposit'])->middleware('throttle:30,1')->name('wallet.deposits.verify');
