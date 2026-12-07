<?php

namespace App\Notifications;

use App\Models\Order\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderConfirmedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $orderId) {}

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
        $order = Order::with('items')->find($this->orderId);
        $frontendUrl = rtrim((string) config('app.frontend_url', 'https://limitra.com.ng'), '/');
        $number = $order?->number ?? "#{$this->orderId}";
        $total = $order ? number_format((float) $order->total_amount, 2) : '0.00';
        $currency = $order?->currency ?? 'NGN';
        $trackUrl = $order?->public_id
            ? "{$frontendUrl}/tracking/{$order->public_id}"
            : "{$frontendUrl}/orders";

        $mail = (new MailMessage)
            ->subject("Order Confirmed — {$number}")
            ->greeting('Thank you for your order!')
            ->line("Your payment has been received and order **{$number}** is confirmed.")
            ->line("**Order Total:** {$currency} {$total}");

        if ($order && $order->items->isNotEmpty()) {
            $summary = $order->items
                ->take(5)
                ->map(fn ($item): string => "• {$item->product_name} × {$item->quantity}")
                ->implode("\n");
            $mail->line($summary);
        }

        return $mail
            ->action('Track Your Order', $trackUrl)
            ->line('We will email you as soon as your package is dispatched.');
    }
}
