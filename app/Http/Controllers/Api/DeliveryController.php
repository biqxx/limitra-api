<?php

namespace App\Http\Controllers\Api;

use App\Models\Address\Address;
use App\Models\Cart\Cart;
use App\Services\Cart\CartIdentityService;
use App\Services\Commerce\DeliveryService;
use App\Services\Logistics\GigLogisticsService;
use App\Services\Logistics\GoogleMapsService;
use App\Services\Logistics\RedStarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class DeliveryController extends BaseController
{
    public function options(Request $request, CartIdentityService $identity, DeliveryService $delivery): JsonResponse
    {
        $data = $request->validate([
            'cart_id' => ['required', 'integer', 'exists:carts,id'],
            'address_id' => ['nullable', 'integer', 'exists:addresses,id'],
            'gig_station_id' => ['nullable', 'integer', 'min:1'],
            'redstar_city_code' => ['nullable', 'string', 'max:20'],
            'redstar_town_id' => ['nullable', 'integer', 'min:1'],
            'gig_service_centre_id' => ['nullable', 'integer', 'min:1'],
            'pickup_type' => ['nullable', 'integer', 'min:0'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'country' => ['nullable', 'string', 'size:2'],
            'state' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
        ]);

        $cart = Cart::findOrFail($data['cart_id']);
        $identity->authorize($request, $cart);

        if (isset($data['address_id'])) {
            $address = Address::findOrFail($data['address_id']);
            abort_unless(auth('api')->check() && $address->user_id === auth('api')->id(), 403);
        }

        $isDirectGigPickup = (int) ($data['pickup_type'] ?? -1) === GigLogisticsService::PICKUP_SERVICE_CENTRE
            && ! empty($data['gig_station_id'])
            && ! empty($data['gig_service_centre_id']);

        try {
            $options = (! $isDirectGigPickup && isset($address))
                ? $delivery->forAddress($cart, $address, $data['pickup_type'] ?? null)
                : $delivery->options(
                    cart: $cart,
                    country: $data['country'] ?? 'NG',
                    state: $data['state'] ?? '',
                    city: $data['city'] ?? null,
                    gigStationId: isset($data['gig_station_id']) ? (int) $data['gig_station_id'] : null,
                    gigServiceCentreId: isset($data['gig_service_centre_id']) ? (int) $data['gig_service_centre_id'] : null,
                    pickupType: isset($data['pickup_type']) ? (int) $data['pickup_type'] : null,
                    latitude: isset($data['latitude']) ? (float) $data['latitude'] : null,
                    longitude: isset($data['longitude']) ? (float) $data['longitude'] : null,
                    redStarCityCode: $data['redstar_city_code'] ?? null,
                    redStarTownId: $data['redstar_town_id'] ?? null,
                    method: $isDirectGigPickup ? 'gig' : null,
                );
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }

        return $this->success($options);
    }

    public function addressSuggestions(Request $request, GoogleMapsService $maps): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:200'],
            'session_token' => ['nullable', 'string', 'max:128'],
            'state' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->success($maps->autocomplete(
            $data['q'],
            $data['session_token'] ?? null,
            $data['state'] ?? null,
        ));
    }

    public function placeDetails(Request $request, GoogleMapsService $maps): JsonResponse
    {
        $data = $request->validate([
            'place_id' => ['required', 'string', 'max:255'],
            'session_token' => ['nullable', 'string', 'max:128'],
        ]);

        if (! $maps->isConfigured()) {
            return $this->error('Google Maps API key is not configured.', 503);
        }

        $details = $maps->placeDetails($data['place_id'], $data['session_token'] ?? null);
        if (! $details) {
            return $this->error('Unable to resolve a Nigerian delivery address for that place.', 422);
        }

        return $this->success($details);
    }

    public function geocode(Request $request, GoogleMapsService $maps): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'line1' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'landmark' => ['nullable', 'string', 'max:255'],
        ]);

        if (isset($data['latitude'], $data['longitude'])) {
            if (! GigLogisticsService::isValidNigeriaCoordinate($data['latitude'], $data['longitude'])) {
                return $this->error('Coordinates must be within Nigeria.', 422);
            }

            $result = $maps->reverseGeocode((float) $data['latitude'], (float) $data['longitude']);

            return $this->success(array_merge($result ?? [
                'formatted_address' => null,
                'line1' => null,
                'city' => null,
                'state' => null,
                'postal_code' => null,
                'latitude' => round((float) $data['latitude'], 6),
                'longitude' => round((float) $data['longitude'], 6),
                'matched_station_id' => null,
                'matched_station_name' => null,
                'source' => 'gps_only',
            ], ['google_maps_enabled' => $maps->isConfigured()]));
        }

        if (empty($data['line1']) && empty($data['city']) && empty($data['state'])) {
            return $this->error('Provide either coordinates or address details to geocode.', 422);
        }

        $result = $maps->geocodeAddress(
            (string) ($data['line1'] ?? ''),
            $data['city'] ?? null,
            $data['state'] ?? null,
            $data['landmark'] ?? null,
        );

        if (! $result) {
            return $this->error('Unable to find Nigerian coordinates for this address.', 404);
        }

        return $this->success(array_merge($result, ['google_maps_enabled' => $maps->isConfigured()]));
    }

    public function pickupLocations(Request $request, GigLogisticsService $gig, RedStarService $redStar): JsonResponse
    {
        $data = $request->validate([
            'station_id' => ['nullable', 'integer', 'min:1'],
            'city_code' => ['nullable', 'string', 'max:20'],
        ]);

        $stationId = isset($data['station_id'])
            ? (int) $data['station_id']
            : (int) config('services.gig.sender_station_id', 4);

        if (isset($data['city_code']) && ! isset($data['station_id']) && ! $redStar->isEnabled()) {
            return $this->error('Red Star Logistics is disabled.', 503);
        }

        try {
            return $this->success(isset($data['city_code']) && ! isset($data['station_id'])
                ? $redStar->dropOffLocations($data['city_code'])
                : $gig->serviceCentres($stationId));
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }
    }
}
