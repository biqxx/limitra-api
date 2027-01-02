<?php

namespace App\Http\Controllers\Api\Content;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductResource;
use App\Models\Commerce\Promotion;
use App\Models\Content\ContentEntry;
use App\Models\Content\ContentRevision;
use App\Models\Content\Video;
use App\Models\Microstore\Microstore;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Services\AI\AiTopPicksService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ContentController extends BaseController
{
    private const PUBLIC_CACHE_CONTROL = 'public, max-age=60, stale-while-revalidate=300';

    public function show(string $page): JsonResponse
    {
        $version = (string) Cache::get('storefront:home:version', '1');
        $cacheKey = "storefront:content:v{$version}:".hash('xxh128', $page);

        $entry = Cache::remember($cacheKey, 1800, function () use ($page): ?array {
            $now = now();
            $model = ContentEntry::query()
                ->where('slug', $page)
                ->where('status', 'published')
                ->where(function ($q) use ($now): void {
                    $q->whereNull('published_at')->orWhere('published_at', '<=', $now);
                })
                ->first();

            return $model ? $model->toArray() : null;
        });

        if ($entry === null) {
            return $this->error('Resource not found.', 404);
        }

        return $this->success($entry)->header('Cache-Control', self::PUBLIC_CACHE_CONTROL);
    }

    public function home(Request $request, AiTopPicksService $topPicksService): JsonResponse
    {
        $channel = (string) $request->input('channel', 'web');
        $version = (string) Cache::get('storefront:home:version', '1');
        $cacheKey = "storefront:home:6:v{$version}:{$channel}";

        $payload = Cache::remember($cacheKey, 1800, function () use ($channel, $request, $topPicksService): array {
            $now = now();
            $allCategories = Category::with([
                'image',
                'subcategories' => fn ($q) => $q->where('active', true)
                    ->with('image')
                    ->withCount(['subcategoryProducts as products_count'])
                    ->orderBy('sort_order')
                    ->orderBy('name'),
            ])
                ->withCount('products')
                ->whereNull('parent_id')
                ->where('active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();

            $featuredCategories = $allCategories
                ->take(6)
                ->map(fn (Category $cat): array => [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'slug' => $cat->slug,
                ])
                ->values()
                ->all();

            $summaryRelations = ['category', 'subcategory', 'productImages'];

            $contentEntries = ContentEntry::query()
                ->whereIn('slug', ['home-hero', 'home-cards', 'deals-offers'])
                ->where('status', 'published')
                ->where(function ($q) use ($now): void {
                    $q->whereNull('published_at')->orWhere('published_at', '<=', $now);
                })
                ->get()
                ->keyBy('slug');

            $dealsEntry = $contentEntries->get('deals-offers');
            $configuredFlashIds = $this->extractFlashDealProductIds($dealsEntry);

            $flashDeals = collect();
            if ($configuredFlashIds !== []) {
                $flashDeals = Product::query()
                    ->with($summaryRelations)
                    ->withCount('variants')
                    ->where('status', 'active')
                    ->whereIn('id', $configuredFlashIds)
                    ->onSale()
                    ->limit(8)
                    ->get();
            }
            if ($flashDeals->count() < 6) {
                $excludeIds = $flashDeals->pluck('id')->all();
                $extraDeals = Product::query()
                    ->with($summaryRelations)
                    ->withCount('variants')
                    ->where('status', 'active')
                    ->onSale()
                    ->when($excludeIds !== [], fn ($q) => $q->whereNotIn('id', $excludeIds))
                    ->orderByRaw('CASE WHEN discount_ends_at IS NOT NULL THEN 0 ELSE 1 END, discount_ends_at ASC, id DESC')
                    ->limit(6 - $flashDeals->count())
                    ->get();
                $flashDeals = $flashDeals->concat($extraDeals);
            }

            $flashDealIds = $flashDeals->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $topPicks = $topPicksService->resolveForHome(excludeIds: $flashDealIds, limit: AiTopPicksService::DEFAULT_HOME_LIMIT);

            $featuredProducts = Product::query()
                ->with($summaryRelations)
                ->withCount('variants')
                ->where('status', 'active')
                ->where('is_featured', true)
                ->latest('id')
                ->limit(8)
                ->get();
            if ($featuredProducts->isEmpty()) {
                $flashDealIds = $flashDeals->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $topPicks = $topPicksService->resolveForHome(excludeIds: $flashDealIds, limit: AiTopPicksService::DEFAULT_HOME_LIMIT);

            $featuredProducts = Product::query()
                    ->with($summaryRelations)
                    ->withCount('variants')
                    ->where('status', 'active')
                    ->latest('id')
                    ->limit(8)
                    ->get();
            }

            $trendingProducts = Product::query()
                ->with($summaryRelations)
                ->withCount('variants')
                ->where('status', 'active')
                ->where('is_bestseller', true)
                ->latest('id')
                ->limit(6)
                ->get();

            $newArrivals = Product::query()
                ->with($summaryRelations)
                ->withCount('variants')
                ->where('status', 'active')
                ->latest('id')
                ->limit(10)
                ->get();

            $activePromotions = Promotion::query()
                ->where('active', true)
                ->where(function ($q) use ($now): void {
                    $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
                })
                ->where(function ($q) use ($now): void {
                    $q->whereNull('ends_at')->orWhere('ends_at', '>', $now);
                })
                ->limit(3)
                ->get(['id', 'code', 'name', 'type', 'value', 'starts_at', 'ends_at']);

            $featuredVideos = Video::query()
                ->where('status', 'published')
                ->orderByDesc('is_featured')
                ->latest('id')
                ->limit(4)
                ->get();

            $microstores = Microstore::query()
                ->with('user:id,username,email')
                ->where('type', 'microstore')
                ->where('status', 'active')
                ->where('moderation_status', 'approved')
                ->latest('id')
                ->limit(8)
                ->get();

            $celebrityStores = Microstore::query()
                ->with('user:id,username,email')
                ->where('type', 'celebrity')
                ->where('status', 'active')
                ->where('moderation_status', 'approved')
                ->latest('id')
                ->limit(8)
                ->get();

            $raw = [
                'channel' => $channel,
                'categories' => $featuredCategories,
                'full_categories' => CategoryResource::collection($allCategories)->resolve($request),
                'featured_products' => ProductResource::collection($featuredProducts)->resolve($request),
                'top_picks' => ProductResource::collection($topPicks)->resolve($request),
                'flash_deals' => ProductResource::collection($flashDeals)->resolve($request),
                'trending_products' => ProductResource::collection($trendingProducts)->resolve($request),
                'new_arrivals' => ProductResource::collection($newArrivals)->resolve($request),
                'promotions' => $activePromotions->toArray(),
                'featured_videos' => $featuredVideos->toArray(),
                'hero_slides' => $contentEntries->get('home-hero')?->toArray(),
                'home_cards' => $contentEntries->get('home-cards')?->toArray(),
                'deals_offers' => $dealsEntry?->toArray(),
                'microstores' => $microstores->toArray(),
                'celebrity_stores' => $celebrityStores->toArray(),
            ];

            return json_decode(json_encode($raw, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        });

        return $this->success($payload, 'Storefront homepage payload retrieved.')
            ->header('Cache-Control', self::PUBLIC_CACHE_CONTROL);
    }

    /**
     * Extract configured Flash Sales product IDs from the deals-offers CMS entry.
     *
     * @return list<int>
     */
    private function extractFlashDealProductIds(?ContentEntry $entry): array
    {
        if (! $entry || ! $entry->body) {
            return [];
        }

        $decoded = is_string($entry->body) ? json_decode($entry->body, true) : $entry->body;
        if (! is_array($decoded)) {
            return [];
        }

        $deals = array_is_list($decoded) ? $decoded : (is_array($decoded['deals'] ?? null) ? $decoded['deals'] : []);
        foreach ($deals as $deal) {
            if (! is_array($deal)) {
                continue;
            }
            $id = (string) ($deal['id'] ?? '');
            $slug = (string) ($deal['slug'] ?? '');
            if ($id === 'flash-sales' || $slug === 'flash-sales') {
                if (($deal['active'] ?? true) === false) {
                    return [];
                }
                $ids = $deal['productIds'] ?? $deal['product_ids'] ?? [];

                return array_values(array_unique(array_filter(
                    array_map('intval', is_array($ids) ? $ids : []),
                    static fn (int $pid): bool => $pid > 0,
                )));
            }
        }

        return [];
    }

    public static function invalidateHomeCache(): void
    {
        Cache::forever('storefront:home:version', (string) Str::uuid());
    }

    public function index(Request $request): JsonResponse
    {
        $query = ContentEntry::query()->latest('id');

        if ($request->filled('slug')) {
            $query->where('slug', $request->string('slug')->toString());
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        $paginator = $query->paginate($request->integer('per_page', 20));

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

    public function adminShow(ContentEntry $entry): JsonResponse
    {
        return $this->success($entry);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:100', 'unique:content_entries,slug'],
            'channel' => ['nullable', 'string', 'max:30'],
            'locale' => ['nullable', 'string', 'max:10'],
            'body' => ['nullable', 'string'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'in:draft,published,scheduled'],
            'scheduled_at' => ['nullable', 'date'],
        ]);

        $slug = ! empty($validated['slug']) ? Str::slug($validated['slug']) : Str::slug($validated['title']);
        $status = $validated['status'] ?? 'draft';

        $publishedAt = null;
        if ($status === 'published') {
            $publishedAt = now();
        } elseif ($status === 'scheduled') {
            $publishedAt = ! empty($validated['scheduled_at']) ? $validated['scheduled_at'] : now();
        }

        $entry = ContentEntry::create([
            'title' => $validated['title'],
            'slug' => $slug,
            'channel' => $validated['channel'] ?? 'web',
            'locale' => $validated['locale'] ?? 'en',
            'body' => $validated['body'] ?? null,
            'seo_title' => $validated['seo_title'] ?? null,
            'seo_description' => $validated['seo_description'] ?? null,
            'status' => $status,
            'scheduled_at' => $validated['scheduled_at'] ?? null,
            'published_at' => $publishedAt,
        ]);

        // Record initial revision
        ContentRevision::create([
            'revisionable_type' => ContentEntry::class,
            'revisionable_id' => $entry->id,
            'author_id' => $request->user('api')?->id,
            'title' => $entry->title,
            'body' => $entry->body,
            'summary' => 'Initial version',
            'metadata' => [
                'slug' => $entry->slug,
                'channel' => $entry->channel,
                'seo_title' => $entry->seo_title,
                'seo_description' => $entry->seo_description,
            ],
        ]);

        self::invalidateHomeCache();

        return $this->success($entry, 'Content entry created.', 201);
    }

    public function update(Request $request, ContentEntry $entry): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'body' => ['nullable', 'string'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'in:draft,published,scheduled'],
            'scheduled_at' => ['nullable', 'date'],
            'change_summary' => ['nullable', 'string', 'max:255'],
        ]);

        // Save pre-update revision snapshot
        ContentRevision::create([
            'revisionable_type' => ContentEntry::class,
            'revisionable_id' => $entry->id,
            'author_id' => $request->user('api')?->id,
            'title' => $entry->title,
            'body' => $entry->body,
            'summary' => $validated['change_summary'] ?? 'Updated content entry',
            'metadata' => [
                'slug' => $entry->slug,
                'channel' => $entry->channel,
                'seo_title' => $entry->seo_title,
                'seo_description' => $entry->seo_description,
            ],
        ]);

        if (isset($validated['status']) && $validated['status'] === 'published' && ! $entry->published_at) {
            $validated['published_at'] = now();
        }

        unset($validated['change_summary']);
        $entry->update($validated);
        self::invalidateHomeCache();

        return $this->success($entry->fresh(), 'Content entry updated.');
    }

    public function publish(ContentEntry $entry): JsonResponse
    {
        $entry->update([
            'status' => 'published',
            'published_at' => now(),
        ]);
        self::invalidateHomeCache();

        return $this->success($entry->fresh(), 'Content entry published.');
    }

    public function revisions(ContentEntry $entry): JsonResponse
    {
        $revisions = $entry->revisions()->with('author:id,username,email')->paginate(20);

        return $this->success([
            'items' => $revisions->items(),
            'pagination' => [
                'current_page' => $revisions->currentPage(),
                'per_page' => $revisions->perPage(),
                'total' => $revisions->total(),
                'last_page' => $revisions->lastPage(),
                'from' => $revisions->firstItem(),
                'to' => $revisions->lastItem(),
            ],
        ]);
    }

    public function restoreRevision(Request $request, ContentEntry $entry, ContentRevision $revision): JsonResponse
    {
        if ($revision->revisionable_id !== $entry->id || $revision->revisionable_type !== ContentEntry::class) {
            return $this->error('Revision does not belong to this content entry.', 404);
        }

        // Snapshot current state
        ContentRevision::create([
            'revisionable_type' => ContentEntry::class,
            'revisionable_id' => $entry->id,
            'author_id' => $request->user('api')?->id,
            'title' => $entry->title,
            'body' => $entry->body,
            'summary' => "Pre-restore snapshot before restoring revision #{$revision->id}",
            'metadata' => [
                'slug' => $entry->slug,
                'seo_title' => $entry->seo_title,
                'seo_description' => $entry->seo_description,
            ],
        ]);

        $entry->update([
            'title' => $revision->title,
            'body' => $revision->body,
            'seo_title' => $revision->metadata['seo_title'] ?? $entry->seo_title,
            'seo_description' => $revision->metadata['seo_description'] ?? $entry->seo_description,
        ]);
        self::invalidateHomeCache();

        return $this->success($entry->fresh(), 'Content entry restored from revision.');
    }
}
