<?php

namespace App\AI\Tools;

use App\AI\Contracts\Tool;
use App\AI\Data\ToolContext;
use App\Models\AI\Conversation;
use App\Services\AI\AdminEscalationService;

class EscalateToAdminTool implements Tool
{
    public function __construct(
        private readonly AdminEscalationService $escalations,
    ) {}

    public function getName(): string
    {
        return 'escalate_to_admin';
    }

    public function getDefinition(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'Refer/escalate this conversation to Limitra admins for human review. Creates a linked support ticket with the chat transcript, marks the conversation handed_off, and sends in-app + email notifications to active admins/staff. Use for complaints, damaged/wrong/missing items, payment or refund disputes, explicit requests for a human, or any issue Elo cannot resolve directly.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'summary' => [
                        'type' => 'string',
                        'description' => 'Short headline summarizing the issue for admins (e.g. "Damaged wig received on order LMT-1234").',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Detailed explanation of the customer\'s complaint, request, and what Elo already checked.',
                    ],
                    'category' => [
                        'type' => 'string',
                        'enum' => ['order', 'payment', 'delivery', 'return_refund', 'product', 'account', 'technical', 'other'],
                        'description' => 'Issue category.',
                    ],
                    'priority' => [
                        'type' => 'string',
                        'enum' => ['low', 'normal', 'high', 'urgent'],
                        'description' => 'Urgency level: urgent (active fraud/charged twice/lost high-value order), high (damaged/wrong/missing item or failed refund), normal (general follow-up), low (minor question).',
                    ],
                    'order_id' => [
                        'type' => 'integer',
                        'description' => 'Optional order ID if known.',
                    ],
                    'order_number' => [
                        'type' => 'string',
                        'description' => 'Optional order number (e.g. "LMT-...") if provided by the customer.',
                    ],
                    'contact_name' => [
                        'type' => 'string',
                        'description' => 'Guest customer\'s name (only needed when not signed in).',
                    ],
                    'contact_email' => [
                        'type' => 'string',
                        'description' => 'Guest customer\'s email address so admins can reply directly (only needed when not signed in).',
                    ],
                    'skip_email' => [
                        'type' => 'boolean',
                        'description' => 'Set true only if a guest explicitly declines to share their email and still wants the issue logged for admins.',
                    ],
                ],
                'required' => ['summary', 'reason'],
            ],
        ];
    }

    public function execute(array $arguments, ToolContext $context): mixed
    {
        $conversation = Conversation::query()->find($context->conversationId);
        if (! $conversation) {
            return ['escalated' => false, 'error' => 'Conversation not found.'];
        }

        $contactEmail = trim((string) ($arguments['contact_email'] ?? ''));
        $skipEmail = (bool) ($arguments['skip_email'] ?? false);

        if ($context->userId === null && $contactEmail === '' && ! $skipEmail) {
            return [
                'escalated' => false,
                'needs_contact_email' => true,
                'message' => 'Please ask the customer for their name and email address so our admin team can follow up directly. If they prefer not to share an email, call escalate_to_admin again with skip_email=true.',
            ];
        }

        $result = $this->escalations->escalate($conversation, [
            'summary' => $arguments['summary'] ?? 'Customer needs admin assistance',
            'reason' => $arguments['reason'] ?? '',
            'category' => $arguments['category'] ?? 'other',
            'priority' => $arguments['priority'] ?? 'normal',
            'order_id' => $arguments['order_id'] ?? null,
            'order_number' => $arguments['order_number'] ?? null,
            'contact_name' => $arguments['contact_name'] ?? null,
            'contact_email' => $contactEmail !== '' ? $contactEmail : null,
            'allow_without_email' => $skipEmail,
        ]);

        return [
            'escalated' => true,
            'ticket_id' => $result['ticket']->id,
            'ticket_number' => $result['ticket']->number,
            'priority' => $result['ticket']->priority,
            'category' => $result['ticket']->category,
            'reused_existing_ticket' => $result['reused_existing_ticket'],
            'notified_admins_count' => $result['notified_admins_count'],
            'message' => $result['reused_existing_ticket']
                ? "Added this update to your existing support ticket {$result['ticket']->number} and notified our admin team by email."
                : "Created support ticket {$result['ticket']->number} and notified our admin team by email and dashboard alert.",
        ];
    }
}
