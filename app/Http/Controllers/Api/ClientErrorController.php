<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ClientErrorController extends BaseController
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['required', 'string', 'max:500'],
            'url' => ['nullable', 'string', 'max:1000'],
            'message' => ['nullable', 'string', 'max:1000'],
            'digest' => ['nullable', 'string', 'max:120'],
        ]);

        $user = $request->user('api');
        $rawPage = trim($data['page']);
        // Allow only relative same-origin paths to prevent javascript: or phishing URL injection
        $page = (str_starts_with($rawPage, '/') && ! str_starts_with($rawPage, '//'))
            ? $rawPage
            : '/';
        $msg = trim((string) ($data['message'] ?? ''));
        $actorLabel = $user ? ($user->email ?: ($user->name ?: "User #{$user->id}")) : 'Guest visitor';

        Log::error('Frontend client error reported', [
            'page' => $page,
            'message' => $msg !== '' ? $msg : null,
            'digest' => $data['digest'] ?? null,
            'user_id' => $user?->id,
            'ip' => $request->ip(),
        ]);

        // Deduplicate admin notifications per page + digest/message to prevent DB flooding
        $dedupeKey = 'client_error_notify:'.hash('sha256', $page.'|'.($data['digest'] ?? substr($msg, 0, 120)));
        if (! Cache::add($dedupeKey, true, now()->addMinutes(15))) {
            return $this->success(['notified_admins' => 0], 'Client error recorded.');
        }

        $payload = [
            'event' => 'system.client_error_500',
            'title' => "Error 500 on {$page}",
            'message' => "{$actorLabel} encountered an error on {$page}".($msg !== '' ? ": {$msg}" : ''),
            'severity' => 'error',
            'action' => [
                'label' => 'Open page',
                'url' => $page,
            ],
            'metadata' => [
                'page' => $page,
                'url' => $data['url'] ?? null,
                'error_message' => $msg !== '' ? $msg : null,
                'digest' => $data['digest'] ?? null,
                'user_id' => $user?->id,
                'user_email' => $user?->email,
                'ip' => $request->ip(),
            ],
        ];

        $admins = User::query()->where('role', 'admin')->get(['id']);
        foreach ($admins as $admin) {
            DatabaseNotification::query()->create([
                'id' => (string) Str::uuid(),
                'type' => 'App\\Notifications\\ClientError500Notification',
                'notifiable_type' => User::class,
                'notifiable_id' => $admin->id,
                'data' => $payload,
            ]);
        }

        return $this->success(['notified_admins' => $admins->count()], 'Client error reported.');
    }
}

