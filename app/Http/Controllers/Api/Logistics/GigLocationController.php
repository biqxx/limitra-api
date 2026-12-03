<?php

namespace App\Http\Controllers\Api\Logistics;

use App\Http\Controllers\Api\BaseController;
use App\Services\Logistics\GigLogisticsService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class GigLocationController extends BaseController
{
    public function stations(GigLogisticsService $gig): JsonResponse
    {
        try {
            return $this->success($gig->stations());
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }
    }

    public function serviceCentres(int $stationId, GigLogisticsService $gig): JsonResponse
    {
        try {
            return $this->success($gig->serviceCentres($stationId));
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }
    }

    public function pickupTypes(GigLogisticsService $gig): JsonResponse
    {
        return $this->success($gig->pickupTypes());
    }
}
