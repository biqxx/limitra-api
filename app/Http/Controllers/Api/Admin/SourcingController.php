<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\ProductSourceResource;
use App\Models\Product\ProductSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SourcingController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $includeFull = $request->boolean('include_variants');
        $relations = $includeFull
            ? ['product.category', 'product.subcategory', 'product.productImages', 'product.specifications', 'product.variants', 'currentPriceQuote', 'approvedPriceQuote']
            : ['product.category:id,name,slug', 'product.subcategory:id,name,slug', 'product.productImages', 'currentPriceQuote', 'approvedPriceQuote'];

        $sources = ProductSource::query()
            ->with($relations)
            ->latest('id')
            ->paginate($perPage);

        return $this->success([
            'items' => ProductSourceResource::collection($sources->getCollection())->resolve($request),
            'pagination' => [
                'current_page' => $sources->currentPage(),
                'last_page' => $sources->lastPage(),
                'per_page' => $sources->perPage(),
                'total' => $sources->total(),
            ],
        ]);
    }
}
