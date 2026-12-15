<?php

namespace Tests\Feature;

use App\Http\Middleware\TrackAnalytics;
use App\Jobs\Pricing\DispatchPricingRecalculationRunJob;
use App\Models\Product\Category;
use App\Models\Product\PricingRecalculationRun;
use App\Models\Product\Product;
use App\Models\Product\ProductPriceQuote;
use App\Models\Product\ProductSource;
use App\Models\Product\ProductVariant;
use App\Models\User;
use App\Services\Catalog\CatalogCache;
use App\Services\Sourcing\PricingRecalculationDispatcher;
use App\Services\Sourcing\ProductPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PricingRecalculationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => 'test-secret-with-at-least-thirty-two-characters',
            'services.exchange_rates.base_url' => 'https://rates.test/v6',
            'services.exchange_rates.retries' => 1,
        ]);
        Cache::flush();
        $this->withoutMiddleware(TrackAnalytics::class);

        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);
    }

    public function test_subcategory_markup_change_auto_approves_only_matching_subcategory_products_and_variants(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['profit_markup_basis_points' => 10000]);
        $targetSub = Category::factory()->create([
            'parent_id' => $category->id,
            'profit_markup_basis_points' => 5000,
        ]);
        $otherSub = Category::factory()->create([
            'parent_id' => $category->id,
            'profit_markup_basis_points' => 10000,
        ]);

        [$targetProduct, $targetSource, $targetVariant] = $this->createApprovedProduct(
            $admin,
            $category,
            $targetSub,
            ['sku' => 'SUB-TARGET-1'],
        );
        [$otherProduct, $otherSource, $otherVariant] = $this->createApprovedProduct(
            $admin,
            $category,
            $otherSub,
            ['sku' => 'SUB-OTHER-1'],
        );

        $beforeOtherPrice = $otherProduct->price;
        $beforeOtherVariantPrice = $otherVariant->price;

        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/categories/{$targetSub->id}", [
                'profit_markup_basis_points' => 15000, // 150% -> (100+150)*1600 + 24000 = 424,000.00
            ])
            ->assertOk();

        $this->assertSame('424000.00', $targetProduct->fresh()->price);
        $this->assertSame('424000.00', $targetVariant->fresh()->price);
        $this->assertSame('approved', $targetSource->fresh()->pricing_status);

        $this->assertSame($beforeOtherPrice, $otherProduct->fresh()->price);
        $this->assertSame($beforeOtherVariantPrice, $otherVariant->fresh()->price);

        $run = PricingRecalculationRun::query()->latest('id')->firstOrFail();
        $this->assertSame(PricingRecalculationRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(PricingRecalculationRun::SCOPE_SUBCATEGORY, $run->scope);
        $this->assertSame(1, $run->total_sources);
        $this->assertSame(1, $run->updated_sources);
    }

    public function test_category_markup_change_skips_products_in_subcategories_with_overrides(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['profit_markup_basis_points' => 10000]);
        $inheritingSub = Category::factory()->create([
            'parent_id' => $category->id,
            'profit_markup_basis_points' => null,
        ]);
        $overridingSub = Category::factory()->create([
            'parent_id' => $category->id,
            'profit_markup_basis_points' => 5000,
        ]);

        [$directProduct] = $this->createApprovedProduct($admin, $category, null, ['sku' => 'CAT-DIRECT']);
        [$inheritingProduct] = $this->createApprovedProduct($admin, $category, $inheritingSub, ['sku' => 'CAT-INHERIT']);
        [$overriddenProduct, $overriddenSource] = $this->createApprovedProduct($admin, $category, $overridingSub, ['sku' => 'CAT-OVERRIDE']);

        $beforeOverriddenPrice = $overriddenProduct->price;
        $beforeOverriddenQuoteId = $overriddenSource->current_price_quote_id;

        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/categories/{$category->id}", [
                'profit_markup_basis_points' => 15000, // 424,000.00
            ])
            ->assertOk();

        $this->assertSame('424000.00', $directProduct->fresh()->price);
        $this->assertSame('424000.00', $inheritingProduct->fresh()->price);
        $this->assertSame($beforeOverriddenPrice, $overriddenProduct->fresh()->price);
        $this->assertSame($beforeOverriddenQuoteId, $overriddenSource->fresh()->current_price_quote_id);
    }

    public function test_clearing_subcategory_and_category_overrides_falls_back_to_parent_then_global(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['profit_markup_basis_points' => 10000]); // 344,000
        $subcategory = Category::factory()->create([
            'parent_id' => $category->id,
            'profit_markup_basis_points' => 5000, // 264,000
        ]);

        [$product] = $this->createApprovedProduct($admin, $category, $subcategory, ['sku' => 'CLEAR-FALLBACK']);
        $this->assertSame('264000.00', $product->price);

        // Clear subcategory override -> inherits category 100% (344,000)
        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/categories/{$subcategory->id}", [
                'profit_markup_basis_points' => null,
            ])
            ->assertOk();

        $this->assertSame('344000.00', $product->fresh()->price);

        // Clear category override -> inherits global 200% (504,000)
        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/categories/{$category->id}", [
                'profit_markup_basis_points' => null,
            ])
            ->assertOk();

        $this->assertSame('504000.00', $product->fresh()->price);
    }

    public function test_global_profit_markup_change_only_recalculates_products_inheriting_global_markup(): void
    {
        $admin = User::factory()->admin()->create();
        $inheritingCat = Category::factory()->create(['profit_markup_basis_points' => null]);
        $overrideCat = Category::factory()->create(['profit_markup_basis_points' => 5000]);

        [$globalProduct] = $this->createApprovedProduct($admin, $inheritingCat, null, ['sku' => 'GLOBAL-1']);
        [$overrideProduct, $overrideSource] = $this->createApprovedProduct($admin, $overrideCat, null, ['sku' => 'CAT-SKIP']);

        $beforeOverridePrice = $overrideProduct->price;
        $beforeOverrideQuoteId = $overrideSource->current_price_quote_id;

        $this->actingAs($admin, 'api')
            ->patchJson('/api/v1/admin/settings', [
                'settings' => [
                    ['key' => 'pricing.profit_markup_basis_points', 'value' => 10000], // 344,000
                ],
            ])
            ->assertOk();

        $this->assertSame('344000.00', $globalProduct->fresh()->price);
        $this->assertSame($beforeOverridePrice, $overrideProduct->fresh()->price);
        $this->assertSame($beforeOverrideQuoteId, $overrideSource->fresh()->current_price_quote_id);

        $run = PricingRecalculationRun::query()->latest('id')->firstOrFail();
        $this->assertSame(PricingRecalculationRun::SCOPE_GLOBAL_MARKUP, $run->scope);
        $this->assertSame(1, $run->total_sources);
    }

    public function test_non_markup_price_rule_change_recalculates_all_sourced_products(): void
    {
        $admin = User::factory()->admin()->create();
        $overrideCat = Category::factory()->create(['profit_markup_basis_points' => 5000]);
        $globalCat = Category::factory()->create(['profit_markup_basis_points' => null]);

        [$catProduct] = $this->createApprovedProduct($admin, $overrideCat, null, ['sku' => 'CARGO-CAT']);
        [$globalProduct] = $this->createApprovedProduct($admin, $globalCat, null, ['sku' => 'CARGO-GLOBAL']);

        // Increase air cargo from $5/lb (500 cents) to $10/lb (1000 cents): +$5 * 1600 = +8,000 NGN
        $this->actingAs($admin, 'api')
            ->patchJson('/api/v1/admin/settings', [
                'settings' => [
                    ['key' => 'pricing.air_cargo_usd_cents_per_lb', 'value' => 1000],
                ],
            ])
            ->assertOk();

        $this->assertSame('272000.00', $catProduct->fresh()->price);
        $this->assertSame('512000.00', $globalProduct->fresh()->price);

        $run = PricingRecalculationRun::query()->latest('id')->firstOrFail();
        $this->assertSame(PricingRecalculationRun::SCOPE_ALL, $run->scope);
        $this->assertSame(2, $run->updated_sources);
    }

    public function test_non_price_rules_and_unchanged_category_markups_do_not_queue_recalculation(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['profit_markup_basis_points' => 10000]);

        $this->actingAs($admin, 'api')
            ->patchJson('/api/v1/admin/settings', [
                'settings' => [
                    ['key' => 'pricing.max_weight_ounces', 'value' => 160],
                    ['key' => 'returns.window_days', 'value' => 21],
                ],
            ])
            ->assertOk();

        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/categories/{$category->id}", [
                'name' => 'Renamed Category',
            ])
            ->assertOk();

        $this->assertDatabaseCount('pricing_recalculation_runs', 0);
    }

    public function test_active_and_scheduled_discounts_are_preserved_proportionally_when_above_landed_cost(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['profit_markup_basis_points' => 10000]); // 344,000 regular, 184,000 landed cost

        [$product, $source, $variant] = $this->createApprovedProduct($admin, $category, null, ['sku' => 'DISC-PRESERVE']);

        // Apply 25% active discount: 344,000 * 0.75 = 258,000 (> 184,000 landed cost)
        $startsAt = now()->addHour();
        $endsAt = now()->addDays(7);
        $product->update([
            'price' => '258000.00',
            'compare_at_price' => '344000.00',
            'discount_starts_at' => $startsAt,
            'discount_ends_at' => $endsAt,
        ]);
        $variant->update([
            'price' => '258000.00',
            'compare_at_price' => '344000.00',
        ]);

        // Raise category markup to 150% -> new regular = 424,000.00, 25% off = 318,000.00 (> 184,000)
        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/categories/{$category->id}", [
                'profit_markup_basis_points' => 15000,
            ])
            ->assertOk();

        $freshProduct = $product->fresh();
        $freshVariant = $variant->fresh();

        $this->assertSame('318000.00', $freshProduct->price);
        $this->assertSame('424000.00', $freshProduct->compare_at_price);
        $this->assertSame($startsAt->toIso8601String(), $freshProduct->discount_starts_at?->toIso8601String());
        $this->assertSame($endsAt->toIso8601String(), $freshProduct->discount_ends_at?->toIso8601String());
        $this->assertSame('318000.00', $freshVariant->price);
        $this->assertSame('424000.00', $freshVariant->compare_at_price);

        $run = PricingRecalculationRun::query()->latest('id')->firstOrFail();
        $this->assertSame(1, $run->discounts_preserved);
        $this->assertSame(0, $run->discounts_cleared);
    }

    public function test_discount_is_cleared_when_new_discounted_price_breaches_landed_cost_floor(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['profit_markup_basis_points' => 15000]); // 424,000 regular, 184,000 landed cost

        [$product, $source, $variant] = $this->createApprovedProduct($admin, $category, null, ['sku' => 'DISC-CLEAR']);

        // 50% discount on 424,000 = 212,000 (> 184,000 landed cost)
        $product->update([
            'price' => '212000.00',
            'compare_at_price' => '424000.00',
            'discount_starts_at' => now()->subDay(),
            'discount_ends_at' => now()->addDays(3),
        ]);
        $variant->update([
            'price' => '212000.00',
            'compare_at_price' => '424000.00',
        ]);

        // Lower markup to 50% -> new regular = 264,000, 50% off = 132,000 (<= 184,000 landed cost -> breach)
        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/categories/{$category->id}", [
                'profit_markup_basis_points' => 5000,
            ])
            ->assertOk();

        $freshProduct = $product->fresh();
        $freshVariant = $variant->fresh();

        $this->assertSame('264000.00', $freshProduct->price);
        $this->assertNull($freshProduct->compare_at_price);
        $this->assertNull($freshProduct->discount_starts_at);
        $this->assertNull($freshProduct->discount_ends_at);
        $this->assertSame('264000.00', $freshVariant->price);
        $this->assertNull($freshVariant->compare_at_price);

        $run = PricingRecalculationRun::query()->latest('id')->firstOrFail();
        $this->assertSame(0, $run->discounts_preserved);
        $this->assertSame(1, $run->discounts_cleared);
    }

    public function test_unapproved_active_draft_manual_and_trashed_products_follow_approval_rules(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['profit_markup_basis_points' => 5000]); // 264,000

        // Unapproved active product -> keeps old price, updates quote to pending_approval
        $unapprovedActive = Product::factory()->create([
            'category_id' => $category->id,
            'price' => 300000,
            'status' => 'active',
        ]);
        $unapprovedSource = ProductSource::factory()->create([
            'product_id' => $unapprovedActive->id,
            'pricing_status' => 'pending_approval',
        ]);

        // Unapproved draft product -> updates draft price, stays pending_approval
        $draft = Product::factory()->create([
            'category_id' => $category->id,
            'price' => 200000,
            'status' => 'draft',
        ]);
        $draftSource = ProductSource::factory()->create([
            'product_id' => $draft->id,
            'pricing_status' => 'pending_approval',
        ]);

        // Manual product (no source) -> untouched
        $manual = Product::factory()->create([
            'category_id' => $category->id,
            'price' => 55000,
            'status' => 'active',
        ]);

        // Soft-deleted sourced product -> untouched
        $trashed = Product::factory()->create([
            'category_id' => $category->id,
            'price' => 111000,
            'status' => 'active',
        ]);
        ProductSource::factory()->create(['product_id' => $trashed->id, 'pricing_status' => 'approved']);
        $trashed->delete();

        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/categories/{$category->id}", [
                'profit_markup_basis_points' => 10000, // 344,000
            ])
            ->assertOk();

        $this->assertSame('300000.00', $unapprovedActive->fresh()->price);
        $this->assertSame('pending_approval', $unapprovedSource->fresh()->pricing_status);
        $this->assertSame('344000.00', $unapprovedSource->fresh()->final_price_ngn);

        $this->assertSame('344000.00', $draft->fresh()->price);
        $this->assertSame('pending_approval', $draftSource->fresh()->pricing_status);

        $this->assertSame('55000.00', $manual->fresh()->price);
        $this->assertSame('111000.00', $trashed->fresh()->price);
    }

    public function test_combined_pricing_save_endpoint_invalidates_catalog_cache_once_and_exposes_latest_status(): void
    {
        $admin = User::factory()->admin()->create();
        $globalCat = Category::factory()->create(['profit_markup_basis_points' => null]);
        $overrideCat = Category::factory()->create(['profit_markup_basis_points' => 5000]);

        [$globalProduct] = $this->createApprovedProduct($admin, $globalCat, null, ['sku' => 'COMBO-GLOBAL']);
        [$overrideProduct] = $this->createApprovedProduct($admin, $overrideCat, null, ['sku' => 'COMBO-CAT']);

        $cache = app(CatalogCache::class);
        $initialProductsVersion = $cache->productsVersion();

        $response = $this->actingAs($admin, 'api')
            ->postJson('/api/v1/admin/pricing/save', [
                'settings' => [
                    ['key' => 'pricing.profit_markup_basis_points', 'value' => 10000], // 344,000
                ],
                'category_markups' => [
                    ['id' => $overrideCat->id, 'profit_markup_basis_points' => 15000], // 424,000
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.changed_settings_count', 1)
            ->assertJsonPath('data.changed_categories_count', 1)
            ->assertJsonPath('data.recalculation.scope', 'mixed');

        $runId = $response->json('data.recalculation.id');

        $this->assertSame('344000.00', $globalProduct->fresh()->price);
        $this->assertSame('424000.00', $overrideProduct->fresh()->price);
        $this->assertNotSame($initialProductsVersion, $cache->productsVersion());

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/pricing/recalculations/latest')
            ->assertOk()
            ->assertJsonPath('data.id', $runId)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.total_sources', 2)
            ->assertJsonPath('data.updated_sources', 2)
            ->assertJsonPath('data.progress_percent', 100);

        $this->actingAs($admin, 'api')
            ->getJson("/api/v1/admin/pricing/recalculations/{$runId}")
            ->assertOk()
            ->assertJsonPath('data.id', $runId);
    }

    public function test_rapid_markup_changes_coalesce_queued_runs_and_hide_superseded_runs_from_latest(): void
    {
        Queue::fake();

        $admin = User::factory()->admin()->create();
        $catA = Category::factory()->create(['profit_markup_basis_points' => 5000]);
        $catB = Category::factory()->create(['profit_markup_basis_points' => 5000]);
        $dispatcher = app(PricingRecalculationDispatcher::class);

        $firstRun = $dispatcher->enqueueForChanges([], [$catA->id], [], $admin);
        $secondRun = $dispatcher->enqueueForChanges([], [$catB->id], [], $admin);

        $this->assertNotNull($firstRun);
        $this->assertNotNull($secondRun);
        $this->assertSame(PricingRecalculationRun::STATUS_SUPERSEDED, $firstRun->fresh()->status);
        $this->assertSame($secondRun->id, $firstRun->fresh()->superseded_by_id);

        $this->assertSame(PricingRecalculationRun::SCOPE_MIXED, $secondRun->scope);
        $this->assertEqualsCanonicalizing([$catA->id, $catB->id], $secondRun->scope_payload['category_ids']);
        Queue::assertPushedOn('pricing', DispatchPricingRecalculationRunJob::class);

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/pricing/recalculations/latest')
            ->assertOk()
            ->assertJsonPath('data.id', $secondRun->id);
    }

    public function test_batch_recalculation_skips_source_when_rules_and_rates_are_unchanged(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['profit_markup_basis_points' => 10000]);
        [, $source] = $this->createApprovedProduct($admin, $category, null, ['sku' => 'IDEMPOTENT-1']);

        $initialQuotesCount = ProductPriceQuote::query()->where('product_source_id', $source->id)->count();

        $pricing = app(ProductPricingService::class);
        $context = $pricing->buildBatchContext(['USD']);
        $freshSource = ProductSource::query()
            ->with(['product.variants', 'currentPriceQuote', 'approvedPriceQuote'])
            ->findOrFail($source->id);

        $result = $pricing->recalculateForBatch($freshSource, $context, $admin, true, true);

        $this->assertSame('skipped', $result['outcome']);
        $this->assertSame(
            $initialQuotesCount,
            ProductPriceQuote::query()->where('product_source_id', $source->id)->count(),
        );
    }

    /**
     * @param  array<string, mixed>  $productAttributes
     * @return array{0: Product, 1: ProductSource, 2: ProductVariant}
     */
    private function createApprovedProduct(
        User $admin,
        Category $category,
        ?Category $subcategory = null,
        array $productAttributes = [],
    ): array {
        $sku = $productAttributes['sku'] ?? 'SKU-'.fake()->unique()->numberBetween(1000, 99999);
        $product = Product::factory()->create(array_merge([
            'category_id' => $category->id,
            'subcategory_id' => $subcategory?->id,
            'price' => 0,
            'status' => 'active',
        ], $productAttributes));

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $sku.'-VAR',
            'attributes' => ['Size' => 'Standard'],
            'price' => 0,
            'stock' => 10,
            'status' => 'active',
        ]);

        $source = ProductSource::factory()->create([
            'product_id' => $product->id,
            'supplier_price' => 100,
            'supplier_currency' => 'USD',
            'weight_lb' => 1.0,
            'delivery_days_min' => 2,
            'delivery_days_max' => 5,
        ]);

        $pricing = app(ProductPricingService::class);
        $recalculated = $pricing->recalculate($source, [], $admin);
        $approvedSource = $pricing->approve($recalculated, $admin, $recalculated->current_price_quote_id);

        return [$product->fresh(), $approvedSource->fresh(), $variant->fresh()];
    }
}
