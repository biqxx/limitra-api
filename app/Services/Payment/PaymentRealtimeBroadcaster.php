<?php

namespace App\Services\Payment;

use Illuminate\Support\Facades\Broadcast;
use Throwable;

class PaymentRealtimeBroadcaster
{
    public function isConfigured(): bool
    {
        $key = config('broadcasting.connections.reverb.key');
        $url = config('broadcasting.connections.reverb.public_url');

        return is_string($key) && trim($key) !== ''
            && is_string($url) && trim($url) !== '';
    }

    public function channelForUser(int $userId): string
    {
        return "private-user-payments.{$userId}";
    }

    /**
     * Best-effort broadcast so WebSocket transport issues never interrupt settlement.
     *
     * @param  array<string, mixed>  $payload
     */
    public function broadcast(int $userId, array $payload): void
    {
        if (! $this->isConfigured() || $userId <= 0) {
            return;
        }

        try {
            Broadcast::connection('reverb')->broadcast(
                [$this->channelForUser($userId)],
                'payment.updated',
                $payload,
            );
        } catch (Throwable $error) {
            report($error);
        }
    }
}
