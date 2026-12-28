<?php

namespace App\AI\Tools;

use App\AI\Contracts\Tool;
use App\AI\Data\ToolContext;
use App\Models\Analytics\CartEvent;
use App\Models\Cart\CartItem;
use App\Models\Cart\Favorite;
use App\Models\Order\OrderItem;
use App\Models\Product\Product;
use App\Services\Catalog\ProductSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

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
            'description' => 'Unified smart product search returning up to 25 best-matching active products ranked by fuzzy/full-text relevance (name, description, brand, SKU, category, subcategory, specs, variants) blended with sales, cart/favourite popularity, and the user\'s personal history. Call once, review the 25 candidates carefully, and recommend the best 3 (maximum 5) to the customer. Always end your final reply with [[PRODUCT_IDS:id1,id2,id3]] (prefer 3, max 5) or [[PRODUCT_IDS:none]] if asking a clarifying question.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Keyword(s) matching product name, description, brand, SKU, category, specifications, or variants. Fuzzy matching handles typos and partial names.'],
                    'category' => ['type' => 'string', 'description' => 'Category or subcategory name or slug (e.g. "smartphones", "fashion", "wigs")'],
                    'brand' => ['type' => 'string', 'description' => 'Brand name (e.g. "Apple", "Samsung", "JBL", "Nike")'],
                    'min_price' => ['type' => 'number', 'description' => 'Minimum price in NGN'],
                    'max_price' => ['type' => 'number', 'description' => 'Maximum price in NGN'],
                    'specification' => ['type' => 'string', 'description' => 'Specification name or value (e.g. "256GB", "OLED", "cotton", "5000mAh")'],
                    'variant' => ['type' => 'string', 'description' => 'Variant attribute or SKU (e.g. color like "black", size like "XL" or "42", storage like "128GB")'],
                    'in_stock_only' => ['type' => 'boolean', 'description' => 'Only include products/variants with available stock (default true)'],
                    'sort' => [
                        'type' => 'string',
                        'enum' => ['relevance', 'price_asc', 'price_desc', 'rating', 'newest'],
                        'description' => 'Sort order for results (default "relevance" blends fuzzy match with popularity and user history)',
                    ],
                    'limit' => ['type' => 'integer', 'description' => 'Maximum number of candidates to return for review (1-25, default 25)'],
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

        $limit = min(max((int) ($arguments['limit'] ?? 25), 1), 25);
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

        $columns = [
            'id', 'name', 'slug', 'brand', 'description', 'price', 'compare_at_price',
            'discount_starts_at', 'discount_ends_at', 'is_featured', 'is_bestseller',
            'stock', 'average_rating', 'review_count', 'category_id', 'subcategory_id', 'images',
        ];

        $isExplicitSort = in_array($sort, ['price_asc', 'price_desc', 'rating', 'newest'], true);

        if ($isExplicitSort) {
            match ($sort) {
                'price_asc' => $query->orderBy('price'),
                'price_desc' => $query->orderByDesc('price'),
                'rating' => $query->orderByDesc('average_rating')->orderByDesc('review_count'),
                'newest' => $query->latest('id'),
            };
            $candidates = $query->limit($limit)->get($columns);
        } else {
            if ($rawQuery !== '') {
                $this->search->applyProductRelevanceOrder($query, $rawQuery, includeAdminFields: false);
            }

            $query->orderByDesc('is_featured')
                ->orderByDesc('is_bestseller')
                ->orderByDesc('average_rating')
                ->latest('id');

            $candidates = $query->limit(100)->get($columns);
        }

        if ($candidates->isEmpty()) {
            return [];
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

            $products = $scored
                ->sortByDesc('score')
                ->take($limit)
                ->pluck('product')
                ->values();
        } else {
            $products = $candidates->take($limit)->values();
        }

        return $products->map(fn (Product $p): array => [
            'id' => $p->id,
            'name' => $p->name,
            'slug' => $p->slug,
            'brand' => $p->brand,
            'price' => (float) $p->effectivePrice(),
            'compare_at_price' => $p->effectiveCompareAtPrice() !== null ? (float) $p->effectiveCompareAtPrice() : null,
            'discount_percentage' => $p->discountPercentage(),
            'stock' => (int) $p->stock,
            'average_rating' => (float) $p->average_rating,
            'review_count' => (int) ($p->review_count ?? 0),
            'category' => $p->category?->name,
            'subcategory' => $p->subcategory?->name,
            'image_url' => $this->primaryImageUrl($p),
            'description_excerpt' => $this->descriptionExcerpt($p->description),
            'specifications' => $p->specifications->take(6)->map(fn ($s): array => [
                'name' => $s->name,
                'value' => $s->value,
            ])->values()->all(),
            'variants' => $p->variants->take(8)->map(fn ($v): array => [
                'id' => $v->id,
                'sku' => $v->sku,
                'attributes' => $v->attributes,
                'price' => (float) $v->effectivePrice($p),
                'compare_at_price' => $v->effectiveCompareAtPrice($p) !== null ? (float) $v->effectiveCompareAtPrice($p) : null,
                'stock' => (int) $v->stock,
            ])->values()->all(),
            'signals' => [
                'order_count' => (int) ($soldMap[$p->id] ?? 0),
                'cart_count' => (int) ($cartMap[$p->id] ?? 0),
                'favourite_count' => (int) ($favMap[$p->id] ?? 0),
                'in_user_history' => isset($historyLookup[$p->id]),
            ],
        ])->all();
    }

    private function descriptionExcerpt(?string $description): ?string
    {
        if (! is_string($description) || trim($description) === '') {
            return null;
        }

        $clean = trim((string) preg_replace('/\s+/u', ' ', strip_tags($description)));

        return $clean === '' ? null : Str::limit($clean, 220);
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
