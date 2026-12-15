<?php

namespace App\Services\Sourcing;

use App\Jobs\Pricing\DispatchPricingRecalculationRunJob;
use App\Models\Product\Category;
use App\Models\Product\PricingRecalculationRun;
use App\Models\Product\ProductSource;
use App\Models\User;
use App\Services\Admin\AuditEventService;
use App\Services\Catalog\CatalogCache;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class PricingRecalculationDispatcher
{
    public function __construct(
        private readonly CatalogCache $catalogCache,
        private readonly AuditEventService $auditEvents,
    ) {}

    /**
     * @param  list<string>  $changedSettingKeys
     * @param  list<int>  $changedCategoryIds
     * @param  list<int>  $changedSubcategoryIds
     */
    public function enqueueForChanges(
        array $changedSettingKeys,
        array $changedCategoryIds = [],
        array $changedSubcategoryIds = [],
        ?User $actor = null,
        bool $autoApprove = true,
        bool $preserveDiscounts = true,
    ): ?PricingRecalculationRun {
        $normalizedKeys = array_values(array_unique(array_filter(array_map(
            static fn (mixed $key): string => trim((string) $key),
            $changedSettingKeys,
        ))));

        $includeAll = array_intersect($normalizedKeys, ProductPricingService::ALL_PRODUCTS_PRICE_RULES) !== [];
        $includeGlobalMarkup = ! $includeAll && in_array(ProductPricingService::GLOBAL_MARKUP_RULE, $normalizedKeys, true);
        $categoryIds = $includeAll ? [] : array_values(array_unique(array_filter(array_map('intval', $changedCategoryIds))));
        $subcategoryIds = $includeAll ? [] : array_values(array_unique(array_filter(array_map('intval', $changedSubcategoryIds))));

        $relevantKeys = array_values(array_filter(
            $normalizedKeys,
            static fn (string $key): bool => $key === ProductPricingService::GLOBAL_MARKUP_RULE
                || in_array($key, ProductPricingService::ALL_PRODUCTS_PRICE_RULES, true),
        ));

        if (! $includeAll && ! $includeGlobalMarkup && $categoryIds === [] && $subcategoryIds === []) {
            return null;
        }

        $payload = [
            'include_all' => $includeAll,
            'include_global_markup' => $includeGlobalMarkup,
            'category_ids' => $categoryIds,
            'subcategory_ids' => $subcategoryIds,
            'changed_setting_keys' => $relevantKeys,
        ];

        $batchIdsToCancel = [];

        /** @var PricingRecalculationRun $run */
        $run = DB::transaction(function () use (
            &$payload,
            &$batchIdsToCancel,
            $actor,
            $autoApprove,
            $preserveDiscounts,
        ): PricingRecalculationRun {
            $activeRuns = PricingRecalculationRun::query()
                ->whereIn('status', [
                    PricingRecalculationRun::STATUS_QUEUED,
                    PricingRecalculationRun::STATUS_PROCESSING,
                ])
                ->lockForUpdate()
                ->orderBy('id')
                ->get();

            $parentMap = $activeRuns->isNotEmpty()
                ? Category::query()->whereNotNull('parent_id')->pluck('parent_id', 'id')->all()
                : [];

            $toSupersede = [];

            foreach ($activeRuns as $existing) {
                $existingPayload = is_array($existing->scope_payload) ? $existing->scope_payload : [];

                if (
                    $existing->status === PricingRecalculationRun::STATUS_QUEUED
                    || $this->scopesOverlap($existingPayload, $payload, $parentMap)
                ) {
                    $payload = $this->mergeScopePayloads($payload, $existingPayload);
                    $toSupersede[] = $existing;
                }
            }

            $scope = $this->resolveScope($payload);

            $run = PricingRecalculationRun::query()->create([
                'scope' => $scope,
                'scope_payload' => $payload,
                'status' => PricingRecalculationRun::STATUS_QUEUED,
                'auto_approve' => $autoApprove,
                'preserve_discounts' => $preserveDiscounts,
                'triggered_by' => $actor?->id,
            ]);

            $supersededIds = [];
            $now = now();

            foreach ($toSupersede as $old) {
                $old->forceFill([
                    'status' => PricingRecalculationRun::STATUS_SUPERSEDED,
                    'superseded_by_id' => $run->id,
                    'completed_at' => $old->completed_at ?? $now,
                ])->save();

                $supersededIds[] = $old->id;
                if ($old->batch_id !== null && $old->batch_id !== '') {
                    $batchIdsToCancel[] = $old->batch_id;
                }
            }

            $this->auditEvents->record(
                action: 'pricing_recalculation.queued',
                actor: $actor,
                subject: $run,
                metadata: [
                    'scope' => $scope,
                    'scope_payload' => $payload,
                    'superseded_run_ids' => $supersededIds,
                ],
            );

            return $run;
        });

        foreach (array_values(array_unique($batchIdsToCancel)) as $batchId) {
            try {
                Bus::findBatch($batchId)?->cancel();
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $pending = DispatchPricingRecalculationRunJob::dispatch($run->id)->onQueue('pricing');
        $delaySeconds = (int) config('catalog.pricing_recalculation_delay_seconds', 5);
        if ($delaySeconds > 0 && config('queue.default') !== 'sync') {
            $pending->delay(now()->addSeconds($delaySeconds));
        }

        return $run->fresh() ?? $run;
    }

    /**
     * Resolve matching product_source IDs for the run scope while respecting precedence:
     * subcategory override -> category override -> global markup -> all-product rules.
     *
     * @param  array<string, mixed>  $scopePayload
     * @return list<int>
     */
    public function matchingSourceIds(array $scopePayload): array
    {
        $query = ProductSource::query()
            ->selectRaw('MAX(product_sources.id) as id')
            ->join('products', 'products.id', '=', 'product_sources.product_id')
            ->whereNull('products.deleted_at')
            ->whereNotNull('product_sources.supplier_price')
            ->where('product_sources.supplier_price', '>', 0)
            ->whereNotNull('product_sources.supplier_currency')
            ->where('product_sources.supplier_currency', '!=', '');

        $includeAll = (bool) ($scopePayload['include_all'] ?? false);

        if (! $includeAll) {
            $includeGlobal = (bool) ($scopePayload['include_global_markup'] ?? false);
            $categoryIds = array_values(array_unique(array_filter(array_map('intval', $scopePayload['category_ids'] ?? []))));
            $subcategoryIds = array_values(array_unique(array_filter(array_map('intval', $scopePayload['subcategory_ids'] ?? []))));

            if (! $includeGlobal && $categoryIds === [] && $subcategoryIds === []) {
                return [];
            }

            $query
                ->leftJoin('categories as cat', 'cat.id', '=', 'products.category_id')
                ->leftJoin('categories as sub', 'sub.id', '=', 'products.subcategory_id')
                ->where(function ($scope) use ($includeGlobal, $categoryIds, $subcategoryIds): void {
                    if ($includeGlobal) {
                        $scope->orWhere(function ($q): void {
                            $q->where(function ($c): void {
                                $c->whereNull('products.category_id')
                                    ->orWhereNull('cat.profit_markup_basis_points');
                            })->where(function ($s): void {
                                $s->whereNull('products.subcategory_id')
                                    ->orWhereNull('sub.profit_markup_basis_points');
                            });
                        });
                    }

                    if ($categoryIds !== []) {
                        $scope->orWhere(function ($q) use ($categoryIds): void {
                            $q->whereIn('products.category_id', $categoryIds)
                                ->where(function ($s): void {
                                    $s->whereNull('products.subcategory_id')
                                        ->orWhereNull('sub.profit_markup_basis_points');
                                });
                        });
                    }

                    if ($subcategoryIds !== []) {
                        $scope->orWhereIn('products.subcategory_id', $subcategoryIds);
                    }
                });
        }

        return $query
            ->groupBy('product_sources.product_id')
            ->orderByRaw('MAX(product_sources.id) ASC')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function finalizeRun(int $runId, Batch $batch): void
    {
        $run = PricingRecalculationRun::query()->with('triggeredBy')->find($runId);
        if (! $run) {
            return;
        }

        if (in_array($run->status, [
            PricingRecalculationRun::STATUS_SUPERSEDED,
            PricingRecalculationRun::STATUS_CANCELLED,
        ], true)) {
            if ($run->updated_sources > 0) {
                $this->catalogCache->invalidateProducts();
            }

            return;
        }

        $hasBatchFailures = $batch->hasFailures();
        $finalStatus = match (true) {
            ($run->failed_sources > 0 || $hasBatchFailures) && $run->updated_sources === 0 && $run->skipped_sources === 0 => PricingRecalculationRun::STATUS_FAILED,
            $run->failed_sources > 0 || $hasBatchFailures => PricingRecalculationRun::STATUS_COMPLETED_WITH_ERRORS,
            default => PricingRecalculationRun::STATUS_COMPLETED,
        };

        $run->forceFill([
            'status' => $finalStatus,
            'completed_at' => now(),
        ])->save();

        if ($run->updated_sources > 0) {
            $this->catalogCache->invalidateProducts();
        }

        $this->auditEvents->record(
            action: 'pricing_recalculation.completed',
            actor: $run->triggeredBy,
            subject: $run,
            metadata: $run->toApiArray(),
        );
    }

    public function latestVisibleRun(): ?PricingRecalculationRun
    {
        return PricingRecalculationRun::query()
            ->where('status', '!=', PricingRecalculationRun::STATUS_SUPERSEDED)
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  array<int|string, int|string>  $parentMap
     */
    private function scopesOverlap(array $a, array $b, array $parentMap): bool
    {
        if (($a['include_all'] ?? false) || ($b['include_all'] ?? false)) {
            return true;
        }

        $aGlobal = (bool) ($a['include_global_markup'] ?? false);
        $bGlobal = (bool) ($b['include_global_markup'] ?? false);
        if ($aGlobal && $bGlobal) {
            return true;
        }

        $aCats = array_map('intval', $a['category_ids'] ?? []);
        $bCats = array_map('intval', $b['category_ids'] ?? []);
        $aSubs = array_map('intval', $a['subcategory_ids'] ?? []);
        $bSubs = array_map('intval', $b['subcategory_ids'] ?? []);

        if (($aGlobal && ($bCats !== [] || $bSubs !== [])) || ($bGlobal && ($aCats !== [] || $aSubs !== []))) {
            return true;
        }

        if (array_intersect($aCats, $bCats) !== [] || array_intersect($aSubs, $bSubs) !== []) {
            return true;
        }

        foreach ($aSubs as $subId) {
            $parentId = isset($parentMap[$subId]) ? (int) $parentMap[$subId] : null;
            if ($parentId !== null && in_array($parentId, $bCats, true)) {
                return true;
            }
        }

        foreach ($bSubs as $subId) {
            $parentId = isset($parentMap[$subId]) ? (int) $parentMap[$subId] : null;
            if ($parentId !== null && in_array($parentId, $aCats, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $primary
     * @param  array<string, mixed>  $secondary
     * @return array<string, mixed>
     */
    private function mergeScopePayloads(array $primary, array $secondary): array
    {
        $includeAll = (bool) ($primary['include_all'] ?? false) || (bool) ($secondary['include_all'] ?? false);
        $includeGlobalMarkup = ! $includeAll
            && ((bool) ($primary['include_global_markup'] ?? false) || (bool) ($secondary['include_global_markup'] ?? false));

        return [
            'include_all' => $includeAll,
            'include_global_markup' => $includeGlobalMarkup,
            'category_ids' => $includeAll ? [] : array_values(array_unique(array_map('intval', array_merge(
                $primary['category_ids'] ?? [],
                $secondary['category_ids'] ?? [],
            )))),
            'subcategory_ids' => $includeAll ? [] : array_values(array_unique(array_map('intval', array_merge(
                $primary['subcategory_ids'] ?? [],
                $secondary['subcategory_ids'] ?? [],
            )))),
            'changed_setting_keys' => array_values(array_unique(array_merge(
                $primary['changed_setting_keys'] ?? [],
                $secondary['changed_setting_keys'] ?? [],
            ))),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveScope(array $payload): string
    {
        if ($payload['include_all'] ?? false) {
            return PricingRecalculationRun::SCOPE_ALL;
        }

        $includeGlobal = (bool) ($payload['include_global_markup'] ?? false);
        $categoryCount = count($payload['category_ids'] ?? []);
        $subcategoryCount = count($payload['subcategory_ids'] ?? []);

        if ($includeGlobal && $categoryCount === 0 && $subcategoryCount === 0) {
            return PricingRecalculationRun::SCOPE_GLOBAL_MARKUP;
        }

        if (! $includeGlobal && $categoryCount === 1 && $subcategoryCount === 0) {
            return PricingRecalculationRun::SCOPE_CATEGORY;
        }

        if (! $includeGlobal && $categoryCount === 0 && $subcategoryCount === 1) {
            return PricingRecalculationRun::SCOPE_SUBCATEGORY;
        }

        return PricingRecalculationRun::SCOPE_MIXED;
    }
}
