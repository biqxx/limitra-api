<?php

namespace App\Services\Analytics;

use App\Models\Analytics\CartEvent;
use App\Models\Analytics\DailyAggregate;
use App\Models\Analytics\HourlyAggregate;
use App\Models\Analytics\MonthlyAggregate;
use App\Models\Analytics\ProductView;
use App\Models\Analytics\TrafficSource;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Product\Product;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AnalyticsService
{
    public function __construct(
        private readonly AnalyticsCache $cache,
        private readonly ProfitCalculator $profitCalculator,
    ) {}

    public function getOverview(string $from, string $to, string $groupBy): array
    {
        return $this->cache->remember('overview_v4', [$from, $to, $groupBy], function () use ($from, $to, $groupBy) {
            $fromDate = Carbon::parse($from)->startOfDay();
            $toDate = Carbon::parse($to)->endOfDay();

            $diffSeconds = max(1, $fromDate->diffInSeconds($toDate));
            $prevTo = $fromDate->copy()->subSecond();
            $prevFrom = $prevTo->copy()->subSeconds($diffSeconds);

            $currentTraffic = $this->sumAggregates($fromDate, $toDate, $groupBy);
            $previousTraffic = $this->sumAggregates($prevFrom, $prevTo, $groupBy);

            $currentFin = $this->profitCalculator->summarize($fromDate, $toDate, $groupBy);
            $previousFin = $this->profitCalculator->summarize($prevFrom, $prevTo);

            // Always-fresh Month-to-Date executive snapshot vs. previous month
            $monthStart = now()->startOfMonth();
            $monthEnd = now()->endOfDay();
            $prevMonthStart = now()->subMonthNoOverflow()->startOfMonth();
            $prevMonthEnd = now()->subMonthNoOverflow()->endOfMonth();

            $mtdFin = $this->profitCalculator->summarize($monthStart, $monthEnd);
            $lastMonthFin = $this->profitCalculator->summarize($prevMonthStart, $prevMonthEnd);

            $totalCustomers = User::query()->where('role', 'user')->count();
            $newUsersRange = User::query()->where('role', 'user')->whereBetween('created_at', [$fromDate, $toDate])->count();
            $prevNewUsersRange = User::query()->where('role', 'user')->whereBetween('created_at', [$prevFrom, $prevTo])->count();
            $newCustomersMtd = User::query()->where('role', 'user')->whereBetween('created_at', [$monthStart, $monthEnd])->count();
            $newCustomersLastMonth = User::query()->where('role', 'user')->whereBetween('created_at', [$prevMonthStart, $prevMonthEnd])->count();

            $daysElapsed = max(1, now()->day);
            $daysInMonth = max(1, now()->daysInMonth);
            $projectedMonthRevenue = round(($mtdFin['total_revenue'] / $daysElapsed) * $daysInMonth, 2);
            $projectedMonthProfit = round(($mtdFin['gross_profit'] / $daysElapsed) * $daysInMonth, 2);
            $projectedMonthNetProfit = round(($mtdFin['net_profit'] / $daysElapsed) * $daysInMonth, 2);

            $visits = $currentTraffic['visits'];
            $orders = $currentFin['orders_count'];
            $revenue = $currentFin['total_revenue'];

            return [
                'summary' => [
                    'visits' => $visits,
                    'unique_visitors' => $currentTraffic['unique_visitors'],
                    'orders' => $orders,
                    'all_orders' => $currentFin['all_orders_count'],
                    'units_sold' => $currentFin['units_sold'],
                    'revenue' => $revenue,
                    'cogs' => $currentFin['cogs'],
                    'gross_profit' => $currentFin['gross_profit'],
                    'gross_margin_pct' => $currentFin['gross_margin_pct'],
                    'net_profit' => $currentFin['net_profit'],
                    'net_margin_pct' => $currentFin['net_margin_pct'],
                    'cost_coverage_pct' => $currentFin['cost_coverage_pct'],
                    'aov' => $currentFin['aov'],
                    'avg_profit_per_order' => $currentFin['avg_profit_per_order'],
                    'avg_net_profit_per_order' => $currentFin['avg_net_profit_per_order'],
                    'refunds_deducted' => $currentFin['refunds_deducted'],
                    'customer_avg_spending' => $currentFin['customer_avg_spending'],
                    'avg_items_per_order' => $currentFin['avg_items_per_order'],
                    'conversion_rate' => $this->rate($orders, $visits),
                    'revenue_per_visit' => $visits > 0 ? round($revenue / $visits, 2) : 0.0,
                    'total_customers' => $totalCustomers,
                    'new_users' => $newUsersRange,
                ],
                'this_month' => [
                    'revenue' => $mtdFin['total_revenue'],
                    'profit' => $mtdFin['gross_profit'],
                    'net_profit' => $mtdFin['net_profit'],
                    'gross_margin_pct' => $mtdFin['gross_margin_pct'],
                    'orders' => $mtdFin['orders_count'],
                    'units_sold' => $mtdFin['units_sold'],
                    'new_customers' => $newCustomersMtd,
                    'total_customers' => $totalCustomers,
                    'customer_avg_spending' => $mtdFin['customer_avg_spending'],
                    'aov' => $mtdFin['aov'],
                    'avg_profit_per_order' => $mtdFin['avg_profit_per_order'],
                    'projected_revenue' => $projectedMonthRevenue,
                    'projected_profit' => $projectedMonthProfit,
                    'projected_net_profit' => $projectedMonthNetProfit,
                    'daily_avg_revenue' => round($mtdFin['total_revenue'] / $daysElapsed, 2),
                    'daily_avg_orders' => round($mtdFin['orders_count'] / $daysElapsed, 2),
                    'trends' => [
                        'revenue' => $this->trend($mtdFin['total_revenue'], $lastMonthFin['total_revenue']),
                        'profit' => $this->trend($mtdFin['gross_profit'], $lastMonthFin['gross_profit']),
                        'orders' => $this->trend($mtdFin['orders_count'], $lastMonthFin['orders_count']),
                        'new_customers' => $this->trend($newCustomersMtd, $newCustomersLastMonth),
                    ],
                ],
                'trends' => [
                    'visits' => $this->trend($currentTraffic['visits'], $previousTraffic['visits']),
                    'orders' => $this->trend($orders, $previousFin['orders_count']),
                    'revenue' => $this->trend($revenue, $previousFin['total_revenue']),
                    'profit' => $this->trend($currentFin['gross_profit'], $previousFin['gross_profit']),
                    'new_users' => $this->trend($newUsersRange, $prevNewUsersRange),
                ],
                'chart' => $currentFin['series'],
            ];
        });
    }

    public function getTrafficStats(string $from, string $to, string $groupBy): array
    {
        return $this->cache->remember('traffic_v3', [$from, $to, $groupBy], function () use ($from, $to, $groupBy) {
            $fromDate = Carbon::parse($from)->startOfDay();
            $toDate = Carbon::parse($to)->endOfDay();

            $diffSeconds = max(1, $fromDate->diffInSeconds($toDate));
            $prevTo = $fromDate->copy()->subSecond();
            $prevFrom = $prevTo->copy()->subSeconds($diffSeconds);

            $current = $this->sumAggregates($fromDate, $toDate, $groupBy);
            $previous = $this->sumAggregates($prevFrom, $prevTo, $groupBy);

            $sources = TrafficSource::whereBetween('created_at', [$fromDate, $toDate])
                ->selectRaw('source, COUNT(*) as sessions')
                ->groupBy('source')
                ->orderByDesc('sessions')
                ->get()
                ->toArray();

            return [
                'summary' => [
                    'visits' => $current['visits'],
                    'unique_visitors' => $current['unique_visitors'],
                    'page_views' => $current['page_views'],
                    'product_views' => $current['product_views'],
                ],
                'trends' => [
                    'visits' => $this->trend($current['visits'], $previous['visits']),
                    'unique_visitors' => $this->trend($current['unique_visitors'], $previous['unique_visitors']),
                ],
                'sources' => $sources,
                'chart' => $this->buildChartForField($fromDate, $toDate, $groupBy, 'visits'),
            ];
        });
    }

    public function getSalesStats(string $from, string $to, string $groupBy): array
    {
        return $this->cache->remember('sales_v4', [$from, $to, $groupBy], function () use ($from, $to, $groupBy) {
            $fromDate = Carbon::parse($from)->startOfDay();
            $toDate = Carbon::parse($to)->endOfDay();

            $diffSeconds = max(1, $fromDate->diffInSeconds($toDate));
            $prevTo = $fromDate->copy()->subSecond();
            $prevFrom = $prevTo->copy()->subSeconds($diffSeconds);

            $currentTraffic = $this->sumAggregates($fromDate, $toDate, $groupBy);
            $current = $this->profitCalculator->summarize($fromDate, $toDate, $groupBy);
            $previous = $this->profitCalculator->summarize($prevFrom, $prevTo);

            $visits = $currentTraffic['visits'];
            $revenuePerVis = $visits > 0 ? round($current['total_revenue'] / $visits, 2) : 0.0;
            $days = max(1, (int) $fromDate->copy()->startOfDay()->diffInDays($toDate->copy()->startOfDay()) + 1);

            return [
                'summary' => [
                    'orders' => $current['orders_count'],
                    'all_orders' => $current['all_orders_count'],
                    'units_sold' => $current['units_sold'],
                    'gross_sales' => $current['gross_sales'],
                    'revenue' => $current['total_revenue'],
                    'net_item_revenue' => $current['net_item_revenue'],
                    'cogs' => $current['cogs'],
                    'cost_coverage_pct' => $current['cost_coverage_pct'],
                    'gross_profit' => $current['gross_profit'],
                    'gross_margin_pct' => $current['gross_margin_pct'],
                    'net_profit' => $current['net_profit'],
                    'net_margin_pct' => $current['net_margin_pct'],
                    'aov' => $current['aov'],
                    'avg_profit_per_order' => $current['avg_profit_per_order'],
                    'avg_net_profit_per_order' => $current['avg_net_profit_per_order'],
                    'avg_items_per_order' => $current['avg_items_per_order'],
                    'customer_avg_spending' => $current['customer_avg_spending'],
                    'revenue_per_visit' => $revenuePerVis,
                    'daily_avg_revenue' => round($current['total_revenue'] / $days, 2),
                    'daily_avg_orders' => round($current['orders_count'] / $days, 2),
                    'discounts' => $current['discounts'],
                    'discount_orders' => $current['discount_orders'],
                    'discount_rate_pct' => $current['discount_rate_pct'],
                    'shipping_revenue' => $current['shipping_revenue'],
                    'refunded_orders' => $current['refunds_count'],
                    'refunds_amount' => $current['refunds_amount'],
                    'refunds_deducted' => $current['refunds_deducted'],
                    'return_rate_pct' => $current['return_rate_pct'],
                    'affiliate_commissions' => $current['affiliate_commissions'],
                    'store_commissions' => $current['store_commissions'],
                    'total_commissions' => $current['total_commissions'],
                ],
                'trends' => [
                    'orders' => $this->trend($current['orders_count'], $previous['orders_count']),
                    'revenue' => $this->trend($current['total_revenue'], $previous['total_revenue']),
                    'profit' => $this->trend($current['gross_profit'], $previous['gross_profit']),
                    'net_profit' => $this->trend($current['net_profit'], $previous['net_profit']),
                ],
                'channels' => $current['channels'],
                'categories' => array_slice($current['categories'], 0, 10),
                'payment_health' => $current['payment_health'],
                'pipeline' => $current['pipeline'],
                'chart' => $current['series'],
            ];
        });
    }

    public function getConversionStats(string $from, string $to, string $groupBy): array
    {
        return $this->cache->remember('conversion_v3', [$from, $to, $groupBy], function () use ($from, $to, $groupBy) {
            $fromDate = Carbon::parse($from)->startOfDay();
            $toDate = Carbon::parse($to)->endOfDay();

            $agg = $this->sumAggregates($fromDate, $toDate, $groupBy);
            $paidOrdersCount = Order::query()
                ->whereIn('payment_status', ProfitCalculator::PAID_STATUSES)
                ->where('status', '!=', 'cancelled')
                ->whereBetween('created_at', [$fromDate, $toDate])
                ->count();

            $visits = $agg['visits'];
            $productViews = $agg['product_views'];
            $addToCarts = $agg['add_to_carts'];
            $checkoutsStarted = $agg['checkouts_started'];
            $checkoutsComplete = max($agg['checkouts_completed'], $paidOrdersCount);
            $orders = $paidOrdersCount;

            $uniqueFavoriters = DB::table('favorites')
                ->whereBetween('created_at', [$fromDate, $toDate])
                ->distinct('user_id')
                ->count('user_id');

            $favoritersWhoOrdered = DB::table('favorites')
                ->join('orders', 'favorites.user_id', '=', 'orders.user_id')
                ->whereBetween('favorites.created_at', [$fromDate, $toDate])
                ->whereBetween('orders.created_at', [$fromDate, $toDate])
                ->whereIn('orders.payment_status', ProfitCalculator::PAID_STATUSES)
                ->distinct('favorites.user_id')
                ->count('favorites.user_id');

            $uniqueCarted = CartEvent::where('event_type', 'add')
                ->whereBetween('created_at', [$fromDate, $toDate])
                ->distinct('session_id')
                ->count('session_id');

            $cartedWhoOrdered = DB::table('cart_events')
                ->join('order_events', function ($join) use ($fromDate, $toDate) {
                    $join->on('cart_events.session_id', '=', 'order_events.session_id')
                        ->where('order_events.event_type', 'placed')
                        ->whereBetween('order_events.created_at', [$fromDate, $toDate]);
                })
                ->where('cart_events.event_type', 'add')
                ->whereBetween('cart_events.created_at', [$fromDate, $toDate])
                ->distinct('cart_events.session_id')
                ->count('cart_events.session_id');

            $cartAbandonment = $addToCarts > 0
                ? $this->rate(max(0, $addToCarts - $orders), $addToCarts)
                : $this->rate(max(0, $checkoutsStarted - $checkoutsComplete), $checkoutsStarted);
            $cartAbandonment = min(100.0, max(0.0, $cartAbandonment));

            return [
                'funnel' => [
                    ['stage' => 'Visits', 'count' => $visits, 'rate' => 100.0],
                    ['stage' => 'Product Views', 'count' => $productViews, 'rate' => $this->rate($productViews, $visits)],
                    ['stage' => 'Added to Cart', 'count' => $addToCarts, 'rate' => $this->rate($addToCarts, $visits)],
                    ['stage' => 'Checkout Started', 'count' => $checkoutsStarted, 'rate' => $this->rate($checkoutsStarted, $visits)],
                    ['stage' => 'Orders Paid', 'count' => $orders, 'rate' => $this->rate($orders, $visits)],
                ],
                'rates' => [
                    'visit_to_order' => $this->rate($orders, $visits),
                    'cart_to_order' => $this->rate($cartedWhoOrdered, $uniqueCarted),
                    'favourite_to_order' => $this->rate($favoritersWhoOrdered, $uniqueFavoriters),
                    'add_to_cart_rate' => $this->rate($addToCarts, $visits),
                    'checkout_completion_rate' => $this->rate($checkoutsComplete, $checkoutsStarted),
                    'cart_abandonment_rate' => $cartAbandonment,
                ],
            ];
        });
    }

    public function getProductStats(string $from, string $to, string $groupBy): array
    {
        return $this->cache->remember('products_v4', [$from, $to, $groupBy], function () use ($from, $to) {
            $fromDate = Carbon::parse($from)->startOfDay();
            $toDate = Carbon::parse($to)->endOfDay();

            $fin = $this->profitCalculator->summarize($fromDate, $toDate);
            $soldProducts = $fin['products'];

            $topSelling = $soldProducts;
            usort($topSelling, fn (array $a, array $b) => [$b['units_sold'], $b['revenue']] <=> [$a['units_sold'], $a['revenue']]);
            $topSelling = array_slice($topSelling, 0, 10);

            $mostProfitable = $soldProducts;
            usort($mostProfitable, fn (array $a, array $b) => $b['profit'] <=> $a['profit']);
            $mostProfitable = array_slice($mostProfitable, 0, 10);

            $mostViewed = ProductView::whereBetween('created_at', [$fromDate, $toDate])
                ->selectRaw('product_id, COUNT(*) as view_count')
                ->groupBy('product_id')
                ->orderByDesc('view_count')
                ->limit(10)
                ->with('product:id,name,price,stock')
                ->get();

            $topViewedIds = $mostViewed->pluck('product_id');

            $viewedAndOrdered = $topViewedIds->isNotEmpty()
                ? OrderItem::join('orders', 'order_items.order_id', '=', 'orders.id')
                    ->whereBetween('orders.created_at', [$fromDate, $toDate])
                    ->whereIn('order_items.product_id', $topViewedIds)
                    ->whereIn('orders.payment_status', ProfitCalculator::PAID_STATUSES)
                    ->where('orders.status', '!=', 'cancelled')
                    ->selectRaw('order_items.product_id, COUNT(DISTINCT orders.user_id) as buyers')
                    ->groupBy('order_items.product_id')
                    ->pluck('buyers', 'product_id')
                : collect();

            $mostViewedFormatted = $mostViewed->map(function ($pv) use ($viewedAndOrdered): array {
                $buyers = (int) ($viewedAndOrdered[$pv->product_id] ?? 0);

                return [
                    'product_id' => (int) $pv->product_id,
                    'name' => $pv->product?->name ?? "Product #{$pv->product_id}",
                    'price' => (float) ($pv->product?->price ?? 0),
                    'stock' => (int) ($pv->product?->stock ?? 0),
                    'views' => (int) $pv->view_count,
                    'view_count' => (int) $pv->view_count,
                    'buyers' => $buyers,
                    'conversion_rate' => $this->rate($buyers, (int) $pv->view_count),
                ];
            })->values()->all();

            $wishlistRows = DB::table('favorites')
                ->join('products', 'products.id', '=', 'favorites.product_id')
                ->whereNull('products.deleted_at')
                ->whereBetween('favorites.created_at', [$fromDate, $toDate])
                ->selectRaw('favorites.product_id, products.name, products.price, products.stock, COUNT(*) as favourites')
                ->groupBy('favorites.product_id', 'products.name', 'products.price', 'products.stock')
                ->orderByDesc('favourites')
                ->limit(10)
                ->get()
                ->map(fn ($r): array => [
                    'product_id' => (int) $r->product_id,
                    'name' => $r->name,
                    'price' => (float) $r->price,
                    'stock' => (int) $r->stock,
                    'favourites' => (int) $r->favourites,
                ])->all();

            $soldIds = array_column($soldProducts, 'product_id');
            $lowPerformingQuery = Product::query()
                ->where('status', 'active')
                ->orderByDesc('stock')
                ->limit(10);
            if ($soldIds !== []) {
                $lowPerformingQuery->whereNotIn('id', $soldIds);
            }
            $lowPerforming = $lowPerformingQuery->get(['id', 'name', 'price', 'stock'])->map(fn (Product $p): array => [
                'product_id' => $p->id,
                'name' => $p->name,
                'price' => (float) $p->price,
                'stock' => (int) $p->stock,
                'units_sold' => 0,
            ])->all();

            $stockoutRisk = array_values(array_filter(
                $topSelling,
                fn (array $p): bool => ($p['stock'] ?? 0) <= max(5, (int) ($p['low_stock_threshold'] ?? 5))
            ));

            return [
                'top_selling' => $topSelling,
                'most_profitable' => $mostProfitable,
                'categories' => array_slice($fin['categories'], 0, 10),
                'most_viewed' => $mostViewedFormatted,
                'product_conversion' => $mostViewedFormatted,
                'wishlist_counts' => $wishlistRows,
                'low_performing' => $lowPerforming,
                'stockout_risk' => $stockoutRisk,
            ];
        });
    }

    public function getCustomerStats(string $from, string $to, string $groupBy): array
    {
        return $this->cache->remember('customers_v3', [$from, $to, $groupBy], function () use ($from, $to, $groupBy) {
            $fromDate = Carbon::parse($from)->startOfDay();
            $toDate = Carbon::parse($to)->endOfDay();

            $diffSeconds = max(1, $fromDate->diffInSeconds($toDate));
            $prevTo = $fromDate->copy()->subSecond();
            $prevFrom = $prevTo->copy()->subSeconds($diffSeconds);

            $monthStart = now()->startOfMonth();
            $monthEnd = now()->endOfDay();

            $totalCustomers = User::query()->where('role', 'user')->count();
            $newUsers = User::query()->where('role', 'user')->whereBetween('created_at', [$fromDate, $toDate])->count();
            $prevNewUsers = User::query()->where('role', 'user')->whereBetween('created_at', [$prevFrom, $prevTo])->count();
            $newCustomersThisMonth = User::query()->where('role', 'user')->whereBetween('created_at', [$monthStart, $monthEnd])->count();

            $paidBase = Order::query()
                ->whereIn('payment_status', ProfitCalculator::PAID_STATUSES)
                ->where('status', '!=', 'cancelled')
                ->whereNotNull('user_id');

            $rangePaidBase = (clone $paidBase)->whereBetween('created_at', [$fromDate, $toDate]);

            $totalBuyers = (clone $rangePaidBase)->distinct('user_id')->count('user_id');
            $allTimeBuyers = (clone $paidBase)->distinct('user_id')->count('user_id');
            $rangeOrdersCount = (clone $rangePaidBase)->count();
            $rangeRevenue = (float) (clone $rangePaidBase)->sum(DB::raw('COALESCE(total_amount, 0) + COALESCE(credit_total, 0)'));

            // Returning buyers = buyers in this range who already had a prior paid non-cancelled order before $fromDate
            $returningSub = static function ($query) use ($fromDate): void {
                $query->select(DB::raw(1))
                    ->from('orders as prev_orders')
                    ->whereColumn('prev_orders.user_id', 'orders.user_id')
                    ->whereNull('prev_orders.deleted_at')
                    ->whereIn('prev_orders.payment_status', ProfitCalculator::PAID_STATUSES)
                    ->where('prev_orders.status', '!=', 'cancelled')
                    ->where('prev_orders.created_at', '<', $fromDate);
            };
            $returningBuyers = (clone $rangePaidBase)
                ->whereExists($returningSub)
                ->distinct('user_id')
                ->count('user_id');
            $newBuyers = max(0, $totalBuyers - $returningBuyers);

            $returningRevenue = (float) (clone $rangePaidBase)
                ->whereExists($returningSub)
                ->sum(DB::raw('COALESCE(total_amount, 0) + COALESCE(credit_total, 0)'));
            $newBuyerRevenue = max(0.0, round($rangeRevenue - $returningRevenue, 2));

            $repeatBuyersSub = DB::table('orders')
                ->whereNull('deleted_at')
                ->whereIn('payment_status', ProfitCalculator::PAID_STATUSES)
                ->where('status', '!=', 'cancelled')
                ->whereNotNull('user_id')
                ->whereBetween('created_at', [$fromDate, $toDate])
                ->selectRaw('user_id')
                ->groupBy('user_id')
                ->havingRaw('COUNT(*) > 1');
            $repeatBuyers = DB::query()->fromSub($repeatBuyersSub, 'repeat_buyers')->count();

            $customerAvgSpending = $totalBuyers > 0 ? round($rangeRevenue / $totalBuyers, 2) : 0.0;
            $ordersPerBuyer = $totalBuyers > 0 ? round($rangeOrdersCount / $totalBuyers, 2) : 0.0;
            $buyerActivationRate = $totalCustomers > 0 ? round(($allTimeBuyers / $totalCustomers) * 100, 1) : 0.0;

            $clvRows = DB::table('orders')
                ->join('users', 'users.id', '=', 'orders.user_id')
                ->whereNull('orders.deleted_at')
                ->whereIn('orders.payment_status', ProfitCalculator::PAID_STATUSES)
                ->where('orders.status', '!=', 'cancelled')
                ->selectRaw('orders.user_id, users.username, users.email, COUNT(*) as orders_count, COALESCE(SUM(COALESCE(orders.total_amount, 0) + COALESCE(orders.credit_total, 0)), 0) as lifetime_value, MAX(orders.created_at) as last_order_at')
                ->groupBy('orders.user_id', 'users.username', 'users.email')
                ->orderByDesc('lifetime_value')
                ->limit(10)
                ->get()
                ->map(function ($row): array {
                    $ordersCnt = max(1, (int) $row->orders_count);
                    $ltv = round((float) $row->lifetime_value, 2);

                    return [
                        'user_id' => (int) $row->user_id,
                        'name' => $row->username ?: $row->email ?: "Customer #{$row->user_id}",
                        'email' => $row->email,
                        'orders_count' => $ordersCnt,
                        'lifetime_value' => $ltv,
                        'avg_order_value' => round($ltv / $ordersCnt, 2),
                        'last_order_at' => $row->last_order_at,
                    ];
                })->all();

            return [
                'summary' => [
                    'total_customers' => $totalCustomers,
                    'new_users' => $newUsers,
                    'new_customers_this_month' => $newCustomersThisMonth,
                    'all_time_buyers' => $allTimeBuyers,
                    'buyer_activation_rate' => $buyerActivationRate,
                    'new_buyers' => $newBuyers,
                    'returning_users' => $returningBuyers,
                    'repeat_buyers' => $repeatBuyers,
                    'total_buyers' => $totalBuyers,
                    'repeat_rate' => $this->rate($repeatBuyers, $totalBuyers),
                    'returning_rate' => $this->rate($returningBuyers, $totalBuyers),
                    'customer_avg_spending' => $customerAvgSpending,
                    'orders_per_buyer' => $ordersPerBuyer,
                    'new_buyer_revenue' => $newBuyerRevenue,
                    'returning_buyer_revenue' => round($returningRevenue, 2),
                ],
                'trends' => [
                    'new_users' => $this->trend($newUsers, $prevNewUsers),
                ],
                'top_clv_customers' => $clvRows,
                'chart' => $this->buildChartForField($fromDate, $toDate, $groupBy, 'new_users'),
            ];
        });
    }

    private function sumAggregates(Carbon $from, Carbon $to, string $groupBy): array
    {
        $blank = [
            'visits' => 0, 'unique_visitors' => 0, 'page_views' => 0,
            'product_views' => 0, 'add_to_carts' => 0, 'checkouts_started' => 0,
            'checkouts_completed' => 0, 'orders_placed' => 0, 'orders_revenue' => 0,
            'new_users' => 0,
        ];

        $rows = match ($groupBy) {
            'hourly' => HourlyAggregate::whereBetween('hour_at', [$from, $to])->get(),
            default => $this->dailyAggregatesQuery($from, $to)->get(),
        };

        if ($rows->isEmpty() && $groupBy === 'monthly') {
            $rows = $this->monthlyAggregatesQuery($from, $to)->get();
        }

        if ($rows->isEmpty()) {
            return $blank;
        }

        return [
            'visits' => (int) $rows->sum('visits'),
            'unique_visitors' => (int) $rows->sum('unique_visitors'),
            'page_views' => (int) $rows->sum('page_views'),
            'product_views' => (int) $rows->sum('product_views'),
            'add_to_carts' => (int) $rows->sum('add_to_carts'),
            'checkouts_started' => (int) $rows->sum('checkouts_started'),
            'checkouts_completed' => (int) $rows->sum('checkouts_completed'),
            'orders_placed' => (int) $rows->sum('orders_placed'),
            'orders_revenue' => (float) $rows->sum('orders_revenue'),
            'new_users' => (int) $rows->sum('new_users'),
        ];
    }

    private function buildChartForField(Carbon $from, Carbon $to, string $groupBy, string $field): array
    {
        return match ($groupBy) {
            'hourly' => HourlyAggregate::whereBetween('hour_at', [$from, $to])
                ->orderBy('hour_at')
                ->get(['hour_at as period', $field])
                ->toArray(),
            'monthly' => $this->monthlyAggregatesQuery($from, $to)
                ->orderBy('year')->orderBy('month')
                ->get(['year', 'month', $field])
                ->map(fn ($r) => ['period' => sprintf('%04d-%02d', $r->year, $r->month), $field => $r->$field])
                ->toArray(),
            default => $this->dailyAggregatesQuery($from, $to)
                ->orderBy('date')
                ->get(['date as period', $field])
                ->toArray(),
        };
    }

    private function rate(int|float $numerator, int|float $denominator): float
    {
        if ($denominator <= 0) {
            return 0.0;
        }

        return round(($numerator / $denominator) * 100, 2);
    }

    private function trend(int|float $current, int|float $previous): array
    {
        if ($previous == 0) {
            $change = $current > 0 ? 100.0 : ($current < 0 ? -100.0 : 0.0);
        } else {
            $change = round((($current - $previous) / abs($previous)) * 100, 2);
        }

        return [
            'current' => $current,
            'previous' => $previous,
            'change_percent' => $change,
            'direction' => $change >= 0 ? 'up' : 'down',
        ];
    }

    private function monthlyAggregatesQuery(Carbon $from, Carbon $to): Builder
    {
        return MonthlyAggregate::query()
            ->where(function (Builder $query) use ($from) {
                $query->where('year', '>', $from->year)
                    ->orWhere(function (Builder $query) use ($from) {
                        $query->where('year', $from->year)
                            ->where('month', '>=', $from->month);
                    });
            })
            ->where(function (Builder $query) use ($to) {
                $query->where('year', '<', $to->year)
                    ->orWhere(function (Builder $query) use ($to) {
                        $query->where('year', $to->year)
                            ->where('month', '<=', $to->month);
                    });
            });
    }

    private function dailyAggregatesQuery(Carbon $from, Carbon $to): Builder
    {
        return DailyAggregate::query()
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString());
    }
}
