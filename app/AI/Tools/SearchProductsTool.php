<?php

namespace App\AI\Tools;

use App\AI\Contracts\Tool;
use App\AI\Data\ToolContext;
use App\AI\Support\AiProductSanitizer;
use App\Models\Analytics\CartEvent;
use App\Models\Cart\CartItem;
use App\Models\Cart\Favorite;
use App\Models\Order\OrderItem;
use App\Models\Product\Product;
use App\Services\Catalog\ProductSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class SearchProductsTool implements Tool
{
    private readonly ProductSearchService $search;

    public function __construct(?ProductSearchService $search = null)
    {
        $this->search = $search ?? new ProductSearchService;
    }

    public function getName(): string
    {
        return 'search_products';
    }

    public function getDefinition(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'Unified smart product search returning { total_matches, remaining_matches, returned_count, offset, limit, has_more, next_offset, products } ranked by fuzzy/full-text relevance (name, description, brand, category, subcategory, specs, variants) blended with popularity and the user\'s personal history. Choose `limit` from 1 to 100 (default 25) based on query breadth (e.g. 40-100 for broad/diverse categories like smartphones, laptops, shoes, or fragrances; 15-25 for specific model searches). For follow-ups ("find more", "more", "other options"), pass `exclude_product_ids` with all previously shown product IDs (and `offset` if needed) so you return genuinely new products. Review candidates carefully and recommend the best 3 (maximum 5). Always end your final reply with [[PRODUCT_IDS:id1,id2,id3]] matching every product listed in your reply 1-for-1 in exact order, or [[PRODUCT_IDS:none]] if asking a clarifying question.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Keyword(s) matching product name, description, brand, category, specifications, or variants. Fuzzy matching handles typos and partial names.'],
                    'category' => ['type' => 'string', 'description' => 'Category or subcategory name or slug (e.g. "smartphones", "fashion", "wigs")'],
                    'brand' => ['type' => 'string', 'description' => 'Brand name (e.g. "Apple", "Samsung", "JBL", "Nike")'],
                    'min_price' => ['type' => 'number', 'description' => 'Minimum price in NGN'],
                    'max_price' => ['type' => 'number', 'description' => 'Maximum price in NGN'],
                    'specification' => ['type' => 'string', 'description' => 'Specification name or value (e.g. "256GB", "OLED", "cotton", "5000mAh")'],
                    'variant' => ['type' => 'string', 'description' => 'Variant attribute (e.g. color like "black", size like "XL" or "42", storage like "128GB")'],
                    'in_stock_only' => ['type' => 'boolean', 'description' => 'Only include currently available products (default true)'],
                    'sort' => [
                        'type' => 'string',
                        'enum' => ['relevance', 'price_asc', 'price_desc', 'rating', 'newest'],
                        'description' => 'Sort order for results (default "relevance" blends fuzzy match with popularity and user history)',
                    ],
                    'limit' => ['type' => 'integer', 'description' => 'Maximum number of candidates to return for review (1-100, default 25)'],
                    'offset' => ['type' => 'integer', 'description' => 'Number of ranked candidates to skip for pagination (0-500, default 0)'],
                    'exclude_product_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer'],
                        'description' => 'Product IDs already shown earlier in this conversation to exclude so follow-up searches return fresh options.',
                    ],
                ],
                'required' => [],
            ],
        ];
    }

    public function execute(array $arguments, ToolContext $context): mixed
    {
        $inStockOnly = array_key_exists('in_stock_only', $arguments)
            ? (bool) $arguments['in_stock_only']
            : true;

        $limit = min(max((int) ($arguments['limit'] ?? 25), 1), 100);
        $offset = min(max((int) ($arguments['offset'] ?? 0), 0), 500);
        $excludeIds = array_slice(
            array_values(array_unique(array_filter(
                array_map('intval', is_array($arguments['exclude_product_ids'] ?? null) ? $arguments['exclude_product_ids'] : []),
                static fn (int $id): bool => $id > 0,
            ))),
            0,
            200,
        );
        $sort = (string) ($arguments['sort'] ?? 'relevance');

        $query = Product::query()
            ->where('status', 'active')
            ->with([
                'category:id,name,slug',
                'subcategory:id,name,slug',
                'productImages',
                'specifications:id,product_id,group,name,value',
                'variants' => fn ($q) => $q->where('status', 'active')->select('id', 'product_id', 'sku', 'attributes', 'price', 'compare_at_price', 'stock', 'status'),
            ]);
        $driver = $query->getConnection()->getDriverName();
        $castType = in_array($driver, ['mysql', 'mariadb'], true) ? 'CHAR' : 'TEXT';
        $likeOp = $this->likeOperator($query);

        if ($inStockOnly) {
            $query->where(function (Builder $q): void {
                $q->where('stock', '>', 0)
                    ->orWhereHas('variants', fn (Builder $vq) => $vq->where('status', 'active')->where('stock', '>', 0));
            });
        }

        if (! empty($arguments['category'])) {
            $cat = trim((string) $arguments['category']);
            $query->where(function (Builder $q) use ($cat, $likeOp): void {
                $q->whereHas('category', function (Builder $cq) use ($cat, $likeOp): void {
                    $cq->where(function (Builder $inner) use ($cat, $likeOp): void {
                        $this->search->applyCategorySearch($inner, $cat, applyRelevanceOrder: false);
                        $inner->orWhere('slug', $likeOp, "%{$cat}%");
                    });
                })->orWhereHas('subcategory', function (Builder $sq) use ($cat, $likeOp): void {
                    $sq->where(function (Builder $inner) use ($cat, $likeOp): void {
                        $this->search->applyCategorySearch($inner, $cat, applyRelevanceOrder: false);
                        $inner->orWhere('slug', $likeOp, "%{$cat}%");
                    });
                });
            });
        }

        if (! empty($arguments['brand'])) {
            $this->search->applyBrandSearch($query, trim((string) $arguments['brand']));
        }

        if (isset($arguments['min_price']) && is_numeric($arguments['min_price'])) {
            $minPrice = (float) $arguments['min_price'];
            $query->where(function (Builder $q) use ($minPrice): void {
                $q->where('price', '>=', $minPrice)
                    ->orWhereHas('variants', fn (Builder $vq) => $vq->where('status', 'active')->whereNotNull('price')->where('price', '>=', $minPrice));
            });
        }

        if (isset($arguments['max_price']) && is_numeric($arguments['max_price'])) {
            $maxPrice = (float) $arguments['max_price'];
            $query->where(function (Builder $q) use ($maxPrice): void {
                $q->where('price', '<=', $maxPrice)
                    ->orWhereHas('variants', fn (Builder $vq) => $vq->where('status', 'active')->whereNotNull('price')->where('price', '<=', $maxPrice));
            });
        }

        if (! empty($arguments['specification'])) {
            $spec = trim((string) $arguments['specification']);
            $query->whereHas('specifications', function (Builder $sq) use ($spec, $likeOp): void {
                $sq->where(function (Builder $inner) use ($spec, $likeOp): void {
                    $inner->where('name', $likeOp, "%{$spec}%")
                        ->orWhere('value', $likeOp, "%{$spec}%")
                        ->orWhere('group', $likeOp, "%{$spec}%");
                });
            });
        }

        if (! empty($arguments['variant'])) {
            $variant = trim((string) $arguments['variant']);
            $query->whereHas('variants', function (Builder $vq) use ($variant, $inStockOnly, $castType, $likeOp): void {
                $vq->where('status', 'active')
                    ->when($inStockOnly, fn (Builder $sq) => $sq->where('stock', '>', 0))
                    ->where(function (Builder $mq) use ($variant, $castType, $likeOp): void {
                        $mq->where('sku', $likeOp, "%{$variant}%")
                            ->orWhereRaw("LOWER(CAST(attributes AS {$castType})) LIKE ?", ['%'.mb_strtolower($variant).'%']);
                    });
            });
        }

        $rawQuery = ! empty($arguments['query']) ? trim((string) $arguments['query']) : '';

        if ($rawQuery !== '') {
            $lowerQuery = mb_strtolower($rawQuery);
            $query->where(function (Builder $q) use ($rawQuery, $lowerQuery, $castType, $likeOp): void {
                $this->search->applyProductSearch($q, $rawQuery, includeAdminFields: false, applyRelevanceOrder: false);
                $q->orWhereHas('category', fn (Builder $cq) => $this->search->applyCategorySearch($cq, $rawQuery, applyRelevanceOrder: false))
                    ->orWhereHas('subcategory', fn (Builder $sq) => $this->search->applyCategorySearch($sq, $rawQuery, applyRelevanceOrder: false))
                    ->orWhereHas('specifications', function (Builder $spq) use ($rawQuery, $likeOp): void {
                        $spq->where(function (Builder $inner) use ($rawQuery, $likeOp): void {
                            $inner->where('name', $likeOp, "%{$rawQuery}%")
                                ->orWhere('value', $likeOp, "%{$rawQuery}%");
                        });
                    })
                    ->orWhereHas('variants', function (Builder $vq) use ($rawQuery, $lowerQuery, $castType, $likeOp): void {
                        $vq->where('status', 'active')
                            ->where(function (Builder $vm) use ($rawQuery, $lowerQuery, $castType, $likeOp): void {
                                $vm->where('sku', $likeOp, "%{$rawQuery}%")
                                    ->orWhereRaw("LOWER(CAST(attributes AS {$castType})) LIKE ?", ["%{$lowerQuery}%"]);
                            });
                    });
            });
        }

        $baseQueryForExcludeCount = $excludeIds !== [] ? (clone $query) : null;
        if ($excludeIds !== []) {
            $query->whereNotIn('products.id', $excludeIds);
        }

        $columns = [
            'id', 'name', 'slug', 'brand', 'description', 'price', 'compare_at_price',
            'discount_starts_at', 'discount_ends_at', 'is_featured', 'is_bestseller',
            'stock', 'average_rating', 'review_count', 'category_id', 'subcategory_id', 'images',
        ];
        $selectColumns = array_merge($columns, [DB::raw('COUNT(*) OVER() as __remaining_matches')]);

        $isExplicitSort = in_array($sort, ['price_asc', 'price_desc', 'rating', 'newest'], true);

        if ($isExplicitSort) {
            match ($sort) {
                'price_asc' => $query->orderBy('price'),
                'price_desc' => $query->orderByDesc('price'),
                'rating' => $query->orderByDesc('average_rating')->orderByDesc('review_count'),
                'newest' => $query->latest('id'),
            };
            $fetchSize = min(250, $offset + $limit + 40);
            $candidates = $query->limit($fetchSize)->get($selectColumns);
        } else {
            if ($rawQuery !== '') {
                $this->search->applyProductRelevanceOrder($query, $rawQuery, includeAdminFields: false);
            }

            $query->orderByDesc('is_featured')
                ->orderByDesc('is_bestseller')
                ->orderByDesc('average_rating')
                ->latest('id');

            $fetchSize = max(100, min(250, $offset + ($limit * 2)));
            $candidates = $query->limit($fetchSize)->get($selectColumns);
        }

        $remainingMatches = $candidates->isNotEmpty()
            ? (int) ($candidates->first()->getAttribute('__remaining_matches') ?? $candidates->count())
            : 0;

        if ($excludeIds !== [] && $baseQueryForExcludeCount !== null) {
            $excludedMatchedCount = $baseQueryForExcludeCount->whereIn('products.id', $excludeIds)->count();
            $totalMatches = $remainingMatches + $excludedMatchedCount;
        } else {
            $totalMatches = $remainingMatches;
        }

        if ($candidates->isEmpty()) {
            return [
                'total_matches' => $totalMatches,
                'remaining_matches' => 0,
                'returned_count' => 0,
                'offset' => $offset,
                'limit' => $limit,
                'has_more' => false,
                'next_offset' => null,
                'products' => [],
            ];
        }

        $candidateIds = $candidates->pluck('id')->all();

        // Compute popularity and personalization signals in bulk.
        $soldMap = OrderItem::selectRaw('product_id, COUNT(*) as cnt')
            ->whereIn('product_id', $candidateIds)
            ->groupBy('product_id')
            ->pluck('cnt', 'product_id')
            ->toArray();

        $cartMap = CartEvent::selectRaw('product_id, COUNT(*) as cnt')
            ->where('event_type', 'add')
            ->whereIn('product_id', $candidateIds)
            ->groupBy('product_id')
            ->pluck('cnt', 'product_id')
            ->toArray();

        $favMap = Favorite::selectRaw('product_id, COUNT(*) as cnt')
            ->whereIn('product_id', $candidateIds)
            ->groupBy('product_id')
            ->pluck('cnt', 'product_id')
            ->toArray();

        $historyLookup = [];
        if ($context->userId !== null) {
            $recentOrdered = OrderItem::whereHas('order', fn ($q) => $q->where('user_id', $context->userId))
                ->whereIn('product_id', $candidateIds)
                ->orderByDesc('created_at')
                ->limit(25)
                ->pluck('product_id')
                ->toArray();

            $recentFavoured = Favorite::where('user_id', $context->userId)
                ->whereIn('product_id', $candidateIds)
                ->orderByDesc('created_at')
                ->limit(25)
                ->pluck('product_id')
                ->toArray();

            $recentCarted = CartItem::whereHas('cart', fn ($q) => $q->where('user_id', $context->userId))
                ->whereIn('product_id', $candidateIds)
                ->orderByDesc('created_at')
                ->limit(25)
                ->pluck('product_id')
                ->toArray();

            foreach (array_unique(array_merge($recentOrdered, $recentFavoured, $recentCarted)) as $hid) {
                $historyLookup[(int) $hid] = true;
            }
        }

        if (! $isExplicitSort) {
            $totalCandidates = $candidates->count();
            $scored = $candidates->values()->map(function (Product $p, int $idx) use (
                $totalCandidates,
                $soldMap,
                $cartMap,
                $favMap,
                $historyLookup,
            ): array {
                // Higher relevance rank from SQL gets a strong baseline so fuzzy/exact matches stay on top.
                $relevanceBoost = ($totalCandidates - $idx) * 2.0;
                $historyBoost = isset($historyLookup[$p->id]) ? 20.0 : 0.0;
                $orderBoost = min(25.0, (float) ($soldMap[$p->id] ?? 0) * 5.0);
                $favBoost = min(10.0, (float) ($favMap[$p->id] ?? 0) * 2.0);
                $cartBoost = min(8.0, (float) ($cartMap[$p->id] ?? 0) * 1.0);
                $metaBoost = ($p->is_featured ? 6.0 : 0.0)
                    + ($p->is_bestseller ? 6.0 : 0.0)
                    + ((float) $p->average_rating * 1.5);

                return [
                    'product' => $p,
                    'score' => $relevanceBoost + $historyBoost + $orderBoost + $favBoost + $cartBoost + $metaBoost,
                ];
            });

            $orderedProducts = $scored
                ->sortByDesc('score')
                ->pluck('product')
                ->values();
        } else {
            $orderedProducts = $candidates->values();
        }

        // Collapse near-identical catalog duplicates while preserving rank order
        // (and preferring a listing that has an image when the top duplicate lacks one).
        $dedupedList = [];
        $keyToIndex = [];
        foreach ($orderedProducts as $candidate) {
            $key = AiProductSanitizer::listingDedupeKey(
                (string) $candidate->name,
                $candidate->brand,
                (float) $candidate->effectivePrice(),
                (int) $candidate->id,
            );

            if (isset($keyToIndex[$key])) {
                $idx = $keyToIndex[$key];
                if ($this->primaryImageUrl($dedupedList[$idx]) === null && $this->primaryImageUrl($candidate) !== null) {
                    $dedupedList[$idx] = $candidate;
                }

                continue;
            }

            $keyToIndex[$key] = count($dedupedList);
            $dedupedList[] = $candidate;
        }

        $deduped = collect($dedupedList);
        $products = $deduped->slice($offset, $limit)->values();
        $returnedCount = $products->count();
        $sqlExhausted = $candidates->count() < $fetchSize;
        $hasMore = $sqlExhausted
            ? (($offset + $returnedCount) < $deduped->count())
            : (($offset + $returnedCount) < $remainingMatches);
        $nextOffset = $hasMore ? ($offset + $returnedCount) : null;

        // Compact per-item payloads dynamically when Elo fetches large candidate pools.
        $descLimit = $limit > 60 ? 75 : ($limit > 30 ? 120 : 200);
        $specLimit = $limit > 60 ? 2 : ($limit > 30 ? 3 : 6);
        $variantLimit = $limit > 60 ? 2 : ($limit > 30 ? 4 : 8);

        return [
            'total_matches' => $totalMatches,
            'remaining_matches' => $remainingMatches,
            'returned_count' => $returnedCount,
            'offset' => $offset,
            'limit' => $limit,
            'has_more' => $hasMore,
            'next_offset' => $nextOffset,
            'products' => $products->map(fn (Product $p): array => [
                'id' => $p->id,
                'name' => $p->name,
                'slug' => $p->slug,
                'brand' => $p->brand,
                'price' => (float) $p->effectivePrice(),
                'compare_at_price' => $p->effectiveCompareAtPrice() !== null ? (float) $p->effectiveCompareAtPrice() : null,
                'discount_percentage' => $p->discountPercentage(),
                'in_stock' => (int) $p->stock > 0 || $p->variants->contains(fn ($v): bool => (int) $v->stock > 0),
                'average_rating' => (float) $p->average_rating,
                'review_count' => (int) ($p->review_count ?? 0),
                'category' => $p->category?->name,
                'subcategory' => $p->subcategory?->name,
                'image_url' => $this->primaryImageUrl($p),
                'description_excerpt' => AiProductSanitizer::cleanDescription($p->description, $descLimit),
                'specifications' => AiProductSanitizer::filterSpecifications($p->specifications, includeGroup: false, limit: $specLimit),
                'variants' => AiProductSanitizer::mapVariants($p, $variantLimit),
                'signals' => [
                    'popular' => (bool) ($p->is_bestseller || ($soldMap[$p->id] ?? 0) > 0),
                    'in_user_history' => isset($historyLookup[$p->id]),
                ],
            ])->all(),
        ];
    }

    private function likeOperator(Builder $query): string
    {
        return $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }

    private function primaryImageUrl(Product $product): ?string
    {
        $firstRelationImage = $product->productImages->first()?->path;
        if (is_string($firstRelationImage) && $firstRelationImage !== '') {
            return $firstRelationImage;
        }

        $firstArrayImage = is_array($product->images) ? ($product->images[0] ?? null) : null;
        if (is_string($firstArrayImage) && $firstArrayImage !== '') {
            return $firstArrayImage;
        }

        if (is_array($firstArrayImage)) {
            $candidate = $firstArrayImage['url'] ?? $firstArrayImage['path'] ?? null;

            return is_string($candidate) && $candidate !== '' ? $candidate : null;
        }

        return null;
    }
}
