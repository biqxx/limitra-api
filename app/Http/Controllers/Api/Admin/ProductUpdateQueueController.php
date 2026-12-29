<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductSource;
use App\Models\Product\ProductUpdateQueueItem;
use App\Models\Product\ProductVariant;
use App\Services\Admin\AuditEventService;
use App\Services\Catalog\CatalogCache;
use App\Services\Sourcing\SupplierProductImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

class ProductUpdateQueueController extends BaseController
{
    private const STALE_PROCESSING_MINUTES = 5;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'max:100'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $this->reclaimExpiredLeases();

        $statuses = isset($data['status'])
            ? array_values(array_filter(array_map('trim', explode(',', $data['status']))))
            : [ProductUpdateQueueItem::STATUS_PENDING, ProductUpdateQueueItem::STATUS_PROCESSING];

        $limit = (int) ($data['limit'] ?? 50);

        $query = ProductUpdateQueueItem::query()
            ->with([
                'product:id,name,status,price,updated_at',
                'productSource:id,product_id,supplier,external_product_id,supplier_url,supplier_price,supplier_currency,weight_lb,last_synced_at',
                'claimedBy:id,email,username',
            ])
            ->whereIn('status', $statuses)
            ->orderBy('id')
            ->limit($limit);

        if ($statuses === [ProductUpdateQueueItem::STATUS_PENDING]) {
            $query->where(static function ($builder): void {
                $builder->whereNull('next_attempt_at')
                    ->orWhere('next_attempt_at', '<=', now());
            });
        }

        $items = $query->get();

