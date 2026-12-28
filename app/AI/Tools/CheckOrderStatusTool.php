<?php

namespace App\AI\Tools;

use App\AI\Contracts\Tool;
use App\AI\Data\ToolContext;
use App\Models\Order\Order;

class CheckOrderStatusTool implements Tool
{
    public function getName(): string
    {
        return 'check_order_status';
    }

    public function getDefinition(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'Check full status of a customer\'s order by order_number (e.g. "LMT-...") or order_id, including items, payment/fulfilment status, shipment tracking, returns, refunds, and linked support tickets.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'order_id' => ['type' => 'integer', 'description' => 'Numeric order ID'],
                    'order_number' => ['type' => 'string', 'description' => 'Order reference number (e.g. "LMT-...")'],
                ],
                'required' => [],
            ],
        ];
    }

    public function execute(array $arguments, ToolContext $context): mixed
    {
        if ($context->userId === null) {
            return ['error' => 'Authentication is required to view an order.'];
        }

        $orderNumber = trim((string) ($arguments['order_number'] ?? ''));
        $orderId = isset($arguments['order_id']) && is_numeric($arguments['order_id']) ? (int) $arguments['order_id'] : 0;

        if ($orderNumber === '' && $orderId <= 0) {
            return ['error' => 'Please provide an order number or order ID.'];
        }

        $query = Order::query()
            ->with([
                'items',
                'shipment',
                'returnRequests' => fn ($q) => $q->latest('id'),
                'refunds' => fn ($q) => $q->latest('id'),
                'supportTickets' => fn ($q) => $q->latest('id'),
            ])
            ->where('user_id', $context->userId);

        if ($orderNumber !== '') {
            $order = (clone $query)->whereRaw('LOWER(number) = ?', [mb_strtolower($orderNumber)])->first();
            if (! $order && $orderId > 0) {
                $order = (clone $query)->find($orderId);
            }
        } else {
            $order = $query->find($orderId);
        }

        if (! $order) {
            return ['error' => 'Order not found'];
        }

        $shipment = $order->shipment;

        return [
            'id' => $order->id,
            'number' => $order->number,
            'currency' => $order->currency,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'fulfilment_status' => $order->fulfilment_status,
            'delivery_method' => $order->delivery_method,
            'estimated_delivery_at' => ($shipment?->estimated_delivery_at ?? $order->estimated_delivery_at)?->toDateTimeString(),
            'cancellation_reason' => $order->cancellation_reason,
            'total' => (string) $order->grand_total,
            'item_count' => $order->items->count(),
            'created_at' => $order->created_at?->toDateTimeString(),
            'items' => $order->items->map(fn ($item): array => [
                'name' => $item->product_name,
                'quantity' => (int) $item->quantity,
                'unit_price' => (float) ($item->unit_price ?? $item->price_at_purchase ?? 0),
                'line_total' => (float) ($item->line_total ?? 0),
                'selected_options' => $item->selected_options ?? [],
            ])->values()->all(),
            'shipment' => $shipment ? [
                'status' => $shipment->status,
                'courier' => $shipment->courier,
                'tracking_number' => $shipment->tracking_number,
                'shipped_at' => $shipment->shipped_at?->toDateTimeString(),
                'delivered_at' => $shipment->delivered_at?->toDateTimeString(),
            ] : null,
            'returns' => $order->returnRequests->map(fn ($ret): array => [
                'number' => $ret->number,
                'status' => $ret->status,
                'resolution' => $ret->resolution,
                'approved_total' => (float) $ret->approved_total,
            ])->values()->all(),
            'refunds' => $order->refunds->map(fn ($ref): array => [
                'reference' => $ref->reference,
                'status' => $ref->status,
                'method' => $ref->method,
                'amount' => (float) $ref->amount,
            ])->values()->all(),
            'open_support_tickets' => $order->supportTickets
                ->whereNotIn('status', ['closed'])
                ->map(fn ($t): array => [
                    'number' => $t->number,
                    'status' => $t->status,
                    'subject' => $t->subject,
                ])->values()->all(),
        ];
    }
}
