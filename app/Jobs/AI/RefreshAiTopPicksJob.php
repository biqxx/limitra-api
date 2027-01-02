<?php

namespace App\Jobs\AI;

use App\Services\AI\AiTopPicksService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RefreshAiTopPicksJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public array $backoff = [15, 60];

    public int $timeout = 180;

    public function __construct(
        public int $limit = AiTopPicksService::DEFAULT_CURATED_LIMIT,
        public ?int $actorId = null,
    ) {}

    public function handle(AiTopPicksService $topPicks): void
    {
        $lock = Cache::lock('ai:top-picks:refresh-running', 240);
        if (! $lock->get()) {
            return;
        }

        try {
            $topPicks->refresh(limit: $this->limit, actorId: $this->actorId);
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception) {
            report($exception);
        }
    }
}
