<?php

namespace App\Services\Procurement;

use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Procurement\SupplierOrder;
use App\Models\Procurement\SupplierOrderEvent;
use App\Models\Product\ProductSource;
use App\Models\Product\ProductVariant;
use App\Models\User;
use App\Services\Admin\AuditEventService;
use App\Services\Analytics\AnalyticsCache;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Order\OrderLifecycleService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProcurementQueueService
{
    public const ELIGIBLE_ORDER_STATUSES = ['confirmed', 'processing'];

    private const SUPPLIER_LABELS = [
        'amazon' => 'Amazon',
        'walmart' => 'Walmart',
        'ebay' => 'eBay',
        'macys' => "Macy's",
        'unmapped' => 'Unmapped / Manual',
    ];

    private const DEFAULT_HOSTS = [
        'amazon' => 'www.amazon.com',
        'walmart' => 'www.walmart.com',
        'ebay' => 'www.ebay.com',
        'macys' => 'www.macys.com',
    ];

    public function __construct(
        private readonly AuditEventService $auditEvents,
        private readonly OrderLifecycleService $orderLifecycle,
        private readonly CurrencyExchangeService $exchangeRates,
        private readonly AnalyticsCache $analyticsCache,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listQueue(array $filters = []): array
    {
        $purchaseState = strtolower((string) ($filters['purchase_state'] ?? 'to_buy'));
        if (! in_array($purchaseState, ['to_buy', 'bought', 'all'], true)) {
            $purchaseState = 'to_buy';
        }

        $supplierFilter = isset($filters['supplier']) && trim((string) $filters['supplier']) !== ''
            ? strtolower(trim((string) $filters['supplier']))
            : null;
        $search = isset($filters['q']) && trim((string) $filters['q']) !== ''
            ? mb_strtolower(trim((string) $filters['q']))
            : null;
        $orderIdFilter = isset($filters['order_id']) && is_numeric($filters['order_id'])
            ? (int) $filters['order_id']
            : null;

        $query = OrderItem::query()
            ->with([
                'order:id,number,user_id,status,payment_status,contact_email,created_at',
                'order.user:id,username,email',
                'order.user.profile:id,user_id,first_name,middle_name,last_name',
                'product' => fn ($pq) => $pq->withTrashed()->select(['id', 'name', 'slug', 'sku', 'images', 'price'])->with('sources'),
                'variant:id,product_id,sku,attributes,images,price',
                'supplierOrders.purchasedBy:id,username,email',
            ])
            ->whereHas('order', function ($orderQuery) use ($orderIdFilter): void {
                $orderQuery
                    ->where('payment_status', 'paid')
                    ->whereIn('status', self::ELIGIBLE_ORDER_STATUSES);

                if ($orderIdFilter !== null) {
                    $orderQuery->where('id', $orderIdFilter);
                }
            })
            ->orderByDesc('id');

        /** @var Collection<int, OrderItem> $orderItems */
        $orderItems = $query->get();

        $allMapped = $orderItems->map(fn (OrderItem $item): array => $this->formatQueueItem($item));

        // Summary counts are computed across ALL eligible paid items so supplier badges stay accurate
        $toBuyAll = $allMapped->filter(fn (array $row): bool => ! $row['purchased'])->values();
        $boughtAll = $allMapped->filter(fn (array $row): bool => $row['purchased'])->values();

        $bySupplierSummary = [];
        foreach ($toBuyAll as $row) {
            $sup = $row['supplier'];
            if (! isset($bySupplierSummary[$sup])) {
                $bySupplierSummary[$sup] = [
                    'supplier' => $sup,
                    'label' => self::SUPPLIER_LABELS[$sup] ?? ucfirst($sup),
                    'lines' => 0,
                    'units' => 0,
                    'estimated_total' => 0.0,
                    'currency' => $row['supplier_currency'] ?? 'USD',
                ];
            }
            $bySupplierSummary[$sup]['lines'] += 1;
            $bySupplierSummary[$sup]['units'] += $row['quantity'];
            if ($row['supplier_unit_price'] !== null) {
                $bySupplierSummary[$sup]['estimated_total'] = round(
                    $bySupplierSummary[$sup]['estimated_total'] + ($row['supplier_unit_price'] * $row['quantity']),
                    2
                );
            }
        }

        // Apply requested filters to the returned items and grouped supplier sections
        $filtered = $allMapped->filter(function (array $row) use ($purchaseState, $supplierFilter, $search): bool {
            if ($purchaseState === 'to_buy' && $row['purchased']) {
                return false;
            }
            if ($purchaseState === 'bought' && ! $row['purchased']) {
                return false;
            }
            if ($supplierFilter !== null && $row['supplier'] !== $supplierFilter) {
                return false;
            }
            if ($search !== null) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $row['order_number'],
                    $row['customer_name'],
                    $row['product_name'],
                    $row['sku'],
                    $row['supplier'],
                    $row['external_product_id'],
                    $row['external_variant_id'],
                    $row['supplier_order']['external_supplier_order_id'] ?? null,
                    json_encode($row['selected_options']),
                ])));
                if (! str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        })->values();

        $supplierGroups = $this->buildSupplierGroups($filtered);

        return [
            'summary' => [
                'total_to_buy_lines' => $toBuyAll->count(),
                'total_to_buy_units' => (int) $toBuyAll->sum('quantity'),
                'total_bought_lines' => $boughtAll->count(),
                'total_bought_units' => (int) $boughtAll->sum('quantity'),
                'by_supplier' => array_values($bySupplierSummary),
            ],
            'suppliers' => $supplierGroups,
            'items' => $filtered->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function markPurchased(array $data, User $actor, string $sourceChannel = 'extension'): array
    {
        $orderItemIds = array_values(array_unique(array_map('intval', $data['order_item_ids'] ?? [])));
        if ($orderItemIds === []) {
            throw ValidationException::withMessages([
                'order_item_ids' => ['Select at least one order item to mark as bought.'],
            ]);
        }

        $externalSupplierOrderId = isset($data['external_supplier_order_id']) && trim((string) $data['external_supplier_order_id']) !== ''
            ? trim((string) $data['external_supplier_order_id'])
            : null;
        $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
            ? trim((string) $data['notes'])
            : null;
        $itemCosts = is_array($data['item_costs'] ?? null) ? $data['item_costs'] : [];
        $advanceOrder = array_key_exists('advance_order_to_processing', $data)
            ? (bool) $data['advance_order_to_processing']
            : true;
        $batchReference = 'PROC-'.strtoupper((string) Str::ulid());

        $result = DB::transaction(function () use (
            $orderItemIds,
            $externalSupplierOrderId,
            $notes,
            $itemCosts,
            $advanceOrder,
            $batchReference,
            $actor,
            $sourceChannel,
        ): array {
            /** @var Collection<int, OrderItem> $items */
            $items = OrderItem::query()
                ->whereIn('id', $orderItemIds)
                ->with([
                    'order',
                    'product' => fn ($pq) => $pq->withTrashed()->with(['sources.approvedPriceQuote', 'sources.currentPriceQuote']),
                    'variant',
                    'supplierOrders',
                ])
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $purchasedOrders = [];
            $purchasedOrderItemIds = [];
            $alreadyPurchasedIds = [];
            $skippedIneligibleIds = [];
            $touchedOrderIds = [];
            $now = now();

            foreach ($orderItemIds as $itemId) {
                /** @var OrderItem|null $item */
                $item = $items->get($itemId);
                if (! $item || ! $item->order) {
                    $skippedIneligibleIds[] = $itemId;
                    continue;
                }

                $order = $item->order;
                if ($order->payment_status !== 'paid' || ! in_array($order->status, self::ELIGIBLE_ORDER_STATUSES, true)) {
                    $skippedIneligibleIds[] = $itemId;
                    continue;
                }

                $existingActive = $item->activePurchasedSupplierOrder();
                if ($existingActive) {
                    $alreadyPurchasedIds[] = $itemId;
                    continue;
                }

                $resolved = $this->resolveSupplierDetails($item);
                $supplierName = $resolved['supplier'] !== 'unmapped'
                    ? $resolved['supplier']
                    : strtolower(trim((string) ($data['supplier'] ?? 'manual')));

                $overrideCost = $itemCosts[(string) $itemId] ?? $itemCosts[$itemId] ?? null;
                $unitCost = is_numeric($overrideCost) && (float) $overrideCost >= 0
                    ? (float) $overrideCost
                    : ($resolved['supplier_unit_price'] ?? 0.0);
                $totalCost = round($unitCost * max(1, (int) $item->quantity), 2);
                $currency = strtoupper((string) ($resolved['supplier_currency'] ?? 'USD'));
                $qty = max(1, (int) $item->quantity);
                $latestSource = $item->product?->sources?->sortByDesc('id')->first();
                $breakdown = $latestSource?->approvedPriceQuote?->cost_breakdown
                    ?? $latestSource?->currentPriceQuote?->cost_breakdown
                    ?? $latestSource?->cost_breakdown;

                if ($currency === 'NGN') {
                    $fxRate = 1.0;
                } elseif (
                    is_array($breakdown)
                    && strtoupper((string) ($breakdown['supplier_currency'] ?? '')) === $currency
                    && (float) ($breakdown['supplier_effective_rate_ngn'] ?? 0) > 1.0
                ) {
                    $fxRate = (float) $breakdown['supplier_effective_rate_ngn'];
                } else {
                    try {
                        $fxRate = $this->exchangeRates->marketRateToNaira($currency);
                    } catch (\Throwable) {
                        $fxRate = 1.0;
                    }
                }

                $localCostNgn = round($totalCost * $fxRate, 2);
                $unitShippingAndTaxNgn = is_array($breakdown)
                    ? (float) ($breakdown['sales_tax_ngn'] ?? 0)
                        + (float) ($breakdown['air_cargo_ngn'] ?? 0)
                        + (float) ($breakdown['processing_fee_ngn'] ?? 0)
                        + (! empty($breakdown['local_shipping_included']) ? (float) ($breakdown['local_shipping_ngn'] ?? 0) : 0.0)
                    : 0.0;
                $unitCustomsNgn = is_array($breakdown) ? (float) ($breakdown['customs_ngn'] ?? 0) : 0.0;

                // Promote an existing pending/quoted SupplierOrder if present, otherwise create a fresh one
                $pendingOrder = $item->supplierOrders->first(
                    fn (SupplierOrder $so): bool => in_array($so->status, ['pending', 'quoted'], true)
                );

                $payload = [
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'quantity' => $qty,
                    'supplier' => $supplierName,
                    'external_product_id' => $resolved['external_product_id'],
                    'external_variant_id' => $resolved['external_variant_id'],
                    'supplier_product_url' => $resolved['target_url'],
                    'external_supplier_order_id' => $externalSupplierOrderId,
                    'batch_reference' => $batchReference,
                    'status' => 'purchased',
                    'procurement_cost_amount' => $totalCost,
                    'procurement_cost_currency' => strlen($currency) === 3 ? $currency : 'USD',
                    'exchange_rate' => round($fxRate, 4),
                    'local_cost_amount' => $localCostNgn,
                    'shipping_cost_amount' => round($unitShippingAndTaxNgn * $qty, 2),
                    'customs_cost_amount' => round($unitCustomsNgn * $qty, 2),
                    'purchased_at' => $now,
                    'purchased_by' => $actor->id,
                    'notes' => $notes,
                    'metadata' => [
                        'order_number' => $order->number,
                        'product_name' => $item->product_name,
                        'sku' => $item->sku,
                        'selected_options' => $item->selected_options ?? [],
                        'unit_cost' => $unitCost,
                        'source_channel' => $sourceChannel,
                    ],
                ];

                if ($pendingOrder) {
                    $pendingOrder->update($payload);
                    $supplierOrder = $pendingOrder->fresh();
                } else {
                    $supplierOrder = SupplierOrder::create(array_merge($payload, [
                        'created_by' => $actor->id,
                    ]));
                }

                $eventDesc = $externalSupplierOrderId
                    ? "Purchased {$item->quantity}x from {$supplierName} (Supplier Order #{$externalSupplierOrderId})."
                    : "Purchased {$item->quantity}x from {$supplierName}.";

                SupplierOrderEvent::create([
                    'supplier_order_id' => $supplierOrder->id,
                    'status' => 'purchased',
                    'description' => $eventDesc,
                    'location' => 'Supplier Checkout',
                    'actor_id' => $actor->id,
                    'source' => $sourceChannel,
                    'metadata' => [
                        'batch_reference' => $batchReference,
                        'external_supplier_order_id' => $externalSupplierOrderId,
                    ],
                    'created_at' => $now,
                ]);

                $this->auditEvents->record(
                    action: 'procurement.item_marked_purchased',
                    actor: $actor,
                    subject: $supplierOrder,
                    reason: $externalSupplierOrderId ?? $batchReference,
                    after: [
                        'order_id' => $order->id,
                        'order_item_id' => $item->id,
                        'supplier' => $supplierName,
                        'external_supplier_order_id' => $externalSupplierOrderId,
                        'status' => 'purchased',
                    ],
                    metadata: [
                        'batch_reference' => $batchReference,
                        'source_channel' => $sourceChannel,
                    ],
                );

                $purchasedOrders[] = $supplierOrder;
                $purchasedOrderItemIds[] = $item->id;
                $touchedOrderIds[] = $order->id;
            }

            if ($purchasedOrderItemIds === [] && $alreadyPurchasedIds === [] && $skippedIneligibleIds !== []) {
                throw ValidationException::withMessages([
                    'order_item_ids' => ['None of the selected items belong to a paid confirmed or processing order.'],
                ]);
            }

            $advancedOrderIds = [];
            if ($advanceOrder && $touchedOrderIds !== []) {
                foreach (array_values(array_unique($touchedOrderIds)) as $oid) {
                    $order = Order::query()->with(['items.supplierOrders'])->find($oid);
                    if (! $order || $order->status !== 'confirmed' || $order->items->isEmpty()) {
                        continue;
                    }
                    $allBought = $order->items->every(
                        fn (OrderItem $line): bool => $line->activePurchasedSupplierOrder() !== null
                    );
                    if ($allBought) {
                        $this->orderLifecycle->transition(
                            $order,
                            'processing',
                            [
                                'note' => $externalSupplierOrderId
                                    ? "All items purchased from supplier (Ref: {$externalSupplierOrderId})."
                                    : 'All items purchased from supplier(s).',
                            ],
                            $actor->id
                        );
                        $advancedOrderIds[] = $order->id;
                    }
                }
            }

            return [
                'batch_reference' => $batchReference,
                'purchased_count' => count($purchasedOrderItemIds),
                'purchased_order_item_ids' => $purchasedOrderItemIds,
                'already_purchased_ids' => $alreadyPurchasedIds,
                'skipped_ineligible_ids' => $skippedIneligibleIds,
                'advanced_order_ids' => $advancedOrderIds,
                'supplier_orders' => collect($purchasedOrders)->map(fn (SupplierOrder $so): array => [
                    'id' => $so->id,
                    'order_id' => $so->order_id,
                    'order_item_id' => $so->order_item_id,
                    'supplier' => $so->supplier,
                    'status' => $so->status,
                    'external_supplier_order_id' => $so->external_supplier_order_id,
                    'batch_reference' => $so->batch_reference,
                    'purchased_at' => $so->purchased_at?->toISOString(),
                ])->all(),
            ];
        });

        $this->analyticsCache->invalidate();

        return $result;
    }

    /**
     * Revert purchased order items back to the To Buy queue by cancelling their active SupplierOrder.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function unmarkPurchased(array $data, User $actor): array
    {
        $orderItemIds = array_values(array_unique(array_map('intval', $data['order_item_ids'] ?? [])));
        $reason = isset($data['reason']) && trim((string) $data['reason']) !== ''
            ? trim((string) $data['reason'])
            : 'Reverted to supplier buy queue by admin.';

        if ($orderItemIds === []) {
            throw ValidationException::withMessages([
                'order_item_ids' => ['Select at least one order item to revert.'],
            ]);
        }

        $result = DB::transaction(function () use ($orderItemIds, $reason, $actor): array {
            $activeOrders = SupplierOrder::query()
                ->whereIn('order_item_id', $orderItemIds)
                ->whereIn('status', SupplierOrder::ACTIVE_PURCHASED_STATUSES)
                ->lockForUpdate()
                ->get();

            $revertedItemIds = [];
            $now = now();

            foreach ($activeOrders as $supplierOrder) {
                $before = $supplierOrder->status;
                $supplierOrder->update([
                    'status' => 'cancelled',
                    'notes' => trim(($supplierOrder->notes ? $supplierOrder->notes."\n" : '')."[Reverted] {$reason}"),
                ]);

                SupplierOrderEvent::create([
                    'supplier_order_id' => $supplierOrder->id,
                    'status' => 'cancelled',
                    'description' => $reason,
                    'actor_id' => $actor->id,
                    'source' => 'staff',
                    'created_at' => $now,
                ]);

                $this->auditEvents->record(
                    action: 'procurement.item_unmarked_purchased',
                    actor: $actor,
                    subject: $supplierOrder,
                    reason: $reason,
                    before: ['status' => $before],
                    after: ['status' => 'cancelled'],
                    metadata: ['order_item_id' => $supplierOrder->order_item_id],
                );

                if ($supplierOrder->order_item_id) {
                    $revertedItemIds[] = (int) $supplierOrder->order_item_id;
                }
            }

            return [
                'reverted_count' => count($revertedItemIds),
                'reverted_order_item_ids' => array_values(array_unique($revertedItemIds)),
            ];
        });

        $this->analyticsCache->invalidate();

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatQueueItem(OrderItem $item): array
    {
        $order = $item->order;
        $resolved = $this->resolveSupplierDetails($item);
        $activeSupplierOrder = $item->activePurchasedSupplierOrder();

        $selectedOptions = ProductVariant::normalizeAttributeMap(
            is_array($item->selected_options) && $item->selected_options !== []
                ? $item->selected_options
                : ($item->variant?->normalizedAttributes() ?? [])
        );

        $imageUrl = $this->resolveImageUrl($item);
        $customerName = trim((string) ($order?->user?->profile?->full_name ?? ''))
            ?: ($order?->user?->username
                ?? $order?->contact_email
                ?? 'Customer');

        return [
            'order_item_id' => (int) $item->id,
            'order_id' => (int) $item->order_id,
            'order_number' => (string) ($order?->number ?? "#{$item->order_id}"),
            'order_status' => (string) ($order?->status ?? 'confirmed'),
            'ordered_at' => $order?->created_at?->toISOString(),
            'customer_name' => (string) $customerName,
            'product_id' => (int) $item->product_id,
            'product_name' => (string) $item->product_name,
            'image_url' => $imageUrl,
            'variant_id' => $item->variant_id ? (int) $item->variant_id : null,
            'sku' => $item->sku ?: $item->variant?->sku,
            'selected_options' => $selectedOptions,
            'quantity' => max(1, (int) $item->quantity),
            'unit_price_ngn' => (float) $item->unit_price,
            'line_total_ngn' => (float) $item->line_total,
            'supplier' => $resolved['supplier'],
            'supplier_label' => self::SUPPLIER_LABELS[$resolved['supplier']] ?? ucfirst($resolved['supplier']),
            'supplier_host' => $resolved['host'],
            'external_product_id' => $resolved['external_product_id'],
            'external_variant_id' => $resolved['external_variant_id'],
            'supplier_url' => $resolved['target_url'],
            'supplier_unit_price' => $resolved['supplier_unit_price'],
            'supplier_currency' => $resolved['supplier_currency'],
            'resolution_status' => $resolved['resolution_status'],
            'resolution_note' => $resolved['resolution_note'],
            'purchased' => $activeSupplierOrder !== null,
            'supplier_order' => $activeSupplierOrder ? [
                'id' => (int) $activeSupplierOrder->id,
                'status' => $activeSupplierOrder->status,
                'external_supplier_order_id' => $activeSupplierOrder->external_supplier_order_id,
                'batch_reference' => $activeSupplierOrder->batch_reference,
                'purchased_at' => $activeSupplierOrder->purchased_at?->toISOString(),
                'purchased_by' => $activeSupplierOrder->purchasedBy ? [
                    'id' => $activeSupplierOrder->purchasedBy->id,
                    'username' => $activeSupplierOrder->purchasedBy->username,
                    'email' => $activeSupplierOrder->purchasedBy->email,
                ] : null,
                'notes' => $activeSupplierOrder->notes,
            ] : null,
        ];
    }

    /**
     * Resolve supplier product/variant identifiers and direct supplier URL for an order item.
     *
     * @return array{
     *     supplier: string,
     *     host: string,
     *     external_product_id: string|null,
     *     external_variant_id: string|null,
     *     target_url: string|null,
     *     supplier_unit_price: float|null,
     *     supplier_currency: string,
     *     resolution_status: string,
     *     resolution_note: string|null
     * }
     */
    public function resolveSupplierDetails(OrderItem $item): array
    {
        /** @var ProductSource|null $source */
        $source = $item->product?->sources?->sortByDesc('id')->first()
            ?? ($item->product_id
                ? ProductSource::query()->where('product_id', $item->product_id)->latest('id')->first()
                : null);
        if (! $source) {
            return [
                'supplier' => 'unmapped',
                'host' => 'manual',
                'external_product_id' => null,
                'external_variant_id' => null,
                'target_url' => null,
                'supplier_unit_price' => null,
                'supplier_currency' => 'USD',
                'resolution_status' => 'unmapped_supplier',
                'resolution_note' => 'Product has no linked supplier source; purchase manually.',
            ];
        }

        $supplier = strtolower(trim((string) $source->supplier)) ?: 'unmapped';
        $externalProductId = trim((string) ($source->external_product_id ?? '')) ?: null;
        $rawUrl = trim((string) ($source->supplier_url ?? '')) ?: null;
        $parsedHost = $rawUrl ? strtolower((string) parse_url($rawUrl, PHP_URL_HOST)) : '';
        $host = $parsedHost !== '' ? $parsedHost : (self::DEFAULT_HOSTS[$supplier] ?? 'manual');
        $currency = strtoupper(trim((string) ($source->supplier_currency ?? 'USD'))) ?: 'USD';
        $basePrice = is_numeric($source->supplier_price) && (float) $source->supplier_price > 0
            ? round((float) $source->supplier_price, 2)
            : null;

        $hasVariant = $item->variant_id !== null
            || (is_array($item->selected_options) && $item->selected_options !== []);

        $matchedVariant = null;
        if ($hasVariant && is_array($source->variants) && $source->variants !== []) {
            $matchedVariant = $this->matchSourceVariant($item, $source->variants);
        }

        $externalVariantId = null;
        $unitPrice = $basePrice;
        $resolutionStatus = 'resolved';
        $resolutionNote = null;

        if ($matchedVariant !== null) {
            $candidateId = trim((string) ($matchedVariant['id'] ?? $matchedVariant['sku'] ?? ''));
            $externalVariantId = $candidateId !== '' ? $candidateId : null;
            if (isset($matchedVariant['price']) && is_numeric($matchedVariant['price']) && (float) $matchedVariant['price'] > 0) {
                $unitPrice = round((float) $matchedVariant['price'], 2);
            }
        } elseif ($hasVariant) {
            // Check whether item SKU itself is already a valid supplier variant identifier (e.g. Amazon ASIN)
            $skuCandidate = strtoupper(trim((string) ($item->sku ?: $item->variant?->sku ?: '')));
            if ($supplier === 'amazon' && preg_match('/^[A-Z0-9]{10}$/', $skuCandidate) === 1) {
                $externalVariantId = $skuCandidate;
            } elseif ($supplier === 'walmart' && preg_match('/^\d{5,15}$/', $skuCandidate) === 1) {
                $externalVariantId = $skuCandidate;
            } elseif ($supplier === 'macys') {
                $resolutionStatus = 'resolved';
                $resolutionNote = 'Select variation options on Macy\'s page during cart add.';
            } else {
                $resolutionStatus = 'fallback_product_only';
                $resolutionNote = 'Exact supplier variant ID not found; verify selected options on supplier page.';
            }
        }

        $targetUrl = $this->buildSupplierTargetUrl($supplier, $host, $externalProductId, $externalVariantId, $rawUrl);

        return [
            'supplier' => $supplier,
            'host' => $host,
            'external_product_id' => $externalProductId,
            'external_variant_id' => $externalVariantId,
            'target_url' => $targetUrl,
            'supplier_unit_price' => $unitPrice,
            'supplier_currency' => $currency,
            'resolution_status' => $resolutionStatus,
            'resolution_note' => $resolutionNote,
        ];
    }

    /**
     * @param  array<int, mixed>  $sourceVariants
     * @return array<string, mixed>|null
     */
    private function matchSourceVariant(OrderItem $item, array $sourceVariants): ?array
    {
        $targetVariantId = $item->variant_id ? (int) $item->variant_id : null;
        $targetSku = strtoupper(trim((string) ($item->sku ?: $item->variant?->sku ?: '')));
        $targetAttrs = ProductVariant::normalizeAttributeMap(
            is_array($item->selected_options) && $item->selected_options !== []
                ? $item->selected_options
                : ($item->variant?->normalizedAttributes() ?? [])
        );
        $targetSig = $this->attributeSignature($targetAttrs);

        // Tier 1: exact Limitra variant_id link
        if ($targetVariantId !== null) {
            foreach ($sourceVariants as $raw) {
                if (is_array($raw) && isset($raw['variant_id']) && (int) $raw['variant_id'] === $targetVariantId) {
                    return $raw;
                }
            }
        }

        // Tier 2: SKU or supplier ID exact match
        if ($targetSku !== '') {
            foreach ($sourceVariants as $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $candSku = strtoupper(trim((string) ($raw['sku'] ?? '')));
                $candId = strtoupper(trim((string) ($raw['id'] ?? '')));
                if (($candSku !== '' && $candSku === $targetSku) || ($candId !== '' && $candId === $targetSku)) {
                    return $raw;
                }
            }
        }

        // Tier 3: normalized selected_options / attributes signature
        if ($targetSig !== '') {
            foreach ($sourceVariants as $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $rawAttrs = is_array($raw['selected_options'] ?? null) && $raw['selected_options'] !== []
                    ? $raw['selected_options']
                    : (is_array($raw['attributes'] ?? null) ? $raw['attributes'] : []);
                $norm = ProductVariant::normalizeAttributeMap(
                    $rawAttrs,
                    isset($raw['label']) ? (string) $raw['label'] : null,
                    isset($raw['value']) ? (string) $raw['value'] : null,
                );
                if ($this->attributeSignature($norm) === $targetSig) {
                    return $raw;
                }
            }
        }

        return null;
    }

    /** @param array<string, string> $attrs */
    private function attributeSignature(array $attrs): string
    {
        if ($attrs === []) {
            return '';
        }
        $normalized = [];
        foreach ($attrs as $k => $v) {
            $normalized[mb_strtolower(trim($k))] = mb_strtolower(trim($v));
        }
        ksort($normalized);

        return json_encode($normalized) ?: '';
    }

    private function buildSupplierTargetUrl(
        string $supplier,
        string $host,
        ?string $externalProductId,
        ?string $externalVariantId,
        ?string $rawUrl,
    ): ?string {
        if ($supplier === 'amazon') {
            $asin = $externalVariantId ?: $externalProductId;
            if ($asin) {
                return "https://{$host}/dp/".rawurlencode($asin);
            }
        } elseif ($supplier === 'walmart') {
            $itemId = $externalVariantId ?: $externalProductId;
            if ($itemId) {
                return "https://{$host}/ip/".rawurlencode($itemId);
            }
        } elseif ($supplier === 'ebay') {
            if ($externalProductId) {
                $base = "https://{$host}/itm/".rawurlencode($externalProductId);
                if ($externalVariantId && preg_match('/^\d{6,18}$/', $externalVariantId) === 1) {
                    return $base.'?var='.rawurlencode($externalVariantId);
                }

                return $base;
            }
        }

        return $rawUrl;
    }

    private function resolveImageUrl(OrderItem $item): ?string
    {
        $varImages = is_array($item->variant?->images) ? $item->variant->images : [];
        if ($varImages !== []) {
            $first = $varImages[0];

            return is_string($first) ? $first : (is_array($first) ? ($first['url'] ?? $first['path'] ?? null) : null);
        }

        $prodImages = is_array($item->product?->images) ? $item->product->images : [];
        if ($prodImages !== []) {
            $first = $prodImages[0];

            return is_string($first) ? $first : (is_array($first) ? ($first['url'] ?? $first['path'] ?? null) : null);
        }

        return null;
    }

    /**
     * Group queue items by supplier + regional host and consolidate duplicate supplier items for cart runs.
     *
     * @param  Collection<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function buildSupplierGroups(Collection $items): array
    {
        $groups = [];

        foreach ($items as $item) {
            $key = $item['supplier'].':'.$item['supplier_host'];
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'group_key' => $key,
                    'supplier' => $item['supplier'],
                    'supplier_label' => $item['supplier_label'],
                    'host' => $item['supplier_host'],
                    'lines_count' => 0,
                    'units_count' => 0,
                    'estimated_total' => 0.0,
                    'currency' => $item['supplier_currency'] ?? 'USD',
                    'items' => [],
                    '_batches' => [],
                ];
            }

            $groups[$key]['lines_count'] += 1;
            $groups[$key]['units_count'] += $item['quantity'];
            if ($item['supplier_unit_price'] !== null) {
                $groups[$key]['estimated_total'] = round(
                    $groups[$key]['estimated_total'] + ($item['supplier_unit_price'] * $item['quantity']),
                    2
                );
            }
            $groups[$key]['items'][] = $item;

            // Consolidate identical supplier items/variations across customer orders into single cart lines
            $batchKey = ($item['external_variant_id'] ?: $item['external_product_id'] ?: $item['sku'] ?: ('item-'.$item['order_item_id']))
                .'|'.json_encode($item['selected_options']);
            if (! isset($groups[$key]['_batches'][$batchKey])) {
                $groups[$key]['_batches'][$batchKey] = [
                    'batch_key' => $batchKey,
                    'supplier' => $item['supplier'],
                    'host' => $item['supplier_host'],
                    'external_product_id' => $item['external_product_id'],
                    'external_variant_id' => $item['external_variant_id'],
                    'supplier_url' => $item['supplier_url'],
                    'product_name' => $item['product_name'],
                    'image_url' => $item['image_url'],
                    'selected_options' => $item['selected_options'],
                    'resolution_status' => $item['resolution_status'],
                    'resolution_note' => $item['resolution_note'],
                    'quantity' => 0,
                    'order_item_ids' => [],
                    'order_numbers' => [],
                ];
            }
            $groups[$key]['_batches'][$batchKey]['quantity'] += $item['quantity'];
            $groups[$key]['_batches'][$batchKey]['order_item_ids'][] = $item['order_item_id'];
            if (! in_array($item['order_number'], $groups[$key]['_batches'][$batchKey]['order_numbers'], true)) {
                $groups[$key]['_batches'][$batchKey]['order_numbers'][] = $item['order_number'];
            }
        }

        $out = [];
        foreach ($groups as $g) {
            $g['cart_batches'] = array_values($g['_batches']);
            unset($g['_batches']);
            $out[] = $g;
        }

        // Put mapped suppliers first (sorted by lines desc), unmapped last
        usort($out, function (array $a, array $b): int {
            if ($a['supplier'] === 'unmapped' && $b['supplier'] !== 'unmapped') {
                return 1;
            }
            if ($b['supplier'] === 'unmapped' && $a['supplier'] !== 'unmapped') {
                return -1;
            }

            return $b['lines_count'] <=> $a['lines_count'];
        });

        return $out;
    }
}
