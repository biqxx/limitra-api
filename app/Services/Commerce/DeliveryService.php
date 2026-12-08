<?php

namespace App\Services\Commerce;

use App\Models\Address\Address;
use App\Models\Cart\Cart;
use App\Models\Commerce\DeliveryZone;
use App\Models\Order\Order;
use App\Services\Logistics\GigLogisticsService;
use App\Services\Logistics\RedStarService;
use RuntimeException;

class DeliveryService
{
    public function __construct(private readonly GigLogisticsService $gig, private readonly RedStarService $redStar) {}

    public function forAddress(Cart $cart, Address $address, ?int $pickupType = null, ?string $method = null): array
    {
        return $this->options(
            $cart, $address->country, $address->state, $address->city,
            $address->gig_station_id, $address->gig_service_centre_id, $pickupType,
            $address->latitude, $address->longitude, $address->redstar_city_code, $address->redstar_town_id, $method,
        );
    }

    public function forOrderAddress(Order $order, Address $address): array
    {
        $order->loadMissing('items.product.sources');
        $shipping = $order->checkoutQuote?->shipping_snapshot ?? [];

        return $this->optionsForSubtotal(
            (float) $order->subtotal, $order->currency, $address->country, $address->state, $address->city,
            $address->gig_station_id, $address->gig_service_centre_id,
            $shipping['weight_kg'] ?? $this->weightKg($order->items), $shipping['pickup_type'] ?? null,
            $address->latitude, $address->longitude, $address->redstar_city_code, $address->redstar_town_id,
            $order->delivery_method,
        );
    }

    public function options(
        Cart $cart,
        string $country,
        string $state,
        ?string $city,
        ?int $gigStationId = null,
        ?int $gigServiceCentreId = null,
        ?int $pickupType = null,
        ?float $latitude = null,
        ?float $longitude = null,
        ?string $redStarCityCode = null,
        ?int $redStarTownId = null,
        ?string $method = null,
    ): array {
        $cart->loadMissing(['items.product.sources', 'items.variant']);
        $subtotal = $cart->items->sum(fn ($item) => (float) ($item->variant ? $item->variant->effectivePrice($item->product) : $item->product->effectivePrice()) * $item->quantity);
        $weightKg = $this->weightKg($cart->items);

        return $this->optionsForSubtotal(
            $subtotal,
            $cart->currency,
            $country,
            $state,
            $city,
            $gigStationId,
            $gigServiceCentreId,
            $weightKg,
            $pickupType,
            $latitude,
            $longitude,
            $redStarCityCode,
            $redStarTownId,
            $method,
        );
    }

