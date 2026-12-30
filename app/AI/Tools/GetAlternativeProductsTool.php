<?php

namespace App\AI\Tools;

use App\AI\Contracts\Tool;
use App\AI\Data\ToolContext;
use App\AI\Support\AiProductSanitizer;
use App\Models\Product\Product;
use Illuminate\Database\Eloquent\Builder;

class GetAlternativeProductsTool implements Tool
{
    public function getName(): string
    {
        return 'get_alternative_products';
    }

    public function getDefinition(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'Get alternative or similar active in-stock products in the same category/subcategory as the given product, deduplicated against near-identical listings.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'product_id' => ['type' => 'integer', 'description' => 'The product ID to find alternatives for'],
                    'limit' => ['type' => 'integer', 'description' => 'Maximum number of alternatives to return (1-20, default 8)'],
                    'exclude_product_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer'],
                        'description' => 'Product IDs already shown earlier in this conversation to exclude.',
                    ],
                ],
                'required' => ['product_id'],
            ],
        ];
    }

    public function execute(array $arguments, ToolContext $context): mixed
    {
        $product = Product::where('status', 'active')->find((int) $arguments['product_id']);

        if (! $product) {
            return ['error' => 'Product not found'];
        }

        $limit = min(max((int) ($arguments['limit'] ?? 8), 1), 20);
        $excludeIds = array_slice(
            array_values(array_unique(array_filter(
                array_map('intval', is_array($arguments['exclude_product_ids'] ?? null) ? $arguments['exclude_product_ids'] : []),
                static fn (int $id): bool => $id > 0,
            ))),
            0,
            200,
        );

        $query = Product::query()
            ->where('category_id', $product->category_id)
            ->where('status', 'active')
            ->where('id', '!=', $product->id)
            ->where(function (Builder $q): void {
                $q->where('stock', '>', 0)
                    ->orWhereHas('variants', fn (Builder $vq) => $vq->where('status', 'active')->where('stock', '>', 0));
            })
            ->with([
                'category:id,name',
                'subcategory:id,name',
                'productImages',
                'variants' => fn ($q) => $q->where('status', 'active')->select('id', 'product_id', 'stock', 'status'),
            ]);

        if ($excludeIds !== []) {
            $query->whereNotIn('products.id', $excludeIds);
        }

        $totalMatches = (clone $query)->count();

        if ($product->subcategory_id !== null) {
            $query->orderByRaw('CASE WHEN subcategory_id = ? THEN 0 ELSE 1 END', [$product->subcategory_id]);
        }

        $candidates = $query
            ->orderByDesc('is_bestseller')
            ->orderByDesc('average_rating')
            ->latest('id')
            ->limit(min(80, $limit * 4))
            ->get([
                'id', 'name', 'slug', 'brand', 'description', 'price', 'compare_at_price',
                'discount_starts_at', 'discount_ends_at', 'stock', 'average_rating',
                'review_count', 'category_id', 'subcategory_id', 'images',
            ]);

        $deduped = [];
        $keyToIndex = [];
        foreach ($candidates as $candidate) {
            $key = AiProductSanitizer::listingDedupeKey(
                (string) $candidate->name,
                $candidate->brand,
                (float) $candidate->effectivePrice(),
                (int) $candidate->id,
            );
            $image = $this->primaryImageUrl($candidate);

            if (isset($keyToIndex[$key])) {
                $idx = $keyToIndex[$key];
                if ($this->primaryImageUrl($deduped[$idx]) === null && $image !== null) {
                    $deduped[$idx] = $candidate;
                }

                continue;
            }

            $keyToIndex[$key] = count($deduped);
            $deduped[] = $candidate;
        }

        $selected = array_slice($deduped, 0, $limit);

        $products = array_map(fn (Product $p): array => [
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
            'description_excerpt' => AiProductSanitizer::cleanDescription($p->description, 160),
        ], $selected);

        return [
            'total_matches' => $totalMatches,
            'returned_count' => count($products),
            'products' => $products,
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
