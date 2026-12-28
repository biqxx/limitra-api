<?php

namespace App\AI\Tools;

use App\AI\Contracts\Tool;
use App\AI\Data\ToolContext;
use App\Models\Order\Order;

class GetRecentOrdersTool implements Tool
{
    public function getName(): string
    {
        return 'get_recent_orders';
    }

    public function getDefinition(): array
    {
        return [
            'name' => $this->getName(),
            'description' => "Get a customer's recent orders with order numbers, payment/fulfilment status, item summary, and tracking numbers.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Number of orders to return (default 5, max 10)'],
                ],
                'required' => [],
            ],
        ];
    }

    public function execute(array $arguments, ToolContext $context): mixed
    {
        if ($context->userId === null) {
            return ['error' => 'Authentication is required to view orders.'];
        }

        $limit = max(1, min((int) ($arguments['limit'] ?? 5), 10));

        $orders = Order::query()
            ->with([
                'items:id,order_id,product_name,quantity',
                'shipment:id,order_id,status,tracking_number',
            ])
            ->where('user_id', $context->userId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'number', 'status', 'payment_status', 'fulfilment_status', 'grand_total', 'created_at']);

        return $orders->map(fn (Order $o): array => [
            'id' => $o->id,
            'number' => $o->number,
            'status' => $o->status,
            'payment_status' => $o->payment_status,
            'fulfilment_status' => $o->fulfilment_status,
            'total' => (string) $o->grand_total,
            'item_count' => $o->items->count(),
            'items_summary' => $o->items->take(3)->map(fn ($i): string => "{$i->quantity}× {$i->product_name}")->implode(', '),
            'tracking_number' => $o->shipment?->tracking_number,
            'created_at' => $o->created_at?->toDateTimeString(),
        ])->all();
    }
}
