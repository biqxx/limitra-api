<?php

namespace App\Notifications;

use App\Models\Order\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderStatusUpdatedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $orderId,
        public readonly string $status,
        public readonly ?string $note = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function viaQueues(): array
    {
        return ['mail' => 'notifications'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = Order::with('shipment')->find($this->orderId);
        $frontendUrl = rtrim((string) config('app.frontend_url', 'https://limitra.com.ng'), '/');
        $number = $order?->number ?? "#{$this->orderId}";
        $trackUrl = $order?->public_id
            ? "{$frontendUrl}/tracking/{$order->public_id}"
            : "{$frontendUrl}/orders";

        [$subject, $headline] = match ($this->status) {
            'shipped' => ["Your Order {$number} Has Shipped!", "Great news! Order **{$number}** has been handed over to our delivery partner."],
            'in_transit' => ["Your Order {$number} Is In Transit", "Order **{$number}** is on its way to you."],
            'delivered' => ["Your Order {$number} Was Delivered", "Order **{$number}** has been marked as delivered. We hope you love it!"],
            'cancelled' => ["Order {$number} Cancelled", "Order **{$number}** has been cancelled."],
            default => ["Order {$number} Update", "The status of order **{$number}** has been updated to **".str_replace('_', ' ', $this->status)."**."],
        };

        $mail = (new MailMessage)
            ->subject($subject)
            ->greeting('Hello!')
            ->line($headline);

        if ($order?->shipment?->tracking_number && ! str_starts_with($order->shipment->tracking_number, 'booking-')) {
            $courier = strtoupper((string) ($order->shipment->courier ?? 'Courier'));
            $mail->line("**Courier:** {$courier} | **Tracking #:** {$order->shipment->tracking_number}");
        }

        if ($this->note) {
            $mail->line($this->note);
        }

        return $mail->action('View Order Status', $trackUrl);
    }
}
