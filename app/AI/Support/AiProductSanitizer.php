<?php

namespace App\AI\Support;

use App\Models\Product\Product;
use Illuminate\Support\Str;

class AiProductSanitizer
{
    private const INTERNAL_FIELD_PATTERN = '/\b(uploaded[\s_-]*by|created[\s_-]*by|updated[\s_-]*by|added[\s_-]*by|imported[\s_-]*by|uploader|author|admin|staff|moderator|stock|inventory|qty|quantity[\s_-]*(available|left|in[\s_-]*stock)|low[\s_-]*stock|warehouse|sku|barcode|upc|ean|asin|cost[\s_-]*price|unit[\s_-]*cost|wholesale|margin|profit|commission|supplier|vendor[\s_-]*(id|name|url|code)|source[\s_-]*(url|link|id)|internal)\b/i';

    private const INTERNAL_LINE_PATTERN = '/^\s*(?:uploaded\s*by|created\s*by|updated\s*by|added\s*by|imported\s*by|stock(?:\s*count|\s*level)?|inventory|sku|supplier|cost\s*price|commission)\s*[:\-].*$/im';

    public static function isInternalSpecification(?string $group, ?string $name): bool
    {
        $combined = trim(($group ?? '').' '.($name ?? ''));
        if ($combined === '') {
            return false;
        }

        return (bool) preg_match(self::INTERNAL_FIELD_PATTERN, $combined);
    }

    /**
     * @param  iterable<int, mixed>  $specifications
     * @return array<int, array<string, mixed>>
     */
    public static function filterSpecifications(iterable $specifications, bool $includeGroup = false, ?int $limit = null): array
    {
        $out = [];
        foreach ($specifications as $spec) {
            $group = is_object($spec) ? ($spec->group ?? null) : ($spec['group'] ?? null);
            $name = is_object($spec) ? ($spec->name ?? null) : ($spec['name'] ?? null);
            $value = is_object($spec) ? ($spec->value ?? null) : ($spec['value'] ?? null);

            if (self::isInternalSpecification(is_string($group) ? $group : null, is_string($name) ? $name : null)) {
                continue;
            }

            $entry = [
                'name' => $name,
                'value' => $value,
            ];
            if ($includeGroup) {
                $entry = ['group' => $group] + $entry;
            }

            $out[] = $entry;
            if ($limit !== null && count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public static function cleanDescription(?string $description, ?int $limit = null): ?string
    {
        if (! is_string($description) || trim($description) === '') {
            return null;
        }

        $plain = strip_tags($description);
        $plain = (string) preg_replace(self::INTERNAL_LINE_PATTERN, '', $plain);
        $clean = trim((string) preg_replace('/\s+/u', ' ', $plain));

        if ($clean === '') {
            return null;
        }

        return $limit !== null ? Str::limit($clean, $limit) : $clean;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function mapVariants(Product $product, ?int $limit = null): array
    {
        $variants = $product->variants;
        if ($limit !== null) {
            $variants = $variants->take($limit);
        }

        return $variants->map(fn ($v): array => [
            'id' => $v->id,
            'attributes' => $v->attributes,
            'price' => (float) $v->effectivePrice($product),
            'compare_at_price' => $v->effectiveCompareAtPrice($product) !== null ? (float) $v->effectiveCompareAtPrice($product) : null,
            'in_stock' => (int) $v->stock > 0,
        ])->values()->all();
    }

    public static function listingDedupeKey(string $name, ?string $brand, float $price, ?int $fallbackId = null): string
    {
        $normBrand = (string) (preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim((string) $brand))) ?? '');
        $rawTokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = array_values(array_filter(
            $rawTokens,
            static fn (string $token): bool => mb_strlen($token) >= 2 || ctype_digit($token),
        ));
        $stem = implode(' ', array_slice($tokens, 0, 5));

        if ($stem === '') {
            return 'id:'.($fallbackId ?? spl_object_id((object) []));
        }

        return $normBrand.'|'.(int) round($price).'|'.$stem;
    }
}
