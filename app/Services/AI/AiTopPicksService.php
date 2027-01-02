<?php

namespace App\Services\AI;

use App\Jobs\AI\RefreshAiTopPicksJob;
use App\Models\Analytics\CartEvent;
use App\Models\Cart\Favorite;
use App\Models\Content\ContentEntry;
use App\Models\Order\OrderItem;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Services\Catalog\CatalogCache;
use App\Services\Catalog\ProductSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;
use UnexpectedValueException;

class AiTopPicksService
{
    public const CONTENT_SLUG = 'home-top-picks';

    public const DEFAULT_CURATED_LIMIT = 100;

    public const DEFAULT_HOME_LIMIT = 10;

    public const DEFAULT_LIMIT = self::DEFAULT_CURATED_LIMIT;

    public const HOME_MAX_PER_CATEGORY = 2;

    private const AI_STAGE3_TARGET = 30;

    private const SUMMARY_RELATIONS = ['category', 'subcategory', 'productImages'];

    public function __construct(
        private readonly ProductSearchService $search,
        private readonly CatalogCache $catalogCache,
    ) {}

    /**
     * Run the full two-stage AI curation pipeline for up to 100 Top Picks:
     * 1) Ask AI for hot Nigerian consumer search concepts using ONLY Limitra's category taxonomy.
     * 2) Search Limitra's catalog per concept + sample per active category for balanced coverage.
     * 3) Ask AI to verify the compact shortlist against quality & diversity criteria and rank the hero picks.
     * 4) Top up remaining slots (up to $limit, default 100) from concept matches + per-category hybrid pool.
     *
     * @param  list<int>  $excludeIds
     * @return array<string, mixed>
     */
    public function refresh(int $limit = self::DEFAULT_CURATED_LIMIT, array $excludeIds = [], ?int $actorId = null): array
    {
        $limit = max(4, min(150, $limit));
        $taxonomy = $this->eligibleTaxonomy();
        $categoryCount = max(1, count($taxonomy));
        $curatedCapPerCat = $this->categoryCapForLimit($limit, $categoryCount);
        $excludeIds = array_values(array_unique(array_filter(array_map('intval', $excludeIds), static fn (int $id): bool => $id > 0)));

        $concepts = [];
        $picks = [];
        $modelUsed = null;
        $source = 'hybrid';
        $errorMessage = null;
        $shortlist = collect();

        if (filled(config('ai.openrouter.api_key')) && $taxonomy !== []) {
            try {
                // Stage 1: AI ideates hot Nigerian purchase concepts (tiny prompt — taxonomy only).
                $ideation = $this->ideateHotConcepts($taxonomy);
                $concepts = $ideation['concepts'];
                $modelUsed = $ideation['model'];

                // Stage 2: Search catalog for eligible products matching each AI concept + per-category highlights.
                $shortlist = $this->buildCandidateShortlist($concepts, $excludeIds);

                if ($shortlist->isNotEmpty()) {
                    // Stage 3: AI verifies the compact shortlist (~60-75 items) and selects the ranked hero picks.
                    $aiTarget = min($limit, self::AI_STAGE3_TARGET);
                    $curation = $this->curateShortlistWithAi($shortlist, $aiTarget);
                    $modelUsed = $curation['model'] ?? $modelUsed;
                    $picks = $this->validateAndDiversifyPicks($curation['picks'], $shortlist, $aiTarget, $curatedCapPerCat);
                    if ($picks !== []) {
                        $source = 'ai';
                    }
                }
            } catch (Throwable $exception) {
                $errorMessage = $exception->getMessage();
                Log::warning('AI Top Picks refresh fell back to hybrid curation', [
                    'error' => $errorMessage,
                ]);
            }
        }

        // Fill remaining slots up to $limit (100) using remaining concept matches first, then per-category hybrid pool.
        if (count($picks) < $limit) {
            $pickedSet = array_fill_keys(array_column($picks, 'product_id'), true);
            $categoryCounts = [];
            foreach ($picks as $pick) {
                $cid = (int) ($pick['category_id'] ?? 0);
                if ($cid > 0) {
                    $categoryCounts[$cid] = ($categoryCounts[$cid] ?? 0) + 1;
                }
            }

            // First prefer remaining AI-concept-matched candidates from Stage 2.
            foreach ($shortlist as $entry) {
                /** @var Product $product */
                $product = $entry['product'];
                $pid = (int) $product->id;
                if (isset($pickedSet[$pid]) || empty($entry['matched_concept'])) {
                    continue;
                }
                $cid = (int) ($product->category_id ?? 0);
                if ($cid > 0 && ($categoryCounts[$cid] ?? 0) >= $curatedCapPerCat) {
                    continue;
                }

                $pickedSet[$pid] = true;
                if ($cid > 0) {
                    $categoryCounts[$cid] = ($categoryCounts[$cid] ?? 0) + 1;
                }
                $picks[] = [
                    'product_id' => $pid,
                    'category_id' => $cid,
                    'reason' => 'Matches trending Nigerian search: '.$entry['matched_concept'],
                    'concept' => $entry['matched_concept'],
                    'source' => 'ai_search',
                ];

                if (count($picks) >= $limit) {
                    break;
                }
            }

            // Then backfill cleanly via per-category hybrid scoring up to $limit.
            if (count($picks) < $limit) {
                $backfill = $this->hybridFallback(
                    limit: $limit - count($picks),
                    excludeIds: array_merge($excludeIds, array_keys($pickedSet)),
                    existingCategoryCounts: $categoryCounts,
                    maxPerCategory: $curatedCapPerCat,
                );

                foreach ($backfill as $product) {
                    $picks[] = [
                        'product_id' => (int) $product->id,
                        'category_id' => (int) ($product->category_id ?? 0),
                        'reason' => $product->is_featured || $product->is_bestseller
                            ? 'Featured catalog pick'
                            : ($product->hasActiveDiscount() ? 'Great value deal in stock' : 'Popular catalog pick'),
                        'concept' => null,
                        'source' => 'hybrid',
                    ];
                }
            }
        }

        $productIds = array_values(array_map(static fn (array $p): int => (int) $p['product_id'], $picks));

        $payload = [
            'version' => 2,
            'source' => $source,
            'model' => $modelUsed,
            'triggered_by' => $actorId,
            'generated_at' => now()->toIso8601String(),
            'error' => $errorMessage,
            'concepts' => $concepts,
            'product_ids' => $productIds,
            'picks' => array_values($picks),
        ];

        $this->persistSelection($payload);

        return $payload;
    }

