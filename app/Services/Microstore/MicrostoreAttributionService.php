<?php

namespace App\Services\Microstore;

use App\Models\Affiliate\Affiliate;
use App\Models\Commission\CommissionChannelConfig;
use App\Models\Commission\StoreCommission;
use App\Models\Microstore\Microstore;
use App\Models\Microstore\MicrostoreEvent;
use App\Models\Microstore\MicrostoreProduct;
use App\Models\Order\Order;
use App\Services\AffiliateService;
use App\Services\Commission\CommissionResolutionService;
use App\Services\Settings\BusinessSettingsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class MicrostoreAttributionService
{
    public function __construct(
        private readonly BusinessSettingsService $settings,
        private readonly AffiliateService $affiliates,
        private readonly CommissionResolutionService $commissionRules,
    ) {}

    /**
     * Resolve an active, approved microstore for an order via explicit store reference
     * or recent product click within the attribution window.
     *
     * @param  iterable<int, int>  $productIds
     */
    public function resolveForOrder(
        int $userId,
        array $data = [],
        iterable $productIds = [],
        ?string $sessionId = null,
    ): ?Microstore {
        $normalizedProductIds = collect($productIds)->map(fn ($id): int => (int) $id)->filter()->unique()->values()->all();
        if ($normalizedProductIds === []) {
            return null;
        }

        $eligible = Microstore::query()
            ->where('status', 'active')
            ->where('moderation_status', 'approved')
            ->where('user_id', '!=', $userId)
            ->whereHas('curatedProducts', fn ($products) => $products->whereIn('product_id', $normalizedProductIds));

        if (! empty($data['microstore_id'])) {
            $microstore = (clone $eligible)
                ->whereKey((int) $data['microstore_id'])
                ->first();

            if ($microstore) {
                return $microstore;
            }
        }

        if (! empty($data['microstore_slug'])) {
            $microstore = (clone $eligible)
                ->where('slug', (string) $data['microstore_slug'])
                ->first();

            if ($microstore) {
                return $microstore;
            }
        }

        return $this->recentClicks($userId, $normalizedProductIds, $sessionId)->first()?->microstore;
    }

    private function recentClicks(int $userId, array $productIds, ?string $sessionId): Builder
    {
        $windowDays = (int) $this->settings->value('microstores.attribution_window_days', 30);
        $cutoff = now()->subDays(max(1, $windowDays));

        return MicrostoreEvent::query()
            ->with('microstore')
            ->where('event_type', 'product_click')
            ->whereIn('product_id', $productIds)
            ->where('created_at', '>=', $cutoff)
            ->where(function ($query) use ($userId, $sessionId): void {
                $query->where('user_id', $userId);
                if ($sessionId) {
                    $query->orWhere(fn ($guest) => $guest->whereNull('user_id')->where('session_id', $sessionId));
                }
            })
            ->whereHas('microstore', function ($query) use ($userId): void {
                $query->where('status', 'active')
                    ->where('moderation_status', 'approved')
                    ->where('user_id', '!=', $userId);
            })
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('microstore_products')
                    ->whereColumn('microstore_products.microstore_id', 'microstore_events.microstore_id')
                    ->whereColumn('microstore_products.product_id', 'microstore_events.product_id');
            })
            ->latest('id');
    }

    /** @return array<int, Microstore> */
    public function resolveForProducts(int $userId, array $data, iterable $productIds, ?string $sessionId = null): array
    {
        $ids = collect($productIds)->map(fn ($id): int => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $sources = collect($data['microstore_sources'] ?? [])->pluck('slug', 'product_id')->only($ids->all());
        $legacyId = $data['microstore_id'] ?? null;
        $legacySlug = $data['microstore_slug'] ?? null;
        $explicitStores = collect();
        if ($sources->isNotEmpty() || $legacyId || $legacySlug) {
            $explicitStores = Microstore::query()->where('status', 'active')->where('moderation_status', 'approved')
                ->where('user_id', '!=', $userId)
                ->where(fn ($query) => $query->whereIn('slug', $sources->values()->push($legacySlug)->filter())
                    ->when($legacyId, fn ($q) => $q->orWhere('id', $legacyId)))
                ->with(['curatedProducts' => fn ($query) => $query->whereIn('product_id', $ids)])
                ->get();
        }

        $stores = [];
        foreach ($ids as $productId) {
            $candidates = $sources->has($productId)
                ? [$explicitStores->firstWhere('slug', $sources[$productId])]
                : [$legacyId ? $explicitStores->firstWhere('id', $legacyId) : null,
                    $legacySlug ? $explicitStores->firstWhere('slug', $legacySlug) : null];
            foreach ($candidates as $candidate) {
                if ($candidate?->curatedProducts->contains('product_id', $productId)) {
                    $stores[$productId] = $candidate;
                    break;
                }
            }
        }

        $remaining = $ids->diff(array_keys($stores))->values()->all();
        if ($remaining !== []) {
            foreach ($this->recentClicks($userId, $remaining, $sessionId)->get()->unique('product_id') as $click) {
                if ($click->microstore) {
                    $stores[$click->product_id] = $click->microstore;
                }
            }
        }

        return $stores;
    }

    /**
     * Attribute a paid order to its microstore idempotently, updating store order count,
     * total revenue, conversion analytics event, and creator affiliate commission if applicable.
     */
    public function recordOrder(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $storeIds = $order->items()->whereNotNull('microstore_id')->distinct()->pluck('microstore_id');
            if ($storeIds->isEmpty() && $order->microstore_id) {
                $storeIds->push($order->microstore_id);
            }

            foreach ($storeIds->sort() as $storeId) {
                $this->recordStoreOrder($order, (int) $storeId);
            }
        });
    }

    private function recordStoreOrder(Order $order, int $storeId): void
    {
        if (MicrostoreEvent::query()
            ->where('order_id', $order->id)
            ->where('microstore_id', $storeId)
            ->where('event_type', 'order_conversion')
            ->exists()) {
            return;
        }

        $order->loadMissing('items');
        if ($order->items->isEmpty()) {
            return;
        }

        $microstore = null;
        if ($storeId) {
            $microstore = Microstore::query()
                ->whereKey($storeId)
                ->where('status', 'active')
                ->where('moderation_status', 'approved')
                ->first();
        }

        if (! $microstore || (int) $microstore->user_id === (int) $order->user_id) {
            return;
        }

        DB::transaction(function () use ($order, $microstore, $storeId): void {
            if (MicrostoreEvent::query()
                ->where('order_id', $order->id)
                ->where('microstore_id', $storeId)
                ->where('event_type', 'order_conversion')
                ->lockForUpdate()
                ->exists()) {
                return;
            }

            /** @var Microstore|null $lockedStore */
            $lockedStore = Microstore::query()
                ->whereKey($microstore->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedStore || ! $lockedStore->isPubliclyActive()) {
                return;
            }

            $matchingItems = $order->items()
                ->with('product.commissionOverrides')
                ->where('microstore_id', $lockedStore->id)
                ->get();
            if ($matchingItems->isEmpty() && ! $order->checkout_quote_id) {
                $productIds = MicrostoreProduct::query()->where('microstore_id', $lockedStore->id)
                    ->where('created_at', '<=', $order->created_at)->pluck('product_id');
                $order->items()->whereNull('microstore_id')->whereIn('product_id', $productIds)
                    ->update(['microstore_id' => $lockedStore->id]);
                $matchingItems = $order->items()
                    ->with('product.commissionOverrides')
                    ->where('microstore_id', $lockedStore->id)
                    ->get();
            }

            $attributedRevenue = (float) $matchingItems->sum('line_total');

            $attributedRevenue = round(max(0.0, $attributedRevenue), 2);
            if ($attributedRevenue <= 0.0) {
                return;
            }

            $channel = CommissionChannelConfig::channelForMicrostoreType($lockedStore->type);
            $commissionMonth = $this->commissionRules->commissionMonthFor($order->created_at);
            $rulesContext = $this->commissionRules->buildContext();
            $runningMonthlySales = $this->commissionRules->monthlySalesForStore($lockedStore, $commissionMonth);
            $subtotal = (float) $order->subtotal;
            $discount = (float) $order->discount_total;
            $netFactor = ($discount > 0 && $subtotal > 0)
                ? max(0.0, ($subtotal - $discount) / $subtotal)
                : 1.0;

            foreach ($matchingItems as $item) {
                $grossAmount = (float) ($item->line_total ?? ((float) $item->price_at_purchase * (int) $item->quantity));
                $saleAmount = round(max(0.0, $grossAmount * $netFactor), 2);
                $calc = $this->commissionRules->calculateItemCommission(
                    channel: $channel,
                    product: $item->product,
                    saleAmount: $saleAmount,
                    priorMonthlySalesNgn: $runningMonthlySales,
                    context: $rulesContext,
                );
                $runningMonthlySales = round($runningMonthlySales + $saleAmount, 2);

                StoreCommission::query()->firstOrCreate(
                    [
                        'microstore_id' => $lockedStore->id,
                        'order_item_id' => $item->id,
                    ],
                    [
                        'channel' => $channel,
                        'order_id' => $order->id,
                        'product_id' => $item->product_id,
                        'commission_month' => $commissionMonth,
                        'sale_amount' => $saleAmount,
                        'base_rate_basis_points' => $calc['base_rate_basis_points'],
                        'tier_bonus_basis_points' => $calc['tier_bonus_basis_points'],
                        'effective_rate_basis_points' => $calc['effective_rate_basis_points'],
                        'rate_source' => $calc['rate_source'],
                        'commission_amount' => $calc['commission_amount'],
                        'status' => 'pending',
                        'metadata' => [
                            'order_number' => $order->number,
                            'apply_volume_tiers' => $calc['apply_volume_tiers'],
                            'tier_application_mode' => $calc['tier_application_mode'],
                            'tier_rate_behavior' => $calc['tier_rate_behavior'],
                            'breakdown' => $calc['breakdown'],
                        ],
                    ],
                );
            }

            $this->commissionRules->reconcileRetroactiveMonthAdjustment(
                channel: $channel,
                affiliate: null,
                microstore: $lockedStore,
                commissionMonth: $commissionMonth,
                triggerOrder: $order,
            );

            $lockedStore->update([
                'orders_count' => (int) $lockedStore->orders_count + 1,
                'total_revenue' => round((float) $lockedStore->total_revenue + $attributedRevenue, 2),
            ]);

            MicrostoreEvent::query()->create([
                'microstore_id' => $lockedStore->id,
                'user_id' => $order->user_id,
                'event_type' => 'order_conversion',
                'product_id' => $matchingItems->first()?->product_id ?? $order->items->first()?->product_id,
                'order_id' => $order->id,
                'metadata' => [
                    'order_number' => $order->number,
                    'attributed_revenue' => $attributedRevenue,
                    'currency' => $order->currency,
                ],
                'created_at' => now(),
            ]);

            $creatorAffiliate = Affiliate::query()
                ->where('user_id', $lockedStore->user_id)
                ->where('status', 'active')
                ->first();

            if ($creatorAffiliate) {
                $attributedOrder = clone $order;
                $attributedOrder->setRelation('items', $matchingItems);
                $this->affiliates->recordSales($attributedOrder, $creatorAffiliate->code, scopeToItems: true);
            }
        });
    }

    public function processedLineRefunds(): \Illuminate\Database\Query\Builder
    {
        $refunds = DB::table('refunds')->where('status', 'processed')->whereNotNull('return_request_id')
            ->selectRaw('return_request_id, SUM(amount) as refunded')->groupBy('return_request_id');
        $approvals = DB::table('return_items')->where('approved_amount', '>', 0)
            ->selectRaw('return_request_id, SUM(approved_amount) as approved')->groupBy('return_request_id');

        return DB::table('return_items')
            ->joinSub($refunds, 'processed_refunds', 'processed_refunds.return_request_id', '=', 'return_items.return_request_id')
            ->joinSub($approvals, 'approved_returns', 'approved_returns.return_request_id', '=', 'return_items.return_request_id')
            ->where('return_items.approved_amount', '>', 0)
            ->selectRaw('order_item_id, SUM(1.0 * return_items.approved_amount * processed_refunds.refunded / approved_returns.approved) as amount')
            ->groupBy('order_item_id');
    }

    /**
     * Reverse microstore order count and revenue when a paid order is cancelled or fully refunded.
     */
    public function reverseOrder(Order $order, string $reason): void
    {
        DB::transaction(function () use ($order, $reason): void {
            Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $storeIds = MicrostoreEvent::query()->where('order_id', $order->id)
                ->where('event_type', 'order_conversion')->orderBy('microstore_id')->pluck('microstore_id');
            foreach ($storeIds->unique() as $storeId) {
                $this->reverseStoreOrder($order, (int) $storeId, $reason);
            }
        });
    }

    private function reverseStoreOrder(Order $order, int $storeId, string $reason): void
    {
        $conversionEvent = MicrostoreEvent::query()
            ->where('order_id', $order->id)
            ->where('microstore_id', $storeId)
            ->where('event_type', 'order_conversion')
            ->first();

        if (! $conversionEvent) {
            return;
        }

        if (MicrostoreEvent::query()
            ->where('order_id', $order->id)
            ->where('microstore_id', $storeId)
            ->where('event_type', 'order_reversal')
            ->exists()) {
            return;
        }

        DB::transaction(function () use ($order, $conversionEvent, $storeId, $reason): void {
            if (MicrostoreEvent::query()
                ->where('order_id', $order->id)
                ->where('microstore_id', $storeId)
                ->where('event_type', 'order_reversal')
                ->lockForUpdate()
                ->exists()) {
                return;
            }

            /** @var Microstore|null $lockedStore */
            $lockedStore = Microstore::query()
                ->whereKey($conversionEvent->microstore_id)
                ->lockForUpdate()
                ->first();

            if (! $lockedStore) {
                return;
            }

            $attributedRevenue = round((float) data_get($conversionEvent->metadata, 'attributed_revenue', $order->subtotal), 2);

            $lockedStore->update([
                'orders_count' => max(0, (int) $lockedStore->orders_count - 1),
                'total_revenue' => max(0.0, round((float) $lockedStore->total_revenue - $attributedRevenue, 2)),
            ]);

            $months = StoreCommission::query()
                ->where('microstore_id', $lockedStore->id)
                ->where('order_id', $order->id)
                ->where('status', '!=', 'reversed')
                ->pluck('commission_month')
                ->filter()
                ->unique()
                ->values();

            StoreCommission::query()
                ->where('microstore_id', $lockedStore->id)
                ->where('order_id', $order->id)
                ->where('status', '!=', 'reversed')
                ->update([
                    'status' => 'reversed',
                    'reversed_at' => now(),
                ]);

            $channel = CommissionChannelConfig::channelForMicrostoreType($lockedStore->type);
            foreach ($months as $month) {
                $this->commissionRules->reconcileRetroactiveMonthAdjustment(
                    channel: $channel,
                    affiliate: null,
                    microstore: $lockedStore,
                    commissionMonth: (string) $month,
                    triggerOrder: $order,
                );
            }

            MicrostoreEvent::query()->create([
                'microstore_id' => $lockedStore->id,
                'user_id' => $order->user_id,
                'event_type' => 'order_reversal',
                'product_id' => $conversionEvent->product_id,
                'order_id' => $order->id,
                'metadata' => [
                    'order_number' => $order->number,
                    'reversed_revenue' => $attributedRevenue,
                    'reason' => $reason,
                ],
                'created_at' => now(),
            ]);
        });
    }
}
