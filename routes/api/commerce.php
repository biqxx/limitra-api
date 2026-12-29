<?php

use App\Http\Controllers\Api\Admin\CommerceRuleController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\Logistics\GigLocationController;
use App\Http\Controllers\Api\Logistics\RedStarLocationController;
use App\Http\Controllers\Api\PromotionController;
use Illuminate\Support\Facades\Route;

Route::middleware('active.session')->group(function () {
    Route::get('delivery/options', [DeliveryController::class, 'options'])->middleware('throttle:60,1')->name('delivery.options');
    Route::get('delivery/address-suggestions', [DeliveryController::class, 'addressSuggestions'])->middleware('throttle:60,1')->name('delivery.address-suggestions');
    Route::get('delivery/place-details', [DeliveryController::class, 'placeDetails'])->middleware('throttle:60,1')->name('delivery.place-details');
    Route::post('delivery/geocode', [DeliveryController::class, 'geocode'])->middleware('throttle:30,1')->name('delivery.geocode');
    Route::get('pickup-locations', [DeliveryController::class, 'pickupLocations'])->middleware('throttle:60,1')->name('pickup-locations.index');
    Route::post('promotions/validate', [PromotionController::class, 'validateCode'])->middleware('throttle:20,1')->name('promotions.validate');

    Route::prefix('logistics/gig')->middleware('throttle:60,1')->name('logistics.gig.')->group(function (): void {
        Route::get('stations', [GigLocationController::class, 'stations'])->name('stations');
        Route::get('stations/{stationId}/service-centres', [GigLocationController::class, 'serviceCentres'])->name('service-centres');
        Route::get('pickup-types', [GigLocationController::class, 'pickupTypes'])->name('pickup-types');
    });

    Route::prefix('logistics/redstar')->middleware('throttle:60,1')->name('logistics.redstar.')->group(function (): void {
        Route::get('cities', [RedStarLocationController::class, 'cities'])->name('cities');
        Route::get('cities/{code}/towns', [RedStarLocationController::class, 'towns'])->name('towns');
        Route::get('cities/{code}/drop-off-locations', [RedStarLocationController::class, 'dropOffLocations'])->name('drop-off-locations');
        Route::get('pickup-types', [RedStarLocationController::class, 'pickupTypes'])->name('pickup-types');
    });
});

Route::middleware(['auth:api', 'active.session', 'permission:delivery.read'])->prefix('admin')->group(function () {
    Route::get('delivery-zones', [CommerceRuleController::class, 'zones']);
    Route::get('delivery-zones/{zone}', [CommerceRuleController::class, 'showZone']);
    Route::get('delivery-methods', [CommerceRuleController::class, 'methods']);
    Route::get('delivery-methods/{method}', [CommerceRuleController::class, 'showMethod']);
    Route::get('pickup-locations', [CommerceRuleController::class, 'pickups']);
    Route::get('pickup-locations/{pickup}', [CommerceRuleController::class, 'showPickup']);
});

Route::middleware(['auth:api', 'active.session', 'permission:delivery.manage'])->prefix('admin')->group(function () {
    Route::post('delivery-zones', [CommerceRuleController::class, 'storeZone']);
    Route::patch('delivery-zones/{zone}', [CommerceRuleController::class, 'updateZone']);
    Route::delete('delivery-zones/{zone}', [CommerceRuleController::class, 'destroyZone']);
    Route::post('delivery-methods', [CommerceRuleController::class, 'storeMethod']);
    Route::patch('delivery-methods/{method}', [CommerceRuleController::class, 'updateMethod']);
    Route::delete('delivery-methods/{method}', [CommerceRuleController::class, 'destroyMethod']);
    Route::put('delivery-zones/{zone}/methods/{method}', [CommerceRuleController::class, 'setZoneMethod']);
    Route::delete('delivery-zones/{zone}/methods/{method}', [CommerceRuleController::class, 'destroyZoneMethod']);
    Route::post('pickup-locations', [CommerceRuleController::class, 'storePickup']);
    Route::patch('pickup-locations/{pickup}', [CommerceRuleController::class, 'updatePickup']);
    Route::delete('pickup-locations/{pickup}', [CommerceRuleController::class, 'destroyPickup']);
});

Route::middleware(['auth:api', 'active.session', 'permission:promotions.read'])->prefix('admin')->group(function () {
    Route::get('promotions', [CommerceRuleController::class, 'promotions']);
    Route::get('promotions/{promotion}', [CommerceRuleController::class, 'showPromotion']);
    Route::get('promotions/{promotion}/redemptions', [CommerceRuleController::class, 'promotionRedemptions']);
});

Route::middleware(['auth:api', 'active.session', 'permission:promotions.manage'])->prefix('admin')->group(function () {
    Route::post('promotions', [CommerceRuleController::class, 'storePromotion']);
    Route::patch('promotions/{promotion}', [CommerceRuleController::class, 'updatePromotion']);
    Route::delete('promotions/{promotion}', [CommerceRuleController::class, 'destroyPromotion']);
});

Route::middleware(['auth:api', 'active.session'])->group(function () {
    Route::post('checkout/quote', [CheckoutController::class, 'quote'])->middleware('throttle:30,1')->name('checkout.quote');
});
