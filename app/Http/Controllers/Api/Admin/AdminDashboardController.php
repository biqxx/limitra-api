<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Models\Affiliate\AffiliateApplication;
use App\Models\Affiliate\AffiliateWithdrawal;
use App\Models\Order\ReturnRequest;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Analytics\AnalyticsCache;
use App\Services\Analytics\ProfitCalculator;
use App\Services\Catalog\CatalogCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AdminDashboardController extends BaseController
{
    public function __construct(
        private readonly ProfitCalculator $profitCalculator,
        private readonly CatalogCache $catalogCache,
        private readonly AnalyticsCache $analyticsCache,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $cacheKey = 'admin:dashboard:metrics:v3:'.$this->catalogCache->productsVersion().':'.$this->analyticsCache->version();

        $payload = Cache::remember($cacheKey, 120, function (): array {
            $allTime = $this->profitCalculator->summarize();

            $monthStart = now()->startOfMonth();
            $monthEnd = now()->endOfDay();
            $thisMonth = $this->profitCalculator->summarize($monthStart, $monthEnd);

            $prevMonthStart = now()->subMonthNoOverflow()->startOfMonth();
            $prevMonthEnd = now()->subMonthNoOverflow()->endOfMonth();
            $lastMonth = $this->profitCalculator->summarize($prevMonthStart, $prevMonthEnd);

            $customersCount = User::query()->where('role', 'user')->count();
            $newCustomersThisMonth = User::query()
                ->where('role', 'user')
                ->whereBetween('created_at', [$monthStart, $monthEnd])
                ->count();

            $productCounts = Product::query()
                ->selectRaw(
                    "COUNT(*) AS total_products,
                     SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_products,
                     SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_products,
                     SUM(CASE WHEN status = 'active' AND stock <= 0 THEN 1 ELSE 0 END) AS out_of_stock_products,
                     SUM(CASE WHEN status = 'active' AND stock > 0 AND stock <= COALESCE(low_stock_threshold, 5) THEN 1 ELSE 0 END) AS low_stock_products"
                )
                ->first();

            $pendingApplications = AffiliateApplication::query()->where('status', 'pending')->count();
            $pendingWithdrawals = AffiliateWithdrawal::query()->where('status', 'pending')->count();
            $pendingReturns = ReturnRequest::query()->where('status', 'pending')->count();

            $topSelling = $allTime['products'];
            usort($topSelling, fn (array $a, array $b) => $b['units_sold'] <=> $a['units_sold']);
            $topSelling = array_slice($topSelling, 0, 5);

            // If no orders exist yet, fall back to top-rated active products so the panel is never broken.
            if ($topSelling === []) {
                $topSelling = Product::query()
                    ->with('productImages')
                    ->where('status', 'active')
                    ->orderByDesc('is_bestseller')
                    ->orderByDesc('review_count')
                    ->orderByDesc('average_rating')
                    ->limit(5)
                    ->get(['id', 'name', 'price', 'stock', 'average_rating', 'review_count', 'images'])
                    ->map(fn (Product $p): array => [
                        'product_id' => $p->id,
                        'name' => $p->name,
                        'price' => (float) $p->price,
                        'stock' => (int) $p->stock,
                        'rating' => (float) ($p->average_rating ?? 0),
                        'reviews' => (int) ($p->review_count ?? 0),
                        'image' => $p->productImages->first()?->path ?? (is_array($p->images) ? ($p->images[0] ?? null) : null),
                        'units_sold' => 0,
                        'revenue' => 0.0,
                        'profit' => 0.0,
                        'margin_pct' => 0.0,
                    ])
                    ->all();
            }

            $metrics = [
                'total_orders' => $allTime['all_orders_count'],
                'paid_orders' => $allTime['orders_count'],
                'pending_orders' => $allTime['pending_orders'],
                'completed_orders' => $allTime['completed_orders'],
                'fulfilment_rate_pct' => $allTime['pipeline']['fulfilment_rate_pct'],
                'total_revenue' => number_format($allTime['total_revenue'], 2, '.', ''),
                'total_cogs' => number_format($allTime['cogs'], 2, '.', ''),
                'total_profit' => number_format($allTime['gross_profit'], 2, '.', ''),
                'net_profit' => number_format($allTime['net_profit'], 2, '.', ''),
                'gross_margin_pct' => $allTime['gross_margin_pct'],
                'net_margin_pct' => $allTime['net_margin_pct'],
                'cost_coverage_pct' => $allTime['cost_coverage_pct'],
                'total_customers' => $customersCount,
                'new_customers_this_month' => $newCustomersThisMonth,
                'total_products' => (int) ($productCounts->total_products ?? 0),
                'active_products' => (int) ($productCounts->active_products ?? 0),
                'draft_products' => (int) ($productCounts->draft_products ?? 0),
                'low_stock_products' => (int) ($productCounts->low_stock_products ?? 0),
                'out_of_stock_products' => (int) ($productCounts->out_of_stock_products ?? 0),
                'partner_sales' => number_format($allTime['partner_sales'], 2, '.', ''),
                'affiliate_sales' => number_format($allTime['affiliate_sales'], 2, '.', ''),
                'store_sales' => number_format($allTime['store_sales'], 2, '.', ''),
            ];

            return [
                'metrics' => $metrics,
                'this_month' => [
                    'revenue' => $thisMonth['total_revenue'],
                    'profit' => $thisMonth['gross_profit'],
                    'net_profit' => $thisMonth['net_profit'],
                    'gross_margin_pct' => $thisMonth['gross_margin_pct'],
                    'orders' => $thisMonth['orders_count'],
                    'units_sold' => $thisMonth['units_sold'],
                    'new_customers' => $newCustomersThisMonth,
                    'customer_avg_spending' => $thisMonth['customer_avg_spending'],
                    'aov' => $thisMonth['aov'],
                    'revenue_change_pct' => $this->pctChange($thisMonth['total_revenue'], $lastMonth['total_revenue']),
                    'profit_change_pct' => $this->pctChange($thisMonth['gross_profit'], $lastMonth['gross_profit']),
                    'orders_change_pct' => $this->pctChange($thisMonth['orders_count'], $lastMonth['orders_count']),
                ],
                'top_selling_products' => $topSelling,
                'pending_actions' => [
                    'affiliate_applications' => $pendingApplications,
                    'affiliate_withdrawals' => $pendingWithdrawals,
                    'return_requests' => $pendingReturns,
                ],
            ];
        });

        return $this->success($payload, 'Admin dashboard metrics retrieved.');
    }

    public function health(Request $request): JsonResponse
    {
        $dbStatus = 'healthy';
        try {
            DB::connection()->getPdo();
        } catch (\Throwable) {
            $dbStatus = 'unhealthy';
        }

        $cacheStatus = 'healthy';
        try {
            Cache::put('health_check', true, 10);
            $cacheStatus = Cache::get('health_check') ? 'healthy' : 'degraded';
        } catch (\Throwable) {
            $cacheStatus = 'unhealthy';
        }

        $overall = ($dbStatus === 'healthy' && $cacheStatus === 'healthy') ? 'healthy' : 'degraded';

        return $this->success([
            'status' => $overall,
            'timestamp' => now()->toIso8601String(),
            'environment' => config('app.env'),
            'checks' => [
                'database' => $dbStatus,
                'cache' => $cacheStatus,
            ],
        ], 'System health status.');
    }

    private function pctChange(int|float $current, int|float $previous): float
    {
        if ($previous == 0) {
            return $current > 0 ? 100.0 : ($current < 0 ? -100.0 : 0.0);
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }
}
