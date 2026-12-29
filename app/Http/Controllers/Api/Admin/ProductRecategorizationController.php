<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ApiErrorCode;
use App\Http\Controllers\Api\BaseController;
use App\Models\Product\Category;
use App\Models\Product\ProductCategoryRun;
use App\Models\Product\ProductCategorySuggestion;
use App\Models\User;
use App\Services\Sourcing\ProductRecategorizationService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use UnexpectedValueException;

class ProductRecategorizationController extends BaseController
{
    public function index(): JsonResponse
    {
        $runs = ProductCategoryRun::query()
            ->with(['triggeredBy:id,email,username', 'appliedBy:id,email,username', 'rolledBackBy:id,email,username'])
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(static fn (ProductCategoryRun $run): array => $run->toApiArray())
            ->values();

        $categories = Category::query()
            ->whereNull('parent_id')
            ->where('active', true)
            ->withCount(['subcategories as subcategories_count' => static fn ($query) => $query->where('active', true)])
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (Category $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'subcategories_count' => (int) $category->subcategories_count,
            ])
            ->values();

        $primaryModels = array_values(array_filter(config('ai.openrouter.recategorize_models', [])));
        $cascadeModels = array_values(array_filter(config('ai.openrouter.recategorize_cascade_models', [])));

        return $this->success([
            'runs' => $runs,
            'categories' => $categories,
            'defaults' => [
                'batch_size' => ProductRecategorizationService::DEFAULT_BATCH_SIZE,
                'primary_model' => $primaryModels[0] ?? null,
                'cascade_model' => $cascadeModels[0] ?? null,
                'cascade_min_confidence' => ProductRecategorizationService::CASCADE_MIN_CONFIDENCE,
                'cascade_max_confidence' => ProductRecategorizationService::CASCADE_MAX_CONFIDENCE,
            ],
        ]);
    }

    public function store(Request $request, ProductRecategorizationService $service): JsonResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            return $this->error('Unauthenticated.', 401, code: ApiErrorCode::Unauthenticated);
        }

        $validated = $request->validate([
            'scope' => ['sometimes', 'string', Rule::in([
                ProductCategoryRun::SCOPE_ALL,
                ProductCategoryRun::SCOPE_ACTIVE,
                ProductCategoryRun::SCOPE_DRAFT,
                ProductCategoryRun::SCOPE_CATEGORIES,
            ])],
            'category_ids' => ['required_if:scope,categories', 'array', 'max:50'],
            'category_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('categories', 'id')->where(static fn ($query) => $query->whereNull('parent_id')->where('active', true)),
            ],
            'use_cascade' => ['sometimes', 'boolean'],
            'batch_size' => ['sometimes', 'integer', 'min:5', 'max:50'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50000'],
        ]);

        try {
            $run = $service->startRun($actor, $validated);
        } catch (DomainException $exception) {
            return $this->error($exception->getMessage(), 409);
        } catch (UnexpectedValueException $exception) {
            return $this->error($exception->getMessage(), 422);
        }

        return $this->success(
            $run->toApiArray(),
            'AI recategorization dry-run scan queued.',
            201,
        );
    }

    public function show(ProductCategoryRun $run): JsonResponse
    {
        $run->loadMissing(['triggeredBy:id,email,username', 'appliedBy:id,email,username', 'rolledBackBy:id,email,username']);

        return $this->success($run->toApiArray());
    }

    public function cancel(Request $request, ProductCategoryRun $run, ProductRecategorizationService $service): JsonResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            return $this->error('Unauthenticated.', 401, code: ApiErrorCode::Unauthenticated);
        }

        try {
            $cancelled = $service->cancelRun($run, $actor);
        } catch (DomainException $exception) {
            return $this->error($exception->getMessage(), 409);
        }

        return $this->success($cancelled->toApiArray(), 'AI recategorization scan cancelled.');
    }

    public function suggestions(Request $request, ProductCategoryRun $run): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:5', 'max:100'],
            'changed_only' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'string', Rule::in([
                'all',
                ProductCategorySuggestion::STATUS_PENDING,
                ProductCategorySuggestion::STATUS_APPROVED,
                ProductCategorySuggestion::STATUS_REJECTED,
                ProductCategorySuggestion::STATUS_APPLIED,
                ProductCategorySuggestion::STATUS_ROLLED_BACK,
                ProductCategorySuggestion::STATUS_UNCHANGED,
            ])],
            'min_confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'max_confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'from_category_id' => ['nullable', 'integer'],
            'to_category_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 25);
        $changedOnly = array_key_exists('changed_only', $validated) ? (bool) $validated['changed_only'] : true;
        $status = (string) ($validated['status'] ?? 'all');

        $query = ProductCategorySuggestion::query()
            ->where('run_id', $run->id)
            ->with([
                'product:id,name,brand,sku,status,images',
                'oldCategory:id,name',
                'oldSubcategory:id,name',
                'newCategory:id,name',
                'newSubcategory:id,name',
                'reviewedBy:id,email,username',
            ]);

        if ($changedOnly && $status !== ProductCategorySuggestion::STATUS_UNCHANGED) {
            $query->where('has_change', true);
        }

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if (isset($validated['min_confidence']) && $validated['min_confidence'] !== null) {
            $query->where('confidence', '>=', (float) $validated['min_confidence']);
        }

        if (isset($validated['max_confidence']) && $validated['max_confidence'] !== null) {
            $query->where('confidence', '<=', (float) $validated['max_confidence']);
        }

        if (! empty($validated['from_category_id'])) {
            $query->where('old_category_id', (int) $validated['from_category_id']);
        }

        if (! empty($validated['to_category_id'])) {
            $query->where('new_category_id', (int) $validated['to_category_id']);
        }

        if (! empty($validated['search'])) {
            $needle = '%'.mb_strtolower(trim((string) $validated['search'])).'%';
            $query->whereHas('product', static function ($productQuery) use ($needle): void {
                $productQuery->where(static function ($sub) use ($needle): void {
                    $sub->whereRaw('LOWER(name) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(COALESCE(brand, \'\')) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(COALESCE(sku, \'\')) LIKE ?', [$needle]);
                });
            });
        }

        $paginator = $query
            ->orderByDesc('confidence')
            ->orderBy('id')
            ->paginate($perPage);

        $items = $paginator->getCollection()->map(static function (ProductCategorySuggestion $s): array {
            $images = is_array($s->product?->images) ? $s->product->images : [];
            $thumbnail = null;
            if ($images !== []) {
                $first = $images[0];
                $thumbnail = is_string($first) ? $first : (is_array($first) ? ($first['url'] ?? null) : null);
            }

            return [
                'id' => $s->id,
                'product_id' => $s->product_id,
                'product' => $s->product ? [
                    'id' => $s->product->id,
                    'name' => $s->product->name,
                    'brand' => $s->product->brand,
                    'sku' => $s->product->sku,
                    'status' => $s->product->status,
                    'thumbnail' => $thumbnail,
                ] : null,
                'old_category' => $s->oldCategory ? ['id' => $s->oldCategory->id, 'name' => $s->oldCategory->name] : null,
                'old_subcategory' => $s->oldSubcategory ? ['id' => $s->oldSubcategory->id, 'name' => $s->oldSubcategory->name] : null,
                'new_category' => $s->newCategory ? ['id' => $s->newCategory->id, 'name' => $s->newCategory->name] : null,
                'new_subcategory' => $s->newSubcategory ? ['id' => $s->newSubcategory->id, 'name' => $s->newSubcategory->name] : null,
                'confidence' => (float) $s->confidence,
                'keep_current' => (bool) $s->keep_current,
                'has_change' => (bool) $s->has_change,
                'status' => $s->status,
                'reason' => $s->reason,
                'model_used' => $s->model_used,
                'pass_number' => (int) $s->pass_number,
                'reviewed_by' => $s->reviewedBy?->email,
                'reviewed_at' => $s->reviewed_at?->toIso8601String(),
                'applied_at' => $s->applied_at?->toIso8601String(),
            ];
        })->values();

        return $this->success([
            'items' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function reviewSuggestion(
        Request $request,
        ProductCategoryRun $run,
        ProductCategorySuggestion $suggestion,
    ): JsonResponse {
        if ((int) $suggestion->run_id !== (int) $run->id) {
            return $this->error('Suggestion not found for this run.', 404);
        }

        if ($suggestion->status === ProductCategorySuggestion::STATUS_APPLIED) {
            return $this->error('Applied suggestions cannot be edited. Roll back the run first.', 422);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([
                ProductCategorySuggestion::STATUS_APPROVED,
                ProductCategorySuggestion::STATUS_REJECTED,
                ProductCategorySuggestion::STATUS_PENDING,
            ])],
        ]);

        $actor = $request->user();
        $suggestion->forceFill([
            'status' => $validated['status'],
            'reviewed_by' => $actor?->id,
            'reviewed_at' => now(),
        ])->save();

        return $this->success([
            'id' => $suggestion->id,
            'status' => $suggestion->status,
            'reviewed_by' => $actor?->email,
            'reviewed_at' => $suggestion->reviewed_at?->toIso8601String(),
        ]);
    }

    public function bulkReview(Request $request, ProductCategoryRun $run): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([
                ProductCategorySuggestion::STATUS_APPROVED,
                ProductCategorySuggestion::STATUS_REJECTED,
                ProductCategorySuggestion::STATUS_PENDING,
            ])],
            'suggestion_ids' => ['sometimes', 'array', 'max:500'],
            'suggestion_ids.*' => ['integer'],
            'min_confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'max_confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
        ]);

        $query = ProductCategorySuggestion::query()
            ->where('run_id', $run->id)
            ->where('has_change', true)
            ->where('status', '!=', ProductCategorySuggestion::STATUS_APPLIED);

        if (! empty($validated['suggestion_ids'])) {
            $query->whereIn('id', array_map('intval', $validated['suggestion_ids']));
        } else {
            if (isset($validated['min_confidence']) && $validated['min_confidence'] !== null) {
                $query->where('confidence', '>=', (float) $validated['min_confidence']);
            }
            if (isset($validated['max_confidence']) && $validated['max_confidence'] !== null) {
                $query->where('confidence', '<=', (float) $validated['max_confidence']);
            }
        }

        $actor = $request->user();
        $updated = $query->update([
            'status' => $validated['status'],
            'reviewed_by' => $actor?->id,
            'reviewed_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->success([
            'updated_count' => $updated,
            'status' => $validated['status'],
        ]);
    }

    public function apply(
        Request $request,
        ProductCategoryRun $run,
        ProductRecategorizationService $service,
    ): JsonResponse {
        $actor = $request->user();
        if (! $actor instanceof User) {
            return $this->error('Unauthenticated.', 401, code: ApiErrorCode::Unauthenticated);
        }

        $validated = $request->validate([
            'min_confidence' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'approved_only' => ['sometimes', 'boolean'],
            'recalculate_prices' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $service->applyRun(
                $run,
                $actor,
                (float) ($validated['min_confidence'] ?? 0.90),
                (bool) ($validated['approved_only'] ?? false),
                (bool) ($validated['recalculate_prices'] ?? false),
            );
        } catch (DomainException $exception) {
            return $this->error($exception->getMessage(), 409);
        }

        return $this->success([
            'applied_count' => $result['applied_count'],
            'skipped_count' => $result['skipped_count'],
            'pricing_run_id' => $result['pricing_run_id'],
            'run' => $result['run']->toApiArray(),
        ], "Applied {$result['applied_count']} category update(s).");
    }

    public function rollback(
        Request $request,
        ProductCategoryRun $run,
        ProductRecategorizationService $service,
    ): JsonResponse {
        $actor = $request->user();
        if (! $actor instanceof User) {
            return $this->error('Unauthenticated.', 401, code: ApiErrorCode::Unauthenticated);
        }

        $result = $service->rollbackRun($run, $actor);

        return $this->success([
            'restored_count' => $result['restored_count'],
            'run' => $result['run']->toApiArray(),
        ], "Rolled back {$result['restored_count']} product category change(s).");
    }
}
