<?php

use App\Http\Controllers\Api\Admin\SupplierProcurementController;
use Illuminate\Support\Facades\Route;

// ── Admin Supplier Procurement & Order Fulfilment ───────────────────────────
Route::middleware(['auth:api', 'active.session', 'permission:procurement.read'])
    ->prefix('procurement')
    ->name('admin.procurement.')
    ->group(function (): void {
        Route::get('orders', [SupplierProcurementController::class, 'index'])->name('orders.index');
        Route::get('orders/{order}', [SupplierProcurementController::class, 'show'])->name('orders.show');
    });

Route::middleware(['auth:api', 'active.session', 'permission:procurement.manage'])
    ->prefix('procurement')
    ->name('admin.procurement.')
    ->group(function (): void {
        Route::post('orders', [SupplierProcurementController::class, 'store'])->name('orders.store');
        Route::patch('orders/{order}/status', [SupplierProcurementController::class, 'updateStatus'])->name('orders.status');
    });

// ── Extension & Admin Supplier Buy Queue (strictly gated by procurement.purchase) ──
Route::middleware(['auth:api', 'active.session', 'permission:procurement.purchase'])
    ->prefix('procurement')
    ->name('admin.procurement.')
    ->group(function (): void {
        Route::get('queue', [SupplierProcurementController::class, 'queue'])->name('queue.index');
        Route::post('queue/mark-purchased', [SupplierProcurementController::class, 'markPurchased'])
            ->middleware('throttle:30,1')
            ->name('queue.mark-purchased');
        Route::post('queue/unmark-purchased', [SupplierProcurementController::class, 'unmarkPurchased'])
            ->middleware('throttle:30,1')
            ->name('queue.unmark-purchased');
    });
