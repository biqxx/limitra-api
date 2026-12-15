<?php

namespace App\Jobs\Pricing;

use App\Models\Product\PricingRecalculationRun;
use App\Services\Sourcing\PricingRecalculationDispatcher;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class DispatchPricingRecalculationRunJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    public int $timeout = 120;

    public function __construct(public readonly int $runId)
    {
        $this->onQueue('pricing');
    }

    public function handle(PricingRecalculationDispatcher $dispatcher): void
    {
        $claimed = DB::transaction(function (): ?PricingRecalculationRun {
            $run = PricingRecalculationRun::query()->lockForUpdate()->find($this->runId);
            if (! $run || $run->status !== PricingRecalculationRun::STATUS_QUEUED) {
                return null;
            }

            $run->forceFill([
                'status' => PricingRecalculationRun::STATUS_PROCESSING,
                'started_at' => now(),
            ])->save();

            return $run;
        });

        if (! $claimed) {
            return;
        }

        $sourceIds = $dispatcher->matchingSourceIds($claimed->scope_payload ?? []);

        $fresh = $claimed->fresh();
        if (! $fresh || $fresh->status !== PricingRecalculationRun::STATUS_PROCESSING) {
            return;
        }

        if ($sourceIds === []) {
            $fresh->forceFill([
                'total_sources' => 0,
                'status' => PricingRecalculationRun::STATUS_COMPLETED,
                'completed_at' => now(),
            ])->save();

            return;
        }

        $fresh->forceFill([
            'total_sources' => count($sourceIds),
        ])->save();

        $chunkSize = max(10, (int) config('catalog.pricing_recalculation_chunk_size', 75));
        $runId = $fresh->id;
        $jobs = array_map(
            static fn (array $chunk): RecalculatePricingChunkJob => new RecalculatePricingChunkJob($runId, $chunk),
            array_chunk($sourceIds, $chunkSize),
        );

        $batch = Bus::batch($jobs)
            ->name("pricing-recalc:{$runId}")
            ->onQueue('pricing')
            ->allowFailures()
            ->finally(static function (Batch $batch) use ($runId): void {
                app(PricingRecalculationDispatcher::class)->finalizeRun($runId, $batch);
            })
            ->dispatch();

        $latest = PricingRecalculationRun::query()->find($runId);
        if (! $latest || $latest->status !== PricingRecalculationRun::STATUS_PROCESSING) {
            $batch->cancel();

            return;
        }

        $latest->forceFill([
            'batch_id' => $batch->id,
        ])->save();
    }

    public function failed(?Throwable $exception): void
    {
        $run = PricingRecalculationRun::query()->find($this->runId);
        if ($run && $run->isActive()) {
            $errors = is_array($run->error_sample) ? $run->error_sample : [];
            if ($exception !== null && count($errors) < 20) {
                $errors[] = [
                    'source_id' => null,
                    'product_id' => null,
                    'message' => Str::limit($exception->getMessage(), 300),
                ];
            }

            $run->forceFill([
                'status' => PricingRecalculationRun::STATUS_FAILED,
                'error_sample' => $errors !== [] ? $errors : null,
                'completed_at' => now(),
            ])->save();
        }

        if ($exception !== null) {
            report($exception);
        }
    }
}
