<?php

use App\Http\Controllers\Api\Affiliate\AffiliateTrackingController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', function () {
    return view('welcome');
});

Route::get('l/{slug}', [AffiliateTrackingController::class, 'resolve'])->name('web.affiliate.track');

$servePublicMedia = function (string $path) {
    if (str_contains($path, '..') || ! Storage::disk('public')->exists($path)) {
        abort(404);
    }

    return Storage::disk('public')->response($path, null, [
        'Cache-Control' => 'public, max-age=31536000, immutable',
        'X-Content-Type-Options' => 'nosniff',
        'Access-Control-Allow-Origin' => '*',
    ]);
};

Route::get('media/{path}', $servePublicMedia)->where('path', '.*')->name('media.public');
Route::get('storage/{path}', $servePublicMedia)->where('path', '.*')->name('storage.public');
