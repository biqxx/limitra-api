<?php

namespace App\AI\Tools;

use App\AI\Contracts\Tool;
use App\AI\Data\ToolContext;
use App\Models\Product\Product;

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
            'description' => 'Get alternative or similar products in the same category as the given product.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'product_id' => ['type' => 'integer', 'description' => 'The product ID to find alternatives for'],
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

        $alternatives = Product::where('category_id', $product->category_id)
            ->where('status', 'active')
            ->where('id', '!=', $product->id)
            ->where('stock', '>', 0)
            ->limit(4)
            ->get(['id', 'name', 'slug', 'brand', 'price', 'compare_at_price', 'discount_starts_at', 'discount_ends_at']);

        return $alternatives->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'slug' => $p->slug,
            'brand' => $p->brand,
            'price' => (float) $p->effectivePrice(),
            'in_stock' => true,
        ])->toArray();
    }
}
