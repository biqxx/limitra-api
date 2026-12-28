<?php

namespace App\Notifications;

use App\Notifications\Concerns\RespectsNotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AdminAiEscalationNotification extends Notification implements ShouldQueue
{
    use Queueable, RespectsNotificationPreferences;

    public int $tries = 5;

    public array $backoff = [60, 300, 900, 1800];

    public function __construct(
        private readonly int $ticketId,
        private readonly string $ticketNumber,
        private readonly int $conversationId,
        private readonly string $summary,
        private readonly string $reason,
        private readonly string $category,
        private readonly string $priority,
        private readonly string $contactName,
        private readonly string $contactEmail,
        private readonly ?string $orderNumber = null,
        private readonly string $transcriptExcerpt = '',
    ) {}

    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof \App\Models\User) {
            return ['mail'];
        }

        return $this->preferredChannels(
            $notifiable,
            'support.ticket.staff_action_required',
            ['database', 'mail'],
        );
    }

    public function viaQueues(): array
    {
        return ['database' => 'notifications', 'mail' => 'notifications'];
    }

    public function viaConnections(): array
    {
        return ['database' => 'sync', 'mail' => (string) config('queue.default')];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'event' => 'support.ticket.staff_action_required',
            'title' => "Elo AI referral ({$this->priority}): {$this->ticketNumber}",
            'message' => "{$this->contactName} — {$this->summary}",
            'severity' => in_array($this->priority, ['high', 'urgent'], true) ? 'error' : 'warning',
            'action' => [
                'type' => 'open_admin_support_ticket',
                'label' => 'Review ticket',
                'url' => $this->ticketAdminUrl(),
            ],
            'metadata' => [
                'ticket_id' => $this->ticketId,
                'ticket_number' => $this->ticketNumber,
                'conversation_id' => $this->conversationId,
                'category' => $this->category,
                'priority' => $this->priority,
                'order_number' => $this->orderNumber,
                'escalated_by_ai' => true,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $priorityLabel = strtoupper($this->priority);
        $mail = (new MailMessage)
            ->subject("[Elo AI Referral][{$priorityLabel}] {$this->ticketNumber} — {$this->summary}")
            ->line("Elo AI referred a customer conversation for admin attention.")
            ->line("**Ticket:** {$this->ticketNumber} · **Conversation:** #{$this->conversationId}")
            ->line("**Customer:** {$this->contactName} ({$this->contactEmail})")
            ->line("**Category:** {$this->category} · **Priority:** {$priorityLabel}");

        if ($this->orderNumber) {
            $mail->line("**Order:** {$this->orderNumber}");
        }

        $mail->line("**Summary:** {$this->summary}")
            ->line("**Reason / Details:** {$this->reason}");

        if ($this->transcriptExcerpt !== '') {
            $mail->line('**Recent chat transcript:**')
                ->line($this->transcriptExcerpt);
        }

        return $mail
            ->action('Review ticket in Admin', $this->ticketAdminUrl())
            ->line('You can also inspect the full conversation transcript at '.$this->eloAdminUrl().'.');
    }

    private function ticketAdminUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/admin/support/tickets/'.$this->ticketId;
    }

    private function eloAdminUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/admin/elo';
    }
}
