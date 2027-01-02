<?php

namespace App\Console\Commands;

use App\Jobs\AI\RefreshAiTopPicksJob;
use App\Services\AI\AiTopPicksService;
use Illuminate\Console\Command;

class RefreshAiTopPicksCommand extends Command
{
    protected $signature = 'ai:refresh-top-picks {--limit=100 : Number of curated Top Picks to store (10-150)} {--dispatch : Queue the refresh job asynchronously instead of running inline}';

    protected $description = 'Use AI to ideate hot Nigerian purchases, search Limitra catalog per category, verify quality & diversity, and publish 100 Top Picks';

    public function handle(AiTopPicksService $topPicks): int
    {
        $limit = max(10, min(150, (int) $this->option('limit')));

        if ($this->option('dispatch')) {
            RefreshAiTopPicksJob::dispatch($limit);
            $this->info("Dispatched RefreshAiTopPicksJob (target: {$limit} picks).");

            return self::SUCCESS;
        }

        $this->info("Running AI Top Picks curation (target: {$limit} picks)...");
        $result = $topPicks->refresh(limit: $limit);

        $count = count($result['product_ids'] ?? []);
        $source = (string) ($result['source'] ?? 'hybrid');
        $model = (string) ($result['model'] ?? 'none');
        $concepts = count($result['concepts'] ?? []);

        $this->info("Published {$count} Top Picks (source={$source}, model={$model}, concepts={$concepts}).");

        if (! empty($result['error'])) {
            $this->warn('Fallback note: '.$result['error']);
        }

        return self::SUCCESS;
    }
}
