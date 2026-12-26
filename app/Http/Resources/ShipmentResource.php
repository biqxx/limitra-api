<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShipmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $booking = data_get($this->metadata, 'booking_status');
        $inactive = in_array($booking, ['booking', 'pending_retry', 'retry_required', 'rejected', 'cancelled'], true);

        return [
            'courier' => $this->courier,
            'tracking_number' => $inactive ? null : $this->tracking_number,
            'status' => $booking === 'cancelled' ? 'cancelled' : $this->status,
            'booking_status' => $booking,
            'booking_error' => data_get($this->metadata, 'booking_error'),
            'needs_retry' => in_array($booking, ['pending_retry', 'retry_required', 'rejected', 'booking'], true),
            'estimated_delivery_at' => $this->estimated_delivery_at,
            'shipped_at' => $inactive || $booking === 'booked' ? null : $this->shipped_at,
            'delivered_at' => $this->delivered_at,
            'events' => $this->whenLoaded('events', fn () => $this->events->map(fn ($event) => [
                'status' => $event->status,
                'description' => $event->description,
                'location' => $event->location,
                'occurred_at' => $event->occurred_at,
            ])),
        ];
    }
}
