<?php

namespace App\Console\Commands;

use App\Services\AI\AiTopPicksService;
use Illuminate\Console\Command;

class RefreshAiTopPicksCommand extends Command
{
    protected $signature = 'ai:refresh-top-picks {--limit=10 : Number of homepage Top Picks to curate (4-20)}';

    protected $description = 'Use AI to ideate hot Nigerian purchases, search Limitra catalog, verify quality & diversity, and publish homepage Top Picks';

    public function handle(AiTopPicksService $topPicks): int
    {
        $limit = max(4, min(20, (int) $this->option('limit')));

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
