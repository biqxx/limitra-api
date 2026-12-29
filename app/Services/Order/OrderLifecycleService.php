<?php

namespace App\Services\Order;

use App\Models\Address\Address;
use App\Models\Cart\Cart;
use App\Models\Commerce\PromotionRedemption;
use App\Models\Order\Order;
use App\Models\Order\Shipment;
use App\Models\Product\Product;
use App\Models\Product\ProductVariant;
use App\Models\User;
use App\Notifications\OrderStatusUpdatedNotification;
use App\Services\AffiliateService;
use App\Services\Cart\CartService;
use App\Services\Commerce\DeliveryService;
use App\Services\Microstore\MicrostoreAttributionService;
use App\Services\Payment\PaymentSettlementService;
use App\Services\Payment\PaystackService;
use App\Services\Payment\WalletCheckoutService;
use App\Services\Referral\ReferralRewardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class OrderLifecycleService
{
    public function __construct(
        private readonly DeliveryService $delivery,
        private readonly CartService $carts,
        private readonly ReferralRewardService $referralRewards,
        private readonly WalletCheckoutService $walletCheckout,
        private readonly AffiliateService $affiliates,
        private readonly MicrostoreAttributionService $microstores,
    ) {}

    public function cancel(Order $order, int $userId, string $reason): Order
    {
        if ((int) $order->user_id === $userId
            && $order->status === 'pending_payment'
            && filled(config('services.paystack.secret_key'))) {
            $pendingPayments = $order->payments()
                ->where('provider', 'paystack')
                ->where('status', 'pending')
                ->get();

            foreach ($pendingPayments as $pendingPayment) {
                try {
                    $transaction = app(PaystackService::class)->verifyTransaction($pendingPayment->reference);
                    $providerStatus = strtolower((string) ($transaction['status'] ?? ''));
                    if (in_array($providerStatus, ['abandoned', 'failed', 'success'], true)) {
                        app(PaymentSettlementService::class)->apply($pendingPayment, $transaction);
                    }
                } catch (Throwable) {
                    // Keep payment pending so cancellation remains safely blocked when Paystack cannot confirm status.
                }
            }
        }

        return DB::transaction(function () use ($order, $userId, $reason) {
            $order = Order::whereKey($order->id)->where('user_id', $userId)->lockForUpdate()->firstOrFail();
            if ($order->status === 'cancelled') {
                return $order;
            }
            if (! in_array($order->status, ['pending_payment', 'confirmed'], true)) {
                $this->invalid('order', 'This order can no longer be cancelled.');
            }

            $shipment = $order->shipment()->first();
            if ($shipment && ! in_array(data_get($shipment->metadata, 'booking_status'), ['pending_retry', 'retry_required', 'rejected', 'cancelled'], true)) {
                $this->invalid('order', 'This order has a shipment or a pending carrier booking.');
            }

            $payments = $order->payments()->lockForUpdate()->get();
            $zeroPayableOrder = (float) $order->grand_total <= 0.0 && $payments->isEmpty();
            if (($order->payment_status === 'paid' && ! $zeroPayableOrder)
                || $payments->contains(fn ($payment) => in_array($payment->status, ['initializing', 'pending', 'succeeded'], true))) {
                $this->invalid('order', 'This order has an active or completed payment and requires a refund workflow.');
            }

            $reservations = $order->reservations()->where('status', 'reserved')->orderBy('id')->lockForUpdate()->get();
            $products = Product::whereIn('id', $reservations->pluck('product_id')->unique()->sort()->values())
                ->withTrashed()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $variantIds = $reservations->pluck('variant_id')->filter()->unique()->sort()->values();
            $variants = $variantIds->isEmpty()
                ? collect()
                : ProductVariant::whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($reservations as $reservation) {
                $stockModel = $reservation->variant_id
                    ? $variants->get($reservation->variant_id)
                    : $products->get($reservation->product_id);
                $stockModel?->increment('stock', $reservation->quantity);
                $reservation->update(['status' => 'released', 'released_at' => now()]);
            }

            PromotionRedemption::where('order_id', $order->id)->delete();
            $fromStatus = $order->status;
            $order->update([
                'status' => 'cancelled',
                'fulfilment_status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'cancellation_code' => 'customer_requested',
                'payment_status' => $zeroPayableOrder ? 'refunded' : $order->payment_status,
            ]);
            $this->walletCheckout->refundForOrder($order, 'customer_cancelled');
            $this->affiliates->reverseCommissionsForOrder($order, 'customer_cancelled');
            $this->microstores->reverseOrder($order, 'customer_cancelled');
            $order->statusEvents()->create([
                'from_status' => $fromStatus,
                'to_status' => 'cancelled',
                'note' => $reason,
                'source' => 'customer',
                'actor_id' => $userId,
            ]);

            $orderId = $order->id;
            $recipientId = $order->user_id;
            DB::afterCommit(static function () use ($orderId, $recipientId, $reason): void {
                User::find($recipientId)?->notify(new OrderStatusUpdatedNotification($orderId, 'cancelled', $reason));
            });

            return $order->fresh();
        }, 3);
    }

    public function updateDeliveryAddress(Order $order, Address $address, int $userId): Order
    {
        return DB::transaction(function () use ($order, $address, $userId) {
            $order = Order::whereKey($order->id)->where('user_id', $userId)->lockForUpdate()->firstOrFail();
            $address = Address::whereKey($address->id)->where('user_id', $userId)->firstOrFail();
            $shipment = $order->shipment()->first();
            if (! in_array($order->status, ['pending_payment', 'confirmed'], true)
                || ($shipment && ! in_array(data_get($shipment->metadata, 'booking_status'), ['pending_retry', 'retry_required', 'rejected', 'cancelled'], true))) {
                $this->invalid('address_id', 'The delivery address can no longer be changed.');
            }

            $option = collect($this->delivery->forOrderAddress($order, $address))->firstWhere('code', $order->delivery_method);
            if (! $option) {
                $this->invalid('address_id', 'The selected delivery method is unavailable for this address.');
            }

            $freeShipping = (bool) data_get($order->checkoutQuote?->promotion_snapshot, 'free_shipping', false);
            $expectedFee = $freeShipping ? 0 : (float) $option['fee'];
            if (! $this->sameMoney($expectedFee, $order->shipping_total)) {
                $this->invalid('address_id', 'Changing to this address would change the delivery fee. Create a new order or contact support.');
            }

            $order->update([
                'shipping_address_id' => $address->id,
                'shipping_address' => $this->addressSnapshot($address),
                'estimated_delivery_at' => now()->addDays((int) $option['estimated_days']['max'])->endOfDay(),
            ]);

            return $order->fresh();
        }, 3);
    }

    public function ship(Order $order, array $data, ?int $actorId = null): Order
    {
        return DB::transaction(function () use ($order, $data, $actorId) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, ['confirmed', 'processing'], true)) {
                $this->invalid('order', 'Only confirmed or processing orders can be shipped.');
            }
            if ($order->payment_method !== 'cash_on_delivery' && $order->payment_status !== 'paid') {
                $this->invalid('order', 'Online-payment orders must be paid before shipping.');
            }
            $shipment = $order->shipment()->lockForUpdate()->first();
            $bookingStatus = data_get($shipment?->metadata, 'booking_status');
            $reusableRetryShipment = $shipment && in_array($bookingStatus, ['pending_retry', 'retry_required', 'rejected', 'cancelled'], true);
            $matchingBookedShipment = $shipment
                && $shipment->id === ($data['booking_id'] ?? null)
                && $shipment->tracking_number === $data['tracking_number']
                && $bookingStatus === 'booked';
            if ($shipment && ! $matchingBookedShipment && ! $reusableRetryShipment) {
                $this->invalid('tracking_number', 'This order already has a shipment.');
            }

            $attributes = [
                'courier' => $data['courier'],
                'tracking_number' => $data['tracking_number'],
                'status' => 'shipped',
                'estimated_delivery_at' => $data['estimated_delivery_at'] ?? $order->estimated_delivery_at,
                'shipped_at' => now(),
            ];
            if ($shipment) {
                $shipment->update([...$attributes, 'metadata' => array_merge($shipment->metadata ?? [], ['booking_status' => 'shipped'])]);
            } else {
                $shipment = $order->shipment()->create($attributes);
            }
            $shipment->events()->create([
                'status' => 'shipped',
                'description' => $data['note'] ?? 'Order handed to courier.',
                'location' => $data['location'] ?? null,
                'occurred_at' => now(),
                'source' => $actorId === null ? 'system' : 'admin',
                'created_by' => $actorId,
            ]);
            $order->reservations()->where('status', 'reserved')->update([
                'status' => 'committed',
                'committed_at' => now(),
            ]);
            $this->transitionOrder($order, 'shipped', $data['note'] ?? null, $actorId);

            $orderId = $order->id;
            $recipientId = $order->user_id;
            $note = $data['note'] ?? null;
            DB::afterCommit(static function () use ($orderId, $recipientId, $note): void {
                User::find($recipientId)?->notify(new OrderStatusUpdatedNotification($orderId, 'shipped', $note));
            });

            return $order->fresh();
        }, 3);
    }

    public function transition(Order $order, string $status, array $data, ?int $actorId): Order
    {
        return DB::transaction(function () use ($order, $status, $data, $actorId) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $allowed = [
                'confirmed' => ['processing'],
                'shipped' => ['in_transit'],
                'in_transit' => ['delivered'],
            ];
            if (! in_array($status, $allowed[$order->status] ?? [], true)) {
                $this->invalid('status', "Order cannot move from {$order->status} to {$status}.");
            }

            if (in_array($status, ['in_transit', 'delivered'], true)) {
                $shipment = Shipment::where('order_id', $order->id)->lockForUpdate()->first();
                if (! $shipment) {
                    $this->invalid('status', 'A shipment is required for this transition.');
                }
                $shipment->update([
                    'status' => $status,
                    'delivered_at' => $status === 'delivered' ? ($data['occurred_at'] ?? now()) : null,
                ]);
                $shipment->events()->create([
                    'status' => $status,
                    'description' => $data['note'],
                    'location' => $data['location'] ?? null,
                    'occurred_at' => $data['occurred_at'] ?? now(),
                    'source' => $actorId === null ? 'carrier' : 'admin',
                    'created_by' => $actorId,
                ]);
            }

            $this->transitionOrder($order, $status, $data['note'], $actorId);
            if ($status === 'delivered') {
                if ($order->payment_method === 'cash_on_delivery' && $order->payment_status !== 'paid') {
                    $order->update(['payment_status' => 'paid']);
                    $this->affiliates->recordSales($order);
                    $this->microstores->recordOrder($order);
                }
                $this->referralRewards->grantForDeliveredOrder($order);
            }

            if (in_array($status, ['in_transit', 'delivered'], true)) {
                $orderId = $order->id;
                $recipientId = $order->user_id;
                $note = $data['note'] ?? null;
                DB::afterCommit(static function () use ($orderId, $recipientId, $status, $note): void {
                    User::find($recipientId)?->notify(new OrderStatusUpdatedNotification($orderId, $status, $note));
                });
            }

            return $order->fresh();
        }, 3);
    }

    public function reopenAfterShipmentCancellation(Order $order, int $actorId): void
    {
        $this->transitionOrder($order, 'processing', 'Carrier shipment cancelled.', $actorId);
    }

    public function buyAgain(Order $order, int $userId, ?array $itemIds = null): Cart
    {
        return DB::transaction(function () use ($order, $userId, $itemIds) {
            $order = Order::whereKey($order->id)->where('user_id', $userId)->firstOrFail();
            $items = $order->items()
                ->with(['product' => fn ($query) => $query->withTrashed(), 'variant'])
                ->when($itemIds, fn ($query) => $query->whereIn('id', $itemIds))
                ->get();
            if ($items->isEmpty() || ($itemIds && $items->count() !== count(array_unique($itemIds)))) {
                $this->invalid('item_ids', 'One or more selected order items are invalid.');
            }

            $cart = Cart::activeForUser($userId);
            foreach ($items as $item) {
                if (! $item->product || $item->product->trashed()) {
                    $this->invalid('item_ids', "{$item->product_name} is no longer available.");
                }
                $this->carts->add(
                    $cart,
                    $item->product,
                    $item->variant_id,
                    $item->selected_options ?? [],
                    $item->quantity,
                );
            }

            return $this->carts->fresh($cart);
        }, 3);
    }

    private function transitionOrder(Order $order, string $status, ?string $note, ?int $actorId): void
    {
        $fromStatus = $order->status;
        $order->update(['status' => $status, 'fulfilment_status' => $status]);
        $order->statusEvents()->create([
            'from_status' => $fromStatus,
            'to_status' => $status,
            'note' => $note,
            'source' => $actorId === null ? 'system' : 'admin',
            'actor_id' => $actorId,
        ]);
    }

    private function addressSnapshot(Address $address): array
    {
        return [
            'label' => $address->label,
            'recipient_name' => $address->recipient_name,
            'phone' => $address->phone,
            'line1' => $address->line1,
            'line2' => $address->line2,
            'city' => $address->city,
            'state' => $address->state,
            'postal_code' => $address->postal_code,
            'country' => $address->country,
            'redstar_city_code' => $address->redstar_city_code,
            'redstar_town_id' => $address->redstar_town_id,
            'gig_station_id' => $address->gig_station_id,
            'gig_service_centre_id' => $address->gig_service_centre_id,
            'latitude' => $address->latitude,
            'longitude' => $address->longitude,
        ];
    }

    private function sameMoney(mixed $left, mixed $right): bool
    {
        return number_format((float) $left, 2, '.', '') === number_format((float) $right, 2, '.', '');
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
