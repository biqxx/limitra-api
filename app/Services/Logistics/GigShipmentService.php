<?php

namespace App\Services\Logistics;

use App\Models\Order\Order;
use App\Models\Order\Shipment;
use App\Services\Order\OrderLifecycleService;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class GigShipmentService
{
    public function __construct(
        private readonly GigLogisticsService $gig,
        private readonly OrderLifecycleService $lifecycle,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function dispatch(Order $order, array $options, int $actorId): Order
    {
        $order->loadMissing(['items.product.sources', 'shippingAddress']);

        if (! in_array($order->status, ['confirmed', 'processing'], true)) {
            throw ValidationException::withMessages([
                'order' => ['Only confirmed or processing orders can be shipped.'],
            ]);
        }

        if ($order->payment_status !== 'paid') {
            throw ValidationException::withMessages([
                'order' => ['Online-payment orders must be paid before shipping.'],
            ]);
        }

        if ($order->shipment()->exists()) {
            throw ValidationException::withMessages([
                'order' => ['This order already has a shipment.'],
            ]);
        }

        $address = $order->shipping_address ?? [];
        $receiverStationId = (int) ($address['gig_station_id'] ?? $order->shippingAddress?->gig_station_id ?? 0);
        $receiverCentreId = isset($address['gig_service_centre_id'])
            ? (int) $address['gig_service_centre_id']
            : $order->shippingAddress?->gig_service_centre_id;

        if ($receiverStationId <= 0) {
            throw ValidationException::withMessages([
                'shipping_address' => ['Order shipping address is missing GIG Logistics station mapping.'],
            ]);
        }

        $location = $this->gig->resolveLocation($receiverStationId, $receiverCentreId);
        $receiverLat = (float) ($address['latitude'] ?? $order->shippingAddress?->latitude ?? $location['latitude'] ?? 6.451);
        $receiverLng = (float) ($address['longitude'] ?? $order->shippingAddress?->longitude ?? $location['longitude'] ?? 3.4844);

        $receiverAddress = trim(implode(', ', array_filter([
            $address['line1'] ?? null,
            $address['line2'] ?? null,
            $address['city'] ?? null,
            $address['state'] ?? null,
        ])));

        $payload = [
            'SenderDetails' => [
                'SenderName' => (string) config('services.gig.sender_name', 'Limitra'),
                'SenderPhoneNumber' => (string) config('services.gig.sender_phone', ''),
                'SenderStationId' => (int) config('services.gig.sender_station_id', 4),
                'SenderAddress' => (string) config('services.gig.sender_address', 'Lagos Warehouse'),
                'InputtedSenderAddress' => (string) config('services.gig.sender_address', 'Lagos Warehouse'),
                'SenderLocality' => (string) config('services.gig.sender_locality', 'Lagos'),
                'SenderLocation' => [
                    'Latitude' => (string) config('services.gig.sender_latitude', 6.451),
                    'Longitude' => (string) config('services.gig.sender_longitude', 3.4844),
                    'FormattedAddress' => (string) config('services.gig.sender_address', 'Lagos Warehouse'),
                    'Name' => (string) config('services.gig.sender_name', 'Limitra'),
                    'LGA' => (string) config('services.gig.sender_locality', 'Lagos'),
                ],
            ],
            'ReceiverDetails' => [
                'ReceiverStationId' => $receiverStationId,
                'ReceiverName' => (string) ($address['recipient_name'] ?? 'Customer'),
                'ReceiverPhoneNumber' => (string) ($address['phone'] ?? ''),
                'ReceiverAddress' => $receiverAddress !== '' ? $receiverAddress : ($location['station_name'] ?? 'Nigeria'),
                'InputtedReceiverAddress' => $receiverAddress !== '' ? $receiverAddress : ($location['station_name'] ?? 'Nigeria'),
                'ReceiverLocation' => [
                    'Latitude' => (string) $receiverLat,
                    'Longitude' => (string) $receiverLng,
                    'FormattedAddress' => $receiverAddress,
                    'Name' => (string) ($address['city'] ?? $location['station_name'] ?? ''),
                    'LGA' => (string) ($address['city'] ?? ''),
                ],
            ],
            'ShipmentDetails' => [
                'VehicleType' => (int) ($options['vehicle_type'] ?? config('services.gig.default_vehicle_type', 2)),
                'IsBatchPickUp' => 0,
                'IsFromAgility' => 0,
            ],
            'ShipmentItems' => $order->items->map(fn ($item): array => [
                'ItemName' => (string) $item->product_name,
                'Description' => (string) $item->product_name,
                'ShipmentType' => 0,
                'Quantity' => max(1, (int) $item->quantity),
                'Weight' => $this->itemWeightKg($item->product),
                'IsVolumetric' => false,
                'Length' => 10,
                'Width' => 10,
                'Height' => 10,
                'Value' => (float) $item->unit_price,
                'SpecialPackageId' => (int) config('services.gig.default_special_package_id', 0),
                'HaulageId' => 0,
            ])->values()->all(),
        ];

        $response = $this->gig->createPreshipment($payload);
        $waybill = $this->extractWaybill($response);

        $shippedOrder = $this->lifecycle->ship($order, [
            'courier' => 'gig',
            'tracking_number' => $waybill,
            'estimated_delivery_at' => $options['estimated_delivery_at'] ?? null,
            'location' => $options['location'] ?? (string) config('services.gig.sender_locality', 'Lagos'),
            'note' => $options['note'] ?? 'Dispatched to GIG Logistics.',
        ], $actorId);

        $shippedOrder->shipment?->update(['metadata' => $response]);

        return $shippedOrder->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function waybill(Order $order): array
    {
        $shipment = $this->requireGigShipment($order);

        return $this->gig->generateInvoice($shipment->tracking_number);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(Order $order, string $reason = 'Cancelled by admin'): array
    {
        $shipment = $this->requireGigShipment($order);
        $result = $this->gig->cancelPreshipment($shipment->tracking_number, $reason);

        $shipment->update([
            'status' => 'cancelled',
            'metadata' => array_merge($shipment->metadata ?? [], ['cancel_response' => $result]),
        ]);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function track(Order $order): array
    {
        $shipment = $this->requireGigShipment($order);

        return $this->gig->trackShipment($shipment->tracking_number);
    }

    private function requireGigShipment(Order $order): Shipment
    {
        $shipment = $order->shipment;
        if (! $shipment || $shipment->courier !== 'gig' || ! $shipment->tracking_number) {
            throw new RuntimeException('Order does not have a GIG Logistics shipment.');
        }

        return $shipment;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function extractWaybill(array $response): string
    {
        $waybill = $response['data']['Waybill']
            ?? $response['data']['waybill']
            ?? $response['Waybill']
            ?? null;

        if (! is_string($waybill) || trim($waybill) === '') {
            throw new RuntimeException('GIG Logistics did not return a waybill number.');
        }

        return trim($waybill);
    }

    private function itemWeightKg(mixed $product): float
    {
        $defaultWeight = (float) config('services.gig.default_weight_kg', 1.0);
        if (! $product) {
            return $defaultWeight;
        }
        if ($product->weight_kg !== null && (float) $product->weight_kg > 0) {
            return (float) $product->weight_kg;
        }
        $sourceWeightLb = $product->sources?->first()?->weight_lb;
        if ($sourceWeightLb !== null && (float) $sourceWeightLb > 0) {
            return round((float) $sourceWeightLb * 0.453592, 2);
        }

        return $defaultWeight;
    }
}
