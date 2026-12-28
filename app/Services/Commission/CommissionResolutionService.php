<?php

namespace App\Services\Commission;

use App\Models\Affiliate\Affiliate;
use App\Models\Affiliate\AffiliateCommission;
use App\Models\Affiliate\AffiliateSale;
use App\Models\Commission\CommissionCategoryRate;
use App\Models\Commission\CommissionChannelConfig;
use App\Models\Commission\CommissionTierAdjustment;
use App\Models\Commission\CommissionVolumeTier;
use App\Models\Commission\ProductCommissionOverride;
use App\Models\Commission\StoreCommission;
use App\Models\Microstore\Microstore;
use App\Models\Order\Order;
use App\Models\Product\Product;
use App\Services\Affiliate\AffiliateLedgerService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CommissionResolutionService
{
    public const PUBLIC_RATES_CACHE_KEY = 'commissions:public_rates:v1';

    public const TIMEZONE = 'Africa/Lagos';

    public function __construct(
        private readonly AffiliateLedgerService $ledgerService,
    ) {}

    public function commissionMonthFor(?CarbonInterface $at = null): string
    {
        $carbon = $at ? Carbon::instance($at) : now();

        return $carbon->copy()->timezone(self::TIMEZONE)->format('Y-m');
    }

    public function clearCache(): void
    {
        Cache::forget(self::PUBLIC_RATES_CACHE_KEY);

        if (app()->bound('request')) {
            $request = app('request');
            if ($request instanceof Request) {
                $request->attributes->remove('_commission_rules_context');
            }
        }
    }

    /**
     * Memoize the commission rule tables on the active HTTP Request so listing
     * endpoints execute only 3 tiny queries per request without leaking state
     * across queue jobs or tests.
     *
     * @return array<string, array<string, mixed>>
     */
    public function requestContext(?Request $request = null): array
    {
        $req = $request ?? (app()->bound('request') ? app('request') : null);
        if ($req instanceof Request && $req->attributes->has('_commission_rules_context')) {
            return $req->attributes->get('_commission_rules_context');
        }

        $context = $this->buildContext();
        if ($req instanceof Request) {
            $req->attributes->set('_commission_rules_context', $context);
        }

        return $context;
    }

    /**
     * Load configs, category rates, and sorted volume tiers for all 3 channels.
     *
     * @return array<string, array<string, mixed>>
     */
    public function buildContext(): array
    {
        $configs = CommissionChannelConfig::query()->get()->keyBy('channel');
        $categoryRates = CommissionCategoryRate::query()->get()->groupBy('channel');
        $volumeTiers = CommissionVolumeTier::query()
            ->orderBy('min_monthly_sales_ngn')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('channel');

        $context = [];
        foreach (CommissionChannelConfig::CHANNELS as $channel) {
            /** @var CommissionChannelConfig|null $cfg */
            $cfg = $configs->get($channel);
            $defaultGlobal = CommissionChannelConfig::DEFAULT_GLOBAL_BPS[$channel] ?? 0;

            $catMap = [];
            foreach ($categoryRates->get($channel, collect()) as $row) {
                $catMap[(int) $row->category_id] = (int) $row->rate_basis_points;
            }

            $tiers = [];
            foreach ($volumeTiers->get($channel, collect()) as $tier) {
                $tiers[] = [
                    'id' => (int) $tier->id,
                    'name' => (string) $tier->name,
                    'min_monthly_sales_ngn' => (float) $tier->min_monthly_sales_ngn,
                    'rate_basis_points' => (int) $tier->rate_basis_points,
                    'rate_percent' => round(((int) $tier->rate_basis_points) / 100, 2),
                    'sort_order' => (int) $tier->sort_order,
                ];
            }

            $context[$channel] = [
                'channel' => $channel,
                'label' => CommissionChannelConfig::labelForChannel($channel),
                'global_rate_basis_points' => $cfg ? (int) $cfg->global_rate_basis_points : $defaultGlobal,
                'global_rate_percent' => round(($cfg ? (int) $cfg->global_rate_basis_points : $defaultGlobal) / 100, 2),
                'tier_application_mode' => $cfg?->tier_application_mode ?: CommissionChannelConfig::TIER_MODE_MARGINAL,
                'tier_rate_behavior' => $cfg?->tier_rate_behavior ?: CommissionChannelConfig::TIER_BEHAVIOR_ADDITIVE,
                'is_active' => $cfg ? (bool) $cfg->is_active : true,
                'category_rates' => $catMap,
                'volume_tiers' => $tiers,
            ];
        }

        return $context;
    }

    /**
     * Resolve base rate using precedence: product override > subcategory > category > global.
     *
     * @return array{rate_basis_points: int, rate_percent: float, source: string, apply_volume_tiers: bool, is_active: bool, override_rate_basis_points: ?int, inherited_rate_basis_points: int, inherited_source: string}
     */
    public function resolveBaseRate(string $channel, ?Product $product, ?array $context = null): array
    {
        $ctx = ($context ?? $this->buildContext())[$channel] ?? null;
        if (! $ctx) {
            return [
                'rate_basis_points' => 0,
                'rate_percent' => 0.0,
                'source' => 'disabled',
                'apply_volume_tiers' => false,
                'is_active' => false,
                'override_rate_basis_points' => null,
                'inherited_rate_basis_points' => 0,
                'inherited_source' => 'disabled',
            ];
        }

        $isActive = (bool) $ctx['is_active'];
        $catRates = $ctx['category_rates'] ?? [];

        $inheritedBps = (int) $ctx['global_rate_basis_points'];
        $inheritedSource = 'global';

        if ($product) {
            if ($product->category_id && array_key_exists((int) $product->category_id, $catRates)) {
                $inheritedBps = (int) $catRates[(int) $product->category_id];
                $inheritedSource = 'category';
            }
            if ($product->subcategory_id && array_key_exists((int) $product->subcategory_id, $catRates)) {
                $inheritedBps = (int) $catRates[(int) $product->subcategory_id];
                $inheritedSource = 'subcategory';
            }
        }

        if (! $isActive) {
            return [
                'rate_basis_points' => 0,
                'rate_percent' => 0.0,
                'source' => 'disabled',
                'apply_volume_tiers' => false,
                'is_active' => false,
                'override_rate_basis_points' => null,
                'inherited_rate_basis_points' => 0,
                'inherited_source' => 'disabled',
            ];
        }

        $override = $product ? $this->findProductOverride($product, $channel) : null;
        if ($override !== null) {
            $overrideBps = (int) $override->rate_basis_points;

            return [
                'rate_basis_points' => $overrideBps,
                'rate_percent' => round($overrideBps / 100, 2),
                'source' => 'product',
                'apply_volume_tiers' => (bool) $override->apply_volume_tiers,
                'is_active' => true,
                'override_rate_basis_points' => $overrideBps,
                'inherited_rate_basis_points' => $inheritedBps,
                'inherited_source' => $inheritedSource,
            ];
        }

        return [
            'rate_basis_points' => $inheritedBps,
            'rate_percent' => round($inheritedBps / 100, 2),
            'source' => $inheritedSource,
            'apply_volume_tiers' => true,
            'is_active' => true,
            'override_rate_basis_points' => null,
            'inherited_rate_basis_points' => $inheritedBps,
            'inherited_source' => $inheritedSource,
        ];
    }

    /**
     * Resolve inherited category/subcategory/global rate ignoring any product override.
     *
     * @return array{rate_basis_points: int, rate_percent: float, source: string}
     */
    public function resolveInheritedRate(string $channel, ?int $categoryId, ?int $subcategoryId, ?array $context = null): array
    {
        $ctx = ($context ?? $this->buildContext())[$channel] ?? null;
        if (! $ctx || ! $ctx['is_active']) {
            return [
                'rate_basis_points' => 0,
                'rate_percent' => 0.0,
                'source' => 'disabled',
            ];
        }

        $catRates = $ctx['category_rates'] ?? [];
        $bps = (int) $ctx['global_rate_basis_points'];
        $source = 'global';

        if ($categoryId && array_key_exists($categoryId, $catRates)) {
            $bps = (int) $catRates[$categoryId];
            $source = 'category';
        }
        if ($subcategoryId && array_key_exists($subcategoryId, $catRates)) {
            $bps = (int) $catRates[$subcategoryId];
            $source = 'subcategory';
        }

        return [
            'rate_basis_points' => $bps,
            'rate_percent' => round($bps / 100, 2),
            'source' => $source,
        ];
    }

    /**
     * Determine current and next monthly sales volume tier for a given month-to-date total.
     *
     * @return array<string, mixed>
     */
    public function resolveTierProgress(string $channel, float $monthlySalesNgn, ?array $context = null): array
    {
        $ctx = ($context ?? $this->buildContext())[$channel] ?? null;
        $tiers = $ctx['volume_tiers'] ?? [];
        $baseBps = (int) ($ctx['global_rate_basis_points'] ?? 0);
        $behavior = (string) ($ctx['tier_rate_behavior'] ?? CommissionChannelConfig::TIER_BEHAVIOR_ADDITIVE);
        $mode = (string) ($ctx['tier_application_mode'] ?? CommissionChannelConfig::TIER_MODE_MARGINAL);

        $sales = max(0.0, round($monthlySalesNgn, 2));
        $currentTier = null;
        $nextTier = null;

        foreach ($tiers as $tier) {
            if ($sales >= (float) $tier['min_monthly_sales_ngn']) {
                $currentTier = $tier;
            } elseif ($nextTier === null) {
                $nextTier = $tier;
            }
        }

        $currentEffectiveBps = $this->effectiveBpsForTier($baseBps, $currentTier, $behavior);
        $nextEffectiveBps = $nextTier ? $this->effectiveBpsForTier($baseBps, $nextTier, $behavior) : null;
        $remaining = $nextTier ? max(0.0, round((float) $nextTier['min_monthly_sales_ngn'] - $sales, 2)) : 0.0;
        $progressPct = 100.0;

        if ($nextTier) {
            $floor = $currentTier ? (float) $currentTier['min_monthly_sales_ngn'] : 0.0;
            $span = max(1.0, (float) $nextTier['min_monthly_sales_ngn'] - $floor);
            $progressPct = round(min(100.0, max(0.0, (($sales - $floor) / $span) * 100)), 1);
        }

        return [
            'commission_month' => $this->commissionMonthFor(),
            'tier_application_mode' => $mode,
            'tier_rate_behavior' => $behavior,
            'monthly_sales_ngn' => $sales,
            'base_rate_percent' => round($baseBps / 100, 2),
            'current_tier' => $currentTier,
            'current_effective_rate_percent' => round($currentEffectiveBps / 100, 2),
            'next_tier' => $nextTier,
            'next_effective_rate_percent' => $nextEffectiveBps !== null ? round($nextEffectiveBps / 100, 2) : null,
            'amount_to_next_tier_ngn' => $remaining,
            'progress_percent' => $progressPct,
            'tiers' => $tiers,
        ];
    }

    /**
     * Calculate exact commission for one item given prior month-to-date sales.
     *
     * @return array<string, mixed>
     */
    public function calculateItemCommission(
        string $channel,
        ?Product $product,
        float $saleAmount,
        float $priorMonthlySalesNgn,
        ?array $context = null
    ): array {
        $ctxAll = $context ?? $this->buildContext();
        $ctx = $ctxAll[$channel] ?? null;
        $saleAmount = round(max(0.0, $saleAmount), 2);
        $prior = round(max(0.0, $priorMonthlySalesNgn), 2);

        $base = $this->resolveBaseRate($channel, $product, $ctxAll);
        $baseBps = $base['rate_basis_points'];

        if (! $base['is_active'] || $saleAmount <= 0.0) {
            return [
                'channel' => $channel,
                'sale_amount' => $saleAmount,
                'base_rate_basis_points' => $baseBps,
                'base_rate_percent' => round($baseBps / 100, 2),
                'tier_bonus_basis_points' => 0,
                'effective_rate_basis_points' => $baseBps,
                'effective_rate_percent' => round($baseBps / 100, 2),
                'rate_source' => $base['source'],
                'apply_volume_tiers' => $base['apply_volume_tiers'],
                'tier_application_mode' => (string) ($ctx['tier_application_mode'] ?? CommissionChannelConfig::TIER_MODE_MARGINAL),
                'tier_rate_behavior' => (string) ($ctx['tier_rate_behavior'] ?? CommissionChannelConfig::TIER_BEHAVIOR_ADDITIVE),
                'commission_amount' => 0.0,
                'tier_reached' => null,
                'breakdown' => [],
            ];
        }

        $tiers = $ctx['volume_tiers'] ?? [];
        $mode = (string) ($ctx['tier_application_mode'] ?? CommissionChannelConfig::TIER_MODE_MARGINAL);
        $behavior = (string) ($ctx['tier_rate_behavior'] ?? CommissionChannelConfig::TIER_BEHAVIOR_ADDITIVE);

        if (! $base['apply_volume_tiers'] || $tiers === []) {
            $amount = round($saleAmount * $baseBps / 10000, 2);

            return [
                'channel' => $channel,
                'sale_amount' => $saleAmount,
                'base_rate_basis_points' => $baseBps,
                'base_rate_percent' => round($baseBps / 100, 2),
                'tier_bonus_basis_points' => 0,
                'effective_rate_basis_points' => $baseBps,
                'effective_rate_percent' => round($baseBps / 100, 2),
                'rate_source' => $base['source'],
                'apply_volume_tiers' => $base['apply_volume_tiers'],
                'tier_application_mode' => $mode,
                'tier_rate_behavior' => $behavior,
                'commission_amount' => $amount,
                'tier_reached' => null,
                'breakdown' => [
                    [
                        'tier_name' => 'Base',
                        'amount' => $saleAmount,
                        'rate_basis_points' => $baseBps,
                        'rate_percent' => round($baseBps / 100, 2),
                        'commission' => $amount,
                    ],
                ],
            ];
        }

        $endSales = round($prior + $saleAmount, 2);
        $tierReached = null;
        foreach ($tiers as $tier) {
            if ($endSales >= (float) $tier['min_monthly_sales_ngn']) {
                $tierReached = $tier;
            }
        }

        if ($mode === CommissionChannelConfig::TIER_MODE_RETROACTIVE) {
            $effectiveBps = $this->effectiveBpsForTier($baseBps, $tierReached, $behavior);
            $commissionAmount = round($saleAmount * $effectiveBps / 10000, 2);

            return [
                'channel' => $channel,
                'sale_amount' => $saleAmount,
                'base_rate_basis_points' => $baseBps,
                'base_rate_percent' => round($baseBps / 100, 2),
                'tier_bonus_basis_points' => $effectiveBps - $baseBps,
                'effective_rate_basis_points' => $effectiveBps,
                'effective_rate_percent' => round($effectiveBps / 100, 2),
                'rate_source' => $base['source'],
                'apply_volume_tiers' => true,
                'tier_application_mode' => $mode,
                'tier_rate_behavior' => $behavior,
                'commission_amount' => $commissionAmount,
                'tier_reached' => $tierReached,
                'breakdown' => [
                    [
                        'tier_name' => $tierReached['name'] ?? 'Base',
                        'amount' => $saleAmount,
                        'rate_basis_points' => $effectiveBps,
                        'rate_percent' => round($effectiveBps / 100, 2),
                        'commission' => $commissionAmount,
                    ],
                ],
            ];
        }

        // Marginal (progressive) bracket splitting across tier cutoffs.
        $brackets = [];
        $count = count($tiers);
        $cursor = $prior;
        $totalCommission = 0.0;

        $activeTier = null;
        foreach ($tiers as $tier) {
            if ($cursor >= (float) $tier['min_monthly_sales_ngn']) {
                $activeTier = $tier;
            }
        }

        for ($i = 0; $i < $count && $cursor < $endSales; $i++) {
            $threshold = (float) $tiers[$i]['min_monthly_sales_ngn'];
            if ($threshold <= $cursor) {
                $activeTier = $tiers[$i];

                continue;
            }

            $segmentEnd = min($endSales, $threshold);
            $segmentAmount = round($segmentEnd - $cursor, 2);
            if ($segmentAmount > 0.0) {
                $segBps = $this->effectiveBpsForTier($baseBps, $activeTier, $behavior);
                $segCommission = round($segmentAmount * $segBps / 10000, 2);
                $totalCommission += $segCommission;
                $brackets[] = [
                    'tier_name' => $activeTier['name'] ?? 'Base',
                    'amount' => $segmentAmount,
                    'rate_basis_points' => $segBps,
                    'rate_percent' => round($segBps / 100, 2),
                    'commission' => $segCommission,
                ];
                $cursor = $segmentEnd;
            }

            if ($cursor >= $threshold) {
                $activeTier = $tiers[$i];
            }
        }

        if ($cursor < $endSales) {
            $segmentAmount = round($endSales - $cursor, 2);
            $segBps = $this->effectiveBpsForTier($baseBps, $activeTier, $behavior);
            $segCommission = round($segmentAmount * $segBps / 10000, 2);
            $totalCommission += $segCommission;
            $brackets[] = [
                'tier_name' => $activeTier['name'] ?? 'Base',
                'amount' => $segmentAmount,
                'rate_basis_points' => $segBps,
                'rate_percent' => round($segBps / 100, 2),
                'commission' => $segCommission,
            ];
        }

        $totalCommission = round($totalCommission, 2);
        $effectiveBps = (int) round(($totalCommission / $saleAmount) * 10000);

        return [
            'channel' => $channel,
            'sale_amount' => $saleAmount,
            'base_rate_basis_points' => $baseBps,
            'base_rate_percent' => round($baseBps / 100, 2),
            'tier_bonus_basis_points' => $effectiveBps - $baseBps,
            'effective_rate_basis_points' => $effectiveBps,
            'effective_rate_percent' => round($effectiveBps / 100, 2),
            'rate_source' => $base['source'],
            'apply_volume_tiers' => true,
            'tier_application_mode' => $mode,
            'tier_rate_behavior' => $behavior,
            'commission_amount' => $totalCommission,
            'tier_reached' => $tierReached,
            'breakdown' => $brackets,
        ];
    }

    /**
     * Reconcile retroactive monthly volume tier adjustments (upgrades on threshold
     * crossing or clawbacks after refunds) idempotently.
     */
    public function reconcileRetroactiveMonthAdjustment(
        string $channel,
        ?Affiliate $affiliate,
        ?Microstore $microstore,
        string $commissionMonth,
        ?Order $triggerOrder = null,
    ): ?CommissionTierAdjustment {
        $ctx = $this->buildContext()[$channel] ?? null;
        if (
            ! $ctx
            || ! $ctx['is_active']
            || $ctx['tier_application_mode'] !== CommissionChannelConfig::TIER_MODE_RETROACTIVE
            || ($ctx['volume_tiers'] ?? []) === []
        ) {
            return null;
        }

        $tiers = $ctx['volume_tiers'];
        $behavior = (string) $ctx['tier_rate_behavior'];

        return DB::transaction(function () use ($channel, $affiliate, $microstore, $commissionMonth, $triggerOrder, $tiers, $behavior): ?CommissionTierAdjustment {
            if ($channel === CommissionChannelConfig::CHANNEL_AFFILIATE && $affiliate) {
                return $this->reconcileAffiliateMonth($affiliate, $commissionMonth, $triggerOrder, $tiers, $behavior);
            }

            if ($microstore) {
                return $this->reconcileStoreMonth($channel, $microstore, $commissionMonth, $triggerOrder, $tiers, $behavior);
            }

            return null;
        });
    }

    /**
     * Month-to-date qualifying sales volume for an affiliate.
     */
    public function monthlySalesForAffiliate(Affiliate $affiliate, string $commissionMonth): float
    {
        return round((float) AffiliateSale::query()
            ->join('affiliate_commissions', 'affiliate_commissions.affiliate_sale_id', '=', 'affiliate_sales.id')
            ->where('affiliate_sales.affiliate_id', $affiliate->id)
            ->where('affiliate_commissions.commission_month', $commissionMonth)
            ->where('affiliate_commissions.payment_status', '!=', 'rejected')
            ->sum('affiliate_sales.sale_amount'), 2);
    }

    /**
     * Month-to-date qualifying sales volume for a microstore / celebrity store.
     */
    public function monthlySalesForStore(Microstore $microstore, string $commissionMonth): float
    {
        return round((float) StoreCommission::query()
            ->where('microstore_id', $microstore->id)
            ->where('commission_month', $commissionMonth)
            ->where('status', '!=', 'reversed')
            ->sum('sale_amount'), 2);
    }

    /**
     * Maximum publicly achievable rate % for a product in a channel (includes highest volume tier when applicable).
     */
    public function maxPublicRatePercent(string $channel, ?Product $product, ?array $context = null): float
    {
        $ctxAll = $context ?? $this->buildContext();
        $ctx = $ctxAll[$channel] ?? null;
        $base = $this->resolveBaseRate($channel, $product, $ctxAll);

        if (! $base['is_active']) {
            return 0.0;
        }

        if (! $base['apply_volume_tiers'] || empty($ctx['volume_tiers'])) {
            return $base['rate_percent'];
        }

        $behavior = (string) ($ctx['tier_rate_behavior'] ?? CommissionChannelConfig::TIER_BEHAVIOR_ADDITIVE);
        $maxBps = $base['rate_basis_points'];
        foreach ($ctx['volume_tiers'] as $tier) {
            $maxBps = max($maxBps, $this->effectiveBpsForTier($base['rate_basis_points'], $tier, $behavior));
        }

        return round($maxBps / 100, 2);
    }

    /**
     * Build cached public rates summary for creator landing pages.
     *
     * @return array<string, mixed>
     */
    public function publicRatesSummary(): array
    {
        return Cache::remember(self::PUBLIC_RATES_CACHE_KEY, 300, function (): array {
            $context = $this->buildContext();
            $categoryRatesRows = CommissionCategoryRate::query()
                ->with('category:id,name,slug,parent_id')
                ->get()
                ->groupBy('channel');

            $payload = [];
            foreach (CommissionChannelConfig::CHANNELS as $channel) {
                $ctx = $context[$channel];
                $catRates = [];
                foreach ($categoryRatesRows->get($channel, collect()) as $row) {
                    if (! $row->category) {
                        continue;
                    }
                    $catRates[] = [
                        'category_id' => (int) $row->category_id,
                        'category_name' => $row->category->name,
                        'category_slug' => $row->category->slug,
                        'is_subcategory' => $row->category->parent_id !== null,
                        'rate_percent' => round(((int) $row->rate_basis_points) / 100, 2),
                    ];
                }

                usort($catRates, static fn (array $a, array $b): int => strcmp($a['category_name'], $b['category_name']));

                $payload[$channel] = [
                    'channel' => $channel,
                    'label' => $ctx['label'],
                    'is_active' => (bool) $ctx['is_active'],
                    'global_rate_percent' => $ctx['global_rate_percent'],
                    'tier_application_mode' => $ctx['tier_application_mode'],
                    'tier_rate_behavior' => $ctx['tier_rate_behavior'],
                    'volume_tiers' => $ctx['volume_tiers'],
                    'category_rates' => $catRates,
                ];
            }

            return $payload;
        });
    }

    /**
     * Build admin commission_overrides payload for a single product across all 3 channels.
     *
     * @return array<string, array<string, mixed>>
     */
    public function productAdminPayload(Product $product, ?array $context = null): array
    {
        $ctxAll = $context ?? $this->buildContext();
        $price = (float) $product->effectivePrice();
        $payload = [];

        foreach (CommissionChannelConfig::CHANNELS as $channel) {
            $base = $this->resolveBaseRate($channel, $product, $ctxAll);
            $payload[$channel] = [
                'override_rate_percent' => $base['override_rate_basis_points'] !== null
                    ? round($base['override_rate_basis_points'] / 100, 2)
                    : null,
                'apply_volume_tiers' => $base['override_rate_basis_points'] !== null
                    ? $base['apply_volume_tiers']
                    : false,
                'inherited_rate_percent' => round($base['inherited_rate_basis_points'] / 100, 2),
                'inherited_source' => $base['inherited_source'],
                'effective_rate_percent' => $base['rate_percent'],
                'rate_source' => $base['source'],
                'max_rate_percent' => $this->maxPublicRatePercent($channel, $product, $ctxAll),
                'estimated_commission_ngn' => $price > 0 ? round($price * $base['rate_percent'] / 100, 2) : 0.0,
                'is_active' => $base['is_active'],
            ];
        }

        return $payload;
    }

    /**
     * Sync product commission overrides from validated request array.
     *
     * @param  array<string, array<string, mixed>|null>  $overrides
     */
    public function syncProductOverrides(Product $product, array $overrides, ?int $actorId = null): void
    {
        foreach (CommissionChannelConfig::CHANNELS as $channel) {
            if (! array_key_exists($channel, $overrides)) {
                continue;
            }

            $entry = $overrides[$channel];
            $ratePercent = is_array($entry) ? ($entry['rate_percent'] ?? null) : null;

            if ($ratePercent === null || $ratePercent === '') {
                ProductCommissionOverride::query()
                    ->where('product_id', $product->id)
                    ->where('channel', $channel)
                    ->delete();

                continue;
            }

            $bps = (int) round(((float) $ratePercent) * 100);
            $applyTiers = is_array($entry) ? (bool) ($entry['apply_volume_tiers'] ?? false) : false;

            ProductCommissionOverride::query()->updateOrCreate(
                ['product_id' => $product->id, 'channel' => $channel],
                [
                    'rate_basis_points' => max(0, min(10000, $bps)),
                    'apply_volume_tiers' => $applyTiers,
                    'updated_by' => $actorId,
                ],
            );
        }
    }

    private function effectiveBpsForTier(int $baseBps, ?array $tier, string $behavior): int
    {
        if ($tier === null) {
            return $baseBps;
        }

        $tierBps = (int) $tier['rate_basis_points'];

        return $behavior === CommissionChannelConfig::TIER_BEHAVIOR_OVERRIDE
            ? $tierBps
            : max(0, min(10000, $baseBps + $tierBps));
    }

    private function findProductOverride(Product $product, string $channel): ?ProductCommissionOverride
    {
        if ($product->relationLoaded('commissionOverrides')) {
            return $product->commissionOverrides->firstWhere('channel', $channel);
        }

        return ProductCommissionOverride::query()
            ->where('product_id', $product->id)
            ->where('channel', $channel)
            ->first();
    }

    /**
     * @param  array<int, array<string, mixed>>  $tiers
     */
    private function reconcileAffiliateMonth(
        Affiliate $affiliate,
        string $commissionMonth,
        ?Order $triggerOrder,
        array $tiers,
        string $behavior,
    ): ?CommissionTierAdjustment {
        /** @var Affiliate $lockedAffiliate */
        $lockedAffiliate = Affiliate::query()->whereKey($affiliate->id)->lockForUpdate()->firstOrFail();

        $rows = AffiliateCommission::query()
            ->with('sale:id,product_id,sale_amount')
            ->where('affiliate_id', $lockedAffiliate->id)
            ->where('commission_month', $commissionMonth)
            ->where('payment_status', '!=', 'rejected')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $totalMonthlySales = round((float) $rows->sum(fn (AffiliateCommission $c): float => (float) ($c->sale?->sale_amount ?? 0)), 2);
        $targetTier = $this->highestReachedTier($tiers, $totalMonthlySales);

        $productIds = $rows->pluck('sale.product_id')->filter()->unique()->all();
        $productOverrides = ProductCommissionOverride::query()
            ->where('channel', CommissionChannelConfig::CHANNEL_AFFILIATE)
            ->whereIn('product_id', $productIds)
            ->get()
            ->keyBy('product_id');

        $targetTotal = 0.0;
        $baseTotal = 0.0;
        $eligibleBaseBps = 0;

        foreach ($rows as $row) {
            $saleAmount = (float) ($row->sale?->sale_amount ?? 0);
            $productId = (int) ($row->sale?->product_id ?? 0);
            $isProductOverride = $row->rate_source === 'product';
            $applyTiers = ! $isProductOverride || (bool) ($productOverrides->get($productId)?->apply_volume_tiers ?? false);

            $baseTotal += (float) $row->commission_amount;

            if (! $applyTiers) {
                $targetTotal += (float) $row->commission_amount;

                continue;
            }

            $baseBps = $row->base_rate_basis_points !== null
                ? (int) $row->base_rate_basis_points
                : (int) round(((float) $row->commission_percent) * 100);
            $eligibleBaseBps = $baseBps;
            $targetBps = $this->effectiveBpsForTier($baseBps, $targetTier, $behavior);
            $targetTotal += round($saleAmount * $targetBps / 10000, 2);
        }

        $existingAdj = (float) CommissionTierAdjustment::query()
            ->where('channel', CommissionChannelConfig::CHANNEL_AFFILIATE)
            ->where('affiliate_id', $lockedAffiliate->id)
            ->where('commission_month', $commissionMonth)
            ->where('status', 'applied')
            ->sum('adjustment_amount');

        $delta = round($targetTotal - ($baseTotal + $existingAdj), 2);
        if (abs($delta) < 0.01) {
            return null;
        }

        $targetCents = (int) round($targetTotal * 100);
        $orderKey = $triggerOrder ? 'ord-'.$triggerOrder->id : 'reconcile';
        $idempotencyKey = "affiliate:aff-{$lockedAffiliate->id}:{$commissionMonth}:{$orderKey}:target-{$targetCents}";

        $existing = CommissionTierAdjustment::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        $targetBpsSample = $this->effectiveBpsForTier($eligibleBaseBps, $targetTier, $behavior);

        $adjustment = CommissionTierAdjustment::query()->create([
            'channel' => CommissionChannelConfig::CHANNEL_AFFILIATE,
            'affiliate_id' => $lockedAffiliate->id,
            'microstore_id' => null,
            'order_id' => $triggerOrder?->id,
            'commission_month' => $commissionMonth,
            'tier_name' => $targetTier['name'] ?? 'Base',
            'threshold_ngn' => (float) ($targetTier['min_monthly_sales_ngn'] ?? 0),
            'prior_sales_ngn' => $totalMonthlySales,
            'delta_basis_points' => $delta >= 0
                ? ($targetBpsSample - $eligibleBaseBps)
                : -abs($targetBpsSample - $eligibleBaseBps),
            'adjustment_amount' => $delta,
            'status' => 'applied',
            'idempotency_key' => $idempotencyKey,
            'metadata' => [
                'target_total' => round($targetTotal, 2),
                'base_total' => round($baseTotal, 2),
                'previous_adjustments' => round($existingAdj, 2),
                'reason' => $delta > 0 ? 'retroactive_tier_upgrade' : 'retroactive_tier_clawback',
            ],
        ]);

        $tierLabel = $targetTier['name'] ?? 'Base';
        $description = $delta > 0
            ? "Retroactive {$tierLabel} volume tier bonus for {$commissionMonth}"
            : "Retroactive volume tier adjustment for {$commissionMonth}";

        $this->ledgerService->recordAdjustment(
            affiliate: $lockedAffiliate,
            deltaAmount: $delta,
            referenceType: CommissionTierAdjustment::class,
            referenceId: $adjustment->id,
            description: $description,
            idempotencyKey: "tier-adj-{$adjustment->idempotency_key}",
            metadata: [
                'commission_month' => $commissionMonth,
                'tier_name' => $tierLabel,
                'order_id' => $triggerOrder?->id,
            ],
        );

        return $adjustment;
    }

    /**
     * @param  array<int, array<string, mixed>>  $tiers
     */
    private function reconcileStoreMonth(
        string $channel,
        Microstore $microstore,
        string $commissionMonth,
        ?Order $triggerOrder,
        array $tiers,
        string $behavior,
    ): ?CommissionTierAdjustment {
        /** @var Microstore $lockedStore */
        $lockedStore = Microstore::query()->whereKey($microstore->id)->lockForUpdate()->firstOrFail();

        $rows = StoreCommission::query()
            ->where('microstore_id', $lockedStore->id)
            ->where('commission_month', $commissionMonth)
            ->where('status', '!=', 'reversed')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $totalMonthlySales = round((float) $rows->sum('sale_amount'), 2);
        $targetTier = $this->highestReachedTier($tiers, $totalMonthlySales);

        $targetTotal = 0.0;
        $baseTotal = 0.0;
        $eligibleBaseBps = 0;

        foreach ($rows as $row) {
            $saleAmount = (float) $row->sale_amount;
            $baseTotal += (float) $row->commission_amount;
            $applyTiers = $row->rate_source !== 'product' || (bool) data_get($row->metadata, 'apply_volume_tiers', false);

            if (! $applyTiers) {
                $targetTotal += (float) $row->commission_amount;

                continue;
            }

            $baseBps = (int) $row->base_rate_basis_points;
            $eligibleBaseBps = $baseBps;
            $targetBps = $this->effectiveBpsForTier($baseBps, $targetTier, $behavior);
            $targetTotal += round($saleAmount * $targetBps / 10000, 2);
        }

        $existingAdj = (float) CommissionTierAdjustment::query()
            ->where('channel', $channel)
            ->where('microstore_id', $lockedStore->id)
            ->where('commission_month', $commissionMonth)
            ->where('status', 'applied')
            ->sum('adjustment_amount');

        $delta = round($targetTotal - ($baseTotal + $existingAdj), 2);
        if (abs($delta) < 0.01) {
            return null;
        }

        $targetCents = (int) round($targetTotal * 100);
        $orderKey = $triggerOrder ? 'ord-'.$triggerOrder->id : 'reconcile';
        $idempotencyKey = "{$channel}:store-{$lockedStore->id}:{$commissionMonth}:{$orderKey}:target-{$targetCents}";

        $existing = CommissionTierAdjustment::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        $targetBpsSample = $this->effectiveBpsForTier($eligibleBaseBps, $targetTier, $behavior);

        return CommissionTierAdjustment::query()->create([
            'channel' => $channel,
            'affiliate_id' => null,
            'microstore_id' => $lockedStore->id,
            'order_id' => $triggerOrder?->id,
            'commission_month' => $commissionMonth,
            'tier_name' => $targetTier['name'] ?? 'Base',
            'threshold_ngn' => (float) ($targetTier['min_monthly_sales_ngn'] ?? 0),
            'prior_sales_ngn' => $totalMonthlySales,
            'delta_basis_points' => $delta >= 0
                ? ($targetBpsSample - $eligibleBaseBps)
                : -abs($targetBpsSample - $eligibleBaseBps),
            'adjustment_amount' => $delta,
            'status' => 'applied',
            'idempotency_key' => $idempotencyKey,
            'metadata' => [
                'target_total' => round($targetTotal, 2),
                'base_total' => round($baseTotal, 2),
                'previous_adjustments' => round($existingAdj, 2),
                'reason' => $delta > 0 ? 'retroactive_tier_upgrade' : 'retroactive_tier_clawback',
            ],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $tiers
     * @return array<string, mixed>|null
     */
    private function highestReachedTier(array $tiers, float $monthlySalesNgn): ?array
    {
        $reached = null;
        foreach ($tiers as $tier) {
            if ($monthlySalesNgn >= (float) $tier['min_monthly_sales_ngn']) {
                $reached = $tier;
            }
        }

        return $reached;
    }
}
