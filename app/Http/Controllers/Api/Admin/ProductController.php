<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\ProductResource;
use App\Models\Commission\CommissionChannelConfig;
use App\Models\Product\Product;
use App\Models\Product\ProductUpdateQueueItem;
use App\Models\User;
use App\Services\Admin\AuditEventService;
use App\Services\Catalog\CatalogCache;
use App\Services\Catalog\ProductSearchService;
use App\Services\Commission\CommissionResolutionService;
use App\Services\Sourcing\ProductPricingService;
use App\Services\Sourcing\ProductPublicationGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnexpectedValueException;

class ProductController extends BaseController
{
    private const LIST_RELATIONS = [
        'category.image',
        'subcategory.image',
        'creator:id,username,email,role',
        'creator.profile:id,user_id,first_name,middle_name,last_name',
        'productImages',
        'variants',
        'commissionOverrides',
        'latestSource:product_sources.id,product_sources.product_id,product_sources.cost_breakdown,product_sources.last_synced_at',
        'latestUpdateQueueItem',
    ];

    private const SUMMARY_LIST_RELATIONS = [
        'category:id,name,slug',
        'subcategory:id,name,slug',
        'creator:id,username,email,role',
        'creator.profile:id,user_id,first_name,middle_name,last_name',
        'productImages',
        'commissionOverrides',
        'latestSource:product_sources.id,product_sources.product_id,product_sources.cost_breakdown,product_sources.last_synced_at',
        'latestUpdateQueueItem',
    ];

    private const DETAIL_RELATIONS = [
        'category.image',
        'subcategory.image',
        'creator:id,username,email,role',
        'creator.profile:id,user_id,first_name,middle_name,last_name',
        'productImages',
        'variants',
        'specifications',
        'commissionOverrides',
        'sources.currentPriceQuote',
        'sources.approvedPriceQuote',
        'latestUpdateQueueItem',
    ];

    public function __construct(
        private readonly ProductSearchService $search,
        private readonly CommissionResolutionService $commissions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'in:draft,active,archived'],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'brand' => ['sometimes', 'string', 'max:100'],
            'source' => ['sometimes', 'in:amazon,ebay,walmart,manual'],
            'stock_status' => ['sometimes', 'in:in_stock,out_of_stock,low_stock'],
            'pricing_status' => ['sometimes', 'in:approved,pending_approval,pending_inputs,blocked,unsourced'],
            'sync_status' => ['sometimes', 'in:queued,failed,stale_7d,stale_30d,never_synced'],
            'created_by' => ['sometimes', 'integer', 'min:1'],
            'created_from' => ['sometimes', 'date'],
            'created_to' => ['sometimes', 'date'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_bestseller' => ['sometimes', 'boolean'],
            'on_sale' => ['sometimes', 'boolean'],
            'has_commission_override' => ['sometimes', 'boolean'],
            'has_variants' => ['sometimes', 'boolean'],
            'missing_images' => ['sometimes', 'boolean'],
            'min_price' => ['sometimes', 'numeric', 'min:0'],
            'max_price' => ['sometimes', 'numeric', 'min:0'],
            'min_discount' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'max_discount' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'commission_channel' => ['sometimes', Rule::in(CommissionChannelConfig::CHANNELS)],
            'min_commission' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'max_commission' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'min_profit' => ['sometimes', 'numeric'],
            'max_profit' => ['sometimes', 'numeric'],
            'min_margin' => ['sometimes', 'numeric', 'min:-1000', 'max:100'],
            'max_margin' => ['sometimes', 'numeric', 'min:-1000', 'max:100'],
            'trashed' => ['sometimes', 'in:without,with,only'],
            'sort_by' => ['sometimes', 'in:relevance,id,name,price,stock,status,created_at,updated_at'],
            'sort_dir' => ['sometimes', 'in:asc,desc'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'summary' => ['sometimes', 'boolean'],
            'ids' => ['sometimes'],
        ]);

        $ids = [];
        if ($request->filled('ids')) {
            $rawIds = $request->input('ids');
            $rawList = is_array($rawIds) ? $rawIds : explode(',', (string) $rawIds);
            $ids = array_slice(
                array_values(array_unique(array_filter(array_map('intval', $rawList), static fn (int $id): bool => $id > 0))),
                0,
                100,
            );
        }

