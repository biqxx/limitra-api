<?php

namespace App\Jobs;

use App\Services\Sourcing\ProductRecategorizationService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessProductRecategorizationBatchJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 45, 90];

    public int $timeout = 150;

    /** @param list<int> $productIds */
    public function __construct(
        public readonly int $runId,
        public readonly array $productIds,
    ) {
        $this->onQueue('ai');
    }

    public function handle(ProductRecategorizationService $service): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $service->processProductBatch($this->runId, $this->productIds);
    }

    public function failed(Throwable $exception): void
    {
        app(ProductRecategorizationService::class)->recordBatchFailure($this->runId, $exception->getMessage());
    }
}
