<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Procurement\SupplierOrder;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductSource;
use App\Models\Product\ProductVariant;
use App\Models\User;
use App\Models\User\Permission;
use App\Models\User\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProcurementPurchaseQueueTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-secret-with-at-least-thirty-two-characters']);
        $this->withoutMiddleware(TrackAnalytics::class);

        $this->admin = User::factory()->admin()->create();
        $this->customer = User::factory()->create();
        $this->category = Category::create([
            'name' => 'Electronics',
            'slug' => 'electronics',
            'active' => true,
        ]);
    }

    private function createStaffWithPermissions(array $permissionNames): User
    {
        $user = User::withoutEvents(fn () => User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
        ]));

        $role = Role::create([
            'name' => 'custom_role_'.uniqid(),
            'display_name' => 'Custom Test Role',
            'is_system' => false,
            'is_super_admin' => false,
        ]);

        $permIds = Permission::query()->whereIn('name', $permissionNames)->pluck('id')->all();
        $role->permissions()->sync($permIds);
        $user->roles()->sync([$role->id => ['is_primary' => true]]);

        return $user->fresh('roles.permissions');
    }

    private function createPaidOrder(string $number, string $status = 'confirmed', string $paymentStatus = 'paid'): Order
    {
        return Order::create([
            'user_id' => $this->customer->id,
            'number' => $number,
            'currency' => 'NGN',
            'subtotal' => 100000,
            'credit_total' => 0,
            'grand_total' => 100000,
            'total_amount' => 100000,
            'status' => $status,
            'payment_status' => $paymentStatus,
            'fulfilment_status' => 'pending',
            'payment_method' => 'card',
            'contact_email' => $this->customer->email,
            'delivery_method' => 'standard',
            'shipping_address' => ['line1' => '12 Lekki Phase 1', 'country' => 'NG'],
        ]);
    }

    private function createSourcedProduct(
        string $name,
        string $supplier,
        string $externalProductId,
        string $supplierUrl,
        float $supplierPrice,
        array $variants = [],
    ): array {
        $product = Product::create([
            'category_id' => $this->category->id,
            'name' => $name,
            'slug' => str($name)->slug()->append('-'.uniqid())->toString(),
            'sku' => strtoupper($supplier).'-'.$externalProductId.'-'.uniqid(),
            'price' => 120000,
            'currency' => 'NGN',
            'stock' => 20,
            'status' => 'active',
            'images' => ['https://cdn.example.com/item.jpg'],
        ]);

        $createdVariants = [];
        $sourceVariants = [];
        foreach ($variants as $idx => $v) {
            $pv = ProductVariant::create([
                'product_id' => $product->id,
                'sku' => $v['sku'],
                'attributes' => $v['selected_options'],
                'price' => 125000,
                'stock' => 10,
                'status' => 'active',
            ]);
            $createdVariants[$idx] = $pv;
            $sourceVariants[] = [
                'id' => $v['external_id'],
                'variant_id' => $pv->id,
                'sku' => $pv->sku,
                'selected_options' => $v['selected_options'],
                'price' => $v['supplier_price'],
            ];
        }

        $source = ProductSource::create([
            'product_id' => $product->id,
            'supplier' => $supplier,
            'external_product_id' => $externalProductId,
            'supplier_url' => $supplierUrl,
            'supplier_price' => $supplierPrice,
            'supplier_currency' => 'USD',
            'available' => true,
            'variants' => $sourceVariants,
        ]);

        return ['product' => $product, 'source' => $source, 'variants' => $createdVariants];
    }

    public function test_procurement_queue_and_actions_require_procurement_purchase_permission(): void
    {
        $listerWithoutPurchase = $this->createStaffWithPermissions([
            'catalog.read',
            'catalog.sourcing',
            'orders.read',
            'procurement.read',
        ]);
        $buyerWithPurchase = $this->createStaffWithPermissions(['procurement.purchase']);

        // Customer blocked
        $this->actingAs($this->customer, 'api')
            ->getJson('/api/v1/admin/procurement/queue')
            ->assertForbidden();

        // Staff without procurement.purchase blocked
        $this->actingAs($listerWithoutPurchase, 'api')
            ->getJson('/api/v1/admin/procurement/queue')
            ->assertForbidden();

        $this->actingAs($listerWithoutPurchase, 'api')
            ->postJson('/api/v1/admin/procurement/queue/mark-purchased', ['order_item_ids' => [1]])
            ->assertForbidden();

        $this->actingAs($listerWithoutPurchase, 'api')
            ->postJson('/api/v1/admin/procurement/queue/unmark-purchased', ['order_item_ids' => [1]])
            ->assertForbidden();

        // Staff with procurement.purchase allowed
        $this->actingAs($buyerWithPurchase, 'api')
            ->getJson('/api/v1/admin/procurement/queue')
            ->assertOk()
            ->assertJsonPath('data.summary.total_to_buy_lines', 0);

        // Super admin allowed
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/v1/admin/procurement/queue')
            ->assertOk();
    }

    public function test_queue_exposes_paid_ordered_variants_grouped_by_supplier_and_consolidates_batches(): void
    {
        $amazon = $this->createSourcedProduct(
            'Sony WH-1000XM5',
            'amazon',
            'B09XS7PARENT',
            'https://www.amazon.com/dp/B09XS7PARENT',
            320.00,
            [[
                'external_id' => 'B09XS7BLUE',
                'sku' => 'B09XS7BLUE',
                'selected_options' => ['Color' => 'Midnight Blue'],
                'supplier_price' => 328.50,
            ]]
        );

        $ebay = $this->createSourcedProduct(
            'Nike Air Max',
            'ebay',
            '355123456789',
            'https://www.ebay.com/itm/355123456789',
            85.00,
            [[
                'external_id' => '541234567890',
                'sku' => 'EBAY-VAR-541234567890',
                'selected_options' => ['Size' => 'US 10', 'Color' => 'White'],
                'supplier_price' => 89.00,
            ]]
        );

        $order1 = $this->createPaidOrder('LIM-ORD-001', 'confirmed', 'paid');
        $order2 = $this->createPaidOrder('LIM-ORD-002', 'confirmed', 'paid');
        $unpaidOrder = $this->createPaidOrder('LIM-ORD-UNPAID', 'pending_payment', 'unpaid');
        $cancelledOrder = $this->createPaidOrder('LIM-ORD-CANCEL', 'cancelled', 'paid');

        $item1 = OrderItem::create([
            'order_id' => $order1->id,
            'product_id' => $amazon['product']->id,
            'variant_id' => $amazon['variants'][0]->id,
            'product_name' => 'Sony WH-1000XM5',
            'sku' => 'B09XS7BLUE',
            'selected_options' => ['Color' => 'Midnight Blue'],
            'quantity' => 1,
            'unit_price' => 500000,
            'price_at_purchase' => 500000,
            'line_total' => 500000,
        ]);

        // Second customer orders 2 more of the SAME Amazon variant
        $item2 = OrderItem::create([
            'order_id' => $order2->id,
            'product_id' => $amazon['product']->id,
            'variant_id' => $amazon['variants'][0]->id,
            'product_name' => 'Sony WH-1000XM5',
            'sku' => 'B09XS7BLUE',
            'selected_options' => ['Color' => 'Midnight Blue'],
            'quantity' => 2,
            'unit_price' => 500000,
            'price_at_purchase' => 500000,
            'line_total' => 1000000,
        ]);

        // eBay item on order 1
        OrderItem::create([
            'order_id' => $order1->id,
            'product_id' => $ebay['product']->id,
            'variant_id' => $ebay['variants'][0]->id,
            'product_name' => 'Nike Air Max',
            'sku' => 'EBAY-VAR-541234567890',
            'selected_options' => ['Size' => 'US 10', 'Color' => 'White'],
            'quantity' => 1,
            'unit_price' => 180000,
            'price_at_purchase' => 180000,
            'line_total' => 180000,
        ]);

        // Items on unpaid & cancelled orders must NOT appear
        OrderItem::create([
            'order_id' => $unpaidOrder->id,
            'product_id' => $amazon['product']->id,
            'product_name' => 'Sony WH-1000XM5',
            'sku' => 'UNPAID',
            'quantity' => 1,
            'unit_price' => 500000,
            'price_at_purchase' => 500000,
            'line_total' => 500000,
        ]);
        OrderItem::create([
            'order_id' => $cancelledOrder->id,
            'product_id' => $amazon['product']->id,
            'product_name' => 'Sony WH-1000XM5',
            'sku' => 'CANCELLED',
            'quantity' => 1,
            'unit_price' => 500000,
            'price_at_purchase' => 500000,
            'line_total' => 500000,
        ]);

        $res = $this->actingAs($this->admin, 'api')
            ->getJson('/api/v1/admin/procurement/queue')
            ->assertOk();

        $res->assertJsonPath('data.summary.total_to_buy_lines', 3)
            ->assertJsonPath('data.summary.total_to_buy_units', 4);

        $suppliers = collect($res->json('data.suppliers'))->keyBy('supplier');
        $this->assertTrue($suppliers->has('amazon'));
        $this->assertTrue($suppliers->has('ebay'));

        // Amazon group consolidates item1 (qty 1) + item2 (qty 2) into a single cart batch of qty 3
        $amazonGroup = $suppliers->get('amazon');
        $this->assertSame(2, $amazonGroup['lines_count']);
        $this->assertSame(3, $amazonGroup['units_count']);
        $this->assertCount(1, $amazonGroup['cart_batches']);
        $this->assertSame(3, $amazonGroup['cart_batches'][0]['quantity']);
        $this->assertSame('B09XS7BLUE', $amazonGroup['cart_batches'][0]['external_variant_id']);
        $this->assertSame('https://www.amazon.com/dp/B09XS7BLUE', $amazonGroup['cart_batches'][0]['supplier_url']);
        $this->assertEqualsCanonicalizing([$item1->id, $item2->id], $amazonGroup['cart_batches'][0]['order_item_ids']);

        // eBay group resolves ?var= URL cleanly
        $ebayGroup = $suppliers->get('ebay');
        $this->assertSame(1, $ebayGroup['lines_count']);
        $this->assertSame('541234567890', $ebayGroup['items'][0]['external_variant_id']);
        $this->assertSame('https://www.ebay.com/itm/355123456789?var=541234567890', $ebayGroup['items'][0]['supplier_url']);
    }

    public function test_mark_purchased_updates_admin_orders_advances_status_is_idempotent_and_supports_undo(): void
    {
        $amazon = $this->createSourcedProduct(
            'Anker PowerBank',
            'amazon',
            'B0ANKER123',
            'https://www.amazon.com/dp/B0ANKER123',
            49.99,
        );
        $walmart = $this->createSourcedProduct(
            'Ninja Blender',
            'walmart',
            '512345678',
            'https://www.walmart.com/ip/512345678',
            79.00,
        );

        $order = $this->createPaidOrder('LIM-ORD-MULTI', 'confirmed', 'paid');
        $itemA = OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $amazon['product']->id,
            'product_name' => 'Anker PowerBank',
            'sku' => 'B0ANKER123',
            'selected_options' => ['Color' => 'Black'],
            'quantity' => 1,
            'unit_price' => 95000,
            'price_at_purchase' => 95000,
            'line_total' => 95000,
        ]);
        $itemB = OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $walmart['product']->id,
            'product_name' => 'Ninja Blender',
            'sku' => '512345678',
            'selected_options' => [],
            'quantity' => 1,
            'unit_price' => 150000,
            'price_at_purchase' => 150000,
            'line_total' => 150000,
        ]);

        // Step 1: Mark ONLY itemA as bought -> order is partially_bought & stays 'confirmed'
        $this->actingAs($this->admin, 'api')
            ->postJson('/api/v1/admin/procurement/queue/mark-purchased', [
                'order_item_ids' => [$itemA->id],
                'external_supplier_order_id' => 'AMZ-112-999',
                'notes' => 'Bought via US corporate card',
            ])
            ->assertCreated()
            ->assertJsonPath('data.purchased_count', 1)
            ->assertJsonPath('data.advanced_order_ids', []);

        $this->assertSame('confirmed', $order->fresh()->status);

        // Admin order detail shows partially_bought + itemA bought = true
        $adminOrderPartial = $this->actingAs($this->admin, 'api')
            ->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.procurement_summary.status', 'partially_bought')
            ->assertJsonPath('data.procurement_summary.bought_items', 1)
            ->assertJsonPath('data.procurement_summary.total_items', 2);

        $itemsById = collect($adminOrderPartial->json('data.items'))->keyBy('id');
        $this->assertTrue($itemsById[$itemA->id]['procurement']['purchased']);
        $this->assertSame('AMZ-112-999', $itemsById[$itemA->id]['procurement']['external_supplier_order_id']);
        $this->assertFalse($itemsById[$itemB->id]['procurement']['purchased']);

        // Customer order endpoint must NOT leak internal procurement info
        $customerRes = $this->actingAs($this->customer, 'api')
            ->getJson("/api/v1/orders/{$order->id}")
            ->assertOk();
        $this->assertArrayNotHasKey('procurement_summary', $customerRes->json('data'));
        $this->assertArrayNotHasKey('procurement', $customerRes->json('data.items.0'));

        // Step 2: Re-marking itemA is idempotent (no duplicate row)
        $this->actingAs($this->admin, 'api')
            ->postJson('/api/v1/admin/procurement/queue/mark-purchased', [
                'order_item_ids' => [$itemA->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.purchased_count', 0)
            ->assertJsonPath('data.already_purchased_ids.0', $itemA->id);

        $this->assertSame(1, SupplierOrder::where('order_item_id', $itemA->id)->count());

        // Step 3: Mark itemB as bought -> order becomes 'bought' AND auto-advances to 'processing'
        $this->actingAs($this->admin, 'api')
            ->postJson('/api/v1/admin/procurement/queue/mark-purchased', [
                'order_item_ids' => [$itemB->id],
                'external_supplier_order_id' => 'WMT-77881',
            ])
            ->assertCreated()
            ->assertJsonPath('data.purchased_count', 1)
            ->assertJsonPath('data.advanced_order_ids.0', $order->id);

        $this->assertSame('processing', $order->fresh()->status);

        // Queue 'to_buy' is now empty; 'bought' has 2 items
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/v1/admin/procurement/queue')
            ->assertOk()
            ->assertJsonPath('data.summary.total_to_buy_lines', 0)
            ->assertJsonPath('data.summary.total_bought_lines', 2);

        // Admin Orders filter ?procurement_status=bought returns this order
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/v1/admin/orders?procurement_status=bought')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $order->id)
            ->assertJsonPath('data.items.0.procurement_summary.status', 'bought');

        // Step 4: Undo itemB puts it back into 'to_buy'
        $this->actingAs($this->admin, 'api')
            ->postJson('/api/v1/admin/procurement/queue/unmark-purchased', [
                'order_item_ids' => [$itemB->id],
                'reason' => 'Walmart cancelled order',
            ])
            ->assertOk()
            ->assertJsonPath('data.reverted_count', 1);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/v1/admin/procurement/queue')
            ->assertOk()
            ->assertJsonPath('data.summary.total_to_buy_lines', 1)
            ->assertJsonPath('data.items.0.order_item_id', $itemB->id);
    }
}
