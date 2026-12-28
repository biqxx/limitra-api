<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ApiErrorCode;
use App\Http\Controllers\Api\BaseController;
use App\Models\Commission\CommissionCategoryRate;
use App\Models\Commission\CommissionChannelConfig;
use App\Models\Commission\CommissionVolumeTier;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Admin\AuditEventService;
use App\Services\Auth\PermissionResolver;
use App\Services\Catalog\CatalogCache;
use App\Services\Commission\CommissionResolutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CommissionRulesController extends BaseController
{
    public function __construct(
        private readonly CommissionResolutionService $commissions,
        private readonly PermissionResolver $permissions,
        private readonly AuditEventService $audit,
        private readonly CatalogCache $catalogCache,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->canRead($request->user())) {
            return $this->error('Forbidden. Insufficient permissions.', 403, code: ApiErrorCode::Forbidden);
        }

        return $this->success($this->buildAdminPayload(), 'Commission rules retrieved.');
    }

    public function updateChannel(Request $request, string $channel): JsonResponse
    {
        $actor = $request->user();
        if (! $this->canManage($actor)) {
            return $this->error('Forbidden. Insufficient permissions.', 403, code: ApiErrorCode::Forbidden);
        }

        if (! in_array($channel, CommissionChannelConfig::CHANNELS, true)) {
            return $this->error('Invalid commission channel.', 404);
        }

        $data = $request->validate([
            'global_rate_percent' => ['required', 'numeric', 'between:0,100'],
            'tier_application_mode' => ['required', Rule::in(CommissionChannelConfig::TIER_MODES)],
            'tier_rate_behavior' => ['required', Rule::in(CommissionChannelConfig::TIER_BEHAVIORS)],
            'is_active' => ['sometimes', 'boolean'],
            'category_rates' => ['sometimes', 'array', 'max:500'],
            'category_rates.*.category_id' => ['required', 'integer', 'distinct', 'exists:categories,id'],
            'category_rates.*.rate_percent' => ['present', 'nullable', 'numeric', 'between:0,100'],
            'volume_tiers' => ['sometimes', 'array', 'max:30'],
            'volume_tiers.*.name' => ['required', 'string', 'max:120'],
            'volume_tiers.*.min_monthly_sales_ngn' => ['required', 'numeric', 'gt:0', 'distinct'],
            'volume_tiers.*.rate_percent' => ['required', 'numeric', 'between:0,100'],
        ]);

        $actorId = $actor instanceof User ? $actor->id : null;
        $globalBps = (int) round(((float) $data['global_rate_percent']) * 100);
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;

        $savedConfig = null;
        DB::transaction(function () use ($channel, $data, $actorId, $globalBps, $isActive, &$savedConfig): void {
            $config = CommissionChannelConfig::query()->firstOrNew(['channel' => $channel]);
            $config->fill([
                'global_rate_basis_points' => $globalBps,
                'tier_application_mode' => $data['tier_application_mode'],
                'tier_rate_behavior' => $data['tier_rate_behavior'],
                'is_active' => $isActive,
                'updated_by' => $actorId,
            ])->save();
            $savedConfig = $config;

            if (array_key_exists('category_rates', $data)) {
                foreach ($data['category_rates'] as $item) {
                    $categoryId = (int) $item['category_id'];
                    $ratePercent = $item['rate_percent'];

                    if ($ratePercent === null || $ratePercent === '') {
                        CommissionCategoryRate::query()
                            ->where('channel', $channel)
                            ->where('category_id', $categoryId)
                            ->delete();

                        continue;
                    }

                    CommissionCategoryRate::query()->updateOrCreate(
                        ['channel' => $channel, 'category_id' => $categoryId],
                        [
                            'rate_basis_points' => (int) round(((float) $ratePercent) * 100),
                            'updated_by' => $actorId,
                        ],
                    );
                }
            }

            if (array_key_exists('volume_tiers', $data)) {
                $sorted = collect($data['volume_tiers'])
                    ->sortBy(static fn (array $t): float => (float) $t['min_monthly_sales_ngn'])
                    ->values();

                CommissionVolumeTier::query()->where('channel', $channel)->delete();

                foreach ($sorted as $index => $tier) {
                    CommissionVolumeTier::query()->create([
                        'channel' => $channel,
                        'name' => trim((string) $tier['name']),
                        'min_monthly_sales_ngn' => round((float) $tier['min_monthly_sales_ngn'], 2),
                        'rate_basis_points' => (int) round(((float) $tier['rate_percent']) * 100),
                        'sort_order' => $index,
                    ]);
                }
            }
        });

        $this->commissions->clearCache();
        $this->catalogCache->invalidateProducts();

        $this->audit->record(
            action: 'commission_rules.updated',
            actor: $actor instanceof User ? $actor : null,
            subject: $savedConfig,
            metadata: [
                'channel' => $channel,
                'global_rate_percent' => round($globalBps / 100, 2),
                'tier_application_mode' => $data['tier_application_mode'],
                'tier_rate_behavior' => $data['tier_rate_behavior'],
                'is_active' => $isActive,
                'category_rates_count' => isset($data['category_rates']) ? count($data['category_rates']) : null,
                'volume_tiers_count' => isset($data['volume_tiers']) ? count($data['volume_tiers']) : null,
            ],
            request: $request,
        );

        $payload = $this->buildAdminPayload();

        return $this->success($payload[$channel] ?? $payload, CommissionChannelConfig::labelForChannel($channel).' commission rules saved.');
    }

    public function preview(Request $request): JsonResponse
    {
        if (! $this->canRead($request->user())) {
            return $this->error('Forbidden. Insufficient permissions.', 403, code: ApiErrorCode::Forbidden);
        }

        $data = $request->validate([
            'channel' => ['required', Rule::in(CommissionChannelConfig::CHANNELS)],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'sale_amount' => ['required', 'numeric', 'gt:0'],
            'prior_monthly_sales_ngn' => ['nullable', 'numeric', 'min:0'],
        ]);

        $product = ! empty($data['product_id'])
            ? Product::query()->with('commissionOverrides')->find($data['product_id'])
            : null;

        $result = $this->commissions->calculateItemCommission(
            channel: $data['channel'],
            product: $product,
            saleAmount: (float) $data['sale_amount'],
            priorMonthlySalesNgn: (float) ($data['prior_monthly_sales_ngn'] ?? 0),
        );

        return $this->success($result, 'Commission preview calculated.');
    }

    public function publicRates(): JsonResponse
    {
        return $this->success($this->commissions->publicRatesSummary(), 'Public commission rates retrieved.');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function buildAdminPayload(): array
    {
        $context = $this->commissions->buildContext();
        $overridesByChannel = Product::query()
            ->join('product_commission_overrides', 'product_commission_overrides.product_id', '=', 'products.id')
            ->whereNull('products.deleted_at')
            ->select('product_commission_overrides.channel', DB::raw('COUNT(*) as count'))
            ->groupBy('product_commission_overrides.channel')
            ->pluck('count', 'channel');

        $out = [];
        foreach (CommissionChannelConfig::CHANNELS as $channel) {
            $ctx = $context[$channel];
            $categoryRates = [];
            foreach ($ctx['category_rates'] as $categoryId => $bps) {
                $categoryRates[] = [
                    'category_id' => (int) $categoryId,
                    'rate_basis_points' => (int) $bps,
                    'rate_percent' => round(((int) $bps) / 100, 2),
                ];
            }

            $out[$channel] = [
                'channel' => $channel,
                'label' => $ctx['label'],
                'is_active' => (bool) $ctx['is_active'],
                'global_rate_basis_points' => (int) $ctx['global_rate_basis_points'],
                'global_rate_percent' => (float) $ctx['global_rate_percent'],
                'tier_application_mode' => $ctx['tier_application_mode'],
                'tier_rate_behavior' => $ctx['tier_rate_behavior'],
                'category_rates' => $categoryRates,
                'volume_tiers' => $ctx['volume_tiers'],
                'product_overrides_count' => (int) ($overridesByChannel[$channel] ?? 0),
            ];
        }

        return $out;
    }

    private function canRead(mixed $user): bool
    {
        return $user instanceof User && (
            $this->permissions->allowsAll($user, ['commissions.read'])
            || $this->permissions->allowsAll($user, ['settings.read'])
        );
    }

    private function canManage(mixed $user): bool
    {
        return $user instanceof User && (
            $this->permissions->allowsAll($user, ['commissions.update'])
            || $this->permissions->allowsAll($user, ['settings.manage'])
        );
    }
}
