<?php

namespace Tests\Feature;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductSource;
use App\Models\Product\ProductVariant;
use App\Models\User;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Sourcing\ProductPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProductPricingApiTest extends TestCase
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
    }

    public function test_incomplete_supplier_price_cannot_be_published_or_manually_changed(): void
    {
        $admin = User::factory()->admin()->create();
        $product = Product::factory()->create(['price' => 0]);
        ProductSource::factory()->create([
            'product_id' => $product->id,
            'supplier_price' => null,
            'weight_lb' => null,
            'delivery_days_max' => null,
        ]);

        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/products/{$product->id}", ['status' => 'active'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/products/{$product->id}", ['price' => 100000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('price');
    }

    public function test_admin_can_calculate_approve_and_publish_a_supplier_price(): void
    {
        $admin = User::factory()->admin()->create();
        $product = Product::factory()->create(['price' => 0]);
        $source = ProductSource::factory()->create([
            'product_id' => $product->id,
            'supplier_price' => null,
            'weight_lb' => null,
            'delivery_days_max' => null,
        ]);
        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        $recalculated = $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/sourcing/imports/{$source->id}/pricing/recalculate", [
                'supplier_price' => 100,
                'supplier_currency' => 'USD',
                'weight_lb' => 1.2,
                'delivery_days_min' => 2,
                'delivery_days_max' => 5,
            ])
            ->assertOk()
            ->assertJsonPath('data.pricing_status', 'pending_approval')
            ->assertJsonPath('data.current_price_quote.cost_breakdown.profit_supplier_currency', 200)
            ->assertJsonPath('data.current_price_quote.cost_breakdown.marked_up_supplier_price', 300)
            ->assertJsonPath('data.current_price_quote.cost_breakdown.marked_up_supplier_price_ngn', 480000)
            ->assertJsonPath('data.current_price_quote.cost_breakdown.profit_ngn', 320000)
            ->assertJsonPath('data.current_price_quote.cost_breakdown.actual_weight_lb', 1.2)
            ->assertJsonPath('data.current_price_quote.cost_breakdown.chargeable_weight_lb', 2)
            ->assertJsonPath('data.current_price_quote.cost_breakdown.usd_effective_rate_ngn', 1600)
            ->assertJsonPath('data.current_price_quote.proposed_price_ngn', '512000.00');

        $quoteId = $recalculated->json('data.current_price_quote.id');

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/sourcing/imports/{$source->id}/pricing/approve", [
                'quote_id' => $quoteId,
            ])
            ->assertOk()
            ->assertJsonPath('data.pricing_status', 'approved')
            ->assertJsonPath('data.final_price_ngn', '512000.00');

        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/products/{$product->id}", ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.price', '512000.00');

        $this->assertDatabaseHas('product_price_quotes', [
            'id' => $quoteId,
            'status' => 'approved',
            'approved_by' => $admin->id,
            'approved_price_ngn' => 512000,
        ]);
    }

    public function test_admin_can_calculate_a_supplier_price_without_weight(): void
    {
        $admin = User::factory()->admin()->create();
        $product = Product::factory()->create(['price' => 0]);
        $source = ProductSource::factory()->create([
            'product_id' => $product->id,
            'supplier_price' => 100,
            'supplier_currency' => 'USD',
            'weight_lb' => null,
            'delivery_days_min' => 2,
            'delivery_days_max' => 5,
        ]);
        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/sourcing/imports/{$source->id}/pricing/recalculate")
            ->assertOk()
            ->assertJsonPath('data.pricing_status', 'pending_approval')
            ->assertJsonPath('data.current_price_quote.proposed_price_ngn', '496000.00')
            ->assertJsonPath('data.current_price_quote.missing_inputs', [])
            ->assertJsonPath('data.current_price_quote.cost_breakdown.weight_missing', true)
            ->assertJsonPath('data.current_price_quote.cost_breakdown.chargeable_weight_lb', 0)
            ->assertJsonPath('data.current_price_quote.cost_breakdown.air_cargo_ngn', 0);
    }

    public function test_blocked_supplier_product_still_receives_a_proposed_price(): void
    {
        $admin = User::factory()->admin()->create();
        $product = Product::factory()->create(['price' => 0]);
        $source = ProductSource::factory()->create([
            'product_id' => $product->id,
            'supplier_price' => 100,
            'supplier_currency' => 'USD',
            'weight_lb' => 1,
            'delivery_days_min' => 20,
            'delivery_days_max' => 33,
        ]);
        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        $recalculated = $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/sourcing/imports/{$source->id}/pricing/recalculate")
            ->assertOk()
            ->assertJsonPath('data.pricing_status', 'blocked')
            ->assertJsonPath('data.current_price_quote.status', 'blocked')
            ->assertJsonPath('data.current_price_quote.blocked_reasons.0', 'delivery_above_limit')
            ->assertJsonPath('data.current_price_quote.proposed_price_ngn', '504000.00');

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'price' => 504000,
            'status' => 'draft',
        ]);

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/sourcing/imports/{$source->id}/pricing/approve", [
                'quote_id' => $recalculated->json('data.current_price_quote.id'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pricing');
    }

    public function test_recalculation_preserves_quote_history_and_flags_a_large_change(): void
    {
        $admin = User::factory()->admin()->create();
        $source = ProductSource::factory()->create();
        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        $first = $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/sourcing/imports/{$source->id}/pricing/recalculate")
            ->assertOk();

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/sourcing/imports/{$source->id}/pricing/approve", [
                'quote_id' => $first->json('data.current_price_quote.id'),
            ])
            ->assertOk();

        $second = $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/sourcing/imports/{$source->id}/pricing/recalculate", [
                'supplier_price' => 150,
            ])
            ->assertOk()
            ->assertJsonPath('data.current_price_quote.cost_breakdown.urgent_review', true);

        $this->assertNotSame(
            $first->json('data.current_price_quote.id'),
            $second->json('data.current_price_quote.id'),
        );
        $this->assertDatabaseCount('product_price_quotes', 2);
        $this->assertDatabaseHas('product_price_quotes', [
            'id' => $first->json('data.current_price_quote.id'),
            'status' => 'approved',
        ]);
    }

    public function test_category_and_subcategory_profit_markup_override_global_profit_markup(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create([
            'name' => 'Electronics',
            'slug' => 'electronics',
            'profit_markup_basis_points' => 10000, // 100% markup
        ]);
        $subcategory = Category::factory()->create([
            'parent_id' => $category->id,
            'name' => 'Smartwatches',
            'slug' => 'smartwatches',
            'profit_markup_basis_points' => 5000, // 50% markup
        ]);

        $product = Product::factory()->create([
            'category_id' => $category->id,
            'subcategory_id' => null,
            'price' => 0,
        ]);
        $source = ProductSource::factory()->create([
            'product_id' => $product->id,
            'supplier_price' => 100,
            'supplier_currency' => 'USD',
            'weight_lb' => 1.0,
            'delivery_days_min' => 2,
            'delivery_days_max' => 5,
        ]);

        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        // 1. Category markup (100% -> 10000 bps) on original supplier price ($100) before conversion:
        // Marked-up supplier price = ($100 + $100) * 1600 = 320,000 NGN (profit = 160,000 NGN)
        // Add-ons = sales tax ($10 * 1600 = 16,000) + air cargo ($5 * 1600 = 8,000) = 24,000 NGN
        // Total = 344,000 NGN
        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/sourcing/imports/{$source->id}/pricing/recalculate")
            ->assertOk()
            ->assertJsonPath('data.current_price_quote.cost_breakdown.profit_markup_basis_points', 10000)
            ->assertJsonPath('data.current_price_quote.cost_breakdown.profit_markup_source', 'category')
            ->assertJsonPath('data.current_price_quote.cost_breakdown.profit_ngn', 160000)
            ->assertJsonPath('data.current_price_quote.proposed_price_ngn', '344000.00');

        // 2. Assign subcategory with 50% markup (5000 bps):
        // Marked-up supplier price = ($100 + $50) * 1600 = 240,000 NGN (profit = 80,000 NGN)
        // Add-ons = 24,000 NGN -> Total = 264,000 NGN
        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/products/{$product->id}", [
                'subcategory_id' => $subcategory->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.price', '264000.00');

        $source->refresh();
        $this->assertSame('264000.00', $source->currentPriceQuote->proposed_price_ngn);
        $this->assertSame('subcategory', $source->currentPriceQuote->cost_breakdown['profit_markup_source']);
        $this->assertSame(5000, $source->currentPriceQuote->cost_breakdown['profit_markup_basis_points']);

        // 3. Updating category profit markup succeeds
        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/categories/{$subcategory->id}", [
                'profit_markup_basis_points' => 7500,
            ])
            ->assertOk()
            ->assertJsonPath('data.profit_markup_basis_points', 7500)
            ->assertJsonPath('data.profit_markup_percentage', 75);
    }

    public function test_admin_can_bulk_recalculate_and_auto_approve_prices_for_multiple_sourced_products(): void
    {
        $admin = User::factory()->admin()->create();
        $active = Product::factory()->create(['name' => 'Active Sourced', 'price' => 400000, 'status' => 'active']);
        $draft = Product::factory()->create(['name' => 'Draft Sourced', 'price' => 0, 'status' => 'draft']);
        $manual = Product::factory()->create(['name' => 'Manual Product', 'price' => 50000, 'status' => 'active']);

        $activeSource = ProductSource::factory()->create([
            'product_id' => $active->id,
            'supplier_price' => 100,
            'supplier_currency' => 'USD',
            'weight_lb' => 1.2,
            'delivery_days_min' => 2,
            'delivery_days_max' => 5,
        ]);
        $draftSource = ProductSource::factory()->create([
            'product_id' => $draft->id,
            'supplier_price' => 100,
            'supplier_currency' => 'USD',
            'weight_lb' => 1.2,
            'delivery_days_min' => 2,
            'delivery_days_max' => 5,
        ]);

        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        $this->actingAs($admin, 'api')
            ->postJson('/api/v1/admin/products/bulk-recalculate-price', [
                'product_ids' => [$active->id, $draft->id, $manual->id],
                'auto_approve' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.auto_approve', true)
            ->assertJsonPath('data.recalculated_count', 2)
            ->assertJsonPath('data.approved_count', 2)
            ->assertJsonPath('data.skipped_count', 1)
            ->assertJsonPath('data.failed_count', 0)
            ->assertJsonPath('data.skipped.0.id', $manual->id);

        $this->assertSame('512000.00', $active->fresh()->price);
        $this->assertSame('512000.00', $draft->fresh()->price);
        $this->assertSame('50000.00', $manual->fresh()->price);
        $this->assertSame('approved', $activeSource->fresh()->pricing_status);
        $this->assertSame('approved', $draftSource->fresh()->pricing_status);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'product.bulk_price_recalculated',
            'actor_id' => $admin->id,
        ]);
    }

    public function test_bulk_recalculate_price_without_auto_approve_creates_pending_quotes_and_reports_incomplete_sources(): void
    {
        $admin = User::factory()->admin()->create();
        $complete = Product::factory()->create(['name' => 'Complete Sourced', 'price' => 400000, 'status' => 'active']);
        $incomplete = Product::factory()->create(['name' => 'Incomplete Sourced', 'price' => 0, 'status' => 'draft']);

        $completeSource = ProductSource::factory()->create([
            'product_id' => $complete->id,
            'supplier_price' => 100,
            'supplier_currency' => 'USD',
            'weight_lb' => 1.2,
            'delivery_days_min' => 2,
            'delivery_days_max' => 5,
        ]);
        ProductSource::factory()->create([
            'product_id' => $incomplete->id,
            'supplier_price' => null,
            'weight_lb' => null,
            'delivery_days_max' => null,
        ]);

        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        $response = $this->actingAs($admin, 'api')
            ->postJson('/api/v1/admin/products/bulk-recalculate-price', [
                'product_ids' => [$complete->id, $incomplete->id],
                'auto_approve' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.auto_approve', false)
            ->assertJsonPath('data.recalculated_count', 1)
            ->assertJsonPath('data.approved_count', 0)
            ->assertJsonPath('data.failed_count', 1)
            ->assertJsonPath('data.failed.0.id', $incomplete->id);

        $this->assertStringContainsString('supplier_price', (string) $response->json('data.failed.0.reason'));
        $this->assertSame('400000.00', $complete->fresh()->price);
        $this->assertSame('pending_approval', $completeSource->fresh()->pricing_status);
    }

    public function test_bulk_recalculate_price_validates_payload_and_forbids_non_admin(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $product = Product::factory()->create();

        $this->actingAs($admin, 'api')
            ->postJson('/api/v1/admin/products/bulk-recalculate-price', [
                'product_ids' => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_ids');

        $this->actingAs($user, 'api')
            ->postJson('/api/v1/admin/products/bulk-recalculate-price', [
                'product_ids' => [$product->id],
            ])
            ->assertForbidden();
    }

    public function test_currency_exchange_service_market_rate_to_usd_and_convert_to_usd(): void
    {
        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
            'https://rates.test/v6/latest/EUR' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1650],
            ]),
            'https://rates.test/v6/latest/GBP' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1950],
            ]),
        ]);

        $service = app(CurrencyExchangeService::class);

        $this->assertSame(1.0, $service->marketRateToUsd('usd'));
        $this->assertEqualsWithDelta(1.1, $service->marketRateToUsd('EUR'), 0.000001);
        $this->assertEqualsWithDelta(1.3, $service->marketRateToUsd('GBP'), 0.000001);
        $this->assertEqualsWithDelta(1 / 1500, $service->marketRateToUsd('NGN'), 0.0000001);

        $this->assertSame(110.0, $service->convertToUsd(100, 'EUR'));
        $this->assertSame(130.0, $service->convertToUsd(100, 'GBP'));
        $this->assertSame(100.0, $service->convertToUsd(150000, 'NGN'));
        $this->assertSame(0.0, $service->convertToUsd(0, 'EUR'));
    }

    public function test_product_pricing_service_normalizes_non_usd_payloads_variants_and_shipping_to_usd(): void
    {
        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
            'https://rates.test/v6/latest/EUR' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1650],
            ]),
            'https://rates.test/v6/latest/GBP' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1950],
            ]),
        ]);

        $pricing = app(ProductPricingService::class);

        $normalized = $pricing->normalizeToUsd([
            'price' => 100,
            'original_price' => 120,
            'shipping_price' => 10,
            'currency' => 'eur',
            'variants' => [
                ['label' => 'Size', 'value' => 'M', 'price' => 100, 'original_price' => 120],
                ['label' => 'Size', 'value' => 'L', 'price' => 100, 'currency' => 'GBP'],
            ],
        ]);

        $this->assertSame('USD', $normalized['currency']);
        $this->assertSame(110.0, $normalized['price']);
        $this->assertSame(132.0, $normalized['original_price']);
        $this->assertSame(11.0, $normalized['shipping_price']);
        $this->assertSame('EUR', $normalized['original_supplier_currency']);
        $this->assertSame(100.0, $normalized['original_supplier_price']);
        $this->assertSame(1.1, $normalized['fx_rate_to_usd']);
        $this->assertSame('USD', $normalized['variants'][0]['currency']);
        $this->assertSame(110.0, $normalized['variants'][0]['price']);
        $this->assertSame(132.0, $normalized['variants'][0]['original_price']);
        $this->assertSame('USD', $normalized['variants'][1]['currency']);
        $this->assertSame(130.0, $normalized['variants'][1]['price']);
    }

    public function test_prepare_quote_does_not_add_fx_buffer_for_ngn(): void
    {
        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        $pricing = app(ProductPricingService::class);
        $quote = $pricing->prepareQuote([
            'price' => 150000,
            'currency' => 'NGN',
            'weight_lb' => 1.0,
        ]);

        $this->assertSame('USD', $quote['supplier_currency']);
        $this->assertSame(100.0, $quote['supplier_price']);
        $this->assertSame(504000.0, $quote['proposed_price_ngn']);

        $defenseInDepthPricing = new class(
            app(CurrencyExchangeService::class),
            app(\App\Services\Admin\AuditEventService::class),
        ) extends ProductPricingService {
            public function normalizeToUsd(array $supplierProduct, ?array $context = null): array
            {
                return $supplierProduct;
            }
        };

        $ngnQuote = $defenseInDepthPricing->prepareQuote([
            'price' => 150000,
            'currency' => 'NGN',
            'weight_lb' => 1.0,
        ]);

        $this->assertSame('NGN', $ngnQuote['supplier_currency']);
        $this->assertSame(1.0, $ngnQuote['cost_breakdown']['supplier_market_rate_ngn']);
        $this->assertSame(1.0, $ngnQuote['cost_breakdown']['supplier_effective_rate_ngn']);
    }

    public function test_extension_import_normalizes_eur_gbp_and_ngn_sources_to_usd(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create();

        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
            'https://rates.test/v6/latest/EUR' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1650],
            ]),
            'https://rates.test/v6/latest/GBP' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1950],
            ]),
        ]);

        $cases = [
            ['currency' => 'EUR', 'external_id' => 'ext-eur-1', 'price' => 100, 'expected_usd' => 110.0, 'variant_price' => 120, 'expected_var_usd' => 132.0],
            ['currency' => 'GBP', 'external_id' => 'ext-gbp-1', 'price' => 100, 'expected_usd' => 130.0, 'variant_price' => 100, 'expected_var_usd' => 130.0],
            ['currency' => 'NGN', 'external_id' => 'ext-ngn-1', 'price' => 150000, 'expected_usd' => 100.0, 'variant_price' => 300000, 'expected_var_usd' => 200.0],
        ];

        foreach ($cases as $case) {
            $response = $this->actingAs($admin, 'api')
                ->postJson('/api/v1/admin/sourcing/extension-import', [
                    'source' => 'ebay',
                    'external_product_id' => $case['external_id'],
                    'category_id' => $category->id,
                    'name' => 'Imported '.$case['currency'].' Item',
                    'price' => $case['price'],
                    'currency' => $case['currency'],
                    'weight_lb' => 1.0,
                    'variants' => [
                        [
                            'label' => 'Size',
                            'value' => 'Default',
                            'price' => $case['variant_price'],
                            'currency' => $case['currency'],
                        ],
                    ],
                ])
                ->assertCreated()
                ->assertJsonPath('data.supplier_currency', 'USD');

            $this->assertEqualsWithDelta($case['expected_usd'], (float) $response->json('data.supplier_price'), 0.01);

            $source = ProductSource::query()->where('external_product_id', $case['external_id'])->firstOrFail();
            $this->assertSame('USD', $source->supplier_currency);
            $this->assertEqualsWithDelta($case['expected_usd'], (float) $source->supplier_price, 0.01);
            $this->assertSame($case['currency'], $source->source_snapshot['original_supplier_currency']);
            $this->assertSame('USD', $source->source_snapshot['currency']);
            $this->assertSame('USD', $source->variants[0]['currency']);
            $this->assertEqualsWithDelta($case['expected_var_usd'], (float) $source->variants[0]['price'], 0.01);
        }
    }

    public function test_normalize_supplier_currency_command_dry_run_and_live_reprice(): void
    {
        $category = Category::factory()->create(['profit_markup_basis_points' => 10000]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'price' => 0,
            'status' => 'active',
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'NGN-FIX-VAR-1',
            'attributes' => ['Size' => 'Standard'],
            'price' => 0,
            'stock' => 5,
            'status' => 'active',
        ]);
        $source = ProductSource::factory()->create([
            'product_id' => $product->id,
            'supplier_price' => 15000000, // NGN in minor cents -> /100 = 150000 NGN -> 100 USD
            'supplier_currency' => 'NGN',
            'pricing_status' => 'approved',
            'weight_lb' => 1.0,
            'variants' => [
                ['variant_id' => $variant->id, 'sku' => $variant->sku, 'price' => 15000000, 'currency' => 'NGN'],
            ],
            'source_snapshot' => [
                'price' => 15000000,
                'currency' => 'NGN',
            ],
        ]);

        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
            'https://rates.test/v6/latest/EUR' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1650],
            ]),
            'https://rates.test/v6/latest/GBP' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1950],
            ]),
        ]);

        $this->artisan('sourcing:normalize-currency-usd', [
            '--dry-run' => true,
            '--fix-ngn-cents' => true,
        ])->assertSuccessful();

        $this->assertSame('NGN', $source->fresh()->supplier_currency);

        $backupPath = storage_path('app/test-currency-backup.json');
        @unlink($backupPath);

        $this->artisan('sourcing:normalize-currency-usd', [
            '--reprice' => true,
            '--fix-ngn-cents' => true,
            '--backup' => $backupPath,
            '--ids' => (string) $source->id,
        ])->assertSuccessful();

        $this->assertFileExists($backupPath);
        @unlink($backupPath);

        $freshSource = $source->fresh();
        $this->assertSame('USD', $freshSource->supplier_currency);
        $this->assertEqualsWithDelta(100.0, (float) $freshSource->supplier_price, 0.01);
        $this->assertSame('NGN', $freshSource->source_snapshot['original_supplier_currency']);
        $this->assertTrue($freshSource->source_snapshot['ngn_cents_fixed']);
        $this->assertSame('USD', $freshSource->variants[0]['currency']);
        $this->assertEqualsWithDelta(100.0, (float) $freshSource->variants[0]['price'], 0.01);
        $this->assertSame('344000.00', $product->fresh()->price);
        $this->assertSame('344000.00', $variant->fresh()->price);
    }

    public function test_admin_products_expose_cost_price_and_profit_for_regular_and_discounted_items_but_public_api_hides_them(): void
    {
        $admin = User::factory()->admin()->create();
        $sourced = Product::factory()->create(['name' => 'Sourced Profit Item', 'price' => 0, 'status' => 'active']);
        $manual = Product::factory()->create(['name' => 'Manual Item', 'price' => 50000, 'status' => 'active']);

        $source = ProductSource::factory()->create([
            'product_id' => $sourced->id,
            'supplier_price' => 100,
            'supplier_currency' => 'USD',
            'weight_lb' => 1.0,
            'delivery_days_min' => 2,
            'delivery_days_max' => 5,
        ]);

        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        $pricing = app(\App\Services\Sourcing\ProductPricingService::class);
        $recalculated = $pricing->recalculate($source, [], $admin);
        $pricing->approve($recalculated, $admin, $recalculated->current_price_quote_id);

        // Supplier $100 * 1600 = 160,000 + Sales tax $10 * 1600 = 16,000 + Air cargo $5 * 1600 = 8,000 => Cost = 184,000
        // Selling = 504,000 => Profit = 320,000
        $adminList = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?per_page=20&sort_by=id&sort_dir=asc')
            ->assertOk();

        $items = collect($adminList->json('data.items'))->keyBy('id');
        $this->assertSame('184000.00', $items[$sourced->id]['cost_price_ngn']);
        $this->assertSame('320000.00', $items[$sourced->id]['profit_ngn']);
        $this->assertNull($items[$manual->id]['cost_price_ngn']);
        $this->assertNull($items[$manual->id]['profit_ngn']);

        // Apply 25% discount => 504,000 * 0.75 = 378,000 => Profit = 378,000 - 184,000 = 194,000
        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/products/{$sourced->id}/discount", [
                'discount_percentage' => 25,
            ])
            ->assertOk()
            ->assertJsonPath('data.price', '378000.00')
            ->assertJsonPath('data.cost_price_ngn', '184000.00')
            ->assertJsonPath('data.profit_ngn', '194000.00');

        $discountedList = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?per_page=20')
            ->assertOk();
        $discountedItems = collect($discountedList->json('data.items'))->keyBy('id');
        $this->assertSame('184000.00', $discountedItems[$sourced->id]['cost_price_ngn']);
        $this->assertSame('194000.00', $discountedItems[$sourced->id]['profit_ngn']);

        // Public catalog must never expose internal cost or profit fields
        $this->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonMissingPath('data.items.0.cost_price_ngn')
            ->assertJsonMissingPath('data.items.0.profit_ngn');
    }

    public function test_extension_import_holds_extreme_usd_supplier_price_as_draft_for_manual_review(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create();

        Http::fake([
            'https://rates.test/v6/latest/USD' => Http::response([
                'result' => 'success',
                'rates' => ['NGN' => 1500],
            ]),
        ]);

        config(['catalog.max_auto_publish_supplier_usd' => 1500]);

        $response = $this->actingAs($admin, 'api')
            ->postJson('/api/v1/admin/sourcing/extension-import', [
                'source' => 'amazon',
                'external_product_id' => 'B0TEST2100',
                'category_id' => $category->id,
                'name' => 'Test Mist Outlier Product',
                'brand' => 'TestBrand',
                'price' => 2100,
                'currency' => 'USD',
                'weight_lb' => 0.3,
                'publish' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.product.status', 'draft')
            ->assertJsonPath('data.pricing_status', 'pending_approval');

        $this->assertNotEmpty($response->json('data.supplier_warnings'));
        $this->assertStringContainsString('draft for manual price review', (string) $response->json('message'));
    }
}
