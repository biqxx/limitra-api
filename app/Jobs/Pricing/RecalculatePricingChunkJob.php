<?php

namespace App\Jobs\Pricing;

use App\Models\Product\PricingRecalculationRun;
use App\Models\Product\ProductSource;
use App\Models\User;
use App\Services\Sourcing\ProductPricingService;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class RecalculatePricingChunkJob implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60, 180];

    public int $timeout = 180;

    /**
     * @param  list<int>  $sourceIds
     */
    public function __construct(
        public readonly int $runId,
        public readonly array $sourceIds,
    ) {
        $this->onQueue('pricing');
    }

    public function handle(ProductPricingService $pricing): void
    {
        if ($this->batch()?->cancelled() || $this->sourceIds === []) {
            return;
        }

        $run = PricingRecalculationRun::query()->find($this->runId);
        if (! $run || $run->status !== PricingRecalculationRun::STATUS_PROCESSING) {
            return;
        }

        $actor = $run->triggered_by ? User::query()->find($run->triggered_by) : null;

        $sources = ProductSource::query()
            ->with(['product.variants', 'currentPriceQuote', 'approvedPriceQuote'])
            ->whereIn('id', $this->sourceIds)
            ->orderBy('id')
            ->get();

        if ($sources->isEmpty()) {
            return;
        }

        $currencies = $sources
            ->pluck('supplier_currency')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $context = $pricing->buildBatchContext($currencies);

        $processed = 0;
        $updated = 0;
        $skipped = 0;
        $failed = 0;
        $discountsPreserved = 0;
        $discountsCleared = 0;
        $errors = [];

        foreach ($sources as $index => $source) {
            if ($index > 0 && $index % 25 === 0) {
                if (
                    $this->batch()?->cancelled()
                    || PricingRecalculationRun::query()->whereKey($this->runId)->value('status') !== PricingRecalculationRun::STATUS_PROCESSING
                ) {
                    break;
                }
            }

            try {
                $result = $pricing->recalculateForBatch(
                    $source,
                    $context,
                    $actor,
                    (bool) $run->auto_approve,
                    (bool) $run->preserve_discounts,
                );

                $processed++;
                if ($result['outcome'] === 'updated') {
                    $updated++;
                } else {
                    $skipped++;
                }

                if ($result['discount_status'] === 'preserved') {
                    $discountsPreserved++;
                } elseif ($result['discount_status'] === 'cleared') {
                    $discountsCleared++;
                }
            } catch (Throwable $exception) {
                $processed++;
                $failed++;

                if (count($errors) < 10) {
                    $errors[] = [
                        'source_id' => $source->id,
                        'product_id' => $source->product_id,
                        'message' => Str::limit($exception->getMessage(), 240),
                    ];
                }
            }
        }

        if ($processed > 0) {
            PricingRecalculationRun::query()
                ->whereKey($this->runId)
                ->update([
                    'processed_sources' => DB::raw('processed_sources + '.(int) $processed),
                    'updated_sources' => DB::raw('updated_sources + '.(int) $updated),
                    'skipped_sources' => DB::raw('skipped_sources + '.(int) $skipped),
                    'failed_sources' => DB::raw('failed_sources + '.(int) $failed),
                    'discounts_preserved' => DB::raw('discounts_preserved + '.(int) $discountsPreserved),
                    'discounts_cleared' => DB::raw('discounts_cleared + '.(int) $discountsCleared),
                    'updated_at' => now(),
                ]);
        }

        if ($errors !== []) {
            DB::transaction(function () use ($errors): void {
                $locked = PricingRecalculationRun::query()->lockForUpdate()->find($this->runId);
                if (! $locked) {
                    return;
                }

                $existing = is_array($locked->error_sample) ? $locked->error_sample : [];
                $merged = array_slice(array_merge($existing, $errors), 0, 20);
                $locked->forceFill(['error_sample' => $merged])->save();
            });
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            report($exception);
        }
    }
}
