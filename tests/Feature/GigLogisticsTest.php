<?php

namespace Tests\Feature;

use App\Exceptions\GigLogisticsException;
use App\Jobs\EnsureOrderGigBookingJob;
use App\Models\Order\Order;
use App\Models\Payment\Payment;
use App\Models\Product\Product;
use App\Models\User;
use App\Notifications\GigBookingRetryRequiredNotification;
use App\Services\Commerce\DeliveryService;
use App\Services\Logistics\GigLogisticsService;
use App\Services\Logistics\GigShipmentService;
use App\Services\Logistics\RedStarService;
use App\Services\Payment\PaymentSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GigLogisticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_lists_eligible_carriers_and_gig_modes_independently(): void
    {
        config(['services.redstar.enabled' => true]);
        $gig = $this->mock(GigLogisticsService::class);
        $gig->shouldReceive('calculateDeliveryFee')->with(14, 37, 1.0, 0, null, null)->twice()->andReturn(['fee' => 3000]);
        $gig->shouldReceive('calculateDeliveryFee')->with(14, 37, 1.0, 1, null, null)->twice()->andReturn(['fee' => 2000]);
        $redStar = $this->mock(RedStarService::class);
        $redStar->shouldReceive('calculateDeliveryFee')->with('LOS', 10, 1.0, null)->once()->andReturn(['fee' => 4500]);
        $redStar->shouldReceive('calculateDeliveryFee')->with('LOS', 10, 1.0, null)->once()->andThrow(new GigLogisticsException('Carrier unavailable.'));

        $service = app(DeliveryService::class);
        $lookup = fn () => $service->optionsForSubtotal(
            5000, 'NGN', 'NG', 'Lagos', 'Ikeja', 14, 37, 1.0, redStarCityCode: 'LOS', redStarTownId: 10,
        );
        $options = $lookup();
        $this->assertSame(['gig', 'redstar', 'gig'], array_column($options, 'code'));
        $this->assertSame([0, null, 1], array_column($options, 'pickup_type'));
        $this->assertSame([0, 1], array_column($lookup(), 'pickup_type'));
    }

    public function test_invalid_carrier_prices_are_not_cached_as_free_delivery(): void
    {
        config([
            'services.gig.base_url' => 'https://gig.test',
            'services.gig.email' => 'test@example.test',
            'services.gig.password' => 'test-fixture-password',
        ]);
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake([
            'gig.test/login' => Http::response(['data' => ['access-token' => 'test-token']]),
            'gig.test/localstations/get' => Http::response(['data' => [['StationId' => 14, 'StationName' => 'Lagos']]]),
            'gig.test/servicecentresbystation*' => Http::response(['data' => [[
                'ServiceCentreId' => 37, 'ServiceCentreName' => 'Ikeja', 'Latitude' => 6.52, 'Longitude' => 3.36,
            ]]]),
            'gig.test/price/v3' => Http::sequence()
                ->push(['data' => []])
                ->push(['data' => ['GrandTotal' => 2500]]),
        ]);

        $gig = app(GigLogisticsService::class);
        try {
            $gig->calculateDeliveryFee(14, 37, pickupOptions: GigLogisticsService::PICKUP_SERVICE_CENTRE);
            $this->fail('A missing price must not become free shipping.');
        } catch (GigLogisticsException $exception) {
            $this->assertStringContainsString('valid delivery price', $exception->getMessage());
        }

        $this->assertSame(2500.0, $gig->calculateDeliveryFee(14, 37, pickupOptions: GigLogisticsService::PICKUP_SERVICE_CENTRE)['fee']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/price/v3') && $request['PickUpOptions'] === 1);
    }

    public function test_corrupt_out_of_nigeria_coordinates_are_replaced_and_vehicle_type_scales_with_weight(): void
    {
        config([
            'services.gig.base_url' => 'https://gig.test',
            'services.gig.email' => 'test@example.test',
            'services.gig.password' => 'test-fixture-password',
            'services.gig.default_vehicle_type' => 1,
        ]);
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake([
            'gig.test/login' => Http::response(['data' => ['access-token' => 'test-token']]),
            'gig.test/localstations/get' => Http::response(['data' => [
                ['StationId' => 3, 'StationName' => 'ABUJA', 'StationCode' => 'ABV'],
                ['StationId' => 11, 'StationName' => 'CALABAR', 'StationCode' => 'CAL'],
                ['StationId' => 10, 'StationName' => 'BAUCHI', 'StationCode' => 'BAU'],
            ]]),
            'gig.test/servicecentresbystation*' => Http::response(['data' => [
                ['ServiceCentreId' => 483, 'ServiceCentreName' => 'Wuse Germany', 'Latitude' => 51.0314, 'Longitude' => 13.7267],
                ['ServiceCentreId' => 40, 'ServiceCentreName' => 'Calabar Australia', 'Latitude' => -34.9018, 'Longitude' => 138.6424],
                ['ServiceCentreId' => 39, 'ServiceCentreName' => 'Bauchi Placeholder', 'Latitude' => 1.0, 'Longitude' => 1.0],
                ['ServiceCentreId' => 999, 'ServiceCentreName' => 'ZZTTEST1-HUB', 'Latitude' => 6.5, 'Longitude' => 3.3],
            ]]),
        ]);

        $gig = app(GigLogisticsService::class);
        $abuja = $gig->resolveLocation(3, 483);
        $calabar = $gig->resolveLocation(11, 40);
        $bauchi = $gig->resolveLocation(10, 39);

        $this->assertTrue(GigLogisticsService::isValidNigeriaCoordinate($abuja['latitude'], $abuja['longitude']));
        $this->assertTrue(GigLogisticsService::isValidNigeriaCoordinate($calabar['latitude'], $calabar['longitude']));
        $this->assertTrue(GigLogisticsService::isValidNigeriaCoordinate($bauchi['latitude'], $bauchi['longitude']));
        $this->assertFalse(GigLogisticsService::isValidNigeriaCoordinate(51.0314, 13.7267));
        $this->assertFalse(GigLogisticsService::isValidNigeriaCoordinate(1.0, 1.0));
        $this->assertSame([], array_filter($gig->serviceCentres(3), fn ($c) => $c['id'] === 999));

        $this->assertSame(GigLogisticsService::VEHICLE_BIKE, GigLogisticsService::vehicleTypeForWeight(1.0, 1));
        $this->assertSame(GigLogisticsService::VEHICLE_BIKE, GigLogisticsService::vehicleTypeForWeight(20.0, 1));
        $this->assertSame(GigLogisticsService::VEHICLE_CAR, GigLogisticsService::vehicleTypeForWeight(25.0, 1));
        $this->assertSame(GigLogisticsService::VEHICLE_VAN, GigLogisticsService::vehicleTypeForWeight(55.0, 1));
    }

    public function test_shipping_can_be_cancelled_and_rebooked_and_carrier_tracking_updates_order(): void
    {
        config(['services.gig.booking_enabled' => true]);
        $admin = User::factory()->admin()->create();
        $order = $this->paidOrder();
        $gig = $this->mock(GigLogisticsService::class);
        $gig->shouldReceive('isBookingEnabled')->andReturn(true);
        $gig->shouldReceive('resolveLocation')->twice()->andReturn(['latitude' => 6.52, 'longitude' => 3.36]);
        $gig->shouldReceive('login')->twice()->andReturn('test-token');
        $gig->shouldReceive('createPreshipment')->twice()->andReturn(
            ['data' => ['Waybill' => 'GIG-001']],
            ['data' => ['Waybill' => 'GIG-002']],
        );
        $gig->shouldReceive('cancelPreshipment')->once()->with('GIG-001', 'Cancelled by admin')->andReturn(['success' => true]);
        $gig->shouldReceive('trackShipment')->once()->with('GIG-002')->andReturn([
            'data' => [['MobileShipmentTrackings' => [['Code' => 'MAHD']]]],
        ]);

        $service = app(GigShipmentService::class);
        $this->assertSame('shipped', $service->dispatch($order, [], $admin->id)->status);
        $service->cancel($order, $admin->id);
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('cancelled', $order->shipment()->firstOrFail()->metadata['booking_status']);

        $this->assertSame('shipped', $service->dispatch($order->fresh(), [], $admin->id)->status);
        $this->artisan('gig:sync-shipments')->assertSuccessful();
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame('delivered', $order->shipment()->firstOrFail()->status);
        $this->assertDatabaseHas('tracking_events', ['status' => 'delivered', 'source' => 'carrier', 'created_by' => null]);
    }

    public function test_uncertain_booking_prevents_duplicate_carrier_requests(): void
    {
        config(['services.gig.booking_enabled' => true]);
        $admin = User::factory()->admin()->create();
        $order = $this->paidOrder();
        $gig = $this->mock(GigLogisticsService::class);
        $gig->shouldReceive('isBookingEnabled')->andReturn(true);
        $gig->shouldReceive('resolveLocation')->once()->andReturn(['latitude' => 6.52, 'longitude' => 3.36]);
        $gig->shouldReceive('login')->once()->andReturn('test-token');
        $gig->shouldReceive('createPreshipment')->once()->andThrow(new GigLogisticsException('Carrier timeout.'));
        $service = app(GigShipmentService::class);

        try {
            $service->dispatch($order, [], $admin->id);
            $this->fail('Carrier timeout expected.');
        } catch (GigLogisticsException) {
            $this->assertSame('booking', $order->shipment()->firstOrFail()->metadata['booking_status']);
        }

        $this->expectException(ValidationException::class);
        $service->dispatch($order->fresh(), [], $admin->id);
    }

    public function test_payment_confirms_order_without_gig_booking_when_paused_and_notifies_admins(): void
    {
        config(['services.gig.booking_enabled' => false]);
        Notification::fake();
        Http::preventStrayRequests();

        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();
        $order = Order::create([
            'user_id' => $customer->id, 'number' => 'LMT-GIG-PAUSED', 'currency' => 'NGN',
            'subtotal' => 25000, 'shipping_total' => 2500, 'grand_total' => 27500, 'total_amount' => 27500,
            'status' => 'pending_payment', 'payment_status' => 'unpaid', 'fulfilment_status' => 'unfulfilled',
            'payment_method' => 'bank_transfer', 'contact_email' => $customer->email, 'delivery_method' => 'gig',
            'shipping_address' => [
                'recipient_name' => 'Test Customer', 'phone' => '08012345678', 'line1' => '12 Allen Ave',
                'city' => 'Port Harcourt', 'state' => 'RIVERS', 'country' => 'NG',
                'gig_station_id' => 30, 'gig_service_centre_id' => 407,
            ],
        ]);
        $payment = Payment::create([
            'order_id' => $order->id, 'user_id' => $customer->id, 'provider' => 'paystack',
            'method' => 'bank_transfer', 'reference' => 'LMT-PAY-PAUSED-1', 'status' => 'pending',
            'currency' => 'NGN', 'amount' => 27500, 'amount_minor' => 2750000, 'customer_email' => $customer->email,
        ]);

        app(PaymentSettlementService::class)->apply($payment, [
            'id' => 12345,
            'status' => 'success',
            'reference' => 'LMT-PAY-PAUSED-1',
            'amount' => 2750000,
            'currency' => 'NGN',
            'channel' => 'bank_transfer',
            'customer' => ['email' => $customer->email],
        ]);

        (new EnsureOrderGigBookingJob($order->id))->handle(app(GigShipmentService::class));

        $fresh = $order->fresh('shipment');
        $this->assertSame('confirmed', $fresh->status);
        $this->assertSame('paid', $fresh->payment_status);
        $this->assertSame('pending_retry', data_get($fresh->shipment?->metadata, 'booking_status'));
        Notification::assertSentTo($admin, GigBookingRetryRequiredNotification::class);
    }

    public function test_gig_booking_failure_keeps_order_confirmed_and_notifies_admins(): void
    {
        config(['services.gig.booking_enabled' => true]);
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $order = $this->paidOrder();
        $gig = $this->mock(GigLogisticsService::class);
        $gig->shouldReceive('isBookingEnabled')->andReturn(true);
        $gig->shouldReceive('resolveLocation')->once()->andThrow(new GigLogisticsException('Account not registered (400)', 400));

        (new EnsureOrderGigBookingJob($order->id))->handle(app(GigShipmentService::class));

        $fresh = $order->fresh('shipment');
        $this->assertSame('confirmed', $fresh->status);
        $this->assertSame('paid', $fresh->payment_status);
        $this->assertSame('retry_required', data_get($fresh->shipment?->metadata, 'booking_status'));
        Notification::assertSentTo($admin, GigBookingRetryRequiredNotification::class);
    }

    private function paidOrder(): Order
    {
        $customer = User::factory()->create();

        $order = Order::create([
            'user_id' => $customer->id, 'number' => 'LMT-GIG-TEST', 'currency' => 'NGN',
            'subtotal' => 25000, 'shipping_total' => 2500, 'grand_total' => 27500, 'total_amount' => 27500,
            'status' => 'confirmed', 'payment_status' => 'paid', 'fulfilment_status' => 'unfulfilled',
            'payment_method' => 'card', 'contact_email' => $customer->email, 'delivery_method' => 'gig',
            'shipping_address' => [
                'recipient_name' => 'Test Customer', 'phone' => '08012345678', 'line1' => '12 Allen Ave',
                'city' => 'Ikeja', 'state' => 'Lagos', 'country' => 'NG', 'gig_station_id' => 14,
                'gig_service_centre_id' => 37,
            ],
        ]);
        $product = Product::factory()->create();
        $order->items()->create([
            'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => 1, 'unit_price' => 25000, 'price_at_purchase' => 25000, 'line_total' => 25000,
        ]);

        return $order;
    }
}