    /**
     * Resolve live, currently in-stock Top Picks for the storefront homepage (default 10)
     * with strict per-category diversity (max 2 per category on homepage).
     *
     * @param  list<int>  $excludeIds
     * @return Collection<int, Product>
     */
    public function resolveForHome(array $excludeIds = [], int $limit = self::DEFAULT_HOME_LIMIT): Collection
    {
        return $this->resolveProducts(
            limit: $limit,
            excludeIds: $excludeIds,
            maxPerCategory: self::HOME_MAX_PER_CATEGORY,
            autoDispatch: true,
        );
    }

    /**
     * Resolve ordered curated Top Pick product IDs (default 100) for `/shop/top-picks`.
     *
     * @param  list<int>  $excludeIds
     * @return list<int>
     */
    public function resolveCuratedIds(int $limit = self::DEFAULT_CURATED_LIMIT, array $excludeIds = []): array
    {
        $limit = max(1, min(150, $limit));
        $categoryCount = max(1, count($this->eligibleCategoryIds()));
        $cap = $this->categoryCapForLimit($limit, $categoryCount);

        return $this->resolveProducts(
            limit: $limit,
            excludeIds: $excludeIds,
            maxPerCategory: $cap,
            autoDispatch: true,
        )->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * Queue a one-time background AI Top Picks refresh if no v2 (100-pick) selection exists yet.
     */
    public function dispatchRefreshIfNeeded(): void
    {
        if (! filled(config('ai.openrouter.api_key'))) {
            return;
        }

        $stored = $this->storedSelection();
        $storedCount = is_array($stored['product_ids'] ?? null) ? count($stored['product_ids']) : 0;
        $isCurrentAi = ($stored['version'] ?? 1) >= 2 && ($stored['source'] ?? null) === 'ai' && $storedCount >= 50;
        if ($isCurrentAi) {
            return;
        }

        // Guard with a 15-minute lock so concurrent homepage hits only queue one refresh job.
        if (! Cache::add('ai:top-picks:auto-dispatched', now()->toIso8601String(), 900)) {
            return;
        }

        try {
            RefreshAiTopPicksJob::dispatch(self::DEFAULT_CURATED_LIMIT);
        } catch (Throwable $exception) {
            Log::warning('Could not dispatch initial AI Top Picks refresh job', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Read the currently persisted AI Top Picks metadata (if any).
     *
     * @return array<string, mixed>|null
     */
    public function storedSelection(): ?array
    {
        $entry = ContentEntry::query()
            ->where('slug', self::CONTENT_SLUG)
            ->first();

        if (! $entry || ! $entry->body) {
            return null;
        }

        $decoded = is_string($entry->body) ? json_decode($entry->body, true) : $entry->body;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Deterministic per-category hybrid Top Picks fallback:
     * Samples eligible products from EVERY active non-age-gated category so no single
     * recently-uploaded category can dominate Top Picks.
     *
     * @param  list<int>  $excludeIds
     * @param  array<int, int>  $existingCategoryCounts
     * @return Collection<int, Product>
     */
    public function hybridFallback(
        int $limit = self::DEFAULT_HOME_LIMIT,
        array $excludeIds = [],
        array $existingCategoryCounts = [],
        ?int $maxPerCategory = null,
    ): Collection {
        if ($limit <= 0) {
            return collect();
        }

        $categoryIds = $this->eligibleCategoryIds();
        if ($categoryIds === []) {
            return collect();
        }

        $cap = $maxPerCategory ?? $this->categoryCapForLimit($limit, count($categoryIds));
        $perCatSample = max(6, min(20, (int) ceil(($limit * 1.8) / count($categoryIds)) + 4));

        // Sample per category so every department gets fair representation regardless of upload order.
        $candidates = collect();
        foreach ($categoryIds as $cid) {
            $batch = $this->eligibleBaseQuery()
                ->with(self::SUMMARY_RELATIONS)
                ->withCount('variants')
                ->where('category_id', $cid)
                ->when($excludeIds !== [], fn (Builder $q) => $q->whereNotIn('id', $excludeIds))
                ->orderByDesc('is_featured')
                ->orderByDesc('is_bestseller')
                ->orderByRaw('CASE WHEN compare_at_price IS NOT NULL AND compare_at_price > price THEN 0 ELSE 1 END')
                ->orderByDesc('average_rating')
                ->latest('id')
                ->limit($perCatSample)
                ->get();

            if ($batch->isNotEmpty()) {
                $candidates = $candidates->concat($batch);
            }
        }

        if ($candidates->isEmpty()) {
            return collect();
        }

        $signals = $this->customerSignals($candidates->pluck('id')->all());
        $daySeed = (int) now()->format('Ymd');

        $scoredByCat = [];
        foreach ($candidates as $p) {
            $score = 0.0;
            if ($p->is_featured) {
                $score += 30.0;
            }
            if ($p->is_bestseller) {
                $score += 25.0;
            }

            $discountPct = $p->discountPercentage();
            if ($discountPct >= 10 && $discountPct <= 60) {
                $score += 14.0 + min(8.0, $discountPct * 0.15);
            } elseif ($discountPct > 0) {
                $score += 6.0;
            }

            $score += min(35.0, (float) ($signals['orders'][$p->id] ?? 0) * 6.0);
            $score += min(18.0, (float) ($signals['favorites'][$p->id] ?? 0) * 2.5);
            $score += min(14.0, (float) ($signals['carts'][$p->id] ?? 0) * 1.5);
            $score += ((float) $p->average_rating) * 2.5;
            if (filled($p->brand)) {
                $score += 3.0;
            }
            if (is_string($p->description) && mb_strlen(strip_tags($p->description)) >= 60) {
                $score += 3.0;
            }
            $price = (float) $p->effectivePrice();
            if ($price >= 8000 && $price <= 450000) {
                $score += 5.0;
            }

            // Deterministic gentle daily tie-breaker so picks stay fresh day-to-day.
            $tieBreaker = ((crc32("{$daySeed}:{$p->id}") % 1000) / 1000.0) * 2.0;

            $cid = (int) ($p->category_id ?? 0);
            $scoredByCat[$cid][] = [
                'product' => $p,
                'score' => $score + $tieBreaker,
            ];
        }

        // Sort each category's products by descending score, then order categories by their top score.
        foreach ($scoredByCat as $cid => $entries) {
            usort($entries, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            $scoredByCat[$cid] = $entries;
        }
        uasort($scoredByCat, static fn (array $a, array $b): int => ($b[0]['score'] ?? 0) <=> ($a[0]['score'] ?? 0));

        // Round-robin across categories up to $cap per category so every page & top 10 stays diverse.
        $selected = collect();
        $categoryCounts = $existingCategoryCounts;
        $pickedIds = [];
        $round = 0;

        while ($selected->count() < $limit) {
            $addedThisRound = false;
            foreach ($scoredByCat as $cid => $entries) {
                if (($categoryCounts[$cid] ?? 0) >= $cap) {
                    continue;
                }
                if (! isset($entries[$round])) {
                    continue;
                }
                /** @var Product $p */
                $p = $entries[$round]['product'];
                if (isset($pickedIds[$p->id])) {
                    continue;
                }
                $selected->push($p);
                $pickedIds[$p->id] = true;
                $categoryCounts[$cid] = ($categoryCounts[$cid] ?? 0) + 1;
                $addedThisRound = true;

                if ($selected->count() >= $limit) {
                    return $selected;
                }
            }
            if (! $addedThisRound) {
                break;
            }
            $round++;
        }

        // Pass 2: relax per-category cap only if fewer than $limit products were available under the cap.
        if ($selected->count() < $limit) {
            $remaining = collect($scoredByCat)
                ->flatten(1)
                ->sortByDesc('score');

            foreach ($remaining as $entry) {
                /** @var Product $p */
                $p = $entry['product'];
                if (isset($pickedIds[$p->id])) {
                    continue;
                }
                $selected->push($p);
                $pickedIds[$p->id] = true;
                if ($selected->count() >= $limit) {
                    break;
                }
            }
        }

        return $selected;
    }

    /**
     * @param  list<int>  $excludeIds
     * @return Collection<int, Product>
     */
    private function resolveProducts(int $limit, array $excludeIds, int $maxPerCategory, bool $autoDispatch): Collection
    {
        $limit = max(1, min(150, $limit));
        $excludeSet = array_fill_keys(array_map('intval', $excludeIds), true);

        if ($autoDispatch) {
            $this->dispatchRefreshIfNeeded();
        }

        $stored = $this->storedSelection();
        $storedIds = array_values(array_filter(
            array_map('intval', is_array($stored['product_ids'] ?? null) ? $stored['product_ids'] : []),
            static fn (int $id): bool => $id > 0 && ! isset($excludeSet[$id]),
        ));

        $resolved = collect();
        $categoryCounts = [];

        if ($storedIds !== []) {
            $byId = $this->eligibleBaseQuery()
                ->with(self::SUMMARY_RELATIONS)
                ->withCount('variants')
                ->whereIn('id', $storedIds)
                ->get()
                ->keyBy('id');

            foreach ($storedIds as $id) {
                $product = $byId->get($id);
                if (! $product) {
                    continue;
                }
                $cid = (int) ($product->category_id ?? 0);
                if ($cid > 0 && ($categoryCounts[$cid] ?? 0) >= $maxPerCategory) {
                    continue;
                }
                $resolved->push($product);
                if ($cid > 0) {
                    $categoryCounts[$cid] = ($categoryCounts[$cid] ?? 0) + 1;
                }
                if ($resolved->count() >= $limit) {
                    break;
                }
            }
        }

        if ($resolved->count() < $limit) {
            $alreadyIds = array_merge($excludeIds, $resolved->pluck('id')->map(static fn ($id): int => (int) $id)->all());
            $backfill = $this->hybridFallback(
                limit: $limit - $resolved->count(),
                excludeIds: $alreadyIds,
                existingCategoryCounts: $categoryCounts,
                maxPerCategory: $maxPerCategory,
            );
            $resolved = $resolved->concat($backfill);
        }

        return $resolved->take($limit)->values();
    }

    private function categoryCapForLimit(int $limit, int $categoryCount): int
    {
        if ($limit <= self::DEFAULT_HOME_LIMIT) {
            return self::HOME_MAX_PER_CATEGORY;
        }

        return max(self::HOME_MAX_PER_CATEGORY, (int) ceil($limit / max(1, $categoryCount)) + 3);
    }

    /** @return list<int> */
    private function eligibleCategoryIds(): array
    {
        return Category::query()
            ->whereNull('parent_id')
            ->where('active', true)
            ->where(fn (Builder $q) => $q->where('age_gated', false)->orWhereNull('age_gated'))
            ->where('slug', '!=', 'adult')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return list<array{slug: string, name: string, subcategories: list<string>}>
     */
    private function eligibleTaxonomy(): array
    {
        return Category::query()
            ->whereNull('parent_id')
            ->where('active', true)
            ->where(fn (Builder $q) => $q->where('age_gated', false)->orWhereNull('age_gated'))
            ->where('slug', '!=', 'adult')
            ->with(['subcategories' => fn ($q) => $q->where('active', true)->orderBy('sort_order')->orderBy('name')])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'slug'])
            ->map(static fn (Category $c): array => [
                'slug' => (string) $c->slug,
                'name' => (string) $c->name,
                'subcategories' => $c->subcategories->pluck('name')->filter()->take(12)->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Stage 1: Ask AI to suggest 16-18 hot Nigerian e-commerce search concepts based only on our categories.
     *
     * @param  list<array{slug: string, name: string, subcategories: list<string>}>  $taxonomy
     * @return array{model: string, concepts: list<array{query: string, category_slug: ?string, min_price_ngn: ?int, max_price_ngn: ?int, rationale: string}>}
     */
    private function ideateHotConcepts(array $taxonomy): array
    {
        $monthYear = now()->format('F Y');
        $taxonomyLines = collect($taxonomy)->map(static function (array $cat): string {
            $subs = $cat['subcategories'] !== [] ? ' ('.implode(', ', $cat['subcategories']).')' : '';

            return "- {$cat['slug']}: {$cat['name']}{$subs}";
        })->implode("\n");

        $systemPrompt = <<<PROMPT
You are a senior Nigerian e-commerce merchandiser for Limitra (limitra.com.ng), an online store priced in Nigerian Naira (₦).
Today is {$monthYear}.

Your job is Stage 1 of Top Picks curation:
Given ONLY our active store categories below, propose 16 to 18 specific, high-demand product search concepts that Nigerian online shoppers actively love buying right now (considering Nigerian everyday needs, lifestyle, weather/season, giftability, and impulse value).

Active storefront categories (format: slug: Name (Subcategories)):
{$taxonomyLines}

Rules:
- Spread concepts across ALL active categories above (at least 8 different categories) so the homepage and Top Picks page feel rich and varied.
- Use short, searchable 2-to-3 word product keywords that will match real catalog titles (e.g. "power bank", "wireless earbuds", "human hair wig", "vitamin c serum", "men sneakers", "smart watch", "bluetooth speaker", "air fryer", "oud perfume", "laptop backpack", "blender", "crossbody bag").
- Avoid ultra-niche spare parts, obscure accessories, or age-restricted adult items.
- Only use category_slug values from the list above.
- Suggest realistic Nigerian Naira price bounds (min_price_ngn, max_price_ngn) for sweet-spot consumer appeal.
- Return ONLY a valid JSON object matching:
{"concepts":[{"query":"wireless earbuds","category_slug":"electronics","min_price_ngn":10000,"max_price_ngn":120000,"rationale":"High everyday demand among Nigerian commuters and students."}]}
PROMPT;

        $userPrompt = 'Generate 18 high-converting Nigerian shopper hot-purchase search concepts spread evenly across our categories for our Top Picks.';

        $response = $this->callOpenRouterJson($systemPrompt, $userPrompt, maxTokens: 1800, temperature: 0.35);
        $validSlugs = array_fill_keys(array_column($taxonomy, 'slug'), true);
        $rawConcepts = $response['data']['concepts'] ?? (array_is_list($response['data']) ? $response['data'] : []);

        $concepts = [];
        $seenQueries = [];
        foreach (is_array($rawConcepts) ? $rawConcepts : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $query = trim((string) ($item['query'] ?? ''));
            if ($query === '' || mb_strlen($query) < 2) {
                continue;
            }
            $norm = mb_strtolower($query);
            if (isset($seenQueries[$norm])) {
                continue;
            }
            $seenQueries[$norm] = true;

            $catSlug = trim((string) ($item['category_slug'] ?? ''));
            $minPrice = isset($item['min_price_ngn']) && is_numeric($item['min_price_ngn']) ? max(0, (int) $item['min_price_ngn']) : null;
            $maxPrice = isset($item['max_price_ngn']) && is_numeric($item['max_price_ngn']) ? max(0, (int) $item['max_price_ngn']) : null;
            if ($minPrice !== null && $maxPrice !== null && $maxPrice < $minPrice) {
                $maxPrice = null;
            }

            $concepts[] = [
                'query' => mb_substr($query, 0, 80),
                'category_slug' => isset($validSlugs[$catSlug]) ? $catSlug : null,
                'min_price_ngn' => $minPrice,
                'max_price_ngn' => $maxPrice,
                'rationale' => mb_substr(trim((string) ($item['rationale'] ?? '')), 0, 160),
            ];

            if (count($concepts) >= 18) {
                break;
            }
        }

        return [
            'model' => $response['model'],
            'concepts' => $concepts,
        ];
    }

    /**
     * Stage 2: Search Limitra's catalog for eligible products matching each AI concept,
     * plus blend per-category diverse highlights so the AI shortlist covers every department.
     *
     * @param  list<array{query: string, category_slug: ?string, min_price_ngn: ?int, max_price_ngn: ?int, rationale: string}>  $concepts
     * @param  list<int>  $excludeIds
     * @return Collection<int, array{product: Product, matched_concept: ?string, customer_interest: bool}>
     */
    private function buildCandidateShortlist(array $concepts, array $excludeIds): Collection
    {
        $categoryIdBySlug = Category::query()
            ->whereNull('parent_id')
            ->where('active', true)
            ->pluck('id', 'slug')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        /** @var array<int, array{product: Product, matched_concept: ?string}> $pool */
        $pool = [];

        foreach ($concepts as $concept) {
            $term = $concept['query'];
            $catId = $concept['category_slug'] !== null ? ($categoryIdBySlug[$concept['category_slug']] ?? null) : null;

            $matches = $this->searchEligibleForConcept($term, $catId, $concept['min_price_ngn'], $concept['max_price_ngn'], $excludeIds, 6);
            if ($matches->isEmpty() && $catId !== null) {
                $matches = $this->searchEligibleForConcept($term, null, null, null, $excludeIds, 4);
            } elseif ($matches->isEmpty() && ($concept['min_price_ngn'] !== null || $concept['max_price_ngn'] !== null)) {
                $matches = $this->searchEligibleForConcept($term, $catId, null, null, $excludeIds, 4);
            }

            foreach ($matches as $product) {
                if (! isset($pool[$product->id])) {
                    $pool[$product->id] = [
                        'product' => $product,
                        'matched_concept' => $term,
                    ];
                }
            }
        }

        // Blend per-category diverse highlights (up to 24 across all categories) so every department is represented.
        $signalProducts = $this->hybridFallback(24, array_merge($excludeIds, array_keys($pool)));
        foreach ($signalProducts as $product) {
            if (! isset($pool[$product->id])) {
                $pool[$product->id] = [
                    'product' => $product,
                    'matched_concept' => $product->is_featured || $product->is_bestseller ? 'admin_featured' : null,
                ];
            }
        }

        if ($pool === []) {
            return collect();
        }

        $signals = $this->customerSignals(array_keys($pool));

        return collect($pool)
            ->map(static function (array $entry) use ($signals): array {
                /** @var Product $p */
                $p = $entry['product'];
                $interest = (($signals['orders'][$p->id] ?? 0) + ($signals['favorites'][$p->id] ?? 0) + ($signals['carts'][$p->id] ?? 0)) > 0;

                return [
                    'product' => $p,
                    'matched_concept' => $entry['matched_concept'],
                    'customer_interest' => $interest,
                ];
            })
            ->values();
    }

    /**
     * @param  list<int>  $excludeIds
     * @return Collection<int, Product>
     */
    private function searchEligibleForConcept(
        string $term,
        ?int $categoryId,
        ?int $minPrice,
        ?int $maxPrice,
        array $excludeIds,
        int $take,
    ): Collection {
        $query = $this->eligibleBaseQuery()
            ->with(self::SUMMARY_RELATIONS)
            ->withCount('variants')
            ->when($excludeIds !== [], fn (Builder $q) => $q->whereNotIn('id', $excludeIds))
            ->when($categoryId !== null, fn (Builder $q) => $q->where('category_id', $categoryId))
            ->when($minPrice !== null && $minPrice > 0, fn (Builder $q) => $q->where('price', '>=', $minPrice))
            ->when($maxPrice !== null && $maxPrice > 0, fn (Builder $q) => $q->where('price', '<=', $maxPrice));

        $this->search->applyProductSearch($query, $term, includeAdminFields: false, applyRelevanceOrder: true);

        return $query
            ->orderByDesc('is_featured')
            ->orderByDesc('is_bestseller')
            ->orderByDesc('average_rating')
            ->latest('id')
            ->limit($take)
            ->get();
    }

    /**
     * Stage 3: Ask AI to verify the compact shortlist (capped at 72 diverse candidates)
     * and select the final ranked hero Top Picks.
     *
     * @param  Collection<int, array{product: Product, matched_concept: ?string, customer_interest: bool}>  $shortlist
     * @return array{model: string, picks: list<array{product_id: int, reason: string, concept: ?string}>}
     */
    private function curateShortlistWithAi(Collection $shortlist, int $limit): array
    {
        $items = $shortlist->take(72)->map(static function (array $entry): array {
            /** @var Product $p */
            $p = $entry['product'];

            return [
                'product_id' => (int) $p->id,
                'name' => mb_substr((string) $p->name, 0, 120),
                'brand' => $p->brand,
                'category' => $p->category?->name,
                'subcategory' => $p->subcategory?->name,
                'price_ngn' => (int) round((float) $p->effectivePrice()),
                'discount_pct' => $p->discountPercentage(),
                'rating' => (float) $p->average_rating,
                'featured' => (bool) ($p->is_featured || $p->is_bestseller),
                'customer_interest' => (bool) $entry['customer_interest'],
                'matched_concept' => $entry['matched_concept'],
            ];
        })->values()->all();

        $systemPrompt = <<<PROMPT
You are Limitra's homepage merchandiser selecting the {$limit} best "Top Picks" for Nigerian online shoppers.

Evaluate the pre-filtered candidate products below and select EXACTLY {$limit} (or fewer only if fewer than {$limit} candidates qualify) that best meet ALL of these criteria:
1. Genuine Nigerian shopper appeal: desirable everyday products Nigerians actively search for and buy online (phones, power banks, earbuds, fashion, wigs/beauty, fragrances, home essentials, watches, sneakers, etc.).
2. Quality & trust: clear, well-named product (reject vague/garbled titles, obscure replacement parts, or cheap filler cables/cases unless truly compelling).
3. Strong Naira value: fair, attractive price (especially discounted or standout items).
4. Category diversity: order the FIRST 10 picks with AT MOST 2 products per category across at least 5 distinct categories (these 10 appear on the homepage!), and keep strong category diversity across the remaining picks.
5. No near-duplicates: do not pick two nearly identical items.
6. Respect signals: give extra weight to candidates with `featured: true` or `customer_interest: true` when they also fit the quality bar.

Rules:
- ONLY return product_id values from the provided candidate list.
- Order `picks` from strongest #1 pick to #{$limit}.
- Keep `reason` short and customer-friendly (max 90 characters).
- Return ONLY a valid JSON object matching:
{"picks":[{"product_id":123,"reason":"High-demand fast-charging power bank at great value."}]}
PROMPT;

        $json = json_encode(['candidates' => $items], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $userPrompt = "Review these candidates and select the best {$limit} Top Picks for Limitra Nigeria:\n{$json}";

        $response = $this->callOpenRouterJson($systemPrompt, $userPrompt, maxTokens: 2400, temperature: 0.15);
        $rawPicks = $response['data']['picks'] ?? $response['data']['results'] ?? (array_is_list($response['data']) ? $response['data'] : []);

        $conceptById = $shortlist->mapWithKeys(static fn (array $e): array => [(int) $e['product']->id => $e['matched_concept']])->all();

        $picks = [];
        foreach (is_array($rawPicks) ? $rawPicks : [] as $item) {
            if (! is_array($item) || ! isset($item['product_id']) || ! is_numeric($item['product_id'])) {
                continue;
            }
            $pid = (int) $item['product_id'];
            $picks[] = [
                'product_id' => $pid,
                'reason' => mb_substr(trim((string) ($item['reason'] ?? 'AI curated hot pick for Nigeria')), 0, 140),
                'concept' => $conceptById[$pid] ?? null,
            ];
        }

        return [
            'model' => $response['model'],
            'picks' => $picks,
        ];
    }

    /**
     * Hard server-side validation: keep only shortlisted IDs, deduplicate, enforce max 2 per category
     * in the top 10 homepage slots and $maxPerCategory across the full curated set.
     *
     * @param  list<array{product_id: int, reason: string, concept: ?string}>  $rawPicks
     * @param  Collection<int, array{product: Product, matched_concept: ?string, customer_interest: bool}>  $shortlist
     * @return list<array{product_id: int, category_id: int, reason: string, concept: ?string, source: string}>
     */
    private function validateAndDiversifyPicks(array $rawPicks, Collection $shortlist, int $limit, int $maxPerCategory): array
    {
        $byId = $shortlist->keyBy(static fn (array $entry): int => (int) $entry['product']->id);
        $seen = [];
        $categoryCounts = [];
        $valid = [];

        foreach ($rawPicks as $pick) {
            $pid = (int) $pick['product_id'];
            if (isset($seen[$pid]) || ! $byId->has($pid)) {
                continue;
            }
            /** @var Product $product */
            $product = $byId->get($pid)['product'];
            $cid = (int) ($product->category_id ?? 0);
            $effectiveCap = count($valid) < self::DEFAULT_HOME_LIMIT ? self::HOME_MAX_PER_CATEGORY : $maxPerCategory;
            if ($cid > 0 && ($categoryCounts[$cid] ?? 0) >= $effectiveCap) {
                continue;
            }

            $seen[$pid] = true;
            if ($cid > 0) {
                $categoryCounts[$cid] = ($categoryCounts[$cid] ?? 0) + 1;
            }

            $valid[] = [
                'product_id' => $pid,
                'category_id' => $cid,
                'reason' => $pick['reason'] ?: 'Hot pick for Nigerian shoppers',
                'concept' => $pick['concept'],
                'source' => 'ai',
            ];

            if (count($valid) >= $limit) {
                break;
            }
        }

        return $valid;
    }

    private function eligibleBaseQuery(): Builder
    {
        $query = Product::query()
            ->where('status', 'active')
            ->where('price', '>', 0)
            ->where(fn (Builder $q) => $q->where('is_age_gated', false)->orWhereNull('is_age_gated'))
            ->whereHas('category', function (Builder $cq): void {
                $cq->where('active', true)
                    ->where(fn (Builder $age) => $age->where('age_gated', false)->orWhereNull('age_gated'))
                    ->where('slug', '!=', 'adult');
            })
            ->where(function (Builder $q): void {
                $q->where('stock', '>', 0)
                    ->orWhereHas('variants', fn (Builder $vq) => $vq->where('status', 'active')->where('stock', '>', 0));
            });

        $driver = $query->getConnection()->getDriverName();
        $castType = in_array($driver, ['mysql', 'mariadb'], true) ? 'CHAR' : 'TEXT';

        return $query->where(function (Builder $q) use ($castType): void {
            $q->whereHas('productImages')
                ->orWhere(function (Builder $imgQ) use ($castType): void {
                    $imgQ->whereNotNull('images')
                        ->whereRaw("CAST(images AS {$castType}) NOT IN ('', '[]', 'null')");
                });
        });
    }

    /**
     * @param  list<int>  $productIds
     * @return array{orders: array<int, int>, favorites: array<int, int>, carts: array<int, int>}
     */
    private function customerSignals(array $productIds): array
    {
        if ($productIds === []) {
            return ['orders' => [], 'favorites' => [], 'carts' => []];
        }

        $orders = OrderItem::query()
            ->selectRaw('product_id, COUNT(*) as cnt')
            ->whereIn('product_id', $productIds)
            ->groupBy('product_id')
            ->pluck('cnt', 'product_id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $favorites = Favorite::query()
            ->selectRaw('product_id, COUNT(*) as cnt')
            ->whereIn('product_id', $productIds)
            ->groupBy('product_id')
            ->pluck('cnt', 'product_id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $carts = CartEvent::query()
            ->selectRaw('product_id, COUNT(*) as cnt')
            ->where('event_type', 'add')
            ->whereIn('product_id', $productIds)
            ->groupBy('product_id')
            ->pluck('cnt', 'product_id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        return [
            'orders' => $orders,
            'favorites' => $favorites,
            'carts' => $carts,
        ];
    }

    /** @param  array<string, mixed>  $payload */
    private function persistSelection(array $payload): void
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $entry = ContentEntry::query()->where('slug', self::CONTENT_SLUG)->first();

        if ($entry) {
            $entry->forceFill([
                'title' => 'AI Top Picks',
                'body' => $encoded,
                'status' => 'published',
                'published_at' => $entry->published_at ?? now(),
            ])->save();
        } else {
            ContentEntry::query()->create([
                'slug' => self::CONTENT_SLUG,
                'title' => 'AI Top Picks',
                'channel' => 'web',
                'locale' => 'en',
                'body' => $encoded,
                'status' => 'published',
                'published_at' => now(),
            ]);
        }

        $this->catalogCache->invalidateProducts();
    }

    /** @return list<string> */
    private function models(): array
    {
        $models = config('ai.openrouter.product_content_models', []);
        if (! is_array($models) || $models === []) {
            $models = config('ai.openrouter.recategorize_models', []);
        }

        return array_values(array_filter(array_map('trim', is_array($models) ? $models : [])));
    }

    /**
     * @return array{model: string, data: array<string, mixed>}
     */
    private function callOpenRouterJson(string $systemPrompt, string $userPrompt, int $maxTokens = 1800, float $temperature = 0.2): array
    {
        $models = $this->models();
        if ($models === []) {
            throw new UnexpectedValueException('No OpenRouter models configured for AI Top Picks.');
        }

        $timeout = max(10, (int) config('ai.openrouter.recategorize_timeout', 45));
        $lastError = null;

        foreach ($models as $model) {
            $body = [
                'model' => $model,
                'max_tokens' => $maxTokens,
                'temperature' => $temperature,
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

                    return [
                        'model' => $model,
                        'data' => $decoded,
                    ];
                } catch (ConnectionException|JsonException $exception) {
                    $lastError = "OpenRouter ({$model}) error: {$exception->getMessage()}";
                    break;
                }
            }
        }

        throw new UnexpectedValueException($lastError ?? 'AI Top Picks provider is unavailable.');
    }

    /** @return array<string, mixed> */
    private function parseJsonResponse(mixed $content): array
    {
        if (! is_string($content) || trim($content) === '') {
            throw new JsonException('Empty AI response.');
        }

        $trimmed = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($content)));

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return $decoded;
            }
        } catch (JsonException) {
            // Fall through to extract outermost JSON object.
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
}
