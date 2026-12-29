<?php

namespace App\Services\Sourcing;

use App\Jobs\ProcessProductRecategorizationBatchJob;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductCategoryRun;
use App\Models\Product\ProductCategorySuggestion;
use App\Models\User;
use App\Services\Admin\AuditEventService;
use App\Services\Catalog\CatalogCache;
use DomainException;
use Illuminate\Bus\Batch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class ProductRecategorizationService
{
    public const DEFAULT_BATCH_SIZE = 25;

    public const CASCADE_MIN_CONFIDENCE = 0.65;

    public const CASCADE_MAX_CONFIDENCE = 0.90;

    public const TAXONOMY_DISAMBIGUATION_RULES = <<<'RULES'
Category disambiguation rules (follow strictly):
- Fragrance vs Beauty & Personal Care: Perfumes, colognes, EDP/EDT, body mists, oud, attar, and fragrance gift sets belong in "Fragrance". Skincare, hair care, wigs/extensions, makeup, soaps, body lotions, deodorants, oral care, and grooming tools belong in "Beauty & Personal Care".
- Phones & Tablets vs Computers & Accessories vs Electronics & Gadgets: Smartphones, tablets, phone cases, screen protectors, phone holders, and phone chargers/cables belong in "Phones & Tablets". Laptops, desktops, monitors, keyboards, mice, USB hubs/docks, SSDs/external storage, printers, routers, and laptop bags belong in "Computers & Accessories". Headphones/earbuds, Bluetooth speakers, TVs, cameras, smartwatches, projectors, smart home devices, and gaming consoles/controllers belong in "Electronics & Gadgets".
- Men's Fashion vs Women's Fashion vs Baby, Kids & Toys vs Sports & Fitness: Explicitly gendered adult apparel, shoes, watches, and bags go to "Men's Fashion" or "Women's Fashion". Baby/kids clothing, feeding gear, strollers, diapers, and toys go to "Baby, Kids & Toys". Clearly sport-specific athletic gear, gym equipment, or activewear goes to "Sports & Fitness".
- Home & Kitchen Essentials vs Automobile Accessories vs Pets vs Wellness & Intimacy: Car mounts, dashcams, car cleaners, and vehicle accessories belong in "Automobile Accessories". Pet food, collars, beds, toys, and pet grooming belong in "Pets". Adult intimate wellness products and supplements belong in "Wellness & Intimacy". Kitchen, bedding, decor, storage, lighting, and household cleaning belong in "Home & Kitchen Essentials".
RULES;

    public function __construct(
        private readonly CatalogCache $catalogCache,
        private readonly PricingRecalculationDispatcher $pricingRecalculationDispatcher,
        private readonly AuditEventService $auditEvents,
    ) {}

    /**
     * Start a new dry-run AI recategorization scan.
     *
     * @param  array{scope?: string, category_ids?: array<int, int|string>, use_cascade?: bool, batch_size?: int, limit?: int|null}  $options
     */
    public function startRun(User $actor, array $options = [], bool $sync = false): ProductCategoryRun
    {
        if (! filled(config('ai.openrouter.api_key'))) {
            throw new UnexpectedValueException('OpenRouter API key is not configured.');
        }

        $activeExists = ProductCategoryRun::query()
            ->whereIn('status', [
                ProductCategoryRun::STATUS_QUEUED,
                ProductCategoryRun::STATUS_PROCESSING,
            ])
            ->exists();

        if ($activeExists) {
            throw new DomainException('An AI recategorization scan is already running. Wait for it to finish or cancel it first.');
        }

        $scope = (string) ($options['scope'] ?? ProductCategoryRun::SCOPE_ALL);
        if (! in_array($scope, [
            ProductCategoryRun::SCOPE_ALL,
            ProductCategoryRun::SCOPE_ACTIVE,
            ProductCategoryRun::SCOPE_DRAFT,
            ProductCategoryRun::SCOPE_CATEGORIES,
        ], true)) {
            $scope = ProductCategoryRun::SCOPE_ALL;
        }

        $categoryIds = array_values(array_unique(array_filter(array_map('intval', $options['category_ids'] ?? []))));
        $useCascade = array_key_exists('use_cascade', $options) ? (bool) $options['use_cascade'] : true;
        $batchSize = max(5, min(50, (int) ($options['batch_size'] ?? self::DEFAULT_BATCH_SIZE)));
        $limit = isset($options['limit']) && $options['limit'] !== null && (int) $options['limit'] > 0
            ? (int) $options['limit']
            : null;

        $primaryModels = $this->primaryModels();
        $cascadeModels = $this->cascadeModels();

        $productQuery = Product::query()
            ->whereNull('deleted_at')
            ->orderBy('id');

        if ($scope === ProductCategoryRun::SCOPE_ACTIVE) {
            $productQuery->where('status', 'active');
        } elseif ($scope === ProductCategoryRun::SCOPE_DRAFT) {
            $productQuery->where('status', 'draft');
        } elseif ($scope === ProductCategoryRun::SCOPE_CATEGORIES && $categoryIds !== []) {
            $productQuery->whereIn('category_id', $categoryIds);
        }

        if ($limit !== null) {
            $productQuery->limit($limit);
        }

        $productIds = $productQuery->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        $run = ProductCategoryRun::query()->create([
            'status' => ProductCategoryRun::STATUS_QUEUED,
            'scope' => $scope,
            'scope_payload' => [
                'category_ids' => $scope === ProductCategoryRun::SCOPE_CATEGORIES ? $categoryIds : [],
                'batch_size' => $batchSize,
                'limit' => $limit,
            ],
            'primary_model' => $primaryModels[0] ?? null,
            'cascade_model' => $useCascade ? ($cascadeModels[0] ?? null) : null,
            'use_cascade' => $useCascade,
            'total_products' => count($productIds),
            'triggered_by' => $actor->id,
        ]);

        if ($productIds === []) {
            $run->forceFill([
                'status' => ProductCategoryRun::STATUS_COMPLETED,
                'started_at' => now(),
                'completed_at' => now(),
                'summary' => [
                    'migration_matrix' => [],
                    'status_counts' => [],
                ],
            ])->save();

            return $run->fresh(['triggeredBy', 'appliedBy', 'rolledBackBy']) ?? $run;
        }

        $chunks = array_chunk($productIds, $batchSize);

        if ($sync) {
            $run->forceFill([
                'status' => ProductCategoryRun::STATUS_PROCESSING,
                'started_at' => now(),
            ])->save();

            foreach ($chunks as $chunk) {
                try {
                    $this->processProductBatch($run->id, $chunk);
                } catch (Throwable $exception) {
                    $this->recordBatchFailure($run->id, $exception->getMessage());
                }
            }

            return $this->finalizeRun($run->id);
        }

        $runId = $run->id;
        $jobs = array_map(
            static fn (array $chunk): ProcessProductRecategorizationBatchJob => new ProcessProductRecategorizationBatchJob($runId, $chunk),
            $chunks,
        );

        $batch = Bus::batch($jobs)
            ->name("ai-recategorize-run-{$runId}")
            ->onQueue('ai')
            ->allowFailures()
            ->finally(static function (Batch $batch) use ($runId): void {
                app(ProductRecategorizationService::class)->finalizeRun($runId, $batch);
            })
            ->dispatch();

        $run->forceFill([
            'status' => ProductCategoryRun::STATUS_PROCESSING,
            'batch_id' => $batch->id,
            'started_at' => now(),
        ])->save();

        $this->auditEvents->record(
            action: 'product_recategorization.started',
            actor: $actor,
            subject: $run,
            metadata: [
                'scope' => $scope,
                'category_ids' => $categoryIds,
                'total_products' => count($productIds),
                'batch_size' => $batchSize,
                'batches' => count($chunks),
                'use_cascade' => $useCascade,
                'batch_id' => $batch->id,
            ],
        );

        return $run->fresh(['triggeredBy', 'appliedBy', 'rolledBackBy']) ?? $run;
    }

    /**
     * Process a single chunk of product IDs for a recategorization run.
     *
     * @param  list<int>  $productIds
     */
    public function processProductBatch(int $runId, array $productIds): void
    {
        $run = ProductCategoryRun::query()->find($runId);
        if (! $run || $run->status === ProductCategoryRun::STATUS_CANCELLED) {
            return;
        }

        if ($productIds === []) {
            return;
        }

        $taxonomy = $this->activeTaxonomy();
        if ($taxonomy['categories'] === []) {
            throw new RuntimeException('No active categories found for recategorization.');
        }

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->whereNull('deleted_at')
            ->with([
                'specifications' => static fn ($query) => $query
                    ->select(['id', 'product_id', 'name', 'value'])
                    ->orderBy('sort_order')
                    ->orderBy('id'),
            ])
            ->get(['id', 'name', 'brand', 'description', 'category_id', 'subcategory_id', 'status'])
            ->keyBy('id');

        if ($products->isEmpty()) {
            return;
        }

        $categoryNameMap = $taxonomy['names'];
        $productItems = $products->values()->map(static fn (Product $product): array => [
            'product_id' => $product->id,
            'name' => Str::limit(trim((string) $product->name), 160, ''),
            'brand' => trim((string) ($product->brand ?? '')),
            'description' => Str::limit(trim(strip_tags((string) ($product->description ?? ''))), 280, ''),
            'specs' => $product->specifications
                ->take(5)
                ->map(static fn ($spec): string => trim($spec->name.': '.$spec->value))
                ->filter(static fn (string $entry): bool => $entry !== ':')
                ->values()
                ->all(),
            'current_category_id' => $product->category_id,
            'current_category' => $product->category_id ? ($categoryNameMap[$product->category_id] ?? null) : null,
            'current_subcategory_id' => $product->subcategory_id,
            'current_subcategory' => $product->subcategory_id ? ($categoryNameMap[$product->subcategory_id] ?? null) : null,
        ])->all();

        $passOne = $this->callOpenRouter(
            $this->buildSystemPrompt($taxonomy['categories'], false),
            $this->buildUserPrompt($productItems),
            $this->primaryModels(),
        );

        $normalized = $this->normalizeResults(
            $products,
            $passOne['results'],
            $taxonomy,
            $passOne['model'],
            1,
        );

        // Two-pass cascade: double-check medium-confidence proposed changes with stronger model.
        if ($run->use_cascade && $this->cascadeModels() !== []) {
            $uncertainIds = [];
            foreach ($normalized as $productId => $row) {
                if (
                    $row['has_change']
                    && $row['confidence'] >= self::CASCADE_MIN_CONFIDENCE
                    && $row['confidence'] < self::CASCADE_MAX_CONFIDENCE
                ) {
                    $uncertainIds[] = $productId;
                }
            }

            if ($uncertainIds !== []) {
                $uncertainItems = array_values(array_filter(
                    $productItems,
                    static fn (array $item): bool => in_array($item['product_id'], $uncertainIds, true),
                ));

                try {
                    $passTwo = $this->callOpenRouter(
                        $this->buildSystemPrompt($taxonomy['categories'], true),
                        $this->buildUserPrompt($uncertainItems, $normalized),
                        $this->cascadeModels(),
                    );

                    $rechecked = $this->normalizeResults(
                        $products->only($uncertainIds),
                        $passTwo['results'],
                        $taxonomy,
                        $passTwo['model'],
                        2,
                        preserveMissing: true,
                    );

                    foreach ($rechecked as $productId => $row) {
                        $normalized[$productId] = $row;
                    }
                } catch (Throwable $exception) {
                    Log::warning('AI recategorization Pass 2 cascade failed; keeping Pass 1 results.', [
                        'run_id' => $runId,
                        'uncertain_count' => count($uncertainIds),
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
        }

        $now = now();
        $upsertRows = [];
        foreach ($normalized as $row) {
            $upsertRows[] = [
                'run_id' => $runId,
                'product_id' => $row['product_id'],
                'old_category_id' => $row['old_category_id'],
                'old_subcategory_id' => $row['old_subcategory_id'],
                'new_category_id' => $row['new_category_id'],
                'new_subcategory_id' => $row['new_subcategory_id'],
                'confidence' => $row['confidence'],
                'keep_current' => $row['keep_current'],
                'has_change' => $row['has_change'],
                'status' => $row['has_change']
                    ? ProductCategorySuggestion::STATUS_PENDING
                    : ProductCategorySuggestion::STATUS_UNCHANGED,
                'reason' => $row['reason'],
                'model_used' => $row['model_used'],
                'pass_number' => $row['pass_number'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('product_category_suggestions')->upsert(
            $upsertRows,
            ['run_id', 'product_id'],
            [
                'old_category_id',
                'old_subcategory_id',
                'new_category_id',
                'new_subcategory_id',
                'confidence',
                'keep_current',
                'has_change',
                'status',
                'reason',
                'model_used',
                'pass_number',
                'updated_at',
            ],
        );

        $this->refreshRunCounters($runId);
    }

    public function recordBatchFailure(int $runId, string $errorMessage): void
    {
        ProductCategoryRun::query()
            ->whereKey($runId)
            ->update([
                'failed_batches' => DB::raw('failed_batches + 1'),
                'last_error' => Str::limit($errorMessage, 1000, ''),
                'updated_at' => now(),
            ]);
    }

    public function finalizeRun(int $runId, ?Batch $batch = null): ProductCategoryRun
    {
        $run = ProductCategoryRun::query()->with(['triggeredBy', 'appliedBy', 'rolledBackBy'])->findOrFail($runId);

        $this->refreshRunCounters($runId);
        $run->refresh();

        $summary = is_array($run->summary) ? $run->summary : [];
        $summary['migration_matrix'] = $this->buildMigrationMatrix($runId);
        $summary['status_counts'] = DB::table('product_category_suggestions')
            ->where('run_id', $runId)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(static fn (mixed $value): int => (int) $value)
            ->all();

        if ($run->status === ProductCategoryRun::STATUS_CANCELLED) {
            $run->forceFill([
                'summary' => $summary,
                'completed_at' => $run->completed_at ?? now(),
            ])->save();

            return $run->fresh(['triggeredBy', 'appliedBy', 'rolledBackBy']) ?? $run;
        }

        $hasFailures = ($batch?->hasFailures() ?? false) || $run->failed_batches > 0;
        $finalStatus = match (true) {
            $hasFailures && $run->processed_products === 0 => ProductCategoryRun::STATUS_FAILED,
            $hasFailures => ProductCategoryRun::STATUS_COMPLETED_WITH_ERRORS,
            default => ProductCategoryRun::STATUS_COMPLETED,
        };

        $run->forceFill([
            'status' => $finalStatus,
            'summary' => $summary,
            'completed_at' => now(),
        ])->save();

        $this->auditEvents->record(
            action: 'product_recategorization.completed',
            actor: $run->triggeredBy,
            subject: $run,
            metadata: [
                'status' => $finalStatus,
                'processed_products' => $run->processed_products,
                'suggested_changes' => $run->suggested_changes,
                'high_confidence_changes' => $run->high_confidence_changes,
                'medium_confidence_changes' => $run->medium_confidence_changes,
                'low_confidence_changes' => $run->low_confidence_changes,
                'failed_batches' => $run->failed_batches,
            ],
        );

        return $run->fresh(['triggeredBy', 'appliedBy', 'rolledBackBy']) ?? $run;
    }

    public function cancelRun(ProductCategoryRun $run, User $actor): ProductCategoryRun
    {
        if (! $run->isActive()) {
            throw new DomainException('Only queued or processing runs can be cancelled.');
        }

        $run->forceFill([
            'status' => ProductCategoryRun::STATUS_CANCELLED,
            'completed_at' => now(),
        ])->save();

        if ($run->batch_id) {
            try {
                Bus::findBatch($run->batch_id)?->cancel();
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $this->auditEvents->record(
            action: 'product_recategorization.cancelled',
            actor: $actor,
            subject: $run,
        );

        return $run->fresh(['triggeredBy', 'appliedBy', 'rolledBackBy']) ?? $run;
    }

    /**
     * Apply proposed changes to the live catalog.
     *
     * @return array{applied_count: int, skipped_count: int, pricing_run_id: int|null, run: ProductCategoryRun}
     */
    public function applyRun(
        ProductCategoryRun $run,
        User $actor,
        float $minConfidence = 0.90,
        bool $approvedOnly = false,
        bool $recalculatePrices = false,
    ): array {
        if ($run->isActive() || $run->status === ProductCategoryRun::STATUS_FAILED) {
            throw new DomainException('This run cannot be applied in its current status.');
        }

        $minConfidence = max(0.0, min(1.0, $minConfidence));
        $taxonomy = $this->activeTaxonomy();

        $query = ProductCategorySuggestion::query()
            ->where('run_id', $run->id)
            ->where('has_change', true);

        if ($approvedOnly) {
            $query->where('status', ProductCategorySuggestion::STATUS_APPROVED);
        } else {
            $query->where(static function ($builder) use ($minConfidence): void {
                $builder->where('status', ProductCategorySuggestion::STATUS_APPROVED)
                    ->orWhere(static function ($pending) use ($minConfidence): void {
                        $pending->where('status', ProductCategorySuggestion::STATUS_PENDING)
                            ->where('confidence', '>=', $minConfidence);
                    });
            });
        }

        $appliedCount = 0;
        $skippedCount = 0;
        $touchedCategoryIds = [];
        $touchedSubcategoryIds = [];
        $now = now();

        $query->orderBy('id')->chunkById(200, function ($suggestions) use (
            &$appliedCount,
            &$skippedCount,
            &$touchedCategoryIds,
            &$touchedSubcategoryIds,
            $taxonomy,
            $actor,
            $now,
        ): void {
            DB::transaction(function () use (
                $suggestions,
                &$appliedCount,
                &$skippedCount,
                &$touchedCategoryIds,
                &$touchedSubcategoryIds,
                $taxonomy,
                $actor,
                $now,
            ): void {
                $productIds = $suggestions->pluck('product_id')->all();
                $products = Product::query()->whereIn('id', $productIds)->get()->keyBy('id');

                foreach ($suggestions as $suggestion) {
                    $product = $products->get($suggestion->product_id);
                    $newCatId = $suggestion->new_category_id ? (int) $suggestion->new_category_id : null;
                    $newSubId = $suggestion->new_subcategory_id ? (int) $suggestion->new_subcategory_id : null;

                    if (
                        ! $product
                        || $newCatId === null
                        || ! isset($taxonomy['valid_parents'][$newCatId])
                        || ($newSubId !== null && ($taxonomy['sub_to_parent'][$newSubId] ?? null) !== $newCatId)
                    ) {
                        $skippedCount++;

                        continue;
                    }

                    $product->category_id = $newCatId;
                    $product->subcategory_id = $newSubId;
                    $product->recordEditor($actor->id);
                    $product->save();

                    $suggestion->forceFill([
                        'status' => ProductCategorySuggestion::STATUS_APPLIED,
                        'applied_at' => $now,
                    ])->save();

                    $touchedCategoryIds[$newCatId] = $newCatId;
                    if ($newSubId !== null) {
                        $touchedSubcategoryIds[$newSubId] = $newSubId;
                    }
                    $appliedCount++;
                }
            });
        });

        $pricingRunId = null;
        if ($appliedCount > 0) {
            $this->catalogCache->invalidateProducts();
            $this->catalogCache->invalidateCategories();

            if ($recalculatePrices) {
                $pricingRun = $this->pricingRecalculationDispatcher->enqueueForChanges(
                    [],
                    array_values($touchedCategoryIds),
                    array_values($touchedSubcategoryIds),
                    $actor,
                    true,
                    true,
                );
                $pricingRunId = $pricingRun?->id;
            }
        }

        $totalApplied = ProductCategorySuggestion::query()
            ->where('run_id', $run->id)
            ->where('status', ProductCategorySuggestion::STATUS_APPLIED)
            ->count();

        $summary = is_array($run->summary) ? $run->summary : [];
        $summary['last_apply'] = [
            'at' => $now->toIso8601String(),
            'by' => $actor->email,
            'min_confidence' => $minConfidence,
            'approved_only' => $approvedOnly,
            'recalculate_prices' => $recalculatePrices,
            'applied_count' => $appliedCount,
            'skipped_count' => $skippedCount,
            'pricing_run_id' => $pricingRunId,
        ];
        $summary['status_counts'] = DB::table('product_category_suggestions')
            ->where('run_id', $run->id)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(static fn (mixed $value): int => (int) $value)
            ->all();

        $run->forceFill([
            'status' => $totalApplied > 0 ? ProductCategoryRun::STATUS_APPLIED : $run->status,
            'applied_changes' => $totalApplied,
            'applied_by' => $appliedCount > 0 ? $actor->id : $run->applied_by,
            'applied_at' => $appliedCount > 0 ? $now : $run->applied_at,
            'summary' => $summary,
        ])->save();

        $this->auditEvents->record(
            action: 'product_recategorization.applied',
            actor: $actor,
            subject: $run,
            metadata: [
                'applied_count' => $appliedCount,
                'skipped_count' => $skippedCount,
                'total_applied' => $totalApplied,
                'min_confidence' => $minConfidence,
                'approved_only' => $approvedOnly,
                'recalculate_prices' => $recalculatePrices,
                'pricing_run_id' => $pricingRunId,
            ],
        );

        return [
            'applied_count' => $appliedCount,
            'skipped_count' => $skippedCount,
            'pricing_run_id' => $pricingRunId,
            'run' => $run->fresh(['triggeredBy', 'appliedBy', 'rolledBackBy']) ?? $run,
        ];
    }

    /**
     * Roll back all currently applied suggestions from a run, restoring original categories.
     *
     * @return array{restored_count: int, run: ProductCategoryRun}
     */
    public function rollbackRun(ProductCategoryRun $run, User $actor): array
    {
        $restoredCount = 0;
        $now = now();

        ProductCategorySuggestion::query()
            ->where('run_id', $run->id)
            ->where('status', ProductCategorySuggestion::STATUS_APPLIED)
            ->orderBy('id')
            ->chunkById(200, function ($suggestions) use (&$restoredCount, $actor, $now): void {
                DB::transaction(function () use ($suggestions, &$restoredCount, $actor, $now): void {
                    $productIds = $suggestions->pluck('product_id')->all();
                    $products = Product::query()->whereIn('id', $productIds)->get()->keyBy('id');

                    foreach ($suggestions as $suggestion) {
                        $product = $products->get($suggestion->product_id);
                        if ($product) {
                            $product->category_id = $suggestion->old_category_id;
                            $product->subcategory_id = $suggestion->old_subcategory_id;
                            $product->recordEditor($actor->id);
                            $product->save();
                            $restoredCount++;
                        }

                        $suggestion->forceFill([
                            'status' => ProductCategorySuggestion::STATUS_ROLLED_BACK,
                            'updated_at' => $now,
                        ])->save();
                    }
                });
            });

        if ($restoredCount > 0) {
            $this->catalogCache->invalidateProducts();
            $this->catalogCache->invalidateCategories();
        }

        $summary = is_array($run->summary) ? $run->summary : [];
        $summary['last_rollback'] = [
            'at' => $now->toIso8601String(),
            'by' => $actor->email,
            'restored_count' => $restoredCount,
        ];
        $summary['status_counts'] = DB::table('product_category_suggestions')
            ->where('run_id', $run->id)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(static fn (mixed $value): int => (int) $value)
            ->all();

        $run->forceFill([
            'status' => ProductCategoryRun::STATUS_ROLLED_BACK,
            'applied_changes' => 0,
            'rolled_back_by' => $actor->id,
            'rolled_back_at' => $now,
            'summary' => $summary,
        ])->save();

        $this->auditEvents->record(
            action: 'product_recategorization.rolled_back',
            actor: $actor,
            subject: $run,
            metadata: ['restored_count' => $restoredCount],
        );

        return [
            'restored_count' => $restoredCount,
            'run' => $run->fresh(['triggeredBy', 'appliedBy', 'rolledBackBy']) ?? $run,
        ];
    }

    /**
     * @return array{
     *     categories: array<int, array{id: int, name: string, subcategories: array<int, array{id: int, name: string}>}>,
     *     valid_parents: array<int, true>,
     *     sub_to_parent: array<int, int>,
     *     names: array<int, string>
     * }
     */
    public function activeTaxonomy(): array
    {
        $parents = Category::query()
            ->whereNull('parent_id')
            ->where('active', true)
            ->with(['subcategories' => static fn ($query) => $query
                ->where('active', true)
                ->orderBy('name')
                ->select(['id', 'parent_id', 'name'])])
            ->orderBy('name')
            ->get(['id', 'name']);

        $categories = [];
        $validParents = [];
        $subToParent = [];
        $names = [];

        foreach ($parents as $parent) {
            $validParents[$parent->id] = true;
            $names[$parent->id] = $parent->name;
            $subs = [];

            foreach ($parent->subcategories as $sub) {
                $subToParent[$sub->id] = $parent->id;
                $names[$sub->id] = $sub->name;
                $subs[] = [
                    'id' => $sub->id,
                    'name' => $sub->name,
                ];
            }

            $categories[] = [
                'id' => $parent->id,
                'name' => $parent->name,
                'subcategories' => $subs,
            ];
        }

        return [
            'categories' => $categories,
            'valid_parents' => $validParents,
            'sub_to_parent' => $subToParent,
            'names' => $names,
        ];
    }

    /** @return list<string> */
    private function primaryModels(): array
    {
        return array_values(array_filter(config('ai.openrouter.recategorize_models', [])));
    }

    /** @return list<string> */
    private function cascadeModels(): array
    {
        return array_values(array_filter(config('ai.openrouter.recategorize_cascade_models', [])));
    }

    /**
     * @param  array<int, array{id: int, name: string, subcategories: array<int, array{id: int, name: string}>}>  $categories
     */
    private function buildSystemPrompt(array $categories, bool $isCascade): string
    {
        $compactTaxonomy = collect($categories)->map(static function (array $category): string {
            $subs = collect($category['subcategories'])
                ->map(static fn (array $sub): string => "{$sub['id']}:{$sub['name']}")
                ->implode(', ');

            return "[{$category['id']}] {$category['name']} => ({$subs})";
        })->implode("\n");

        $rules = self::TAXONOMY_DISAMBIGUATION_RULES;
        $passGuidance = $isCascade
            ? 'This is a SECOND-PASS verification on uncertain proposed category changes. Carefully re-evaluate the product and proposed move against the current category. Only confirm a move when the current category is genuinely wrong; otherwise set keep_current=true and return the current category IDs.'
            : 'Classify each product into the single best matching category_id and subcategory_id from the taxonomy below.';

        return <<<PROMPT
You are Limitra's catalog taxonomy classifier. {$passGuidance}

Active taxonomy (format: [parent_id] Parent Name => (sub_id:Sub Name, ...)):
{$compactTaxonomy}

{$rules}

Stability & output rules:
- If the product's current category and subcategory are already reasonable, set keep_current=true and return the exact current_category_id and current_subcategory_id.
- Only return category_id and subcategory_id values from the taxonomy above. A subcategory_id MUST belong to the chosen category_id.
- confidence must be a float between 0.0 and 1.0 reflecting how certain you are in the final assignment.
- reason must be a concise explanation (max 140 characters).
- Return ONLY a valid JSON object matching:
{"results":[{"product_id":123,"category_id":1,"subcategory_id":2,"confidence":0.95,"keep_current":false,"reason":"..."}]}
PROMPT;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array<string, mixed>>  $passOneResults
     */
    private function buildUserPrompt(array $items, array $passOneResults = []): string
    {
        $payload = [];
        foreach ($items as $item) {
            if ($passOneResults !== [] && isset($passOneResults[$item['product_id']])) {
                $first = $passOneResults[$item['product_id']];
                $item['pass1_proposed_category_id'] = $first['new_category_id'];
                $item['pass1_proposed_subcategory_id'] = $first['new_subcategory_id'];
                $item['pass1_confidence'] = $first['confidence'];
                $item['pass1_reason'] = $first['reason'];
            }
            $payload[] = $item;
        }

        $json = json_encode(['products' => $payload], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return "Evaluate every product in this JSON array and return one entry per product_id in `results`:\n{$json}";
    }

    /**
     * @param  list<string>  $models
     * @return array{model: string, results: array<int, mixed>}
     */
    private function callOpenRouter(string $systemPrompt, string $userPrompt, array $models): array
    {
        $lastError = null;
        $timeout = max(10, (int) config('ai.openrouter.recategorize_timeout', 45));
        $maxTokens = max(1024, (int) config('ai.openrouter.recategorize_max_tokens', 4096));

        foreach ($models as $model) {
            $body = [
                'model' => $model,
                'max_tokens' => $maxTokens,
                'temperature' => 0.1,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ];

            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $response = Http::baseUrl(rtrim((string) config('ai.openrouter.base_url'), '/'))
                        ->withToken((string) config('ai.openrouter.api_key'))
                        ->acceptJson()
                        ->withHeaders(array_filter([
                            'HTTP-Referer' => config('ai.openrouter.site_url'),
                            'X-Title' => config('ai.openrouter.app_name'),
                        ]))
                        ->connectTimeout(min((int) config('ai.openrouter.connect_timeout', 5), $timeout))
                        ->timeout($timeout)
                        ->post('chat/completions', $body);

                    if ($response->status() === 400 && isset($body['response_format']) && $attempt === 0) {
                        unset($body['response_format']);

                        continue;
                    }

                    if (! $response->successful()) {
                        $lastError = "OpenRouter ({$model}) returned HTTP {$response->status()}.";
                        break;
                    }

                    $decoded = $this->parseJsonResponse(data_get($response->json(), 'choices.0.message.content'));
                    $results = $decoded['results'] ?? (array_is_list($decoded) ? $decoded : null);

                    if (! is_array($results)) {
                        $lastError = "OpenRouter ({$model}) returned JSON without a results array.";
                        break;
                    }

                    return [
                        'model' => $model,
                        'results' => $results,
                    ];
                } catch (ConnectionException $exception) {
                    $lastError = "OpenRouter ({$model}) connection error: {$exception->getMessage()}";
                    break;
                } catch (JsonException $exception) {
                    $lastError = "OpenRouter ({$model}) returned invalid JSON: {$exception->getMessage()}";
                    break;
                }
            }
        }

        throw new UnexpectedValueException($lastError ?? 'AI recategorization provider is unavailable.');
    }

    /** @return array<string, mixed> */
    private function parseJsonResponse(mixed $content): array
    {
        if (! is_string($content) || trim($content) === '') {
            throw new JsonException('Empty AI response.');
        }

        $trimmed = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($content));
        $trimmed = trim((string) $trimmed);

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return $decoded;
            }
        } catch (JsonException) {
            // Fall through to extract outermost JSON object if the model wrapped it in prose.
        }

        $start = strpos($trimmed, '{');
        $end = strrpos($trimmed, '}');
        if ($start === false || $end === false || $end <= $start) {
            throw new JsonException('No JSON object found in AI response.');
        }

        $decoded = json_decode(substr($trimmed, $start, $end - $start + 1), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new JsonException('Invalid JSON structure in AI response.');
        }

        return $decoded;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     * @param  array<int, mixed>  $results
     * @param  array{valid_parents: array<int, true>, sub_to_parent: array<int, int>}  $taxonomy
     * @return array<int, array<string, mixed>>
     */
    private function normalizeResults(
        $products,
        array $results,
        array $taxonomy,
        string $modelUsed,
        int $passNumber,
        bool $preserveMissing = false,
    ): array {
        $byProductId = [];
        foreach ($results as $entry) {
            if (! is_array($entry) || ! isset($entry['product_id'])) {
                continue;
            }
            $byProductId[(int) $entry['product_id']] = $entry;
        }

        $normalized = [];
        foreach ($products as $product) {
            $oldCatId = $product->category_id !== null ? (int) $product->category_id : null;
            $oldSubId = $product->subcategory_id !== null ? (int) $product->subcategory_id : null;
            $entry = $byProductId[$product->id] ?? null;

            if (! is_array($entry)) {
                if ($preserveMissing) {
                    continue;
                }

                $normalized[$product->id] = [
                    'product_id' => $product->id,
                    'old_category_id' => $oldCatId,
                    'old_subcategory_id' => $oldSubId,
                    'new_category_id' => $oldCatId,
                    'new_subcategory_id' => $oldSubId,
                    'confidence' => 0.0,
                    'keep_current' => true,
                    'has_change' => false,
                    'reason' => 'No AI classification returned; kept current category.',
                    'model_used' => $modelUsed,
                    'pass_number' => $passNumber,
                ];

                continue;
            }

            $keepCurrent = (bool) ($entry['keep_current'] ?? false);
            $confidence = max(0.0, min(1.0, round((float) ($entry['confidence'] ?? 0.0), 3)));
            $reason = Str::limit(trim((string) ($entry['reason'] ?? '')), 490, '');

            if ($keepCurrent) {
                $newCatId = $oldCatId;
                $newSubId = $oldSubId;
            } else {
                $candidateCatId = isset($entry['category_id']) && $entry['category_id'] !== null ? (int) $entry['category_id'] : null;
                $candidateSubId = isset($entry['subcategory_id']) && $entry['subcategory_id'] !== null ? (int) $entry['subcategory_id'] : null;

                if ($candidateCatId === null || ! isset($taxonomy['valid_parents'][$candidateCatId])) {
                    $newCatId = $oldCatId;
                    $newSubId = $oldSubId;
                    $keepCurrent = true;
                    $confidence = 0.0;
                    $reason = 'Invalid AI category ID rejected; kept current category.';
                } else {
                    $newCatId = $candidateCatId;
                    if ($candidateSubId !== null && ($taxonomy['sub_to_parent'][$candidateSubId] ?? null) === $newCatId) {
                        $newSubId = $candidateSubId;
                    } else {
                        $newSubId = null;
                    }
                }
            }

            $hasChange = ($newCatId !== $oldCatId) || ($newSubId !== $oldSubId);
            if (! $hasChange) {
                $keepCurrent = true;
            }

            $normalized[$product->id] = [
                'product_id' => $product->id,
                'old_category_id' => $oldCatId,
                'old_subcategory_id' => $oldSubId,
                'new_category_id' => $newCatId,
                'new_subcategory_id' => $newSubId,
                'confidence' => $confidence,
                'keep_current' => $keepCurrent,
                'has_change' => $hasChange,
                'reason' => $reason !== '' ? $reason : null,
                'model_used' => $modelUsed,
                'pass_number' => $passNumber,
            ];
        }

        return $normalized;
    }

    private function refreshRunCounters(int $runId): void
    {
        $row = DB::table('product_category_suggestions')
            ->where('run_id', $runId)
            ->selectRaw('COUNT(*) as processed_products')
            ->selectRaw('SUM(CASE WHEN has_change = true THEN 1 ELSE 0 END) as suggested_changes')
            ->selectRaw('SUM(CASE WHEN has_change = true AND confidence >= 0.9 THEN 1 ELSE 0 END) as high_confidence_changes')
            ->selectRaw('SUM(CASE WHEN has_change = true AND confidence >= 0.7 AND confidence < 0.9 THEN 1 ELSE 0 END) as medium_confidence_changes')
            ->selectRaw('SUM(CASE WHEN has_change = true AND confidence < 0.7 THEN 1 ELSE 0 END) as low_confidence_changes')
            ->selectRaw("SUM(CASE WHEN status = 'applied' THEN 1 ELSE 0 END) as applied_changes")
            ->first();

        if (! $row) {
            return;
        }

        ProductCategoryRun::query()
            ->whereKey($runId)
            ->update([
                'processed_products' => (int) ($row->processed_products ?? 0),
                'suggested_changes' => (int) ($row->suggested_changes ?? 0),
                'high_confidence_changes' => (int) ($row->high_confidence_changes ?? 0),
                'medium_confidence_changes' => (int) ($row->medium_confidence_changes ?? 0),
                'low_confidence_changes' => (int) ($row->low_confidence_changes ?? 0),
                'applied_changes' => (int) ($row->applied_changes ?? 0),
                'updated_at' => now(),
            ]);
    }

    /** @return list<array<string, mixed>> */
    private function buildMigrationMatrix(int $runId): array
    {
        $names = Category::query()->pluck('name', 'id')->all();

        return DB::table('product_category_suggestions')
            ->where('run_id', $runId)
            ->where('has_change', true)
            ->select('old_category_id', 'new_category_id', DB::raw('COUNT(*) as count'))
            ->groupBy('old_category_id', 'new_category_id')
            ->orderByDesc('count')
            ->limit(30)
            ->get()
            ->map(static fn (object $row): array => [
                'old_category_id' => $row->old_category_id !== null ? (int) $row->old_category_id : null,
                'old_category_name' => $row->old_category_id !== null ? ($names[(int) $row->old_category_id] ?? 'Unknown') : 'Uncategorized',
                'new_category_id' => $row->new_category_id !== null ? (int) $row->new_category_id : null,
                'new_category_name' => $row->new_category_id !== null ? ($names[(int) $row->new_category_id] ?? 'Unknown') : 'Uncategorized',
                'count' => (int) $row->count,
            ])
            ->all();
    }
}
