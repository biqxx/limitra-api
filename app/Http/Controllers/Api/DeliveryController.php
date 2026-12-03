<?php

namespace App\Http\Controllers\Api;

use App\Models\Address\Address;
use App\Models\Cart\Cart;
use App\Services\Cart\CartIdentityService;
use App\Services\Commerce\DeliveryService;
use App\Services\Logistics\GigLogisticsService;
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
            'gig_station_id' => ['required_without:address_id', 'integer', 'min:1'],
            'gig_service_centre_id' => ['nullable', 'integer', 'min:1'],
            'pickup_type' => ['nullable', 'integer', 'in:0,1'],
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
            $data['country'] = $address->country;
            $data['state'] = $address->state;
            $data['city'] = $address->city;
            $data['gig_station_id'] = $address->gig_station_id;
            $data['gig_service_centre_id'] = $address->gig_service_centre_id;
            $data['latitude'] = $address->latitude;
            $data['longitude'] = $address->longitude;
        }

        try {
            $options = $delivery->options(
                cart: $cart,
                country: $data['country'] ?? 'NG',
                state: $data['state'] ?? '',
                city: $data['city'] ?? null,
                gigStationId: isset($data['gig_station_id']) ? (int) $data['gig_station_id'] : null,
                gigServiceCentreId: isset($data['gig_service_centre_id']) ? (int) $data['gig_service_centre_id'] : null,
                pickupType: isset($data['pickup_type']) ? (int) $data['pickup_type'] : null,
                latitude: isset($data['latitude']) ? (float) $data['latitude'] : null,
                longitude: isset($data['longitude']) ? (float) $data['longitude'] : null,
            );
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }

        return $this->success($options);
    }

    public function pickupLocations(Request $request, GigLogisticsService $gig): JsonResponse
    {
        $data = $request->validate([
            'station_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $stationId = isset($data['station_id'])
            ? (int) $data['station_id']
            : (int) config('services.gig.sender_station_id', 4);

        try {
            return $this->success($gig->serviceCentres($stationId));
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }
    }
}
