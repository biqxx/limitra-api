<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'product_id' => $this->product_id,
            'variant_id' => $this->variant_id,
            'name' => $this->product_name,
            'sku' => $this->sku,
            'selected_options' => $this->selected_options ?? [],
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'price_at_purchase' => $this->price_at_purchase,
            'line_total' => $this->line_total,
            'product' => new ProductResource($this->whenLoaded('product')),
            'procurement' => $this->whenLoaded('supplierOrders', function (): array {
                $active = $this->activePurchasedSupplierOrder();

                return [
                    'purchased' => $active !== null,
                    'supplier_order_id' => $active?->id,
                    'status' => $active?->status ?? 'unbought',
                    'supplier' => $active?->supplier,
                    'external_supplier_order_id' => $active?->external_supplier_order_id,
                    'supplier_product_url' => $active?->supplier_product_url,
                    'batch_reference' => $active?->batch_reference,
                    'purchased_at' => $active?->purchased_at?->toISOString(),
                    'purchased_by' => $active && $active->relationLoaded('purchasedBy') && $active->purchasedBy ? [
                        'id' => $active->purchasedBy->id,
                        'username' => $active->purchasedBy->username,
                        'email' => $active->purchasedBy->email,
                    ] : null,
                ];
            }),
            'created_at' => $this->created_at,
        ];
    }
}
