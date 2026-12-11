<?php

namespace App\Models\Product;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductVariant extends Model
{
    protected $fillable = [
        'product_id',
        'sku',
        'attributes',
        'images',
        'price',
        'compare_at_price',
        'stock',
        'low_stock_threshold',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'images' => 'array',
            'price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'stock' => 'integer',
            'low_stock_threshold' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function hasOwnPrice(): bool
    {
        return $this->price !== null && (float) $this->price > 0;
    }

    public function hasOwnCompareAtPrice(): bool
    {
        return $this->compare_at_price !== null
            && $this->price !== null
            && (float) $this->compare_at_price > (float) $this->price;
    }

    public function effectivePrice(?Product $product = null): string
    {
        $parent = $product ?? ($this->relationLoaded('product') ? $this->product : $this->product()->first());

        if (! $this->hasOwnPrice()) {
            return $parent ? $parent->effectivePrice() : '0.00';
        }

        if ($this->hasOwnCompareAtPrice()) {
            if ($parent && ! $parent->hasActiveDiscount()) {
                return number_format((float) $this->compare_at_price, 2, '.', '');
            }

            return number_format((float) $this->price, 2, '.', '');
        }

        if ($parent && $parent->hasActiveDiscount() && (float) $parent->compare_at_price > 0) {
            $regular = (float) $this->price;
            $parentCompare = (float) $parent->compare_at_price;

            if (abs($regular - $parentCompare) < 0.01) {
                return $parent->effectivePrice();
            }

            $ratio = (float) $parent->price / $parentCompare;
            $discounted = round($regular * $ratio, 2);

            if ($discounted > 0 && $discounted < $regular) {
                return number_format($discounted, 2, '.', '');
            }
        }

        return number_format((float) $this->price, 2, '.', '');
    }

    public function effectiveCompareAtPrice(?Product $product = null): ?string
    {
        $parent = $product ?? ($this->relationLoaded('product') ? $this->product : $this->product()->first());

        if (! $this->hasOwnPrice()) {
            return $parent ? $parent->effectiveCompareAtPrice() : null;
        }

        if ($this->hasOwnCompareAtPrice()) {
            if ($parent && ! $parent->hasActiveDiscount()) {
                return null;
            }

            return number_format((float) $this->compare_at_price, 2, '.', '');
        }

        if ($parent && $parent->hasActiveDiscount() && (float) $parent->compare_at_price > 0) {
            $effective = (float) $this->effectivePrice($parent);
            $regular = (float) $this->price;

            if ($regular > $effective) {
                return number_format($regular, 2, '.', '');
            }
        }

        return null;
    }

    public function discountPercentage(?Product $product = null): int
    {
        $compareAt = $this->effectiveCompareAtPrice($product);
        if ($compareAt === null || (float) $compareAt <= 0) {
            return 0;
        }

        $effective = (float) $this->effectivePrice($product);
        if ($effective >= (float) $compareAt) {
            return 0;
        }

        return (int) round((1 - ($effective / (float) $compareAt)) * 100);
    }

    /**
     * @return array<string, string>
     */
    public function normalizedAttributes(): array
    {
        return self::normalizeAttributeMap($this->getAttribute('attributes'));
    }

    /**
     * Normalize variant attribute key-value pairs and repair shifted Amazon Twister dimension labels.
     *
     * @return array<string, string>
     */
    public static function normalizeAttributeMap(mixed $rawAttributes, ?string $fallbackLabel = null, ?string $fallbackValue = null): array
    {
        $attrs = [];
        if (is_array($rawAttributes)) {
            foreach ($rawAttributes as $k => $v) {
                $key = trim((string) $k);
                $val = is_scalar($v) ? trim((string) $v) : '';
                if ($key !== '' && $val !== '') {
                    $attrs[$key] = $val;
                }
            }
        }

        if ($attrs === [] && $fallbackValue !== null && trim($fallbackValue) !== '') {
            $lbl = trim((string) ($fallbackLabel ?? 'Option')) ?: 'Option';
            $val = trim($fallbackValue);
            $labelParts = array_values(array_filter(array_map('trim', explode(' / ', $lbl)), fn (string $s): bool => $s !== ''));
            $valueParts = array_values(array_filter(array_map('trim', explode(' / ', $val)), fn (string $s): bool => $s !== ''));
            if (count($labelParts) > 1 && count($labelParts) === count($valueParts)) {
                foreach ($labelParts as $i => $partLabel) {
                    $attrs[$partLabel] = $valueParts[$i];
                }
            } else {
                $attrs[$lbl] = $val;
            }
        }

        // Repair shifted Amazon Twister keys where "Color" received storage capacity (e.g. "256 GB")
        if (
            isset($attrs['Color'], $attrs['Memory Storage Capacity'], $attrs['Set name'])
            && preg_match('/^\d+\s*(?:GB|TB|MB)$/i', $attrs['Color']) === 1
            && preg_match('/^\d+\s*(?:GB|TB|MB)$/i', $attrs['Memory Storage Capacity']) !== 1
        ) {
            $storageVal = $attrs['Color'];
            $modelVal = $attrs['Memory Storage Capacity'];
            $colorVal = $attrs['Set name'];
            $attrs['Color'] = $colorVal;
            $attrs['Memory Storage Capacity'] = $storageVal;
            $attrs['Set name'] = $modelVal;
        }

        return $attrs;
    }
}
