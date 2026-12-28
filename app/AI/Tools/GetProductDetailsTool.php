<?php

namespace App\AI\Tools;

use App\AI\Contracts\Tool;
use App\AI\Data\ToolContext;
use App\Models\Product\Product;

class GetProductDetailsTool implements Tool
{
    public function getName(): string
    {
        return 'get_product_details';
    }

    public function getDefinition(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'Get full details of a specific product by its ID, including description, effective price, compare-at price, stock, category, specifications, and active variants.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'product_id' => ['type' => 'integer', 'description' => 'The product ID'],
                ],
                'required' => ['product_id'],
            ],
        ];
    }

    public function execute(array $arguments, ToolContext $context): mixed
    {
        $product = Product::query()
            ->with([
                'category:id,name,slug',
                'subcategory:id,name,slug',
                'productImages',
                'specifications:id,product_id,group,name,value',
                'variants' => fn ($q) => $q->where('status', 'active')->select('id', 'product_id', 'sku', 'attributes', 'price', 'compare_at_price', 'stock', 'status'),
            ])
            ->where('status', 'active')
            ->find((int) ($arguments['product_id'] ?? 0));

        if (! $product) {
            return ['error' => 'Product not found'];
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'brand' => $product->brand,
            'description' => $product->description,
            'price' => (float) $product->effectivePrice(),
            'compare_at_price' => $product->effectiveCompareAtPrice() !== null ? (float) $product->effectiveCompareAtPrice() : null,
            'discount_percentage' => $product->discountPercentage(),
            'stock' => (int) $product->stock,
            'average_rating' => (float) $product->average_rating,
            'review_count' => (int) ($product->review_count ?? 0),
            'category' => $product->category?->name,
            'subcategory' => $product->subcategory?->name,
            'image_url' => $this->primaryImageUrl($product),
            'specifications' => $product->specifications->map(fn ($s): array => [
                'group' => $s->group,
                'name' => $s->name,
                'value' => $s->value,
            ])->values()->all(),
            'variants' => $product->variants->map(fn ($v): array => [
                'id' => $v->id,
                'sku' => $v->sku,
                'attributes' => $v->attributes,
                'price' => (float) $v->effectivePrice($product),
                'compare_at_price' => $v->effectiveCompareAtPrice($product) !== null ? (float) $v->effectiveCompareAtPrice($product) : null,
                'stock' => (int) $v->stock,
            ])->values()->all(),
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
