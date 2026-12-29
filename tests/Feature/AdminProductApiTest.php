<?php

namespace Tests\Feature;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Commission\CommissionCategoryRate;
use App\Models\Commission\CommissionChannelConfig;
use App\Models\Commission\ProductCommissionOverride;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductSource;
use App\Models\Product\ProductUpdateQueueItem;
use App\Models\Product\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProductApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-secret-with-at-least-thirty-two-characters']);
        $this->withoutMiddleware(TrackAnalytics::class);
    }

    public function test_admin_lists_and_filters_products_across_catalog_statuses(): void
    {
        $admin = User::factory()->admin()->create();
        $category = $this->category();
        $this->product($category, ['name' => 'Active Phone', 'slug' => 'active-phone', 'status' => 'active']);
        $draft = $this->product($category, ['name' => 'Draft Phone', 'slug' => 'draft-phone', 'status' => 'draft']);
        $this->product($category, ['name' => 'Archived Phone', 'slug' => 'archived-phone', 'status' => 'archived']);
        $deleted = $this->product($category, ['name' => 'Deleted Phone', 'slug' => 'deleted-phone', 'status' => 'draft']);
        $deleted->delete();

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?status=draft&q=Draft')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $draft->id)
            ->assertJsonPath('data.items.0.status', 'draft');

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?trashed=with&per_page=100')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 4);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?trashed=only')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $deleted->id);
    }

    public function test_admin_can_create_edit_delete_view_and_restore_a_product(): void
    {
        $admin = User::factory()->admin()->create();
        $category = $this->category();

        $created = $this->actingAs($admin, 'api')
            ->postJson('/api/v1/admin/products', [
                'category_id' => $category->id,
                'name' => 'Admin Product',
                'sku' => 'ADMIN-001',
                'price' => 25000,
                'stock' => 6,
                'status' => 'draft',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');

        $productId = $created->json('data.id');

        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/products/{$productId}", [
                'name' => 'Published Admin Product',
                'status' => 'active',
                'stock' => 9,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Published Admin Product')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.stock', 9);

        $this->actingAs($admin, 'api')
            ->deleteJson("/api/v1/admin/products/{$productId}")
            ->assertOk()
            ->assertJsonPath('message', 'Product deleted.');

        $this->assertSoftDeleted('products', ['id' => $productId]);

        $this->actingAs($admin, 'api')
            ->getJson("/api/v1/admin/products/{$productId}")
            ->assertOk()
            ->assertJsonPath('data.id', $productId)
            ->assertJsonPath('data.status', 'active');

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/products/{$productId}/restore")
            ->assertOk()
            ->assertJsonPath('message', 'Product restored.');

        $this->assertDatabaseHas('products', ['id' => $productId, 'deleted_at' => null]);
    }

    public function test_non_admin_cannot_access_admin_product_routes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/admin/products')
            ->assertForbidden();
    }

    public function test_product_variants_serialize_only_cast_attribute_map(): void
    {
        $admin = User::factory()->admin()->create();
        $category = $this->category();
        $product = $this->product($category, [
            'name' => 'Variant Tee',
            'slug' => 'variant-tee',
            'price' => 25000,
            'status' => 'active',
        ]);
        $product->variants()->create([
            'sku' => 'TEE-RED-M',
            'attributes' => ['Color' => 'Red', 'Size' => 'Medium'],
            'price' => 27500,
            'stock' => 4,
            'status' => 'active',
        ]);

        $response = $this->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.items.0.variants.0.sku', 'TEE-RED-M')
            ->assertJsonPath('data.items.0.variants.0.attributes', ['Color' => 'Red', 'Size' => 'Medium'])
            ->assertJsonPath('data.items.0.variants.0.selected_options', ['Color' => 'Red', 'Size' => 'Medium'])
            ->assertJsonPath('data.items.0.variants.0.label', 'Color / Size')
            ->assertJsonPath('data.items.0.variants.0.value', 'Red / Medium')
            ->assertJsonPath('data.items.0.variants.0.price', '27500.00');

        $variantAttributes = $response->json('data.items.0.variants.0.attributes');
        $this->assertArrayNotHasKey('product_id', $variantAttributes);
        $this->assertArrayNotHasKey('sku', $variantAttributes);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products')
            ->assertOk()
            ->assertJsonPath('data.items.0.variants.0.attributes', ['Color' => 'Red', 'Size' => 'Medium']);
    }

    public function test_admin_can_rename_a_variant_without_replacing_its_id(): void
    {
        $admin = User::factory()->admin()->create();
        $category = $this->category();
        $product = $this->product($category);
        $otherProduct = $this->product($category);
        $attributes = [
            'sku' => 'ORIGINAL-SKU',
            'attributes' => ['Size' => 'Medium'],
            'price' => 25000,
            'stock' => 4,
        ];
        $variant = $product->variants()->create($attributes);
        $foreignVariant = $otherProduct->variants()->create(array_replace($attributes, ['sku' => 'FOREIGN-SKU']));

        $payload = fn (int $id): array => ['variants' => [array_replace($attributes, ['id' => $id, 'sku' => 'RENAMED-SKU'])]];

        $this->actingAs($admin, 'api')->patchJson("/api/v1/admin/products/{$product->id}", $payload($foreignVariant->id))
            ->assertUnprocessable()->assertJsonValidationErrors('variants.0.id');

        $this->actingAs($admin, 'api')->patchJson("/api/v1/admin/products/{$product->id}", $payload($variant->id))
            ->assertOk()
            ->assertJsonPath('data.variants.0.id', $variant->id)
            ->assertJsonPath('data.variants.0.sku', 'RENAMED-SKU');

        $this->assertDatabaseHas('product_variants', ['id' => $variant->id, 'sku' => 'RENAMED-SKU']);
        $this->assertSame(1, $product->variants()->count());
    }

    public function test_admin_can_bulk_update_product_statuses_across_draft_active_and_archived(): void
    {
        $admin = User::factory()->admin()->create();
        $category = $this->category();
        $draft = $this->product($category, ['name' => 'Draft Item', 'slug' => 'draft-item', 'status' => 'draft']);
        $archived = $this->product($category, ['name' => 'Archived Item', 'slug' => 'archived-item', 'status' => 'archived']);
        $active = $this->product($category, ['name' => 'Already Active', 'slug' => 'already-active', 'status' => 'active']);

        $this->actingAs($admin, 'api')
            ->patchJson('/api/v1/admin/products/bulk-status', [
                'product_ids' => [$draft->id, $archived->id, $active->id],
                'status' => 'active',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.updated_count', 2)
            ->assertJsonPath('data.unchanged_count', 1)
            ->assertJsonPath('data.failed_count', 0);

        $this->assertSame('active', $draft->fresh()->status);
        $this->assertSame('active', $archived->fresh()->status);
        $this->assertContains($admin->id, $draft->fresh()->updated_by ?? []);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'product.bulk_status_updated',
            'actor_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'api')
            ->patchJson('/api/v1/admin/products/bulk-status', [
                'product_ids' => [$draft->id, $active->id],
                'status' => 'archived',
            ])
            ->assertOk()
            ->assertJsonPath('data.updated_count', 2)
            ->assertJsonPath('data.failed_count', 0);

        $this->assertSame('archived', $draft->fresh()->status);
        $this->assertSame('archived', $active->fresh()->status);

        $this->actingAs($admin, 'api')
            ->patchJson('/api/v1/admin/products/bulk-status', [
                'product_ids' => [$draft->id],
                'status' => 'draft',
            ])
            ->assertOk()
            ->assertJsonPath('data.updated_count', 1);

        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_bulk_status_activation_blocks_unapproved_sourced_products_without_blocking_valid_ones(): void
    {
        $admin = User::factory()->admin()->create();
        $category = $this->category();
        $regular = $this->product($category, ['name' => 'Regular Draft', 'slug' => 'regular-draft', 'status' => 'draft']);
        $sourced = $this->product($category, ['name' => 'Sourced Draft', 'slug' => 'sourced-draft', 'status' => 'draft']);
        $sourced->sources()->create([
            'supplier' => 'amazon',
            'external_product_id' => 'B0UNAPPROVED',
            'source_snapshot' => [],
            'pricing_status' => 'pending_approval',
        ]);

        $response = $this->actingAs($admin, 'api')
            ->patchJson('/api/v1/admin/products/bulk-status', [
                'product_ids' => [$regular->id, $sourced->id],
                'status' => 'active',
            ])
            ->assertOk()
            ->assertJsonPath('data.updated_count', 1)
            ->assertJsonPath('data.failed_count', 1)
            ->assertJsonPath('data.failed.0.id', $sourced->id);

        $this->assertStringContainsString(
            'Approve the latest complete supplier price',
            (string) $response->json('data.failed.0.reason')
        );
        $this->assertSame('active', $regular->fresh()->status);
        $this->assertSame('draft', $sourced->fresh()->status);
    }

    public function test_bulk_status_validates_payload_and_forbids_non_admin(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $category = $this->category();
        $product = $this->product($category, ['status' => 'draft']);

        $this->actingAs($admin, 'api')
            ->patchJson('/api/v1/admin/products/bulk-status', [
                'product_ids' => [$product->id],
                'status' => 'invalid_status',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->actingAs($user, 'api')
            ->patchJson('/api/v1/admin/products/bulk-status', [
                'product_ids' => [$product->id],
                'status' => 'active',
            ])
            ->assertForbidden();
    }

    public function test_admin_products_pagination_respects_per_page_page_and_returns_total_pages(): void
    {
        $admin = User::factory()->admin()->create();
        $category = $this->category();
        $timestamp = now()->startOfSecond();

        for ($i = 1; $i <= 25; $i++) {
            $product = $this->product($category, [
                'name' => sprintf('Product %02d', $i),
                'slug' => sprintf('product-%02d', $i),
            ]);
            Product::query()->whereKey($product->id)->update([
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        }

        $page1 = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?per_page=10&page=1')
            ->assertOk()
            ->assertJsonCount(10, 'data.items')
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.per_page', 10)
            ->assertJsonPath('data.pagination.total', 25)
            ->assertJsonPath('data.pagination.last_page', 3)
            ->assertJsonPath('data.pagination.total_pages', 3);

        $page2 = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?per_page=10&page=2')
            ->assertOk()
            ->assertJsonCount(10, 'data.items')
            ->assertJsonPath('data.pagination.current_page', 2);

        $page1Ids = collect($page1->json('data.items'))->pluck('id')->all();
        $page2Ids = collect($page2->json('data.items'))->pluck('id')->all();
        $this->assertSame([], array_values(array_intersect($page1Ids, $page2Ids)));

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?per_page=20&page=1')
            ->assertOk()
            ->assertJsonCount(20, 'data.items')
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.total_pages', 2);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?per_page=20&page=2')
            ->assertOk()
            ->assertJsonCount(5, 'data.items')
            ->assertJsonPath('data.pagination.current_page', 2);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page');
    }

    public function test_admin_product_endpoints_include_creator_while_public_storefront_hides_it(): void
    {
        $admin = User::factory()->admin()->create();
        $staff = User::factory()->create([
            'username' => 'nasiru_staff',
            'email' => 'nasiru.staff@example.com',
            'role' => 'staff',
        ]);
        $staff->profile()->create([
            'first_name' => 'Nasiru',
            'last_name' => 'Test',
        ]);
        $customer = User::factory()->create(['role' => 'user']);
        $category = $this->category();
        $product = $this->product($category, [
            'name' => 'Staff Uploaded Item',
            'slug' => 'staff-uploaded-item',
            'status' => 'active',
            'created_by' => $staff->id,
        ]);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products')
            ->assertOk()
            ->assertJsonPath('data.items.0.created_by', $staff->id)
            ->assertJsonPath('data.items.0.creator.id', $staff->id)
            ->assertJsonPath('data.items.0.creator.username', 'nasiru_staff')
            ->assertJsonPath('data.items.0.creator.name', 'Nasiru Test')
            ->assertJsonPath('data.items.0.creator.email', 'nasiru.staff@example.com')
            ->assertJsonPath('data.items.0.creator.role', 'staff');

        $this->actingAs($admin, 'api')
            ->getJson("/api/v1/admin/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.created_by', $staff->id)
            ->assertJsonPath('data.creator.username', 'nasiru_staff')
            ->assertJsonPath('data.creator.name', 'Nasiru Test');

        $publicList = $this->getJson('/api/v1/products')->assertOk()->json('data.items.0');
        $this->assertArrayNotHasKey('creator', $publicList);
        $this->assertArrayNotHasKey('created_by', $publicList);
        $this->assertArrayNotHasKey('updated_by', $publicList);

        $publicShow = $this->getJson("/api/v1/products/{$product->id}")->assertOk()->json('data');
        $this->assertArrayNotHasKey('creator', $publicShow);
        $this->assertArrayNotHasKey('created_by', $publicShow);
        $this->assertArrayNotHasKey('updated_by', $publicShow);

        $customerShow = $this->actingAs($customer, 'api')
            ->getJson("/api/v1/products/{$product->id}")
            ->assertOk()
            ->json('data');
        $this->assertArrayNotHasKey('creator', $customerShow);
        $this->assertArrayNotHasKey('created_by', $customerShow);
        $this->assertArrayNotHasKey('updated_by', $customerShow);
    }

    public function test_admin_filters_products_by_price_discount_and_commission_ranges(): void
    {
        $admin = User::factory()->admin()->create();
        $phones = $this->category();
        $fashion = Category::query()->create([
            'name' => 'Fashion',
            'slug' => 'fashion',
            'active' => true,
        ]);

        // Set global affiliate rate = 5%, fashion category affiliate rate = 8%, microstore global = 10%
        CommissionChannelConfig::query()->updateOrCreate(
            ['channel' => CommissionChannelConfig::CHANNEL_AFFILIATE],
            ['global_rate_basis_points' => 500, 'is_active' => true],
        );
        CommissionChannelConfig::query()->updateOrCreate(
            ['channel' => CommissionChannelConfig::CHANNEL_MICROSTORE],
            ['global_rate_basis_points' => 1000, 'is_active' => true],
        );
        CommissionCategoryRate::query()->create([
            'channel' => CommissionChannelConfig::CHANNEL_AFFILIATE,
            'category_id' => $fashion->id,
            'rate_basis_points' => 800,
        ]);

        // ₦10,000, no discount (0%), affiliate 5% (global)
        $budget = $this->product($phones, [
            'name' => 'Budget Cable',
            'slug' => 'budget-cable',
            'price' => 10000,
        ]);

        // ₦40,000 (was ₦50,000 => 20% active discount), affiliate 8% (category)
        $discounted = $this->product($fashion, [
            'name' => 'Discounted Jacket',
            'slug' => 'discounted-jacket',
            'price' => 40000,
            'compare_at_price' => 50000,
            'discount_starts_at' => now()->subDay(),
            'discount_ends_at' => now()->addDay(),
        ]);

        // ₦120,000 (expired discount from ₦150,000 => effective price ₦150,000, active discount 0%), affiliate override 12%
        $flagship = $this->product($phones, [
            'name' => 'Flagship Phone',
            'slug' => 'flagship-phone',
            'price' => 120000,
            'compare_at_price' => 150000,
            'discount_starts_at' => now()->subDays(5),
            'discount_ends_at' => now()->subDay(),
        ]);
        ProductCommissionOverride::query()->create([
            'product_id' => $flagship->id,
            'channel' => CommissionChannelConfig::CHANNEL_AFFILIATE,
            'rate_basis_points' => 1200,
            'apply_volume_tiers' => false,
        ]);

        // Price range (uses effective price: ₦10k, ₦40k, ₦150k)
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?min_price=20000&max_price=100000')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $discounted->id);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?min_price=140000')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $flagship->id);

        // Discount range (active discounts only: 0%, 20%, 0%)
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?min_discount=15&max_discount=30')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $discounted->id);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?min_discount=0&max_discount=0')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);

        // Commission range (affiliate: 5%, 8%, 12%)
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?commission_channel=affiliate&min_commission=7&max_commission=10')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $discounted->id);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?commission_channel=affiliate&min_commission=11')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $flagship->id);

        // MicroStore channel (all inherit 10% global)
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?commission_channel=microstore&min_commission=9.5&max_commission=10.5')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 3);

        $this->assertNotNull($budget->id);
    }

    public function test_admin_filters_products_by_sourcing_profit_sync_flags_creator_date_and_brand(): void
    {
        $admin = User::factory()->admin()->create(['username' => 'admin_creator']);
        $staff = User::factory()->create(['username' => 'staff_creator', 'role' => 'staff']);
        $category = $this->category();

        // 1. Sourced Amazon product, approved pricing, cost ₦60,000, price ₦100,000 => profit ₦40,000 (40% margin), queued, has variant & override & image
        $sourced = $this->product($category, [
            'name' => 'Sony Headphones',
            'slug' => 'sony-headphones',
            'brand' => 'Sony',
            'price' => 100000,
            'is_featured' => true,
            'is_bestseller' => false,
            'images' => ['https://cdn.example.com/sony.jpg'],
            'created_by' => $admin->id,
        ]);
        $sourcedSource = ProductSource::query()->create([
            'product_id' => $sourced->id,
            'supplier' => 'amazon',
            'external_product_id' => 'AMZ-SONY-1',
            'pricing_status' => 'approved',
            'cost_breakdown' => [
                'supplier_cost_ngn' => 45000,
                'air_cargo_ngn' => 10000,
                'sales_tax_ngn' => 5000,
            ],
            'source_snapshot' => ['title' => 'Sony'],
            'last_synced_at' => now()->subDays(10),
        ]);
        ProductUpdateQueueItem::query()->create([
            'product_id' => $sourced->id,
            'product_source_id' => $sourcedSource->id,
            'requested_by' => $admin->id,
            'status' => ProductUpdateQueueItem::STATUS_PENDING,
            'requested_at' => now(),
        ]);
        ProductVariant::query()->create([
            'product_id' => $sourced->id,
            'sku' => 'SONY-BLK',
            'attributes' => ['Color' => 'Black'],
            'price' => 100000,
            'stock' => 5,
            'status' => 'active',
        ]);
        ProductCommissionOverride::query()->create([
            'product_id' => $sourced->id,
            'channel' => CommissionChannelConfig::CHANNEL_AFFILIATE,
            'rate_basis_points' => 900,
            'apply_volume_tiers' => false,
        ]);

        // 2. Sourced eBay product, blocked pricing, cost ₦55,000, price ₦50,000 => profit -₦5,000 (-10% margin), failed update, missing images, older date
        $losing = $this->product($category, [
            'name' => 'Apple Charger',
            'slug' => 'apple-charger',
            'brand' => 'Apple',
            'price' => 50000,
            'compare_at_price' => 60000,
            'discount_starts_at' => now()->subDay(),
            'discount_ends_at' => now()->addDay(),
            'is_featured' => false,
            'is_bestseller' => true,
            'images' => [],
            'created_by' => $staff->id,
        ]);
        $losing->forceFill(['created_at' => now()->subDays(20)])->save();
        $losingSource = ProductSource::query()->create([
            'product_id' => $losing->id,
            'supplier' => 'ebay',
            'external_product_id' => 'EBAY-APP-1',
            'pricing_status' => 'blocked',
            'cost_breakdown' => ['landed_cost_ngn' => 55000],
            'source_snapshot' => ['title' => 'Apple'],
            'last_synced_at' => null,
        ]);
        ProductUpdateQueueItem::query()->create([
            'product_id' => $losing->id,
            'product_source_id' => $losingSource->id,
            'requested_by' => $staff->id,
            'status' => ProductUpdateQueueItem::STATUS_FAILED,
            'requested_at' => now()->subHour(),
        ]);

        // 3. Manual unsourced product
        $manual = $this->product($category, [
            'name' => 'Local Tee',
            'slug' => 'local-tee',
            'brand' => 'Limitra',
            'price' => 15000,
            'images' => null,
            'created_by' => $staff->id,
        ]);

        // Filter options endpoint
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products/filter-options')
            ->assertOk()
            ->assertJsonCount(2, 'data.creators')
            ->assertJsonPath('data.brands', ['Apple', 'Limitra', 'Sony']);

        // Supplier / manual
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?source=manual')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $manual->id);

        // Brand (case-insensitive substring)
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?brand=son')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $sourced->id);

        // Pricing status
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?pricing_status=blocked')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $losing->id);

        // Profit & Margin (including negative profit!)
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?max_profit=0')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $losing->id);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?min_margin=35&max_margin=45')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $sourced->id);

        // Sync / queue statuses
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?sync_status=queued')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $sourced->id);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?sync_status=failed')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $losing->id);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?sync_status=stale_7d')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?sync_status=never_synced')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $losing->id);

        // Quick flags
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?on_sale=1&is_bestseller=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $losing->id);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?has_commission_override=1&has_variants=1&is_featured=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $sourced->id);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?missing_images=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);

        // Creator & date added
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?created_by='.$staff->id.'&created_to='.now()->subDays(10)->toDateString())
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $losing->id);
    }

    private function category(): Category
    {
        return Category::query()->create([
            'name' => 'Phones',
            'slug' => 'phones',
            'active' => true,
        ]);
    }

    private function product(Category $category, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'category_id' => $category->id,
            'name' => 'Product',
            'slug' => fake()->unique()->slug(),
            'price' => 10000,
            'stock' => 5,
            'low_stock_threshold' => 2,
            'status' => 'active',
        ], $attributes));
    }
}
