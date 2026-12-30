<?php

namespace App\Services\Analytics;

use App\Models\Affiliate\AffiliateCommission;
use App\Models\Affiliate\AffiliateSale;
use App\Models\Commission\StoreCommission;
use App\Models\Microstore\Microstore;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Payment\Refund;
use App\Models\Procurement\SupplierOrder;
use App\Models\Product\Product;
use App\Models\Product\ProductSource;
use App\Services\Currency\CurrencyExchangeService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Single source of truth for Limitra financial analytics:
 * revenue, landed COGS, gross/net profit, margins, channel attribution,
 * product/category profitability, and payment/fulfilment health.
 */
class ProfitCalculator
{
    public const PAID_STATUSES = ['paid', 'partially_refunded'];

    public const PROCESSED_REFUND_STATUSES = ['processed', 'completed', 'succeeded'];

    public function __construct(
        private readonly ?CurrencyExchangeService $exchangeRates = null,
    ) {}

    /**
     * Compute full financial, product, category, channel, and order pipeline stats
     * for an optional date range. Pass null for all-time.
     */
    public function summarize(?Carbon $from = null, ?Carbon $to = null, ?string $groupBy = null): array
    {
        $paidOrdersQuery = Order::query()
            ->whereIn('payment_status', self::PAID_STATUSES)
            ->where('status', '!=', 'cancelled');

        if ($from !== null && $to !== null) {
            $paidOrdersQuery->whereBetween('created_at', [$from, $to]);
        }

        $paidOrders = $paidOrdersQuery->get([
            'id',
            'user_id',
            'microstore_id',
            'subtotal',
            'discount_total',
            'credit_total',
            'shipping_total',
            'grand_total',
            'total_amount',
            'status',
            'payment_status',
            'payment_method',
            'created_at',
        ])->keyBy('id');

        $paidOrderIds = $paidOrders->keys()->all();

        $allOrdersQuery = Order::query();
        if ($from !== null && $to !== null) {
            $allOrdersQuery->whereBetween('created_at', [$from, $to]);
        }

        $statusRows = (clone $allOrdersQuery)
            ->selectRaw('status, payment_status, COUNT(*) as cnt, COALESCE(SUM(COALESCE(total_amount, 0) + COALESCE(credit_total, 0)), 0) as amt')
            ->groupBy('status', 'payment_status')
            ->get();

        $orderStatuses = [];
        $allOrdersCount = 0;
        $pendingOrders = 0;
        $completedOrders = 0;
        $cancelledOrders = 0;
        $fullyRefundedOrdersCount = 0;
        $failedPaymentsCount = 0;
        $failedPaymentsValue = 0.0;
        $paidAttemptsCount = 0;

        foreach ($statusRows as $row) {
            $st = (string) ($row->status ?: 'unknown');
            $ps = (string) ($row->payment_status ?: 'unknown');
            $cnt = (int) $row->cnt;
            $amt = (float) $row->amt;
            $allOrdersCount += $cnt;
            $orderStatuses[$st] = ($orderStatuses[$st] ?? 0) + $cnt;

            if (in_array($st, ['pending', 'pending_payment', 'confirmed', 'processing'], true)) {
                $pendingOrders += $cnt;
            }
            if (in_array($st, ['delivered', 'completed'], true)) {
                $completedOrders += $cnt;
            }
            if ($st === 'cancelled') {
                $cancelledOrders += $cnt;
            }
            if ($ps === 'refunded' && $st !== 'cancelled') {
                $fullyRefundedOrdersCount += $cnt;
            }
            if (in_array($ps, ['failed', 'declined', 'abandoned', 'expired'], true)) {
                $failedPaymentsCount += $cnt;
                $failedPaymentsValue += $amt;
            }
            if (in_array($ps, self::PAID_STATUSES, true)) {
                $paidAttemptsCount += $cnt;
            }
        }

        // Pull order items for paid orders
        $items = $paidOrderIds !== []
            ? OrderItem::query()
                ->whereIn('order_id', $paidOrderIds)
                ->get([
                    'id',
                    'order_id',
                    'microstore_id',
                    'product_id',
                    'variant_id',
                    'product_name',
                    'sku',
                    'quantity',
                    'unit_price',
                    'price_at_purchase',
                    'line_total',
                ])
            : collect();

        $productIds = $items->pluck('product_id')->filter()->unique()->values()->all();
        $itemIds = $items->pluck('id')->all();

        $sourcesByProduct = $this->loadSourcesByProduct($productIds);
        $breakdownByProduct = $this->buildLatestBreakdowns($sourcesByProduct);
        $supplierCostByItem = $this->resolveSupplierCostsByItem($itemIds, $breakdownByProduct, $items);
        $productMeta = $this->loadProductMeta($productIds);

        // Microstore types (microstore vs celebrity)
        $microstoreIds = $items->pluck('microstore_id')
            ->merge($paidOrders->pluck('microstore_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $storeTypes = $microstoreIds !== []
            ? Microstore::whereIn('id', $microstoreIds)->pluck('type', 'id')->all()
            : [];

        // Affiliate sales & commissions for paid orders
        $affiliateSalesByOrder = $paidOrderIds !== []
            ? AffiliateSale::query()
                ->whereIn('order_id', $paidOrderIds)
                ->selectRaw('order_id, COALESCE(SUM(sale_amount), 0) as amt')
                ->groupBy('order_id')
                ->pluck('amt', 'order_id')
                ->map(fn ($v) => (float) $v)
                ->all()
            : [];

        $affiliateCommissionsByOrder = $paidOrderIds !== []
            ? AffiliateCommission::query()
                ->join('affiliate_sales', 'affiliate_sales.id', '=', 'affiliate_commissions.affiliate_sale_id')
                ->whereIn('affiliate_sales.order_id', $paidOrderIds)
                ->whereNotIn('affiliate_commissions.payment_status', ['rejected', 'reversed'])
                ->selectRaw('affiliate_sales.order_id as order_id, COALESCE(SUM(affiliate_commissions.commission_amount), 0) as amt')
                ->groupBy('affiliate_sales.order_id')
                ->pluck('amt', 'order_id')
                ->map(fn ($v) => (float) $v)
                ->all()
            : [];
        $affiliateCommissions = array_sum($affiliateCommissionsByOrder);

        $storeCommissionsRows = $paidOrderIds !== []
            ? StoreCommission::query()
                ->whereIn('order_id', $paidOrderIds)
                ->where('status', '!=', 'reversed')
                ->get(['order_id', 'channel', 'commission_amount'])
            : collect();

        $storeCommissionsByChannel = [];
        $storeCommissionsByOrder = [];
        foreach ($storeCommissionsRows as $sc) {
            $ch = (string) $sc->channel;
            $amt = (float) $sc->commission_amount;
            $storeCommissionsByChannel[$ch] = ($storeCommissionsByChannel[$ch] ?? 0.0) + $amt;
            $storeCommissionsByOrder[$sc->order_id] = ($storeCommissionsByOrder[$sc->order_id] ?? 0.0) + $amt;
        }
        $storeCommissions = array_sum($storeCommissionsByChannel);

        // Processed refunds:
        // 1) All processed refunds in period for reporting refunds_amount/refunds_count/return_rate
        $allRefundsQuery = Refund::query()->whereIn('status', self::PROCESSED_REFUND_STATUSES);
        if ($from !== null && $to !== null) {
            $allRefundsQuery->whereBetween(DB::raw('COALESCE(processed_at, created_at)'), [$from, $to]);
        }
        $refundAgg = $allRefundsQuery
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount), 0) as amt')
            ->first();
        $refundsCount = (int) ($refundAgg->cnt ?? 0);
        $refundsAmount = round((float) ($refundAgg->amt ?? 0), 2);

        // 2) Only refunds belonging to PAID (included) orders are deducted from net_profit so fully
        //    refunded orders already excluded from $paidOrders are never double-deducted.
        $refundsOnPaidByOrder = $paidOrderIds !== []
            ? Refund::query()
                ->whereIn('status', self::PROCESSED_REFUND_STATUSES)
                ->whereIn('order_id', $paidOrderIds)
                ->selectRaw('order_id, COALESCE(SUM(amount), 0) as amt')
                ->groupBy('order_id')
                ->pluck('amt', 'order_id')
                ->map(fn ($v) => (float) $v)
                ->all()
            : [];
        $refundsDeductedFromNetProfit = round(array_sum($refundsOnPaidByOrder), 2);

        // Order-level aggregates
        $ordersCount = $paidOrders->count();
        $totalRevenue = 0.0;
        $shippingRevenue = 0.0;
        $discountsTotal = 0.0;
        $discountOrders = 0;
        $uniqueBuyers = [];
        $paymentMethods = [];
        $orderGrossByOrderId = [];

        foreach ($paidOrders as $order) {
            $ordRev = (float) ($order->total_amount ?? 0) + (float) ($order->credit_total ?? 0);
            $ordDisc = (float) ($order->discount_total ?? 0);
            $ordShip = (float) ($order->shipping_total ?? 0);
            $totalRevenue += $ordRev;
            $discountsTotal += $ordDisc;
            $shippingRevenue += $ordShip;
            if ($ordDisc > 0) {
                $discountOrders++;
            }
            if ($order->user_id) {
                $uniqueBuyers[$order->user_id] = true;
            }
            $pm = (string) ($order->payment_method ?: 'other');
            if (! isset($paymentMethods[$pm])) {
                $paymentMethods[$pm] = ['method' => $pm, 'orders' => 0, 'revenue' => 0.0];
            }
            $paymentMethods[$pm]['orders']++;
            $paymentMethods[$pm]['revenue'] = round($paymentMethods[$pm]['revenue'] + $ordRev, 2);
            $orderGrossByOrderId[$order->id] = 0.0;
        }

        // Pre-sum item line totals per order so order-level discount can be allocated pro-rata
        foreach ($items as $item) {
            $lineRev = $this->itemLineRevenue($item);
            $orderGrossByOrderId[$item->order_id] = ($orderGrossByOrderId[$item->order_id] ?? 0.0) + $lineRev;
        }

        $grossSales = 0.0;
        $netItemRevenue = 0.0;
        $totalCogs = 0.0;
        $costTrackedRevenue = 0.0;
        $unitsSold = 0;

        $productAgg = [];
        $categoryAgg = [];
        $celebrityCommissions = ((float) ($storeCommissionsByChannel['celebrity'] ?? 0))
            + ((float) ($storeCommissionsByChannel['celebrity_store'] ?? 0));
        $channelAgg = [
            'direct' => ['channel' => 'Direct Storefront', 'key' => 'direct', 'orders_set' => [], 'revenue' => 0.0, 'cogs' => 0.0, 'commissions' => 0.0],
            'microstore' => ['channel' => 'MicroStores', 'key' => 'microstore', 'orders_set' => [], 'revenue' => 0.0, 'cogs' => 0.0, 'commissions' => (float) ($storeCommissionsByChannel['microstore'] ?? 0)],
            'celebrity' => ['channel' => 'Celebrity Stores', 'key' => 'celebrity', 'orders_set' => [], 'revenue' => 0.0, 'cogs' => 0.0, 'commissions' => $celebrityCommissions],
            'affiliate' => ['channel' => 'Affiliates', 'key' => 'affiliate', 'orders_set' => [], 'revenue' => 0.0, 'cogs' => 0.0, 'commissions' => $affiliateCommissions],
        ];
        $seriesBuckets = [];

        // Initialize order counts on series buckets even if an order had no items
        if ($groupBy !== null) {
            foreach ($paidOrders as $order) {
                $bucket = $this->bucketKey(Carbon::parse($order->created_at), $groupBy);
                if (! isset($seriesBuckets[$bucket])) {
                    $seriesBuckets[$bucket] = [
                        'period' => $bucket,
                        'orders_placed' => 0,
                        'orders_revenue' => 0.0,
                        'revenue' => 0.0,
                        'item_revenue' => 0.0,
                        'cogs' => 0.0,
                        'gross_profit' => 0.0,
                        'profit' => 0.0,
                        'net_profit' => 0.0,
                        'units_sold' => 0,
                    ];
                }
                $ordRev = (float) ($order->total_amount ?? 0) + (float) ($order->credit_total ?? 0);
                $ordDeductions = (float) ($refundsOnPaidByOrder[$order->id] ?? 0)
                    + (float) ($affiliateCommissionsByOrder[$order->id] ?? 0)
                    + (float) ($storeCommissionsByOrder[$order->id] ?? 0);
                $seriesBuckets[$bucket]['orders_placed']++;
                $seriesBuckets[$bucket]['orders_revenue'] = round($seriesBuckets[$bucket]['orders_revenue'] + $ordRev, 2);
                $seriesBuckets[$bucket]['revenue'] = $seriesBuckets[$bucket]['orders_revenue'];
                $seriesBuckets[$bucket]['net_profit'] = round($seriesBuckets[$bucket]['net_profit'] - $ordDeductions, 2);
            }
        }

        foreach ($items as $item) {
            $order = $paidOrders->get($item->order_id);
            if (! $order) {
                continue;
            }
            $qty = max(1, (int) $item->quantity);
            $lineRev = $this->itemLineRevenue($item);
            $ordGross = $orderGrossByOrderId[$item->order_id] ?? $lineRev;
            $ordDisc = (float) ($order->discount_total ?? 0);
            $lineDisc = $ordGross > 0 ? ($lineRev / $ordGross) * $ordDisc : 0.0;
            $netLineRev = max(0.0, $lineRev - $lineDisc);

            $itemCogs = null;
            if (isset($supplierCostByItem[$item->id]) && $supplierCostByItem[$item->id] > 0) {
                $itemCogs = $supplierCostByItem[$item->id];
            } else {
                $unitCost = $this->resolveUnitCostForItem($item, $order, $sourcesByProduct);
                if ($unitCost !== null && $unitCost > 0) {
                    $itemCogs = round($unitCost * $qty, 2);
                }
            }

            $cogsVal = $itemCogs ?? 0.0;
            $lineProfit = round($netLineRev - $cogsVal, 2);

            $grossSales += $lineRev;
            $netItemRevenue += $netLineRev;
            $totalCogs += $cogsVal;
            if ($itemCogs !== null) {
                $costTrackedRevenue += $netLineRev;
            }
            $unitsSold += $qty;

            // Series profit accumulation
            if ($groupBy !== null) {
                $bucket = $this->bucketKey(Carbon::parse($order->created_at), $groupBy);
                $seriesBuckets[$bucket]['item_revenue'] = round($seriesBuckets[$bucket]['item_revenue'] + $netLineRev, 2);
                $seriesBuckets[$bucket]['cogs'] = round($seriesBuckets[$bucket]['cogs'] + $cogsVal, 2);
                $seriesBuckets[$bucket]['gross_profit'] = round($seriesBuckets[$bucket]['gross_profit'] + $lineProfit, 2);
                $seriesBuckets[$bucket]['profit'] = $seriesBuckets[$bucket]['gross_profit'];
                $seriesBuckets[$bucket]['net_profit'] = round($seriesBuckets[$bucket]['net_profit'] + $lineProfit, 2);
                $seriesBuckets[$bucket]['units_sold'] += $qty;
            }

            // Product aggregation
            $pid = (int) ($item->product_id ?? 0);
            $meta = $productMeta[$pid] ?? null;
            if ($pid > 0) {
                if (! isset($productAgg[$pid])) {
                    $productAgg[$pid] = [
                        'product_id' => $pid,
                        'name' => $meta['name'] ?? $item->product_name ?? "Product #{$pid}",
                        'price' => $meta['price'] ?? (float) ($item->unit_price ?? $item->price_at_purchase ?? 0),
                        'stock' => $meta['stock'] ?? 0,
                        'low_stock_threshold' => $meta['low_stock_threshold'] ?? 5,
                        'image' => $meta['image'] ?? null,
                        'category_id' => $meta['category_id'] ?? null,
                        'category_name' => $meta['category_name'] ?? 'Uncategorized',
                        'units_sold' => 0,
                        'total_sold' => 0,
                        'revenue' => 0.0,
                        'total_revenue' => 0.0,
                        'cogs' => 0.0,
                        'profit' => 0.0,
                    ];
                }
                $productAgg[$pid]['units_sold'] += $qty;
                $productAgg[$pid]['total_sold'] += $qty;
                $productAgg[$pid]['revenue'] = round($productAgg[$pid]['revenue'] + $netLineRev, 2);
                $productAgg[$pid]['total_revenue'] = $productAgg[$pid]['revenue'];
                $productAgg[$pid]['cogs'] = round($productAgg[$pid]['cogs'] + $cogsVal, 2);
                $productAgg[$pid]['profit'] = round($productAgg[$pid]['profit'] + $lineProfit, 2);
            }

            // Category aggregation
            $catId = (int) ($meta['category_id'] ?? 0);
            $catName = $meta['category_name'] ?? 'Uncategorized';
            if (! isset($categoryAgg[$catId])) {
                $categoryAgg[$catId] = [
                    'category_id' => $catId,
                    'name' => $catName,
                    'units_sold' => 0,
                    'revenue' => 0.0,
                    'cogs' => 0.0,
                    'profit' => 0.0,
                ];
            }
            $categoryAgg[$catId]['units_sold'] += $qty;
            $categoryAgg[$catId]['revenue'] = round($categoryAgg[$catId]['revenue'] + $netLineRev, 2);
            $categoryAgg[$catId]['cogs'] = round($categoryAgg[$catId]['cogs'] + $cogsVal, 2);
            $categoryAgg[$catId]['profit'] = round($categoryAgg[$catId]['profit'] + $lineProfit, 2);

            // Channel attribution
            $msId = $item->microstore_id ?? $order->microstore_id;
            if ($msId && isset($storeTypes[$msId])) {
                $chKey = $storeTypes[$msId] === 'celebrity' ? 'celebrity' : 'microstore';
            } elseif (isset($affiliateSalesByOrder[$order->id]) && $affiliateSalesByOrder[$order->id] > 0) {
                $chKey = 'affiliate';
            } else {
                $chKey = 'direct';
            }
            $channelAgg[$chKey]['orders_set'][$order->id] = true;
            $channelAgg[$chKey]['revenue'] = round($channelAgg[$chKey]['revenue'] + $netLineRev, 2);
            $channelAgg[$chKey]['cogs'] = round($channelAgg[$chKey]['cogs'] + $cogsVal, 2);
        }

        // Finalize totals & margins
        $grossSales = round($grossSales, 2);
        $netItemRevenue = round($netItemRevenue, 2);
        $totalRevenue = round($totalRevenue, 2);
        $totalCogs = round($totalCogs, 2);
        $discountsTotal = round($discountsTotal, 2);
        $shippingRevenue = round($shippingRevenue, 2);
        $grossProfit = round($netItemRevenue - $totalCogs, 2);
        $grossMarginPct = self::marginPct($grossProfit, $netItemRevenue, 2);
        $totalCommissions = round($affiliateCommissions + $storeCommissions, 2);
        $netProfit = round($grossProfit - $refundsDeductedFromNetProfit - $totalCommissions, 2);
        $netMarginPct = self::marginPct($netProfit, $netItemRevenue, 2);
        $costCoveragePct = $netItemRevenue > 0
            ? round(($costTrackedRevenue / $netItemRevenue) * 100, 1)
            : ($totalCogs > 0 ? 100.0 : 0.0);

        $uniqueBuyersCount = count($uniqueBuyers);
        $aov = $ordersCount > 0 ? round($totalRevenue / $ordersCount, 2) : 0.0;
        $avgProfitPerOrder = $ordersCount > 0 ? round($grossProfit / $ordersCount, 2) : 0.0;
        $avgNetProfitPerOrder = $ordersCount > 0 ? round($netProfit / $ordersCount, 2) : 0.0;
        $customerAvgSpending = $uniqueBuyersCount > 0 ? round($totalRevenue / $uniqueBuyersCount, 2) : 0.0;
        $avgItemsPerOrder = $ordersCount > 0 ? round($unitsSold / $ordersCount, 2) : 0.0;

        // Finalize per-product margins
        $productsList = array_values(array_map(function (array $p): array {
            $p['margin_pct'] = self::marginPct((float) $p['profit'], (float) $p['revenue'], 1);

            return $p;
        }, $productAgg));

        // Finalize categories
        $categoriesList = array_values(array_map(function (array $c) use ($netItemRevenue): array {
            $c['margin_pct'] = self::marginPct((float) $c['profit'], (float) $c['revenue'], 1);
            $c['share_pct'] = $netItemRevenue > 0 ? round(($c['revenue'] / $netItemRevenue) * 100, 1) : 0.0;

            return $c;
        }, $categoryAgg));
        usort($categoriesList, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        // Finalize channels
        $channelsList = array_values(array_map(function (array $ch) use ($netItemRevenue): array {
            $profit = round($ch['revenue'] - $ch['cogs'] - $ch['commissions'], 2);

            return [
                'key' => $ch['key'],
                'channel' => $ch['channel'],
                'orders' => count($ch['orders_set']),
                'revenue' => $ch['revenue'],
                'cogs' => $ch['cogs'],
                'commissions' => round($ch['commissions'], 2),
                'profit' => $profit,
                'share_pct' => $netItemRevenue > 0 ? round(($ch['revenue'] / $netItemRevenue) * 100, 1) : 0.0,
            ];
        }, $channelAgg));

        // Payment & fulfilment rates
        $totalPaymentAttempts = $paidAttemptsCount + $failedPaymentsCount;
        $paymentSuccessRate = $totalPaymentAttempts > 0 ? round(($paidAttemptsCount / $totalPaymentAttempts) * 100, 1) : 0.0;
        $nonCancelledOrders = max(0, $allOrdersCount - $cancelledOrders);
        $fulfilmentRate = $nonCancelledOrders > 0 ? round(($completedOrders / $nonCancelledOrders) * 100, 1) : 0.0;
        $cancellationRate = $allOrdersCount > 0 ? round(($cancelledOrders / $allOrdersCount) * 100, 1) : 0.0;
        $refundDenom = $ordersCount + $fullyRefundedOrdersCount;
        $returnRate = $refundDenom > 0 ? round(($refundsCount / $refundDenom) * 100, 1) : 0.0;

        ksort($seriesBuckets);
        $paymentMethodsList = array_values($paymentMethods);
        usort($paymentMethodsList, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        $partnerSales = round(
            ($channelAgg['microstore']['revenue'] ?? 0)
            + ($channelAgg['celebrity']['revenue'] ?? 0)
            + ($channelAgg['affiliate']['revenue'] ?? 0),
            2
        );

        return [
            'orders_count' => $ordersCount,
            'all_orders_count' => $allOrdersCount,
            'pending_orders' => $pendingOrders,
            'completed_orders' => $completedOrders,
            'cancelled_orders' => $cancelledOrders,
            'units_sold' => $unitsSold,
            'unique_buyers' => $uniqueBuyersCount,
            'gross_sales' => $grossSales,
            'net_item_revenue' => $netItemRevenue,
            'total_revenue' => $totalRevenue,
            'discounts' => $discountsTotal,
            'discount_orders' => $discountOrders,
            'discount_rate_pct' => $ordersCount > 0 ? round(($discountOrders / $ordersCount) * 100, 1) : 0.0,
            'shipping_revenue' => $shippingRevenue,
            'cogs' => $totalCogs,
            'cost_coverage_pct' => $costCoveragePct,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'refunds_amount' => $refundsAmount,
            'refunds_deducted' => $refundsDeductedFromNetProfit,
            'refunds_count' => $refundsCount,
            'return_rate_pct' => $returnRate,
            'affiliate_commissions' => round($affiliateCommissions, 2),
            'store_commissions' => round($storeCommissions, 2),
            'total_commissions' => $totalCommissions,
            'net_profit' => $netProfit,
            'net_margin_pct' => $netMarginPct,
            'aov' => $aov,
            'avg_profit_per_order' => $avgProfitPerOrder,
            'avg_net_profit_per_order' => $avgNetProfitPerOrder,
            'customer_avg_spending' => $customerAvgSpending,
            'avg_items_per_order' => $avgItemsPerOrder,
            'partner_sales' => $partnerSales,
            'affiliate_sales' => round((float) ($channelAgg['affiliate']['revenue'] ?? 0), 2),
            'store_sales' => round((float) (($channelAgg['microstore']['revenue'] ?? 0) + ($channelAgg['celebrity']['revenue'] ?? 0)), 2),
            'payment_health' => [
                'paid_count' => $paidAttemptsCount,
                'failed_count' => $failedPaymentsCount,
                'failed_value' => round($failedPaymentsValue, 2),
                'success_rate_pct' => $paymentSuccessRate,
                'methods' => $paymentMethodsList,
            ],
            'pipeline' => [
                'statuses' => $orderStatuses,
                'fulfilment_rate_pct' => $fulfilmentRate,
                'cancellation_rate_pct' => $cancellationRate,
            ],
            'channels' => $channelsList,
            'products' => $productsList,
            'categories' => $categoriesList,
            'series' => array_values($seriesBuckets),
        ];
    }

    /**
     * Load each product's latest ProductSource with current, approved, and historical price quotes.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, ProductSource>
     */
    private function loadSourcesByProduct(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $latestIds = ProductSource::query()
            ->whereIn('product_id', $productIds)
            ->selectRaw('MAX(id) as id')
            ->groupBy('product_id')
            ->pluck('id')
            ->all();

        if ($latestIds === []) {
            return [];
        }

        return ProductSource::query()
            ->with([
                'approvedPriceQuote:id,product_source_id,cost_breakdown,proposed_price_ngn,approved_price_ngn,created_at,approved_at',
                'currentPriceQuote:id,product_source_id,cost_breakdown,proposed_price_ngn,approved_price_ngn,created_at,approved_at',
                'priceQuotes' => fn ($q) => $q
                    ->orderByDesc('id')
                    ->select(['id', 'product_source_id', 'status', 'cost_breakdown', 'proposed_price_ngn', 'approved_price_ngn', 'created_at', 'approved_at']),
            ])
            ->whereIn('id', $latestIds)
            ->get([
                'id',
                'product_id',
                'supplier_price',
                'supplier_currency',
                'final_price_ngn',
                'cost_breakdown',
                'source_snapshot',
                'approved_price_quote_id',
                'current_price_quote_id',
            ])
            ->keyBy('product_id')
            ->all();
    }

    /**
     * @param  array<int, ProductSource>  $sourcesByProduct
     * @return array<int, array<string, mixed>|null>
     */
    private function buildLatestBreakdowns(array $sourcesByProduct): array
    {
        $map = [];
        foreach ($sourcesByProduct as $productId => $source) {
            $breakdown = $source->approvedPriceQuote?->cost_breakdown
                ?? $source->currentPriceQuote?->cost_breakdown
                ?? $source->cost_breakdown;
            $map[(int) $productId] = is_array($breakdown) ? $breakdown : null;
        }

        return $map;
    }

    /**
     * Resolve per-unit landed NGN cost for a specific order item using historical quote matching,
     * variant scaling when applicable, and FX fallback when breakdown JSON is missing.
     *
     * @param  array<int, ProductSource>  $sourcesByProduct
     */
    private function resolveUnitCostForItem(OrderItem $item, Order $order, array $sourcesByProduct): ?float
    {
        $source = $sourcesByProduct[(int) $item->product_id] ?? null;
        if (! $source) {
            return null;
        }

        // Prefer a quote created on or before the order date when available
        $orderTime = $order->created_at ? Carbon::parse($order->created_at) : null;
        $breakdown = null;
        $quoteFinalPrice = null;

        if ($orderTime !== null && $source->relationLoaded('priceQuotes') && $source->priceQuotes->isNotEmpty()) {
            $historicalQuote = $source->priceQuotes
                ->first(static fn ($q): bool => $q->created_at && Carbon::parse($q->created_at)->lte($orderTime) && is_array($q->cost_breakdown));
            if ($historicalQuote) {
                $breakdown = $historicalQuote->cost_breakdown;
                $quoteFinalPrice = (float) ($historicalQuote->approved_price_ngn ?? $historicalQuote->proposed_price_ngn ?? 0);
            }
        }

        if (! is_array($breakdown)) {
            $breakdown = $source->approvedPriceQuote?->cost_breakdown
                ?? $source->currentPriceQuote?->cost_breakdown
                ?? $source->cost_breakdown;
            $quoteFinalPrice = (float) ($breakdown['final_price_ngn'] ?? $source->final_price_ngn ?? 0);
        }

        if (is_array($breakdown)) {
            $baseCost = self::extractCostFromBreakdown($breakdown);
            if ($baseCost !== null && $baseCost > 0) {
                // 1) If a variant was purchased, look up its exact supplier price in source_snapshot['variants']
                if ($item->variant_id !== null || filled($item->sku)) {
                    $variantCost = $this->resolveVariantCostFromSnapshot($item, $source, $breakdown);
                    if ($variantCost !== null && $variantCost > 0) {
                        return $variantCost;
                    }
                }

                // 2) Fallback: adjust variable supplier cost when a variant sold at a materially different price
                $unitSellingPrice = (float) ($item->unit_price ?? $item->price_at_purchase ?? 0);
                if (
                    $item->variant_id !== null
                    && $quoteFinalPrice !== null
                    && $quoteFinalPrice > 0
                    && $unitSellingPrice > 0
                    && abs($unitSellingPrice - $quoteFinalPrice) / $quoteFinalPrice > 0.01
                ) {
                    $ratio = $unitSellingPrice / $quoteFinalPrice;
                    $variableCost = (float) ($breakdown['supplier_cost_ngn'] ?? 0)
                        + (float) ($breakdown['sales_tax_ngn'] ?? 0)
                        + (float) ($breakdown['customs_ngn'] ?? 0);
                    $fixedOverhead = (float) ($breakdown['air_cargo_ngn'] ?? 0)
                        + (float) ($breakdown['processing_fee_ngn'] ?? 0)
                        + (! empty($breakdown['local_shipping_included']) ? (float) ($breakdown['local_shipping_ngn'] ?? 0) : 0.0);

                    if ($variableCost > 0) {
                        return round(($variableCost * $ratio) + $fixedOverhead, 2);
                    }
                }

                return $baseCost;
            }
        }

        // Fallback when cost_breakdown is missing: convert supplier_price to NGN via FX service
        if ((float) ($source->supplier_price ?? 0) > 0 && ! empty($source->supplier_currency)) {
            $currency = strtoupper(trim((string) $source->supplier_currency));
            $rate = $currency === 'NGN' ? 1.0 : $this->resolveFallbackFxRate($currency);
            if ($rate !== null && $rate > 0) {
                return round(((float) $source->supplier_price) * $rate, 2);
            }
        }

        return null;
    }

    /**
     * Resolve actual landed procurement cost per order_item_id from purchased supplier orders.
     * Guards against unconverted foreign currency rows (e.g. USD stored with exchange_rate = 1.0)
     * and adds quoted tax/air-cargo overhead when procurement shipping/customs were left at 0.
     *
     * @param  array<int, int>  $itemIds
     * @param  array<int, array<string, mixed>|null>  $breakdownByProduct
     * @param  Collection<int, OrderItem>  $items
     * @return array<int, float>
     */
    private function resolveSupplierCostsByItem(array $itemIds, array $breakdownByProduct, Collection $items): array
    {
        if ($itemIds === []) {
            return [];
        }

        $itemsById = $items->keyBy('id');
        $rows = SupplierOrder::query()
            ->whereIn('order_item_id', $itemIds)
            ->whereIn('status', SupplierOrder::ACTIVE_PURCHASED_STATUSES)
            ->get([
                'order_item_id',
                'quantity',
                'procurement_cost_amount',
                'procurement_cost_currency',
                'exchange_rate',
                'local_cost_amount',
                'shipping_cost_amount',
                'customs_cost_amount',
            ])
            ->groupBy('order_item_id');

        $costs = [];
        foreach ($rows as $orderItemId => $group) {
            /** @var OrderItem|null $orderItem */
            $orderItem = $itemsById->get((int) $orderItemId);
            $breakdown = $orderItem ? ($breakdownByProduct[(int) $orderItem->product_id] ?? null) : null;
            $itemQty = $orderItem ? max(1, (int) $orderItem->quantity) : 1;
            $itemTotal = 0.0;
            $valid = true;

            foreach ($group as $so) {
                $currency = strtoupper(trim((string) ($so->procurement_cost_currency ?: 'NGN')));
                $rate = (float) ($so->exchange_rate ?? 0);
                $local = (float) ($so->local_cost_amount ?? 0);
                $procAmount = (float) ($so->procurement_cost_amount ?? 0);
                $ship = (float) ($so->shipping_cost_amount ?? 0);
                $customs = (float) ($so->customs_cost_amount ?? 0);

                if ($currency !== 'NGN' && $rate <= 1.0001) {
                    $breakdownCurrency = is_array($breakdown)
                        ? strtoupper(trim((string) ($breakdown['supplier_currency'] ?? '')))
                        : '';
                    $breakdownRate = is_array($breakdown)
                        ? (float) ($breakdown['supplier_effective_rate_ngn'] ?? 0)
                        : 0.0;

                    if ($procAmount > 0 && $breakdownCurrency === $currency && $breakdownRate > 1.0) {
                        $local = $procAmount * $breakdownRate;
                    } elseif ($procAmount > 0 && ($fxRate = $this->resolveFallbackFxRate($currency)) !== null && $fxRate > 1.0) {
                        $local = $procAmount * $fxRate;
                    } else {
                        // Do not poison COGS with raw USD/EUR/GBP treated as NGN — fall back to quote cost.
                        $valid = false;
                        break;
                    }
                }

                $rowCost = $local + $ship + $customs;
                if ($ship <= 0.0 && $customs <= 0.0 && is_array($breakdown)) {
                    $soQty = max(1, (int) ($so->quantity ?: $itemQty));
                    $rowCost += self::extractOverheadFromBreakdown($breakdown) * $soQty;
                }

                $itemTotal += $rowCost;
            }

            if ($valid && $itemTotal > 0) {
                $costs[(int) $orderItemId] = round($itemTotal, 2);
            }
        }

        return $costs;
    }

    /**
     * Resolve exact landed NGN cost for a purchased variant using its supplier price
     * recorded inside ProductSource::$source_snapshot['variants'].
     *
     * @param  array<string, mixed>  $breakdown
     */
    private function resolveVariantCostFromSnapshot(OrderItem $item, ProductSource $source, array $breakdown): ?float
    {
        $snapshotVariants = data_get($source->source_snapshot, 'variants');
        if (! is_array($snapshotVariants) || $snapshotVariants === []) {
            return null;
        }

        $targetSku = strtoupper(trim((string) ($item->sku ?? '')));
        $matched = null;

        if ($targetSku !== '') {
            foreach ($snapshotVariants as $variant) {
                if (! is_array($variant)) {
                    continue;
                }
                $varSku = strtoupper(trim((string) ($variant['sku'] ?? '')));
                $varId = strtoupper(trim((string) ($variant['id'] ?? '')));
                if ($varSku === $targetSku || $varId === $targetSku) {
                    $matched = $variant;
                    break;
                }
            }
        }

        if (! $matched || ! isset($matched['price']) || ! is_numeric($matched['price']) || (float) $matched['price'] <= 0) {
            return null;
        }

        $varSupplierPrice = (float) $matched['price'];
        $rate = (float) ($breakdown['supplier_effective_rate_ngn'] ?? 0);
        if ($rate <= 1.0) {
            $currency = strtoupper(trim((string) ($breakdown['supplier_currency'] ?? $source->supplier_currency ?? 'USD')));
            $rate = $currency === 'NGN' ? 1.0 : ($this->resolveFallbackFxRate($currency) ?? 0.0);
        }
        if ($rate <= 0.0) {
            return null;
        }

        $salesTaxRate = (float) ($breakdown['sales_tax_rate'] ?? 0);
        $customsRate = (float) ($breakdown['customs_rate'] ?? 0);
        $airCargoNgn = (float) ($breakdown['air_cargo_ngn'] ?? 0);
        $processingFeeNgn = (float) ($breakdown['processing_fee_ngn'] ?? 0);
        $localShippingNgn = ! empty($breakdown['local_shipping_included']) ? (float) ($breakdown['local_shipping_ngn'] ?? 0) : 0.0;

        $supplierCostNgn = $varSupplierPrice * $rate;
        $salesTaxNgn = $supplierCostNgn * $salesTaxRate;
        $landedNgn = $supplierCostNgn + $salesTaxNgn + $airCargoNgn;
        $customsNgn = $landedNgn * $customsRate;

        return round($landedNgn + $customsNgn + $processingFeeNgn + $localShippingNgn, 2);
    }

    private function resolveFallbackFxRate(string $currency): ?float
    {
        try {
            $service = $this->exchangeRates ?? app(CurrencyExchangeService::class);
            $rate = $service->marketRateToNaira($currency);

            return $rate > 0 ? $rate : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, int>  $productIds
     * @return array<int, array<string, mixed>>
     */
    private function loadProductMeta(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        /** @var Collection<int, Product> $products */
        $products = Product::withTrashed()
            ->with(['category:id,name', 'productImages'])
            ->whereIn('id', $productIds)
            ->get(['id', 'name', 'price', 'stock', 'low_stock_threshold', 'category_id', 'images']);

        $meta = [];
        foreach ($products as $p) {
            $img = $p->productImages->first()?->path
                ?? (is_array($p->images) ? ($p->images[0] ?? null) : null);
            $meta[$p->id] = [
                'name' => $p->name,
                'price' => (float) $p->price,
                'stock' => (int) $p->stock,
                'low_stock_threshold' => (int) ($p->low_stock_threshold ?? 5),
                'category_id' => $p->category_id,
                'category_name' => $p->category?->name ?? 'Uncategorized',
                'image' => is_string($img) ? $img : null,
            ];
        }

        return $meta;
    }

    public static function extractCostFromBreakdown(mixed $breakdown): ?float
    {
        if (! is_array($breakdown)) {
            return null;
        }

        $localShipping = ! empty($breakdown['local_shipping_included']) && is_numeric($breakdown['local_shipping_ngn'] ?? null)
            ? (float) $breakdown['local_shipping_ngn']
            : 0.0;

        if (isset($breakdown['total_cost_ngn']) && is_numeric($breakdown['total_cost_ngn']) && (float) $breakdown['total_cost_ngn'] > 0) {
            return round((float) $breakdown['total_cost_ngn'] + $localShipping, 2);
        }

        if (isset($breakdown['landed_cost_ngn']) && is_numeric($breakdown['landed_cost_ngn']) && (float) $breakdown['landed_cost_ngn'] > 0) {
            $sum = (float) $breakdown['landed_cost_ngn']
                + (float) ($breakdown['customs_ngn'] ?? 0)
                + (float) ($breakdown['processing_fee_ngn'] ?? 0)
                + $localShipping;

            return round($sum, 2);
        }

        if (
            array_key_exists('supplier_cost_ngn', $breakdown)
            || array_key_exists('air_cargo_ngn', $breakdown)
            || array_key_exists('sales_tax_ngn', $breakdown)
        ) {
            $sum = (float) ($breakdown['supplier_cost_ngn'] ?? 0)
                + (float) ($breakdown['air_cargo_ngn'] ?? 0)
                + (float) ($breakdown['sales_tax_ngn'] ?? 0)
                + (float) ($breakdown['customs_ngn'] ?? 0)
                + (float) ($breakdown['processing_fee_ngn'] ?? 0)
                + $localShipping;

            return $sum > 0 ? round($sum, 2) : null;
        }

        return null;
    }

    public static function extractOverheadFromBreakdown(mixed $breakdown): float
    {
        if (! is_array($breakdown)) {
            return 0.0;
        }

        $localShipping = ! empty($breakdown['local_shipping_included']) && is_numeric($breakdown['local_shipping_ngn'] ?? null)
            ? (float) $breakdown['local_shipping_ngn']
            : 0.0;

        return round(
            (float) ($breakdown['sales_tax_ngn'] ?? 0)
            + (float) ($breakdown['air_cargo_ngn'] ?? 0)
            + (float) ($breakdown['customs_ngn'] ?? 0)
            + (float) ($breakdown['processing_fee_ngn'] ?? 0)
            + $localShipping,
            2
        );
    }

    public static function marginPct(float $profit, float $revenue, int $precision = 2): float
    {
        if ($revenue > 0) {
            return round(($profit / $revenue) * 100, $precision);
        }

        if ($profit < 0) {
            return -100.0;
        }

        return 0.0;
    }

    private function itemLineRevenue(OrderItem $item): float
    {
        if ($item->line_total !== null && (float) $item->line_total > 0) {
            return (float) $item->line_total;
        }

        $unit = (float) ($item->unit_price ?? $item->price_at_purchase ?? 0);

        return round($unit * max(1, (int) $item->quantity), 2);
    }

    private function bucketKey(Carbon $dt, string $groupBy): string
    {
        return match ($groupBy) {
            'hourly' => $dt->format('Y-m-d H:00'),
            'weekly' => $dt->copy()->startOfWeek()->format('Y-m-d'),
            'monthly' => $dt->format('Y-m'),
            default => $dt->format('Y-m-d'),
        };
    }
}
