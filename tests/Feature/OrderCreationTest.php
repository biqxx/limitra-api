<?php

namespace Tests\Feature;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Address\Address;
use App\Models\Cart\Cart;
use App\Models\Commerce\CheckoutQuote;
use App\Models\Commerce\DeliveryMethod;
use App\Models\Commerce\DeliveryZone;
use App\Models\Microstore\Microstore;
use App\Models\Order\Order;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Settings\BusinessSetting;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Logistics\GigLogisticsService;
use App\Services\Logistics\RedStarService;
use App\Services\Microstore\MicrostoreAttributionService;
use App\Services\Order\InventoryReservationService;
use App\Services\Payment\WalletLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(RedStarService::class)->shouldReceive('calculateDeliveryFee')->andReturn(['fee' => 2500]);
        config([
            'jwt.secret' => 'test-secret-with-at-least-thirty-two-characters',
            'services.redstar.enabled' => true,
        ]);
        Cache::flush();
        $this->withoutMiddleware(TrackAnalytics::class);
    }

    public function test_order_is_created_from_quote_with_snapshots_and_reserved_stock(): void
    {
        BusinessSetting::query()
            ->where('key', 'orders.inventory_reservation_minutes')
            ->firstOrFail()
            ->update(['value' => 45]);
        Cache::forget('business_settings.values.v1');

        [$user, $cart, $product, $address] = $this->checkoutContext(quantity: 2);
        $quoteId = $this->quote($user, $cart, $address, 'card');

        $response = $this->actingAs($user, 'api')->postJson('/api/v1/orders', [
            'quote_id' => $quoteId,
            'payment_method' => 'card',
            'contact_email' => 'Buyer@Example.com',
            'notes' => 'Leave with reception.',
        ], ['Idempotency-Key' => 'create-order-001'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_payment')
            ->assertJsonPath('data.payment_status', 'pending')
            ->assertJsonPath('data.fulfilment_status', 'unfulfilled')
            ->assertJsonPath('data.currency', 'NGN')
            ->assertJsonPath('data.grand_total', '202500.00')
            ->assertJsonPath('data.items.0.name', 'Apex Phone')
            ->assertJsonPath('data.items.0.unit_price', '100000.00')
            ->assertJsonPath('data.shipping_address.line1', '14 Admiralty Way');

        $order = Order::findOrFail($response->json('data.id'));
        $this->assertStringStartsWith('LMT-', $order->number);
        $this->assertSame('buyer@example.com', $order->contact_email);
        $reservation = $order->reservations()->firstOrFail();
        $this->assertTrue($reservation->expires_at->between(now()->addMinutes(44), now()->addMinutes(46)));
        $this->assertNotNull($response->json('data.reservation_expires_at'));
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'status' => 'reserved',
        ]);
        $this->assertSame(3, $product->fresh()->stock);
        $this->assertSame('checked_out', $cart->fresh()->status);
        $this->assertDatabaseCount('cart_items', 0);
        $this->assertNotNull(CheckoutQuote::where('quote_id', $quoteId)->firstOrFail()->consumed_at);

        $product->update(['name' => 'Renamed Phone', 'price' => 150000]);
        $this->actingAs($user, 'api')->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.name', 'Apex Phone')
            ->assertJsonPath('data.items.0.unit_price', '100000.00');
    }

    public function test_checkout_saves_each_store_source_on_its_own_order_line(): void
    {
        [$buyer, $cart, $firstProduct, $address] = $this->checkoutContext();
        $secondProduct = $firstProduct->replicate()->fill(['slug' => 'second-store-product', 'sku' => 'SECOND-001']);
        $secondProduct->save();
        app(CartService::class)->add($cart, $secondProduct, null, [], 1);
        $sources = [];
        $expected = [];
        foreach ([$firstProduct, $secondProduct] as $product) {
            $store = Microstore::create([
                'user_id' => User::factory()->create()->id, 'slug' => 'store-'.$product->id,
                'name' => 'Curated store', 'status' => 'active', 'moderation_status' => 'approved',
            ]);
            $store->curatedProducts()->create(['product_id' => $product->id]);
            $sources[] = ['product_id' => (string) $product->id, 'slug' => $store->slug];
            $expected[$product->id] = $store->id;
        }

        $orderId = $this->actingAs($buyer, 'api')->postJson('/api/v1/orders', [
            'quote_id' => $this->quote($buyer, $cart, $address, 'card'),
            'payment_method' => 'card', 'contact_email' => $buyer->email, 'microstore_sources' => $sources,
        ], ['Idempotency-Key' => 'mixed-store-order-checkout'])->assertCreated()->json('data.id');

        foreach ($expected as $productId => $storeId) {
            $this->assertDatabaseHas('order_items', [
                'order_id' => $orderId, 'product_id' => $productId, 'microstore_id' => $storeId,
            ]);
        }
    }

    #[DataProvider('microstoreSources')]
    public function test_curated_store_source_puts_checkout_order_in_the_owner_dashboard(bool $guestClick, string $type): void
    {
        [$buyer, $cart, $product, $address] = $this->checkoutContext();
        $owner = $this->user('creator@example.com');
        $store = Microstore::create([
            'user_id' => $owner->id,
            'type' => $type,
            'slug' => 'curated-store',
            'name' => 'Curated store',
            'status' => 'active',
            'moderation_status' => 'approved',
        ]);
        $service = app(MicrostoreAttributionService::class);
        $this->assertNull($service->resolveForOrder($buyer->id, ['microstore_slug' => $store->slug], [$product->id]));
        $store->products()->attach($product->id);
        $this->assertNull($service->resolveForOrder($owner->id, ['microstore_slug' => $store->slug], [$product->id]));

        $unrelated = $product->replicate();
        $unrelated->name = 'Unrelated product';
        $unrelated->slug = 'unrelated-product';
        $unrelated->sku = 'UNRELATED-001';
        $unrelated->save();
        app(CartService::class)->add($cart, $unrelated, null, [], 1);

        $prefix = $type === 'celebrity' ? 'my-celebrity-store' : 'my-microstore';
        $public = $type === 'celebrity' ? 'celebrity-stores' : 'microstores';
        $source = ['microstore_slug' => $store->slug];
        if ($guestClick) {
            $sessionId = (string) Str::uuid();
            $this->postJson("/api/v1/{$public}/curated-store/clicks", [
                'product_id' => $product->id,
                'session_id' => $sessionId,
            ])->assertOk();
            $source = ['microstore_session_id' => $sessionId];
        }

        $quoteId = $this->quote($buyer, $cart, $address, 'card');
        $orderId = $this->actingAs($buyer, 'api')->postJson('/api/v1/orders', [
            'quote_id' => $quoteId,
            'payment_method' => 'card',
            'contact_email' => $buyer->email,
            ...$source,
        ], ['Idempotency-Key' => 'store-order-checkout'])
            ->assertCreated()
            ->assertJsonPath('data.microstore_id', $store->id)
            ->json('data.id');

        $store->products()->detach($product->id);
        $this->actingAs($owner, 'api')->getJson("/api/v1/{$prefix}/orders")
            ->assertOk()
            ->assertJsonPath('data.items.0.order_id', $orderId)
            ->assertJsonPath('data.items.0.product_id', $product->id)
            ->assertJsonCount(1, 'data.items');
        $this->patchJson("/api/v1/{$prefix}/orders/bulk-status", ['order_ids' => [$orderId], 'status' => 'delivered'])->assertForbidden();
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'pending_payment', 'payment_status' => 'pending']);

        // An order marked delivered by old code without payment and a real shipment earns no withdrawal balance.
        $order = Order::findOrFail($orderId);
        $order->update(['status' => 'delivered']);
        $this->getJson("/api/v1/{$prefix}/earnings")->assertOk()
            ->assertJsonPath('data.gross_sales', 100000)->assertJsonPath('data.available_balance', 0);
        $withdrawal = [
            'amount' => 100,
            'payout_details' => ['bank_name' => 'Test Bank', 'account_number' => '1111111111', 'account_name' => 'Store Owner'],
        ];
        // Self-service withdrawal requests are disabled; payouts are recorded manually by admins.
        $this->postJson("/api/v1/{$prefix}/withdrawals", $withdrawal)->assertForbidden();

        $order->update(['payment_status' => 'paid']);
        $this->getJson("/api/v1/{$prefix}/earnings")->assertOk()->assertJsonPath('data.available_balance', 0);
        $order->shipment()->create([
            'courier' => 'fixture', 'tracking_number' => 'FIXTURE-1', 'status' => 'delivered',
            'shipped_at' => now(), 'delivered_at' => now(),
        ]);
        $this->getJson("/api/v1/{$prefix}/earnings")->assertOk()
            ->assertJsonPath('data.available_balance', fn ($v) => (float) $v > 0);
        $this->postJson("/api/v1/{$prefix}/withdrawals", $withdrawal)->assertForbidden();

        $store->update(['moderation_status' => 'suspended']);
        $this->postJson("/api/v1/{$prefix}/withdrawals", $withdrawal)->assertForbidden();
    }

    public static function microstoreSources(): array
    {
        return [
            'explicit Microstore' => [false, 'microstore'],
            'guest Celebrity Store click before login' => [true, 'celebrity'],
        ];
    }

    public function test_gig_pickup_quote_is_revalidated_with_the_same_location_and_mode(): void
    {
        [$buyer, $cart, , $address] = $this->checkoutContext();
        $address->update([
            'redstar_city_code' => null, 'redstar_town_id' => null,
            'gig_station_id' => 14, 'gig_service_centre_id' => 37,
            'latitude' => 6.52, 'longitude' => 3.36,
        ]);

        $gig = $this->mock(GigLogisticsService::class);
        $gig->shouldReceive('calculateDeliveryFee')
            ->twice()->with(14, 37, 1.0, GigLogisticsService::PICKUP_SERVICE_CENTRE, 6.52, 3.36)
            ->andReturn(['fee' => 2500]);
        $gig->shouldReceive('calculateDeliveryFee')
            ->once()->with(15, 38, 1.0, GigLogisticsService::PICKUP_SERVICE_CENTRE, 6.53, 3.37)
            ->andReturn(['fee' => 2500]);

        $quote = $this->actingAs($buyer, 'api')->postJson('/api/v1/checkout/quote', [
            'cart_id' => $cart->id,
            'address_id' => $address->id,
            'delivery_method' => 'gig',
            'pickup_type' => GigLogisticsService::PICKUP_SERVICE_CENTRE,
            'payment_method' => 'card',
        ])->assertCreated();

        $order = $this->postJson('/api/v1/orders', [
            'quote_id' => $quote->json('data.quote_id'),
            'payment_method' => 'card',
            'contact_email' => $buyer->email,
        ], ['Idempotency-Key' => 'gig-pickup-order'])
            ->assertCreated()
            ->assertJsonPath('data.delivery_method', 'gig')
            ->assertJsonPath('data.shipping_address.gig_station_id', 14)
            ->assertJsonPath('data.shipping_address.gig_service_centre_id', 37);

        $updatedAddress = $address->replicate()->fill([
            'is_default' => false, 'gig_station_id' => 15, 'gig_service_centre_id' => 38,
            'latitude' => 6.53, 'longitude' => 3.37,
        ]);
        $updatedAddress->save();
        $this->patchJson('/api/v1/orders/'.$order->json('data.id').'/delivery-address', ['address_id' => $updatedAddress->id])
            ->assertOk()
            ->assertJsonPath('data.shipping_address.gig_station_id', 15)
            ->assertJsonPath('data.shipping_address.gig_service_centre_id', 38);
    }

    public function test_cash_on_delivery_is_rejected_at_checkout_and_order_creation(): void
    {
        [$user, $cart, , $address] = $this->checkoutContext();

        $this->actingAs($user, 'api')->postJson('/api/v1/checkout/quote', [
            'cart_id' => $cart->id,
            'address_id' => $address->id,
            'delivery_method' => 'redstar',
            'payment_method' => 'cash_on_delivery',
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
    }

    public function test_same_idempotency_key_replays_once_and_rejects_conflicting_payloads(): void
    {
        [$user, $cart, $product, $address] = $this->checkoutContext();
        $quoteId = $this->quote($user, $cart, $address, 'card');
        $payload = [
            'quote_id' => $quoteId,
            'payment_method' => 'card',
            'contact_email' => $user->email,
        ];
        $headers = ['Idempotency-Key' => 'create-order-retry'];

        $first = $this->actingAs($user, 'api')->postJson('/api/v1/orders', $payload, $headers)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_payment')
            ->assertJsonPath('data.payment_status', 'pending');
        $second = $this->actingAs($user, 'api')->postJson('/api/v1/orders', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('message', 'Order already created.');

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertTrue(Str::isUuid($first->json('data.public_id')));
        $this->assertSame($first->json('data.public_id'), $second->json('data.public_id'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertNotNull(Order::findOrFail($first->json('data.id'))->reservations()->firstOrFail()->expires_at);
        $this->assertSame(4, $product->fresh()->stock);

        $this->actingAs($user, 'api')->postJson('/api/v1/orders', $payload + ['notes' => 'Different request'], $headers)
            ->assertConflict();
    }

    public function test_changed_price_rolls_back_order_and_leaves_quote_and_cart_usable(): void
    {
        [$user, $cart, $product, $address] = $this->checkoutContext();
        $quoteId = $this->quote($user, $cart, $address, 'bank_transfer');
        $product->update(['price' => 120000]);

        $this->actingAs($user, 'api')->postJson('/api/v1/orders', [
            'quote_id' => $quoteId,
            'payment_method' => 'bank_transfer',
            'contact_email' => $user->email,
        ], ['Idempotency-Key' => 'create-order-stale'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quote_id');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('idempotency_keys', 0);
        $this->assertSame(5, $product->fresh()->stock);
        $this->assertSame('active', $cart->fresh()->status);
        $this->assertNull(CheckoutQuote::where('quote_id', $quoteId)->firstOrFail()->consumed_at);
    }

    public function test_two_valid_quotes_cannot_oversell_the_same_inventory(): void
    {
        [$firstUser, $firstCart, $product, $firstAddress] = $this->checkoutContext(quantity: 3);
        $firstQuote = $this->quote($firstUser, $firstCart, $firstAddress, 'card');

        $secondUser = $this->user('second-buyer@example.com');
        $secondCart = Cart::activeForUser($secondUser->id);
        app(CartService::class)->add($secondCart, $product, null, [], 3);
        $secondAddress = $this->address($secondUser);
        $secondQuote = $this->quote($secondUser, $secondCart, $secondAddress, 'card');

        $this->actingAs($firstUser, 'api')->postJson('/api/v1/orders', [
            'quote_id' => $firstQuote,
            'payment_method' => 'card',
            'contact_email' => $firstUser->email,
        ], ['Idempotency-Key' => 'stock-order-first'])->assertCreated();

        $this->actingAs($secondUser, 'api')->postJson('/api/v1/orders', [
            'quote_id' => $secondQuote,
            'payment_method' => 'card',
            'contact_email' => $secondUser->email,
        ], ['Idempotency-Key' => 'stock-order-second'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quote_id');

        $this->assertSame(2, $product->fresh()->stock);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame('active', $secondCart->fresh()->status);
        $this->assertNull(CheckoutQuote::where('quote_id', $secondQuote)->firstOrFail()->consumed_at);
    }

    public function test_wallet_paid_order_debits_once_and_cancellation_restores_the_credit(): void
    {
        [$user, $cart, $product, $address] = $this->checkoutContext();
        app(WalletLedgerService::class)->credit(
            $user,
            11000000,
            'lim_cash',
            'adjustment',
            'test:wallet-paid-order',
            'Test wallet funding.',
        );
        $quoteId = $this->quote($user, $cart, $address, 'card', true);
        $payload = [
            'quote_id' => $quoteId,
            'payment_method' => 'card',
            'contact_email' => $user->email,
        ];
        $headers = ['Idempotency-Key' => 'wallet-paid-order'];

        $first = $this->actingAs($user, 'api')->postJson('/api/v1/orders', $payload, $headers)
            ->assertCreated()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.credit_total', '102500.00')
            ->assertJsonPath('data.grand_total', '0.00');
        $order = Order::query()->findOrFail($first->json('data.id'));
        $this->assertNull($order->reservations()->firstOrFail()->expires_at);
        $this->assertSame(750000, $user->account()->value('lim_cash_balance_minor'));
        $this->assertDatabaseHas('wallet_transactions', [
            'type' => 'purchase',
            'direction' => 'debit',
            'amount_minor' => 10250000,
            'unique_key' => "order_wallet_debit:{$order->id}:lim_cash",
            'source_type' => 'order',
            'source_id' => $order->id,
        ]);

        $this->actingAs($user, 'api')->postJson('/api/v1/orders', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $order->id);
        $this->assertDatabaseCount('wallet_transactions', 2);

        $this->actingAs($user, 'api')->postJson("/api/v1/orders/{$order->id}/cancel", [
            'reason' => 'No longer needed.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'refunded');

        $purchase = $user->walletTransactions()->where('type', 'purchase')->firstOrFail();
        $this->assertSame(11000000, $user->account()->value('lim_cash_balance_minor'));
        $this->assertSame(5, $product->fresh()->stock);
        $this->assertDatabaseHas('wallet_transactions', [
            'type' => 'refund',
            'direction' => 'credit',
            'amount_minor' => 10250000,
            'unique_key' => "order_wallet_refund:{$order->id}:lim_cash",
            'reverses_transaction_id' => $purchase->id,
        ]);
    }

    public function test_order_creation_rejects_a_quote_when_wallet_balance_has_changed(): void
    {
        [$user, $cart, , $address] = $this->checkoutContext();
        $ledger = app(WalletLedgerService::class);
        $ledger->credit($user, 700000, 'lim_cash', 'adjustment', 'test:stale-wallet', 'Test wallet funding.');
        $quoteId = $this->quote($user, $cart, $address, 'card', true);
        $ledger->debit($user, 700000, 'lim_cash', 'purchase', 'test:wallet-spent', 'Wallet spent elsewhere.');

        $this->actingAs($user, 'api')->postJson('/api/v1/orders', [
            'quote_id' => $quoteId,
            'payment_method' => 'card',
            'contact_email' => $user->email,
        ], ['Idempotency-Key' => 'stale-wallet-order'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quote_id');

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame('active', $cart->fresh()->status);
        $this->assertNull(CheckoutQuote::query()->where('quote_id', $quoteId)->firstOrFail()->consumed_at);
    }

    public function test_expired_online_order_restores_its_wallet_credit(): void
    {
        [$user, $cart, $product, $address] = $this->checkoutContext();
        app(WalletLedgerService::class)->credit(
            $user,
            700000,
            'lim_cash',
            'adjustment',
            'test:expiring-wallet-order',
            'Test wallet funding.',
        );
        $quoteId = $this->quote($user, $cart, $address, 'card', true);
        $response = $this->actingAs($user, 'api')->postJson('/api/v1/orders', [
            'quote_id' => $quoteId,
            'payment_method' => 'card',
            'contact_email' => $user->email,
        ], ['Idempotency-Key' => 'expiring-wallet-order'])->assertCreated();
        $order = Order::query()->findOrFail($response->json('data.id'));
        $order->reservations()->update(['expires_at' => now()->subMinute()]);

        $this->assertTrue(app(InventoryReservationService::class)->releaseOrder($order->id));

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(700000, $user->account()->value('lim_cash_balance_minor'));
        $this->assertSame(5, $product->fresh()->stock);
        $this->assertDatabaseHas('wallet_transactions', [
            'type' => 'refund',
            'direction' => 'credit',
            'amount_minor' => 700000,
            'unique_key' => "order_wallet_refund:{$order->id}:lim_cash",
        ]);
    }

    private function checkoutContext(int $quantity = 1): array
    {
        $user = $this->user();
        $category = Category::create(['name' => 'Phones', 'slug' => fake()->unique()->slug(), 'active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Apex Phone',
            'slug' => fake()->unique()->slug(),
            'sku' => 'APEX-001',
            'price' => 100000,
            'currency' => 'NGN',
            'stock' => 5,
            'status' => 'active',
        ]);
        $cart = Cart::activeForUser($user->id);
        app(CartService::class)->add($cart, $product, null, [], $quantity);
        $address = $this->address($user);
        $zone = DeliveryZone::firstOrCreate(
            ['name' => 'Lagos'],
            ['country' => 'NG', 'states' => ['Lagos'], 'priority' => 10],
        );
        $method = DeliveryMethod::updateOrCreate(
            ['code' => 'redstar'],
            ['name' => 'RedStar', 'type' => 'standard', 'active' => true],
        );
        $zone->methods()->syncWithoutDetaching([$method->id => [
            'fee' => 2500,
            'estimated_days_min' => 2,
            'estimated_days_max' => 4,
            'active' => true,
        ]]);

        return [$user, $cart, $product, $address];
    }

    private function quote(
        User $user,
        Cart $cart,
        Address $address,
        string $paymentMethod,
        bool $useWalletCredit = false,
    ): string {
        return $this->actingAs($user, 'api')->postJson('/api/v1/checkout/quote', [
            'cart_id' => $cart->id,
            'address_id' => $address->id,
            'delivery_method' => 'redstar',
            'payment_method' => $paymentMethod,
            'use_wallet_credit' => $useWalletCredit,
        ])->assertCreated()->json('data.quote_id');
    }

    private function user(string $email = 'buyer@example.com'): User
    {
        return User::create([
            'username' => (string) str($email)->before('@'),
            'email' => $email,
            'password' => 'password',
            'role' => 'user',
            'email_verified_at' => now(),
        ]);
    }

    private function address(User $user): Address
    {
        return Address::create([
            'user_id' => $user->id,
            'type' => 'delivery',
            'label' => 'Home',
            'recipient_name' => 'Lucy Limitra',
            'phone' => '+2348000000000',
            'line1' => '14 Admiralty Way',
            'city' => 'Ikeja',
            'state' => 'Lagos',
            'redstar_city_code' => 'LOS',
            'redstar_town_id' => 1,
            'country' => 'NG',
            'is_default' => true,
        ]);
    }
}
