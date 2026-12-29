<?php

namespace Tests\Feature;

use App\Jobs\ProcessPaymentWebhook;
use App\Models\Order\Order;
use App\Models\Payment\Payment;
use App\Models\Payment\WalletDeposit;
use App\Models\User;
use App\Services\Payment\WalletLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class PaymentRealtimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_socket_config_returns_null_when_reverb_is_not_configured(): void
    {
        config([
            'broadcasting.connections.reverb.key' => null,
            'broadcasting.connections.reverb.public_url' => null,
        ]);

        $user = User::factory()->create();

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/payments/socket')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_socket_config_and_auth_restrict_private_channel_to_owner(): void
    {
        config([
            'broadcasting.connections.reverb.key' => 'reverb-test-key',
            'broadcasting.connections.reverb.public_url' => 'https://api.limitra.com.ng',
        ]);

        $owner = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($owner, 'api')
            ->getJson('/api/v1/payments/socket')
            ->assertOk()
            ->assertJsonPath('data.key', 'reverb-test-key')
            ->assertJsonPath('data.url', 'https://api.limitra.com.ng')
            ->assertJsonPath('data.channel', "private-user-payments.{$owner->id}");

        $reverb = Mockery::mock();
        $reverb->shouldReceive('validAuthenticationResponse')
            ->once()
            ->andReturn(['auth' => 'reverb-test-key:sig']);
        Broadcast::shouldReceive('connection')
            ->with('reverb')
            ->andReturn($reverb);

        $this->actingAs($owner, 'api')
            ->postJson('/api/v1/payments/socket/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-user-payments.{$owner->id}",
            ])
            ->assertOk()
            ->assertJsonPath('data.auth', 'reverb-test-key:sig');

        $this->actingAs($owner, 'api')
            ->postJson('/api/v1/payments/socket/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-user-payments.{$other->id}",
            ])
            ->assertForbidden();
    }

    public function test_paystack_order_webhook_settles_and_broadcasts_payment_updated(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_test_realtime_secret',
            'broadcasting.connections.reverb.key' => 'reverb-test-key',
            'broadcasting.connections.reverb.public_url' => 'https://api.limitra.com.ng',
        ]);

        Queue::fake();

        $user = User::factory()->create();
        $order = Order::create([
            'user_id' => $user->id,
            'number' => 'LMT-RT-ORDER-1',
            'currency' => 'NGN',
            'subtotal' => 15000,
            'shipping_total' => 2500,
            'grand_total' => 17500,
            'total_amount' => 17500,
            'status' => 'pending_payment',
            'payment_status' => 'unpaid',
            'fulfilment_status' => 'unfulfilled',
            'payment_method' => 'bank_transfer',
            'contact_email' => $user->email,
            'delivery_method' => 'gig',
            'shipping_address' => [
                'recipient_name' => 'Buyer',
                'phone' => '08012345678',
                'line1' => '14 Admiralty Way',
                'city' => 'Lekki',
                'state' => 'Lagos',
                'country' => 'NG',
            ],
        ]);
        Payment::create([
            'order_id' => $order->id,
            'user_id' => $user->id,
            'provider' => 'paystack',
            'method' => 'bank_transfer',
            'reference' => 'LMT-PAY-RT-1',
            'status' => 'pending',
            'currency' => 'NGN',
            'amount' => 17500,
            'amount_minor' => 1750000,
            'customer_email' => $user->email,
        ]);

        $reverb = Mockery::mock();
        $reverb->shouldReceive('broadcast')
            ->once()
            ->withArgs(function (array $channels, string $event, array $payload) use ($user, $order): bool {
                return $channels === ["private-user-payments.{$user->id}"]
                    && $event === 'payment.updated'
                    && ($payload['kind'] ?? null) === 'order'
                    && ($payload['order_id'] ?? null) === $order->id
                    && ($payload['reference'] ?? null) === 'LMT-PAY-RT-1'
                    && ($payload['status'] ?? null) === 'succeeded';
            });
        Broadcast::shouldReceive('connection')
            ->with('reverb')
            ->andReturn($reverb);

        $raw = json_encode([
            'event' => 'charge.success',
            'data' => [
                'id' => 987654,
                'status' => 'success',
                'reference' => 'LMT-PAY-RT-1',
                'amount' => 1750000,
                'currency' => 'NGN',
                'channel' => 'bank_transfer',
                'customer' => ['email' => $user->email],
            ],
        ], JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha512', $raw, 'sk_test_realtime_secret');

        $this->call(
            'POST',
            '/api/v1/webhooks/payments/paystack',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $sig],
            $raw,
        )->assertOk();

        $webhook = \App\Models\Payment\PaymentWebhook::firstOrFail();
        app()->call([new ProcessPaymentWebhook($webhook->id), 'handle']);

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_paystack_wallet_deposit_webhook_credits_and_broadcasts_payment_updated(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_test_realtime_secret',
            'broadcasting.connections.reverb.key' => 'reverb-test-key',
            'broadcasting.connections.reverb.public_url' => 'https://api.limitra.com.ng',
        ]);

        Queue::fake();

        $user = User::factory()->create();
        $account = app(WalletLedgerService::class)->accountFor($user);
        WalletDeposit::create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'reference' => 'WLT-DEP-RT123456',
            'amount_minor' => 500000,
            'currency' => 'NGN',
            'status' => 'pending',
            'method' => 'bank_transfer',
            'expires_at' => now()->addHour(),
        ]);

        $reverb = Mockery::mock();
        $reverb->shouldReceive('broadcast')
            ->once()
            ->withArgs(function (array $channels, string $event, array $payload) use ($user): bool {
                return $channels === ["private-user-payments.{$user->id}"]
                    && $event === 'payment.updated'
                    && ($payload['kind'] ?? null) === 'deposit'
                    && ($payload['reference'] ?? null) === 'WLT-DEP-RT123456'
                    && ($payload['status'] ?? null) === 'completed'
                    && ($payload['amount'] ?? null) === 5000.0;
            });
        Broadcast::shouldReceive('connection')
            ->with('reverb')
            ->andReturn($reverb);

        $raw = json_encode([
            'event' => 'charge.success',
            'data' => [
                'id' => 112233,
                'status' => 'success',
                'reference' => 'WLT-DEP-RT123456',
                'amount' => 500000,
                'currency' => 'NGN',
                'metadata' => [
                    'user_id' => $user->id,
                    'account_id' => $account->id,
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha512', $raw, 'sk_test_realtime_secret');

        $this->call(
            'POST',
            '/api/v1/webhooks/payments/paystack',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $sig],
            $raw,
        )->assertOk();

        $webhook = \App\Models\Payment\PaymentWebhook::firstOrFail();
        app()->call([new ProcessPaymentWebhook($webhook->id), 'handle']);

        $this->assertDatabaseHas('wallet_deposits', [
            'reference' => 'WLT-DEP-RT123456',
            'status' => 'completed',
        ]);
    }
}