        return $this->success([
            'items' => $items->map(fn (ProductUpdateQueueItem $item): array => $this->serializeItem($item))->values(),
            'counts' => $this->queueCounts(),
        ]);
    }

    public function enqueue(Request $request, AuditEventService $auditEvents): JsonResponse
    {
        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:200'],
            'product_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['product_ids'])));
        $actor = $request->user('api');

        $products = Product::query()
            ->with('latestSource')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $existingActive = ProductUpdateQueueItem::query()
            ->whereIn('product_id', $ids)
            ->whereIn('status', [
                ProductUpdateQueueItem::STATUS_PENDING,
                ProductUpdateQueueItem::STATUS_PROCESSING,
            ])
            ->get()
            ->keyBy('product_id');

        $queued = [];
        $alreadyQueued = [];
        $skipped = [];

        foreach ($ids as $productId) {
            /** @var Product|null $product */
            $product = $products->get($productId);
            if (! $product) {
                $skipped[] = ['product_id' => $productId, 'reason' => 'Product not found.'];

                continue;
            }

            $source = $product->latestSource;
            if (! $source || empty($source->supplier_url)) {
                $skipped[] = [
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'reason' => 'Product has no supplier URL to refresh.',
                ];

                continue;
            }

            if ($existingActive->has($product->id)) {
                $existing = $existingActive->get($product->id);
                $alreadyQueued[] = $this->serializeItem($existing->setRelation('product', $product)->setRelation('productSource', $source));

                continue;
            }

            $item = ProductUpdateQueueItem::create([
                'product_id' => $product->id,
                'product_source_id' => $source->id,
                'requested_by' => $actor?->id,
                'status' => ProductUpdateQueueItem::STATUS_PENDING,
                'requested_at' => now(),
            ]);

            $queued[] = $this->serializeItem(
                $item->setRelation('product', $product)->setRelation('productSource', $source)
            );
        }

        if ($queued !== []) {
            $auditEvents->record(
                action: 'product_update_queue.enqueued',
                actor: $actor,
                after: [
                    'queued_count' => count($queued),
                    'product_ids' => array_column($queued, 'product_id'),
                ],
            );
        }

        $queuedCount = count($queued);
        $alreadyCount = count($alreadyQueued);
        $skippedCount = count($skipped);

        $parts = [];
        if ($queuedCount > 0) {
            $parts[] = "{$queuedCount} product(s) queued for extension update";
        }
        if ($alreadyCount > 0) {
            $parts[] = "{$alreadyCount} already queued";
        }
        if ($skippedCount > 0) {
            $parts[] = "{$skippedCount} skipped (no supplier URL)";
        }

        return $this->success([
            'queued' => $queued,
            'already_queued' => $alreadyQueued,
            'skipped' => $skipped,
        ], $parts !== [] ? implode(' · ', $parts).'.' : 'No products queued.');
    }

    /**
     * Atomically claim the next available update queue item(s) across concurrent extension users.
     */
    public function claimNext(Request $request): JsonResponse
    {
        $data = $request->validate([
            'limit' => ['sometimes', 'integer', 'between:1,10'],
            'worker_id' => ['required', 'string', 'max:64'],
            'lease_seconds' => ['sometimes', 'integer', 'between:60,600'],
            'suppliers' => ['sometimes', 'array', 'max:10'],
            'suppliers.*' => ['string', 'max:40'],
        ]);

        $limit = (int) ($data['limit'] ?? 1);
        $workerId = trim((string) $data['worker_id']);
        $leaseSeconds = (int) ($data['lease_seconds'] ?? 300);
        $suppliers = isset($data['suppliers'])
            ? array_values(array_filter(array_map(static fn (string $s): string => strtolower(trim($s)), $data['suppliers'])))
            : [];
        $actor = $request->user('api');
        $now = now();
        $leaseExpiresAt = $now->copy()->addSeconds($leaseSeconds);

        $claimedIds = DB::transaction(function () use ($limit, $workerId, $suppliers, $actor, $now, $leaseExpiresAt): array {
            $this->reclaimExpiredLeases();

            $query = ProductUpdateQueueItem::query()
                ->where('status', ProductUpdateQueueItem::STATUS_PENDING)
                ->where(static function ($builder) use ($now): void {
                    $builder->whereNull('next_attempt_at')
                        ->orWhere('next_attempt_at', '<=', $now);
                });

            if ($suppliers !== []) {
                $query->whereHas('productSource', static function ($sourceQuery) use ($suppliers): void {
                    $sourceQuery->whereIn(DB::raw('LOWER(supplier)'), $suppliers);
                });
            }

            $query->orderBy('id')->limit($limit);

            if (DB::getDriverName() === 'pgsql') {
                $query->lock('FOR UPDATE SKIP LOCKED');
            } else {
                $query->lockForUpdate();
            }

            $ids = $query->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            if ($ids === []) {
                return [];
            }

            ProductUpdateQueueItem::query()
                ->whereIn('id', $ids)
                ->update([
                    'status' => ProductUpdateQueueItem::STATUS_PROCESSING,
                    'claimed_by' => $actor?->id,
                    'worker_id' => $workerId,
                    'started_at' => $now,
                    'lease_expires_at' => $leaseExpiresAt,
                    'next_attempt_at' => null,
                    'attempts' => DB::raw('attempts + 1'),
                    'error_message' => null,
                    'updated_at' => $now,
                ]);

            return $ids;
        });

        $items = $claimedIds === []
            ? collect()
            : ProductUpdateQueueItem::query()
                ->with([
                    'product:id,name,status,price,updated_at',
                    'productSource:id,product_id,supplier,external_product_id,supplier_url,supplier_price,supplier_currency,weight_lb,last_synced_at',
                    'claimedBy:id,email,username',
                ])
                ->whereIn('id', $claimedIds)
                ->orderBy('id')
                ->get();

        $activeWorkersCount = (int) ProductUpdateQueueItem::query()
            ->where('status', ProductUpdateQueueItem::STATUS_PROCESSING)
            ->whereNotNull('worker_id')
            ->distinct('worker_id')
            ->count('worker_id');

        return $this->success([
            'items' => $items->map(fn (ProductUpdateQueueItem $item): array => $this->serializeItem($item))->values(),
            'counts' => $this->queueCounts(),
            'active_workers_count' => $activeWorkersCount,
        ]);
    }

    public function claim(Request $request, ProductUpdateQueueItem $queueItem): JsonResponse
    {
        $data = $request->validate([
            'worker_id' => ['nullable', 'string', 'max:64'],
            'lease_seconds' => ['sometimes', 'integer', 'between:60,600'],
        ]);

        $workerId = isset($data['worker_id']) ? trim((string) $data['worker_id']) : null;
        $leaseSeconds = (int) ($data['lease_seconds'] ?? (self::STALE_PROCESSING_MINUTES * 60));
        $actor = $request->user('api');

        $conflict = DB::transaction(function () use ($queueItem, $workerId, $leaseSeconds, $actor): ?string {
            /** @var ProductUpdateQueueItem|null $locked */
            $locked = ProductUpdateQueueItem::query()->whereKey($queueItem->id)->lockForUpdate()->first();
            if (! $locked) {
                return 'Queue item not found.';
            }

            if ($locked->status === ProductUpdateQueueItem::STATUS_COMPLETED) {
                return 'This update queue item is already completed.';
            }

            if ($this->hasActiveLease($locked) && ($workerId === null || $locked->worker_id !== $workerId)) {
                return 'This update queue item is currently being processed by another worker.';
            }

            $now = now();
            $locked->forceFill([
                'status' => ProductUpdateQueueItem::STATUS_PROCESSING,
                'claimed_by' => $actor?->id,
                'worker_id' => $workerId,
                'attempts' => $locked->attempts + 1,
                'started_at' => $now,
                'lease_expires_at' => $now->copy()->addSeconds($leaseSeconds),
                'next_attempt_at' => null,
                'error_message' => null,
            ])->save();

            return null;
        });

        if ($conflict !== null) {
            return $this->error($conflict, 409);
        }

        $queueItem->refresh()->load([
            'product:id,name,status,price,updated_at',
            'productSource:id,product_id,supplier,external_product_id,supplier_url,supplier_price,supplier_currency,weight_lb,last_synced_at',
            'claimedBy:id,email,username',
        ]);

        return $this->success($this->serializeItem($queueItem), 'Queue item claimed.');
    }

    public function release(Request $request, ProductUpdateQueueItem $queueItem): JsonResponse
    {
        $data = $request->validate([
            'worker_id' => ['nullable', 'string', 'max:64'],
            'retry_after_seconds' => ['sometimes', 'integer', 'between:0,7200'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $workerId = isset($data['worker_id']) ? trim((string) $data['worker_id']) : null;
        $retryAfter = (int) ($data['retry_after_seconds'] ?? 300);
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;

        $conflict = DB::transaction(function () use ($queueItem, $workerId, $retryAfter, $reason): ?string {
            /** @var ProductUpdateQueueItem|null $locked */
            $locked = ProductUpdateQueueItem::query()->whereKey($queueItem->id)->lockForUpdate()->first();
            if (! $locked) {
                return 'Queue item not found.';
            }

            if ($locked->status === ProductUpdateQueueItem::STATUS_COMPLETED) {
                return 'Completed items cannot be released.';
            }

            if (
                $this->hasActiveLease($locked)
                && $workerId !== null
                && $locked->worker_id !== null
                && $locked->worker_id !== $workerId
            ) {
                return 'This item is actively leased by another extension worker.';
            }

            $locked->forceFill([
                'status' => ProductUpdateQueueItem::STATUS_PENDING,
                'claimed_by' => null,
                'worker_id' => null,
                'started_at' => null,
                'lease_expires_at' => null,
                'attempts' => max(0, $locked->attempts - 1),
                'next_attempt_at' => $retryAfter > 0 ? now()->addSeconds($retryAfter) : null,
                'error_message' => $reason !== '' ? $reason : null,
            ])->save();

            return null;
        });

        if ($conflict !== null) {
            return $this->error($conflict, 409);
        }

        return $this->success(
            $this->serializeItem($queueItem->fresh(['product', 'productSource', 'claimedBy'])),
            'Queue item released back to pending.'
        );
    }

    public function complete(
        Request $request,
        ProductUpdateQueueItem $queueItem,
        SupplierProductImportService $importer,
        CatalogCache $catalogCache,
        AuditEventService $auditEvents,
    ): JsonResponse {
        $data = $request->validate([
            'worker_id' => ['nullable', 'string', 'max:64'],
            'price' => ['required', 'numeric', 'gt:0'],
            'original_price' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['required', 'string', 'size:3'],
            'available' => ['nullable', 'boolean'],
            'weight_lb' => ['nullable', 'numeric', 'min:0'],
            'us_delivery_days_min' => ['nullable', 'integer', 'min:0'],
            'us_delivery_days_max' => ['nullable', 'integer', 'min:0'],
            'variants' => ['nullable', 'array'],
            'variants.*.id' => ['nullable'],
            'variants.*.sku' => ['nullable', 'max:255'],
            'variants.*.label' => ['nullable', 'string', 'max:255'],
            'variants.*.value' => ['nullable', 'string', 'max:500'],
            'variants.*.price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.available' => ['nullable', 'boolean'],
            'variants.*.stock' => ['nullable', 'integer', 'min:0'],
            'variants.*.selected_options' => ['nullable', 'array'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.images' => ['nullable', 'array'],
        ]);

        $workerId = isset($data['worker_id']) ? trim((string) $data['worker_id']) : null;

        $conflict = DB::transaction(function () use ($queueItem, $workerId): ?string {
            /** @var ProductUpdateQueueItem|null $locked */
            $locked = ProductUpdateQueueItem::query()->whereKey($queueItem->id)->lockForUpdate()->first();
            if (! $locked) {
                return 'Queue item not found.';
            }

            if ($locked->status === ProductUpdateQueueItem::STATUS_COMPLETED) {
                return 'This update queue item is already completed.';
            }

            if (
                $this->hasActiveLease($locked)
                && $workerId !== null
                && $locked->worker_id !== null
                && $locked->worker_id !== $workerId
            ) {
                return 'This update queue item is leased by another extension worker.';
            }

            return null;
        });

        if ($conflict !== null) {
            return $this->error($conflict, 409);
        }

        $queueItem->refresh()->load(['product.latestSource', 'productSource']);
        /** @var ProductSource|null $source */
        $source = $queueItem->productSource ?? $queueItem->product?->latestSource;
        if (! $source) {
            $queueItem->forceFill([
                'status' => ProductUpdateQueueItem::STATUS_FAILED,
                'lease_expires_at' => null,
                'error_message' => 'Product no longer has a supplier source.',
                'completed_at' => now(),
            ])->save();

            return $this->error('Product no longer has a supplier source.', 422);
        }

        $defaultPrice = (float) $data['price'];
        $normalizedVariants = array_values(array_map(function ($v) use ($defaultPrice): array {
            $v = is_array($v) ? $v : [];
            $rawSelected = is_array($v['selected_options'] ?? null) && $v['selected_options'] !== []
                ? $v['selected_options']
                : (is_array($v['attributes'] ?? null) ? $v['attributes'] : []);
            $selected = ProductVariant::normalizeAttributeMap(
                $rawSelected,
                isset($v['label']) ? (string) $v['label'] : null,
                isset($v['value']) ? (string) $v['value'] : null,
            );
            $variantPrice = isset($v['price']) && is_numeric($v['price']) && (float) $v['price'] > 0
                ? (float) $v['price']
                : $defaultPrice;

            return [
                'id' => isset($v['id']) ? (string) $v['id'] : null,
                'sku' => isset($v['sku']) ? (string) $v['sku'] : null,
                'label' => (string) ($v['label'] ?? implode(' / ', array_keys($selected)) ?: 'Option'),
                'value' => (string) ($v['value'] ?? implode(' / ', array_values($selected)) ?: 'Default'),
                'price' => $variantPrice,
                'available' => array_key_exists('available', $v) ? (bool) $v['available'] : true,
                'stock' => isset($v['stock']) && is_numeric($v['stock']) ? (int) $v['stock'] : null,
                'selected_options' => $selected,
                'attributes' => $selected,
                'images' => is_array($v['images'] ?? null) ? $v['images'] : [],
            ];
        }, $data['variants'] ?? []));

        try {
            $updatedSource = $importer->applySupplierRefresh($source, [
                'price' => $defaultPrice,
                'original_price' => isset($data['original_price']) ? (float) $data['original_price'] : null,
                'currency' => strtoupper(trim((string) $data['currency'])),
                'available' => array_key_exists('available', $data) ? (bool) $data['available'] : true,
                'weight_lb' => isset($data['weight_lb']) ? (float) $data['weight_lb'] : null,
                'us_delivery_days_min' => $data['us_delivery_days_min'] ?? null,
                'us_delivery_days_max' => $data['us_delivery_days_max'] ?? null,
                'variants' => $normalizedVariants,
            ], $request->user('api'));
        } catch (Throwable $e) {
            $queueItem->forceFill([
                'status' => ProductUpdateQueueItem::STATUS_FAILED,
                'lease_expires_at' => null,
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ])->save();

            return $this->error($e->getMessage(), 422);
        }

        $queueItem->forceFill([
            'status' => ProductUpdateQueueItem::STATUS_COMPLETED,
            'lease_expires_at' => null,
            'next_attempt_at' => null,
            'error_message' => null,
            'completed_at' => now(),
        ])->save();

        $catalogCache->invalidateProducts();

        $auditEvents->record(
            action: 'product_update_queue.completed',
            actor: $request->user('api'),
            subject: $updatedSource->product,
            after: [
                'queue_item_id' => $queueItem->id,
                'worker_id' => $workerId,
                'supplier_price' => $updatedSource->supplier_price,
                'final_price_ngn' => $updatedSource->final_price_ngn,
                'pricing_status' => $updatedSource->pricing_status,
            ],
        );

        return $this->success([
            'queue_item' => $this->serializeItem($queueItem->fresh(['product', 'productSource', 'claimedBy'])),
            'product_id' => $updatedSource->product_id,
            'final_price_ngn' => $updatedSource->final_price_ngn,
            'pricing_status' => $updatedSource->pricing_status,
            'last_synced_at' => $updatedSource->last_synced_at,
        ], 'Product updated from supplier.');
    }

    public function fail(Request $request, ProductUpdateQueueItem $queueItem): JsonResponse
    {
        $data = $request->validate([
            'worker_id' => ['nullable', 'string', 'max:64'],
            'error_message' => ['required', 'string', 'max:1000'],
            'retryable' => ['sometimes', 'boolean'],
            'retry_after_seconds' => ['sometimes', 'integer', 'between:30,7200'],
        ]);

        $workerId = isset($data['worker_id']) ? trim((string) $data['worker_id']) : null;
        $retryable = (bool) ($data['retryable'] ?? false);
        $retryAfter = (int) ($data['retry_after_seconds'] ?? 600);
        $errorMessage = (string) $data['error_message'];

        $conflict = DB::transaction(function () use ($queueItem, $workerId, $retryable, $retryAfter, $errorMessage): ?string {
            /** @var ProductUpdateQueueItem|null $locked */
            $locked = ProductUpdateQueueItem::query()->whereKey($queueItem->id)->lockForUpdate()->first();
            if (! $locked) {
                return 'Queue item not found.';
            }

            if ($locked->status === ProductUpdateQueueItem::STATUS_COMPLETED) {
                return 'Completed items cannot be marked failed.';
            }

            if (
                $this->hasActiveLease($locked)
                && $workerId !== null
                && $locked->worker_id !== null
                && $locked->worker_id !== $workerId
            ) {
                return 'This item is actively leased by another extension worker.';
            }

            $maxAttempts = max(1, (int) ($locked->max_attempts ?: 3));
            if ($retryable && $locked->attempts < $maxAttempts) {
                $locked->forceFill([
                    'status' => ProductUpdateQueueItem::STATUS_PENDING,
                    'claimed_by' => null,
                    'worker_id' => null,
                    'started_at' => null,
                    'lease_expires_at' => null,
                    'next_attempt_at' => now()->addSeconds($retryAfter),
                    'error_message' => $errorMessage,
                ])->save();
            } else {
                $locked->forceFill([
                    'status' => ProductUpdateQueueItem::STATUS_FAILED,
                    'lease_expires_at' => null,
                    'error_message' => $errorMessage,
                    'completed_at' => now(),
                ])->save();
            }

            return null;
        });

        if ($conflict !== null) {
            return $this->error($conflict, 409);
        }

        $fresh = $queueItem->fresh(['product', 'productSource', 'claimedBy']);

        return $this->success(
            $this->serializeItem($fresh),
            $fresh->status === ProductUpdateQueueItem::STATUS_PENDING
                ? 'Update queue item scheduled for retry.'
                : 'Update queue item marked failed.'
        );
    }

    /**
     * Owner-only status overview for bulk catalog refresh runs.
     */
    public function bulkStatus(): JsonResponse
    {
        $this->reclaimExpiredLeases();

        $eligibleTotal = DB::table('products')
            ->whereNull('products.deleted_at')
            ->whereExists(static function ($query): void {
                $query->select(DB::raw(1))
                    ->from('product_sources')
                    ->whereColumn('product_sources.product_id', 'products.id')
                    ->whereNotNull('product_sources.supplier_url')
                    ->where('product_sources.supplier_url', '!=', '');
            })
            ->count();

        $activeWorkers = DB::table('product_update_queue_items as q')
            ->leftJoin('users as u', 'u.id', '=', 'q.claimed_by')
            ->where('q.status', ProductUpdateQueueItem::STATUS_PROCESSING)
            ->select(
                'q.worker_id',
                'q.claimed_by',
                'u.email',
                'u.username',
                DB::raw('COUNT(*) as claimed_count'),
                DB::raw('MAX(q.lease_expires_at) as latest_lease_expires_at'),
            )
            ->groupBy('q.worker_id', 'q.claimed_by', 'u.email', 'u.username')
            ->orderByDesc('claimed_count')
            ->get()
            ->map(static fn (object $row): array => [
                'worker_id' => $row->worker_id,
                'email' => $row->email,
                'username' => $row->username,
                'claimed_count' => (int) $row->claimed_count,
                'latest_lease_expires_at' => $row->latest_lease_expires_at,
            ])
            ->values();

        $supplierBreakdown = DB::table('product_update_queue_items as q')
            ->join('product_sources as s', 's.id', '=', 'q.product_source_id')
            ->whereIn('q.status', [
                ProductUpdateQueueItem::STATUS_PENDING,
                ProductUpdateQueueItem::STATUS_PROCESSING,
            ])
            ->select(
                DB::raw('LOWER(COALESCE(s.supplier, \'unknown\')) as supplier'),
                DB::raw('COUNT(*) as count'),
            )
            ->groupBy(DB::raw('LOWER(COALESCE(s.supplier, \'unknown\'))'))
            ->orderByDesc('count')
            ->get()
            ->map(static fn (object $row): array => [
                'supplier' => (string) $row->supplier,
                'count' => (int) $row->count,
            ])
            ->values();

        $recentFailures = ProductUpdateQueueItem::query()
            ->with(['product:id,name', 'productSource:id,supplier,supplier_url'])
            ->where('status', ProductUpdateQueueItem::STATUS_FAILED)
            ->latest('updated_at')
            ->limit(15)
            ->get()
            ->map(static fn (ProductUpdateQueueItem $item): array => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product?->name,
                'supplier' => $item->productSource?->supplier,
                'supplier_url' => $item->productSource?->supplier_url,
                'attempts' => $item->attempts,
                'error_message' => $item->error_message,
                'updated_at' => $item->updated_at?->toIso8601String(),
            ])
            ->values();

        $categories = Category::query()
            ->whereNull('parent_id')
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (Category $category): array => [
                'id' => $category->id,
                'name' => $category->name,
            ])
            ->values();

        return $this->success([
            'counts' => $this->queueCounts(),
            'eligible_products_total' => (int) $eligibleTotal,
            'active_workers' => $activeWorkers,
            'supplier_breakdown' => $supplierBreakdown,
            'recent_failures' => $recentFailures,
            'categories' => $categories,
        ]);
    }

    /**
     * Owner-only bulk enqueue of all matching products with supplier URLs.
     */
    public function enqueueAll(Request $request, AuditEventService $auditEvents): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['sometimes', 'string', Rule::in(['all', 'active', 'draft', 'categories'])],
            'category_ids' => ['required_if:scope,categories', 'array', 'max:50'],
            'category_ids.*' => ['integer', 'distinct', 'exists:categories,id'],
            'supplier' => ['sometimes', 'nullable', 'string', Rule::in(['all', 'amazon', 'ebay', 'walmart', 'macys'])],
            'stale_only_hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
        ]);

        $scope = (string) ($data['scope'] ?? 'active');
        $categoryIds = array_values(array_unique(array_filter(array_map('intval', $data['category_ids'] ?? []))));
        $supplier = strtolower(trim((string) ($data['supplier'] ?? 'all')));
        $staleHours = isset($data['stale_only_hours']) && $data['stale_only_hours'] !== null
            ? (int) $data['stale_only_hours']
            : null;
        $actor = $request->user('api');

        $baseQuery = DB::table('products')
            ->join('product_sources', 'product_sources.product_id', '=', 'products.id')
            ->whereNull('products.deleted_at')
            ->whereNotNull('product_sources.supplier_url')
            ->where('product_sources.supplier_url', '!=', '');

        if ($scope === 'active') {
            $baseQuery->where('products.status', 'active');
        } elseif ($scope === 'draft') {
            $baseQuery->where('products.status', 'draft');
        } elseif ($scope === 'categories' && $categoryIds !== []) {
            $baseQuery->whereIn('products.category_id', $categoryIds);
        }

        if ($supplier !== '' && $supplier !== 'all') {
            $baseQuery->whereRaw('LOWER(product_sources.supplier) = ?', [$supplier]);
        }

        $matchingPairs = $baseQuery
            ->select('products.id as product_id', DB::raw('MAX(product_sources.id) as product_source_id'))
            ->groupBy('products.id')
            ->orderBy('products.id')
            ->get();

        if ($staleHours !== null) {
            $cutoff = now()->subHours($staleHours);
            $sourceIds = $matchingPairs->pluck('product_source_id')->all();
            $staleSourceIds = [];
            foreach (array_chunk($sourceIds, 1000) as $chunk) {
                $found = DB::table('product_sources')
                    ->whereIn('id', $chunk)
                    ->where(static function ($builder) use ($cutoff): void {
                        $builder->whereNull('last_synced_at')
                            ->orWhere('last_synced_at', '<', $cutoff);
                    })
                    ->pluck('id')
                    ->all();
                foreach ($found as $id) {
                    $staleSourceIds[(int) $id] = true;
                }
            }
            $matchingPairs = $matchingPairs
                ->filter(static fn (object $row): bool => isset($staleSourceIds[(int) $row->product_source_id]))
                ->values();
        }

        $activeProductIds = ProductUpdateQueueItem::query()
            ->whereIn('status', [
                ProductUpdateQueueItem::STATUS_PENDING,
                ProductUpdateQueueItem::STATUS_PROCESSING,
            ])
            ->pluck('product_id')
            ->flip()
            ->all();

        $now = now();
        $rowsToInsert = [];
        $alreadyQueuedCount = 0;

        foreach ($matchingPairs as $pair) {
            $productId = (int) $pair->product_id;
            if (isset($activeProductIds[$productId])) {
                $alreadyQueuedCount++;

                continue;
            }

            $rowsToInsert[] = [
                'product_id' => $productId,
                'product_source_id' => (int) $pair->product_source_id,
                'requested_by' => $actor?->id,
                'status' => ProductUpdateQueueItem::STATUS_PENDING,
                'attempts' => 0,
                'max_attempts' => 3,
                'requested_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rowsToInsert !== []) {
            DB::transaction(static function () use ($rowsToInsert): void {
                foreach (array_chunk($rowsToInsert, 500) as $chunk) {
                    DB::table('product_update_queue_items')->insert($chunk);
                }
            });

            $auditEvents->record(
                action: 'product_update_queue.bulk_enqueued',
                actor: $actor,
                after: [
                    'scope' => $scope,
                    'supplier' => $supplier,
                    'stale_only_hours' => $staleHours,
                    'enqueued_count' => count($rowsToInsert),
                    'already_queued_count' => $alreadyQueuedCount,
                ],
            );
        }

        $enqueuedCount = count($rowsToInsert);

        return $this->success([
            'enqueued_count' => $enqueuedCount,
            'already_queued_count' => $alreadyQueuedCount,
            'counts' => $this->queueCounts(),
        ], $enqueuedCount > 0
            ? "Queued {$enqueuedCount} product(s) for gradual extension updates ({$alreadyQueuedCount} already queued)."
            : "No new products queued ({$alreadyQueuedCount} already queued).");
    }

    /**
     * Owner-only action to requeue all failed update items back to pending.
     */
    public function retryFailed(Request $request, AuditEventService $auditEvents): JsonResponse
    {
        $resetCount = ProductUpdateQueueItem::query()
            ->where('status', ProductUpdateQueueItem::STATUS_FAILED)
            ->update([
                'status' => ProductUpdateQueueItem::STATUS_PENDING,
                'attempts' => 0,
                'error_message' => null,
                'claimed_by' => null,
                'worker_id' => null,
                'started_at' => null,
                'lease_expires_at' => null,
                'next_attempt_at' => null,
                'completed_at' => null,
                'updated_at' => now(),
            ]);

        if ($resetCount > 0) {
            $auditEvents->record(
                action: 'product_update_queue.retried_failed',
                actor: $request->user('api'),
                after: ['reset_count' => $resetCount],
            );
        }

        return $this->success([
            'reset_count' => $resetCount,
            'counts' => $this->queueCounts(),
        ], "Moved {$resetCount} failed item(s) back to pending.");
    }

    /**
     * Owner-only action to clear pending (and optionally failed) items from the update queue.
     */
    public function clearPending(Request $request, AuditEventService $auditEvents): JsonResponse
    {
        $data = $request->validate([
            'include_failed' => ['sometimes', 'boolean'],
        ]);

        $statuses = [ProductUpdateQueueItem::STATUS_PENDING];
        if (! empty($data['include_failed'])) {
            $statuses[] = ProductUpdateQueueItem::STATUS_FAILED;
        }

        $deletedCount = ProductUpdateQueueItem::query()
            ->whereIn('status', $statuses)
            ->delete();

        if ($deletedCount > 0) {
            $auditEvents->record(
                action: 'product_update_queue.cleared',
                actor: $request->user('api'),
                after: [
                    'deleted_count' => $deletedCount,
                    'statuses' => $statuses,
                ],
            );
        }

        return $this->success([
            'deleted_count' => $deletedCount,
            'counts' => $this->queueCounts(),
        ], "Cleared {$deletedCount} queued item(s).");
    }

    private function reclaimExpiredLeases(): int
    {
        $now = now();
        $staleCutoff = $now->copy()->subMinutes(self::STALE_PROCESSING_MINUTES);

        return ProductUpdateQueueItem::query()
            ->where('status', ProductUpdateQueueItem::STATUS_PROCESSING)
            ->where(static function ($builder) use ($now, $staleCutoff): void {
                $builder->where('lease_expires_at', '<', $now)
                    ->orWhere(static function ($legacy) use ($staleCutoff): void {
                        $legacy->whereNull('lease_expires_at')
                            ->where('started_at', '<', $staleCutoff);
                    });
            })
            ->update([
                'status' => ProductUpdateQueueItem::STATUS_PENDING,
                'claimed_by' => null,
                'worker_id' => null,
                'started_at' => null,
                'lease_expires_at' => null,
                'updated_at' => $now,
            ]);
    }

    private function hasActiveLease(ProductUpdateQueueItem $item): bool
    {
        if ($item->status !== ProductUpdateQueueItem::STATUS_PROCESSING) {
            return false;
        }

        if ($item->lease_expires_at !== null) {
            return $item->lease_expires_at->isFuture();
        }

        return $item->started_at !== null
            && $item->started_at->gt(now()->subMinutes(self::STALE_PROCESSING_MINUTES));
    }

    /** @return array{pending: int, delayed_pending: int, processing: int, completed: int, failed: int} */
    private function queueCounts(): array
    {
        $counts = ProductUpdateQueueItem::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $delayedPending = ProductUpdateQueueItem::query()
            ->where('status', ProductUpdateQueueItem::STATUS_PENDING)
            ->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '>', now())
            ->count();

        return [
            'pending' => (int) ($counts[ProductUpdateQueueItem::STATUS_PENDING] ?? 0),
            'delayed_pending' => (int) $delayedPending,
            'processing' => (int) ($counts[ProductUpdateQueueItem::STATUS_PROCESSING] ?? 0),
            'completed' => (int) ($counts[ProductUpdateQueueItem::STATUS_COMPLETED] ?? 0),
            'failed' => (int) ($counts[ProductUpdateQueueItem::STATUS_FAILED] ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeItem(ProductUpdateQueueItem $item): array
    {
        $product = $item->product;
        $source = $item->productSource;

        return [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'product_source_id' => $item->product_source_id,
            'status' => $item->status,
            'attempts' => $item->attempts,
            'max_attempts' => $item->max_attempts ?? 3,
            'claimed_by' => $item->claimed_by,
            'claimed_by_email' => $item->claimedBy?->email,
            'worker_id' => $item->worker_id,
            'lease_expires_at' => $item->lease_expires_at,
            'next_attempt_at' => $item->next_attempt_at,
            'error_message' => $item->error_message,
            'requested_at' => $item->requested_at,
            'started_at' => $item->started_at,
            'completed_at' => $item->completed_at,
            'product_name' => $product?->name,
            'product_status' => $product?->status,
            'product_price_ngn' => $product?->price,
            'product_updated_at' => $product?->updated_at,
            'supplier' => $source?->supplier,
            'external_product_id' => $source?->external_product_id,
            'supplier_url' => $source?->supplier_url,
            'current_supplier_price' => $source?->supplier_price,
            'currency' => $source?->supplier_currency ?? 'USD',
            'weight_lb' => $source?->weight_lb,
            'last_synced_at' => $source?->last_synced_at,
        ];
    }
}
