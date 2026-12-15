<?php

namespace App\Services\Sourcing;

use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductPriceQuote;
use App\Models\Product\ProductSource;
use App\Models\Settings\BusinessSetting;
use App\Models\User;
use App\Services\Admin\AuditEventService;
use App\Services\Currency\CurrencyExchangeService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use UnexpectedValueException;

class ProductPricingService
{
    public const GLOBAL_MARKUP_RULE = 'pricing.profit_markup_basis_points';

    public const ALL_PRODUCTS_PRICE_RULES = [
        'pricing.sales_tax_basis_points',
        'pricing.air_cargo_usd_cents_per_lb',
        'pricing.customs_basis_points',
        'pricing.processing_fee_ngn_minor',
        'pricing.fx_buffer_ngn_minor',
        'pricing.rounding_unit_ngn_minor',
        'pricing.include_local_shipping',
        'pricing.local_shipping_ngn_minor',
    ];

    private const REQUIRED_RULES = [
        'pricing.sales_tax_basis_points',
        'pricing.air_cargo_usd_cents_per_lb',
        'pricing.customs_basis_points',
        'pricing.processing_fee_ngn_minor',
        'pricing.profit_markup_basis_points',
        'pricing.fx_buffer_ngn_minor',
        'pricing.rounding_unit_ngn_minor',
        'pricing.max_weight_ounces',
        'pricing.max_us_delivery_days',
        'pricing.reprice_threshold_basis_points',
        'pricing.include_local_shipping',
        'pricing.local_shipping_ngn_minor',
        'pricing.restricted_keywords',
    ];

    public function __construct(
        private readonly CurrencyExchangeService $exchangeRates,
        private readonly AuditEventService $auditEvents,
    ) {}

    /**
     * Preload pricing rules, category markups, and exchange rates once per batch chunk.
     *
     * @param  list<string>  $currencies
     * @return array{rules: array<string, mixed>, rules_version: string, categories: Collection<int, Category>, rates: array<string, float>}
     */
    public function buildBatchContext(array $currencies = []): array
    {
        [$rules, $rulesVersion] = $this->rules();
        $categories = Category::query()
            ->get(['id', 'parent_id', 'name', 'slug', 'profit_markup_basis_points'])
            ->keyBy('id');

        $rates = [];
        $uniqueCurrencies = array_values(array_unique(array_filter(array_map(
            static fn (mixed $currency): string => strtoupper(trim((string) $currency)),
            ['USD', ...$currencies],
        ))));

        foreach ($uniqueCurrencies as $currency) {
            if ($currency === 'NGN') {
                $rates['NGN'] = 1.0;

                continue;
            }

            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                continue;
            }

            try {
                $rates[$currency] = $this->exchangeRates->marketRateToNaira($currency);
            } catch (UnexpectedValueException) {
                continue;
            }
        }