    public function optionsForSubtotal(
        float $subtotal,
        string $currency,
        string $country,
        string $state,
        ?string $city,
        ?int $gigStationId = null,
        ?int $gigServiceCentreId = null,
        ?float $weightKg = null,
        ?int $pickupType = null,
        ?float $latitude = null,
        ?float $longitude = null,
        ?string $redStarCityCode = null,
        ?int $redStarTownId = null,
        ?string $method = null,
    ): array {
        if ($method === null) {
            $choices = [];
            $error = null;
            $routes = [
                ['gig', $pickupType ?? GigLogisticsService::PICKUP_HOME_DELIVERY],
            ];
            if (config('services.redstar.enabled', false)) {
                $routes[] = ['redstar', null];
            }
            if ($pickupType === null && $gigServiceCentreId) {
                $routes[] = ['gig', GigLogisticsService::PICKUP_SERVICE_CENTRE];
            }

            foreach ($routes as [$carrier, $mode]) {
                try {
                    array_push($choices, ...$this->optionsForSubtotal(
                        $subtotal, $currency, $country, $state, $city,
                        $gigStationId, $gigServiceCentreId, $weightKg, $mode,
                        $latitude, $longitude, $redStarCityCode, $redStarTownId, $carrier,
                    ));
                } catch (RuntimeException $exception) {
                    $error ??= $exception;
                }
            }
            if ($choices === [] && $error) {
                throw $error;
            }

            return $choices;
        }

        $carrier = $method;
        if (($carrier === 'gig' && ! $gigStationId)
            || ($carrier === 'redstar' && (! config('services.redstar.enabled', false) || ! $redStarCityCode || ! $redStarTownId))
            || ! in_array($carrier, ['gig', 'redstar'], true)) {
            return [];
        }

        $zone = DeliveryZone::with(['methods' => fn ($query) => $query->where('delivery_methods.active', true)])
            ->where('country', strtoupper($country))
            ->where('active', true)
            ->orderByDesc('priority')
            ->get()
            ->first(fn (DeliveryZone $candidate) => $this->matches($candidate, $state, $city));

        if (! $zone) {
            return [];
        }

        $effectiveWeight = $weightKg ?? (float) config('services.gig.default_weight_kg', 1.0);
        $effectivePickup = $pickupType ?? (int) config('services.gig.default_pickup_options', GigLogisticsService::PICKUP_HOME_DELIVERY);

        $methods = $zone->methods->filter(fn ($option) => $option->pivot->active
            && $option->code === $carrier
            && ($option->pivot->minimum_order === null || $subtotal >= (float) $option->pivot->minimum_order));
        if ($methods->isEmpty() || ($carrier === 'gig' && $effectivePickup === GigLogisticsService::PICKUP_SERVICE_CENTRE && ! $gigServiceCentreId)) {
            return [];
        }

        $feeResult = $carrier === 'gig' ? $this->gig->calculateDeliveryFee(
            receiverStationId: $gigStationId,
            receiverServiceCentreId: $gigServiceCentreId,
            weightKg: $effectiveWeight,
            pickupOptions: $effectivePickup,
            latitude: $latitude,
            longitude: $longitude,
        ) : $this->redStar->calculateDeliveryFee($redStarCityCode, $redStarTownId, $effectiveWeight, $pickupType ?: null);
        $liveFee = $feeResult['fee'];

        return $methods->map(function ($method) use ($subtotal, $zone, $currency, $liveFee, $effectiveWeight, $effectivePickup, $carrier) {
            $fee = $liveFee;
            if ($method->pivot->free_shipping_threshold !== null
                && $subtotal >= (float) $method->pivot->free_shipping_threshold) {
                $fee = 0.0;
            }

            return [
                'code' => $method->code,
                'name' => $method->name,
                'type' => $method->type,
                'carrier' => $carrier,
                'pickup_type' => $carrier === 'gig' ? $effectivePickup : null,
                'zone' => ['id' => $zone->id, 'name' => $zone->name],
                'weight_kg' => round($effectiveWeight, 2),
                'fee' => number_format($fee, 2, '.', ''),
                'currency' => $currency,
                'estimated_days' => [
                    'min' => $method->pivot->estimated_days_min,
                    'max' => $method->pivot->estimated_days_max,
                ],
            ];
        })->values()->all();
    }

    private function weightKg(iterable $items): float
    {
        $defaultWeight = (float) config('services.gig.default_weight_kg', 1.0);
        $total = 0.0;

        foreach ($items as $item) {
            $product = $item->product;
            $itemWeightKg = null;

            if ($product && $product->weight_kg !== null && (float) $product->weight_kg > 0) {
                $itemWeightKg = (float) $product->weight_kg;
            } elseif ($product) {
                $sourceWeightLb = $product->sources->first()?->weight_lb;
                if ($sourceWeightLb !== null && (float) $sourceWeightLb > 0) {
                    $itemWeightKg = (float) $sourceWeightLb * 0.453592;
                }
            }

            $total += ($itemWeightKg ?? $defaultWeight) * $item->quantity;
        }

        return max(0.1, round($total, 2));
    }

    private function matches(DeliveryZone $zone, string $state, ?string $city): bool
    {
        $states = array_map('strtolower', $zone->states ?? []);
        $cities = array_map('strtolower', $zone->cities ?? []);

        return (! $states || in_array(strtolower($state), $states, true))
            && (! $cities || ($city && in_array(strtolower($city), $cities, true)));
    }
}