        $summary = $request->boolean('summary');
        $search = isset($data['q']) ? trim((string) $data['q']) : '';
        $requestedSortBy = $data['sort_by'] ?? null;
        $useRelevanceSort = $search !== '' && ($requestedSortBy === null || $requestedSortBy === 'relevance');
        $sortBy = ($requestedSortBy === null || $requestedSortBy === 'relevance') ? 'created_at' : $requestedSortBy;
        $sortDir = $data['sort_dir'] ?? 'desc';
        $nowSql = now()->toDateTimeString();
        $effectivePriceSql = 'CASE WHEN products.compare_at_price IS NOT NULL AND products.compare_at_price > products.price AND ((products.discount_starts_at IS NOT NULL AND products.discount_starts_at > ?) OR (products.discount_ends_at IS NOT NULL AND products.discount_ends_at <= ?)) THEN products.compare_at_price ELSE products.price END';
        $discountPctSql = 'CASE WHEN products.compare_at_price IS NOT NULL AND products.compare_at_price > 0 AND products.compare_at_price > products.price AND (products.discount_starts_at IS NULL OR products.discount_starts_at <= ?) AND (products.discount_ends_at IS NULL OR products.discount_ends_at > ?) THEN ROUND(((products.compare_at_price - products.price) * 100.0) / products.compare_at_price) ELSE 0 END';

        $hasMinPrice = array_key_exists('min_price', $data);
        $hasMaxPrice = array_key_exists('max_price', $data);
        $hasMinDiscount = array_key_exists('min_discount', $data);
        $hasMaxDiscount = array_key_exists('max_discount', $data);
        $hasMinCommission = array_key_exists('min_commission', $data);
        $hasMaxCommission = array_key_exists('max_commission', $data);
        $hasMinProfit = array_key_exists('min_profit', $data);
        $hasMaxProfit = array_key_exists('max_profit', $data);
        $hasMinMargin = array_key_exists('min_margin', $data);
        $hasMaxMargin = array_key_exists('max_margin', $data);
        $hasProfitOrMarginFilter = $hasMinProfit || $hasMaxProfit || $hasMinMargin || $hasMaxMargin;
        $costSql = $hasProfitOrMarginFilter ? $this->latestSourceCostSql() : null;
        $commissionChannel = (string) ($data['commission_channel'] ?? CommissionChannelConfig::CHANNEL_AFFILIATE);
        $commissionCtx = ($hasMinCommission || $hasMaxCommission)
            ? ($this->commissions->requestContext($request)[$commissionChannel] ?? null)
            : null;
        $brandSearch = isset($data['brand']) ? trim((string) $data['brand']) : '';