        return [
            'rules' => $rules,
            'rules_version' => $rulesVersion,
            'categories' => $categories,
            'rates' => $rates,
        ];
    }

    /**
     * Normalize supplier product and variant prices from their source currency into USD.
     *
     * @param  array<string, mixed>  $supplierProduct
     * @param  array{rates?: array<string, float>}|null  $context
     * @return array<string, mixed>
     */
    public function normalizeToUsd(array $supplierProduct, ?array $context = null): array
    {
        $preloadedRates = is_array($context['rates'] ?? null) ? $context['rates'] : [];
        $resolveRateToUsd = function (string $currency) use ($preloadedRates): float {
            if ($currency === 'USD') {
                return 1.0;
            }

            if (
                array_key_exists('USD', $preloadedRates)
                && array_key_exists($currency, $preloadedRates)
                && (float) $preloadedRates['USD'] > 0
            ) {
                return (float) $preloadedRates[$currency] / (float) $preloadedRates['USD'];
            }

            return $this->exchangeRates->marketRateToUsd($currency);
        };

        $rawCurrency = strtoupper(trim((string) ($supplierProduct['currency'] ?? '')));

        if ($rawCurrency === '') {
            return $supplierProduct;
        }

        if (preg_match('/^[A-Z]{3}$/', $rawCurrency) === 1) {
            $rateToUsd = null;

            if ($rawCurrency !== 'USD') {
                $rateToUsd = $resolveRateToUsd($rawCurrency);

                if (! isset($supplierProduct['original_supplier_currency'])) {
                    $supplierProduct['original_supplier_currency'] = $rawCurrency;
                }

                if (! isset($supplierProduct['original_supplier_price']) && is_numeric($supplierProduct['price'] ?? null)) {
                    $supplierProduct['original_supplier_price'] = (float) $supplierProduct['price'];
                }

                $supplierProduct['fx_rate_to_usd'] = round($rateToUsd, 8);

                foreach (['price', 'original_price', 'shipping_price'] as $priceField) {
                    if (
                        isset($supplierProduct[$priceField])
                        && is_numeric($supplierProduct[$priceField])
                        && (float) $supplierProduct[$priceField] > 0
                    ) {
                        $supplierProduct[$priceField] = round((float) $supplierProduct[$priceField] * $rateToUsd, 2);
                    }
                }
            }

            $supplierProduct['currency'] = 'USD';

            if (is_array($supplierProduct['variants'] ?? null)) {
                foreach ($supplierProduct['variants'] as $key => $variant) {
                    if (! is_array($variant)) {
                        continue;
                    }

                    $varCurrency = strtoupper(trim((string) ($variant['currency'] ?? $rawCurrency))) ?: $rawCurrency;

                    if (preg_match('/^[A-Z]{3}$/', $varCurrency) === 1 && $varCurrency !== 'USD') {
                        $varRate = $varCurrency === $rawCurrency && $rateToUsd !== null
                            ? $rateToUsd
                            : $resolveRateToUsd($varCurrency);

                        foreach (['price', 'original_price'] as $priceField) {
                            if (
                                isset($variant[$priceField])
                                && is_numeric($variant[$priceField])
                                && (float) $variant[$priceField] > 0
                            ) {
                                $variant[$priceField] = round((float) $variant[$priceField] * $varRate, 2);
                            }
                        }
                    }

                    $variant['currency'] = 'USD';
                    $supplierProduct['variants'][$key] = $variant;
                }
            }
        }

        return $supplierProduct;
    }

    /**
     * @param  array<string, mixed>  $supplierProduct
     * @param  array<string, mixed>  $catalogContent
     * @param  array{rules?: array<string, mixed>, rules_version?: string, categories?: Collection<int, Category>, rates?: array<string, float>}|null  $context
     * @return array<string, mixed>
     */
    public function prepareQuote(array $supplierProduct, array $catalogContent = [], ?array $context = null): array
    {
        if (is_array($context) && isset($context['rules'], $context['rules_version'])) {
            $rules = $context['rules'];
            $rulesVersion = $context['rules_version'];
        } else {
            [$rules, $rulesVersion] = $this->rules();
        }

        [$profitMarkupBasisPoints, $profitMarkupSource, $categorySnapshot] = $this->resolveProfitMarkup(
            $catalogContent['category_id'] ?? null,
            $catalogContent['subcategory_id'] ?? null,
            (int) $rules['pricing.profit_markup_basis_points'],
            $context['categories'] ?? null,
        );

        if ($categorySnapshot !== []) {
            $rules['category_pricing'] = $categorySnapshot;
            $rulesVersion = hash('sha256', $rulesVersion.':'.json_encode($categorySnapshot, JSON_THROW_ON_ERROR));
        }

        $supplierProduct = $this->normalizeToUsd($supplierProduct, $context);
        $supplierPrice = $this->positiveFloat($supplierProduct['price'] ?? null);
        $supplierCurrency = strtoupper(trim((string) ($supplierProduct['currency'] ?? '')));
        $weightLb = $this->positiveFloat($supplierProduct['weight_lb'] ?? null);
        $deliveryDaysMin = $this->positiveInteger($supplierProduct['us_delivery_days_min'] ?? null);
        $deliveryDaysMax = $this->positiveInteger($supplierProduct['us_delivery_days_max'] ?? null);
        $missingInputs = array_values(array_filter([
            $supplierPrice === null ? 'supplier_price' : null,
            preg_match('/^[A-Z]{3}$/', $supplierCurrency) === 1 ? null : 'supplier_currency',
        ]));
        $blockedReasons = [];
        $maxWeightLb = ((int) $rules['pricing.max_weight_ounces']) / 16;

        if ($weightLb !== null && $weightLb > $maxWeightLb) {
            $blockedReasons[] = 'weight_above_limit';
        }

        if ($deliveryDaysMax !== null && $deliveryDaysMax > (int) $rules['pricing.max_us_delivery_days']) {
            $blockedReasons[] = 'delivery_above_limit';
        }

        $restrictedKeyword = $this->restrictedKeyword(
            implode(' ', array_filter([
                $catalogContent['name'] ?? null,
                $catalogContent['description'] ?? null,
                $supplierProduct['title'] ?? null,
                $supplierProduct['description'] ?? null,
            ])),
            $rules['pricing.restricted_keywords'],
        );

        if ($restrictedKeyword !== null) {
            $blockedReasons[] = 'restricted_keyword:'.$restrictedKeyword;
        }

        $base = [
            'supplier_price' => $supplierPrice,
            'supplier_currency' => $supplierCurrency !== '' ? $supplierCurrency : null,
            'weight_lb' => $weightLb,
            'delivery_days_min' => $deliveryDaysMin,
            'delivery_days_max' => $deliveryDaysMax,
            'rules_snapshot' => $rules,
            'rules_version' => $rulesVersion,
            'missing_inputs' => $missingInputs,
            'blocked_reasons' => $blockedReasons,
            'quoted_at' => now(),
        ];

        if ($missingInputs !== []) {
            return [
                ...$base,
                'status' => 'pending_inputs',
                'pricing_status' => 'pending_inputs',
                'proposed_price_ngn' => null,
                'cost_breakdown' => null,
            ];
        }

        $fxBuffer = $this->minorToNaira((int) $rules['pricing.fx_buffer_ngn_minor']);
        $preloadedRates = is_array($context['rates'] ?? null) ? $context['rates'] : [];
        $supplierMarketRate = array_key_exists($supplierCurrency, $preloadedRates)
            ? (float) $preloadedRates[$supplierCurrency]
            : $this->exchangeRates->marketRateToNaira($supplierCurrency);
        $supplierEffectiveRate = $supplierCurrency === 'NGN' ? 1.0 : ($supplierMarketRate + $fxBuffer);
        $usdMarketRate = $supplierCurrency === 'USD'
            ? $supplierMarketRate
            : (array_key_exists('USD', $preloadedRates)
                ? (float) $preloadedRates['USD']
                : $this->exchangeRates->marketRateToNaira('USD'));
        $usdEffectiveRate = $usdMarketRate + $fxBuffer;
        $salesTaxRate = ((int) $rules['pricing.sales_tax_basis_points']) / 10000;
        $customsRate = ((int) $rules['pricing.customs_basis_points']) / 10000;
        $profitMarkupRate = $profitMarkupBasisPoints / 10000;
        // Supplier feeds frequently omit weight. Until a reliable weight
        // enrichment step is available, calculate without air cargo instead
        // of leaving the product at a zero price. Supplied weights still use
        // the normal rounded-up cargo charge and maximum-weight validation.
        $chargeableWeightLb = $weightLb === null ? 0.0 : ceil($weightLb);
        $profitSupplierCurrency = $supplierPrice * $profitMarkupRate;
        $markedUpSupplierPrice = $supplierPrice + $profitSupplierCurrency;
        $salesTaxSupplierCurrency = $supplierPrice * $salesTaxRate;
        $airCargoUsd = $chargeableWeightLb * (((int) $rules['pricing.air_cargo_usd_cents_per_lb']) / 100);
        $supplierCostNgn = $supplierPrice * $supplierEffectiveRate;
        $profitNgn = $profitSupplierCurrency * $supplierEffectiveRate;
        $markedUpSupplierPriceNgn = $markedUpSupplierPrice * $supplierEffectiveRate;
        $salesTaxNgn = $salesTaxSupplierCurrency * $supplierEffectiveRate;
        $airCargoNgn = $airCargoUsd * $usdEffectiveRate;
        $landedCostNgn = $supplierCostNgn + $salesTaxNgn + $airCargoNgn;
        $customsNgn = $landedCostNgn * $customsRate;
        $processingFeeNgn = $this->minorToNaira((int) $rules['pricing.processing_fee_ngn_minor']);
        $totalCostNgn = $landedCostNgn + $customsNgn + $processingFeeNgn;
        $localShippingNgn = $rules['pricing.include_local_shipping']
            ? $this->minorToNaira((int) $rules['pricing.local_shipping_ngn_minor'])
            : 0.0;
        $rawPriceNgn = $markedUpSupplierPriceNgn + $salesTaxNgn + $airCargoNgn + $customsNgn + $processingFeeNgn + $localShippingNgn;
        $roundingUnitNgn = $this->minorToNaira((int) $rules['pricing.rounding_unit_ngn_minor']);
        $finalPriceNgn = ceil($rawPriceNgn / $roundingUnitNgn) * $roundingUnitNgn;

        return [
            ...$base,
            'status' => $blockedReasons === [] ? 'proposed' : 'blocked',
            'pricing_status' => $blockedReasons === [] ? 'pending_approval' : 'blocked',
            'proposed_price_ngn' => round($finalPriceNgn, 2),
            'cost_breakdown' => [
                'supplier_price' => $supplierPrice,
                'supplier_currency' => $supplierCurrency,
                'profit_markup_basis_points' => $profitMarkupBasisPoints,
                'profit_markup_source' => $profitMarkupSource,
                'profit_markup_rate' => $profitMarkupRate,
                'profit_supplier_currency' => round($profitSupplierCurrency, 4),
                'marked_up_supplier_price' => round($markedUpSupplierPrice, 4),
                'supplier_market_rate_ngn' => round($supplierMarketRate, 6),
                'fx_buffer_ngn' => round($fxBuffer, 2),
                'supplier_effective_rate_ngn' => round($supplierEffectiveRate, 6),
                'supplier_cost_ngn' => round($supplierCostNgn, 2),
                'marked_up_supplier_price_ngn' => round($markedUpSupplierPriceNgn, 2),
                'sales_tax_rate' => $salesTaxRate,
                'sales_tax_supplier_currency' => round($salesTaxSupplierCurrency, 4),
                'sales_tax_ngn' => round($salesTaxNgn, 2),
                'weight_missing' => $weightLb === null,
                'actual_weight_lb' => $weightLb,
                'chargeable_weight_lb' => $chargeableWeightLb,
                'air_cargo_usd_per_lb' => round(((int) $rules['pricing.air_cargo_usd_cents_per_lb']) / 100, 2),
                'air_cargo_usd' => round($airCargoUsd, 2),
                'usd_market_rate_ngn' => round($usdMarketRate, 6),
                'usd_effective_rate_ngn' => round($usdEffectiveRate, 6),
                'air_cargo_ngn' => round($airCargoNgn, 2),
                'landed_cost_ngn' => round($landedCostNgn, 2),
                'customs_rate' => $customsRate,
                'customs_ngn' => round($customsNgn, 2),
                'processing_fee_ngn' => round($processingFeeNgn, 2),
                'total_cost_ngn' => round($totalCostNgn, 2),
                'profit_ngn' => round($profitNgn, 2),
                'local_shipping_included' => (bool) $rules['pricing.include_local_shipping'],
                'local_shipping_ngn' => round($localShippingNgn, 2),
                'raw_price_ngn' => round($rawPriceNgn, 2),
                'rounding_unit_ngn' => round($roundingUnitNgn, 2),
                'rounding_adjustment_ngn' => round($finalPriceNgn - $rawPriceNgn, 2),
                'final_price_ngn' => round($finalPriceNgn, 2),
            ],
        ];
    }

    /** @param array<string, mixed> $prepared */
    public function storeQuote(ProductSource $source, array $prepared, ?User $actor = null): ProductPriceQuote
    {
        $breakdown = $prepared['cost_breakdown'];
        $approvedPrice = (float) ($source->approvedPriceQuote?->approved_price_ngn ?? 0);
        $proposedPrice = (float) ($prepared['proposed_price_ngn'] ?? 0);

        if (is_array($breakdown) && $approvedPrice > 0 && $proposedPrice > 0) {
            $changeBasisPoints = (int) round(abs($proposedPrice - $approvedPrice) / $approvedPrice * 10000);
            $breakdown['change_from_approved_basis_points'] = $changeBasisPoints;
            $breakdown['urgent_review'] = $changeBasisPoints >= (int) $prepared['rules_snapshot']['pricing.reprice_threshold_basis_points'];
        }

        $quote = $source->priceQuotes()->create([
            'status' => $prepared['status'],
            'supplier_price' => $prepared['supplier_price'],
            'supplier_currency' => $prepared['supplier_currency'],
            'weight_lb' => $prepared['weight_lb'],
            'delivery_days_min' => $prepared['delivery_days_min'],
            'delivery_days_max' => $prepared['delivery_days_max'],
            'proposed_price_ngn' => $prepared['proposed_price_ngn'],
            'approved_price_ngn' => null,
            'cost_breakdown' => $breakdown,
            'rules_snapshot' => $prepared['rules_snapshot'],
            'rules_version' => $prepared['rules_version'],
            'missing_inputs' => $prepared['missing_inputs'] ?: null,
            'blocked_reasons' => $prepared['blocked_reasons'] ?: null,
            'requested_by' => $actor?->id,
            'quoted_at' => $prepared['quoted_at'],
        ]);

        $source->forceFill([
            'current_price_quote_id' => $quote->id,
            'pricing_status' => $prepared['pricing_status'],
            'price_review_required' => true,
            'final_price_ngn' => $prepared['proposed_price_ngn'],
            'cost_breakdown' => $breakdown,
            'restriction_status' => $prepared['blocked_reasons'] === [] ? 'approved' : 'blocked',
            'validation_status' => match ($prepared['pricing_status']) {
                'pending_inputs' => 'manual_review',
                'blocked' => 'rejected',
                default => 'pricing_review',
            },
            'sync_status' => 'needs_review',
        ])->save();

        if ($prepared['proposed_price_ngn'] !== null && $source->product?->status === 'draft') {
            $extensionDiscount = $this->existingImportDiscount($source);
            $productUpdates = ['price' => $prepared['proposed_price_ngn']];
            if ($source->product->compare_at_price !== null && (float) $source->product->compare_at_price <= (float) $prepared['proposed_price_ngn']) {
                $productUpdates['compare_at_price'] = null;
                $productUpdates['discount_starts_at'] = null;
                $productUpdates['discount_ends_at'] = null;
            }
            $source->product->update($productUpdates);
            $this->syncVariantPricesForSource($source, (float) $prepared['proposed_price_ngn']);
            if ($extensionDiscount !== null) {
                $this->applyImportDiscount($source->product, (float) $prepared['proposed_price_ngn'], $extensionDiscount);
            }
        }

        $this->auditEvents->record(
            action: 'product_price.quote_created',
            actor: $actor,
            subject: $source,
            after: [
                'quote_id' => $quote->id,
                'pricing_status' => $source->pricing_status,
                'proposed_price_ngn' => $quote->proposed_price_ngn,
                'rules_version' => $quote->rules_version,
            ],
        );

        return $quote;
    }

    /** @param array<string, mixed> $overrides */
    public function recalculate(ProductSource $source, array $overrides, ?User $actor = null): ProductSource
    {
        $supplierProduct = array_merge($source->source_snapshot ?? [], [
            'price' => $overrides['supplier_price'] ?? $source->supplier_price,
            'currency' => $overrides['supplier_currency'] ?? $source->supplier_currency,
            'weight_lb' => $overrides['weight_lb'] ?? $source->weight_lb,
            'us_delivery_days_min' => $overrides['delivery_days_min'] ?? $source->delivery_days_min,
            'us_delivery_days_max' => $overrides['delivery_days_max'] ?? $source->delivery_days_max,
        ]);
        $supplierProduct = $this->normalizeToUsd($supplierProduct);
        $prepared = $this->prepareQuote($supplierProduct, [
            'name' => $source->product?->name,
            'description' => $source->product?->description,
            'category_id' => $overrides['category_id'] ?? $source->product?->category_id,
            'subcategory_id' => array_key_exists('subcategory_id', $overrides)
                ? $overrides['subcategory_id']
                : $source->product?->subcategory_id,
        ]);

        return DB::transaction(function () use ($source, $supplierProduct, $prepared, $actor): ProductSource {
            $lockedSource = ProductSource::query()->with(['product', 'approvedPriceQuote'])->lockForUpdate()->findOrFail($source->id);
            $lockedSource->forceFill([
                'supplier_price' => $supplierProduct['price'] ?? null,
                'supplier_currency' => $supplierProduct['currency'] ?? null,
                'weight_lb' => $supplierProduct['weight_lb'] ?? null,
                'delivery_days_min' => $supplierProduct['us_delivery_days_min'] ?? null,
                'delivery_days_max' => $supplierProduct['us_delivery_days_max'] ?? null,
                'last_synced_at' => now(),
            ])->save();
            $this->storeQuote($lockedSource, $prepared, $actor);

            return $lockedSource->fresh(['product', 'currentPriceQuote', 'approvedPriceQuote']);
        });
    }

    /** @param array<string, mixed> $supplierProduct */
    public function refreshFromSupplier(ProductSource $source, array $supplierProduct): ProductSource
    {
        if ($this->positiveFloat($supplierProduct['weight_lb'] ?? null) === null && (float) $source->weight_lb > 0) {
            $supplierProduct['weight_lb'] = $source->weight_lb;
        }

        if ($this->positiveInteger($supplierProduct['us_delivery_days_max'] ?? null) === null && (int) $source->delivery_days_max > 0) {
            $supplierProduct['us_delivery_days_min'] = $source->delivery_days_min;
            $supplierProduct['us_delivery_days_max'] = $source->delivery_days_max;
        }

        if (isset($source->source_snapshot['extension_discount_percentage'])) {
            $supplierProduct['extension_discount_percentage'] = $source->source_snapshot['extension_discount_percentage'];
        }
        $supplierProduct = $this->normalizeToUsd($supplierProduct);
        $source->source_snapshot = $supplierProduct;
        $source->save();

        return $this->recalculate($source, [
            'supplier_price' => $supplierProduct['price'] ?? $source->supplier_price,
            'supplier_currency' => $supplierProduct['currency'] ?? $source->supplier_currency,
            'weight_lb' => $supplierProduct['weight_lb'] ?? $source->weight_lb,
            'delivery_days_min' => $supplierProduct['us_delivery_days_min'] ?? $source->delivery_days_min,
            'delivery_days_max' => $supplierProduct['us_delivery_days_max'] ?? $source->delivery_days_max,
        ]);
    }

    public function approve(ProductSource $source, User $actor, ?int $quoteId = null): ProductSource
    {
        return DB::transaction(function () use ($source, $actor, $quoteId): ProductSource {
            $lockedSource = ProductSource::query()->with('product')->lockForUpdate()->findOrFail($source->id);
            $quote = ProductPriceQuote::query()
                ->where('product_source_id', $lockedSource->id)
                ->whereKey($quoteId ?? $lockedSource->current_price_quote_id)
                ->lockForUpdate()
                ->first();

            if (! $quote || $quote->status !== 'proposed' || (float) $quote->proposed_price_ngn <= 0) {
                throw ValidationException::withMessages([
                    'pricing' => ['A complete proposed price must be calculated before approval.'],
                ]);
            }

            if ($lockedSource->approved_price_quote_id && $lockedSource->approved_price_quote_id !== $quote->id) {
                ProductPriceQuote::query()
                    ->whereKey($lockedSource->approved_price_quote_id)
                    ->where('status', 'approved')
                    ->update(['status' => 'superseded', 'updated_at' => now()]);
            }

            $quote->forceFill([
                'status' => 'approved',
                'approved_price_ngn' => $quote->proposed_price_ngn,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ])->save();

            $lockedSource->forceFill([
                'approved_price_quote_id' => $quote->id,
                'pricing_status' => 'approved',
                'pricing_approved_by' => $actor->id,
                'pricing_approved_at' => now(),
                'price_review_required' => false,
                'final_price_ngn' => $quote->approved_price_ngn,
                'cost_breakdown' => $quote->cost_breakdown,
                'validation_status' => 'approved',
                'sync_status' => 'imported',
            ])->save();
            $extensionDiscount = $this->existingImportDiscount($lockedSource);
            $productUpdates = ['price' => $quote->approved_price_ngn, 'currency' => 'NGN'];
            if ($lockedSource->product->compare_at_price !== null && (float) $lockedSource->product->compare_at_price <= (float) $quote->approved_price_ngn) {
                $productUpdates['compare_at_price'] = null;
                $productUpdates['discount_starts_at'] = null;
                $productUpdates['discount_ends_at'] = null;
            }
            $lockedSource->product->update($productUpdates);
            $this->syncVariantPricesForSource($lockedSource, (float) $quote->approved_price_ngn);
            if ($extensionDiscount !== null) {
                $this->applyImportDiscount($lockedSource->product, (float) $quote->approved_price_ngn, $extensionDiscount);
            }

            $this->auditEvents->record(
                action: 'product_price.quote_approved',
                actor: $actor,
                subject: $lockedSource,
                after: [
                    'quote_id' => $quote->id,
                    'approved_price_ngn' => $quote->approved_price_ngn,
                    'rules_version' => $quote->rules_version,
                ],
            );

            return $lockedSource->fresh(['product', 'currentPriceQuote', 'approvedPriceQuote']);
        });
    }

    /**
     * Recalculate a sourced product during a bulk queue run using preloaded context and
     * grouped SQL writes without triggering per-row cache invalidation storms.
     *
     * @param  array{rules: array<string, mixed>, rules_version: string, categories: Collection<int, Category>, rates: array<string, float>}  $context
     * @return array{outcome: string, discount_status: string}
     */
    public function recalculateForBatch(
        ProductSource $source,
        array $context,
        ?User $actor = null,
        bool $autoApprove = true,
        bool $preserveDiscounts = true,
    ): array {
        $product = $source->product;
        if (! $product || $product->trashed()) {
            return ['outcome' => 'skipped', 'discount_status' => 'none'];
        }

        $supplierProduct = array_merge($source->source_snapshot ?? [], [
            'price' => $source->supplier_price,
            'currency' => $source->supplier_currency,
            'weight_lb' => $source->weight_lb,
            'us_delivery_days_min' => $source->delivery_days_min,
            'us_delivery_days_max' => $source->delivery_days_max,
        ]);

        $prepared = $this->prepareQuote($supplierProduct, [
            'name' => $product->name,
            'description' => $product->description,
            'category_id' => $product->category_id,
            'subcategory_id' => $product->subcategory_id,
        ], $context);

        $currentQuote = $source->currentPriceQuote;
        $preparedBreakdown = $prepared['cost_breakdown'] ?? null;
        if (
            $currentQuote !== null
            && $prepared['status'] === 'proposed'
            && is_array($preparedBreakdown)
            && $currentQuote->supplier_currency === $prepared['supplier_currency']
            && round((float) $currentQuote->supplier_price, 4) === round((float) ($prepared['supplier_price'] ?? 0), 4)
            && $currentQuote->rules_version === $prepared['rules_version']
            && (float) ($currentQuote->cost_breakdown['supplier_market_rate_ngn'] ?? -1) === (float) ($preparedBreakdown['supplier_market_rate_ngn'] ?? -2)
            && (float) ($currentQuote->cost_breakdown['usd_market_rate_ngn'] ?? -1) === (float) ($preparedBreakdown['usd_market_rate_ngn'] ?? -2)
            && $currentQuote->proposed_price_ngn !== null
            && $prepared['proposed_price_ngn'] !== null
            && (float) $currentQuote->proposed_price_ngn === (float) $prepared['proposed_price_ngn']
            && ($source->pricing_status !== 'approved' || $source->approved_price_quote_id === $currentQuote->id)
        ) {
            return ['outcome' => 'skipped', 'discount_status' => 'none'];
        }

        return DB::transaction(function () use ($source, $prepared, $context, $actor, $autoApprove, $preserveDiscounts): array {
            $lockedSource = ProductSource::query()->lockForUpdate()->find($source->id);
            if (! $lockedSource) {
                return ['outcome' => 'skipped', 'discount_status' => 'none'];
            }

            $product = Product::query()->with('variants')->find($lockedSource->product_id);
            if (! $product) {
                return ['outcome' => 'skipped', 'discount_status' => 'none'];
            }

            $approvedQuote = $lockedSource->approved_price_quote_id
                ? ($source->approvedPriceQuote && $source->approvedPriceQuote->id === $lockedSource->approved_price_quote_id
                    ? $source->approvedPriceQuote
                    : ProductPriceQuote::query()->find($lockedSource->approved_price_quote_id))
                : null;

            $breakdown = $prepared['cost_breakdown'];
            $approvedPrice = (float) ($approvedQuote?->approved_price_ngn ?? 0);
            $proposedNgn = is_numeric($prepared['proposed_price_ngn'] ?? null)
                ? round((float) $prepared['proposed_price_ngn'], 2)
                : null;

            if (is_array($breakdown) && $approvedPrice > 0 && ($proposedNgn ?? 0) > 0) {
                $changeBasisPoints = (int) round(abs($proposedNgn - $approvedPrice) / $approvedPrice * 10000);
                $breakdown['change_from_approved_basis_points'] = $changeBasisPoints;
                $breakdown['urgent_review'] = $changeBasisPoints >= (int) $prepared['rules_snapshot']['pricing.reprice_threshold_basis_points'];
            }

            $wasApproved = $lockedSource->pricing_status === 'approved';
            $wasDraft = $product->status === 'draft';
            $shouldAutoApprove = $autoApprove
                && $wasApproved
                && $prepared['status'] === 'proposed'
                && $proposedNgn !== null
                && $proposedNgn > 0;

            $now = now();

            $quote = $lockedSource->priceQuotes()->create([
                'status' => $shouldAutoApprove ? 'approved' : $prepared['status'],
                'supplier_price' => $prepared['supplier_price'],
                'supplier_currency' => $prepared['supplier_currency'],
                'weight_lb' => $prepared['weight_lb'],
                'delivery_days_min' => $prepared['delivery_days_min'],
                'delivery_days_max' => $prepared['delivery_days_max'],
                'proposed_price_ngn' => $prepared['proposed_price_ngn'],
                'approved_price_ngn' => $shouldAutoApprove ? $proposedNgn : null,
                'cost_breakdown' => $breakdown,
                'rules_snapshot' => $prepared['rules_snapshot'],
                'rules_version' => $prepared['rules_version'],
                'missing_inputs' => $prepared['missing_inputs'] ?: null,
                'blocked_reasons' => $prepared['blocked_reasons'] ?: null,
                'requested_by' => $actor?->id,
                'approved_by' => $shouldAutoApprove ? $actor?->id : null,
                'quoted_at' => $prepared['quoted_at'],
                'approved_at' => $shouldAutoApprove ? $now : null,
            ]);

            if ($shouldAutoApprove && $lockedSource->approved_price_quote_id && $lockedSource->approved_price_quote_id !== $quote->id) {
                ProductPriceQuote::query()
                    ->whereKey($lockedSource->approved_price_quote_id)
                    ->where('status', 'approved')
                    ->update(['status' => 'superseded', 'updated_at' => $now]);
            }

            if ($shouldAutoApprove) {
                $lockedSource->forceFill([
                    'current_price_quote_id' => $quote->id,
                    'approved_price_quote_id' => $quote->id,
                    'pricing_status' => 'approved',
                    'pricing_approved_by' => $actor?->id,
                    'pricing_approved_at' => $now,
                    'price_review_required' => false,
                    'final_price_ngn' => $proposedNgn,
                    'cost_breakdown' => $breakdown,
                    'restriction_status' => 'approved',
                    'validation_status' => 'approved',
                    'sync_status' => 'imported',
                ])->save();
            } else {
                $lockedSource->forceFill([
                    'current_price_quote_id' => $quote->id,
                    'pricing_status' => $prepared['pricing_status'],
                    'price_review_required' => true,
                    'final_price_ngn' => $prepared['proposed_price_ngn'],
                    'cost_breakdown' => $breakdown,
                    'restriction_status' => $prepared['blocked_reasons'] === [] ? 'approved' : 'blocked',
                    'validation_status' => match ($prepared['pricing_status']) {
                        'pending_inputs' => 'manual_review',
                        'blocked' => 'rejected',
                        default => 'pricing_review',
                    },
                    'sync_status' => 'needs_review',
                ])->save();
            }

            $discountStatus = 'none';

            if (($shouldAutoApprove || ($wasDraft && $prepared['status'] === 'proposed')) && $proposedNgn !== null && $proposedNgn > 0) {
                $oldPrice = (float) $product->price;
                $oldCompareAt = $product->compare_at_price !== null ? (float) $product->compare_at_price : null;
                $hasPreservableDiscount = $preserveDiscounts
                    && $oldCompareAt !== null
                    && $oldPrice > 0
                    && $oldCompareAt > $oldPrice
                    && ($product->discount_ends_at === null || $now->isBefore($product->discount_ends_at));

                $totalCostNgn = (float) ($breakdown['total_cost_ngn'] ?? 0);
                $targetPrice = $proposedNgn;
                $targetCompareAt = null;
                $targetStartsAt = null;
                $targetEndsAt = null;
                $discountRatio = null;

                if ($hasPreservableDiscount) {
                    $ratio = $oldPrice / $oldCompareAt;
                    $candidateSale = round($proposedNgn * $ratio, 2);

                    if ($candidateSale > 0 && $candidateSale < $proposedNgn && ($totalCostNgn <= 0 || $candidateSale > $totalCostNgn)) {
                        $targetPrice = $candidateSale;
                        $targetCompareAt = $proposedNgn;
                        $targetStartsAt = $product->discount_starts_at;
                        $targetEndsAt = $product->discount_ends_at;
                        $discountRatio = $ratio;
                        $discountStatus = 'preserved';
                    } else {
                        $discountStatus = 'cleared';
                    }
                }

                $productUpdates = [
                    'price' => number_format($targetPrice, 2, '.', ''),
                    'compare_at_price' => $targetCompareAt === null ? null : number_format($targetCompareAt, 2, '.', ''),
                    'discount_starts_at' => $targetStartsAt,
                    'discount_ends_at' => $targetEndsAt,
                ];
                if ($shouldAutoApprove) {
                    $productUpdates['currency'] = 'NGN';
                }

                $product->forceFill($productUpdates);
                if ($product->isDirty()) {
                    $product->saveQuietly();
                }

                $lockedSource->setRelation('product', $product);
                $this->syncVariantPricesForSource(
                    $lockedSource,
                    $proposedNgn,
                    $context,
                    $discountRatio,
                    $discountRatio !== null ? $targetPrice : null,
                    true,
                );
            }

            $outcome = in_array($prepared['status'], ['blocked', 'pending_inputs'], true)
                ? $prepared['status']
                : 'updated';

            return [
                'outcome' => $outcome,
                'discount_status' => $discountStatus,
            ];
        });
    }

    /**
     * @param  Collection<int, Category>|null  $preloadedCategories
     * @return array{0: int, 1: string, 2: array<string, mixed>}
     */
    private function resolveProfitMarkup(
        mixed $categoryId,
        mixed $subcategoryId,
        int $defaultMarkupBasisPoints,
        ?Collection $preloadedCategories = null,
    ): array {
        $categoryIds = array_values(array_filter([
            is_numeric($categoryId) ? (int) $categoryId : null,
            is_numeric($subcategoryId) ? (int) $subcategoryId : null,
        ]));

        if ($categoryIds === []) {
            return [$defaultMarkupBasisPoints, 'global', []];
        }

        $categories = $preloadedCategories ?? Category::query()
            ->whereIn('id', $categoryIds)
            ->get(['id', 'parent_id', 'name', 'slug', 'profit_markup_basis_points'])
            ->keyBy('id');

        $category = is_numeric($categoryId) ? $categories->get((int) $categoryId) : null;
        $subcategory = is_numeric($subcategoryId) ? $categories->get((int) $subcategoryId) : null;

        if ($subcategory && $subcategory->profit_markup_basis_points !== null) {
            return [
                (int) $subcategory->profit_markup_basis_points,
                'subcategory',
                [
                    'category_id' => $category?->id,
                    'subcategory_id' => $subcategory->id,
                    'profit_markup_basis_points' => (int) $subcategory->profit_markup_basis_points,
                    'profit_markup_source' => 'subcategory',
                ],
            ];
        }

        if ($category && $category->profit_markup_basis_points !== null) {
            return [
                (int) $category->profit_markup_basis_points,
                'category',
                [
                    'category_id' => $category->id,
                    'subcategory_id' => $subcategory?->id,
                    'profit_markup_basis_points' => (int) $category->profit_markup_basis_points,
                    'profit_markup_source' => 'category',
                ],
            ];
        }

        return [$defaultMarkupBasisPoints, 'global', []];
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function rules(): array
    {
        $settings = BusinessSetting::query()
            ->where('group', 'pricing')
            ->whereIn('key', self::REQUIRED_RULES)
            ->get()
            ->keyBy('key');

        $missing = collect(self::REQUIRED_RULES)->reject(fn (string $key): bool => $settings->has($key));

        if ($missing->isNotEmpty()) {
            throw new LogicException('Missing pricing settings: '.$missing->implode(', '));
        }

        $rules = $settings->mapWithKeys(fn (BusinessSetting $setting): array => [$setting->key => $setting->value])->all();
        $versions = $settings->mapWithKeys(fn (BusinessSetting $setting): array => [$setting->key => $setting->version])->sortKeys()->all();

        return [$rules, hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR))];
    }

    /** @param array<int, string> $keywords */
    private function restrictedKeyword(string $text, array $keywords): ?string
    {
        $haystack = ' '.Str::lower($text).' ';

        foreach ($keywords as $keyword) {
            $normalized = trim(Str::lower((string) $keyword));

            if ($normalized !== '' && str_contains($haystack, $normalized)) {
                return $normalized;
            }
        }

        return null;
    }

    private function positiveFloat(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    private function positiveInteger(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function minorToNaira(int $minor): float
    {
        return $minor / 100;
    }

    public function landedCostNgnForProduct(Product $product): ?float
    {
        $source = $product->sources()
            ->with(['approvedPriceQuote', 'currentPriceQuote', 'priceQuotes'])
            ->latest('id')
            ->first();

        $quoteCost = $source?->approvedPriceQuote?->cost_breakdown['total_cost_ngn']
            ?? $source?->currentPriceQuote?->cost_breakdown['total_cost_ngn']
            ?? $source?->priceQuotes?->first()?->cost_breakdown['total_cost_ngn']
            ?? $source?->cost_breakdown['total_cost_ngn']
            ?? null;

        if ($quoteCost !== null && is_numeric($quoteCost) && (float) $quoteCost > 0) {
            return round((float) $quoteCost, 2);
        }

        if ($product->cost_price !== null && is_numeric($product->cost_price) && (float) $product->cost_price > 0) {
            return round((float) $product->cost_price, 2);
        }

        return null;
    }

    public function assertDiscountPreservesProfit(Product $product, float $discountedPrice, ?float $regularPrice = null): void
    {
        $landedCost = $this->landedCostNgnForProduct($product);
        if ($landedCost === null || $landedCost <= 0) {
            return;
        }

        if ($discountedPrice <= $landedCost) {
            $maxDiscountNote = '';
            $base = $regularPrice ?? (float) ($product->compare_at_price ?: $product->price);
            if ($base > $landedCost) {
                $maxPct = floor((1 - ($landedCost / $base)) * 10000) / 100;
                $maxDiscountNote = sprintf(' Maximum discount preserving profit is %.2f%%.', max(0.0, $maxPct));
            }

            throw new UnexpectedValueException(
                sprintf(
                    'Discounted price (₦%s) must remain above landed cost (₦%s) so profit stays positive.%s',
                    number_format($discountedPrice, 2),
                    number_format($landedCost, 2),
                    $maxDiscountNote,
                )
            );
        }
    }

    public function applyImportDiscount(Product $product, float $regularPrice, float $percentage): void
    {
        $discountedPrice = static function (float $price) use ($percentage): float {
            $salePrice = round($price * (1 - $percentage / 100), 2);
            if ($salePrice <= 0 || $salePrice >= $price) {
                throw new UnexpectedValueException('The discount must produce a positive sale price below the regular price.');
            }

            return $salePrice;
        };

        $salePrice = $discountedPrice($regularPrice);
        $this->assertDiscountPreservesProfit($product, $salePrice, $regularPrice);

        $product->update([
            'price' => $salePrice,
            'compare_at_price' => $regularPrice,
            'discount_starts_at' => null,
            'discount_ends_at' => null,
        ]);

        foreach ($product->variants()->where('price', '>', 0)->get() as $variant) {
            $regularVariantPrice = $variant->hasOwnCompareAtPrice()
                ? (float) $variant->compare_at_price
                : (float) $variant->price;

            $variant->update([
                'price' => $discountedPrice($regularVariantPrice),
                'compare_at_price' => number_format($regularVariantPrice, 2, '.', ''),
            ]);
        }
    }

    private function existingImportDiscount(ProductSource $source): ?float
    {
        $percentage = $source->source_snapshot['extension_discount_percentage'] ?? null;
        $product = $source->product;
        if ($percentage === null || ! $product?->hasActiveDiscount() || $product->discount_starts_at || $product->discount_ends_at) {
            return null;
        }

        // An administrator may have replaced the imported discount.
        $expected = round((float) $product->compare_at_price * (1 - (float) $percentage / 100), 2);

        return $expected === (float) $product->price ? (float) $percentage : null;
    }

    /**
     * @param  array{rules?: array<string, mixed>, rules_version?: string, categories?: Collection<int, Category>, rates?: array<string, float>}|null  $context
     */
    public function syncVariantPricesForSource(
        ProductSource $source,
        float $baseNgnPrice,
        ?array $context = null,
        ?float $discountRatio = null,
        ?float $baseSaleNgn = null,
        bool $batchWrite = false,
    ): void {
        if ($baseNgnPrice <= 0 || ! $source->product) {
            return;
        }

        $product = $source->product;
        $productVariants = $batchWrite && $product->relationLoaded('variants')
            ? $product->variants
            : $product->variants()->get();
        if ($productVariants->isEmpty()) {
            return;
        }

        $baseSupplierPrice = (float) ($source->supplier_price ?? 0);
        $sourceVariants = is_array($source->variants) ? $source->variants : [];
        $sourceByVariantId = [];
        $sourceBySku = [];

        foreach ($sourceVariants as $idx => $sv) {
            if (! is_array($sv)) {
                continue;
            }
            if (! empty($sv['variant_id'])) {
                $sourceByVariantId[(int) $sv['variant_id']] = [$idx, $sv];
            }
            if (! empty($sv['sku'])) {
                $sourceBySku[(string) $sv['sku']] = [$idx, $sv];
            }
        }

        $quoteCache = [];
        $sourceVariantsModified = false;
        $groupedUpdates = [];
        $applyDiscount = $discountRatio !== null && $discountRatio > 0 && $discountRatio < 1;

        foreach ($productVariants as $variant) {
            $match = $sourceByVariantId[$variant->id] ?? $sourceBySku[$variant->sku] ?? null;
            $sv = $match[1] ?? null;
            $svIdx = $match[0] ?? null;

            $varSupplierPrice = is_array($sv) && isset($sv['price']) && is_numeric($sv['price']) && (float) $sv['price'] > 0
                ? (float) $sv['price']
                : $baseSupplierPrice;

            $variantRegularNgn = round($baseNgnPrice, 2);

            if ($varSupplierPrice > 0 && $baseSupplierPrice > 0 && abs($varSupplierPrice - $baseSupplierPrice) >= 0.01) {
                $priceKey = number_format($varSupplierPrice, 4, '.', '');
                if (! array_key_exists($priceKey, $quoteCache)) {
                    $varQuote = $this->prepareQuote(
                        [
                            'price' => $varSupplierPrice,
                            'currency' => $source->supplier_currency,
                            'weight_lb' => $source->weight_lb,
                            'us_delivery_days_min' => $source->delivery_days_min,
                            'us_delivery_days_max' => $source->delivery_days_max,
                            'title' => $product->name,
                            'description' => $product->description,
                        ],
                        [
                            'name' => $product->name,
                            'description' => $product->description,
                            'category_id' => $product->category_id,
                            'subcategory_id' => $product->subcategory_id,
                        ],
                        $context,
                    );
                    $quoteCache[$priceKey] = isset($varQuote['proposed_price_ngn']) && (float) $varQuote['proposed_price_ngn'] > 0
                        ? round((float) $varQuote['proposed_price_ngn'], 2)
                        : round(($varSupplierPrice / $baseSupplierPrice) * $baseNgnPrice, 2);
                }
                $variantRegularNgn = $quoteCache[$priceKey];
            } elseif (! $variant->hasOwnPrice()) {
                $variantRegularNgn = round($baseNgnPrice, 2);
            }

            if ($applyDiscount) {
                $varSale = ($baseSaleNgn !== null && abs($variantRegularNgn - $baseNgnPrice) < 0.01)
                    ? round($baseSaleNgn, 2)
                    : round($variantRegularNgn * $discountRatio, 2);

                if ($varSale > 0 && $varSale < $variantRegularNgn) {
                    $targetPrice = $varSale;
                    $targetCompareAt = $variantRegularNgn;
                } else {
                    $targetPrice = $variantRegularNgn;
                    $targetCompareAt = null;
                }
            } else {
                $targetPrice = $variantRegularNgn;
                $targetCompareAt = null;
            }

            if ($batchWrite) {
                $currentPrice = $variant->price !== null ? round((float) $variant->price, 2) : null;
                $currentCompareAt = $variant->compare_at_price !== null ? round((float) $variant->compare_at_price, 2) : null;

                if ($currentPrice !== $targetPrice || $currentCompareAt !== $targetCompareAt) {
                    $priceStr = number_format($targetPrice, 2, '.', '');
                    $compareAtStr = $targetCompareAt === null ? null : number_format($targetCompareAt, 2, '.', '');
                    $groupKey = $priceStr.'|'.($compareAtStr ?? 'null');
                    if (! isset($groupedUpdates[$groupKey])) {
                        $groupedUpdates[$groupKey] = [
                            'price' => $priceStr,
                            'compare_at_price' => $compareAtStr,
                            'ids' => [],
                        ];
                    }
                    $groupedUpdates[$groupKey]['ids'][] = $variant->id;
                }
            } elseif ((float) $variant->price !== $targetPrice || ($variant->compare_at_price !== null ? round((float) $variant->compare_at_price, 2) : null) !== $targetCompareAt) {
                $variant->update([
                    'price' => $targetPrice,
                    'compare_at_price' => $targetCompareAt,
                ]);
            }

            if ($svIdx !== null && isset($sourceVariants[$svIdx]) && is_array($sourceVariants[$svIdx])) {
                $nextVarSupplierPrice = $varSupplierPrice > 0 ? $varSupplierPrice : null;
                $existingPrice = $sourceVariants[$svIdx]['price'] ?? null;
                $existingProposed = $sourceVariants[$svIdx]['proposed_price_ngn'] ?? null;
                if ($existingPrice !== $nextVarSupplierPrice || $existingProposed !== $variantRegularNgn) {
                    $sourceVariants[$svIdx]['price'] = $nextVarSupplierPrice;
                    $sourceVariants[$svIdx]['proposed_price_ngn'] = $variantRegularNgn;
                    $sourceVariantsModified = true;
                }
            }
        }

        if ($batchWrite && $groupedUpdates !== []) {
            $now = now();
            foreach ($groupedUpdates as $group) {
                DB::table('product_variants')
                    ->whereIn('id', $group['ids'])
                    ->update([
                        'price' => $group['price'],
                        'compare_at_price' => $group['compare_at_price'],
                        'updated_at' => $now,
                    ]);
            }
        }

        if ($sourceVariantsModified) {
            $source->forceFill(['variants' => $sourceVariants])->save();
        }
    }
}
