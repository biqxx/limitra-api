<?php

namespace App\Console\Commands;

use App\Models\Product\ProductCategoryRun;
use App\Models\User;
use App\Services\Sourcing\ProductRecategorizationService;
use Illuminate\Console\Command;

class RecategorizeProductsAiCommand extends Command
{
    protected $signature = 'products:recategorize-ai
        {--scope=all : Scope to scan (all, active, draft, categories)}
        {--categories= : Comma-separated parent category IDs when scope=categories}
        {--limit= : Optional maximum number of products to scan}
        {--batch-size=25 : Products per AI request (5-50)}
        {--no-cascade : Disable 2nd-pass AI verification on medium confidence}
        {--sync : Run synchronously in this process instead of queueing}
        {--apply-run= : Apply suggestions from an existing run ID}
        {--min-confidence=0.90 : Minimum confidence when applying pending suggestions}
        {--approved-only : Only apply explicitly approved suggestions}
        {--recalculate-prices : Trigger background price recalculation after applying}
        {--rollback-run= : Roll back all applied suggestions for a run ID}
        {--actor-email=a.dunju@limitra.com.ng : Email of the owner user attributed to this action}';

    protected $description = 'Run, apply, or roll back AI bulk product recategorization scans.';

    public function handle(ProductRecategorizationService $service): int
    {
        $actorEmail = strtolower(trim((string) $this->option('actor-email')));
        $actor = User::query()->whereRaw('LOWER(email) = ?', [$actorEmail])->first();

        if (! $actor) {
            $this->error("Actor user not found for email: {$actorEmail}");

            return self::FAILURE;
        }

        if ($rollbackId = $this->option('rollback-run')) {
            $run = ProductCategoryRun::query()->find((int) $rollbackId);
            if (! $run) {
                $this->error("Run #{$rollbackId} not found.");

                return self::FAILURE;
            }

            $result = $service->rollbackRun($run, $actor);
            $this->info("Rolled back run #{$run->id}: restored {$result['restored_count']} products.");

            return self::SUCCESS;
        }

        if ($applyId = $this->option('apply-run')) {
            $run = ProductCategoryRun::query()->find((int) $applyId);
            if (! $run) {
                $this->error("Run #{$applyId} not found.");

                return self::FAILURE;
            }

            $result = $service->applyRun(
                $run,
                $actor,
                (float) $this->option('min-confidence'),
                (bool) $this->option('approved-only'),
                (bool) $this->option('recalculate-prices'),
            );

            $this->info("Applied run #{$run->id}: {$result['applied_count']} updated, {$result['skipped_count']} skipped.");
            if ($result['pricing_run_id']) {
                $this->info("Queued pricing recalculation run #{$result['pricing_run_id']}.");
            }

            return self::SUCCESS;
        }

        $categoryIds = array_values(array_filter(array_map(
            'intval',
            explode(',', (string) $this->option('categories')),
        )));

        $run = $service->startRun(
            $actor,
            [
                'scope' => (string) $this->option('scope'),
                'category_ids' => $categoryIds,
                'limit' => $this->option('limit') !== null ? (int) $this->option('limit') : null,
                'batch_size' => (int) $this->option('batch-size'),
                'use_cascade' => ! (bool) $this->option('no-cascade'),
            ],
            (bool) $this->option('sync'),
        );

        $this->info("Run #{$run->id} status={$run->status} total={$run->total_products} processed={$run->processed_products} suggested_changes={$run->suggested_changes}");

        return self::SUCCESS;
    }
}
