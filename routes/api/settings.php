<?php

use App\Http\Controllers\Api\Admin\BusinessSettingController;
use App\Http\Controllers\Api\Admin\CommissionRulesController;
use App\Http\Controllers\Api\Admin\PricingRulesController;
use App\Http\Controllers\Api\Admin\ProductRecategorizationController;
use App\Http\Controllers\Api\Admin\ProductUpdateQueueController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:api', 'active.session', 'permission:settings.read'])->prefix('settings')->name('admin.settings.')->group(function () {
    Route::get('/', [BusinessSettingController::class, 'index'])->name('index');
    Route::get('{businessSetting}/history', [BusinessSettingController::class, 'history'])->name('history');
});

Route::middleware(['auth:api', 'active.session', 'permission:settings.manage'])
    ->patch('settings', [BusinessSettingController::class, 'update'])
    ->name('admin.settings.update');

Route::middleware(['auth:api', 'active.session'])
    ->prefix('pricing')
    ->name('admin.pricing.')
    ->group(function (): void {
        Route::post('save', [PricingRulesController::class, 'save'])
            ->middleware('throttle:30,1')
            ->name('save');

        Route::middleware('permission:settings.read')->group(function (): void {
            Route::get('recalculations/latest', [PricingRulesController::class, 'latestRecalculation'])
                ->name('recalculations.latest');
            Route::get('recalculations/{run}', [PricingRulesController::class, 'showRecalculation'])
                ->whereNumber('run')
                ->name('recalculations.show');
        });
    });

Route::middleware(['auth:api', 'active.session'])
    ->prefix('commission-rules')
    ->name('admin.commission-rules.')
    ->group(function (): void {
        Route::get('/', [CommissionRulesController::class, 'index'])->name('index');
        Route::post('preview', [CommissionRulesController::class, 'preview'])->name('preview');
        Route::put('{channel}', [CommissionRulesController::class, 'updateChannel'])
            ->middleware('throttle:30,1')
            ->name('update-channel');
    });

Route::middleware(['auth:api', 'active.session', 'permission:catalog.ai_recategorize'])
    ->prefix('settings/ai-recategorize')
    ->name('admin.settings.ai-recategorize.')
    ->group(function (): void {
        Route::get('runs', [ProductRecategorizationController::class, 'index'])->name('runs.index');
        Route::post('runs', [ProductRecategorizationController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('runs.store');
        Route::get('runs/{run}', [ProductRecategorizationController::class, 'show'])
            ->whereNumber('run')
            ->name('runs.show');
        Route::post('runs/{run}/cancel', [ProductRecategorizationController::class, 'cancel'])
            ->whereNumber('run')
            ->name('runs.cancel');
        Route::get('runs/{run}/suggestions', [ProductRecategorizationController::class, 'suggestions'])
            ->whereNumber('run')
            ->name('runs.suggestions');
        Route::patch('runs/{run}/suggestions/{suggestion}', [ProductRecategorizationController::class, 'reviewSuggestion'])
            ->whereNumber(['run', 'suggestion'])
            ->name('runs.suggestions.review');
        Route::post('runs/{run}/suggestions/bulk-review', [ProductRecategorizationController::class, 'bulkReview'])
            ->whereNumber('run')
            ->name('runs.suggestions.bulk-review');
        Route::post('runs/{run}/apply', [ProductRecategorizationController::class, 'apply'])
            ->whereNumber('run')
            ->middleware('throttle:10,1')
            ->name('runs.apply');
        Route::post('runs/{run}/rollback', [ProductRecategorizationController::class, 'rollback'])
            ->whereNumber('run')
            ->middleware('throttle:10,1')
            ->name('runs.rollback');
    });

Route::middleware(['auth:api', 'active.session', 'permission:catalog.bulk_update_queue'])
    ->prefix('settings/product-update-queue')
    ->name('admin.settings.product-update-queue.')
    ->group(function (): void {
        Route::get('status', [ProductUpdateQueueController::class, 'bulkStatus'])->name('status');
        Route::post('enqueue-all', [ProductUpdateQueueController::class, 'enqueueAll'])
            ->middleware('throttle:10,1')
            ->name('enqueue-all');
        Route::post('retry-failed', [ProductUpdateQueueController::class, 'retryFailed'])
            ->middleware('throttle:10,1')
            ->name('retry-failed');
        Route::post('clear-pending', [ProductUpdateQueueController::class, 'clearPending'])
            ->middleware('throttle:10,1')
            ->name('clear-pending');
    });
