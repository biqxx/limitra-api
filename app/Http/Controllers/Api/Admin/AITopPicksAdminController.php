<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\ProductResource;
use App\Services\AI\AiTopPicksService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AITopPicksAdminController extends BaseController
{
    public function show(Request $request, AiTopPicksService $topPicks): JsonResponse
    {
        $stored = $topPicks->storedSelection();
        $resolved = $topPicks->resolveForHome(limit: AiTopPicksService::DEFAULT_HOME_LIMIT);

        return $this->success([
            'source' => $stored['source'] ?? 'hybrid',
            'model' => $stored['model'] ?? null,
            'generated_at' => $stored['generated_at'] ?? null,
            'total_curated' => is_array($stored['product_ids'] ?? null) ? count($stored['product_ids']) : 0,
            'concepts' => $stored['concepts'] ?? [],
            'picks' => $stored['picks'] ?? [],
            'products' => ProductResource::collection($resolved)->resolve($request),
        ], 'AI Top Picks retrieved.');
    }

    public function refresh(Request $request, AiTopPicksService $topPicks): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:10', 'max:150'],
        ]);

        $limit = (int) ($validated['limit'] ?? AiTopPicksService::DEFAULT_CURATED_LIMIT);
        $actorId = auth('api')->id();
        $result = $topPicks->refresh(limit: $limit, actorId: is_numeric($actorId) ? (int) $actorId : null);
        $resolved = $topPicks->resolveForHome(limit: AiTopPicksService::DEFAULT_HOME_LIMIT);

        return $this->success([
            'source' => $result['source'],
            'model' => $result['model'],
            'generated_at' => $result['generated_at'],
            'total_curated' => count($result['product_ids'] ?? []),
            'error' => $result['error'],
            'concepts' => $result['concepts'],
            'picks' => $result['picks'],
            'products' => ProductResource::collection($resolved)->resolve($request),
        ], 'AI Top Picks refreshed.');
    }
}
