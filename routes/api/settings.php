<?php

use App\Http\Controllers\Api\Admin\BusinessSettingController;
use App\Http\Controllers\Api\Admin\CommissionRulesController;
use App\Http\Controllers\Api\Admin\PricingRulesController;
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
