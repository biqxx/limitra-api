<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\ProductResource;
use App\Models\Product\Product;
use App\Services\Admin\AuditEventService;
use App\Services\Catalog\CatalogCache;
use App\Services\Catalog\ProductSearchService;
use App\Services\Sourcing\ProductPricingService;
use App\Services\Sourcing\ProductPublicationGuard;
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
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'in:draft,active,archived'],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'brand' => ['sometimes', 'string', 'max:100'],
            'source' => ['sometimes', 'in:amazon,ebay,walmart'],
            'stock_status' => ['sometimes', 'in:in_stock,out_of_stock,low_stock'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_bestseller' => ['sometimes', 'boolean'],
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
            ->when($data['brand'] ?? null, fn ($query, $brand) => $query->where('brand', $brand))
            ->when($data['source'] ?? null, fn ($query, $source) => $query->whereHas('sources', fn ($sources) => $sources->where('supplier', $source)))
            ->when(($data['stock_status'] ?? null) === 'in_stock', fn ($query) => $query->where('stock', '>', 0))
            ->when(($data['stock_status'] ?? null) === 'out_of_stock', fn ($query) => $query->where('stock', 0))
            ->when(($data['stock_status'] ?? null) === 'low_stock', fn ($query) => $query->where('stock', '>', 0)->whereColumn('stock', '<=', 'low_stock_threshold'))
            ->when(array_key_exists('is_featured', $data), fn ($query) => $query->where('is_featured', $data['is_featured']))
            ->when(array_key_exists('is_bestseller', $data), fn ($query) => $query->where('is_bestseller', $data['is_bestseller']))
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
