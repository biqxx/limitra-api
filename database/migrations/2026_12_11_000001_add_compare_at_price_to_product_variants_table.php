<?php

use App\Models\Product\Product;
use App\Services\Catalog\CatalogCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_variants')) {
            return;
        }

        if (! Schema::hasColumn('product_variants', 'compare_at_price')) {
            Schema::table('product_variants', function (Blueprint $table): void {
                $table->decimal('compare_at_price', 15, 2)->nullable()->after('price');
            });
        }

        if (! Schema::hasTable('products')) {
            return;
        }

        // Backfill variants on products that already have a product-level discount.
        Product::query()
            ->whereNotNull('compare_at_price')
            ->whereColumn('compare_at_price', '>', 'price')
            ->with(['variants', 'sources'])
            ->chunkById(100, function ($products): void {
                foreach ($products as $product) {
                    if ($product->variants->isEmpty()) {
                        continue;
                    }

                    $originalProductPrice = (float) $product->compare_at_price;
                    $discountedProductPrice = (float) $product->price;
                    if ($originalProductPrice <= 0 || $discountedProductPrice <= 0 || $discountedProductPrice >= $originalProductPrice) {
                        continue;
                    }

                    // Detect products whose variants were already discounted in-place via extension import.
                    $extensionPct = null;
                    $sourceVariantsById = [];
                    $sourceVariantsBySku = [];
                    foreach ($product->sources as $source) {
                        $pct = $source->source_snapshot['extension_discount_percentage'] ?? null;
                        if (is_numeric($pct) && (float) $pct > 0 && (float) $pct < 100) {
                            $expected = round($originalProductPrice * (1 - ((float) $pct / 100)), 2);
                            if (abs($expected - $discountedProductPrice) < 0.01) {
                                $extensionPct = (float) $pct;
                            }
                        }

                        if (is_array($source->variants)) {
                            foreach ($source->variants as $sv) {
                                if (! is_array($sv)) {
                                    continue;
                                }
                                if (! empty($sv['variant_id'])) {
                                    $sourceVariantsById[(int) $sv['variant_id']] = $sv;
                                }
                                if (! empty($sv['sku'])) {
                                    $sourceVariantsBySku[(string) $sv['sku']] = $sv;
                                }
                            }
                        }
                    }

                    foreach ($product->variants as $variant) {
                        if ($variant->compare_at_price !== null || ! $variant->hasOwnPrice()) {
                            continue;
                        }

                        $currentPrice = (float) $variant->price;

                        if ($extensionPct !== null) {
                            $sv = $sourceVariantsById[$variant->id] ?? $sourceVariantsBySku[$variant->sku] ?? null;
                            $regularCandidate = isset($sv['proposed_price_ngn']) && is_numeric($sv['proposed_price_ngn'])
                                ? round((float) $sv['proposed_price_ngn'], 2)
                                : round($currentPrice / (1 - ($extensionPct / 100)), 2);

                            if ($regularCandidate > $currentPrice
                                && abs(round($regularCandidate * (1 - ($extensionPct / 100)), 2) - $currentPrice) <= 0.02) {
                                $variant->update([
                                    'compare_at_price' => number_format($regularCandidate, 2, '.', ''),
                                ]);

                                continue;
                            }
                        }

                        $salePrice = abs($currentPrice - $originalProductPrice) < 0.01
                            ? round($discountedProductPrice, 2)
                            : round($currentPrice * ($discountedProductPrice / $originalProductPrice), 2);

                        if ($salePrice > 0 && $salePrice < $currentPrice) {
                            $variant->update([
                                'price' => number_format($salePrice, 2, '.', ''),
                                'compare_at_price' => number_format($currentPrice, 2, '.', ''),
                            ]);
                        }
                    }
                }
            });

        try {
            app(CatalogCache::class)->invalidateProducts();
        } catch (\Throwable) {
            // Ignore cache errors during migration.
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('product_variants') || ! Schema::hasColumn('product_variants', 'compare_at_price')) {
            return;
        }

        DB::table('product_variants')
            ->whereNotNull('compare_at_price')
            ->whereColumn('compare_at_price', '>', 'price')
            ->update(['price' => DB::raw('compare_at_price')]);

        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropColumn('compare_at_price');
        });
    }
};
