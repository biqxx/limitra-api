<?php

namespace App\Console\Commands;

use App\Models\Product\ProductSource;
use App\Services\Catalog\CatalogCache;
use App\Services\Sourcing\ProductPricingService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

class NormalizeSupplierCurrencyCommand extends Command
{
    protected $signature = 'sourcing:normalize-currency-usd
        {--dry-run : Preview changes without writing to the database}
        {--reprice : Recalculate product quotes, products.price, and variant prices after converting}
        {--fix-ngn-cents : Divide NGN supplier_price (and variant prices) >= 500000 with no fractional part by 100 before converting to USD}
        {--backup= : Optional JSON file path to write a backup snapshot before modifying rows}
        {--ids= : Optional comma-separated product_source IDs}';

    protected $description = 'Convert non-USD product_sources to USD and optionally reprice products and variants';

    public function handle(ProductPricingService $pricing, CatalogCache $catalogCache): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $reprice = (bool) $this->option('reprice');
        $fixNgnCents = (bool) $this->option('fix-ngn-cents');
        $backupPath = trim((string) $this->option('backup'));
        $idsOption = trim((string) $this->option('ids'));

        $query = ProductSource::query()
            ->with(['product.variants', 'currentPriceQuote', 'approvedPriceQuote'])
            ->whereNotNull('supplier_currency')
            ->whereRaw("UPPER(supplier_currency) != 'USD'")
            ->orderBy('id');

        if ($idsOption !== '') {
            $ids = array_values(array_unique(array_filter(
                array_map('intval', explode(',', $idsOption)),
                static fn (int $id): bool => $id > 0,
            )));

            if ($ids === []) {
                $this->error('No valid product_source IDs provided in --ids.');

                return self::FAILURE;
            }

            $query->whereIn('id', $ids);
        }

        /** @var Collection<int, ProductSource> $sources */
        $sources = $query->get();

        if ($sources->isEmpty()) {
            $this->info('No non-USD product_sources found.');

            return self::SUCCESS;
        }

        $currencies = $this->collectCurrencies($sources);
        $context = $pricing->buildBatchContext($currencies);

        if (! isset($context['rates']['USD']) || (float) $context['rates']['USD'] <= 0) {
            $this->error('Unable to preload a valid USD/NGN exchange rate.');

            return self::FAILURE;
        }

        $usdContext = [
            ...$context,
            'rates' => ['USD' => (float) $context['rates']['USD']],
        ];

        $normalizedAt = now()->toIso8601String();

        if ($dryRun) {
            return $this->renderDryRunPreview($sources, $pricing, $context, $fixNgnCents, $normalizedAt);
        }

        if ($backupPath !== '' && ! $this->writeBackup($backupPath, $sources)) {
            return self::FAILURE;
        }

        $updated = 0;
        $repriced = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($sources as $source) {
            $rawCurrency = strtoupper(trim((string) $source->supplier_currency));

            if (preg_match('/^[A-Z]{3}$/', $rawCurrency) !== 1) {
                $skipped++;
                $this->warn("Skipped ProductSource #{$source->id}: invalid currency '{$source->supplier_currency}'.");

                continue;
            }

            try {
                $conversion = $this->buildNormalizedPayload($source, $pricing, $context, $fixNgnCents, $normalizedAt);

                $source->forceFill([
                    'supplier_price' => $conversion['new_price'],
                    'supplier_currency' => 'USD',
                    'variants' => $conversion['variants'],
                    'source_snapshot' => $conversion['snapshot'],
                ])->save();

                $updated++;

                if ($reprice) {
                    $result = $pricing->recalculateForBatch($source, $usdContext, null, true, true);
                    if (($result['outcome'] ?? '') !== 'skipped') {
                        $repriced++;
                    }
                }
            } catch (Throwable $exception) {
                $failed++;
                $this->error("ProductSource #{$source->id} failed: {$exception->getMessage()}");
            }
        }

        if ($updated > 0) {
            $catalogCache->invalidateProducts();
        }

