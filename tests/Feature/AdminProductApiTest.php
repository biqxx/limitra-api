<?php

namespace Tests\Feature;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Product\Category;
use App\Models\Product\Product;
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
