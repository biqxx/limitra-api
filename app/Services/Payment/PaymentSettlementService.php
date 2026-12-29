<?php

namespace App\Services\Payment;

use App\Exceptions\PaymentGatewayException;
use App\Jobs\EnsureOrderGigBookingJob;
use App\Models\Commerce\PromotionRedemption;
use App\Models\Payment\Payment;
use App\Models\User;
use App\Notifications\OrderConfirmedNotification;
use App\Services\AffiliateService;
use App\Services\Microstore\MicrostoreAttributionService;
use App\Services\Order\InventoryReservationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentSettlementService
{
    public function __construct(
        private readonly InventoryReservationService $reservations,
        private readonly LatePaymentRefundService $latePaymentRefunds,
        private readonly AffiliateService $affiliates,
        private readonly MicrostoreAttributionService $microstores,
        private readonly PaymentRealtimeBroadcaster $realtime,
    ) {}

    public function apply(Payment $payment, array $transaction): Payment
    {
        return DB::transaction(function () use ($payment, $transaction) {
            $order = $payment->order()->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            $this->assertTransactionMatches($payment, $transaction);
            $providerStatus = strtolower((string) ($transaction['status'] ?? 'pending'));
            $status = match ($providerStatus) {
                'success' => 'succeeded',
                'failed' => 'failed',
                'abandoned' => 'abandoned',
                default => 'pending',
            };

            // Never downgrade an already-succeeded payment (e.g. out-of-order charge.failed webhook).
            if ($payment->status === 'succeeded' && $status !== 'succeeded') {
                return $payment;
            }
            if ($payment->status === 'succeeded'
                && in_array($order->payment_status, ['paid', 'partially_refunded', 'refunded'], true)) {
                return $payment;
            }

            $payment->update([
                'status' => $status,
                'provider_transaction_id' => isset($transaction['id']) ? (string) $transaction['id'] : $payment->provider_transaction_id,
                'channel' => $transaction['channel'] ?? $payment->channel,
                'gateway_response' => $transaction['gateway_response'] ?? $payment->gateway_response,
                'failure_message' => in_array($status, ['failed', 'abandoned'], true)
                    ? ($transaction['message'] ?? $transaction['gateway_response'] ?? 'Payment was not completed.')
                    : null,
                'provider_metadata' => array_filter([
                    'fees' => $transaction['fees'] ?? null,
                    'domain' => $transaction['domain'] ?? null,
                ], fn ($value) => $value !== null),
                'paid_at' => $status === 'succeeded'
                    ? (isset($transaction['paid_at']) ? Carbon::parse($transaction['paid_at']) : now())
                    : null,
                'verified_at' => now(),
            ]);

            if ($status === 'succeeded' && ! in_array($order->payment_status, ['paid', 'partially_refunded', 'refunded'], true)) {
                $fromStatus = $order->status;
                $restored = $order->cancellation_code === InventoryReservationService::EXPIRY_CANCELLATION_CODE
                    ? $this->reservations->restoreForLatePayment($order)
                    : false;
                $attributes = [
                    'payment_status' => 'paid',
                    'status' => $order->status === 'pending_payment' ? 'confirmed' : $order->status,
                ];

                if ($restored) {
                    $attributes['status'] = 'confirmed';
                    $attributes['fulfilment_status'] = 'unfulfilled';
                    $attributes['cancelled_at'] = null;
                    $attributes['cancellation_code'] = null;
                    $attributes['cancellation_reason'] = null;
                } elseif ($order->status === 'cancelled') {
                    $attributes['cancellation_code'] = InventoryReservationService::LATE_PAYMENT_CANCELLATION_CODE;
                    $attributes['cancellation_reason'] = $order->cancellation_code === InventoryReservationService::EXPIRY_CANCELLATION_CODE
                        ? 'Payment succeeded after the reservation expired, but inventory is unavailable. Refund required.'
                        : 'Payment succeeded after the order was already cancelled. Automatic refund initiated.';
                }

                $order->update($attributes);
                $this->reservations->removeExpiry($order);
                $requiresLatePaymentRefund = $order->cancellation_code === InventoryReservationService::LATE_PAYMENT_CANCELLATION_CODE;
                if (! $requiresLatePaymentRefund) {
                    $quote = $order->checkoutQuote;
                    if ($quote?->promotion_id && ! PromotionRedemption::query()->where('order_id', $order->id)->exists()) {
                        PromotionRedemption::query()->create([
                            'promotion_id' => $quote->promotion_id,
                            'user_id' => $order->user_id,
                            'order_id' => $order->id,
                            'discount_amount' => $order->discount_total,
                        ]);
                    }
                    $this->affiliates->recordSales($order);
                    $this->microstores->recordOrder($order);
                    $orderId = $order->id;
                    $recipientUserId = $order->user_id;
                    $deliveryMethod = $order->delivery_method;
                    DB::afterCommit(static function () use ($orderId, $recipientUserId, $deliveryMethod): void {
                        User::find($recipientUserId)?->notify(new OrderConfirmedNotification($orderId));
                        if ($deliveryMethod === 'gig') {
                            EnsureOrderGigBookingJob::dispatch($orderId);
                        }
                    });
                }

                if ($fromStatus !== $order->status || $requiresLatePaymentRefund) {
                    $order->statusEvents()->create([
                        'from_status' => $fromStatus,
                        'to_status' => $order->status,
                        'note' => $requiresLatePaymentRefund
                            ? 'Late payment confirmed, but inventory could not be reserved. Refund required.'
                            : ($restored ? 'Late payment confirmed and inventory reserved again.' : 'Payment confirmed.'),
                        'source' => 'payment',
                    ]);
                }
            } elseif (in_array($status, ['failed', 'abandoned'], true) && ! in_array($order->payment_status, ['paid', 'partially_refunded', 'refunded'], true)) {
                $order->update(['payment_status' => 'failed']);
            }

            if ($status === 'succeeded'
                && $order->cancellation_code === InventoryReservationService::LATE_PAYMENT_CANCELLATION_CODE) {
                $this->latePaymentRefunds->ensure($payment);
            }

            if (in_array($status, ['succeeded', 'failed', 'abandoned'], true)) {
                $userId = (int) $order->user_id;
                $payload = [
                    'kind' => 'order',
                    'order_id' => (int) $order->id,
                    'order_number' => (string) $order->number,
                    'reference' => (string) $payment->reference,
                    'status' => $status,
                    'payment_status' => (string) $order->payment_status,
                    'order_status' => (string) $order->status,
                    'amount' => (float) $payment->amount,
                ];
                $realtime = $this->realtime;
                DB::afterCommit(static function () use ($realtime, $userId, $payload): void {
                    $realtime->broadcast($userId, $payload);
                });
            }

            return $payment->fresh();
        }, 3);
    }

    private function assertTransactionMatches(Payment $payment, array $transaction): void
    {
        if (($transaction['reference'] ?? null) !== $payment->reference) {
            throw new PaymentGatewayException('The provider reference does not match this payment.');
        }
        if ((int) ($transaction['amount'] ?? -1) !== $payment->amount_minor) {
            throw new PaymentGatewayException('The provider amount does not match this payment.');
        }
        if (strtoupper((string) ($transaction['currency'] ?? '')) !== strtoupper($payment->currency)) {
            throw new PaymentGatewayException('The provider currency does not match this payment.');
        }

        $providerEmail = $transaction['customer']['email'] ?? null;
        if ($providerEmail) {
            $providerEmailLower = strtolower((string) $providerEmail);
            $orderUserEmailLower = strtolower((string) ($payment->order?->user?->email ?? ''));
            $paymentEmailLower = strtolower((string) $payment->customer_email);

            if ($providerEmailLower !== $paymentEmailLower && ($orderUserEmailLower === '' || $providerEmailLower !== $orderUserEmailLower)) {
                if ($payment->saved_card_id !== null) {
                    Log::warning('Paystack saved-card customer email differed from payment record', [
                        'payment_id' => $payment->id,
                        'reference' => $payment->reference,
                        'provider_email' => $providerEmailLower,
                        'payment_email' => $paymentEmailLower,
                    ]);
                } else {
                    throw new PaymentGatewayException('The provider customer does not match this payment.');
                }
            }
        }
    }
}
