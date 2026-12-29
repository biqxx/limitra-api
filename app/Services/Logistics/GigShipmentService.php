<?php

namespace App\Services\Logistics;

use App\Exceptions\GigLogisticsException;
use App\Models\Order\Order;
use App\Models\Order\Shipment;
use App\Models\User;
use App\Notifications\GigBookingRetryRequiredNotification;
use App\Services\Order\OrderLifecycleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
    public function dispatch(Order $order, array $options, ?int $actorId = null): Order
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

        if (! $this->gig->isBookingEnabled()) {
            $reason = 'GIG Logistics booking is currently paused pending account confirmation.';
            $this->recordRetryRequired($order, $reason, 'pending_retry');

            throw new GigLogisticsException($reason.' Order remains confirmed and paid.', 503);
        }

        $existing = $order->shipment;
        if ($existing && data_get($existing->metadata, 'booking_status') === 'booked') {
            return $this->finalizeBooking($order, $existing, $options, $actorId);
        }
        if ($existing && ! in_array(data_get($existing->metadata, 'booking_status'), ['pending_retry', 'retry_required', 'cancelled', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'order' => [data_get($existing->metadata, 'booking_status') === 'booking'
                    ? 'A GIG booking is pending confirmation. Check the carrier before retrying.'
                    : 'This order already has a shipment.'],
            ]);
        }

        if ($order->items->isEmpty()) {
            throw ValidationException::withMessages(['order' => ['The order has no items to ship.']]);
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
        $pickupType = (int) ($order->checkoutQuote?->shipping_snapshot['pickup_type'] ?? GigLogisticsService::PICKUP_HOME_DELIVERY);
        $isPickup = $pickupType === GigLogisticsService::PICKUP_SERVICE_CENTRE;
        if (! $location || ($isPickup && ! $receiverCentreId)) {
            throw ValidationException::withMessages(['shipping_address' => ['A valid GIG delivery location is required.']]);
        }
        $addressLat = $address['latitude'] ?? $order->shippingAddress?->latitude ?? null;
        $addressLng = $address['longitude'] ?? $order->shippingAddress?->longitude ?? null;
        $useAddressCoords = ! $isPickup && GigLogisticsService::isValidNigeriaCoordinate($addressLat, $addressLng);
        $receiverLat = $useAddressCoords ? (float) $addressLat : $location['latitude'];
        $receiverLng = $useAddressCoords ? (float) $addressLng : $location['longitude'];
        if ($receiverLat === null || $receiverLng === null) {
            throw new GigLogisticsException('GIG Logistics did not provide coordinates for this delivery location.');
        }

        $totalWeightKg = (float) $order->items->sum(
            fn ($item): float => $this->itemWeightKg($item->product) * max(1, (int) $item->quantity),
        );
        $vehicleType = isset($options['vehicle_type'])
            ? (int) $options['vehicle_type']
            : GigLogisticsService::vehicleTypeForWeight(
                $totalWeightKg,
                (int) config('services.gig.default_vehicle_type', GigLogisticsService::VEHICLE_BIKE),
            );

        $receiverAddress = trim(implode(', ', array_filter([
            $address['line1'] ?? null,
            $address['line2'] ?? null,
            $address['city'] ?? null,
            $address['state'] ?? null,
        ])));

        if ($isPickup) {
            $receiverAddress = (string) (($location['service_centre_address'] ?? '') ?: ($location['service_centre_name'] ?? ''));
            $receiverLga = (string) (($location['station_name'] ?? '') ?: ($address['state'] ?? ''));
            $strippedCentre = trim((string) preg_replace('/\s*\(.*$/', '', (string) ($location['service_centre_name'] ?? '')));
            $receiverLocName = $strippedCentre !== '' ? $strippedCentre : $receiverLga;
        } else {
            $receiverLocName = (string) ($address['city'] ?? $location['station_name'] ?? '');
            $receiverLga = (string) ($address['city'] ?? $location['station_name'] ?? '');
        }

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
                    'Name' => $receiverLocName,
                    'LGA' => $receiverLga,
                ],
            ],
            'ShipmentDetails' => [
                'VehicleType' => $vehicleType,
                'PickUpOptions' => $pickupType,
                'IsBatchPickUp' => 0,
                'IsFromAgility' => 0,
            ],
            'ShipmentItems' => $order->items->map(function ($item): array {
                $itemName = Str::limit(trim((string) $item->product_name), 100, '');

                return [
                    'ItemName' => $itemName,
                    'Description' => $itemName,
                    'ShipmentType' => 1,
                    'Quantity' => max(1, (int) $item->quantity),
                    'Weight' => $this->itemWeightKg($item->product),
                    'IsVolumetric' => false,
                    'Length' => 10,
                    'Width' => 10,
                    'Height' => 10,
                    'Value' => (float) $item->unit_price,
                    'SpecialPackageId' => (int) config('services.gig.default_special_package_id', 0),
                    'HaulageId' => 0,
                ];
            })->values()->all(),
        ];

        $this->gig->login();
        $booking = $this->reserveBooking($order, (bool) ($options['force_retry'] ?? false));
        try {
            $response = $this->gig->createPreshipment($payload);
            $waybill = $this->extractWaybill($response);
        } catch (GigLogisticsException $exception) {
            if (in_array($exception->getCode(), [400, 401, 403, 422], true)) {
                $booking->update(['metadata' => array_merge($booking->metadata ?? [], [
                    'booking_status' => 'rejected',
                    'booking_error' => $exception->getMessage(),
                ])]);
            } else {
                $booking->update(['metadata' => array_merge($booking->metadata ?? [], [
                    'booking_error' => $exception->getMessage(),
                    'booking_failed_at' => now()->toIso8601String(),
                ])]);
            }
            throw $exception;
        } catch (RuntimeException $exception) {
            $booking->update(['metadata' => array_merge($booking->metadata ?? [], [
                'booking_status' => 'rejected',
                'booking_error' => $exception->getMessage(),
            ])]);
            throw $exception;
        }
        $booking->update([
            'tracking_number' => $waybill,
            'metadata' => array_merge($booking->metadata ?? [], ['booking_status' => 'booked', 'carrier_response' => $response]),
        ]);

        return $this->finalizeBooking($order, $booking, $options, $actorId);
    }

    public function recordRetryRequired(Order $order, string $reason, string $bookingStatus = 'retry_required'): Shipment
    {
        $existing = $order->shipment()->first();
        $history = data_get($existing?->metadata, 'previous_bookings', []);
        $trackingNumber = $existing?->tracking_number ?: 'pending-gig-'.$order->id;

        return $order->shipment()->updateOrCreate([], [
            'courier' => 'gig',
            'tracking_number' => $trackingNumber,
            'status' => 'exception',
            'shipped_at' => $existing?->shipped_at ?? now(),
            'delivered_at' => null,
            'metadata' => array_merge($existing?->metadata ?? [], [
                'booking_status' => $bookingStatus,
                'booking_error' => $reason,
                'booking_failed_at' => now()->toIso8601String(),
                'previous_bookings' => $history,
            ]),
        ]);
    }

    public function notifyAdminsRetryRequired(Order $order, string $reason, bool $bookingPaused = false): void
    {
        $address = $order->shipping_address ?? [];
        $customerName = (string) ($address['recipient_name'] ?? 'Customer');
        $destinationSummary = trim(implode(', ', array_filter([
            $address['line1'] ?? null,
            $address['city'] ?? null,
            $address['state'] ?? null,
            isset($address['gig_station_id']) ? 'GIG Station #'.$address['gig_station_id'] : null,
            isset($address['gig_service_centre_id']) ? 'Service Centre #'.$address['gig_service_centre_id'] : null,
        ])));

        $admins = User::query()->where('role', 'admin')->get();
        foreach ($admins as $admin) {
            $admin->notify(new GigBookingRetryRequiredNotification(
                $order->id,
                (string) $order->number,
                $customerName,
                (string) $order->contact_email,
                $destinationSummary !== '' ? $destinationSummary : 'Nigeria',
                $reason,
                $bookingPaused,
            ));
        }
    }

    private function reserveBooking(Order $order, bool $forceRetry = false): Shipment
    {
        return DB::transaction(function () use ($order, $forceRetry): Shipment {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $previous = $locked->shipment()->lockForUpdate()->first();
            $rebookableStatuses = $forceRetry
                ? ['pending_retry', 'retry_required', 'cancelled', 'rejected', 'booking']
                : ['pending_retry', 'retry_required', 'cancelled', 'rejected'];
            if (! in_array($locked->status, ['confirmed', 'processing'], true) || $locked->payment_status !== 'paid'
                || $locked->shipping_address !== $order->shipping_address
                || ($previous && ! in_array(data_get($previous->metadata, 'booking_status'), $rebookableStatuses, true))) {
                throw ValidationException::withMessages(['order' => ['This order is already booked or cannot be shipped.']]);
            }

            $history = data_get($previous?->metadata, 'previous_bookings', []);
            if ($previous && data_get($previous->metadata, 'booking_status') === 'cancelled') {
                $history[] = ['tracking_number' => $previous->tracking_number, 'cancel_response' => data_get($previous->metadata, 'cancel_response')];
            }

            return $locked->shipment()->updateOrCreate([], [
                'courier' => 'gig',
                'tracking_number' => 'booking-'.Str::uuid(),
                'status' => 'exception',
                'shipped_at' => now(),
                'delivered_at' => null,
                'metadata' => ['booking_status' => 'booking', 'previous_bookings' => $history],
            ]);
        });
    }

    private function finalizeBooking(Order $order, Shipment $booking, array $options, ?int $actorId): Order
    {
        return $this->lifecycle->ship($order, [
            'booking_id' => $booking->id,
            'courier' => 'gig',
            'tracking_number' => $booking->tracking_number,
            'estimated_delivery_at' => $options['estimated_delivery_at'] ?? null,
            'location' => $options['location'] ?? (string) config('services.gig.sender_locality', 'Lagos'),
            'note' => $options['note'] ?? 'Dispatched to GIG Logistics.',
        ], $actorId);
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
    public function cancel(Order $order, int $actorId): array
    {
        $order->loadMissing('shipment');
        $initialShipment = $this->requireGigShipment($order);
        if (data_get($initialShipment->metadata, 'booking_status') === 'cancelled') {
            return $initialShipment->metadata['cancel_response'] ?? [];
        }
        if (! in_array($order->status, ['shipped', 'in_transit', 'confirmed', 'processing'], true)) {
            throw ValidationException::withMessages(['order' => ['This shipment can no longer be cancelled.']]);
        }

        // Perform external carrier cancellation outside the database row lock.
        $trackingNumber = $initialShipment->tracking_number;
        $result = $this->gig->cancelPreshipment($trackingNumber, 'Cancelled by admin');

        return DB::transaction(function () use ($order, $actorId, $trackingNumber, $result): array {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $shipment = $this->requireGigShipment($lockedOrder);
            if (data_get($shipment->metadata, 'booking_status') === 'cancelled') {
                return $shipment->metadata['cancel_response'] ?? $result;
            }
            if ($shipment->tracking_number !== $trackingNumber) {
                throw ValidationException::withMessages(['order' => ['Shipment tracking number changed during cancellation.']]);
            }

            $shipment->update([
                'status' => 'exception',
                'metadata' => array_merge($shipment->metadata ?? [], ['booking_status' => 'cancelled', 'cancel_response' => $result]),
            ]);
            $shipment->events()->create([
                'status' => 'cancelled', 'description' => 'GIG shipment cancelled.', 'occurred_at' => now(),
                'source' => 'admin', 'created_by' => $actorId,
            ]);
            $this->lifecycle->reopenAfterShipmentCancellation($lockedOrder, $actorId);

            return $result;
        });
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
        if (! $shipment || $shipment->courier !== 'gig' || ! $shipment->tracking_number || in_array(data_get($shipment->metadata, 'booking_status'), ['booking', 'pending_retry', 'retry_required', 'rejected'], true)) {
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
            return max(0.5, round($defaultWeight, 2));
        }
        if ($product->weight_kg !== null && (float) $product->weight_kg > 0) {
            return max(0.5, round((float) $product->weight_kg, 2));
        }
        $sourceWeightLb = $product->sources?->first()?->weight_lb;
        if ($sourceWeightLb !== null && (float) $sourceWeightLb > 0) {
            return max(0.5, round((float) $sourceWeightLb * 0.453592, 2));
        }

        return max(0.5, round($defaultWeight, 2));
    }
}
