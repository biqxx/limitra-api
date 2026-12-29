<?php

namespace App\Http\Controllers\Api;

use App\Jobs\ProcessPaymentWebhook;
use App\Models\Payment\PaymentWebhook;
use App\Services\Payment\PaystackService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController extends BaseController
{
    public function handle(Request $request, string $provider, PaystackService $paystack): JsonResponse
    {
        if ($provider !== 'paystack') {
            return $this->error('Unsupported payment provider.', 404);
        }

        $allowedIps = (array) config('services.paystack.webhook_allowed_ips', []);
        if ($allowedIps !== [] && ! in_array($request->ip(), $allowedIps, true)) {
            return $this->error('Webhook source IP is not allowed.', 403);
        }

        $rawPayload = $request->getContent();
        if (! $paystack->hasValidWebhookSignature($rawPayload, $request->header('x-paystack-signature'))) {
            return $this->error('Invalid webhook signature.', 401);
        }

        $payload = json_decode($rawPayload, true);
        if (! is_array($payload) || ! is_string($payload['event'] ?? null) || ! is_array($payload['data'] ?? null)) {
            return $this->error('Invalid webhook payload.', 400);
        }

        $secretKey = (string) config('services.paystack.secret_key', '');
        $eventDomain = isset($payload['data']['domain']) ? strtolower((string) $payload['data']['domain']) : null;
        if (str_starts_with($secretKey, 'sk_live_') && $eventDomain !== null && $eventDomain !== 'live') {
            return $this->error('Test-mode webhook payload rejected in live mode.', 400);
        }

        $payloadHash = hash('sha256', $rawPayload);

        try {
            $webhook = PaymentWebhook::firstOrCreate([
                'payload_hash' => $payloadHash,
            ], [
                'provider' => 'paystack',
                'event' => $payload['event'],
                'reference' => $payload['data']['reference'] ?? $payload['data']['transaction_reference'] ?? null,
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            $webhook = PaymentWebhook::where('payload_hash', $payloadHash)->firstOrFail();
        }

        if ($webhook->wasRecentlyCreated || in_array($webhook->status, ['received', 'failed'], true)) {
            ProcessPaymentWebhook::dispatch($webhook->id);
        }

        return $this->success(message: 'Webhook accepted.');
    }
}
