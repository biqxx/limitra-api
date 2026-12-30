<?php

namespace Tests\Feature\Analytics;

use App\Http\Resources\ProductResource;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Payment\Refund;
use App\Models\Procurement\SupplierOrder;
use App\Models\Product\Product;
use App\Models\Product\ProductSource;
use App\Models\User;
use App\Services\Analytics\AnalyticsService;
use App\Services\Analytics\ProfitCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ProfitCalculatorAccuracyTest extends TestCase
{
    use RefreshDatabase;

    public function test_unconverted_foreign_supplier_order_does_not_understate_cogs(): void
    {
        $buyer = User::factory()->create(['role' => 'user']);
        $product = Product::factory()->create(['price' => 70770.00]);

        $breakdown = [
            'supplier_price' => 29.99,
            'supplier_currency' => 'USD',
            'supplier_effective_rate_ngn' => 1487.057971,
            'supplier_cost_ngn' => 44596.87,
            'sales_tax_ngn' => 4459.69,
            'air_cargo_ngn' => 7435.29,
            'customs_ngn' => 0,
            'processing_fee_ngn' => 0,
            'landed_cost_ngn' => 56491.85,
            'total_cost_ngn' => 56491.85,
            'final_price_ngn' => 101100.00,
        ];

        $source = ProductSource::query()->create([
            'product_id' => $product->id,
            'supplier' => 'amazon',
            'external_product_id' => 'B0TEST0001',
            'supplier_url' => 'https://www.amazon.com/dp/B0TEST0001',
            'supplier_price' => 29.99,
            'supplier_currency' => 'USD',
            'final_price_ngn' => 101100.00,
            'cost_breakdown' => $breakdown,
        ]);

        $order = Order::query()->create([
            'user_id' => $buyer->id,
            'number' => 'ORD-FX-1',
            'currency' => 'NGN',
            'subtotal' => 70770.00,
            'discount_total' => 0,
            'credit_total' => 0,
            'shipping_total' => 7778.00,
            'grand_total' => 78548.00,
            'total_amount' => 78548.00,
            'status' => 'processing',
            'payment_status' => 'paid',
            'payment_method' => 'bank_transfer',
            'contact_email' => $buyer->email,
            'delivery_method' => 'gig',
            'shipping_address' => ['line1' => 'Lagos'],
        ]);

        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => 70770.00,
            'price_at_purchase' => 70770.00,
            'line_total' => 70770.00,
        ]);

        // Broken legacy row: USD saved with exchange_rate = 1.0000 and local_cost_amount = 29.99
        SupplierOrder::query()->create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'quantity' => 1,
            'supplier' => 'amazon',
            'status' => 'purchased',
            'procurement_cost_amount' => 29.99,
            'procurement_cost_currency' => 'USD',
            'exchange_rate' => 1.0000,
            'local_cost_amount' => 29.99,
            'shipping_cost_amount' => 0,
            'customs_cost_amount' => 0,
        ]);

        $summary = app(ProfitCalculator::class)->summarize();

        $this->assertEqualsWithDelta(56491.85, $summary['cogs'], 0.05);
        $this->assertEqualsWithDelta(14278.15, $summary['gross_profit'], 0.05);
        $this->assertEqualsWithDelta(14278.15, $summary['net_profit'], 0.05);
        $this->assertEqualsWithDelta(20.18, $summary['gross_margin_pct'], 0.05);

        // ProductResource cost_price_ngn matches ProfitCalculator::extractCostFromBreakdown()
        $product->load('sources');
        $req = Request::create('/api/v1/admin/products/'.$product->id, 'GET');
        $resource = (new ProductResource($product))->toArray($req);
        $this->assertSame('56491.85', $resource['cost_price_ngn']);
        $this->assertSame(56491.85, ProfitCalculator::extractCostFromBreakdown($source->cost_breakdown));
    }

    public function test_full_discount_negative_margin_and_refund_deduction_rules(): void
    {
        $buyer = User::factory()->create(['role' => 'user']);
        $p1 = Product::factory()->create(['price' => 54390.00]);
        $p2 = Product::factory()->create(['price' => 20000.00]);

        ProductSource::query()->create([
            'product_id' => $p1->id,
            'supplier' => 'amazon',
            'external_product_id' => 'B0DISC1',
            'supplier_url' => 'https://www.amazon.com/dp/B0DISC1',
            'supplier_price' => 12.50,
            'supplier_currency' => 'USD',
            'cost_breakdown' => [
                'supplier_cost_ngn' => 18584.04,
                'sales_tax_ngn' => 1858.40,
                'air_cargo_ngn' => 7433.62,
                'customs_ngn' => 0,
                'processing_fee_ngn' => 0,
                'total_cost_ngn' => 27876.07,
            ],
        ]);

        // 100% discounted paid order (revenue = 0, COGS = 27876.07)
        $discOrder = Order::query()->create([
            'user_id' => $buyer->id,
            'number' => 'ORD-DISC-1',
            'currency' => 'NGN',
            'subtotal' => 54390.00,
            'discount_total' => 54390.00,
            'credit_total' => 0,
            'shipping_total' => 6902.50,
            'grand_total' => 6902.50,
            'total_amount' => 6902.50,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'bank_transfer',
            'contact_email' => $buyer->email,
            'delivery_method' => 'gig',
            'shipping_address' => ['line1' => 'Lagos'],
        ]);
        OrderItem::query()->create([
            'order_id' => $discOrder->id,
            'product_id' => $p1->id,
            'product_name' => $p1->name,
            'quantity' => 1,
            'unit_price' => 54390.00,
            'price_at_purchase' => 54390.00,
            'line_total' => 54390.00,
        ]);

        // Fully refunded order (excluded from paidOrders -> its refund must NOT be deducted from net_profit)
        $fullRefundOrder = Order::query()->create([
            'user_id' => $buyer->id,
            'number' => 'ORD-FULLREF-1',
            'currency' => 'NGN',
            'subtotal' => 20000.00,
            'discount_total' => 0,
            'credit_total' => 0,
            'shipping_total' => 0,
            'grand_total' => 20000.00,
            'total_amount' => 20000.00,
            'status' => 'delivered',
            'payment_status' => 'refunded',
            'payment_method' => 'card',
            'contact_email' => $buyer->email,
            'delivery_method' => 'gig',
            'shipping_address' => ['line1' => 'Lagos'],
        ]);
        OrderItem::query()->create([
            'order_id' => $fullRefundOrder->id,
            'product_id' => $p2->id,
            'product_name' => $p2->name,
            'quantity' => 1,
            'unit_price' => 20000.00,
            'price_at_purchase' => 20000.00,
            'line_total' => 20000.00,
        ]);
        Refund::query()->create([
            'order_id' => $fullRefundOrder->id,
            'user_id' => $buyer->id,
            'reference' => 'REF-FULL-1',
            'provider' => 'paystack',
            'method' => 'card',
            'status' => 'processed',
            'currency' => 'NGN',
            'amount' => 20000.00,
            'amount_minor' => 2000000,
            'processed_at' => now(),
        ]);

        $summary = app(ProfitCalculator::class)->summarize();

        $this->assertSame(-27876.07, $summary['gross_profit']);
        $this->assertSame(-100.0, $summary['gross_margin_pct']);
        $this->assertSame(20000.0, $summary['refunds_amount']);
        $this->assertSame(0.0, $summary['refunds_deducted']);
        $this->assertSame(-27876.07, $summary['net_profit']);
    }

    public function test_repeat_buyers_and_daily_average_consistency(): void
    {
        $buyer = User::factory()->create(['role' => 'user', 'created_at' => now()->subDays(10)]);
        for ($i = 1; $i <= 2; $i++) {
            Order::query()->create([
                'user_id' => $buyer->id,
                'number' => "ORD-REP-{$i}",
                'currency' => 'NGN',
                'subtotal' => 10000,
                'discount_total' => 0,
                'credit_total' => 0,
                'shipping_total' => 0,
                'grand_total' => 10000,
                'total_amount' => 10000,
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_method' => 'card',
                'contact_email' => $buyer->email,
                'delivery_method' => 'gig',
                'shipping_address' => ['line1' => 'Lagos'],
            ]);
        }

        $svc = app(AnalyticsService::class);
        $from = now()->startOfMonth()->toDateString();
        $to = now()->toDateString();

        $overview = $svc->getOverview($from, $to, 'daily');
        $sales = $svc->getSalesStats($from, $to, 'daily');
        $customers = $svc->getCustomerStats($from, $to, 'daily');

        $this->assertSame($overview['this_month']['daily_avg_revenue'], $sales['summary']['daily_avg_revenue']);
        $this->assertSame(1, $customers['summary']['repeat_buyers']);
        $this->assertSame(0, $customers['summary']['returning_users']);
    }

    public function test_variant_cost_uses_exact_supplier_price_from_source_snapshot(): void
    {
        $buyer = User::factory()->create(['role' => 'user']);
        $product = Product::factory()->create(['price' => 32550.00]);

        ProductSource::query()->create([
            'product_id' => $product->id,
            'supplier' => 'amazon',
            'external_product_id' => 'B0BYQ45N7W',
            'supplier_url' => 'https://www.amazon.com/dp/B0BYQ45N7W',
            'supplier_price' => 12.50,
            'supplier_currency' => 'USD',
            'final_price_ngn' => 46500.00,
            'cost_breakdown' => [
                'supplier_price' => 12.50,
                'supplier_currency' => 'USD',
                'supplier_effective_rate_ngn' => 1486.723494,
                'supplier_cost_ngn' => 18584.04,
                'sales_tax_rate' => 0.10,
                'sales_tax_ngn' => 1858.40,
                'air_cargo_ngn' => 7433.62,
                'customs_rate' => 0.0,
                'customs_ngn' => 0.0,
                'processing_fee_ngn' => 0.0,
                'total_cost_ngn' => 27876.07,
                'final_price_ngn' => 46500.00,
            ],
            'source_snapshot' => [
                'variants' => [
                    ['sku' => 'B0GHD4QBQ7', 'price' => 22.50],
                    ['sku' => 'B0BYQ45N7W', 'price' => 12.50],
                ],
            ],
        ]);

        $order = Order::query()->create([
            'user_id' => $buyer->id,
            'number' => 'ORD-VAR-1',
            'currency' => 'NGN',
            'subtotal' => 54390.00,
            'discount_total' => 54390.00,
            'credit_total' => 0,
            'shipping_total' => 6902.50,
            'grand_total' => 6902.50,
            'total_amount' => 6902.50,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'bank_transfer',
            'contact_email' => $buyer->email,
            'delivery_method' => 'gig',
            'shipping_address' => ['line1' => 'Lagos'],
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'variant_id' => 98945,
            'sku' => 'B0GHD4QBQ7',
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => 54390.00,
            'price_at_purchase' => 54390.00,
            'line_total' => 54390.00,
        ]);

        $summary = app(ProfitCalculator::class)->summarize();
        // 22.50 * 1486.723494 * 1.10 + 7433.62 = 44230.03
        $this->assertEqualsWithDelta(44230.03, $summary['cogs'], 0.05);
        $this->assertEqualsWithDelta(-44230.03, $summary['gross_profit'], 0.05);
        $this->assertSame(-100.0, $summary['gross_margin_pct']);
    }
}
