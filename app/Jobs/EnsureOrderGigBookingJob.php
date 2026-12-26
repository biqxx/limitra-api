<?php

namespace App\Jobs;

use App\Models\Order\Order;
use App\Services\Logistics\GigShipmentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class EnsureOrderGigBookingJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $orderId)
    {
        $this->onQueue('default');
    }

    public function handle(GigShipmentService $gigShipments): void
    {
        $order = Order::with(['shipment', 'items', 'shippingAddress'])->find($this->orderId);
        if (! $order
            || $order->delivery_method !== 'gig'
            || $order->payment_status !== 'paid'
            || ! in_array($order->status, ['confirmed', 'processing'], true)) {
            return;
        }

        $bookingStatus = data_get($order->shipment?->metadata, 'booking_status');
        if ($order->shipment && ! in_array($bookingStatus, [null, 'pending_retry', 'retry_required', 'rejected', 'cancelled'], true)) {
            return;
        }

        if (! config('services.gig.booking_enabled', false)) {
            $reason = 'Order payment confirmed. GIG API booking is paused pending account confirmation — retry booking in Admin once GIG is active.';
            $gigShipments->recordRetryRequired($order, $reason, 'pending_retry');
            $gigShipments->notifyAdminsRetryRequired($order, $reason, bookingPaused: true);

            return;
        }

        try {
            $gigShipments->dispatch($order, [], null);
        } catch (Throwable $exception) {
            Log::warning('Automatic GIG booking failed; admin retry required', [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'error' => $exception->getMessage(),
            ]);

            $gigShipments->recordRetryRequired($order, $exception->getMessage(), 'retry_required');
            $gigShipments->notifyAdminsRetryRequired($order, $exception->getMessage(), bookingPaused: false);
        }
    }
}
