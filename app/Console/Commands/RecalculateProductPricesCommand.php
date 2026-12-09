<?php

namespace App\Console\Commands;

use App\Models\Product\ProductSource;
use App\Models\User;
use App\Services\Catalog\CatalogCache;
use App\Services\Sourcing\ProductPricingService;
use Illuminate\Console\Command;
use Throwable;
use UnexpectedValueException;

class RecalculateProductPricesCommand extends Command
{
    protected $signature = 'pricing:recalculate-all
        {--apply-active : Also update active storefront product & variant prices whose quote is not approved}
        {--actor-id= : Optional admin user ID recorded on recalculated quotes}';

    protected $description = 'Recalculate prices for all sourced products using the current supplier-first pricing rules';

    public function handle(ProductPricingService $pricing, CatalogCache $catalogCache): int
    {
        $actorId = $this->option('actor-id');
        $actor = $actorId
            ? User::query()->find((int) $actorId)
            : User::query()->where('role', 'admin')->orderBy('id')->first();

        $applyActive = (bool) $this->option('apply-active');
        $processed = 0;
        $approved = 0;
        $activeUpdated = 0;
        $skipped = 0;
        $failed = 0;

        ProductSource::query()
            ->with(['product', 'approvedPriceQuote'])
            ->whereNotNull('supplier_price')
            ->where('supplier_price', '>', 0)
            ->whereNotNull('supplier_currency')
            ->chunkById(50, function ($sources) use (
                $pricing,
                $actor,
                $applyActive,
                &$processed,
                &$approved,
                &$activeUpdated,
                &$skipped,
                &$failed,
            ): void {
                foreach ($sources as $source) {
                    $product = $source->product;
                    if (! $product) {
                        $skipped++;
                        continue;
                    }

                    $wasApproved = $source->pricing_status === 'approved';
                    $wasActive = $product->status === 'active';

                    try {
                        $recalculated = $pricing->recalculate($source, [], $actor);
                        $processed++;

                        $quote = $recalculated->currentPriceQuote;
                        $proposedNgn = $quote && is_numeric($quote->proposed_price_ngn)
                            ? (float) $quote->proposed_price_ngn
                            : 0.0;

                        if ($wasApproved && $quote && $quote->status === 'proposed' && $proposedNgn > 0 && $actor) {
                            try {
                                $pricing->approve($recalculated, $actor, $quote->id);
                            } catch (UnexpectedValueException) {
                                // Clear stale import discount if the new lower regular price would violate profit floor.
                                $product->refresh()->update([
                                    'compare_at_price' => null,
                                    'discount_starts_at' => null,
                                    'discount_ends_at' => null,
                                ]);
                                $pricing->approve($recalculated->fresh(['product', 'currentPriceQuote']), $actor, $quote->id);
                            }
                            $approved++;
                        } elseif ($applyActive && $wasActive && $proposedNgn > 0) {
                            $product->refresh();
                            $updates = ['price' => $proposedNgn, 'currency' => 'NGN'];
                            if ($product->compare_at_price !== null && (float) $product->compare_at_price <= $proposedNgn) {
                                $updates['compare_at_price'] = null;
                                $updates['discount_starts_at'] = null;
                                $updates['discount_ends_at'] = null;
                            }
                            $product->update($updates);
                            $pricing->syncVariantPricesForSource($recalculated->fresh(['product']), $proposedNgn);
                            $activeUpdated++;
                        }
                    } catch (Throwable $exception) {
                        $failed++;
                        $this->warn("Source #{$source->id} (Product #{$product->id}) failed: {$exception->getMessage()}");
                    }
                }
            });

        $catalogCache->invalidateProducts();

        $this->info("Recalculated={$processed} Approved={$approved} ActiveUpdated={$activeUpdated} Skipped={$skipped} Failed={$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