        $products = Product::query()
            ->with($summary ? self::SUMMARY_LIST_RELATIONS : self::LIST_RELATIONS)
            ->withCount(['variants', 'sources'])
            ->when($ids !== [], fn ($query) => $query->whereIn('id', $ids))
            ->when(($data['trashed'] ?? 'without') === 'with', fn ($query) => $query->withTrashed())
            ->when(($data['trashed'] ?? 'without') === 'only', fn ($query) => $query->onlyTrashed())
            ->when($search !== '', fn ($query) => $this->search->applyProductSearch(
                $query,
                $search,
                includeAdminFields: true,
                applyRelevanceOrder: $useRelevanceSort,
            ))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['category_id'] ?? null, fn ($query, $categoryId) => $query->where('category_id', $categoryId))
            ->when($data['subcategory_id'] ?? null, fn ($query, $subcategoryId) => $query->where('subcategory_id', $subcategoryId))
            ->when($brandSearch !== '', function ($query) use ($brandSearch): void {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($brandSearch));
                $query->whereRaw('LOWER(products.brand) LIKE ?', ["%{$escaped}%"]);
            })
            ->when($data['source'] ?? null, function ($query, $source): void {
                if ($source === 'manual') {
                    $query->whereDoesntHave('sources');

                    return;
                }
                $query->whereHas('sources', fn ($sources) => $sources->where('supplier', $source));
            })
            ->when(($data['stock_status'] ?? null) === 'in_stock', fn ($query) => $query->where('stock', '>', 0))
            ->when(($data['stock_status'] ?? null) === 'out_of_stock', fn ($query) => $query->where('stock', 0))
            ->when(($data['stock_status'] ?? null) === 'low_stock', fn ($query) => $query->where('stock', '>', 0)->whereColumn('stock', '<=', 'low_stock_threshold'))
            ->when($data['pricing_status'] ?? null, function ($query, $pricingStatus): void {
                if ($pricingStatus === 'unsourced') {
                    $query->whereDoesntHave('sources');

                    return;
                }
                $query->whereExists(function ($sub) use ($pricingStatus): void {
                    $sub->selectRaw('1')
                        ->from('product_sources as ps')
                        ->whereColumn('ps.product_id', 'products.id')
                        ->whereRaw('ps.id = (SELECT MAX(ps2.id) FROM product_sources ps2 WHERE ps2.product_id = products.id)')
                        ->where('ps.pricing_status', $pricingStatus);
                });
            })
            ->when($data['sync_status'] ?? null, function ($query, $syncStatus): void {
                if ($syncStatus === 'queued') {
                    $query->whereHas('updateQueueItems', fn ($q) => $q->whereIn('status', [
                        ProductUpdateQueueItem::STATUS_PENDING,
                        ProductUpdateQueueItem::STATUS_PROCESSING,
                    ]));

                    return;
                }
                if ($syncStatus === 'failed') {
                    $query->whereExists(function ($sub): void {
                        $sub->selectRaw('1')
                            ->from('product_update_queue_items as q')
                            ->whereColumn('q.product_id', 'products.id')
                            ->whereRaw('q.id = (SELECT MAX(q2.id) FROM product_update_queue_items q2 WHERE q2.product_id = products.id)')
                            ->where('q.status', ProductUpdateQueueItem::STATUS_FAILED);
                    });

                    return;
                }
                if ($syncStatus === 'never_synced') {
                    $query->whereExists(function ($sub): void {
                        $sub->selectRaw('1')
                            ->from('product_sources as ps')
                            ->whereColumn('ps.product_id', 'products.id')
                            ->whereRaw('ps.id = (SELECT MAX(ps2.id) FROM product_sources ps2 WHERE ps2.product_id = products.id)')
                            ->whereNull('ps.last_synced_at');
                    });

                    return;
                }
                $cutoff = $syncStatus === 'stale_30d' ? now()->subDays(30) : now()->subDays(7);
                $query->whereExists(function ($sub) use ($cutoff): void {
                    $sub->selectRaw('1')
                        ->from('product_sources as ps')
                        ->whereColumn('ps.product_id', 'products.id')
                        ->whereRaw('ps.id = (SELECT MAX(ps2.id) FROM product_sources ps2 WHERE ps2.product_id = products.id)')
                        ->where(function ($w) use ($cutoff): void {
                            $w->whereNull('ps.last_synced_at')->orWhere('ps.last_synced_at', '<', $cutoff);
                        });
                });
            })
            ->when($data['created_by'] ?? null, fn ($query, $creatorId) => $query->where('created_by', (int) $creatorId))
            ->when($data['created_from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', Carbon::parse((string) $from)->startOfDay()))
            ->when($data['created_to'] ?? null, fn ($query, $to) => $query->where('created_at', '<=', Carbon::parse((string) $to)->endOfDay()))
            ->when(array_key_exists('is_featured', $data), fn ($query) => $query->where('is_featured', (bool) $data['is_featured']))
            ->when(array_key_exists('is_bestseller', $data), fn ($query) => $query->where('is_bestseller', (bool) $data['is_bestseller']))
            ->when(array_key_exists('on_sale', $data), fn ($query) => (bool) $data['on_sale']
                ? $query->onSale()
                : $query->whereNot(fn ($q) => $q->onSale()))
            ->when(array_key_exists('has_commission_override', $data), fn ($query) => (bool) $data['has_commission_override']
                ? $query->whereHas('commissionOverrides')
                : $query->whereDoesntHave('commissionOverrides'))
            ->when(array_key_exists('has_variants', $data), fn ($query) => (bool) $data['has_variants']
                ? $query->whereHas('variants')
                : $query->whereDoesntHave('variants'))
            ->when(array_key_exists('missing_images', $data), function ($query) use ($data): void {
                if ((bool) $data['missing_images']) {
                    $query->whereDoesntHave('productImages')
                        ->where(function ($q): void {
                            $q->whereNull('images')
                                ->orWhereRaw("COALESCE(NULLIF(TRIM(CAST(products.images AS TEXT)), ''), '[]') IN ('[]', 'null')");
                        });
                } else {
                    $query->where(function ($q): void {
                        $q->whereHas('productImages')
                            ->orWhere(function ($q2): void {
                                $q2->whereNotNull('images')
                                    ->whereRaw("COALESCE(NULLIF(TRIM(CAST(products.images AS TEXT)), ''), '[]') NOT IN ('[]', 'null')");
                            });
                    });
                }
            })
            ->when($hasMinPrice, fn ($query) => $query->whereRaw("({$effectivePriceSql}) >= ?", [$nowSql, $nowSql, (float) $data['min_price']]))
            ->when($hasMaxPrice, fn ($query) => $query->whereRaw("({$effectivePriceSql}) <= ?", [$nowSql, $nowSql, (float) $data['max_price']]))
            ->when($hasMinDiscount, fn ($query) => $query->whereRaw("({$discountPctSql}) >= ?", [$nowSql, $nowSql, (float) $data['min_discount']]))
            ->when($hasMaxDiscount, fn ($query) => $query->whereRaw("({$discountPctSql}) <= ?", [$nowSql, $nowSql, (float) $data['max_discount']]))
            ->when($hasProfitOrMarginFilter && $costSql !== null, function ($query) use ($data, $hasMinProfit, $hasMaxProfit, $hasMinMargin, $hasMaxMargin, $costSql, $effectivePriceSql, $nowSql): void {
                $query->whereRaw("({$costSql}) IS NOT NULL")
                    ->whereRaw("({$effectivePriceSql}) > 0", [$nowSql, $nowSql]);
                if ($hasMinProfit) {
                    $query->whereRaw("(({$effectivePriceSql}) - ({$costSql})) >= ?", [$nowSql, $nowSql, (float) $data['min_profit']]);
                }
                if ($hasMaxProfit) {
                    $query->whereRaw("(({$effectivePriceSql}) - ({$costSql})) <= ?", [$nowSql, $nowSql, (float) $data['max_profit']]);
                }
                if ($hasMinMargin) {
                    $query->whereRaw("(((({$effectivePriceSql}) - ({$costSql})) * 100.0) / ({$effectivePriceSql})) >= ?", [$nowSql, $nowSql, $nowSql, $nowSql, (float) $data['min_margin']]);
                }
                if ($hasMaxMargin) {
                    $query->whereRaw("(((({$effectivePriceSql}) - ({$costSql})) * 100.0) / ({$effectivePriceSql})) <= ?", [$nowSql, $nowSql, $nowSql, $nowSql, (float) $data['max_margin']]);
                }
            })
            ->when($hasMinCommission || $hasMaxCommission, function ($query) use ($data, $hasMinCommission, $hasMaxCommission, $commissionChannel, $commissionCtx): void {
                $minBps = $hasMinCommission ? (int) round(((float) $data['min_commission']) * 100) : null;
                $maxBps = $hasMaxCommission ? (int) round(((float) $data['max_commission']) * 100) : null;

                if (! $commissionCtx || ! ($commissionCtx['is_active'] ?? false)) {
                    if (($minBps !== null && $minBps > 0) || ($maxBps !== null && $maxBps < 0)) {
                        $query->whereRaw('1 = 0');
                    }

                    return;
                }

                $globalBps = (int) ($commissionCtx['global_rate_basis_points'] ?? 0);
                $commissionBpsSql = 'COALESCE('
                    .'(SELECT pco.rate_basis_points FROM product_commission_overrides pco WHERE pco.product_id = products.id AND pco.channel = ? LIMIT 1), '
                    .'(SELECT ccr_sub.rate_basis_points FROM commission_category_rates ccr_sub WHERE ccr_sub.category_id = products.subcategory_id AND ccr_sub.channel = ? LIMIT 1), '
                    .'(SELECT ccr_cat.rate_basis_points FROM commission_category_rates ccr_cat WHERE ccr_cat.category_id = products.category_id AND ccr_cat.channel = ? LIMIT 1), '
                    .'?'
                    .')';

                if ($minBps !== null) {
                    $query->whereRaw("({$commissionBpsSql}) >= ?", [$commissionChannel, $commissionChannel, $commissionChannel, $globalBps, $minBps]);
                }
                if ($maxBps !== null) {
                    $query->whereRaw("({$commissionBpsSql}) <= ?", [$commissionChannel, $commissionChannel, $commissionChannel, $globalBps, $maxBps]);
                }
            })
            ->when(
                $useRelevanceSort,
                fn ($query) => $query->orderBy('created_at', 'desc')->orderBy('id', 'desc'),
                fn ($query) => $query->orderBy($sortBy, $sortDir)
                    ->when($sortBy !== 'id', fn ($q) => $q->orderBy('id', $sortDir)),
            )
            ->paginate($data['per_page'] ?? 20)
            ->withQueryString();

        return $this->success([
            'items' => ProductResource::collection($products->getCollection())->resolve($request),
            'pagination' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'total_pages' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
                'from' => $products->firstItem(),
                'to' => $products->lastItem(),
            ],
        ]);
    }

    public function filterOptions(): JsonResponse
    {
        $creatorIds = Product::query()
            ->whereNotNull('created_by')
            ->distinct()
            ->pluck('created_by')
            ->filter()
            ->values();

        $creators = $creatorIds->isEmpty()
            ? []
            : User::query()
                ->with('profile:id,user_id,first_name,middle_name,last_name')
                ->whereIn('id', $creatorIds)
                ->get(['id', 'username', 'email', 'role'])
                ->map(fn (User $u): array => [
                    'id' => $u->id,
                    'username' => $u->username,
                    'name' => $u->profile?->full_name ?: $u->username ?: $u->email,
                    'email' => $u->email,
                ])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all();

        $brands = Product::query()
            ->whereNotNull('brand')
            ->whereRaw("TRIM(brand) <> ''")
            ->distinct()
            ->orderBy('brand')
            ->limit(500)
            ->pluck('brand')
            ->map(fn ($b) => trim((string) $b))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $this->success([
            'creators' => $creators,
            'brands' => $brands,
        ]);
    }

    private function latestSourceCostSql(): string
    {
        $driver = DB::connection()->getDriverName();
        $jsonNum = $driver === 'pgsql'
            ? static fn (string $key): string => "(CASE WHEN (ps.cost_breakdown->>'{$key}') ~ '^-?[0-9]+(\\.[0-9]+)?$' THEN (ps.cost_breakdown->>'{$key}')::numeric ELSE NULL END)"
            : static fn (string $key): string => "(CASE WHEN json_extract(ps.cost_breakdown, '$.{$key}') IS NOT NULL AND TRIM(CAST(json_extract(ps.cost_breakdown, '$.{$key}') AS TEXT)) <> '' THEN CAST(json_extract(ps.cost_breakdown, '$.{$key}') AS REAL) ELSE NULL END)";

        $supplier = $jsonNum('supplier_cost_ngn');
        $cargo = $jsonNum('air_cargo_ngn');
        $tax = $jsonNum('sales_tax_ngn');
        $landed = $jsonNum('landed_cost_ngn');

        return "(SELECT CASE"
            ." WHEN ({$supplier} IS NOT NULL OR {$cargo} IS NOT NULL OR {$tax} IS NOT NULL)"
            ." THEN CASE WHEN (COALESCE({$supplier}, 0) + COALESCE({$cargo}, 0) + COALESCE({$tax}, 0)) > 0"
            ." THEN (COALESCE({$supplier}, 0) + COALESCE({$cargo}, 0) + COALESCE({$tax}, 0)) ELSE NULL END"
            ." WHEN {$landed} IS NOT NULL AND {$landed} > 0 THEN {$landed}"
            ." ELSE NULL END"
            ." FROM product_sources ps WHERE ps.product_id = products.id ORDER BY ps.id DESC LIMIT 1)";
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        return $this->success(
            (new ProductResource($product->load(self::DETAIL_RELATIONS)))->resolve($request)
        );
    }

    public function restore(Request $request, Product $product): JsonResponse
    {
        if (! $product->trashed()) {
            return $this->error('Product is not deleted.', 409);
        }

        $product->restore();

        return $this->success(
            (new ProductResource($product->load(self::DETAIL_RELATIONS)))->resolve($request),
            'Product restored.',
        );
    }

    public function bulkStatus(
        Request $request,
        ProductPublicationGuard $publicationGuard,
        CatalogCache $catalogCache,
        AuditEventService $auditEvents,
    ): JsonResponse {
        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:500'],
            'product_ids.*' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'string', Rule::in(['draft', 'active', 'archived'])],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['product_ids'])));
        $targetStatus = (string) $data['status'];
        $actor = $request->user('api');

        $result = DB::transaction(function () use ($ids, $targetStatus, $actor, $publicationGuard, $catalogCache, $auditEvents, $request): array {
            $products = Product::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $updated = [];
            $unchanged = [];
            $failed = [];

            foreach ($ids as $id) {
                /** @var Product|null $product */
                $product = $products->get($id);
                if (! $product) {
                    $failed[] = [
                        'id' => $id,
                        'name' => null,
                        'reason' => 'Product not found or deleted.',
                    ];

                    continue;
                }

                $previousStatus = (string) $product->status;
                if ($previousStatus === $targetStatus) {
                    $unchanged[] = [
                        'id' => $product->id,
                        'name' => $product->name,
                        'status' => $previousStatus,
                    ];

                    continue;
                }

                if ($targetStatus === 'active') {
                    try {
                        $publicationGuard->assertCanActivate($product);
                    } catch (ValidationException $e) {
                        $reason = (string) (collect($e->errors())->flatten()->first() ?? 'Product cannot be activated.');
                        $failed[] = [
                            'id' => $product->id,
                            'name' => $product->name,
                            'reason' => $reason,
                        ];

                        continue;
                    }
                }

                if ($actor !== null) {
                    $product->recordEditor((int) $actor->id);
                }
                $product->status = $targetStatus;
                $product->saveQuietly();

                $updated[] = [
                    'id' => $product->id,
                    'name' => $product->name,
                    'previous_status' => $previousStatus,
                    'status' => $targetStatus,
                ];
            }

            if ($updated !== []) {
                $catalogCache->invalidateProducts();

                $auditEvents->record(
                    action: 'product.bulk_status_updated',
                    actor: $actor,
                    after: ['status' => $targetStatus],
                    metadata: [
                        'product_ids' => array_column($updated, 'id'),
                        'updated_count' => count($updated),
                        'unchanged_count' => count($unchanged),
                        'failed_count' => count($failed),
                    ],
                    request: $request,
                );
            }

            return [
                'status' => $targetStatus,
                'updated_count' => count($updated),
                'unchanged_count' => count($unchanged),
                'failed_count' => count($failed),
                'updated' => $updated,
                'unchanged' => $unchanged,
                'failed' => $failed,
            ];
        });

        $updatedCount = $result['updated_count'];
        $message = $updatedCount > 0
            ? "{$updatedCount} product(s) updated to {$targetStatus}."
            : 'No products were updated.';

        return $this->success($result, $message);
    }

    public function bulkRecalculatePrice(
        Request $request,
        ProductPricingService $pricing,
        CatalogCache $catalogCache,
        AuditEventService $auditEvents,
    ): JsonResponse {
        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:200'],
            'product_ids.*' => ['required', 'integer', 'min:1'],
            'auto_approve' => ['sometimes', 'boolean'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['product_ids'])));
        $autoApprove = array_key_exists('auto_approve', $data) ? (bool) $data['auto_approve'] : true;
        $actor = $request->user('api');

        $products = Product::query()
            ->with(['sources.approvedPriceQuote', 'sources.currentPriceQuote'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $recalculated = [];
        $skipped = [];
        $failed = [];
        $approvedCount = 0;

        foreach ($ids as $id) {
            /** @var Product|null $product */
            $product = $products->get($id);
            if (! $product) {
                $failed[] = [
                    'id' => $id,
                    'name' => null,
                    'reason' => 'Product not found or deleted.',
                ];

                continue;
            }

            if ($product->sources->isEmpty()) {
                $skipped[] = [
                    'id' => $product->id,
                    'name' => $product->name,
                    'reason' => 'Product has no supplier source to recalculate.',
                ];

                continue;
            }

            $previousPrice = (float) $product->price;

            try {
                $latestSource = null;
                $proposedNgn = null;
                $approvedProduct = false;
                $failureReason = null;

                foreach ($product->sources as $source) {
                    $updatedSource = $pricing->recalculate($source, [], $actor);
                    $latestSource = $updatedSource;
                    $quote = $updatedSource->currentPriceQuote;
                    $proposedNgn = $quote && is_numeric($quote->proposed_price_ngn)
                        ? (float) $quote->proposed_price_ngn
                        : null;

                    if ($updatedSource->pricing_status === 'pending_inputs') {
                        $missing = is_array($quote?->missing_inputs)
                            ? implode(', ', $quote->missing_inputs)
                            : 'supplier price/currency';
                        $failureReason = "Missing required pricing inputs ({$missing}).";
                        break;
                    }

                    if ($updatedSource->pricing_status === 'blocked') {
                        $reasons = is_array($quote?->blocked_reasons)
                            ? implode(', ', $quote->blocked_reasons)
                            : 'pricing policy';
                        $failureReason = "Blocked by pricing rules ({$reasons}).";
                        break;
                    }

                    if ($autoApprove && $actor !== null && $quote && $quote->status === 'proposed' && $proposedNgn !== null && $proposedNgn > 0) {
                        try {
                            $updatedSource = $pricing->approve($updatedSource, $actor, $quote->id);
                        } catch (UnexpectedValueException) {
                            $product->refresh()->update([
                                'compare_at_price' => null,
                                'discount_starts_at' => null,
                                'discount_ends_at' => null,
                            ]);
                            $updatedSource = $pricing->approve(
                                $updatedSource->fresh(['product', 'currentPriceQuote']),
                                $actor,
                                $quote->id,
                            );
                        }
                        $latestSource = $updatedSource;
                        $approvedProduct = true;
                    }
                }

                if ($failureReason !== null) {
                    $failed[] = [
                        'id' => $product->id,
                        'name' => $product->name,
                        'reason' => $failureReason,
                    ];

                    continue;
                }

                $product->refresh();
                if ($approvedProduct) {
                    $approvedCount++;
                }

                $recalculated[] = [
                    'id' => $product->id,
                    'name' => $product->name,
                    'previous_price' => $previousPrice,
                    'new_price' => (float) $product->price,
                    'proposed_price' => $proposedNgn,
                    'pricing_status' => (string) ($latestSource?->pricing_status ?? 'pending_approval'),
                    'approved' => $approvedProduct,
                ];
            } catch (Throwable $e) {
                $failed[] = [
                    'id' => $product->id,
                    'name' => $product->name,
                    'reason' => $e->getMessage() ?: 'Price recalculation failed.',
                ];
            }
        }

        if ($recalculated !== []) {
            $catalogCache->invalidateProducts();

            $auditEvents->record(
                action: 'product.bulk_price_recalculated',
                actor: $actor,
                after: ['auto_approve' => $autoApprove],
                metadata: [
                    'product_ids' => array_column($recalculated, 'id'),
                    'recalculated_count' => count($recalculated),
                    'approved_count' => $approvedCount,
                    'skipped_count' => count($skipped),
                    'failed_count' => count($failed),
                ],
                request: $request,
            );
        }

        $recalculatedCount = count($recalculated);
        $message = $recalculatedCount > 0
            ? "{$recalculatedCount} product(s) recalculated."
            : 'No products were recalculated.';

        return $this->success([
            'auto_approve' => $autoApprove,
            'recalculated_count' => $recalculatedCount,
            'approved_count' => $approvedCount,
            'skipped_count' => count($skipped),
            'failed_count' => count($failed),
            'recalculated' => $recalculated,
            'skipped' => $skipped,
            'failed' => $failed,
        ], $message);
    }
}
