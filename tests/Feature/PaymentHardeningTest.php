<?php

namespace Tests\Feature;

use App\Jobs\EnsureOrderGigBookingJob;
use App\Jobs\ProcessPaymentWebhook;
use App\Models\Address\Address;
use App\Models\Cart\Cart;
use App\Models\Commerce\DeliveryMethod;
use App\Models\Commerce\DeliveryZone;
use App\Models\Commerce\Promotion;
use App\Models\Order\Order;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentWebhook;
use App\Models\Payment\SavedCard;
use App\Models\Product\Product;
use App\Models\Settings\BusinessSetting;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Commerce\CheckoutQuoteService;
use App\Services\Logistics\GigLogisticsService;
use App\Services\Order\OrderCreationService;
use App\Services\Payment\PaymentSettlementService;
use App\Services\Payment\WalletLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PaymentHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake();
        config([
            'services.paystack.secret_key' => 'sk_test_hardening_secret',
            'services.paystack.base_url' => 'https://api.paystack.co',
            'services.paystack.webhook_allowed_ips' => [],
        ]);
        Cache::forget('business_settings.values.v1');
    }

    public function test_out_of_order_charge_failed_does_not_corrupt_succeeded_payment(): void
    {
        $user = User::factory()->create(['email' => 'paid@example.com']);
        $order = $this->createOrder($user, 'confirmed', 'paid', 'bank_transfer', 15000);
        $paidAt = now()->subMinutes(5)->startOfSecond();
        $payment = Payment::create([
            'order_id' => $order->id,
            'user_id' => $user->id,
            'provider' => 'paystack',
            'method' => 'bank_transfer',
            'reference' => 'LMT-OOO-1',
            'status' => 'succeeded',
            'currency' => 'NGN',
            'amount' => 15000,
            'amount_minor' => 1500000,
            'customer_email' => $user->email,
            'paid_at' => $paidAt,
        ]);

        app(PaymentSettlementService::class)->apply($payment, [
            'id' => 123,
            'status' => 'failed',
            'reference' => 'LMT-OOO-1',
            'amount' => 1500000,
            'currency' => 'NGN',
            'channel' => 'bank_transfer',
            'customer' => ['email' => $user->email],
        ]);

        $fresh = $payment->fresh();
        $this->assertSame('succeeded', $fresh->status);
        $this->assertNotNull($fresh->paid_at);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_zero_payable_wallet_and_promo_orders_confirm_and_dispatch_gig_booking(): void
    {
        $this->setupGigZone();
        $gig = $this->mock(GigLogisticsService::class);
        $gig->shouldReceive('calculateDeliveryFee')->andReturn(['fee' => 2500]);

        $user = User::factory()->create();
        $address = $this->createAddress($user);
        $product = Product::factory()->create(['price' => 10000, 'stock' => 10, 'status' => 'active', 'weight_kg' => 1.0]);

        // 1) 100% wallet-paid GIG order
        app(WalletLedgerService::class)->credit($user, 2000000, 'cash', 'deposit', 'seed-wallet-1', 'Test top-up');
        $cart1 = Cart::activeForUser($user->id);
        app(CartService::class)->add($cart1, $product, null, [], 1);

        $quote1 = app(CheckoutQuoteService::class)->create([
            'cart_id' => $cart1->id,
            'address_id' => $address->id,
            'delivery_method' => 'gig',
            'pickup_type' => 0,
            'payment_method' => 'card',
            'use_wallet_credit' => true,
        ], $user->id);

        $order1 = app(OrderCreationService::class)->create([
            'quote_id' => $quote1->quote_id,
            'payment_method' => 'card',
            'contact_email' => $user->email,
        ], $user->id, 'zero-wallet-gig')['order'];

        $this->assertSame('confirmed', $order1->status);
        $this->assertSame('paid', $order1->payment_status);
        Queue::assertPushed(EnsureOrderGigBookingJob::class, fn ($job) => $job->orderId === $order1->id);

        // 2) 100% promo + free shipping (₦0, wallet_credit = 0)
        Promotion::create([
            'code' => 'FREE100',
            'name' => 'Free Order',
            'type' => 'percentage',
            'value' => 100,
            'minimum_spend' => 0,
            'active' => true,
        ]);
        DeliveryZone::query()->first()->methods()->updateExistingPivot(
            DeliveryMethod::where('code', 'gig')->first()->id,
            ['free_shipping_threshold' => 0],
        );
        $cart2 = Cart::activeForUser($user->id);
        app(CartService::class)->add($cart2, $product, null, [], 1);
        $quote2 = app(CheckoutQuoteService::class)->create([
            'cart_id' => $cart2->id,
            'address_id' => $address->id,
            'delivery_method' => 'gig',
            'pickup_type' => 0,
            'payment_method' => 'card',
            'promotion_code' => 'FREE100',
        ], $user->id);
        $order2 = app(OrderCreationService::class)->create([
            'quote_id' => $quote2->quote_id,
            'payment_method' => 'card',
            'contact_email' => $user->email,
        ], $user->id, 'zero-promo-gig')['order'];

        $this->assertSame('confirmed', $order2->status);
        $this->assertSame('paid', $order2->payment_status);
        Queue::assertPushed(EnsureOrderGigBookingJob::class, fn ($job) => $job->orderId === $order2->id);
    }

    public function test_cancel_verifies_abandoned_paystack_payment_and_retry_allows_method_switch(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['price' => 15000, 'stock' => 4, 'status' => 'active']);
        $order = $this->createOrder($user, 'pending_payment', 'pending', 'bank_transfer', 15000);
        $order->reservations()->create([
            'product_id' => $product->id,
            'quantity' => 1,
            'status' => 'reserved',
            'expires_at' => now()->addMinutes(60),
        ]);
        $payment = Payment::create([
            'order_id' => $order->id,
            'user_id' => $user->id,
            'provider' => 'paystack',
            'method' => 'bank_transfer',
            'reference' => 'LMT-ABANDON-1',
            'status' => 'pending',
            'currency' => 'NGN',
            'amount' => 15000,
            'amount_minor' => 1500000,
            'customer_email' => $user->email,
        ]);

        Http::fake([
            'api.paystack.co/transaction/verify/LMT-ABANDON-1' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 555,
                    'status' => 'abandoned',
                    'reference' => 'LMT-ABANDON-1',
                    'amount' => 1500000,
                    'currency' => 'NGN',
                    'customer' => ['email' => $user->email],
                ],
            ]),
            'api.paystack.co/transaction/initialize' => function (ClientRequest $request) {
                $this->assertSame(['card'], $request->data()['channels']);

                return Http::response([
                    'status' => true,
                    'data' => [
                        'reference' => $request->data()['reference'],
                        'authorization_url' => 'https://checkout.paystack.com/newcard',
                        'access_code' => 'acc_new',
                    ],
                ]);
            },
        ]);

        // Cancel succeeds once Paystack confirms abandoned.
        $this->actingAs($user, 'api')
            ->postJson("/api/v1/orders/{$order->id}/cancel", ['reason' => 'Closed checkout'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('abandoned', $payment->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock);

        // Retry switching bank_transfer -> card on another pending order with a failed payment.
        $order2 = $this->createOrder($user, 'pending_payment', 'failed', 'bank_transfer', 15000);
        $failed = Payment::create([
            'order_id' => $order2->id,
            'user_id' => $user->id,
            'provider' => 'paystack',
            'method' => 'bank_transfer',
            'reference' => 'LMT-SWITCH-1',
            'status' => 'failed',
            'currency' => 'NGN',
            'amount' => 15000,
            'amount_minor' => 1500000,
            'customer_email' => $user->email,
        ]);

        $this->actingAs($user, 'api')
            ->postJson("/api/v1/payments/{$failed->id}/retry", [
                'method' => 'card',
                'callback_url' => 'https://limitra.com.ng/payment/callback',
            ], ['Idempotency-Key' => 'retry-switch-method-1'])
            ->assertCreated()
            ->assertJsonPath('data.method', 'card');

        $this->assertSame('card', $order2->fresh()->payment_method);
    }

    public function test_saved_card_uses_account_email_when_contact_email_differs(): void
    {
        $user = User::factory()->create(['email' => 'account@example.com']);
        $order = $this->createOrder($user, 'pending_payment', 'pending', 'card', 25000, 'alternate@example.com');
        $card = SavedCard::create([
            'user_id' => $user->id,
            'provider' => 'paystack',
            'authorization_code' => 'AUTH_saved_123',
            'signature' => 'SIG_saved_123',
            'brand' => 'visa',
            'last4' => '4242',
            'expiry_month' => 12,
            'expiry_year' => now()->year + 2,
            'reusable' => true,
            'is_default' => true,
        ]);

        Http::fake(function (ClientRequest $request) {
            $this->assertSame('account@example.com', $request->data()['email']);

            return Http::response([
                'status' => true,
                'data' => [
                    'id' => 777,
                    'status' => 'success',
                    'reference' => $request->data()['reference'],
                    'amount' => 2500000,
                    'currency' => 'NGN',
                    'channel' => 'card',
                    'customer' => ['email' => 'account@example.com'],
                ],
            ]);
        });

        $this->actingAs($user, 'api')
            ->postJson('/api/v1/payments/initialize', [
                'order_id' => $order->id,
                'method' => 'card',
                'callback_url' => 'https://limitra.com.ng/payment/callback',
                'saved_card_id' => $card->id,
            ], ['Idempotency-Key' => 'saved-card-diff-email'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'succeeded');

        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_webhook_enforces_ip_allowlist_and_live_domain(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_live_test_guard_key',
            'services.paystack.webhook_allowed_ips' => ['52.31.139.75'],
        ]);

        $rawTestDomain = json_encode([
            'event' => 'charge.success',
            'data' => ['domain' => 'test', 'reference' => 'LMT-TEST-1', 'amount' => 10000, 'currency' => 'NGN'],
        ], JSON_THROW_ON_ERROR);
        $sigTest = hash_hmac('sha512', $rawTestDomain, 'sk_live_test_guard_key');

        // Unlisted IP -> 403
        $this->call(
            'POST',
            '/api/v1/webhooks/payments/paystack',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.10', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $sigTest],
            $rawTestDomain,
        )->assertForbidden();

        // Listed IP with test domain under sk_live_ -> 400
        $this->call(
            'POST',
            '/api/v1/webhooks/payments/paystack',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '52.31.139.75', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $sigTest],
            $rawTestDomain,
        )->assertStatus(400);

        // Listed IP with live domain -> 200
        $rawLive = json_encode([
            'event' => 'charge.success',
            'data' => ['domain' => 'live', 'reference' => 'LMT-LIVE-1', 'amount' => 10000, 'currency' => 'NGN'],
        ], JSON_THROW_ON_ERROR);
        $sigLive = hash_hmac('sha512', $rawLive, 'sk_live_test_guard_key');

        $this->call(
            'POST',
            '/api/v1/webhooks/payments/paystack',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '52.31.139.75', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $sigLive],
            $rawLive,
        )->assertOk();
        $this->assertSame(1, PaymentWebhook::count());
    }

    public function test_bank_transfer_orders_get_minimum_60_minute_reservation(): void
    {
        BusinessSetting::query()->where('key', 'orders.inventory_reservation_minutes')->update(['value' => 30]);
        Cache::forget('business_settings.values.v1');

        $this->setupGigZone();
        $gig = $this->mock(GigLogisticsService::class);
        $gig->shouldReceive('calculateDeliveryFee')->andReturn(['fee' => 2500]);

        $user = User::factory()->create();
        $address = $this->createAddress($user);
        $product = Product::factory()->create(['price' => 10000, 'stock' => 10, 'status' => 'active', 'weight_kg' => 1.0]);
        $cart = Cart::activeForUser($user->id);
        app(CartService::class)->add($cart, $product, null, [], 1);

        $quote = app(CheckoutQuoteService::class)->create([
            'cart_id' => $cart->id,
            'address_id' => $address->id,
            'delivery_method' => 'gig',
            'pickup_type' => 0,
            'payment_method' => 'bank_transfer',
        ], $user->id);

        $order = app(OrderCreationService::class)->create([
            'quote_id' => $quote->quote_id,
            'payment_method' => 'bank_transfer',
            'contact_email' => $user->email,
        ], $user->id, 'bt-reservation-60m')['order'];

        $expiresAt = $order->reservations()->firstOrFail()->expires_at;
        $this->assertTrue($expiresAt->greaterThanOrEqualTo(now()->addMinutes(58)));
    }

    private function setupGigZone(): void
    {
        $zone = DeliveryZone::create([
            'name' => 'Nigeria',
            'country' => 'NG',
            'states' => null,
            'priority' => 1,
            'active' => true,
        ]);
        $method = DeliveryMethod::create([
            'code' => 'gig',
            'name' => 'GIG Logistics',
            'type' => 'standard',
            'active' => true,
        ]);
        $zone->methods()->attach($method->id, [
            'active' => true,
            'base_fee' => 0,
            'estimated_days_min' => 1,
            'estimated_days_max' => 4,
        ]);
    }

    private function createAddress(User $user): Address
    {
        return Address::create([
            'user_id' => $user->id,
            'type' => 'delivery',
            'recipient_name' => 'Test Buyer',
            'phone' => '08012345678',
            'line1' => '14 Admiralty Way',
            'city' => 'Lekki',
            'state' => 'Lagos',
            'country' => 'NG',
            'gig_station_id' => 4,
            'latitude' => 6.443052,
            'longitude' => 3.454312,
        ]);
    }

    private function createOrder(
        User $user,
        string $status,
        string $paymentStatus,
        string $method,
        float $total,
        ?string $contactEmail = null,
    ): Order {
        return Order::create([
            'user_id' => $user->id,
            'number' => 'LMT-HRD-'.strtoupper(uniqid()),
            'currency' => 'NGN',
            'subtotal' => $total,
            'shipping_total' => 0,
            'grand_total' => $total,
            'total_amount' => $total,
            'status' => $status,
            'payment_status' => $paymentStatus,
            'fulfilment_status' => 'unfulfilled',
            'payment_method' => $method,
            'contact_email' => $contactEmail ?? $user->email,
            'delivery_method' => 'gig',
            'shipping_address' => [
                'recipient_name' => 'Test Buyer',
                'phone' => '08012345678',
                'line1' => '14 Admiralty Way',
                'city' => 'Lekki',
                'state' => 'Lagos',
                'country' => 'NG',
            ],
        ]);
    }
}
