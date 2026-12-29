<?php

namespace App\Http\Controllers\Api\Admin\Analytics;

use App\Http\Controllers\Api\BaseController;
use App\Http\Requests\Analytics\DateRangeRequest;
use App\Services\Analytics\AnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class ConversionController extends BaseController
{
    public function __construct(private readonly AnalyticsService $analytics) {}

    public function __invoke(DateRangeRequest $request): JsonResponse
    {
        $from = $request->from();
        $to = $request->to();
        $groupBy = $request->groupBy();
        $key = 'admin:analytics:conversion:v1:'.hash('xxh128', "{$from?->toIso8601String()}|{$to?->toIso8601String()}|{$groupBy}");

        $data = Cache::remember($key, 60, fn () => $this->analytics->getConversionStats($from, $to, $groupBy));

        return $this->success($data);
    }
}
