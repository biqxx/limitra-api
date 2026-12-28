<?php

namespace App\Services\AI;

use App\Enums\UserStatus;
use App\Models\AI\Conversation;
use App\Models\Order\Order;
use App\Models\Support\SupportTicket;
use App\Models\User;
use App\Notifications\AdminAiEscalationNotification;
use App\Services\Settings\BusinessSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class AdminEscalationService
{
    public function __construct(
        private readonly BusinessSettingsService $settings,
        private readonly TranscriptRedactionService $redactor = new TranscriptRedactionService,
    ) {}

    /**
     * Escalate an Elo AI conversation to Limitra admins/staff with a linked
     * SupportTicket, redacted transcript, in-app alert, and email notification.
     *
     * @param  array<string, mixed>  $data
     * @return array{conversation: Conversation, ticket: SupportTicket, notified_admins_count: int, reused_existing_ticket: bool}
     */
    public function escalate(Conversation $conversation, array $data): array
    {
        $summary = Str::limit(trim((string) ($data['summary'] ?? 'Customer needs admin assistance')), 180, '');
        $reason = trim((string) ($data['reason'] ?? $summary));
        $priority = $this->normalizePriority((string) ($data['priority'] ?? 'normal'));
        $category = $this->normalizeCategory((string) ($data['category'] ?? 'other'));
        $allowWithoutEmail = (bool) ($data['allow_without_email'] ?? false);

        $transcript = $this->buildTranscriptExcerpt($conversation);

        $result = DB::transaction(function () use (
            $conversation,
            $data,
            $summary,
            $reason,
            $priority,
            $category,
            $allowWithoutEmail,
            $transcript,
        ): array {
            /** @var Conversation $lockedConversation */
            $lockedConversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $user = $lockedConversation->user_id ? User::query()->with('profile')->find($lockedConversation->user_id) : null;

            [$contactName, $contactEmail] = $this->resolveContact(
                $lockedConversation,
                $user,
                $data['contact_name'] ?? null,
                $data['contact_email'] ?? null,
                $allowWithoutEmail,
            );

            $order = $this->resolveOrder(
                $user,
                $contactEmail,
                $data['order_id'] ?? ($lockedConversation->context['order_id'] ?? null),
                $data['order_number'] ?? null,
            );

            $bodyLines = [
                "Escalated by Elo AI from conversation #{$lockedConversation->id}.",
                "Priority: {$priority}",
                "Category: {$category}",
                $order ? "Order: {$order->number} (#{$order->id})" : null,
                "Customer: {$contactName} ({$contactEmail})",
                '',
                "Summary: {$summary}",
                "Reason: {$reason}",
            ];
            if ($transcript !== '') {
                $bodyLines[] = '';
                $bodyLines[] = 'Recent transcript:';
                $bodyLines[] = $transcript;
            }
            $messageBody = implode("\n", array_filter($bodyLines, static fn (?string $line): bool => $line !== null));

            $reused = false;
            $existingTicketId = $lockedConversation->context['support_ticket_id'] ?? null;
            $ticket = $existingTicketId
                ? SupportTicket::query()->whereKey($existingTicketId)->whereNotIn('status', ['closed'])->first()
                : null;

            if ($ticket) {
                $reused = true;
                $ticket->messages()->create([
                    'sender_id' => $user?->id,
                    'sender_type' => 'customer',
                    'message' => "Follow-up escalation from Elo AI:\n\n".$messageBody,
                ]);
                $ticket->forceFill([
                    'priority' => $this->higherPriority((string) $ticket->priority, $priority),
                    'order_id' => $ticket->order_id ?? $order?->id,
                    'last_message_at' => now(),
                ])->save();
            } else {
                $openedAt = now();
                $ticket = SupportTicket::query()->create([
                    'number' => 'SUP-'.Str::ulid(),
                    'user_id' => $user?->id,
                    'order_id' => $order?->id,
                    'category' => $category,
                    'subject' => Str::limit("Elo AI: {$summary}", 200, ''),
                    'status' => 'open',
                    'priority' => $priority,
                    'contact_name' => $contactName,
                    'contact_email' => $contactEmail,
                    'first_response_due_at' => $openedAt->copy()->addMinutes(
                        (int) $this->settings->value('support.first_response_minutes', 60),
                    ),
                    'resolution_due_at' => $openedAt->copy()->addMinutes(
                        (int) $this->settings->value('support.resolution_minutes', 2880),
                    ),
                    'last_message_at' => $openedAt,
                ]);

                $ticket->messages()->create([
                    'sender_id' => $user?->id,
                    'sender_type' => 'customer',
                    'message' => $messageBody,
                ]);
            }

            $lockedConversation->forceFill([
                'status' => 'handed_off',
                'context' => array_merge($lockedConversation->context ?? [], [
                    'support_ticket_id' => $ticket->id,
                    'support_ticket_number' => $ticket->number,
                    'escalated_by_ai' => true,
                    'escalation_summary' => $summary,
                    'escalation_reason' => $reason,
                    'escalation_priority' => $priority,
                    'escalation_category' => $category,
                    'handed_off_at' => now()->toIso8601String(),
                ]),
            ])->save();

            return [
                'conversation' => $lockedConversation->fresh(),
                'ticket' => $ticket->load(['order', 'assignee', 'messages.sender', 'messages.attachments'])->loadCount('messages'),
                'contact_name' => $contactName,
                'contact_email' => $contactEmail,
                'order_number' => $order?->number,
                'reused' => $reused,
            ];
        }, 3);

        $notifiedCount = $this->dispatchAdminNotifications(
            ticket: $result['ticket'],
            conversation: $result['conversation'],
            summary: $summary,
            reason: $reason,
            category: $category,
            priority: $priority,
            contactName: $result['contact_name'],
            contactEmail: $result['contact_email'],
            orderNumber: $result['order_number'],
            transcriptExcerpt: $transcript,
        );

        return [
            'conversation' => $result['conversation'],
            'ticket' => $result['ticket'],
            'notified_admins_count' => $notifiedCount,
            'reused_existing_ticket' => $result['reused'],
        ];
    }

    private function dispatchAdminNotifications(
        SupportTicket $ticket,
        Conversation $conversation,
        string $summary,
        string $reason,
        string $category,
        string $priority,
        string $contactName,
        string $contactEmail,
        ?string $orderNumber,
        string $transcriptExcerpt,
    ): int {
        $recipients = User::query()
            ->whereIn('role', ['admin', 'staff'])
            ->where('status', UserStatus::Active->value)
            ->get();

        $notification = new AdminAiEscalationNotification(
            ticketId: $ticket->id,
            ticketNumber: $ticket->number,
            conversationId: $conversation->id,
            summary: $summary,
            reason: $reason,
            category: $category,
            priority: $priority,
            contactName: $contactName,
            contactEmail: $contactEmail,
            orderNumber: $orderNumber,
            transcriptExcerpt: $transcriptExcerpt,
        );

        $send = function () use ($recipients, $notification): void {
            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, $notification);
            }

            $extraEmail = trim((string) config('ai.escalation_email', ''));
            if ($extraEmail !== '' && filter_var($extraEmail, FILTER_VALIDATE_EMAIL)) {
                $alreadySent = $recipients->contains(
                    fn (User $u): bool => strcasecmp((string) $u->email, $extraEmail) === 0,
                );
                if (! $alreadySent) {
                    Notification::route('mail', $extraEmail)->notify($notification);
                }
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($send);
        } else {
            $send();
        }

        $extraEmail = trim((string) config('ai.escalation_email', ''));
        $extraCount = ($extraEmail !== '' && filter_var($extraEmail, FILTER_VALIDATE_EMAIL)
            && ! $recipients->contains(fn (User $u): bool => strcasecmp((string) $u->email, $extraEmail) === 0))
            ? 1
            : 0;

        return $recipients->count() + $extraCount;
    }

    /** @return array{0: string, 1: string} */
    private function resolveContact(
        Conversation $conversation,
        ?User $user,
        mixed $inputName,
        mixed $inputEmail,
        bool $allowWithoutEmail,
    ): array {
        if ($user) {
            $name = $user->profile?->full_name ?: $user->name ?: $user->username ?: 'Customer';

            return [$name, (string) $user->email];
        }

        $name = trim((string) ($inputName ?? '')) ?: 'Guest Customer';
        $email = mb_strtolower(trim((string) ($inputEmail ?? '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = $allowWithoutEmail
                ? "guest-conv-{$conversation->id}@no-reply.limitra.com.ng"
                : "guest-conv-{$conversation->id}@no-reply.limitra.com.ng";
        }

        return [$name, $email];
    }

    private function resolveOrder(?User $user, string $contactEmail, mixed $orderId, mixed $orderNumber): ?Order
    {
        $query = Order::query();

        if ($user) {
            $query->where('user_id', $user->id);
        } elseif ($contactEmail !== '' && ! str_ends_with($contactEmail, '@no-reply.limitra.com.ng')) {
            $query->whereRaw('LOWER(contact_email) = ?', [mb_strtolower($contactEmail)]);
        } else {
            return null;
        }

        if (! empty($orderNumber)) {
            $normalized = trim((string) $orderNumber);
            $found = (clone $query)->whereRaw('LOWER(number) = ?', [mb_strtolower($normalized)])->first();
            if ($found) {
                return $found;
            }
        }

        if (is_numeric($orderId) && (int) $orderId > 0) {
            return (clone $query)->whereKey((int) $orderId)->first();
        }

        return null;
    }

    private function buildTranscriptExcerpt(Conversation $conversation): string
    {
        $messages = $conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->whereNull('tool_calls')
            ->orderByDesc('id')
            ->limit(8)
            ->get(['role', 'content'])
            ->reverse()
            ->values();

        if ($messages->isEmpty()) {
            return '';
        }

        $lines = [];
        foreach ($messages as $msg) {
            $content = trim($this->redactor->redactCardNumbers((string) ($msg->content ?? '')));
            if ($content === '') {
                continue;
            }
            $speaker = $msg->role === 'user' ? 'Customer' : 'Elo AI';
            $lines[] = "{$speaker}: ".Str::limit($content, 400);
        }

        return implode("\n", $lines);
    }

    private function normalizeCategory(string $category): string
    {
        $cat = mb_strtolower(trim($category));
        $cat = match ($cat) {
            'return', 'refund', 'returns', 'refunds' => 'return_refund',
            'general', 'complaint' => 'other',
            default => $cat,
        };

        $allowed = (array) $this->settings->value('support.allowed_categories', ['order', 'payment', 'delivery', 'return_refund', 'product', 'account', 'technical', 'other']);

        if (in_array($cat, $allowed, true)) {
            return $cat;
        }

        return in_array('other', $allowed, true) ? 'other' : (string) ($allowed[0] ?? 'other');
    }

    private function normalizePriority(string $priority): string
    {
        $p = mb_strtolower(trim($priority));

        return in_array($p, ['low', 'normal', 'high', 'urgent'], true) ? $p : 'normal';
    }

    private function higherPriority(string $current, string $incoming): string
    {
        $rank = ['low' => 1, 'normal' => 2, 'high' => 3, 'urgent' => 4];

        return ($rank[$incoming] ?? 2) > ($rank[$current] ?? 2) ? $incoming : $current;
    }
}
