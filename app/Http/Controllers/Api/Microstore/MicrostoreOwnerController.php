<?php

namespace App\Http\Controllers\Api\Microstore;

use App\Http\Controllers\Api\BaseController;
use App\Http\Controllers\Api\Content\ContentController;
use App\Models\Microstore\Microstore;
use App\Models\Microstore\MicrostoreEvent;
use App\Models\Microstore\MicrostoreProduct;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\User;
use App\Notifications\Microstore\MicrostoreRegisteredNotification;
use App\Services\Microstore\MicrostoreAttributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'StoreApplication',
    required: ['name', 'social_handles', 'estimated_followers'],
    properties: [
        new OA\Property(property: 'name', type: 'string', maxLength: 150),
        new OA\Property(property: 'slug', type: 'string', maxLength: 100),
        new OA\Property(property: 'tagline', type: 'string', maxLength: 255),
        new OA\Property(property: 'bio', type: 'string'),
        new OA\Property(property: 'logo_url', type: 'string', format: 'uri', maxLength: 500),
        new OA\Property(property: 'banner_url', type: 'string', format: 'uri', maxLength: 500),
        new OA\Property(property: 'theme_color', type: 'string', maxLength: 20),
        new OA\Property(property: 'settings', type: 'object'),
        new OA\Property(property: 'social_handles', type: 'array', maxItems: 20, minItems: 1, items: new OA\Items(
            required: ['platform', 'handle'],
            properties: [
                new OA\Property(property: 'platform', type: 'string', maxLength: 40),
                new OA\Property(property: 'handle', type: 'string', maxLength: 255),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'estimated_followers', type: 'integer', maximum: 2147483647, minimum: 0),
        new OA\Property(property: 'phone', type: 'string', maxLength: 20, example: '+2348012345678'),
    ],
    type: 'object',
)]
class MicrostoreOwnerController extends BaseController
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user('api')->loadMissing('profile');
        $storeType = $this->resolveStoreType($request);
        $microstore = Microstore::query()
            ->with(['curatedProducts.product'])
            ->where('user_id', $user->id)
            ->where('type', $storeType)
            ->first();

        if (! $microstore) {
            return $this->error('Microstore not found for this account.', 404);
        }

        return $this->success($this->withOwnerPhone($microstore->makeVisible(Microstore::SOCIAL_APPLICATION_FIELDS), $user));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user('api')->loadMissing('profile');
        $storeType = $this->resolveStoreType($request);

        if ($request->has('phone')) {
            $request->merge(['phone' => $this->normalizePhone($request->input('phone'))]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            ...$this->audienceRules(),
            'phone' => [
                Rule::requiredIf(fn (): bool => blank($user->profile?->phone)),
                'nullable',
                'string',
                'max:20',
                'regex:/^\+?[0-9]{7,15}$/',
            ],
            'slug' => ['nullable', 'string', 'max:100', 'unique:microstores,slug'],
            'tagline' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'banner_url' => ['nullable', 'url', 'max:500'],
            'theme_color' => ['nullable', 'string', 'max:20'],
            'settings' => ['nullable', 'array'],
        ], [
            'phone.required' => 'Please enter your phone number.',
            'phone.regex' => 'Enter a valid phone number (7 to 15 digits, optional leading +).',
        ]);

        $slug = ! empty($validated['slug'])
            ? Str::slug($validated['slug'])
            : Str::slug($validated['name']).'-'.strtolower(Str::random(4));

        $microstore = DB::transaction(function () use ($user, $storeType, $slug, $validated): ?Microstore {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (Microstore::where('user_id', $user->id)->where('type', $storeType)->exists()) {
                return null;
            }

            if (! empty($validated['phone'])) {
                $user->profile()->updateOrCreate(['user_id' => $user->id], ['phone' => $validated['phone']]);
            }

            $microstore = Microstore::create([
                'user_id' => $user->id,
                'type' => $storeType,
                'name' => $validated['name'],
                'slug' => $slug,
                'tagline' => $validated['tagline'] ?? null,
                'bio' => $validated['bio'] ?? null,
                'logo_url' => $validated['logo_url'] ?? null,
                'banner_url' => $validated['banner_url'] ?? null,
                'theme_color' => $validated['theme_color'] ?? '#000000',
                'status' => 'pending_review',
                'moderation_status' => 'pending',
                'social_handles' => $validated['social_handles'],
                'estimated_followers' => $validated['estimated_followers'],
                'settings' => $validated['settings'] ?? [],
            ]);

            $microstore->assignOwnerRole();

            return $microstore;
        });

        if (! $microstore) {
            $label = $storeType === 'celebrity' ? 'celebrity store' : 'microstore';

            return $this->error("You already have a {$label} or an application for one.", 422);
        }

        $user->notify(new MicrostoreRegisteredNotification(
            $microstore->name,
            $microstore->slug,
            true,
            $storeType,
        ));

        return $this->success(
            $this->withOwnerPhone($microstore->makeVisible(Microstore::SOCIAL_APPLICATION_FIELDS), $user->fresh('profile')),
            'Store application submitted for review.',
            201,
        );
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user('api');
        $microstore = $this->ownedStoreOrFail($request, $user->id);

        if ($request->has('phone')) {
            $request->merge(['phone' => $this->normalizePhone($request->input('phone'))]);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'tagline' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^\+?[0-9]{7,15}$/'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'banner_url' => ['nullable', 'url', 'max:500'],
            'theme_color' => ['nullable', 'string', 'max:20'],
            'settings' => ['nullable', 'array'],
            'logo' => ['sometimes', 'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'banner' => ['sometimes', 'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'phone.regex' => 'Enter a valid phone number (7 to 15 digits, optional leading +).',
        ]);

        $phoneProvided = array_key_exists('phone', $validated);
        $phoneValue = $validated['phone'] ?? null;
        unset($validated['phone']);

        $paths = [];
        $disk = Storage::disk('public');
        try {
            foreach (['logo', 'banner'] as $field) {
                if (isset($validated[$field])) {
                    $path = $validated[$field]->store("microstores/{$microstore->id}/{$field}", 'public');
                    abort_if($path === false, 500, 'Could not store the image.');
                    $paths[] = $path;
                    $validated[$field.'_url'] = Microstore::imageUrl($path);
                    unset($validated[$field]);
                }
            }

            if ($validated !== []) {
                $microstore->update($validated);
            }

            if ($phoneProvided && ! empty($phoneValue)) {
                $user->profile()->updateOrCreate(['user_id' => $user->id], ['phone' => $phoneValue]);
            }
        } catch (\Throwable $exception) {
            $disk->delete($paths);
            throw $exception;
        }

        ContentController::invalidateHomeCache();

        return $this->success(
            $this->withOwnerPhone($microstore->fresh()->makeVisible(Microstore::SOCIAL_APPLICATION_FIELDS), $user->fresh('profile')),
            'Microstore updated successfully.',
        );
    }

    public function resubmitApplication(Request $request): JsonResponse
    {
        $store = $this->ownedStoreOrFail($request, $request->user('api')->id);
        $audience = $request->validate($this->audienceRules());

        $store = DB::transaction(function () use ($store, $audience): Microstore {
            $store = Microstore::whereKey($store->id)->lockForUpdate()->firstOrFail();
            abort_unless($store->moderation_status === 'rejected', 422, 'Only rejected applications can be resubmitted.');
            $store->update([
                ...$audience,
                'status' => 'pending_review',
                'moderation_status' => 'pending',
                'moderation_notes' => null,
                'moderated_by' => null,
                'moderated_at' => null,
            ]);

            return $store;
        });

        return $this->success(
            $this->withOwnerPhone($store->makeVisible(Microstore::SOCIAL_APPLICATION_FIELDS), $request->user('api')->loadMissing('profile')),
            'Application resubmitted for review.',
        );
    }

    private function audienceRules(): array
    {
        return [
            'social_handles' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'social_handles.*' => ['required', 'array:platform,handle'],
            'social_handles.*.platform' => ['required', 'string', 'max:40'],
            'social_handles.*.handle' => ['required', 'string', 'max:255'],
            'estimated_followers' => ['required', 'integer', 'min:0', 'max:2147483647'],
        ];
    }

    public function addProduct(Request $request): JsonResponse
    {
        $user = $request->user('api');
        $microstore = $this->ownedStoreOrFail($request, $user->id);

        $validated = $request->validate([
            'product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')->where('status', 'active')->whereNull('deleted_at'),
            ],
            'custom_title' => ['nullable', 'string', 'max:255'],
            'custom_description' => ['nullable', 'string'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_pinned' => ['nullable', 'boolean'],
        ]);

        if (MicrostoreProduct::where('microstore_id', $microstore->id)->where('product_id', $validated['product_id'])->exists()) {
            return $this->error('Product is already in your microstore.', 422);
        }

        $item = MicrostoreProduct::create([
            'microstore_id' => $microstore->id,
            'product_id' => $validated['product_id'],
            'custom_title' => $validated['custom_title'] ?? null,
            'custom_description' => $validated['custom_description'] ?? null,
            'sort_order' => $validated['sort_order'] ?? 0,
            'is_pinned' => (bool) ($validated['is_pinned'] ?? false),
        ]);

        ContentController::invalidateHomeCache();

        return $this->success($item->load('product'), 'Product added to microstore.', 201);
    }

    public function updateProduct(Request $request, int $productId): JsonResponse
    {
        $user = $request->user('api');
        $microstore = $this->ownedStoreOrFail($request, $user->id);

        $item = MicrostoreProduct::where('microstore_id', $microstore->id)
            ->where('product_id', $productId)
            ->firstOrFail();

        $validated = $request->validate([
            'custom_title' => ['nullable', 'string', 'max:255'],
            'custom_description' => ['nullable', 'string'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_pinned' => ['nullable', 'boolean'],
        ]);

        $item->update($validated);
        ContentController::invalidateHomeCache();

        return $this->success($item->fresh()->load('product'), 'Microstore product updated.');
    }

    public function removeProduct(Request $request, int $productId): JsonResponse
    {
        $user = $request->user('api');
        $microstore = $this->ownedStoreOrFail($request, $user->id);

        $item = MicrostoreProduct::where('microstore_id', $microstore->id)
            ->where('product_id', $productId)
            ->firstOrFail();

        $item->delete();
        ContentController::invalidateHomeCache();

        return $this->success(null, 'Product removed from microstore.');
    }

    public function analytics(Request $request, MicrostoreAttributionService $attribution): JsonResponse
    {
        $user = $request->user('api');
        $microstore = $this->ownedStoreOrFail($request, $user->id);

        $data = Cache::remember("microstore:analytics:v1:{$microstore->id}", 60, function () use ($microstore, $attribution): array {
            $totalClicks = MicrostoreEvent::where('microstore_id', $microstore->id)
                ->where('event_type', 'product_click')
                ->count();

            $recentEvents = MicrostoreEvent::where('microstore_id', $microstore->id)
                ->latest('id')
                ->limit(20)
                ->get()
                ->toArray();

            $storeOrders = Order::query()->whereHas('items', fn ($items) => $items->where('microstore_id', $microstore->id));
            $orderStatusBreakdown = (clone $storeOrders)
                ->select('status', DB::raw('COUNT(*) as count'))
                ->groupBy('status')
                ->pluck('count', 'status')
                ->toArray();

            $salesLines = OrderItem::query()->where('order_items.microstore_id', $microstore->id)
                ->whereHas('order', fn ($q) => $q->whereIn('payment_status', ['paid', 'partially_refunded'])->where('status', '!=', 'cancelled'))
                ->leftJoinSub($attribution->processedLineRefunds(), 'line_refunds', 'line_refunds.order_item_id', '=', 'order_items.id');
            $netLine = 'CASE WHEN order_items.line_total > COALESCE(line_refunds.amount, 0) THEN order_items.line_total - COALESCE(line_refunds.amount, 0) ELSE 0 END';
            $topProducts = (clone $salesLines)
                ->select(
                    'product_id',
                    DB::raw('MAX(product_name) as product_name'),
                    DB::raw('SUM(quantity) as units_sold'),
                    DB::raw("COALESCE(SUM({$netLine}), 0) as revenue")
                )
                ->groupBy('product_id')
                ->havingRaw("SUM({$netLine}) > 0")
                ->orderByDesc('revenue')
                ->limit(10)
                ->get()
                ->map(fn ($row): array => [
                    'product_id' => (int) $row->product_id,
                    'product_name' => $row->product_name,
                    'units_sold' => (int) $row->units_sold,
                    'revenue' => (float) $row->revenue,
                ])->values()->all();

            $series = (clone $salesLines)->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.created_at', '>=', now()->subDays(29)->startOfDay())
                ->selectRaw("DATE(orders.created_at) as date, SUM({$netLine}) as sales")
                ->groupByRaw('DATE(orders.created_at)')
                ->orderBy('date')
                ->get()
                ->map(fn ($row): array => ['date' => $row->date, 'sales' => (float) $row->sales])
                ->all();

            return [
                'microstore_id' => $microstore->id,
                'name' => $microstore->name,
                'slug' => $microstore->slug,
                'views_count' => (int) $microstore->views_count,
                'clicks_count' => $totalClicks,
                'orders_count' => (clone $storeOrders)->count(),
                'total_revenue' => (float) (clone $salesLines)->sum(DB::raw($netLine)),
                'series' => $series,
                'order_status_breakdown' => $orderStatusBreakdown,
                'top_performing_products' => $topProducts,
                'recent_events' => $recentEvents,
            ];
        });

        return $this->success($data, 'Microstore analytics retrieved.');
    }

    private function ownedStoreOrFail(Request $request, int $userId): Microstore
    {
        return Microstore::where('user_id', $userId)
            ->where('type', $this->resolveStoreType($request))
            ->firstOrFail();
    }

    private function normalizePhone(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $normalized = preg_replace('/[\s().-]+/', '', trim($raw));

        return $normalized !== null && $normalized !== '' ? $normalized : null;
    }

    private function withOwnerPhone(Microstore $store, User $user): Microstore
    {
        $store->setAttribute('owner_phone', $user->profile?->phone);

        return $store;
    }

    private function resolveStoreType(Request $request): string
    {
        $type = $request->route('storeType') ?? $request->input('type', 'microstore');

        return in_array($type, ['microstore', 'celebrity'], true) ? $type : 'microstore';
    }
}
