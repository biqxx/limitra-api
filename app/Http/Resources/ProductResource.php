<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $discountActive = $this->resource->hasActiveDiscount();
        $isAdminContext = $request->is('api/v1/admin/*') || ($request->user('api')?->isAdmin() ?? false);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'brand' => $this->brand,
            'sku' => $this->sku,
            'description' => $this->description,
            'price' => $this->resource->effectivePrice(),
            'compare_at_price' => $this->resource->effectiveCompareAtPrice(),
            'discount_starts_at' => $this->discount_starts_at,
            'discount_ends_at' => $this->discount_ends_at,
            'discount_active' => $discountActive,
            'discount_remaining_seconds' => $discountActive && $this->discount_ends_at
                ? max(0, (int) now()->diffInSeconds($this->discount_ends_at, false))
                : null,
            'discount_percentage' => $this->resource->discountPercentage(),
            'currency' => $this->currency,
            'stock' => $this->stock,
            'low_stock_threshold' => $this->low_stock_threshold,
            'in_stock' => $this->stock > 0,
            'status' => $this->status,
            'is_featured' => $this->is_featured,
            'is_bestseller' => $this->is_bestseller,
            'average_rating' => $this->average_rating,
            'review_count' => $this->review_count,
            'images' => $this->relationLoaded('productImages')
                ? $this->productImages->map(fn ($image) => [
                    'id' => $image->id,
                    'url' => $image->path,
                    'alt' => $image->alt,
                    'position' => $image->sort_order,
                ])->values()
                : ($this->images ?? []),
            'variants' => $this->whenLoaded('variants', fn () => $this->variants->map(function ($variant) {
                $attrs = $variant->normalizedAttributes();

                return [
                    'id' => $variant->id,
                    'sku' => $variant->sku,
                    'attributes' => $attrs,
                    'selected_options' => $attrs,
                    'label' => $attrs !== [] ? implode(' / ', array_keys($attrs)) : 'Option',
                    'value' => $attrs !== [] ? implode(' / ', array_values($attrs)) : '',
                    'images' => $variant->images ?? [],
                    'price' => $variant->effectivePrice($this->resource),
                    'compare_at_price' => $variant->effectiveCompareAtPrice($this->resource),
                    'discount_percentage' => $variant->discountPercentage($this->resource),
                    'has_own_price' => $variant->hasOwnPrice(),
                    'stock' => $variant->stock,
                    'available' => $variant->status === 'active' && $variant->stock > 0,
                    'status' => $variant->status,
                ];
            })),
            'variants_count' => $this->whenCounted('variants'),
            'specifications' => $this->whenLoaded('specifications', fn () => $this->specifications->map(fn ($specification) => [
                'id' => $specification->id,
                'group' => $specification->group,
                'name' => $specification->name,
                'value' => $specification->value,
                'position' => $specification->sort_order,
            ])),
            'sources_count' => $this->whenCounted('sources'),
            'sources' => ProductSourceResource::collection($this->whenLoaded('sources')),
            'seo_meta' => $this->seo_meta,
            'category' => new CategoryResource($this->whenLoaded('category')),
            'subcategory' => new CategoryResource($this->whenLoaded('subcategory')),

            // Audit fields — included only in admin/staff contexts, never in
            // public storefront responses.
            'created_by' => $this->when($isAdminContext, $this->created_by),
            'creator' => $this->when(
                $isAdminContext && $this->relationLoaded('creator') && $this->creator !== null,
                fn () => [
                    'id' => $this->creator->id,
                    'username' => $this->creator->username,
                    'name' => $this->creator->profile?->full_name ?: $this->creator->username,
                    'email' => $this->creator->email,
                    'role' => $this->creator->role,
                ],
            ),
            'updated_by' => $this->when($isAdminContext, $this->updated_by ?? []),  // array of user IDs

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'deleted_at' => $this->deleted_at,
        ];
    }
}
