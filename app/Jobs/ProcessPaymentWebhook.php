<?php

namespace App\Jobs;

use App\Models\Payment\Payment;
use App\Models\Payment\PaymentWebhook;
use App\Models\Payment\WalletDeposit;
use App\Models\User;
use App\Services\Payment\PaymentRealtimeBroadcaster;
use App\Services\Payment\PaymentSettlementService;
use App\Services\Payment\RefundSettlementService;
use App\Services\Wallet\WalletDepositSettlementService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProcessPaymentWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [10, 30, 120, 300];

    public function __construct(public readonly int $webhookId)
    {
        $this->onQueue('payments');
    }

    public function handle(
        PaymentSettlementService $settlement,
        RefundSettlementService $refunds,
        WalletDepositSettlementService $walletSettlement,
        PaymentRealtimeBroadcaster $realtime,
    ): void {
        $webhook = PaymentWebhook::findOrFail($this->webhookId);
        if (in_array($webhook->status, ['processed', 'ignored'], true)) {
            return;
        }

        if (str_starts_with($webhook->event, 'refund.')) {
            $this->processRefund($webhook, $refunds);

            return;
        }

        if (str_starts_with($webhook->event, 'charge.dispute.')) {
            $this->processDispute($webhook);

            return;
        }

        if (! in_array($webhook->event, ['charge.success', 'charge.failed'], true) || ! $webhook->reference) {
            $webhook->update(['status' => 'ignored', 'processed_at' => now(), 'error' => null]);

            return;
        }

        $payment = Payment::where('provider', $webhook->provider)
            ->where('reference', $webhook->reference)
            ->first();

        if ($payment) {
            try {
                $payloadData = $webhook->payload['data'] ?? [];
                if ($webhook->event === 'charge.failed' && empty($payloadData['status'])) {
                    $payloadData['status'] = 'failed';
                }
                $settlement->apply($payment, $payloadData);
                $webhook->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]);
            } catch (Throwable $exception) {
                $webhook->update(['status' => 'failed', 'error' => $exception->getMessage()]);

                throw $exception;
            }

            return;
        }

        $walletDeposit = WalletDeposit::where('reference', $webhook->reference)->first();
        if ($walletDeposit) {
            if ($webhook->event === 'charge.failed') {
                if ($walletDeposit->status === 'pending') {
                    $walletDeposit->update(['status' => 'failed']);
                    $realtime->broadcast((int) $walletDeposit->user_id, [
                        'kind' => 'deposit',
                        'deposit_id' => (int) $walletDeposit->id,
                        'reference' => (string) $walletDeposit->reference,
                        'status' => 'failed',
                        'amount' => round(((int) $walletDeposit->amount_minor) / 100, 2),
                    ]);
                }
                $webhook->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]);

                return;
            }
            try {
                $walletSettlement->settleFromWebhook($webhook, $webhook->payload['data'] ?? []);
                $webhook->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]);
            } catch (Throwable $exception) {
                $webhook->update(['status' => 'failed', 'error' => $exception->getMessage()]);

                throw $exception;
            }

            return;
        }

        $webhook->update(['status' => 'ignored', 'processed_at' => now(), 'error' => 'Payment or deposit reference not found.']);
    }

    private function processDispute(PaymentWebhook $webhook): void
    {
        $data = $webhook->payload['data'] ?? [];
        $reference = $data['transaction']['reference'] ?? $webhook->reference ?? 'unknown';
        Log::warning('Paystack dispute webhook received', [
            'event' => $webhook->event,
            'reference' => $reference,
            'dispute_id' => $data['id'] ?? null,
            'status' => $data['status'] ?? null,
        ]);

        $admins = User::query()->where('role', 'admin')->get(['id']);
        foreach ($admins as $admin) {
            DatabaseNotification::query()->create([
                'id' => (string) Str::uuid(),
                'type' => 'App\\Notifications\\PaymentDisputeNotification',
                'notifiable_type' => User::class,
                'notifiable_id' => $admin->id,
                'data' => [
                    'event' => $webhook->event,
                    'title' => "Payment dispute ({$webhook->event})",
                    'message' => "Dispute received for payment reference {$reference}. Review immediately in Paystack.",
                    'severity' => 'error',
                    'metadata' => [
                        'reference' => $reference,
                        'dispute_id' => $data['id'] ?? null,
                        'status' => $data['status'] ?? null,
                    ],
                ],
            ]);
        }

        $webhook->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]);
    }

    private function processRefund(PaymentWebhook $webhook, RefundSettlementService $refunds): void
    {
        try {
            $payload = $webhook->payload['data'] ?? [];
            $payload['status'] ??= str_replace('-', '_', substr($webhook->event, strlen('refund.')));
            $refund = $refunds->applyWebhook($webhook->provider, $payload);
            $webhook->update([
                'status' => $refund ? 'processed' : 'ignored',
                'processed_at' => now(),
                'error' => $refund ? null : 'Refund reference not found.',
            ]);
        } catch (Throwable $exception) {
            $webhook->update(['status' => 'failed', 'error' => $exception->getMessage()]);

            throw $exception;
        }
    }
}
