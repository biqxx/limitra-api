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

class GetProductRecommendationsTool implements Tool
{
    private readonly ProductSearchService $search;

    public function __construct(?ProductSearchService $search = null)
    {
        $this->search = $search ?? new ProductSearchService;
    }

    public function getName(): string
    {
        return 'get_product_recommendations';
    }

    public function getDefinition(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'Fetch up to 25 recommended products for a given keyword, ranked by sales, cart activity, favourites, and the user\'s personal history. Use this whenever a user asks about any product type. Return the results to ask the user a clarifying question, then recommend the best 5.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'The product keyword the user mentioned (e.g. "phone", "laptop", "shoes").',
                    ],
                ],
                'required' => ['query'],
            ],
        ];
    }

    public function execute(array $arguments, ToolContext $context): mixed
    {
        $query = trim((string) ($arguments['query'] ?? ''));
        $userId = $context->userId;

        if ($query === '') {
            return [
                'products' => [],
                'message' => 'Please provide a product keyword to search for.',
            ];
        }

        // ── 1. Candidate products matching fuzzy product/category search ──────
        $candidateQuery = Product::query()
            ->where('status', 'active')
            ->where(function (Builder $q): void {
                $q->where('stock', '>', 0)
                    ->orWhereHas('variants', fn (Builder $vq) => $vq->where('status', 'active')->where('stock', '>', 0));
            })
            ->where(function (Builder $q) use ($query): void {
                $this->search->applyProductSearch($q, $query, includeAdminFields: false, applyRelevanceOrder: false);
                $q->orWhereHas('category', fn (Builder $cq) => $this->search->applyCategorySearch($cq, $query, applyRelevanceOrder: false))
                    ->orWhereHas('subcategory', fn (Builder $sq) => $this->search->applyCategorySearch($sq, $query, applyRelevanceOrder: false));
            });

        $candidateIds = $this->search->applyProductRelevanceOrder($candidateQuery, $query, includeAdminFields: false)
            ->orderByDesc('is_featured')
            ->orderByDesc('is_bestseller')
            ->orderByDesc('average_rating')
            ->latest('id')
            ->limit(100)
            ->pluck('id')
            ->toArray();

        if (empty($candidateIds)) {
            return [
                'products' => [],
                'message' => "No in-stock products found matching '{$query}'.",
            ];
        }

        // ── 2. Top 25 most sold (order_items) ─────────────────────────────────
        $soldMap = OrderItem::selectRaw('product_id, COUNT(*) as cnt')
            ->whereIn('product_id', $candidateIds)
            ->groupBy('product_id')
            ->orderByDesc('cnt')
            ->limit(25)
            ->pluck('cnt', 'product_id')
            ->toArray();

        // ── 3. Top 25 most added to cart (cart_events) ────────────────────────
        $cartMap = CartEvent::selectRaw('product_id, COUNT(*) as cnt')
            ->where('event_type', 'add')
            ->whereIn('product_id', $candidateIds)
            ->groupBy('product_id')
            ->orderByDesc('cnt')
            ->limit(25)
            ->pluck('cnt', 'product_id')
            ->toArray();

        // ── 4. Top 25 most favourited ─────────────────────────────────────────
        $favMap = Favorite::selectRaw('product_id, COUNT(*) as cnt')
            ->whereIn('product_id', $candidateIds)
            ->groupBy('product_id')
            ->orderByDesc('cnt')
            ->limit(25)
            ->pluck('cnt', 'product_id')
            ->toArray();

        // ── 5. Personalised history (user's orders + favourites + cart) ───────
        $historyIds = [];

        if ($userId) {
            $recentOrdered = OrderItem::whereHas('order', fn ($q) => $q->where('user_id', $userId))
                ->whereIn('product_id', $candidateIds)
                ->orderByDesc('created_at')
                ->limit(25)
                ->pluck('product_id')
                ->toArray();

            $recentFavoured = Favorite::where('user_id', $userId)
                ->whereIn('product_id', $candidateIds)
                ->orderByDesc('created_at')
                ->limit(25)
                ->pluck('product_id')
                ->toArray();

            $recentCarted = CartItem::whereHas('cart', fn ($q) => $q->where('user_id', $userId))
                ->whereIn('product_id', $candidateIds)
                ->orderByDesc('created_at')
                ->limit(25)
                ->pluck('product_id')
                ->toArray();

            $historyIds = array_values(array_unique(
                array_merge($recentOrdered, $recentFavoured, $recentCarted)
            ));
        }

        // ── 6. Union personalised history, top relevance matches, and signals ─
        $union = array_slice(
            array_values(array_unique(array_merge(
                $historyIds,
                array_slice($candidateIds, 0, 15),
                array_keys($soldMap),
                array_keys($cartMap),
                array_keys($favMap),
                $candidateIds,
            ))),
            0, 25
        );

        // ── 7. Fetch full product details ─────────────────────────────────────
        $productsById = Product::with(['category:id,name,slug', 'subcategory:id,name,slug', 'productImages'])
            ->where('status', 'active')
            ->whereIn('id', $union)
            ->get()
            ->keyBy('id');

        $orderedProducts = collect($union)
            ->map(fn (int $id): ?Product => $productsById->get($id))
            ->filter()
            ->values();

        // ── 8. Build response with signals ────────────────────────────────────
        return [
            'total_found' => $orderedProducts->count(),
            'products' => $orderedProducts->map(fn (Product $p): array => [
                'id' => $p->id,
                'name' => $p->name,
                'slug' => $p->slug,
                'brand' => $p->brand,
                'price' => (float) $p->effectivePrice(),
                'compare_at_price' => $p->effectiveCompareAtPrice() !== null ? (float) $p->effectiveCompareAtPrice() : null,
                'stock' => (int) $p->stock,
                'category' => $p->category?->name,
                'subcategory' => $p->subcategory?->name,
                'image_url' => $this->primaryImageUrl($p),
                'signals' => [
                    'order_count' => $soldMap[$p->id] ?? 0,
                    'cart_count' => $cartMap[$p->id] ?? 0,
                    'favourite_count' => $favMap[$p->id] ?? 0,
                    'in_user_history' => in_array($p->id, $historyIds),
                ],
            ])->toArray(),
        ];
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