        $this->info("Normalized={$updated} Repriced={$repriced} Skipped={$skipped} Failed={$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  Collection<int, ProductSource>  $sources
     * @return list<string>
     */
    private function collectCurrencies(Collection $sources): array
    {
        $currencies = ['USD', 'NGN'];

        foreach ($sources as $source) {
            $curr = strtoupper(trim((string) $source->supplier_currency));
            if (preg_match('/^[A-Z]{3}$/', $curr) === 1) {
                $currencies[] = $curr;
            }

            foreach ([$source->variants, $source->source_snapshot['variants'] ?? null] as $variantList) {
                if (! is_array($variantList)) {
                    continue;
                }

                foreach ($variantList as $variant) {
                    if (is_array($variant) && ! empty($variant['currency'])) {
                        $varCurr = strtoupper(trim((string) $variant['currency']));
                        if (preg_match('/^[A-Z]{3}$/', $varCurr) === 1) {
                            $currencies[] = $varCurr;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($currencies));
    }

    /**
     * @param  Collection<int, ProductSource>  $sources
     * @param  array{rules: array<string, mixed>, rules_version: string, categories: Collection, rates: array<string, float>}  $context
     */
    private function renderDryRunPreview(
        Collection $sources,
        ProductPricingService $pricing,
        array $context,
        bool $fixNgnCents,
        string $normalizedAt,
    ): int {
        $countsByCurrency = [];
        $ngnRows = [];
        $sampleOtherRows = [];
        $sampleCountByCurrency = [];

        foreach ($sources as $source) {
            $rawCurrency = strtoupper(trim((string) $source->supplier_currency)) ?: 'EMPTY';
            $countsByCurrency[$rawCurrency] = ($countsByCurrency[$rawCurrency] ?? 0) + 1;

            if (preg_match('/^[A-Z]{3}$/', $rawCurrency) !== 1) {
                continue;
            }

            try {
                $conversion = $this->buildNormalizedPayload($source, $pricing, $context, $fixNgnCents, $normalizedAt);
                $oldPriceText = $conversion['old_price'] !== null ? number_format($conversion['old_price'], 2, '.', '') : 'null';
                $newPriceText = $conversion['new_price'] !== null ? number_format($conversion['new_price'], 2, '.', '') : 'null';
            } catch (Throwable $exception) {
                $conversion = [
                    'old_price' => is_numeric($source->supplier_price) ? (float) $source->supplier_price : null,
                    'cents_fixed' => false,
                    'new_price' => null,
                ];
                $oldPriceText = $conversion['old_price'] !== null ? number_format($conversion['old_price'], 2, '.', '') : 'null';
                $newPriceText = 'ERR: '.$exception->getMessage();
            }

            $productStatus = $source->product?->status ?? 'missing';
            $productName = $source->product?->name ?? 'N/A';

            if ($rawCurrency === 'NGN') {
                $ngnRows[] = [
                    $source->id,
                    $source->product_id,
                    $productStatus,
                    $oldPriceText,
                    $conversion['cents_fixed'] ? 'YES (/100)' : 'NO',
                    $newPriceText,
                    mb_strimwidth((string) $productName, 0, 50, '...'),
                ];
            } elseif (($sampleCountByCurrency[$rawCurrency] ?? 0) < 5) {
                $sampleCountByCurrency[$rawCurrency] = ($sampleCountByCurrency[$rawCurrency] ?? 0) + 1;
                $sampleOtherRows[] = [
                    $source->id,
                    $source->product_id,
                    $rawCurrency,
                    $productStatus,
                    $oldPriceText,
                    $newPriceText,
                    mb_strimwidth((string) $productName, 0, 50, '...'),
                ];
            }
        }

        ksort($countsByCurrency);
        $this->info('Dry-run preview (ZERO DB writes):');
        $this->table(
            ['Currency', 'Count'],
            array_map(
                static fn (string $curr, int $count): array => [$curr, $count],
                array_keys($countsByCurrency),
                array_values($countsByCurrency),
            ),
        );

        if ($ngnRows !== []) {
            $this->info('All NGN rows:');
            $this->table(
                ['ID', 'Product ID', 'Status', 'Old NGN Price', '/100 Triggered', 'New USD Price', 'Product Name'],
                $ngnRows,
            );
        } else {
            $this->info('No NGN rows matched.');
        }

        if ($sampleOtherRows !== []) {
            $this->info('Sample non-NGN rows:');
            $this->table(
                ['ID', 'Product ID', 'Currency', 'Status', 'Old Price', 'New USD Price', 'Product Name'],
                $sampleOtherRows,
            );
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{rules: array<string, mixed>, rules_version: string, categories: Collection, rates: array<string, float>}  $context
     * @return array{raw_currency: string, old_price: float|null, cents_fixed: bool, new_price: float|null, variants: array<int, mixed>|null, snapshot: array<string, mixed>}
     */
    private function buildNormalizedPayload(
        ProductSource $source,
        ProductPricingService $pricing,
        array $context,
        bool $fixNgnCents,
        string $normalizedAt,
    ): array {
        $rawCurrency = strtoupper(trim((string) $source->supplier_currency));
        $oldPrice = is_numeric($source->supplier_price) ? (float) $source->supplier_price : null;
        $centsFixed = $rawCurrency === 'NGN' && $this->shouldDivideNgnCents($oldPrice, $fixNgnCents);
        $adjustedPrice = $centsFixed && $oldPrice !== null
            ? round($oldPrice / 100, 4)
            : $oldPrice;

        $snapshot = is_array($source->source_snapshot) ? $source->source_snapshot : [];
        if (! isset($snapshot['original_supplier_currency'])) {
            $snapshot['original_supplier_currency'] = $rawCurrency;
        }
        if (! isset($snapshot['original_supplier_price']) && $oldPrice !== null) {
            $snapshot['original_supplier_price'] = $oldPrice;
        }
        if ($centsFixed) {
            $snapshot['ngn_cents_fixed'] = true;
        }
        $snapshot['normalized_at'] = $normalizedAt;
        $snapshot['currency'] = $rawCurrency;
        if ($adjustedPrice !== null) {
            $snapshot['price'] = $adjustedPrice;
        }

        if ($rawCurrency === 'NGN' && $fixNgnCents) {
            foreach (['original_price', 'shipping_price'] as $field) {
                if (isset($snapshot[$field]) && $this->shouldDivideNgnCents($snapshot[$field], true)) {
                    $snapshot[$field] = round((float) $snapshot[$field] / 100, 4);
                }
            }
        }

        if (is_array($snapshot['variants'] ?? null)) {
            $snapshot['variants'] = $this->applyNgnCentsFixToVariants($snapshot['variants'], $rawCurrency, $fixNgnCents);
        }

        $normalizedSnapshot = $pricing->normalizeToUsd($snapshot, $context);
        $newPrice = isset($normalizedSnapshot['price']) && is_numeric($normalizedSnapshot['price'])
            ? (float) $normalizedSnapshot['price']
            : null;

        $normalizedVariants = null;
        if (is_array($source->variants)) {
            $adjustedVariants = $this->applyNgnCentsFixToVariants($source->variants, $rawCurrency, $fixNgnCents);
            $normalizedWrapper = $pricing->normalizeToUsd([
                'currency' => $rawCurrency,
                'variants' => $adjustedVariants,
            ], $context);
            $normalizedVariants = is_array($normalizedWrapper['variants'] ?? null)
                ? $normalizedWrapper['variants']
                : $adjustedVariants;
        }

        return [
            'raw_currency' => $rawCurrency,
            'old_price' => $oldPrice,
            'cents_fixed' => $centsFixed,
            'new_price' => $newPrice,
            'variants' => $normalizedVariants,
            'snapshot' => $normalizedSnapshot,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $variants
     * @return array<int|string, mixed>
     */
    private function applyNgnCentsFixToVariants(array $variants, string $defaultCurrency, bool $fixNgnCents): array
    {
        if (! $fixNgnCents) {
            return $variants;
        }

        foreach ($variants as $key => $variant) {
            if (! is_array($variant)) {
                continue;
            }

            $varCurrency = strtoupper(trim((string) ($variant['currency'] ?? $defaultCurrency))) ?: $defaultCurrency;
            if ($varCurrency !== 'NGN') {
                continue;
            }

            foreach (['price', 'original_price'] as $field) {
                if (isset($variant[$field]) && $this->shouldDivideNgnCents($variant[$field], true)) {
                    $variant[$field] = round((float) $variant[$field] / 100, 4);
                }
            }

            $variants[$key] = $variant;
        }

        return $variants;
    }

    private function shouldDivideNgnCents(mixed $value, bool $fixNgnCents): bool
    {
        if (! $fixNgnCents || ! is_numeric($value)) {
            return false;
        }

        $numeric = (float) $value;

        return $numeric >= 500000 && abs($numeric - round($numeric)) < 0.0001;
    }

    /** @param Collection<int, ProductSource> $sources */
    private function writeBackup(string $backupPath, Collection $sources): bool
    {
        $payload = [
            'created_at' => now()->toIso8601String(),
            'count' => $sources->count(),
            'sources' => $sources->map(static fn (ProductSource $source): array => [
                'id' => $source->id,
                'product_id' => $source->product_id,
                'supplier' => $source->supplier,
                'external_product_id' => $source->external_product_id,
                'supplier_price' => $source->supplier_price,
                'supplier_currency' => $source->supplier_currency,
                'final_price_ngn' => $source->final_price_ngn,
                'pricing_status' => $source->pricing_status,
                'variants' => $source->variants,
                'source_snapshot' => $source->source_snapshot,
                'product' => $source->product ? [
                    'id' => $source->product->id,
                    'name' => $source->product->name,
                    'status' => $source->product->status,
                    'price' => $source->product->price,
                    'compare_at_price' => $source->product->compare_at_price,
                    'currency' => $source->product->currency,
                    'variants' => $source->product->variants->map(static fn ($variant): array => [
                        'id' => $variant->id,
                        'sku' => $variant->sku,
                        'price' => $variant->price,
                        'compare_at_price' => $variant->compare_at_price,
                    ])->values()->all(),
                ] : null,
            ])->values()->all(),
        ];

        $dir = dirname($backupPath);
        if ($dir !== '' && $dir !== '.' && ! is_dir($dir)) {
            if (! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                $this->error("Failed to create backup directory: {$dir}");

                return false;
            }
        }

        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || @file_put_contents($backupPath, $encoded) === false) {
            $this->error("Failed to write backup file: {$backupPath}");

            return false;
        }

        $this->info("Backup written to {$backupPath} ({$sources->count()} sources).");

        return true;
    }
}
