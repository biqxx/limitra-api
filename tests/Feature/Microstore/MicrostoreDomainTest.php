<?php

namespace Tests\Feature\Microstore;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Microstore\Microstore;
use App\Models\Order\Order;
use App\Models\Order\ReturnRequest;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Microstore\MicrostoreAttributionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MicrostoreDomainTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $admin;

    private Product $product1;

    private Product $product2;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-secret-with-at-least-thirty-two-characters']);
        $this->withoutMiddleware(TrackAnalytics::class);

        $this->creator = User::factory()->create(['role' => 'user']);
        $this->admin = User::factory()->admin()->create();

        $category = Category::create([
            'name' => 'Fashion & Style',
            'slug' => 'fashion-style',
            'is_active' => true,
        ]);

        $this->product1 = Product::create([
            'category_id' => $category->id,
            'name' => 'Classic Leather Jacket',
            'slug' => 'classic-leather-jacket',
            'price' => 45000,
            'stock' => 10,
            'status' => 'active',
        ]);

        $this->product2 = Product::create([
            'category_id' => $category->id,
            'name' => 'Designer Sunglasses',
            'slug' => 'designer-sunglasses',
            'price' => 15000,
            'stock' => 20,
            'status' => 'active',
        ]);
    }

    public function test_owner_can_upload_logo_and_banner_on_the_settings_request(): void
    {
        $disk = Storage::fake('public');
        $store = Microstore::create([
            'user_id' => $this->creator->id, 'name' => 'Image Store', 'slug' => 'image-store',
            'status' => 'active', 'moderation_status' => 'approved',
        ]);
        $url = '/api/v1/my-microstore';

        $this->actingAs(User::factory()->create(), 'api')
            ->post($url, ['_method' => 'PATCH', 'logo' => UploadedFile::fake()->image('other.png')], ['Accept' => 'application/json'])
            ->assertNotFound();

        $response = $this->actingAs($this->creator, 'api')->post($url, [
            '_method' => 'PATCH',
            'name' => 'Updated Image Store',
            'logo' => UploadedFile::fake()->image('logo.png', 500, 500),
            'banner' => UploadedFile::fake()->image('banner.jpg', 1200, 400),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.name', 'Updated Image Store');

        foreach (['logo', 'banner'] as $field) {
            $imageUrl = $response->json("data.{$field}_url");
            $path = "microstores/{$store->id}/{$field}/".basename($imageUrl);
            $disk->assertExists($path);
            $this->assertSame(Microstore::imageUrl($path), $imageUrl);
            $this->get(parse_url($imageUrl, PHP_URL_PATH))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        }

        $bannerPath = 'microstores/'.$store->id.'/banner/'.basename($response->json('data.banner_url'));
        $store->update(['banner_url' => $disk->url($bannerPath)]);
        $this->getJson('/api/v1/microstores/image-store')
            ->assertOk()->assertJsonPath('data.banner_url', $response->json('data.banner_url'));
        $this->post($url, ['_method' => 'PATCH', 'logo' => UploadedFile::fake()->create('invalid.txt')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('logo');
        $this->patchJson($url, ['logo_url' => null])->assertOk()->assertJsonPath('data.logo_url', null)
            ->assertJsonPath('data.banner_url', $response->json('data.banner_url'));
        $this->get('/api/v1/store-media/'.$store->id.'/banner/missing.jpg')->assertNotFound();
        $celebrity = Microstore::create([
            'user_id' => $this->creator->id, 'name' => 'Celebrity Image Store', 'slug' => 'celebrity-image-store',
            'type' => 'celebrity', 'status' => 'active', 'moderation_status' => 'approved',
        ]);
        $celebrityImage = $this->post('/api/v1/my-celebrity-store', [
            '_method' => 'PATCH', 'banner' => UploadedFile::fake()->image('celebrity.png'),
        ], ['Accept' => 'application/json'])->assertOk()->json('data.banner_url');
        $this->assertStringContainsString('/store-media/'.$celebrity->id.'/banner/', $celebrityImage);
        $this->get(parse_url($celebrityImage, PHP_URL_PATH))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_creator_can_create_and_manage_microstore_and_products(): void
    {
        // Creator creates microstore
        $createRes = $this->actingAs($this->creator, 'api')
            ->postJson('/api/v1/my-microstore', [
                'name' => 'Alex Fashion Boutique',
                'phone' => '+234 801-234-5678',
                'social_handles' => [['platform' => 'Instagram', 'handle' => '@alex']],
                'estimated_followers' => 1200,
                'slug' => 'alex-boutique',
                'tagline' => 'Curated modern fashion for everyday style',
                'bio' => 'Fashion influencer based in Lagos and London.',
                'theme_color' => '#1a1a1a',
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.name', 'Alex Fashion Boutique')
            ->assertJsonPath('data.slug', 'alex-boutique')
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.owner_phone', '+2348012345678');

        $microstoreId = $createRes->json('data.id');

        // Cannot create second microstore
        $duplicateRes = $this->actingAs($this->creator, 'api')
            ->postJson('/api/v1/my-microstore', [
                'name' => 'Another Store',
                'social_handles' => [['platform' => 'Instagram', 'handle' => '@alex']],
                'estimated_followers' => 1200,
            ]);
        $duplicateRes->assertStatus(422);

        // Creator updates branding
        $updateRes = $this->actingAs($this->creator, 'api')
            ->patchJson('/api/v1/my-microstore', [
                'name' => 'Alex Fashion Studio',
                'tagline' => 'Updated curated tagline',
            ]);
        $updateRes->assertOk()
            ->assertJsonPath('data.name', 'Alex Fashion Studio')
            ->assertJsonPath('data.slug', 'alex-boutique')
            ->assertJsonPath('data.tagline', 'Updated curated tagline');

        // Creator adds product
        $addProductRes = $this->actingAs($this->creator, 'api')
            ->postJson('/api/v1/my-microstore/products', [
                'product_id' => $this->product1->id,
                'custom_title' => "Alex's Favorite Leather Jacket",
                'custom_description' => 'Tested in winter and rain, top quality.',
                'is_pinned' => true,
            ]);

        $addProductRes->assertCreated()
            ->assertJsonPath('data.custom_title', "Alex's Favorite Leather Jacket")
            ->assertJsonPath('data.is_pinned', true);

        // Creator adds second product
        $this->actingAs($this->creator, 'api')
            ->postJson('/api/v1/my-microstore/products', [
                'product_id' => $this->product2->id,
            ])->assertCreated();

        // Creator views own microstore
        $viewMyStoreRes = $this->actingAs($this->creator, 'api')
            ->getJson('/api/v1/my-microstore');

        $viewMyStoreRes->assertOk()
            ->assertJsonPath('data.name', 'Alex Fashion Studio')
            ->assertJsonCount(2, 'data.curated_products');

        // Creator updates product
        $this->actingAs($this->creator, 'api')
            ->patchJson("/api/v1/my-microstore/products/{$this->product1->id}", [
                'custom_title' => 'Updated Custom Title',
            ])->assertOk()
            ->assertJsonPath('data.custom_title', 'Updated Custom Title');

        // Creator removes product 2
        $this->actingAs($this->creator, 'api')
            ->deleteJson("/api/v1/my-microstore/products/{$this->product2->id}")
            ->assertOk();

        $this->assertDatabaseMissing('microstore_products', [
            'microstore_id' => $microstoreId,
            'product_id' => $this->product2->id,
        ]);
    }

    public function test_public_browsing_view_increment_and_click_tracking(): void
    {
        $microstore = Microstore::create([
            'user_id' => $this->creator->id,
            'name' => 'Vintage Vault',
            'slug' => 'vintage-vault',
            'tagline' => 'Best vintage items',
            'status' => 'active',
            'moderation_status' => 'approved',
            'views_count' => 10,
        ]);

        $microstore->products()->attach($this->product1->id, [
            'custom_title' => 'Vintage Jacket',
            'sort_order' => 1,
            'is_pinned' => true,
        ]);

        // Public list
        $this->getJson('/api/v1/microstores')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.slug', 'vintage-vault');

        // Public show increments view count
        $this->getJson('/api/v1/microstores/vintage-vault')
            ->assertOk()
            ->assertJsonPath('data.name', 'Vintage Vault')
            ->assertJsonPath('data.views_count', 11);

        $this->assertEquals(11, $microstore->fresh()->views_count);
        $this->assertDatabaseHas('microstore_events', [
            'microstore_id' => $microstore->id,
            'event_type' => 'view',
        ]);

        // Public curated products
        $this->getJson('/api/v1/microstores/vintage-vault/products')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.custom_title', 'Vintage Jacket');

        // Public track click
        $this->postJson('/api/v1/microstores/vintage-vault/clicks', [
            'product_id' => $this->product1->id,
            'session_id' => 'sess_abc123',
        ])->assertOk();

        $this->assertDatabaseHas('microstore_events', [
            'microstore_id' => $microstore->id,
            'event_type' => 'product_click',
            'product_id' => $this->product1->id,
        ]);

        // Creator checks analytics
        $analyticsRes = $this->actingAs($this->creator, 'api')
            ->getJson('/api/v1/my-microstore/analytics');

        $analyticsRes->assertOk()
            ->assertJsonPath('data.views_count', 11)
            ->assertJsonPath('data.clicks_count', 1);
    }

    public function test_store_chat_replies_include_sender_profiles(): void
    {
        $buyer = User::factory()->create();
        $buyer->profile()->create(['first_name' => 'Ada', 'last_name' => 'Buyer']);
        $this->creator->profile()->create(['first_name' => 'Sam', 'last_name' => 'Seller']);
        Microstore::create([
            'user_id' => $this->creator->id,
            'type' => 'microstore',
            'slug' => 'chat-store',
            'name' => 'Chat store',
            'status' => 'active',
            'moderation_status' => 'approved',
        ]);
        $chat = '/api/v1/microstores/chat-store/chat';
        $inbox = '/api/v1/my-microstore/chats';

        $this->actingAs($buyer, 'api')->postJson("$chat/messages", ['body' => 'Is this available?'])
            ->assertCreated()->assertJsonPath('data.sender.profile.first_name', 'Ada');
        $conversationId = $this->actingAs($this->creator, 'api')->getJson($inbox)
            ->assertOk()
            ->assertJsonPath('data.items.0.customer.profile.last_name', 'Buyer')
            ->assertJsonPath('data.items.0.owner_unread_count', 1)
            ->json('data.items.0.id');
        $this->getJson("$inbox/$conversationId")->assertOk()->assertJsonPath('data.messages.0.body', 'Is this available?');
        $this->postJson("$inbox/$conversationId/messages", ['body' => 'Yes, it is.'])
            ->assertCreated()->assertJsonPath('data.sender.profile.first_name', 'Sam');
        $this->actingAs($buyer, 'api')->getJson($chat)
            ->assertOk()->assertJsonPath('data.conversation.messages.1.body', 'Yes, it is.');

        config([
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);

        $socketId = '123.456';
        $thread = 'private-store-chat.'.$conversationId;
        $socketAuth = '/api/v1/store-chat/socket/auth';
        $threadRequest = ['socket_id' => $socketId, 'channel_name' => $thread];
        $threadSignature = 'test-key:'.hash_hmac('sha256', "$socketId:$thread", 'test-secret');

        $this->postJson($socketAuth, $threadRequest)
            ->assertOk()->assertJsonPath('data.auth', $threadSignature);
        $this->actingAs($this->creator, 'api')->postJson($socketAuth, $threadRequest)
            ->assertOk()->assertJsonPath('data.auth', $threadSignature);
        $this->actingAs($this->admin, 'api')->postJson($socketAuth, $threadRequest)->assertForbidden();

        $inboxRequest = ['socket_id' => $socketId, 'channel_name' => 'private-store-inbox.'.$this->creator->id];
        $this->actingAs($this->creator, 'api')->postJson($socketAuth, $inboxRequest)->assertOk();
        $this->actingAs($buyer, 'api')->postJson($socketAuth, $inboxRequest)->assertForbidden();
    }

    public function test_public_directory_searches_and_sorts_across_pages(): void
    {
        foreach ([
            ['zulu-studio', 'Zulu Studio', 100],
            ['alpha-studio', 'Alpha Studio', 10],
            ['beta-boutique', 'Beta Boutique', 200],
        ] as [$slug, $name, $views]) {
            Microstore::create([
                'user_id' => User::factory()->create()->id,
                'slug' => $slug,
                'name' => $name,
                'status' => 'active',
                'moderation_status' => 'approved',
                'views_count' => $views,
            ]);
        }

        $this->getJson('/api/v1/microstores?search=STUDIO&sort=name&per_page=1')
            ->assertOk()->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.items.0.slug', 'alpha-studio');
        $this->getJson('/api/v1/microstores?search=studio&sort=popular&per_page=1&page=2')
            ->assertOk()->assertJsonPath('data.items.0.slug', 'alpha-studio');
        $this->getJson('/api/v1/microstores?sort=invalid')->assertUnprocessable();
    }

    public function test_admin_microstore_moderation_and_access_gate(): void
    {
        $microstore = Microstore::create([
            'user_id' => $this->creator->id,
            'name' => 'Flagged Store',
            'slug' => 'flagged-store',
            'status' => 'active',
            'moderation_status' => 'approved',
        ]);

        // Admin lists microstores
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/v1/admin/microstores')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1);

        // Admin suspends microstore
        $modRes = $this->actingAs($this->admin, 'api')
            ->postJson("/api/v1/admin/microstores/{$microstore->id}/moderate", [
                'moderation_status' => 'suspended',
                'moderation_notes' => 'Suspended due to policy violation in product descriptions',
            ]);

        $modRes->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.moderation_status', 'suspended');

        $this->assertDatabaseHas('audit_events', [
            'action' => 'microstore.moderated',
            'reason' => 'suspended',
        ]);

        // Suspended store is no longer accessible publicly
        $this->getJson('/api/v1/microstores/flagged-store')
            ->assertNotFound();

        // Admin re-approves microstore
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/v1/admin/microstores/{$microstore->id}/moderate", [
                'moderation_status' => 'approved',
            ])->assertOk()
            ->assertJsonPath('data.status', 'active');

        // Public access restored
        $this->getJson('/api/v1/microstores/flagged-store')
            ->assertOk()
            ->assertJsonPath('data.name', 'Flagged Store');
    }

    public function test_public_store_hides_inactive_curated_products_after_approval(): void
    {
        $pendingStoreRes = $this->actingAs($this->creator, 'api')
            ->postJson('/api/v1/my-microstore', [
                'name' => 'Celebrity Pending Store',
                'social_handles' => [['platform' => 'TikTok', 'handle' => '@creator']],
                'estimated_followers' => 0,
                'slug' => 'celebrity-pending-store',
            ]);

        $pendingStoreRes->assertCreated()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.moderation_status', 'pending');

        $microstoreId = (int) $pendingStoreRes->json('data.id');

        // Not publicly visible before approval
        $this->getJson('/api/v1/microstores/celebrity-pending-store')->assertNotFound();

        // Admin approves
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/v1/admin/microstores/{$microstoreId}/moderate", [
                'moderation_status' => 'approved',
                'social_review_confirmed' => true,
            ])->assertOk();

        // Add active products, then archive product2
        $this->actingAs($this->creator, 'api')
            ->postJson('/api/v1/my-microstore/products', ['product_id' => $this->product1->id])
            ->assertCreated();
        $this->actingAs($this->creator, 'api')
            ->postJson('/api/v1/my-microstore/products', ['product_id' => $this->product2->id])
            ->assertCreated();

        $this->product1->update(['images' => ['https://example.test/jacket.jpg']]);
        $this->product2->update(['status' => 'draft']);

        // Public show and products only return active product1
        $this->getJson('/api/v1/microstores/celebrity-pending-store')
            ->assertOk()
            ->assertJsonCount(1, 'data.curated_products')
            ->assertJsonPath('data.curated_products.0.product_id', $this->product1->id)
            ->assertJsonPath('data.curated_products.0.product.images.0', 'https://example.test/jacket.jpg');

        $this->getJson('/api/v1/microstores/celebrity-pending-store/products')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.product_id', $this->product1->id);
    }

    public function test_admin_can_create_celebrity_store_and_orders_attribute_and_reverse_revenue(): void
    {
        $buyer = User::factory()->create(['role' => 'user']);

        $createRes = $this->actingAs($this->admin, 'api')
            ->postJson('/api/v1/admin/microstores', [
                'user_id' => $this->creator->id,
                'name' => 'Davido Official Store',
                'slug' => 'davido-official',
                'tagline' => 'Official celebrity picks',
                'is_featured' => true,
                'product_ids' => [$this->product1->id],
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.slug', 'davido-official')
            ->assertJsonPath('data.is_featured', true)
            ->assertJsonCount(1, 'data.curated_products');

        $microstore = Microstore::where('slug', 'davido-official')->firstOrFail();

        $order = Order::create([
            'user_id' => $buyer->id,
            'microstore_id' => $microstore->id,
            'number' => 'LMT-CELEB-001',
            'currency' => 'NGN',
            'subtotal' => 45000,
            'discount_total' => 0,
            'credit_total' => 0,
            'shipping_total' => 2500,
            'grand_total' => 47500,
            'total_amount' => 47500,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'fulfilment_status' => 'unfulfilled',
            'payment_method' => 'card',
            'contact_email' => $buyer->email,
            'delivery_method' => 'standard',
            'shipping_address' => ['city' => 'Lagos'],
        ]);

        $order->items()->create([
            'product_id' => $this->product1->id,
            'product_name' => $this->product1->name,
            'sku' => 'SKU-JKT-01',
            'quantity' => 1,
            'unit_price' => 45000,
            'price_at_purchase' => 45000,
            'line_total' => 45000,
        ]);

        $attribution = app(MicrostoreAttributionService::class);
        $attribution->recordOrder($order);
        // Idempotent second call
        $attribution->recordOrder($order);

        $microstore->refresh();
        $this->assertSame(1, $microstore->orders_count);
        $this->assertSame('45000.00', $microstore->total_revenue);

        // Reversal on cancellation/refund
        $attribution->reverseOrder($order, 'order_fully_refunded');
        $microstore->refresh();
        $this->assertSame(0, $microstore->orders_count);
        $this->assertSame('0.00', $microstore->total_revenue);
    }

    public function test_mixed_checkout_credits_and_reverses_each_store_independently(): void
    {
        $buyer = User::factory()->create();
        $secondOwner = User::factory()->create();
        $first = Microstore::create(['user_id' => $this->creator->id, 'name' => 'First Store', 'slug' => 'first-store', 'status' => 'active', 'moderation_status' => 'approved']);
        $second = Microstore::create(['user_id' => $secondOwner->id, 'name' => 'Second Store', 'slug' => 'second-store', 'type' => 'celebrity', 'status' => 'active', 'moderation_status' => 'approved']);
        $first->curatedProducts()->create(['product_id' => $this->product1->id]);
        $second->curatedProducts()->create(['product_id' => $this->product2->id]);
        $attribution = app(MicrostoreAttributionService::class);
        $ordinary = $this->product2->replicate()->fill(['slug' => 'ordinary-product']);
        $ordinary->save();
        $productIds = [$this->product1->id, $this->product2->id, $ordinary->id];
        $sources = $attribution->resolveForProducts($buyer->id, ['microstore_sources' => [
            ['product_id' => $this->product1->id, 'slug' => $first->slug],
            ['product_id' => $this->product2->id, 'slug' => $second->slug],
        ]], $productIds);
        $this->assertSame([$first->id, $second->id], array_values(array_map(fn ($store) => $store->id, $sources)));

        $order = Order::create([
            'user_id' => $buyer->id, 'microstore_id' => $first->id, 'number' => 'LMT-MIXED-001',
            'currency' => 'NGN', 'subtotal' => 75000, 'discount_total' => 0, 'credit_total' => 0,
            'shipping_total' => 0, 'grand_total' => 75000, 'total_amount' => 75000, 'status' => 'confirmed',
            'payment_status' => 'paid', 'fulfilment_status' => 'unfulfilled', 'payment_method' => 'card',
            'contact_email' => $buyer->email, 'delivery_method' => 'standard', 'shipping_address' => ['city' => 'Lagos'],
        ]);

        foreach ([$this->product1, $this->product2, $ordinary] as $product) {
            $order->items()->create([
                'microstore_id' => ($sources[$product->id] ?? null)?->id,
                'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1,
                'unit_price' => $product->price, 'price_at_purchase' => $product->price, 'line_total' => $product->price,
            ]);
        }
        $attribution->recordOrder($order);
        $attribution->recordOrder($order);
        $this->assertSame('45000.00', $first->fresh()->total_revenue);
        $this->assertSame('15000.00', $second->fresh()->total_revenue);

        $this->actingAs($secondOwner, 'api')->getJson('/api/v1/my-celebrity-store/orders')
            ->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.product_id', $this->product2->id);
        $this->getJson('/api/v1/my-celebrity-store/analytics')
            ->assertOk()->assertJsonCount(1, 'data.top_performing_products')
            ->assertJsonPath('data.top_performing_products.0.product_id', $this->product2->id)
            ->assertJsonCount(1, 'data.series');

        $this->getJson('/api/v1/my-celebrity-store/earnings')->assertOk()->assertJsonPath('data.gross_sales', 15000);
        $return = ReturnRequest::create([
            'number' => 'RET-MIXED-001', 'order_id' => $order->id, 'user_id' => $buyer->id,
            'status' => 'completed', 'resolution' => 'refund', 'currency' => 'NGN',
            'requested_total' => 15000, 'approved_total' => 15000,
        ]);
        $return->items()->create([
            'order_item_id' => $order->items()->where('product_id', $this->product2->id)->value('id'),
            'quantity' => 1, 'approved_quantity' => 1, 'reason' => 'damaged',
            'unit_price' => 15000, 'requested_amount' => 15000, 'approved_amount' => 15000,
        ]);
        $return->refunds()->create([
            'order_id' => $order->id, 'user_id' => $buyer->id, 'reference' => 'REF-MIXED-001',
            'method' => 'wallet', 'status' => 'processed', 'currency' => 'NGN', 'amount' => 15000,
            'amount_minor' => 1500000, 'reason' => 'damaged',
        ]);
        $order->update(['payment_status' => 'partially_refunded', 'status' => 'delivered', 'fulfilment_status' => 'delivered']);
        $order->shipment()->create([
            'status' => 'delivered', 'courier' => 'fixture', 'tracking_number' => 'MIXED-001', 'shipped_at' => now(), 'delivered_at' => now(),
        ]);
        $this->getJson('/api/v1/my-celebrity-store/earnings')->assertOk()->assertJsonPath('data.available_balance', 0);
        $this->getJson('/api/v1/my-celebrity-store/analytics')->assertOk()->assertJsonPath('data.total_revenue', 0)
            ->assertJsonCount(0, 'data.top_performing_products');
        $this->actingAs($this->creator, 'api')->getJson('/api/v1/my-microstore/earnings')
            ->assertOk()->assertJsonPath('data.available_balance', 4500);
        $this->getJson('/api/v1/my-microstore/analytics')->assertOk()->assertJsonPath('data.total_revenue', 45000);

        $payload = ['amount' => 500, 'payout_details' => [
            'bank_name' => 'Test Bank', 'account_number' => '0012345678', 'account_name' => 'Test Owner',
        ]];
        // Owners can no longer self-request withdrawals; payouts are paid manually and recorded by admins.
        $this->postJson('/api/v1/my-microstore/withdrawals', $payload)->assertForbidden();

        $payoutUrl = "/api/v1/admin/microstores/{$first->id}/payouts";
        $this->getJson('/api/v1/admin/microstores/payouts/withdrawals')->assertForbidden();
        $this->actingAs($this->admin, 'api')
            ->postJson($payoutUrl, ['amount' => 5000, 'payout_reference' => 'TOO-HIGH'])
            ->assertUnprocessable();
        $this->postJson($payoutUrl, [
            'amount' => 1500,
            'payout_reference' => 'TRANSFER-001',
            'bank_name' => 'Test Bank',
            'account_number' => '0012345678',
            'account_name' => 'Test Owner',
        ])->assertCreated()
            ->assertJsonPath('data.payout.status', 'paid')
            ->assertJsonPath('data.payout.payout_reference', 'TRANSFER-001')
            ->assertJsonPath('data.available_balance', 3000);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/v1/admin/microstores/payouts/withdrawals?status=paid')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');

        $this->actingAs($this->creator, 'api')->getJson('/api/v1/my-microstore/withdrawals')
            ->assertOk()->assertJsonPath('data.available_balance', 3000);

        $attribution->reverseOrder($order, 'order_fully_refunded');
        $attribution->reverseOrder($order, 'order_fully_refunded');
        $this->assertSame('0.00', $first->fresh()->total_revenue);
        $this->assertSame('0.00', $second->fresh()->total_revenue);
    }

    public function test_store_owner_phone_validation_normalization_admin_visibility_and_public_privacy(): void
    {
        $applicant = User::factory()->create(['role' => 'user']);
        $audience = [
            'social_handles' => [['platform' => 'Instagram', 'handle' => '@phoneowner']],
            'estimated_followers' => 5000,
        ];

        $this->actingAs($applicant, 'api')
            ->postJson('/api/v1/my-microstore', ['name' => 'No Phone Store', ...$audience])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);

        $storeRes = $this->actingAs($applicant, 'api')
            ->postJson('/api/v1/my-microstore', [
                'name' => 'Phone Ready Store',
                'phone' => '+234 (802) 345-6789',
                ...$audience,
            ])
            ->assertCreated()
            ->assertJsonPath('data.owner_phone', '+2348023456789');

        $this->assertSame('+2348023456789', $applicant->fresh('profile')->profile?->phone);

        $this->actingAs($applicant, 'api')
            ->patchJson('/api/v1/my-microstore', ['phone' => '0809 876 5432'])
            ->assertOk()
            ->assertJsonPath('data.owner_phone', '08098765432');

        $storeId = $storeRes->json('data.id');
        $slug = $storeRes->json('data.slug');

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/v1/admin/microstores/{$storeId}/moderate", [
                'moderation_status' => 'approved',
                'social_review_confirmed' => true,
            ])
            ->assertOk();

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/v1/admin/microstores?search=08098765432')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.owner_phone', '08098765432');

        $publicRes = $this->getJson("/api/v1/microstores/{$slug}")->assertOk();
        $this->assertArrayNotHasKey('owner_phone', $publicRes->json('data'));
        $this->assertArrayNotHasKey('profile', $publicRes->json('data.user') ?? []);

        $noProfileUser = User::factory()->create(['role' => 'user']);
        $noProfileUser->profile()->delete();
        $this->actingAs($noProfileUser, 'api')
            ->patchJson('/api/v1/profile', ['phone' => '+234 803-111-2222'])
            ->assertOk()
            ->assertJsonPath('data.phone', '+2348031112222');
    }

    public function test_store_order_does_not_double_credit_owner_affiliate_account(): void
    {
        $affiliate = \App\Models\Affiliate\Affiliate::create([
            'user_id' => $this->creator->id,
            'code' => 'OWNER-AFF-1',
            'status' => 'active',
        ]);
        $store = Microstore::create([
            'user_id' => $this->creator->id,
            'type' => 'microstore',
            'name' => 'No Overlap Store',
            'slug' => 'no-overlap-store',
            'status' => 'active',
            'moderation_status' => 'approved',
        ]);
        $store->curatedProducts()->create(['product_id' => $this->product1->id]);

        $buyer = User::factory()->create(['role' => 'user']);
        $order = Order::create([
            'user_id' => $buyer->id,
            'microstore_id' => $store->id,
            'number' => 'LMT-NO-OVERLAP-1',
            'currency' => 'NGN',
            'subtotal' => 45000,
            'discount_total' => 0,
            'credit_total' => 0,
            'shipping_total' => 0,
            'grand_total' => 45000,
            'total_amount' => 45000,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'fulfilment_status' => 'unfulfilled',
            'payment_method' => 'card',
            'contact_email' => $buyer->email,
            'delivery_method' => 'standard',
            'shipping_address' => ['city' => 'Lagos'],
        ]);
        $order->items()->create([
            'microstore_id' => $store->id,
            'product_id' => $this->product1->id,
            'product_name' => $this->product1->name,
            'quantity' => 1,
            'unit_price' => 45000,
            'price_at_purchase' => 45000,
            'line_total' => 45000,
        ]);

        app(MicrostoreAttributionService::class)->recordOrder($order);

        $this->assertDatabaseHas('store_commissions', [
            'microstore_id' => $store->id,
            'order_id' => $order->id,
        ]);
        $this->assertDatabaseMissing('affiliate_sales', [
            'affiliate_id' => $affiliate->id,
            'order_id' => $order->id,
        ]);
    }
}
