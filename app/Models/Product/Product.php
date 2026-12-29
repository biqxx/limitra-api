<?php

namespace App\Models\Product;

use App\Models\Cart\CartItem;
use App\Models\Cart\Favorite;
use App\Models\Commission\ProductCommissionOverride;
use App\Models\Image;
use App\Models\Order\OrderItem;
use App\Models\User;
use Database\Factories\Product\ProductFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'category_id',
        'subcategory_id',
        'name',
        'slug',
        'brand',
        'sku',
        'description',
        'price',
        'weight_kg',
        'compare_at_price',
        'discount_starts_at',
        'discount_ends_at',
        'currency',
        'stock',
        'low_stock_threshold',
        'status',
        'is_featured',
        'is_bestseller',
        'is_age_gated',
        'average_rating',
        'review_count',
        'images',
        'seo_meta',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'images' => 'array',
            'updated_by' => 'array',
            'seo_meta' => 'array',
            'price' => 'decimal:2',
            'weight_kg' => 'decimal:3',
            'compare_at_price' => 'decimal:2',
            'discount_starts_at' => 'datetime',
            'discount_ends_at' => 'datetime',
            'average_rating' => 'decimal:2',
            'stock' => 'integer',
            'low_stock_threshold' => 'integer',
            'review_count' => 'integer',
            'is_featured' => 'boolean',
            'is_bestseller' => 'boolean',
            'is_age_gated' => 'boolean',
        ];
    }

    public function scopeOnSale(Builder $query): Builder
    {
        $now = now();

        return $query->whereNotNull('compare_at_price')
            ->whereColumn('compare_at_price', '>', 'price')
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('discount_starts_at')->orWhere('discount_starts_at', '<=', $now);
            })
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('discount_ends_at')->orWhere('discount_ends_at', '>', $now);
            });
    }

    public function hasActiveDiscount(): bool
    {
        if (! $this->compare_at_price || (float) $this->compare_at_price <= (float) $this->price) {
            return false;
        }

        $now = now();

        if ($this->discount_starts_at && $now->isBefore($this->discount_starts_at)) {
            return false;
        }

        if ($this->discount_ends_at && ! $now->isBefore($this->discount_ends_at)) {
            return false;
        }

        return true;
    }

    public function discountPercentage(): int
    {
        if (! $this->hasActiveDiscount()) {
            return 0;
        }

        return (int) round((1 - ((float) $this->price / (float) $this->compare_at_price)) * 100);
    }

    public function effectivePrice(): string
    {
        if ($this->compare_at_price !== null
            && (float) $this->compare_at_price > (float) $this->price
            && ! $this->hasActiveDiscount()) {
            return number_format((float) $this->compare_at_price, 2, '.', '');
        }

        return number_format((float) $this->price, 2, '.', '');
    }

    public function effectiveCompareAtPrice(): ?string
    {
        if (! $this->hasActiveDiscount()) {
            return null;
        }

        return number_format((float) $this->compare_at_price, 2, '.', '');
    }

    public function applyDiscountToVariants(float $originalProductPrice, float $discountedProductPrice): void
    {
        if ($originalProductPrice <= 0 || $discountedProductPrice <= 0 || $discountedProductPrice >= $originalProductPrice) {
            return;
        }

        $ratio = $discountedProductPrice / $originalProductPrice;

        foreach ($this->variants()->get() as $variant) {
            if (! $variant->hasOwnPrice()) {
                continue;
            }

            $regular = $variant->hasOwnCompareAtPrice()
                ? (float) $variant->compare_at_price
                : (float) $variant->price;

            if ($regular <= 0) {
                continue;
            }

            $sale = abs($regular - $originalProductPrice) < 0.01
                ? round($discountedProductPrice, 2)
                : round($regular * $ratio, 2);

            if ($sale > 0 && $sale < $regular) {
                $variant->update([
                    'price' => number_format($sale, 2, '.', ''),
                    'compare_at_price' => number_format($regular, 2, '.', ''),
                ]);
            }
        }
    }

    public function restoreDiscountedVariants(): void
    {
        foreach ($this->variants()->whereNotNull('compare_at_price')->get() as $variant) {
            $restored = $variant->hasOwnCompareAtPrice()
                ? $variant->compare_at_price
                : $variant->price;

            $variant->update([
                'price' => $restored,
                'compare_at_price' => null,
            ]);
        }
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'subcategory_id');
    }

    /** The admin who originally created this product. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cartItems(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function favoritedBy(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    public function productImages(): MorphMany
    {
        return $this->morphMany(Image::class, 'imageable')
            ->where('type', 'product_image')
            ->orderBy('sort_order');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('id');
    }

    public function specifications(): HasMany
    {
        return $this->hasMany(ProductSpecification::class)->orderBy('sort_order')->orderBy('id');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(ProductSource::class);
    }

    public function latestSource(): HasOne
    {
        return $this->hasOne(ProductSource::class)->latestOfMany('id');
    }

    public function updateQueueItems(): HasMany
    {
        return $this->hasMany(ProductUpdateQueueItem::class)->orderByDesc('id');
    }

    public function latestUpdateQueueItem(): HasOne
    {
        return $this->hasOne(ProductUpdateQueueItem::class)->latestOfMany('id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function inventoryAdjustments(): HasMany
    {
        return $this->hasMany(InventoryAdjustment::class)->orderByDesc('id');
    }

    public function commissionOverrides(): HasMany
    {
        return $this->hasMany(ProductCommissionOverride::class);
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return $query->where($field ?? (is_numeric($value) ? $this->getKeyName() : 'slug'), $value);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Append an editor's user ID to the updated_by list (no duplicates).
     */
    public function recordEditor(int $userId): void
    {
        $editors = $this->updated_by ?? [];

        if (! in_array($userId, $editors)) {
            $editors[] = $userId;
            $this->updated_by = $editors;
        }
    }
}
