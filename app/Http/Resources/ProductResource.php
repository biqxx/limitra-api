<?php

namespace App\Http\Resources;

use App\Models\Commission\CommissionChannelConfig;
use App\Services\Commission\CommissionResolutionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $discountActive = $this->resource->hasActiveDiscount();
        $isAdminContext = $request->is('api/v1/admin/*') || ($request->user('api')?->isAdmin() ?? false);
        $costPriceNgn = $isAdminContext ? $this->resolveAdminCostPriceNgn() : null;
        $sellingPriceNgn = $isAdminContext ? (float) $this->resource->effectivePrice() : 0.0;
        $profitNgn = ($isAdminContext && $costPriceNgn !== null && $sellingPriceNgn > 0)
            ? round($sellingPriceNgn - $costPriceNgn, 2)
            : null;
        $commissionService = app(CommissionResolutionService::class);
        $commissionContext = $commissionService->requestContext($request);
        $affiliateBaseRate = $commissionService->resolveBaseRate(
            CommissionChannelConfig::CHANNEL_AFFILIATE,
            $this->resource,
            $commissionContext,
        );
        $affiliateMaxRate = $commissionService->maxPublicRatePercent(
            CommissionChannelConfig::CHANNEL_AFFILIATE,
            $this->resource,
            $commissionContext,
        );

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
            'cost_price_ngn' => $this->when($isAdminContext, fn () => $costPriceNgn !== null ? number_format($costPriceNgn, 2, '.', '') : null),
            'profit_ngn' => $this->when($isAdminContext, fn () => $profitNgn !== null ? number_format($profitNgn, 2, '.', '') : null),
            'affiliate_commission_rate' => $affiliateBaseRate['is_active'] ? $affiliateBaseRate['rate_percent'] : 0.0,
            'affiliate_commission_max_rate' => $affiliateMaxRate,
            'commission_overrides' => $this->when(
                $isAdminContext,
                fn () => $commissionService->productAdminPayload($this->resource, $commissionContext),
            ),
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
            'latest_update_queue_item' => $this->when(
                $isAdminContext && $this->relationLoaded('latestUpdateQueueItem') && $this->latestUpdateQueueItem !== null,
                fn () => [
                    'id' => $this->latestUpdateQueueItem->id,
                    'status' => $this->latestUpdateQueueItem->status,
                    'attempts' => $this->latestUpdateQueueItem->attempts,
                    'error_message' => $this->latestUpdateQueueItem->error_message,
                    'requested_at' => $this->latestUpdateQueueItem->requested_at,
                    'started_at' => $this->latestUpdateQueueItem->started_at,
                    'completed_at' => $this->latestUpdateQueueItem->completed_at,
                ],
            ),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'deleted_at' => $this->deleted_at,
        ];
    }

    private function resolveAdminCostPriceNgn(): ?float
    {
        $breakdown = null;

        if ($this->relationLoaded('sources') && $this->sources->isNotEmpty()) {
            $latest = $this->sources->sortByDesc('id')->first();
            $breakdown = $latest?->approvedPriceQuote?->cost_breakdown
                ?? $latest?->currentPriceQuote?->cost_breakdown
                ?? $latest?->cost_breakdown;
        } elseif ($this->relationLoaded('latestSource') && $this->latestSource !== null) {
            $breakdown = $this->latestSource->cost_breakdown;
        }

        if (! is_array($breakdown)) {
            return null;
        }

        if (
            array_key_exists('supplier_cost_ngn', $breakdown)
            || array_key_exists('air_cargo_ngn', $breakdown)
            || array_key_exists('sales_tax_ngn', $breakdown)
        ) {
            $sum = (float) ($breakdown['supplier_cost_ngn'] ?? 0)
                + (float) ($breakdown['air_cargo_ngn'] ?? 0)
                + (float) ($breakdown['sales_tax_ngn'] ?? 0);

            return $sum > 0 ? round($sum, 2) : null;
        }

        if (isset($breakdown['landed_cost_ngn']) && is_numeric($breakdown['landed_cost_ngn']) && (float) $breakdown['landed_cost_ngn'] > 0) {
            return round((float) $breakdown['landed_cost_ngn'], 2);
        }

        return null;
    }
}
