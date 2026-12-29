<?php

use App\Http\Controllers\Api\Admin\ExtensionSourcingController;
use App\Http\Controllers\Api\Admin\ProductPricingController;
use App\Http\Controllers\Api\Admin\ProductUpdateQueueController;
use App\Http\Controllers\Api\Admin\SourcingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:api', 'active.session', 'permission:catalog.sourcing'])
    ->prefix('sourcing')
    ->name('admin.sourcing.')
    ->group(function () {
        Route::get('imports', [SourcingController::class, 'index'])->name('imports.index');
        Route::get('imports/{productSource}/pricing', [ProductPricingController::class, 'show'])->name('pricing.show');
        Route::post('imports/{productSource}/pricing/recalculate', [ProductPricingController::class, 'recalculate'])
            ->middleware('throttle:30,1')
            ->name('pricing.recalculate');
        Route::post('imports/{productSource}/pricing/approve', [ProductPricingController::class, 'approve'])
            ->middleware('throttle:30,1')
            ->name('pricing.approve');
        Route::post('extension-review', [ExtensionSourcingController::class, 'review'])
            ->middleware('throttle:30,1')
            ->name('extension.review');
        Route::post('extension-import', [ExtensionSourcingController::class, 'import'])
            ->middleware('throttle:30,1')
            ->name('extension.import');
        Route::post('extension-import-with-discount', [ExtensionSourcingController::class, 'import'])
            ->middleware('throttle:30,1')
            ->name('extension.import-discount');
        Route::get('extension-download', [ExtensionSourcingController::class, 'downloadExtension'])
            ->name('extension.download');
        Route::get('update-queue', [ProductUpdateQueueController::class, 'index'])
            ->name('update-queue.index');
        Route::post('update-queue', [ProductUpdateQueueController::class, 'enqueue'])
            ->middleware('throttle:30,1')
            ->name('update-queue.enqueue');
        Route::post('update-queue/claim-next', [ProductUpdateQueueController::class, 'claimNext'])
            ->middleware('throttle:120,1')
            ->name('update-queue.claim-next');
        Route::post('update-queue/{queueItem}/claim', [ProductUpdateQueueController::class, 'claim'])
            ->middleware('throttle:60,1')
            ->name('update-queue.claim');
        Route::post('update-queue/{queueItem}/release', [ProductUpdateQueueController::class, 'release'])
            ->middleware('throttle:120,1')
            ->name('update-queue.release');
        Route::post('update-queue/{queueItem}/complete', [ProductUpdateQueueController::class, 'complete'])
            ->middleware('throttle:60,1')
            ->name('update-queue.complete');
        Route::post('update-queue/{queueItem}/fail', [ProductUpdateQueueController::class, 'fail'])
            ->middleware('throttle:60,1')
            ->name('update-queue.fail');
    });
