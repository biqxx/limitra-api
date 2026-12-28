<?php

namespace App\Services\AI;

use App\AI\AgentService;
use App\Jobs\AI\ProcessAIMessageJob;
use App\Models\AI\Conversation;
use App\Models\AI\ConversationMessage;
use App\Models\Support\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WebConversationService
{
    public function __construct(
        private readonly AgentService $agent,
        private readonly AttachmentSecurityScanner $attachmentScanner = new AttachmentSecurityScanner,
        private readonly TranscriptRedactionService $redactor = new TranscriptRedactionService,
    ) {}

    /** @return array{conversation: Conversation, greeting: ConversationMessage, guest_token: ?string} */
    public function create(?User $user, array $data, ?string $guestToken = null): array
    {
        $issuedGuestToken = null;
        if ($user === null) {
            $issuedGuestToken = ($guestToken !== null && strlen($guestToken) >= 16)
                ? $guestToken
                : bin2hex(random_bytes(32));
        }

        return DB::transaction(function () use ($user, $data, $issuedGuestToken): array {
            $conversation = Conversation::query()->create([
                'user_id' => $user?->id,
                'guest_token_hash' => $issuedGuestToken !== null ? hash('sha256', $issuedGuestToken) : null,
                'social_account_id' => null,
                'platform' => 'web',
                'status' => 'open',
                'context' => $data['context'] ?? null,
                'last_message_at' => now(),
            ]);
            $greeting = $conversation->messages()->create([
                'role' => 'assistant',
                'content' => config('ai.web_greeting'),
            ]);

            return [
                'conversation' => $conversation,
                'greeting' => $greeting,
                'guest_token' => $issuedGuestToken,
            ];
        }, 3);
    }

    public function messages(Conversation $conversation, ?User $user, int $perPage, ?string $guestToken = null, ?int $afterId = null): CursorPaginator
    {
        $this->assertOwnerOrStaff($conversation, $user, $guestToken);

        return $conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->whereNull('tool_calls')
            ->when($afterId !== null, fn ($query) => $query->where('id', '>', $afterId))
            ->oldest('id')
            ->cursorPaginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $images
     * @return array{message: ConversationMessage, replayed: bool, async?: bool}
     */
    public function send(Conversation $conversation, ?User $user, array $data, array $images = [], ?string $guestToken = null): array
    {
        $this->assertOwner($conversation, $user, $guestToken);
        $lock = Cache::lock("ai:web:conversation:{$conversation->id}", 180);
        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'conversation' => ['Another message is currently being processed for this conversation.'],
            ]);
        }

        try {
            $requestMessage = $this->requestMessage($conversation, $user, $data, $images, $guestToken);
            $existing = ConversationMessage::query()
                ->where('request_message_id', $requestMessage->id)
                ->where('role', 'assistant')
                ->whereNull('tool_calls')
                ->first();
            if ($existing) {
                return ['message' => $existing, 'replayed' => true];
            }

            if (! empty($data['async'])) {
                ProcessAIMessageJob::dispatch($conversation->id, $requestMessage->id);

                return ['message' => $requestMessage, 'replayed' => false, 'async' => true];
            }

            $assistant = $this->agent->respondToMessage($conversation->fresh(), $requestMessage);
            $output = $this->toolOutput($requestMessage, $assistant);
            $updates = [
                'metadata' => array_merge($assistant->metadata ?? [], [
                    'products' => $output['products'],
                    'actions' => $output['actions'],
                ]),
            ];
            if ($output['cleaned_content'] !== null) {
                $updates['content'] = $output['cleaned_content'];
            }
            $assistant->forceFill($updates)->save();

            return ['message' => $assistant->fresh(), 'replayed' => false];
        } finally {
            $lock->release();
        }
    }

    /** @return array{conversation: Conversation, ticket: SupportTicket} */
    public function handoff(
        Conversation $conversation,
        User $user,
        ?string $reason,
        SupportTicketService $tickets,
    ): array {
        $this->assertOwner($conversation, $user);

        return DB::transaction(function () use ($conversation, $user, $reason, $tickets): array {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            if ($conversation->status === 'closed') {
                throw ValidationException::withMessages([
                    'conversation' => ['Cannot hand off a closed conversation.'],
                ]);
            }

            // Idempotent handoff: return existing ticket if already handed off
            if (! empty($conversation->context['support_ticket_id'])) {
                $existingTicket = SupportTicket::query()->find($conversation->context['support_ticket_id']);
                if ($existingTicket) {
                    return [
                        'conversation' => $conversation,
                        'ticket' => $existingTicket,
                    ];
                }
            }

            $subject = "AI Support Transfer: Conversation #{$conversation->id}";
            $messageContent = 'Customer requested human support handoff from AI conversation.'
                .($reason ? "\nReason: {$reason}" : '');

            $ticket = $tickets->create([
                'category' => 'general',
                'subject' => $subject,
                'message' => $messageContent,
                'order_id' => $conversation->context['order_id'] ?? null,
                'contact_name' => $user->name ?? $user->username,
                'contact_email' => $user->email,
            ], $user);

            $conversation->forceFill([
                'status' => 'handed_off',
                'context' => array_merge($conversation->context ?? [], [
                    'support_ticket_id' => $ticket->id,
                    'support_ticket_number' => $ticket->number,
                    'handoff_reason' => $reason,
                    'handed_off_at' => now()->toIso8601String(),
                ]),
            ])->save();

            $conversation->messages()->create([
                'role' => 'assistant',
                'content' => "You have been transferred to human support. Your support ticket is #{$ticket->number}.",
                'metadata' => [
                    'actions' => [
                        [
                            'type' => 'ticket_created',
                            'ticket_id' => $ticket->id,
                            'ticket_number' => $ticket->number,
                        ],
                    ],
                ],
            ]);

            return [
                'conversation' => $conversation->fresh(),
                'ticket' => $ticket,
            ];
        }, 3);
    }

    public function close(Conversation $conversation, ?User $user, ?string $guestToken = null): Conversation
    {
        $this->assertOwner($conversation, $user, $guestToken);

        return DB::transaction(function () use ($conversation): Conversation {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            if ($conversation->status !== 'closed') {
                $conversation->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
            }

            return $conversation;
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAttachment(Conversation $conversation, ?User $user, string $attachmentId, ?string $guestToken = null): array
    {
        $this->assertOwnerOrStaff($conversation, $user, $guestToken);

        $messages = $conversation->messages()
            ->whereNotNull('metadata')
            ->get();

        foreach ($messages as $msg) {
            $attachments = $msg->metadata['attachments'] ?? [];
            foreach ($attachments as $att) {
                if (($att['id'] ?? null) === $attachmentId) {
                    return $att;
                }
            }
        }

        abort(404, 'Attachment not found.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $images
     */
    private function requestMessage(Conversation $conversation, ?User $user, array $data, array $images = [], ?string $guestToken = null): ConversationMessage
    {
        return DB::transaction(function () use ($conversation, $user, $data, $images, $guestToken): ConversationMessage {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $this->assertOwner($conversation, $user, $guestToken);
            if (! in_array($conversation->status, ['open', 'handed_off'], true)) {
                throw ValidationException::withMessages([
                    'conversation' => ['This conversation is closed.'],
                ]);
            }

            $sanitizedText = $this->redactor->redactCardNumbers((string) $data['text']);

            // Check if client message ID was already used
            $existing = ConversationMessage::query()
                ->where('conversation_id', $conversation->id)
                ->where('client_message_id', $data['client_message_id'])
                ->first();

            if ($existing) {
                if ($existing->role !== 'user' || ! hash_equals((string) $existing->content, $sanitizedText)) {
                    throw ValidationException::withMessages([
                        'client_message_id' => ['This client message ID was already used for different content.'],
                    ]);
                }

                return $existing;
            }

            $storedAttachments = [];
            $imageUrls = [];
            foreach ($images as $img) {
                if ($img instanceof UploadedFile) {
                    $attData = $this->attachmentScanner->validateAndStore($img, $conversation->id);
                    $attData['download_url'] = url("/api/v1/ai/conversations/{$conversation->id}/attachments/{$attData['id']}");
                    $storedAttachments[] = $attData;
                    $imageUrls[] = $attData['download_url'];
                }
            }

            $metadata = [];
            if (! empty($storedAttachments)) {
                $metadata['attachments'] = $storedAttachments;
            }
            if (! empty($imageUrls)) {
                $metadata['images'] = $imageUrls;
            }

            return ConversationMessage::query()->create([
                'conversation_id' => $conversation->id,
                'client_message_id' => $data['client_message_id'],
                'role' => 'user',
                'content' => $sanitizedText,
                'metadata' => ! empty($metadata) ? $metadata : null,
            ]);
        }, 3);
    }

    /** @return array{products: array<int, mixed>, actions: array<int, array<string, mixed>>, cleaned_content: ?string} */
    public function toolOutput(ConversationMessage $request, ConversationMessage $assistant): array
    {
        $candidates = collect();
        $actions = collect();
        $toolMessages = ConversationMessage::query()
            ->where('conversation_id', $request->conversation_id)
            ->where('role', 'tool')
            ->whereBetween('id', [$request->id, $assistant->id])
            ->get();

        foreach ($toolMessages->flatMap(fn (ConversationMessage $message): array => $message->tool_results ?? []) as $entry) {
            $result = is_array($entry['result'] ?? null) ? $entry['result'] : [];
            $name = $entry['name'] ?? null;
            if (is_array($result['products'] ?? null)) {
                $candidates->push(...$result['products']);
            } elseif (in_array($name, ['search_products', 'get_alternative_products'], true) && array_is_list($result)) {
                $candidates->push(...$result);
            } elseif ($name === 'get_product_details' && isset($result['id'])) {
                $candidates->push($result);
            }

            $action = match ($name) {
                'add_to_cart', 'remove_from_cart' => isset($result['cart_id'])
                    ? ['type' => 'cart_updated', 'cart_id' => $result['cart_id']]
                    : null,
                'generate_payment_link' => isset($result['checkout_url'])
                    ? ['type' => 'open_checkout', 'url' => $result['checkout_url']]
                    : null,
                'check_order_status' => isset($result['id'])
                    ? ['type' => 'open_order_tracking', 'order_id' => $result['id'], 'order_number' => $result['number'] ?? null]
                    : null,
                'escalate_to_admin' => ($result['escalated'] ?? false) === true && isset($result['ticket_id'])
                    ? [
                        'type' => 'ticket_created',
                        'ticket_id' => $result['ticket_id'],
                        'ticket_number' => $result['ticket_number'] ?? null,
                    ]
                    : null,
                default => null,
            };
            if ($action) {
                $actions->push($action);
            }
        }

        $uniqueCandidates = $candidates
            ->filter(fn (mixed $product): bool => is_array($product) && isset($product['id']))
            ->unique('id')
            ->values();

        $rawContent = (string) ($assistant->content ?? '');
        $cleanedContent = null;
        $selectedProducts = collect();

        if (preg_match('/\[\[PRODUCT_IDS:\s*([^\]]*)\]\]/i', $rawContent, $matches)) {
            $stripped = trim((string) preg_replace('/\s*\[\[PRODUCT_IDS:\s*[^\]]*\]\]\s*/i', "\n", $rawContent));
            $cleanedContent = $stripped !== '' ? $stripped : $rawContent;

            $markerValue = trim((string) ($matches[1] ?? ''));
            if ($markerValue !== '' && strcasecmp($markerValue, 'none') !== 0) {
                $candidateById = $uniqueCandidates->keyBy(fn (array $p): string => (string) $p['id']);
                $pickedIds = preg_split('/[\s,]+/', $markerValue, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $seen = [];
                foreach ($pickedIds as $pid) {
                    $pid = trim($pid);
                    if (! ctype_digit($pid) || isset($seen[$pid]) || ! $candidateById->has($pid)) {
                        continue;
                    }
                    $seen[$pid] = true;
                    $selectedProducts->push($candidateById->get($pid));
                    if ($selectedProducts->count() >= 5) {
                        break;
                    }
                }
            }
        } else {
            // Fallback when a model omits the [[PRODUCT_IDS:...]] marker.
            $lowerContent = mb_strtolower($rawContent);
            $matched = [];
            foreach ($uniqueCandidates as $p) {
                $offset = $this->findProductMentionOffset($p, $rawContent, $lowerContent);
                if ($offset !== null) {
                    $matched[] = ['offset' => $offset, 'product' => $p];
                }
            }

            if ($matched !== []) {
                usort($matched, static fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);
                $selectedProducts = collect($matched)->take(5)->pluck('product')->values();
            } elseif (
                $uniqueCandidates->count() > 1
                && str_ends_with(trim($rawContent), '?')
                && ! preg_match('/₦|NGN|\bN\s?\d/i', $rawContent)
            ) {
                $selectedProducts = collect();
            } else {
                $selectedProducts = $uniqueCandidates->take(3);
            }
        }

        return [
            'products' => $selectedProducts->values()->all(),
            'actions' => $actions->values()->all(),
            'cleaned_content' => $cleanedContent,
        ];
    }

    /**
     * Find the character offset where a candidate product is mentioned in the
     * assistant reply — handles exact names as well as paraphrased long titles
     * identified by exact price plus brand or significant title token overlap.
     *
     * @param  array<string, mixed>  $product
     */
    private function findProductMentionOffset(array $product, string $rawContent, string $lowerContent): ?int
    {
        $name = mb_strtolower(trim((string) ($product['name'] ?? '')));
        if ($name !== '') {
            $exactPos = mb_strpos($lowerContent, $name);
            if ($exactPos !== false) {
                return $exactPos;
            }
        }

        $intPrice = (int) round((float) ($product['price'] ?? 0));
        if ($intPrice <= 0) {
            return null;
        }

        $commaPrice = number_format($intPrice, 0, '.', ',');
        $plainPrice = (string) $intPrice;
        $pricePattern = '/(?<![\d,])(?:'.preg_quote($commaPrice, '/').'|'.preg_quote($plainPrice, '/').')(?![\d])/u';

        if (! preg_match($pricePattern, $rawContent, $priceMatch, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $brand = mb_strtolower(trim((string) ($product['brand'] ?? '')));
        $brandMatched = mb_strlen($brand) >= 2 && str_contains($lowerContent, $brand);

        if (! $brandMatched) {
            $stopWords = ['with', 'from', 'that', 'this', 'your', 'women', 'black', 'white', 'size', 'inch', 'pack', 'best', 'free', 'sale'];
            $tokens = array_values(array_unique(array_filter(
                preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $token): bool => mb_strlen($token) >= 4 && ! in_array($token, $stopWords, true),
            )));
            $overlap = 0;
            foreach ($tokens as $token) {
                if (str_contains($lowerContent, $token)) {
                    $overlap++;
                    if ($overlap >= 2) {
                        break;
                    }
                }
            }
            if ($overlap < 2) {
                return null;
            }
        }

        $byteOffset = (int) $priceMatch[0][1];

        return mb_strlen(substr($rawContent, 0, $byteOffset));
    }

    private function assertOwner(Conversation $conversation, ?User $user, ?string $guestToken = null): void
    {
        if ($conversation->platform !== 'web') {
            abort(403, 'Forbidden.');
        }

        if ($conversation->user_id !== null) {
            if ($user === null) {
                abort(401, 'Unauthenticated.');
            }
            if ($conversation->user_id !== $user->id) {
                abort(403, 'Forbidden.');
            }

            return;
        }

        if ($conversation->guest_token_hash === null || $guestToken === null || $guestToken === ''
            || ! hash_equals($conversation->guest_token_hash, hash('sha256', $guestToken))) {
            abort(403, 'Forbidden.');
        }
    }

    private function assertOwnerOrStaff(Conversation $conversation, ?User $user, ?string $guestToken = null): void
    {
        if ($user !== null && in_array($user->role, ['admin', 'staff'], true)) {
            return;
        }

        $this->assertOwner($conversation, $user, $guestToken);
    }
}
