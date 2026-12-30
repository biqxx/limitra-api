<?php

namespace Tests\Feature\AI;

use App\AI\AgentService;
use App\AI\Contracts\AgentDriver;
use App\AI\Contracts\Tool;
use App\AI\Data\AgentResponse;
use App\AI\Data\ToolContext;
use App\AI\Tools\CheckOrderStatusTool;
use App\AI\Tools\EscalateToAdminTool;
use App\AI\Tools\GetAlternativeProductsTool;
use App\AI\Tools\SearchKnowledgeBaseTool;
use App\Http\Middleware\TrackAnalytics;
use App\Models\AI\Conversation;
use App\Models\AI\ConversationMessage;
use App\Models\AI\KnowledgeDocument;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Order\ReturnRequest;
use App\Models\Order\Shipment;
use App\Models\Payment\Refund;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Support\SupportTicket;
use App\Models\User;
use App\Notifications\AdminAiEscalationNotification;
use App\Services\AI\WebConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EloAssistantEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-secret-with-at-least-thirty-two-characters']);
        $this->withoutMiddleware(TrackAnalytics::class);
    }

    public function test_tool_output_strips_product_ids_marker_and_caps_selected_cards_to_ai_picks(): void
    {
        $products = [];
        for ($i = 1; $i <= 25; $i++) {
            $products[] = [
                'id' => $i,
                'name' => "Phone {$i}",
                'price' => 100000 + $i * 1000,
            ];
        }

        $tool = new class($products) implements Tool
        {
            /** @param array<int, array<string, mixed>> $products */
            public function __construct(private array $products) {}

            public function getName(): string
            {
                return 'search_products';
            }

            public function getDefinition(): array
            {
                return ['name' => 'search_products', 'description' => 'mock', 'input_schema' => ['type' => 'object', 'properties' => []]];
            }

            public function execute(array $arguments, ToolContext $context): mixed
            {
                return $this->products;
            }
        };

        $driver = new class implements AgentDriver
        {
            private int $turn = 0;

            public function complete(array $messages, array $toolDefinitions, string $systemContext = '', bool $highReasoning = false): AgentResponse
            {
                $this->turn++;
                if ($this->turn === 1) {
                    return new AgentResponse(null, [['id' => 'c1', 'name' => 'search_products', 'arguments' => ['query' => 'phone']]], 'tool_use');
                }

                return new AgentResponse(
                    "Here are my top 3 picks for you.\n[[PRODUCT_IDS:12,3,25,999]]",
                    [],
                    'end_turn',
                );
            }
        };

        $this->app->instance(AgentService::class, new AgentService($driver, [$tool]));
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $convo = Conversation::create(['user_id' => $user->id, 'platform' => 'web', 'status' => 'open']);

        $res = $this->actingAs($user, 'api')->postJson("/api/v1/ai/conversations/{$convo->id}/messages", [
            'text' => 'Find me a good phone',
            'client_message_id' => 'elo-picks-001',
        ])->assertCreated();

        $this->assertStringNotContainsString('PRODUCT_IDS', (string) $res->json('data.content'));
        $this->assertSame([12, 3, 25], array_column($res->json('data.products'), 'id'));
    }

    public function test_tool_output_matches_paraphrased_titles_by_price_and_tokens_when_marker_omitted(): void
    {
        $candidates = [
            ['id' => 101, 'name' => 'Short Curly Wigs Brazilian Virgin Human Hair Bob 150 Density', 'brand' => 'Amecire', 'price' => 69900],
            ['id' => 102, 'name' => '28 Inch Long Deep Wave Synthetic Lace Front Wig', 'brand' => 'CLIONE', 'price' => 65500],
            ['id' => 103, 'name' => 'Unrelated Straight Silk Wig', 'brand' => 'Other', 'price' => 50000],
            ['id' => 104, 'name' => 'Short Pixie Cut Curly Wave Wig With Bangs', 'brand' => 'MGOKEMAY', 'price' => 38700],
        ];

        $tool = new class($candidates) implements Tool
        {
            /** @param array<int, array<string, mixed>> $candidates */
            public function __construct(private array $candidates) {}

            public function getName(): string
            {
                return 'search_products';
            }

            public function getDefinition(): array
            {
                return ['name' => 'search_products', 'description' => 'mock', 'input_schema' => ['type' => 'object', 'properties' => []]];
            }

            public function execute(array $arguments, ToolContext $context): mixed
            {
                return $this->candidates;
            }
        };

        $driver = new class implements AgentDriver
        {
            private int $turn = 0;

            public function complete(array $messages, array $toolDefinitions, string $systemContext = '', bool $highReasoning = false): AgentResponse
            {
                $this->turn++;
                if ($this->turn === 1) {
                    return new AgentResponse(null, [['id' => 'c1', 'name' => 'search_products', 'arguments' => ['query' => 'curly wig']]], 'tool_use');
                }

                return new AgentResponse(
                    "Top picks:\n1. Short Pixie Curly (MGOKEMAY) — ₦38,700\n2. 28-inch Deep Wave Synthetic — ₦65,500\n3. Short Curly Brazilian Hair (Amecire) — ₦69,900",
                    [],
                    'end_turn',
                );
            }
        };

        $this->app->instance(AgentService::class, new AgentService($driver, [$tool]));
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $convo = Conversation::create(['user_id' => $user->id, 'platform' => 'web', 'status' => 'open']);

        $res = $this->actingAs($user, 'api')->postJson("/api/v1/ai/conversations/{$convo->id}/messages", [
            'text' => 'curly wig',
            'client_message_id' => 'elo-paraphrase-001',
        ])->assertCreated();

        $this->assertSame([104, 102, 101], array_column($res->json('data.products'), 'id'));
    }

    public function test_clarifying_question_with_none_marker_returns_zero_product_cards(): void
    {
        $tool = new class implements Tool
        {
            public function getName(): string
            {
                return 'search_products';
            }

            public function getDefinition(): array
            {
                return ['name' => 'search_products', 'description' => 'mock', 'input_schema' => ['type' => 'object', 'properties' => []]];
            }

            public function execute(array $arguments, ToolContext $context): mixed
            {
                return [['id' => 1, 'name' => 'Alpha Phone', 'price' => 100000], ['id' => 2, 'name' => 'Beta Phone', 'price' => 500000]];
            }
        };

        $driver = new class implements AgentDriver
        {
            private int $turn = 0;

            public function complete(array $messages, array $toolDefinitions, string $systemContext = '', bool $highReasoning = false): AgentResponse
            {
                $this->turn++;
                if ($this->turn === 1) {
                    return new AgentResponse(null, [['id' => 'c1', 'name' => 'search_products', 'arguments' => ['query' => 'phone']]], 'tool_use');
                }

                return new AgentResponse("What's your budget range?\n[[PRODUCT_IDS:none]]", [], 'end_turn');
            }
        };

        $this->app->instance(AgentService::class, new AgentService($driver, [$tool]));
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $convo = Conversation::create(['user_id' => $user->id, 'platform' => 'web', 'status' => 'open']);

        $res = $this->actingAs($user, 'api')->postJson("/api/v1/ai/conversations/{$convo->id}/messages", [
            'text' => 'phone',
            'client_message_id' => 'elo-clarify-001',
        ])->assertCreated();

        $this->assertSame("What's your budget range?", $res->json('data.content'));
        $this->assertSame([], $res->json('data.products'));
    }

    public function test_check_order_status_supports_order_number_and_returns_rich_details(): void
    {
        $owner = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $other = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $cat = Category::create(['name' => 'Tech', 'slug' => 'tech']);
        $product = Product::create(['category_id' => $cat->id, 'name' => 'Earbuds', 'slug' => 'earbuds', 'price' => 25000, 'stock' => 5, 'status' => 'active']);

        $order = Order::create([
            'user_id' => $owner->id,
            'number' => 'LMT-TEST-9988',
            'currency' => 'NGN',
            'subtotal' => 25000,
            'grand_total' => 25000,
            'total_amount' => 25000,
            'status' => 'shipped',
            'payment_status' => 'paid',
            'fulfilment_status' => 'shipped',
            'payment_method' => 'card',
            'contact_email' => $owner->email,
            'delivery_method' => 'standard',
            'shipping_address' => ['city' => 'Lagos'],
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => 25000,
            'price_at_purchase' => 25000,
            'line_total' => 25000,
        ]);
        Shipment::create([
            'order_id' => $order->id,
            'courier' => 'GIG Logistics',
            'tracking_number' => 'GIG-123456',
            'status' => 'in_transit',
            'shipped_at' => now(),
        ]);
        $ret = ReturnRequest::create([
            'number' => 'RET-001',
            'order_id' => $order->id,
            'user_id' => $owner->id,
            'status' => 'approved',
            'resolution' => 'refund',
            'currency' => 'NGN',
            'requested_total' => 25000,
            'approved_total' => 25000,
        ]);
        Refund::create([
            'return_request_id' => $ret->id,
            'order_id' => $order->id,
            'user_id' => $owner->id,
            'reference' => 'REF-001',
            'method' => 'wallet',
            'status' => 'processed',
            'currency' => 'NGN',
            'amount' => 25000,
            'amount_minor' => 2500000,
            'reason' => 'damaged',
        ]);

        $tool = new CheckOrderStatusTool;
        $ownerRes = $tool->execute(['order_number' => 'lmt-test-9988'], new ToolContext($owner->id, 1, 'web'));
        $otherRes = $tool->execute(['order_number' => 'LMT-TEST-9988'], new ToolContext($other->id, 1, 'web'));

        $this->assertSame('LMT-TEST-9988', $ownerRes['number']);
        $this->assertSame('GIG-123456', $ownerRes['shipment']['tracking_number']);
        $this->assertSame('RET-001', $ownerRes['returns'][0]['number']);
        $this->assertSame('REF-001', $ownerRes['refunds'][0]['reference']);
        $this->assertSame('Order not found', $otherRes['error']);
    }

    public function test_search_knowledge_base_returns_only_indexed_documents(): void
    {
        KnowledgeDocument::create([
            'title' => 'Returns & Refunds Policy',
            'slug' => 'returns-refunds',
            'category' => 'returns',
            'content' => 'Items can be returned within 7 days of delivery in original packaging.',
            'status' => KnowledgeDocument::STATUS_INDEXED,
            'indexed_at' => now(),
        ]);
        KnowledgeDocument::create([
            'title' => 'Draft Returns Note',
            'slug' => 'draft-returns',
            'category' => 'returns',
            'content' => 'Internal draft return rules not yet published.',
            'status' => KnowledgeDocument::STATUS_DRAFT,
        ]);

        $res = (new SearchKnowledgeBaseTool)->execute(['query' => 'return'], new ToolContext(null, 1, 'web'));

        $this->assertCount(1, $res['documents']);
        $this->assertSame('Returns & Refunds Policy', $res['documents'][0]['title']);
    }

    public function test_escalate_to_admin_creates_ticket_hands_off_and_notifies_active_admins(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'email' => 'admin@limitra.test']);
        $customer = User::factory()->create(['role' => 'user', 'status' => 'active', 'email' => 'buyer@limitra.test']);

        $convo = Conversation::create(['user_id' => $customer->id, 'platform' => 'web', 'status' => 'open']);
        $convo->messages()->create(['role' => 'user', 'content' => 'My order arrived broken!']);

        $tool = app(EscalateToAdminTool::class);
        $res = $tool->execute([
            'summary' => 'Broken item arrived',
            'reason' => 'Customer reported damaged delivery.',
            'category' => 'return_refund',
            'priority' => 'high',
        ], ToolContext::fromConversation($convo));

        $this->assertTrue($res['escalated']);
        $this->assertSame('handed_off', $convo->fresh()->status);
        $this->assertSame(1, SupportTicket::count());

        Notification::assertSentTo($admin, AdminAiEscalationNotification::class);

        // Guest without email asks for contact email first
        $guestConvo = Conversation::create(['user_id' => null, 'platform' => 'web', 'status' => 'open']);
        $guestAsk = $tool->execute([
            'summary' => 'Guest payment question',
            'reason' => 'Charge failed',
        ], ToolContext::fromConversation($guestConvo));
        $this->assertFalse($guestAsk['escalated']);
        $this->assertTrue($guestAsk['needs_contact_email']);
    }

    public function test_tool_output_resolves_cross_turn_products_even_when_omitted_from_marker(): void
    {
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $convo = Conversation::create(['user_id' => $user->id, 'platform' => 'web', 'status' => 'open']);

        ConversationMessage::create(['conversation_id' => $convo->id, 'role' => 'user', 'content' => 'Phones under 400k']);
        ConversationMessage::create([
            'conversation_id' => $convo->id,
            'role' => 'tool',
            'tool_results' => [[
                'name' => 'search_products',
                'result' => [
                    'total_matches' => 10,
                    'products' => [
                        ['id' => 10, 'name' => 'C25 Unlocked Phone 6.5 FHD', 'brand' => 'Echoamo', 'price' => 351305],
                        ['id' => 11, 'name' => '25 Ultra Unlocked Phone 6.8', 'brand' => 'ExAchat', 'price' => 370940],
                    ],
                ],
            ]],
        ]);
        ConversationMessage::create(['conversation_id' => $convo->id, 'role' => 'assistant', 'content' => 'Earlier picks.']);

        $turn2Request = ConversationMessage::create(['conversation_id' => $convo->id, 'role' => 'user', 'content' => 'Find more']);
        ConversationMessage::create([
            'conversation_id' => $convo->id,
            'role' => 'tool',
            'tool_results' => [[
                'name' => 'get_alternative_products',
                'result' => [
                    'total_matches' => 1,
                    'products' => [
                        ['id' => 20, 'name' => 'Apple iPhone 11 128GB White - Unlocked (Renewed)', 'brand' => 'Apple', 'price' => 390235, 'image_url' => 'https://cdn.example.com/ip11.jpg'],
                    ],
                ],
            ]],
        ]);
        $turn2Assistant = ConversationMessage::create([
            'conversation_id' => $convo->id,
            'role' => 'assistant',
            'content' => "More options:\n1. Echoamo C25 — ₦351,305\n2. Apple iPhone 11 128GB White (Renewed) — ₦390,235\n[[PRODUCT_IDS:20]]",
        ]);

        $output = app(WebConversationService::class)->toolOutput($turn2Request, $turn2Assistant);

        $this->assertSame([10, 20], array_column($output['products'], 'id'));
        $this->assertStringNotContainsString('PRODUCT_IDS', (string) $output['cleaned_content']);
    }

    public function test_tool_output_deduplicates_near_identical_cards_and_reconciles_missing_models(): void
    {
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $convo = Conversation::create(['user_id' => $user->id, 'platform' => 'web', 'status' => 'open']);

        $request = ConversationMessage::create(['conversation_id' => $convo->id, 'role' => 'user', 'content' => 'More phones']);
        ConversationMessage::create([
            'conversation_id' => $convo->id,
            'role' => 'tool',
            'tool_results' => [[
                'name' => 'search_products',
                'result' => [
                    'total_matches' => 5,
                    'products' => [
                        ['id' => 301, 'name' => 'Huness 14 PM Unlocked Smartphone | 6800mAh Battery, 108MP Camera', 'brand' => 'Huness', 'price' => 311015],
                        ['id' => 302, 'name' => 'Huness 14 PM Unlocked Smartphone | 6800mAh Battery | 512GB Storage', 'brand' => 'Huness', 'price' => 311015, 'image_url' => 'https://cdn.example.com/huness.jpg'],
                        ['id' => 303, 'name' => 'Huness 14 PM Unlocked Smartphone: 6800mAh Battery, 512GB Storage', 'brand' => 'Huness', 'price' => 311015],
                        ['id' => 304, 'name' => 'Xiaomi Redmi Note 11 Pro 5G 128GB', 'brand' => 'Xiaomi', 'price' => 393550],
                        ['id' => 305, 'name' => 'OYKOSE 26 Ultra 16GB+512GB Android 15', 'brand' => 'OYKOSE', 'price' => 290700],
                    ],
                ],
            ]],
        ]);
        $assistant = ConversationMessage::create([
            'conversation_id' => $convo->id,
            'role' => 'assistant',
            'content' => "Wider spread:\n- Huness 14 PM — ₦311,015\n- Xiaomi Redmi Note 11 Pro 5G 128GB — ₦393,550\n- OYKOSE 26 Ultra — ₦290,700\n[[PRODUCT_IDS:301,302,303]]",
        ]);

        $output = app(WebConversationService::class)->toolOutput($request, $assistant);
        $ids = array_column($output['products'], 'id');

        $this->assertCount(3, $ids);
        $this->assertContains(301, $ids);
        $this->assertNotContains(302, $ids);
        $this->assertNotContains(303, $ids);
        $this->assertSame([301, 304, 305], $ids);
    }

    public function test_get_alternative_products_returns_images_discounts_and_respects_exclusions(): void
    {
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones-alt']);
        $base = Product::create([
            'category_id' => $category->id,
            'name' => 'Base Phone',
            'slug' => 'base-phone',
            'brand' => 'Alpha',
            'price' => 200000,
            'stock' => 5,
            'status' => 'active',
        ]);
        $excluded = Product::create([
            'category_id' => $category->id,
            'name' => 'Excluded Alt Phone',
            'slug' => 'excluded-alt-phone',
            'brand' => 'Beta',
            'price' => 210000,
            'stock' => 5,
            'status' => 'active',
        ]);
        $alt = Product::create([
            'category_id' => $category->id,
            'name' => 'Included Alt Phone',
            'slug' => 'included-alt-phone',
            'brand' => 'Gamma',
            'price' => 180000,
            'compare_at_price' => 220000,
            'stock' => 5,
            'status' => 'active',
            'images' => ['https://cdn.example.com/gamma.jpg'],
        ]);

        $result = (new GetAlternativeProductsTool)->execute([
            'product_id' => $base->id,
            'exclude_product_ids' => [$excluded->id],
        ], new ToolContext(null, 1, 'web'));

        $this->assertSame(1, $result['total_matches']);
        $this->assertSame(1, $result['returned_count']);
        $this->assertSame($alt->id, $result['products'][0]['id']);
        $this->assertSame('https://cdn.example.com/gamma.jpg', $result['products'][0]['image_url']);
        $this->assertSame(220000.0, $result['products'][0]['compare_at_price']);
        $this->assertGreaterThan(0, $result['products'][0]['discount_percentage']);
    }
}
