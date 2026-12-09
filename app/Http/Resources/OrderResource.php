<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'public_id' => $this->public_id,
            'number' => $this->number,
            'user_id' => $this->user_id,
            'microstore_id' => $this->microstore_id,
            'user' => new UserResource($this->whenLoaded('user')),
            'currency' => $this->currency,
            'subtotal' => $this->subtotal,
            'discount_total' => $this->discount_total,
            'credit_total' => $this->credit_total,
            'shipping_total' => $this->shipping_total,
            'grand_total' => $this->grand_total,
            'total_amount' => $this->total_amount,
            'order_total' => number_format((float) $this->total_amount + (float) ($this->credit_total ?? 0), 2, '.', ''),
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'fulfilment_status' => $this->fulfilment_status,
            'payment_method' => $this->payment_method,
            'reservation_expires_at' => $this->whenLoaded(
                'reservations',
                fn () => $this->reservations->where('status', 'reserved')->min('expires_at'),
            ),
            'contact_email' => $this->contact_email,
            'notes' => $this->notes,
            'delivery_method' => $this->delivery_method,
            'estimated_delivery_at' => $this->estimated_delivery_at,
            'shipping_address' => $this->shipping_address,
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'procurement_summary' => $this->whenLoaded('items', function () {
                if ($this->items->isEmpty() || ! $this->items->first()->relationLoaded('supplierOrders')) {
                    return new MissingValue();
                }

                $total = $this->items->count();
                $bought = 0;
                $lastPurchasedAt = null;
                foreach ($this->items as $item) {
                    $active = $item->activePurchasedSupplierOrder();
                    if ($active !== null) {
                        $bought += 1;
                        if ($active->purchased_at && ($lastPurchasedAt === null || $active->purchased_at->greaterThan($lastPurchasedAt))) {
                            $lastPurchasedAt = $active->purchased_at;
                        }
                    }
                }

                return [
                    'total_items' => $total,
                    'bought_items' => $bought,
                    'status' => $bought === 0 ? 'unbought' : ($bought >= $total ? 'bought' : 'partially_bought'),
                    'last_purchased_at' => $lastPurchasedAt?->toISOString(),
                ];
            }),
            'payment' => new PaymentResource($this->whenLoaded('latestPayment')),
            'refunds' => RefundResource::collection($this->whenLoaded('refunds')),
            'tracking' => new ShipmentResource($this->whenLoaded('shipment')),
            'status_history' => $this->whenLoaded('statusEvents', fn () => $this->statusEvents->map(fn ($event) => [
                'from' => $event->from_status,
                'to' => $event->to_status,
                'note' => $event->note,
                'source' => $event->source,
                'created_at' => $event->created_at,
            ])),
            'cancelled_at' => $this->cancelled_at,
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_code' => $this->cancellation_code,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'deleted_at' => $this->deleted_at,
        ];
    }
}
