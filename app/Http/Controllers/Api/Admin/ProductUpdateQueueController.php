<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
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

        // Reclaim stale processing items (e.g. browser closed mid-scrape) back to pending
        ProductUpdateQueueItem::query()
            ->where('status', ProductUpdateQueueItem::STATUS_PROCESSING)
            ->where('started_at', '<', now()->subMinutes(self::STALE_PROCESSING_MINUTES))
            ->update([
                'status' => ProductUpdateQueueItem::STATUS_PENDING,
                'started_at' => null,
            ]);

        $statuses = isset($data['status'])
            ? array_values(array_filter(array_map('trim', explode(',', $data['status']))))
            : [ProductUpdateQueueItem::STATUS_PENDING, ProductUpdateQueueItem::STATUS_PROCESSING];

        $limit = (int) ($data['limit'] ?? 50);

        $items = ProductUpdateQueueItem::query()
            ->with([
                'product:id,name,status,price,updated_at',
                'productSource:id,product_id,supplier,external_product_id,supplier_url,supplier_price,supplier_currency,weight_lb,last_synced_at',
            ])
            ->whereIn('status', $statuses)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $counts = ProductUpdateQueueItem::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return $this->success([
            'items' => $items->map(fn (ProductUpdateQueueItem $item): array => $this->serializeItem($item))->values(),
            'counts' => [
                'pending' => (int) ($counts[ProductUpdateQueueItem::STATUS_PENDING] ?? 0),
                'processing' => (int) ($counts[ProductUpdateQueueItem::STATUS_PROCESSING] ?? 0),
                'completed' => (int) ($counts[ProductUpdateQueueItem::STATUS_COMPLETED] ?? 0),
                'failed' => (int) ($counts[ProductUpdateQueueItem::STATUS_FAILED] ?? 0),
            ],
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

    public function claim(ProductUpdateQueueItem $queueItem): JsonResponse
    {
        if ($queueItem->status === ProductUpdateQueueItem::STATUS_COMPLETED) {
            return $this->error('This update queue item is already completed.', 409);
        }

        $isStale = $queueItem->status === ProductUpdateQueueItem::STATUS_PROCESSING
            && $queueItem->started_at !== null
            && $queueItem->started_at->gt(now()->subMinutes(self::STALE_PROCESSING_MINUTES));

        if ($isStale) {
            return $this->error('This update queue item is currently being processed.', 409);
        }

        $queueItem->forceFill([
            'status' => ProductUpdateQueueItem::STATUS_PROCESSING,
            'attempts' => $queueItem->attempts + 1,
            'started_at' => now(),
            'error_message' => null,
        ])->save();

        $queueItem->load([
            'product:id,name,status,price,updated_at',
            'productSource:id,product_id,supplier,external_product_id,supplier_url,supplier_price,supplier_currency,weight_lb,last_synced_at',
        ]);

        return $this->success($this->serializeItem($queueItem), 'Queue item claimed.');
    }

    public function complete(
        Request $request,
        ProductUpdateQueueItem $queueItem,
        SupplierProductImportService $importer,
        CatalogCache $catalogCache,
        AuditEventService $auditEvents,
    ): JsonResponse {
        $data = $request->validate([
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

        $queueItem->load(['product.latestSource', 'productSource']);
        /** @var ProductSource|null $source */
        $source = $queueItem->productSource ?? $queueItem->product?->latestSource;
        if (! $source) {
            $queueItem->forceFill([
                'status' => ProductUpdateQueueItem::STATUS_FAILED,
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
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ])->save();

            return $this->error($e->getMessage(), 422);
        }

        $queueItem->forceFill([
            'status' => ProductUpdateQueueItem::STATUS_COMPLETED,
            'error_message' => null,
            'completed_at' => now(),
        ])->save();

        $catalogCache->invalidateCatalog();

        $auditEvents->record(
            action: 'product_update_queue.completed',
            actor: $request->user('api'),
            subject: $updatedSource->product,
            after: [
                'queue_item_id' => $queueItem->id,
                'supplier_price' => $updatedSource->supplier_price,
                'final_price_ngn' => $updatedSource->final_price_ngn,
                'pricing_status' => $updatedSource->pricing_status,
            ],
        );

        return $this->success([
            'queue_item' => $this->serializeItem($queueItem->fresh(['product', 'productSource'])),
            'product_id' => $updatedSource->product_id,
            'final_price_ngn' => $updatedSource->final_price_ngn,
            'pricing_status' => $updatedSource->pricing_status,
            'last_synced_at' => $updatedSource->last_synced_at,
        ], 'Product updated from supplier.');
    }

    public function fail(Request $request, ProductUpdateQueueItem $queueItem): JsonResponse
    {
        $data = $request->validate([
            'error_message' => ['required', 'string', 'max:1000'],
        ]);

        $queueItem->forceFill([
            'status' => ProductUpdateQueueItem::STATUS_FAILED,
            'error_message' => $data['error_message'],
            'completed_at' => now(),
        ])->save();

        return $this->success(
            $this->serializeItem($queueItem->fresh(['product', 'productSource'])),
            'Update queue item marked failed.'
        );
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
