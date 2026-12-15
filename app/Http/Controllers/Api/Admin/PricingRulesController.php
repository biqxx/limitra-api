<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ApiErrorCode;
use App\Http\Controllers\Api\BaseController;
use App\Models\Product\Category;
use App\Models\Product\PricingRecalculationRun;
use App\Models\User;
use App\Services\Auth\PermissionResolver;
use App\Services\Catalog\CatalogCache;
use App\Services\Settings\BusinessSettingsService;
use App\Services\Sourcing\PricingRecalculationDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PricingRulesController extends BaseController
{
    public function save(
        Request $request,
        BusinessSettingsService $settingsService,
        PricingRecalculationDispatcher $dispatcher,
        CatalogCache $catalogCache,
        PermissionResolver $permissions,
    ): JsonResponse {
        $actor = $request->user();
        if (! $actor instanceof User) {
            return $this->error('Unauthenticated.', 401, code: ApiErrorCode::Unauthenticated);
        }

        $rawSettings = $request->input('settings');
        $rawCategoryMarkups = $request->input('category_markups');
        $requestsSettings = is_array($rawSettings) && $rawSettings !== [];
        $requestsCategories = is_array($rawCategoryMarkups) && $rawCategoryMarkups !== [];

        if ($requestsSettings && ! $permissions->allowsAll($actor, ['settings.manage'])) {
            return $this->error('Forbidden. Insufficient permissions.', 403, code: ApiErrorCode::Forbidden);
        }

        if ($requestsCategories && ! $permissions->allowsAll($actor, ['catalog.update'])) {
            return $this->error('Forbidden. Insufficient permissions.', 403, code: ApiErrorCode::Forbidden);
        }

        if (! $requestsSettings && ! $requestsCategories && ! $permissions->allowsAll($actor, ['settings.manage'])) {
            return $this->error('Forbidden. Insufficient permissions.', 403, code: ApiErrorCode::Forbidden);
        }

        $data = $request->validate([
            'settings' => ['sometimes', 'array', 'max:50'],
            'settings.*.key' => ['required', 'string', 'distinct', 'starts_with:pricing.'],
            'settings.*.value' => ['present'],
            'category_markups' => ['sometimes', 'array', 'max:500'],
            'category_markups.*.id' => ['required', 'integer', 'distinct', 'exists:categories,id'],
            'category_markups.*.profit_markup_basis_points' => ['present', 'nullable', 'integer', 'between:0,100000'],
        ]);

        $settingsInput = $data['settings'] ?? [];
        $categoryMarkups = $data['category_markups'] ?? [];

        if ($settingsInput === [] && $categoryMarkups === []) {
            return $this->error('At least one setting or category markup change is required.', 422);
        }

        $changedSettingKeys = [];
        $changedCategoryIds = [];
        $changedSubcategoryIds = [];

        DB::transaction(function () use (
            $settingsInput,
            $categoryMarkups,
            $actor,
            $settingsService,
            $catalogCache,
            &$changedSettingKeys,
            &$changedCategoryIds,
            &$changedSubcategoryIds,
        ): void {
            if ($categoryMarkups !== []) {
                $ids = array_map(static fn (array $item): int => (int) $item['id'], $categoryMarkups);
                $categories = Category::query()
                    ->whereIn('id', $ids)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($categoryMarkups as $item) {
                    /** @var Category|null $category */
                    $category = $categories->get((int) $item['id']);
                    if (! $category) {
                        continue;
                    }

                    $this->authorize('update', $category);

                    $currentBp = $category->profit_markup_basis_points === null
                        ? null
                        : (int) $category->profit_markup_basis_points;
                    $nextBp = $item['profit_markup_basis_points'] === null
                        ? null
                        : (int) $item['profit_markup_basis_points'];

                    if ($currentBp === $nextBp) {
                        continue;
                    }

                    $category->forceFill(['profit_markup_basis_points' => $nextBp])->saveQuietly();

                    if ($category->parent_id !== null) {
                        $changedSubcategoryIds[] = $category->id;
                    } else {
                        $changedCategoryIds[] = $category->id;
                    }
                }
            }

            if ($settingsInput !== []) {
                $result = $settingsService->updateWithChangedKeys($settingsInput, $actor, false);
                $changedSettingKeys = $result['changed_keys'];
            }

            if ($changedCategoryIds !== [] || $changedSubcategoryIds !== []) {
                $catalogCache->invalidateCategories();
            }
        });

        $run = $dispatcher->enqueueForChanges(
            $changedSettingKeys,
            $changedCategoryIds,
            $changedSubcategoryIds,
            $actor,
        );

        $message = $run
            ? 'Pricing rules saved. Background catalog repricing has been queued.'
            : 'Pricing rules saved. No product prices needed recalculation.';

        return $this->success([
            'recalculation' => $run?->toApiArray(),
            'changed_settings_count' => count($changedSettingKeys),
            'changed_categories_count' => count($changedCategoryIds) + count($changedSubcategoryIds),
        ], $message);
    }

    public function latestRecalculation(PricingRecalculationDispatcher $dispatcher): JsonResponse
    {
        return $this->success($dispatcher->latestVisibleRun()?->toApiArray());
    }

    public function showRecalculation(PricingRecalculationRun $run): JsonResponse
    {
        return $this->success($run->toApiArray());
    }
}
