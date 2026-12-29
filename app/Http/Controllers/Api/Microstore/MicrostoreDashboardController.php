<?php

namespace App\Http\Controllers\Api\Microstore;

use App\Http\Controllers\Api\BaseController;
use App\Models\Commission\CommissionChannelConfig;
use App\Models\Commission\CommissionTierAdjustment;
use App\Models\Commission\StoreCommission;
use App\Models\Microstore\Microstore;
use App\Models\Microstore\MicrostoreProduct;
use App\Models\Microstore\MicrostoreWithdrawal;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Product\Review;
use App\Services\Commission\CommissionResolutionService;
use App\Services\Microstore\MicrostoreAttributionService;
use App\Services\Settings\BusinessSettingsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class MicrostoreDashboardController extends BaseController
{
    public function __construct(
        private readonly BusinessSettingsService $settings,
        private readonly MicrostoreAttributionService $attribution,
        private readonly CommissionResolutionService $commissionRules,
    ) {}

    /**
     * Orders listed by products (product-first rows), NOT grouped by customer.
     */
    #[OA\Get(
        path: '/my-microstore/orders',
        tags: ['My Microstore'],
        summary: 'List microstore orders grouped/listed by product items',
        security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Product-first store orders', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse'))]
    )]
    public function orders(Request $request): JsonResponse
    {
        $microstore = $this->ownedStoreOrFail($request);
        $status = $request->input('status');
        $search = trim((string) $request->input('search', ''));
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        $query = OrderItem::query()
            ->with(['order', 'product.productImages'])
            ->where('order_items.microstore_id', $microstore->id)
            ->whereHas('order', function ($q) use ($status): void {
                $q->when($status, fn ($oq) => $oq->where('status', $status));
            })
            ->when($search !== '', function ($q) use ($search): void {
                $needle = '%'.mb_strtolower($search).'%';
                $q->where(function ($sq) use ($needle): void {
                    $sq->whereRaw('LOWER(product_name) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(COALESCE(sku, \'\')) LIKE ?', [$needle])
                        ->orWhereHas('order', fn ($oq) => $oq->whereRaw('LOWER(number) LIKE ?', [$needle]));
                });
            })
            ->latest('id');

        $paginator = $query->paginate($perPage);

        $items = collect($paginator->items())->map(function (OrderItem $item): array {
            $order = $item->order;
            $product = $item->product;
            $image = $product?->productImages?->first()?->path
                ?? (is_array($product?->images) ? ($product->images[0] ?? null) : null);

            return [
                'order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'product_image' => $image,
                'sku' => $item->sku,
                'selected_options' => $item->selected_options ?? [],
                'quantity' => (int) $item->quantity,
                'unit_price' => (float) ($item->unit_price ?? $item->price_at_purchase ?? 0),
                'line_total' => (float) ($item->line_total ?? 0),
                'order_id' => $order?->id,
                'order_number' => $order?->number,
                'order_status' => $order?->status,
                'payment_status' => $order?->payment_status,
                'fulfilment_status' => $order?->fulfilment_status,
                'currency' => $order?->currency ?? 'NGN',
                'ordered_at' => $order?->created_at?->toIso8601String(),
                'buyer_ref' => $order?->user_id ? 'CUST-'.$order->user_id : 'GUEST',
            ];
        })->values();

        $statusBreakdown = Order::query()
            ->whereHas('items', fn ($items) => $items->where('microstore_id', $microstore->id))
            ->select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        return $this->success([
            'items' => $items,
            'status_breakdown' => $statusBreakdown,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Store product orders retrieved.');
    }

    public function bulkOrderStatus(Request $request): JsonResponse
    {
        $this->ownedStoreOrFail($request);

        return $this->error('Order status is managed by Limitra fulfilment.', 403);
    }

    #[OA\Get(
        path: '/my-microstore/inventory',
        tags: ['My Microstore'],
        summary: 'Get microstore curated product inventory',
        security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Inventory retrieved', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse'))]
    )]
    public function inventory(Request $request): JsonResponse
    {
        $microstore = $this->ownedStoreOrFail($request);
        $perPage = min(max($request->integer('per_page', 25), 1), 100);

        $summaryRow = DB::table('microstore_products')
            ->leftJoin('products', 'products.id', '=', 'microstore_products.product_id')
            ->where('microstore_products.microstore_id', $microstore->id)
            ->selectRaw(
                'COUNT(*) AS total_items,
                 SUM(CASE WHEN COALESCE(products.stock, 0) <= 0 THEN 1 ELSE 0 END) AS out_of_stock,
                 SUM(CASE WHEN COALESCE(products.stock, 0) > 0 AND COALESCE(products.stock, 0) <= COALESCE(products.low_stock_threshold, 5) THEN 1 ELSE 0 END) AS low_stock,
                 SUM(CASE WHEN COALESCE(products.stock, 0) > COALESCE(products.low_stock_threshold, 5) THEN 1 ELSE 0 END) AS in_stock'
            )
            ->first();

        $paginator = MicrostoreProduct::query()
            ->with(['product.productImages', 'product.variants', 'product.commissionOverrides'])
            ->where('microstore_id', $microstore->id)
            ->orderByDesc('is_pinned')
            ->orderBy('sort_order')
            ->paginate($perPage);

        $channel = CommissionChannelConfig::channelForMicrostoreType($microstore->type);
        $rulesContext = $this->commissionRules->requestContext($request);

        $summary = [
            'total_items' => (int) ($summaryRow->total_items ?? 0),
            'in_stock' => (int) ($summaryRow->in_stock ?? 0),
            'low_stock' => (int) ($summaryRow->low_stock ?? 0),
            'out_of_stock' => (int) ($summaryRow->out_of_stock ?? 0),
        ];

        $items = collect($paginator->items())->map(function (MicrostoreProduct $entry) use ($channel, $rulesContext): array {
            $product = $entry->product;
            $stock = (int) ($product?->stock ?? 0);
            $threshold = (int) ($product?->low_stock_threshold ?? 5);
            $outOfStock = $stock <= 0;
            $lowStock = ! $outOfStock && $stock <= $threshold;

            $image = $product?->productImages?->first()?->path
                ?? (is_array($product?->images) ? ($product->images[0] ?? null) : null);
            $price = (float) ($product?->effectivePrice() ?? $product?->price ?? 0);
            $rate = $this->commissionRules->resolveBaseRate($channel, $product, $rulesContext);

            return [
                'product_id' => $entry->product_id,
                'name' => $entry->custom_title ?: $product?->name,
                'sku' => $product?->sku,
                'image' => $image,
                'price' => $price,
                'commission_rate' => $rate['is_active'] ? $rate['rate_percent'] : 0.0,
                'rate_source' => $rate['source'],
                'estimated_commission' => $rate['is_active'] ? round($price * $rate['rate_percent'] / 100, 2) : 0.0,
                'stock' => $stock,
                'low_stock_threshold' => $threshold,
                'in_stock' => ! $outOfStock,
                'is_low_stock' => $lowStock,
                'status' => $product?->status ?? 'draft',
                'variants_count' => $product?->variants?->count() ?? 0,
                'variants' => ($product?->variants ?? collect())->map(fn ($v) => [
                    'id' => $v->id,
                    'sku' => $v->sku,
                    'attributes' => $v->attributes,
                    'stock' => (int) $v->stock,
                    'price' => (float) $v->effectivePrice($product),
                    'compare_at_price' => $v->effectiveCompareAtPrice($product) !== null ? (float) $v->effectiveCompareAtPrice($product) : null,
                    'status' => $v->status,
                ])->values(),
            ];
        })->values();

        return $this->success([
            'summary' => $summary,
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Store inventory retrieved.');
    }

    #[OA\Get(
        path: '/my-microstore/customers',
        tags: ['My Microstore'],
        summary: 'List microstore customers',
        security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Customers retrieved', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse'))]
    )]
    public function customers(Request $request): JsonResponse
    {
        $microstore = $this->ownedStoreOrFail($request);
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        $lines = OrderItem::query()->where('microstore_id', $microstore->id)
            ->select('order_id')->selectRaw('SUM(line_total) AS store_subtotal')->groupBy('order_id');
        $rows = Order::query()
            ->with('user:id,name,username,email')
            ->joinSub($lines, 'store_lines', 'store_lines.order_id', '=', 'orders.id')
            ->whereNotNull('user_id')
            ->select(
                'user_id',
                DB::raw('COUNT(*) as orders_count'),
                DB::raw('SUM(store_lines.store_subtotal) as total_spent'),
                DB::raw('MAX(orders.created_at) as last_order_at')
            )
            ->groupBy('user_id')
            ->orderByDesc('total_spent')
            ->paginate($perPage);

        $items = collect($rows->items())->map(fn ($r): array => [
            'customer_id' => $r->user_id,
            'name' => $r->user?->name ?: $r->user?->username ?: 'Customer #'.$r->user_id,
            'email' => $r->user?->email,
            'orders_count' => (int) $r->orders_count,
            'total_spent' => (float) $r->total_spent,
            'last_order_at' => $r->last_order_at,
        ])->values();

        return $this->success([
            'items' => $items,
            'pagination' => [
                'current_page' => $rows->currentPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
                'last_page' => $rows->lastPage(),
            ],
        ], 'Store customers retrieved.');
    }

    #[OA\Get(
        path: '/my-microstore/reviews',
        tags: ['My Microstore'],
        summary: 'List reviews for microstore products',
        security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Reviews retrieved', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse'))]
    )]
    public function reviews(Request $request): JsonResponse
    {
        $microstore = $this->ownedStoreOrFail($request);
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        $productIds = MicrostoreProduct::where('microstore_id', $microstore->id)->pluck('product_id');

        $paginator = Review::query()
            ->with(['user:id,name,username', 'product:id,name,slug'])
            ->whereIn('product_id', $productIds)
            ->latest('id')
            ->paginate($perPage);

        $avgRating = (float) (Review::whereIn('product_id', $productIds)->avg('rating') ?? 0);

        $items = collect($paginator->items())->map(fn (Review $rev): array => [
            'id' => $rev->id,
            'product_id' => $rev->product_id,
            'product_name' => $rev->product?->name,
            'rating' => (int) $rev->rating,
            'title' => $rev->title,
            'comment' => $rev->comment,
            'reviewer_name' => $rev->user?->name ?: $rev->user?->username ?: 'Verified Buyer',
            'verified_purchase' => (bool) $rev->verified_purchase,
            'created_at' => $rev->created_at?->toIso8601String(),
        ])->values();

        return $this->success([
            'average_rating' => round($avgRating, 2),
            'total_reviews' => $paginator->total(),
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Store reviews retrieved.');
    }

    #[OA\Get(
        path: '/my-microstore/earnings',
        tags: ['My Microstore'],
        summary: 'Get microstore commission earnings summary',
        security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Earnings retrieved', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse'))]
    )]
    public function earnings(Request $request): JsonResponse
    {
        $microstore = $this->ownedStoreOrFail($request);
        $channel = CommissionChannelConfig::channelForMicrostoreType($microstore->type);
        $summary = $this->computeEarningsSummary($microstore);
        $lineRefunds = $this->attribution->processedLineRefunds()->pluck('amount', 'order_item_id');

        $orders = $this->storeOrders($microstore)->latest('id')->limit(25)->get();
        $commissionsByOrder = StoreCommission::query()
            ->where('microstore_id', $microstore->id)
            ->whereIn('order_id', $orders->pluck('id')->all())
            ->get()
            ->groupBy('order_id');

        $recentOrders = $orders->map(function (Order $order) use ($summary, $commissionsByOrder, $lineRefunds): array {
            $orderCommissions = $commissionsByOrder->get($order->id, collect());
            if ($orderCommissions->isNotEmpty()) {
                $total = 0.0;
                $commission = 0.0;
                $sources = [];
                foreach ($orderCommissions as $sc) {
                    if ($sc->status === 'reversed') {
                        continue;
                    }
                    $sale = (float) $sc->sale_amount;
                    $refunded = (float) ($lineRefunds[$sc->order_item_id] ?? 0);
                    $ratio = $sale > 0 ? max(0.0, ($sale - $refunded) / $sale) : 0.0;
                    $total += round(max(0.0, $sale - $refunded), 2);
                    $commission += round((float) $sc->commission_amount * $ratio, 2);
                    $sources[] = $sc->rate_source;
                }
                $total = round($total, 2);
                $commission = round($commission, 2);
                $effectiveRate = $total > 0 ? round(($commission / $total) * 100, 2) : 0.0;
                $rateSource = count(array_unique($sources)) === 1 ? $sources[0] : (count($sources) > 1 ? 'mixed' : 'global');
            } else {
                $total = $this->netStoreSales($order);
                $commission = round($total * ($summary['commission_rate'] / 100), 2);
                $effectiveRate = $summary['commission_rate'];
                $rateSource = 'global';
            }

            return [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'order_total' => $total,
                'commission_rate' => $effectiveRate,
                'rate_source' => $rateSource,
                'commission_amount' => $commission,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'earning_status' => $this->isSettled($order) ? 'available' : 'pending',
                'created_at' => $order->created_at?->toIso8601String(),
            ];
        })->values();

        $adjustments = CommissionTierAdjustment::query()
            ->where('channel', $channel)
            ->where('microstore_id', $microstore->id)
            ->where('status', 'applied')
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (CommissionTierAdjustment $adj): array => [
                'id' => $adj->id,
                'commission_month' => $adj->commission_month,
                'tier_name' => $adj->tier_name,
                'threshold_ngn' => (float) $adj->threshold_ngn,
                'delta_basis_points' => (int) $adj->delta_basis_points,
                'adjustment_amount' => (float) $adj->adjustment_amount,
                'created_at' => $adj->created_at?->toIso8601String(),
            ])->values();

        $month = $this->commissionRules->commissionMonthFor();
        $mtdSales = $this->commissionRules->monthlySalesForStore($microstore, $month);
        $volumeProgress = $this->commissionRules->resolveTierProgress($channel, $mtdSales, $this->commissionRules->requestContext($request));

        return $this->success([
            ...$summary,
            'monthly_volume_progress' => $volumeProgress,
            'tier_adjustments' => $adjustments,
            'entries' => $recentOrders,
        ], 'Store earnings retrieved.');
    }

    #[OA\Get(
        path: '/my-microstore/withdrawals',
        tags: ['My Microstore'],
        summary: 'List microstore withdrawal requests',
        security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Withdrawals retrieved', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse'))]
    )]
    public function withdrawals(Request $request): JsonResponse
    {
        $microstore = $this->ownedStoreOrFail($request);
        $summary = $this->computeEarningsSummary($microstore);
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        $paginator = MicrostoreWithdrawal::query()
            ->where('microstore_id', $microstore->id)
            ->latest('id')
            ->paginate($perPage);

        return $this->success([
            'available_balance' => $summary['available_balance'],
            'pending_withdrawals' => $summary['pending_withdrawals'],
            'withdrawn_total' => $summary['withdrawn_total'],
            'items' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Store withdrawals retrieved.');
    }

    #[OA\Post(
        path: '/my-microstore/withdrawals',
        tags: ['My Microstore'],
        summary: 'Request a microstore payout withdrawal',
        security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 201, description: 'Withdrawal submitted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse'))]
    )]
    public function requestWithdrawal(Request $request): JsonResponse
    {
        $microstore = $this->ownedStoreOrFail($request);
        $user = $request->user('api');

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:100'],
            'payout_method' => ['nullable', 'string', 'max:50'],
            'payout_details' => ['required', 'array:bank_name,account_number,account_name'],
            'payout_details.bank_name' => ['required', 'string', 'max:120'],
            'payout_details.account_number' => ['required', 'string', 'max:40'],
            'payout_details.account_name' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $amount = round((float) $validated['amount'], 2);

        $withdrawal = DB::transaction(function () use ($microstore, $user, $validated, $amount): MicrostoreWithdrawal {
            $store = Microstore::whereKey($microstore->id)->lockForUpdate()->firstOrFail();
            abort_unless($store->isPubliclyActive(), 403, 'The store must be approved and active to request a withdrawal.');
            $summary = $this->computeEarningsSummary($microstore);

            if ($amount > $summary['available_balance']) {
                abort(422, 'Requested amount exceeds available store balance.');
            }

            return MicrostoreWithdrawal::create([
                'microstore_id' => $microstore->id,
                'user_id' => $user->id,
                'amount' => $amount,
                'currency' => 'NGN',
                'status' => 'pending',
                'payout_method' => $validated['payout_method'] ?? 'bank_transfer',
                'payout_details' => $validated['payout_details'],
                'reference' => 'MSW-'.strtoupper(Str::random(10)),
                'notes' => $validated['notes'] ?? null,
            ]);
        });

        return $this->success($withdrawal, 'Withdrawal request submitted.', 201);
    }

    #[OA\Get(
        path: '/my-microstore/transactions',
        tags: ['My Microstore'],
        summary: 'List microstore financial transactions',
        security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Transactions retrieved', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse'))]
    )]
    public function transactions(Request $request): JsonResponse
    {
        $microstore = $this->ownedStoreOrFail($request);
        $summary = $this->computeEarningsSummary($microstore);

        $channel = CommissionChannelConfig::channelForMicrostoreType($microstore->type);
        $lineRefunds = $this->attribution->processedLineRefunds()->pluck('amount', 'order_item_id');
        $orders = $this->storeOrders($microstore)->latest('id')->limit(50)->get();
        $commissionsByOrder = StoreCommission::query()
            ->where('microstore_id', $microstore->id)
            ->whereIn('order_id', $orders->pluck('id')->all())
            ->get()
            ->groupBy('order_id');

        $credits = $orders->map(function (Order $order) use ($summary, $commissionsByOrder, $lineRefunds): array {
            $orderCommissions = $commissionsByOrder->get($order->id, collect());
            if ($orderCommissions->isNotEmpty()) {
                $amount = 0.0;
                foreach ($orderCommissions as $sc) {
                    if ($sc->status === 'reversed') {
                        continue;
                    }
                    $sale = (float) $sc->sale_amount;
                    $refunded = (float) ($lineRefunds[$sc->order_item_id] ?? 0);
                    $ratio = $sale > 0 ? max(0.0, ($sale - $refunded) / $sale) : 0.0;
                    $amount += round((float) $sc->commission_amount * $ratio, 2);
                }
                $amount = round($amount, 2);
            } else {
                $total = $this->netStoreSales($order);
                $amount = round($total * ($summary['commission_rate'] / 100), 2);
            }

            return [
                'id' => 'ord-'.$order->id,
                'type' => 'commission',
                'direction' => 'credit',
                'reference' => $order->number,
                'amount' => $amount,
                'status' => $this->isSettled($order) ? 'settled' : 'pending',
                'description' => "Commission from order {$order->number}",
                'created_at' => $order->created_at?->toIso8601String(),
            ];
        });

        $adjustments = CommissionTierAdjustment::query()
            ->where('channel', $channel)
            ->where('microstore_id', $microstore->id)
            ->where('status', 'applied')
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (CommissionTierAdjustment $adj): array => [
                'id' => 'adj-'.$adj->id,
                'type' => 'tier_adjustment',
                'direction' => (float) $adj->adjustment_amount >= 0 ? 'credit' : 'debit',
                'reference' => $adj->commission_month,
                'amount' => abs((float) $adj->adjustment_amount),
                'status' => 'settled',
                'description' => "Monthly tier adjustment ({$adj->tier_name} · {$adj->commission_month})",
                'created_at' => $adj->created_at?->toIso8601String(),
            ]);

        $debits = MicrostoreWithdrawal::query()
            ->where('microstore_id', $microstore->id)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (MicrostoreWithdrawal $w): array => [
                'id' => 'wd-'.$w->id,
                'type' => 'withdrawal',
                'direction' => 'debit',
                'reference' => $w->reference,
                'amount' => (float) $w->amount,
                'status' => $w->status,
                'description' => 'Store payout request',
                'created_at' => $w->created_at?->toIso8601String(),
            ]);

        $merged = $credits->concat($adjustments)->concat($debits)
            ->sortByDesc('created_at')
            ->values();

        return $this->success([
            'items' => $merged,
            'total' => $merged->count(),
        ], 'Store transactions retrieved.');
    }

    /**
     * @return array<string, float>
     */
    private function computeEarningsSummary(Microstore $microstore): array
    {
        $channel = CommissionChannelConfig::channelForMicrostoreType($microstore->type);
        $ctx = $this->commissionRules->buildContext()[$channel] ?? null;
        $fallbackRate = $ctx
            ? ($ctx['is_active'] ? (float) $ctx['global_rate_percent'] : 0.0)
            : ($microstore->isCelebrityStore() ? 15.0 : 10.0);

        $lineRefunds = $this->attribution->processedLineRefunds()->pluck('amount', 'order_item_id');
        $commissionsByOrder = StoreCommission::query()
            ->where('microstore_id', $microstore->id)
            ->get()
            ->groupBy('order_id');

        $grossSales = 0.0;
        $settledEarned = 0.0;
        $pendingEarnings = 0.0;
        $settledMonths = [];

        foreach ($this->storeOrders($microstore)->cursor() as $order) {
            $isSettled = $this->isSettled($order);
            $orderCommissions = $commissionsByOrder->get($order->id, collect());

            if ($orderCommissions->isNotEmpty()) {
                $sales = 0.0;
                $commission = 0.0;
                foreach ($orderCommissions as $sc) {
                    if ($sc->status === 'reversed') {
                        continue;
                    }
                    $saleAmt = (float) $sc->sale_amount;
                    $refunded = (float) ($lineRefunds[$sc->order_item_id] ?? 0);
                    $ratio = $saleAmt > 0 ? max(0.0, ($saleAmt - $refunded) / $saleAmt) : 0.0;
                    $sales += round(max(0.0, $saleAmt - $refunded), 2);
                    $commission += round((float) $sc->commission_amount * $ratio, 2);
                    if ($isSettled && $sc->commission_month) {
                        $settledMonths[$sc->commission_month] = true;
                    }
                }
                $sales = round($sales, 2);
                $commission = round($commission, 2);
            } else {
                $sales = $this->netStoreSales($order);
                $commission = round($sales * $fallbackRate / 100, 2);
            }

            $grossSales += $sales;
            if ($isSettled) {
                $settledEarned += $commission;
            } else {
                $pendingEarnings += $commission;
            }
        }

        $adjustments = CommissionTierAdjustment::query()
            ->where('channel', $channel)
            ->where('microstore_id', $microstore->id)
            ->where('status', 'applied')
            ->get();

        foreach ($adjustments as $adj) {
            $amt = (float) $adj->adjustment_amount;
            if (isset($settledMonths[$adj->commission_month])) {
                $settledEarned += $amt;
            } else {
                $pendingEarnings += $amt;
            }
        }

        $settledEarned = max(0.0, round($settledEarned, 2));
        $pendingEarnings = max(0.0, round($pendingEarnings, 2));
        $totalEarned = round($settledEarned + $pendingEarnings, 2);

        $withdrawnTotal = (float) MicrostoreWithdrawal::query()
            ->where('microstore_id', $microstore->id)
            ->whereIn('status', ['approved', 'paid'])
            ->sum('amount');

        $pendingWithdrawals = (float) MicrostoreWithdrawal::query()
            ->where('microstore_id', $microstore->id)
            ->where('status', 'pending')
            ->sum('amount');

        $availableBalance = max(0.0, round($settledEarned - $withdrawnTotal - $pendingWithdrawals, 2));

        return [
            'commission_rate' => $fallbackRate,
            'channel' => $channel,
            'gross_sales' => round($grossSales, 2),
            'total_earned' => $totalEarned,
            'settled_earnings' => $settledEarned,
            'pending_earnings' => $pendingEarnings,
            'withdrawn_total' => round($withdrawnTotal, 2),
            'pending_withdrawals' => round($pendingWithdrawals, 2),
            'available_balance' => $availableBalance,
        ];
    }

    private function storeOrders(Microstore $microstore): Builder
    {
        $storeItems = fn ($items) => $items->where('microstore_id', $microstore->id);

        $storeRefunds = DB::query()->fromSub($this->attribution->processedLineRefunds(), 'line_refunds')
            ->join('order_items', 'order_items.id', '=', 'line_refunds.order_item_id')
            ->whereColumn('order_items.order_id', 'orders.id')
            ->where('order_items.microstore_id', $microstore->id)
            ->selectRaw('SUM(line_refunds.amount)');

        return Order::query()
            ->select('orders.*')
            ->addSelect(['store_refunds' => $storeRefunds])
            ->whereHas('items', $storeItems)
            ->withSum(['items as store_subtotal' => $storeItems], 'line_total')
            ->withExists(['shipment as delivery_confirmed' => fn ($shipment) => $shipment->where('status', 'delivered')->whereNotNull('delivered_at')])
            ->where('status', '!=', 'cancelled')
            ->where('payment_status', '!=', 'refunded');
    }

    private function netStoreSales(Order $order): float
    {
        $subtotal = (float) $order->subtotal;
        $factor = $subtotal > 0 ? max(0, ($subtotal - (float) $order->discount_total) / $subtotal) : 0;

        return round(max(0, (float) $order->store_subtotal * $factor - (float) $order->store_refunds), 2);
    }

    private function isSettled(Order $order): bool
    {
        return in_array($order->payment_status, ['paid', 'partially_refunded'], true) && $order->status === 'delivered' && $order->delivery_confirmed;
    }

    private function ownedStoreOrFail(Request $request): Microstore
    {
        $user = $request->user('api');
        $type = $request->route('storeType') ?? $request->input('type', 'microstore');
        $storeType = in_array($type, ['microstore', 'celebrity'], true) ? $type : 'microstore';

        return Microstore::where('user_id', $user->id)
            ->where('type', $storeType)
            ->firstOrFail();
    }
}
