<?php

use App\Http\Controllers\Api\OrderController;
use Illuminate\Support\Facades\Route;

Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
Route::post('orders', [OrderController::class, 'store'])->middleware('throttle:20,1')->name('orders.store');
Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->middleware('throttle:15,1')->name('orders.cancel');
Route::patch('orders/{order}/delivery-address', [OrderController::class, 'updateDeliveryAddress'])->middleware('throttle:20,1')->name('orders.delivery-address');
Route::post('orders/{order}/buy-again', [OrderController::class, 'buyAgain'])->middleware('throttle:20,1')->name('orders.buy-again');
Route::get('orders/{order}/invoice', [OrderController::class, 'invoice'])->name('orders.invoice');
Route::get('orders/{order}/tracking', [OrderController::class, 'tracking'])->name('orders.tracking');
