<?php

namespace Tests\Feature\Commission;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Affiliate\Affiliate;
use App\Models\Affiliate\AffiliateCommission;
use App\Models\Commission\CommissionCategoryRate;
use App\Models\Commission\CommissionChannelConfig;
use App\Models\Commission\CommissionTierAdjustment;
use App\Models\Commission\CommissionVolumeTier;
use App\Models\Commission\ProductCommissionOverride;
use App\Models\Commission\StoreCommission;
use App\Models\Microstore\Microstore;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\User;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Services\Affiliate\AffiliateAttributionService;
use App\Services\Commission\CommissionResolutionService;
use App\Services\Microstore\MicrostoreAttributionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommissionRulesAndCalculationTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private Category $subcategory;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-secret-with-at-least-thirty-two-characters']);
        $this->withoutMiddleware(TrackAnalytics::class);

        $this->category = Category::create([
            'name' => 'Electronics',
            'slug' => 'electronics-'.Str::random(5),
            'is_active' => true,
        ]);

        $this->subcategory = Category::create([
            'parent_id' => $this->category->id,
            'name' => 'Phones',
            'slug' => 'phones-'.Str::random(5),
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'category_id' => $this->category->id,
            'subcategory_id' => $this->subcategory->id,
            'name' => 'Flagship Phone',
            'slug' => 'flagship-phone-'.Str::random(5),
            'price' => 100000.00,
            'stock' => 50,
            'status' => 'active',
        ]);
    }

    public function test_rate_precedence_chain_applies_separately_per_channel(): void
    {
        $service = app(CommissionResolutionService::class);

        CommissionChannelConfig::query()->updateOrCreate(
            ['channel' => CommissionChannelConfig::CHANNEL_AFFILIATE],
            ['global_rate_basis_points' => 500, 'tier_application_mode' => 'marginal', 'tier_rate_behavior' => 'additive', 'is_active' => true],
        );
        CommissionChannelConfig::query()->updateOrCreate(
            ['channel' => CommissionChannelConfig::CHANNEL_MICROSTORE],
            ['global_rate_basis_points' => 1000, 'tier_application_mode' => 'marginal', 'tier_rate_behavior' => 'additive', 'is_active' => true],
        );
        CommissionChannelConfig::query()->updateOrCreate(
            ['channel' => CommissionChannelConfig::CHANNEL_CELEBRITY_STORE],
            ['global_rate_basis_points' => 1500, 'tier_application_mode' => 'marginal', 'tier_rate_behavior' => 'additive', 'is_active' => true],
        );

        // Global fallback
        $this->assertSame(5.0, $service->resolveBaseRate('affiliate', $this->product)['rate_percent']);
        $this->assertSame('global', $service->resolveBaseRate('affiliate', $this->product)['source']);
        $this->assertSame(10.0, $service->resolveBaseRate('microstore', $this->product)['rate_percent']);
        $this->assertSame(15.0, $service->resolveBaseRate('celebrity_store', $this->product)['rate_percent']);

        // Category override only on affiliate
        CommissionCategoryRate::create([
            'channel' => 'affiliate',
            'category_id' => $this->category->id,
            'rate_basis_points' => 650,
        ]);
        $this->assertSame(6.5, $service->resolveBaseRate('affiliate', $this->product)['rate_percent']);
        $this->assertSame('category', $service->resolveBaseRate('affiliate', $this->product)['source']);
        $this->assertSame(10.0, $service->resolveBaseRate('microstore', $this->product)['rate_percent']);

        // Subcategory override beats category on affiliate
        CommissionCategoryRate::create([
            'channel' => 'affiliate',
            'category_id' => $this->subcategory->id,
            'rate_basis_points' => 800,
        ]);
        $this->assertSame(8.0, $service->resolveBaseRate('affiliate', $this->product)['rate_percent']);
        $this->assertSame('subcategory', $service->resolveBaseRate('affiliate', $this->product)['source']);

        // Product override beats subcategory on affiliate only
        ProductCommissionOverride::create([
            'product_id' => $this->product->id,
            'channel' => 'affiliate',
            'rate_basis_points' => 1200,
            'apply_volume_tiers' => false,
        ]);
        $res = $service->resolveBaseRate('affiliate', $this->product);
        $this->assertSame(12.0, $res['rate_percent']);
        $this->assertSame('product', $res['source']);
        $this->assertFalse($res['apply_volume_tiers']);
        $this->assertSame(15.0, $service->resolveBaseRate('celebrity_store', $this->product)['rate_percent']);
    }

    public function test_marginal_bracket_splitting_additive_and_override_modes(): void
    {
        $service = app(CommissionResolutionService::class);

        CommissionChannelConfig::query()->updateOrCreate(
            ['channel' => 'affiliate'],
            ['global_rate_basis_points' => 500, 'tier_application_mode' => 'marginal', 'tier_rate_behavior' => 'additive', 'is_active' => true],
        );
        CommissionVolumeTier::create([
            'channel' => 'affiliate',
            'name' => 'Above 5M',
            'min_monthly_sales_ngn' => 5000000,
            'rate_basis_points' => 200,
            'sort_order' => 0,
        ]);

        // Prior 4.5M + sale 1.5M = 6.0M -> 500k @ 5% (25k) + 1M @ 7% (70k) = 95k
        $additive = $service->calculateItemCommission('affiliate', $this->product, 1500000, 4500000);
        $this->assertSame(95000.0, $additive['commission_amount']);
        $this->assertCount(2, $additive['breakdown']);

        // Switch to override mode where tier sets rate to fixed 9%
        CommissionChannelConfig::where('channel', 'affiliate')->update(['tier_rate_behavior' => 'override']);
        CommissionVolumeTier::where('channel', 'affiliate')->update(['rate_basis_points' => 900]);

        // 500k @ 5% (25k) + 1M @ 9% (90k) = 115k
        $override = $service->calculateItemCommission('affiliate', $this->product, 1500000, 4500000);
        $this->assertSame(115000.0, $override['commission_amount']);
    }

    public function test_retroactive_tier_upgrade_and_refund_clawback_for_affiliate(): void
    {
        CommissionChannelConfig::query()->updateOrCreate(
            ['channel' => 'affiliate'],
            ['global_rate_basis_points' => 500, 'tier_application_mode' => 'retroactive', 'tier_rate_behavior' => 'additive', 'is_active' => true],
        );
        CommissionVolumeTier::create([
            'channel' => 'affiliate',
            'name' => 'Gold 5M',
            'min_monthly_sales_ngn' => 5000000,
            'rate_basis_points' => 200,
            'sort_order' => 0,
        ]);

        $affUser = User::factory()->create();
        $affiliate = Affiliate::create([
            'user_id' => $affUser->id,
            'slug' => 'retro-aff',
            'code' => 'RETRO01',
            'commission_rate' => 5.00,
            'status' => 'active',
        ]);
        $buyer = User::factory()->create(['referred_by' => $affiliate->id]);
        $attribution = app(AffiliateAttributionService::class);

        // Order 1: 4M @ 5% = 200,000
        $order1 = $this->createOrderWithItem($buyer, 4000000);
        $attribution->attributeConversion($order1);
        $this->assertEquals(200000.0, (float) $affiliate->fresh()->total_earnings);

        // Order 2: 2M crosses 5M threshold (6M total)
        // Order 2 gets 7% = 140,000; Order 1 gets retroactive +2% adjustment = 80,000; Total = 420,000
        $order2 = $this->createOrderWithItem($buyer, 2000000);
        $attribution->attributeConversion($order2);

        $this->assertEquals(420000.0, (float) $affiliate->fresh()->total_earnings);
        $this->assertDatabaseHas('commission_tier_adjustments', [
            'channel' => 'affiliate',
            'affiliate_id' => $affiliate->id,
            'adjustment_amount' => 80000.00,
        ]);

        // Reversing order 2 drops monthly sales back to 4M (< 5M)
        // Order 2 reversed (-140k) AND retroactive bonus clawed back (-80k) -> net earnings = 200,000
        $attribution->reverseCommissionsForOrder($order2, 'customer_cancelled');
        $this->assertEquals(200000.0, (float) $affiliate->fresh()->total_earnings);
        $this->assertSame(2, CommissionTierAdjustment::where('affiliate_id', $affiliate->id)->count());
    }

    public function test_product_override_respects_apply_volume_tiers_flag(): void
    {
        CommissionChannelConfig::query()->updateOrCreate(
            ['channel' => 'microstore'],
            ['global_rate_basis_points' => 1000, 'tier_application_mode' => 'retroactive', 'tier_rate_behavior' => 'additive', 'is_active' => true],
        );
        CommissionVolumeTier::create([
            'channel' => 'microstore',
            'name' => 'Bonus 1M',
            'min_monthly_sales_ngn' => 1000000,
            'rate_basis_points' => 200,
            'sort_order' => 0,
        ]);

        $override = ProductCommissionOverride::create([
            'product_id' => $this->product->id,
            'channel' => 'microstore',
            'rate_basis_points' => 800,
            'apply_volume_tiers' => false,
        ]);

        $service = app(CommissionResolutionService::class);
        $excluded = $service->calculateItemCommission('microstore', $this->product, 2000000, 0);
        $this->assertSame(8.0, $excluded['effective_rate_percent']);
        $this->assertSame(160000.0, $excluded['commission_amount']);

        $override->update(['apply_volume_tiers' => true]);
        $included = $service->calculateItemCommission('microstore', $this->product->fresh('commissionOverrides'), 2000000, 0);
        $this->assertSame(10.0, $included['effective_rate_percent']);
        $this->assertSame(200000.0, $included['commission_amount']);
    }

    public function test_admin_commission_rules_api_preview_public_rates_and_product_override_sync(): void
    {
        $admin = $this->createAdminWithPermissions(['commissions.read', 'commissions.update', 'catalog.update']);

        $this->actingAs($admin, 'api')
            ->putJson('/api/v1/admin/commission-rules/celebrity_store', [
                'is_active' => true,
                'global_rate_percent' => 12.5,
                'tier_application_mode' => 'retroactive',
                'tier_rate_behavior' => 'additive',
                'category_rates' => [
                    ['category_id' => $this->category->id, 'rate_percent' => 14],
                ],
                'volume_tiers' => [
                    ['name' => 'Icon 5M', 'min_monthly_sales_ngn' => 5000000, 'rate_percent' => 2.5],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.global_rate_percent', 12.5)
            ->assertJsonPath('data.tier_application_mode', 'retroactive');

        $this->actingAs($admin, 'api')
            ->postJson('/api/v1/admin/commission-rules/preview', [
                'channel' => 'celebrity_store',
                'product_id' => $this->product->id,
                'sale_amount' => 1000000,
                'prior_monthly_sales_ngn' => 4500000,
            ])
            ->assertOk()
            ->assertJsonPath('data.effective_rate_percent', 16.5)
            ->assertJsonPath('data.commission_amount', 165000);

        $this->getJson('/api/v1/commissions/public-rates')
            ->assertOk()
            ->assertJsonPath('data.celebrity_store.global_rate_percent', 12.5);

        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/products/{$this->product->id}", [
                'commission_overrides' => [
                    'affiliate' => ['rate_percent' => 9.5, 'apply_volume_tiers' => true],
                    'microstore' => ['rate_percent' => 11, 'apply_volume_tiers' => false],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.affiliate_commission_rate', 9.5)
            ->assertJsonPath('data.commission_overrides.affiliate.override_rate_percent', 9.5)
            ->assertJsonPath('data.commission_overrides.microstore.override_rate_percent', 11);

        // Microstore order snapshots the product override at purchase time
        $owner = User::factory()->create();
        $buyer = User::factory()->create();
        $store = Microstore::create([
            'user_id' => $owner->id,
            'name' => 'Creator Shop',
            'slug' => 'creator-shop-'.Str::random(4),
            'type' => 'microstore',
            'status' => 'active',
            'moderation_status' => 'approved',
        ]);
        $order = $this->createOrderWithItem($buyer, 100000, $store->id);
        app(MicrostoreAttributionService::class)->recordOrder($order);

        $snap = StoreCommission::where('microstore_id', $store->id)->where('order_id', $order->id)->first();
        $this->assertNotNull($snap);
        $this->assertSame(1100, $snap->effective_rate_basis_points);
        $this->assertSame('11000.00', $snap->commission_amount);
        $this->assertSame('product', $snap->rate_source);
    }

    private function createOrderWithItem(User $buyer, float $price, ?int $microstoreId = null): Order
    {
        $order = Order::create([
            'user_id' => $buyer->id,
            'microstore_id' => $microstoreId,
            'number' => 'LMT-COMM-'.Str::upper(Str::random(8)),
            'currency' => 'NGN',
            'subtotal' => $price,
            'discount_total' => 0,
            'credit_total' => 0,
            'shipping_total' => 0,
            'grand_total' => $price,
            'total_amount' => $price,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'fulfilment_status' => 'unfulfilled',
            'payment_method' => 'card',
            'contact_email' => $buyer->email,
            'delivery_method' => 'standard',
            'shipping_address' => ['city' => 'Lagos'],
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'microstore_id' => $microstoreId,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'sku' => 'SKU-COMM-01',
            'quantity' => 1,
            'unit_price' => $price,
            'price_at_purchase' => $price,
            'line_total' => $price,
        ]);

        return $order;
    }

    /**
     * @param  list<string>  $permissionNames
     */
    private function createAdminWithPermissions(array $permissionNames): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $role = Role::create([
            'name' => 'comm_admin_'.Str::random(5),
            'display_name' => 'Commission Admin',
        ]);
        foreach ($permissionNames as $name) {
            $perm = Permission::firstOrCreate(
                ['name' => $name],
                ['group' => explode('.', $name)[0], 'description' => $name],
            );
            $role->permissions()->syncWithoutDetaching([$perm->id]);
        }
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }
}
