<?php

namespace App\Http\Controllers\Api\Microstore;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\ProductResource;
use App\Models\Microstore\Microstore;
use App\Models\Microstore\MicrostoreEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MicrostorePublicController extends BaseController
{
    public function image(string $store, string $kind, string $file): StreamedResponse
    {
        $disk = Storage::disk('public');
        $path = "microstores/{$store}/{$kind}/{$file}";
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $storeType = $this->resolveStoreType($request);
        $filters = $request->validate([
            'sort' => ['sometimes', Rule::in(['latest', 'popular', 'name'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $perPage = min(max($request->integer('per_page', 16), 1), 50);
        $hasSearch = $request->filled('search');

        $resolver = function () use ($request, $storeType, $filters, $perPage, $hasSearch): array {
            $query = Microstore::query()
                ->with('user:id,username,email')
                ->when($storeType, fn ($q) => $q->where('type', $storeType))
                ->where('status', 'active')
                ->where('moderation_status', 'approved');

            match ($filters['sort'] ?? 'latest') {
                'popular' => $query->orderByDesc('views_count'),
                'name' => $query->orderByRaw('LOWER(name) ASC'),
                default => null,
            };
            $query->latest('id');

            if ($request->boolean('featured')) {
                $query->where('is_featured', true);
            }

            if ($hasSearch) {
                $search = mb_strtolower(trim($filters['search']));
                $query->where(function ($q) use ($search): void {
                    $q->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(tagline) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(bio) LIKE ?', ["%{$search}%"]);
                });
            }

            $paginator = $query->paginate($perPage);

            return json_decode(json_encode([
                'items' => $paginator->items(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
            ], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        };

        if ($hasSearch) {
            return $this->success($resolver());
        }

        $version = (string) Cache::get('storefront:home:version', '1');
        $keyParams = [
            'type' => $storeType,
            'sort' => $filters['sort'] ?? 'latest',
            'featured' => $request->boolean('featured'),
            'per_page' => $perPage,
            'page' => max(1, $request->integer('page', 1)),
        ];
        $cacheKey = "storefront:microstores:v{$version}:".hash('xxh128', json_encode($keyParams, JSON_THROW_ON_ERROR));
        $payload = Cache::remember($cacheKey, 600, $resolver);

        return $this->success($payload)
            ->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
    }

    public function show(string $slug, Request $request): JsonResponse
    {
        $storeType = $this->resolveStoreType($request);
        $version = (string) Cache::get('storefront:home:version', '1');
        $cacheKey = "storefront:microstore:show:2:v{$version}:".hash('xxh128', ($storeType ?? 'any').'|'.$slug);

        $payload = Cache::remember($cacheKey, 600, function () use ($storeType, $slug, $request): ?array {
            $microstore = Microstore::query()
                ->with([
                    'user:id,username,email',
                    'curatedProducts' => fn ($query) => $query
                        ->whereHas('product', fn ($productQuery) => $productQuery->where('status', 'active'))
                        ->with(['product' => fn ($product) => $product->with(['productImages', 'category'])->withCount('variants')]),
                ])
                ->when($storeType, fn ($q) => $q->where('type', $storeType))
                ->where('slug', $slug)
                ->where('status', 'active')
                ->where('moderation_status', 'approved')
                ->first();

            if (! $microstore) {
                return null;
            }

            $data = $microstore->withoutRelations()->toArray();
            $data['user'] = $microstore->user?->toArray();
            $data['curated_products'] = $microstore->curatedProducts
                ->filter(fn ($item) => $item->product !== null)
                ->map(function ($item) use ($request): array {
                    $product = (new ProductResource($item->product))->resolve($request);
                    if ($item->product->productImages->isEmpty()) {
                        $rawImages = $item->product->images;
                        $product['images'] = is_array($rawImages) ? array_values($rawImages) : [];
                    }

                    return [...$item->withoutRelations()->toArray(), 'product' => $product];
                })->values()->all();

            return json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        });

        if ($payload === null) {
            return $this->error('Store not found.', 404);
        }

        $microstoreId = (int) ($payload['id'] ?? 0);
        $userId = $request->user('api')?->id;
        $sessionId = $request->header('X-Session-ID');

        if ($microstoreId > 0) {
            dispatch(static function () use ($microstoreId, $userId, $sessionId): void {
                try {
                    Microstore::whereKey($microstoreId)->increment('views_count');
                    MicrostoreEvent::create([
                        'microstore_id' => $microstoreId,
                        'user_id' => $userId,
                        'event_type' => 'view',
                        'session_id' => $sessionId,
                        'created_at' => now(),
                    ]);
                } catch (\Throwable) {
                    // Best-effort view tracking must not fail the response lifecycle.
                }
            })->afterResponse();
        }

        return $this->success($payload)
            ->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
    }

    public function products(string $slug, Request $request): JsonResponse
    {
        $storeType = $this->resolveStoreType($request);

        $microstore = Microstore::query()
            ->when($storeType, fn ($q) => $q->where('type', $storeType))
            ->where('slug', $slug)
            ->where('status', 'active')
            ->where('moderation_status', 'approved')
            ->firstOrFail();

        $paginator = $microstore->curatedProducts()
            ->whereHas('product', fn ($query) => $query->where('status', 'active'))
            ->with('product')
            ->paginate($request->integer('per_page', 20));

        return $this->success([
            'items' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function trackClick(string $slug, Request $request): JsonResponse
    {
        $storeType = $this->resolveStoreType($request);

        $microstore = Microstore::query()
            ->when($storeType, fn ($q) => $q->where('type', $storeType))
            ->where('slug', $slug)
            ->where('status', 'active')
            ->where('moderation_status', 'approved')
            ->firstOrFail();

        $validated = $request->validate([
            'product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')->where('status', 'active')->whereNull('deleted_at'),
            ],
            'session_id' => ['nullable', 'string', 'max:100'],
        ]);

        MicrostoreEvent::create([
            'microstore_id' => $microstore->id,
            'user_id' => $request->user('api')?->id,
            'event_type' => 'product_click',
            'product_id' => $validated['product_id'],
            'session_id' => $validated['session_id'] ?? $request->header('X-Session-ID'),
            'created_at' => now(),
        ]);

        return $this->success(null, 'Click tracked.');
    }

    private function resolveStoreType(Request $request): ?string
    {
        $type = $request->route('storeType') ?? $request->input('type');

        return in_array($type, ['microstore', 'celebrity'], true) ? $type : null;
    }
}
