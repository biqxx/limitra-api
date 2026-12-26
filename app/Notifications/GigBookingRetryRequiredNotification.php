<?php

namespace App\Notifications;

use App\Notifications\Concerns\RespectsNotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GigBookingRetryRequiredNotification extends Notification implements ShouldQueue
{
    use Queueable, RespectsNotificationPreferences;

    public int $tries = 5;

    public array $backoff = [60, 300, 900, 1800];

    public function __construct(
        private readonly int $orderId,
        private readonly string $orderNumber,
        private readonly string $customerName,
        private readonly string $customerEmail,
        private readonly string $destinationSummary,
        private readonly string $reason,
        private readonly bool $bookingPaused = false,
    ) {}

    public function via(object $notifiable): array
    {
        return $this->preferredChannels($notifiable, 'logistics.gig_booking_retry_required', ['database', 'mail']);
    }

    public function viaQueues(): array
    {
        return [
            'database' => 'notifications',
            'mail' => 'notifications',
        ];
    }

    public function viaConnections(): array
    {
        return [
            'database' => 'sync',
            'mail' => (string) config('queue.default'),
        ];
    }

    public function toDatabase(object $notifiable): array
    {
        $title = $this->bookingPaused
            ? 'GIG booking pending account confirmation'
            : 'Retry GIG delivery booking';

        $message = $this->bookingPaused
            ? "Order {$this->orderNumber} is paid and confirmed. GIG API booking is paused — retry booking once GIG is confirmed."
            : "Order {$this->orderNumber} is paid and confirmed, but GIG booking failed. Retry delivery booking from Admin.";

        return [
            'event' => 'logistics.gig_booking_retry_required',
            'title' => $title,
            'message' => $message,
            'severity' => 'warning',
            'action' => [
                'type' => 'open_admin_order',
                'label' => 'Open order',
                'url' => $this->adminOrderUrl(),
            ],
            'metadata' => [
                'order_id' => $this->orderId,
                'order_number' => $this->orderNumber,
                'customer_name' => $this->customerName,
                'customer_email' => $this->customerEmail,
                'destination' => $this->destinationSummary,
                'reason' => $this->reason,
                'booking_paused' => $this->bookingPaused,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subject = "Action required: Retry GIG delivery booking for order {$this->orderNumber}";

        $mail = (new MailMessage)
            ->subject($subject)
            ->line($this->bookingPaused
                ? 'A customer order has been paid and confirmed, and needs manual GIG Logistics booking once the GIG account is confirmed.'
                : 'A customer order has been paid and confirmed, but automatic GIG Logistics booking failed and requires retry.')
            ->line('Order: '.$this->orderNumber.' (#'.$this->orderId.')')
            ->line('Customer: '.$this->customerName.' ('.$this->customerEmail.')')
            ->line('Destination: '.$this->destinationSummary)
            ->line('Reason: '.$this->reason)
            ->action('Retry booking in Admin', $this->adminOrderUrl());

        return $this->bookingPaused ? $mail : $mail->error();
    }

    private function adminOrderUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/admin/orders?highlight='.$this->orderId;
    }
}
