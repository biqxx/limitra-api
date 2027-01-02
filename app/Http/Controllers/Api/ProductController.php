<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\ProductResource;
use App\Jobs\RecordAnalyticsEvent;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductVariant;
use App\Services\AI\AiTopPicksService;
use App\Services\Analytics\AnalyticsTrackingService;
use App\Services\Catalog\CatalogCache;
use App\Services\Catalog\ProductSearchService;
use App\Services\Commission\CommissionResolutionService;
use App\Services\Sourcing\ProductPricingService;
use App\Services\Sourcing\ProductPublicationGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class ProductController extends BaseController
{
    public function __construct(
        private readonly CatalogCache $catalogCache,
        private readonly ProductPublicationGuard $publicationGuard,
        private readonly ProductPricingService $pricing,
        private readonly ProductSearchService $search,
        private readonly CommissionResolutionService $commissionRules,
        private readonly AiTopPicksService $topPicks,
    ) {}

    #[OA\Get(
        path: '/products',
        tags: ['Products'],
        summary: 'List products (public)',
        parameters: [
            new OA\Parameter(name: 'category_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'subcategory_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'price_min', in: 'query', required: false, schema: new OA\Schema(type: 'number', format: 'float')),
            new OA\Parameter(name: 'price_max', in: 'query', required: false, schema: new OA\Schema(type: 'number', format: 'float')),
            new OA\Parameter(name: 'in_stock', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'sort_by', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['id', 'price', 'name'], default: 'id')),
            new OA\Parameter(name: 'sort_dir', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['asc', 'desc'], default: 'desc')),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 15)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated product list', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'category_slug' => ['nullable', 'string', 'exists:categories,slug'],
            'subcategory_id' => ['nullable', 'integer', 'exists:categories,id'],
            'subcategory_slug' => ['nullable', 'string', 'exists:categories,slug'],
            'brand' => ['nullable'],
            'brand.*' => ['string', 'max:100'],
            'price_min' => ['nullable', 'numeric', 'min:0'],
            'price_max' => ['nullable', 'numeric', 'min:0'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'min_rating' => ['nullable', 'numeric', 'between:0,5'],
            'in_stock' => ['nullable', 'boolean'],
            'on_sale' => ['nullable', 'boolean'],
            'featured' => ['nullable', 'boolean'],
            'bestseller' => ['nullable', 'boolean'],
            'top_picks' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'in:relevance,featured,newest,popular,rating,price,name,price-low,price-high,name-az'],
            'sort_by' => ['nullable', 'in:id,price,name,created_at,average_rating,review_count'],
            'sort_dir' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            'summary' => ['nullable', 'boolean'],
        ]);

        [$sortBy, $sortDir] = $this->resolveSort($request);
        $search = trim((string) $request->input('q', $request->input('search', '')));
        $useRelevanceSort = $search !== ''
            && ! $request->filled('sort_by')
            && in_array((string) $request->input('sort', 'relevance'), ['relevance', 'featured', ''], true);
        $cacheTtl = $search !== '' ? (int) config('catalog.search_cache_ttl', 120) : null;
        $minPrice = $request->input('min_price', $request->input('price_min'));
        $maxPrice = $request->input('max_price', $request->input('price_max'));
        $brands = $request->input('brand', []);
        $brands = is_array($brands) ? $brands : array_filter(array_map('trim', explode(',', $brands)));

        $data = $this->catalogCache->rememberProducts('index', $request->query(), function () use ($request, $sortBy, $sortDir, $search, $useRelevanceSort, $minPrice, $maxPrice, $brands): array {
            $summary = $request->boolean('summary');
            $isTopPicks = $request->boolean('top_picks');
            $topPickIds = $isTopPicks ? $this->topPicks->resolveCuratedIds(AiTopPicksService::DEFAULT_CURATED_LIMIT) : [];
            $preserveTopPicksOrder = $isTopPicks
                && $topPickIds !== []
                && $search === ''
                && ! $request->filled('sort_by')
                && in_array((string) $request->input('sort', 'relevance'), ['relevance', 'featured', ''], true);

            $query = ($summary
                ? Product::with('category', 'subcategory', 'productImages')->withCount('variants')
                : Product::with('category.image', 'subcategory.image', 'productImages', 'variants'))
                ->where('status', 'active')
                ->when($isTopPicks, fn ($q) => $topPickIds !== [] ? $q->whereIn('id', $topPickIds) : $q->whereRaw('1 = 0'))
                ->when($request->filled('subcategory_id'), fn ($q) => $q->where('subcategory_id', $request->integer('subcategory_id')))
                ->when($request->filled('subcategory_slug'), fn ($q) => $q->whereHas('subcategory', fn ($subquery) => $subquery->where('slug', $request->input('subcategory_slug'))))
                ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
                ->when($request->filled('category_slug'), fn ($q) => $q->whereHas('category', fn ($categoryQuery) => $categoryQuery->where('slug', $request->input('category_slug'))))
                ->when($search !== '', fn ($query) => $this->search->applyProductSearch(
                    $query,
                    $search,
                    includeAdminFields: false,
                    applyRelevanceOrder: $useRelevanceSort,
                ))
                ->when($brands, fn ($q) => $q->whereIn('brand', $brands))
                ->when($minPrice !== null, fn ($q) => $q->where('price', '>=', $minPrice))
                ->when($maxPrice !== null, fn ($q) => $q->where('price', '<=', $maxPrice))
                ->when($request->filled('min_rating'), fn ($q) => $q->where('average_rating', '>=', $request->input('min_rating')))
                ->when($request->boolean('in_stock'), fn ($q) => $q->where('stock', '>', 0))
                ->when($request->boolean('on_sale'), fn ($q) => $q->onSale())
                ->when($request->boolean('featured'), fn ($q) => $q->where('is_featured', true))
                ->when($request->boolean('bestseller'), fn ($q) => $q->where('is_bestseller', true));

            if ($preserveTopPicksOrder) {
                $cases = [];
                foreach ($topPickIds as $rank => $pid) {
                    $cases[] = 'WHEN '.(int) $pid.' THEN '.(int) $rank;
                }
                $query->orderByRaw('CASE id '.implode(' ', $cases).' ELSE '.count($topPickIds).' END ASC');
            } else {
                $query->orderBy($sortBy, $sortDir)
                    ->when($sortBy !== 'id', fn ($q) => $q->orderBy('id', 'desc'));
            }

            $products = $query
                ->paginate($request->integer('per_page', 20))
                ->withQueryString();

            return [
                'items' => ProductResource::collection($products->getCollection())->resolve($request),
                'pagination' => [
                    'current_page' => $products->currentPage(),
                    'per_page' => $products->perPage(),
                    'total' => $products->total(),
                    'last_page' => $products->lastPage(),
                    'from' => $products->firstItem(),
                    'to' => $products->lastItem(),
                ],
            ];
        }, $cacheTtl);

        $response = $this->success($data);

        if (! $request->user('api')) {
            $response->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
        }

        return $response;
    }

    #[OA\Post(
        path: '/products',
        tags: ['Products'],
        summary: 'Create product (admin)',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['category_id', 'name', 'price', 'stock'],
                properties: [
                    new OA\Property(property: 'category_id', type: 'integer'),
                    new OA\Property(property: 'subcategory_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'name', type: 'string', maxLength: 255),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                    new OA\Property(property: 'price', type: 'number', format: 'float', minimum: 0),
                    new OA\Property(property: 'stock', type: 'integer', minimum: 0),
                    new OA\Property(property: 'images', type: 'array', items: new OA\Items(type: 'string'), nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Product created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Product::class);

        $data = $request->validate([
            'category_id' => ['required', 'exists:categories,id'],
            'subcategory_id' => ['nullable', Rule::exists('categories', 'id')->where('parent_id', $request->category_id)],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'unique:products,slug'],
            'brand' => ['nullable', 'string', 'max:100'],
            'sku' => ['nullable', 'string', 'max:100', 'unique:products,sku'],
            'description' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0'],
            'compare_at_price' => ['nullable', 'numeric', 'gt:price'],
            'discount_starts_at' => ['nullable', 'date'],
            'discount_ends_at' => [
                'nullable',
                'date',
                function (string $attribute, mixed $value, $fail) use ($request): void {
                    $startsAt = $request->input('discount_starts_at');
                    if ($value !== null && $startsAt !== null && strtotime((string) $value) <= strtotime((string) $startsAt)) {
                        $fail('The discount ends at must be a date after discount starts at.');
                    }
                },
            ],
            'currency' => ['nullable', 'string', 'size:3'],
            'stock' => ['required', 'integer', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', 'in:draft,active,archived'],
            'is_featured' => ['nullable', 'boolean'],
            'is_bestseller' => ['nullable', 'boolean'],
            'images' => ['nullable', 'array'],
            'images.*' => ['string'],
            'seo_meta' => ['nullable', 'array'],
            'variants' => ['nullable', 'array'],
            'variants.*.sku' => ['required', 'string', 'max:100', 'distinct', 'unique:product_variants,sku'],
            'variants.*.attributes' => ['required', 'array', 'min:1'],
            'variants.*.price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.stock' => ['required', 'integer', 'min:0'],
            'variants.*.status' => ['nullable', 'in:active,disabled'],
            'variants.*.images' => ['nullable', 'array'],
            'variants.*.images.*' => ['string'],
            'specifications' => ['nullable', 'array'],
            'specifications.*.group' => ['nullable', 'string', 'max:100'],
            'specifications.*.name' => ['required', 'string', 'max:100'],
            'specifications.*.value' => ['required', 'string'],
            'specifications.*.position' => ['nullable', 'integer', 'min:0'],
            'commission_overrides' => ['nullable', 'array'],
            'commission_overrides.affiliate' => ['nullable', 'array'],
            'commission_overrides.affiliate.rate_percent' => ['nullable', 'numeric', 'between:0,100'],
            'commission_overrides.affiliate.apply_volume_tiers' => ['nullable', 'boolean'],
            'commission_overrides.microstore' => ['nullable', 'array'],
            'commission_overrides.microstore.rate_percent' => ['nullable', 'numeric', 'between:0,100'],
            'commission_overrides.microstore.apply_volume_tiers' => ['nullable', 'boolean'],
            'commission_overrides.celebrity_store' => ['nullable', 'array'],
            'commission_overrides.celebrity_store.rate_percent' => ['nullable', 'numeric', 'between:0,100'],
            'commission_overrides.celebrity_store.apply_volume_tiers' => ['nullable', 'boolean'],
        ]);

        $variants = $data['variants'] ?? [];
        $specifications = $data['specifications'] ?? [];
        $commissionOverrides = $data['commission_overrides'] ?? null;
        unset($data['variants'], $data['specifications'], $data['commission_overrides']);

        $data['slug'] = $data['slug'] ?? $this->uniqueSlug($data['name']);
        $data['currency'] = strtoupper($data['currency'] ?? 'NGN');
        $data['created_by'] = auth('api')->id();

        $product = DB::transaction(function () use ($data, $variants, $specifications, $commissionOverrides) {
            $product = Product::create($data);
            $hasProductCompareAt = $product->compare_at_price !== null
                && (float) $product->compare_at_price > (float) $product->price;
            $normalizedVariants = array_map(function (array $variant) use ($product, $hasProductCompareAt): array {
                if (! isset($variant['price']) || ! is_numeric($variant['price']) || (float) $variant['price'] <= 0) {
                    $variant['price'] = $product->price;
                    if ($hasProductCompareAt) {
                        $variant['compare_at_price'] = $product->compare_at_price;
                    }
                }

                return $variant;
            }, $variants);
            $product->variants()->createMany($normalizedVariants);
            $product->specifications()->createMany(array_map(fn ($specification) => [
                'group' => $specification['group'] ?? null,
                'name' => $specification['name'],
                'value' => $specification['value'],
                'sort_order' => $specification['position'] ?? 0,
            ], $specifications));

            if (is_array($commissionOverrides)) {
                $this->commissionRules->syncProductOverrides($product, $commissionOverrides, $data['created_by']);
            }

            return $product;
        });

        return $this->success(
            new ProductResource($product->load('category.image', 'subcategory.image', 'creator', 'productImages', 'variants', 'specifications', 'commissionOverrides')),
            'Product created.',
            201
        );
    }

    #[OA\Get(
        path: '/products/{product}',
        tags: ['Products'],
        summary: 'Get product (public)',
        parameters: [
            new OA\Parameter(name: 'product', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Product details', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function show(Request $request, string $product): JsonResponse
    {
        $user = auth('api')->user();
        $relations = ['category.image', 'subcategory.image', 'productImages', 'variants', 'specifications', 'commissionOverrides'];
        if ($user?->isAdmin()) {
            $relations[] = 'creator:id,username,email,role';
            $relations[] = 'creator.profile:id,user_id,first_name,middle_name,last_name';
        }

        $data = $user?->isAdmin()
            ? (new ProductResource($this->productQuery($product)->with($relations)->firstOrFail()))->resolve($request)
            : $this->catalogCache->rememberProducts('show', ['product' => $product], function () use ($request, $product, $relations): array {
                $model = $this->productQuery($product)
                    ->where('status', 'active')
                    ->with($relations)
                    ->firstOrFail();

                return (new ProductResource($model))->resolve($request);
            });

        $sessionId = $request->attributes->get('analytics_session_id')
            ?? AnalyticsTrackingService::resolveSessionId($request);

        dispatch(RecordAnalyticsEvent::productView(
            $request,
            $sessionId,
            $user?->id,
            $data['id'],
        ));

        $response = $this->success($data);

        if (! $request->user('api')) {
            $response->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
        }

        return $response;
    }

    #[OA\Patch(
        path: '/products/{product}',
        tags: ['Products'],
        summary: 'Update product (admin)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'product', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'category_id', type: 'integer'),
                    new OA\Property(property: 'subcategory_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'name', type: 'string', maxLength: 255),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                    new OA\Property(property: 'price', type: 'number', format: 'float'),
                    new OA\Property(property: 'stock', type: 'integer'),
                    new OA\Property(property: 'images', type: 'array', items: new OA\Items(type: 'string'), nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Product updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function update(Request $request, Product $product): JsonResponse
    {
        $this->authorize('update', $product);

        // Use incoming category_id if provided, otherwise fall back to the product's current one.
        $effectiveCategoryId = $request->input('category_id', $product->category_id);

        $data = $request->validate([
            'category_id' => ['sometimes', 'required', 'exists:categories,id'],
            'subcategory_id' => ['nullable', Rule::exists('categories', 'id')->where('parent_id', $effectiveCategoryId)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('products', 'slug')->ignore($product)],
            'brand' => ['nullable', 'string', 'max:100'],
            'sku' => ['nullable', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product)],
            'description' => ['nullable', 'string'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'compare_at_price' => [
                'nullable',
                'numeric',
                function (string $attribute, mixed $value, $fail) use ($request, $product): void {
                    $price = (float) $request->input('price', $product->price);

                    if ($value !== null && (float) $value <= $price) {
                        $fail('The compare at price must be greater than the price.');
                    }
                },
            ],
            'discount_starts_at' => ['nullable', 'date'],
            'discount_ends_at' => [
                'nullable',
                'date',
                function (string $attribute, mixed $value, $fail) use ($request, $product): void {
                    $startsAt = $request->has('discount_starts_at')
                        ? $request->input('discount_starts_at')
                        : $product->discount_starts_at;

                    if ($value !== null && $startsAt !== null && strtotime((string) $value) <= strtotime((string) $startsAt)) {
                        $fail('The discount ends at must be a date after discount starts at.');
                    }
                },
            ],
            'currency' => ['sometimes', 'required', 'string', 'size:3'],
            'stock' => ['sometimes', 'required', 'integer', 'min:0'],
            'low_stock_threshold' => ['sometimes', 'required', 'integer', 'min:0'],
            'status' => ['sometimes', 'required', 'in:draft,active,archived'],
            'is_featured' => ['sometimes', 'required', 'boolean'],
            'is_bestseller' => ['sometimes', 'required', 'boolean'],
            'images' => ['nullable', 'array'],
            'images.*' => ['string'],
            'seo_meta' => ['nullable', 'array'],
            'variants' => ['sometimes', 'array'],
            'variants.*.id' => ['sometimes', 'integer', 'distinct', Rule::exists('product_variants', 'id')->where('product_id', $product->id)],
            'variants.*.sku' => [
                'required',
                'string',
                'max:100',
                'distinct',
                function (string $attribute, mixed $value, $fail) use ($product): void {
                    if (ProductVariant::where('sku', $value)->where('product_id', '!=', $product->id)->exists()) {
                        $fail('The variant SKU has already been taken.');
                    }
                },
            ],
            'variants.*.attributes' => ['required', 'array', 'min:1'],
            'variants.*.price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.stock' => ['required', 'integer', 'min:0'],
            'variants.*.status' => ['nullable', 'in:active,disabled'],
            'variants.*.images' => ['nullable', 'array'],
            'variants.*.images.*' => ['string'],
            'specifications' => ['sometimes', 'array'],
            'specifications.*.group' => ['nullable', 'string', 'max:100'],
            'specifications.*.name' => ['required', 'string', 'max:100'],
            'specifications.*.value' => ['required', 'string'],
            'specifications.*.position' => ['nullable', 'integer', 'min:0'],
            'commission_overrides' => ['sometimes', 'nullable', 'array'],
            'commission_overrides.affiliate' => ['nullable', 'array'],
            'commission_overrides.affiliate.rate_percent' => ['nullable', 'numeric', 'between:0,100'],
            'commission_overrides.affiliate.apply_volume_tiers' => ['nullable', 'boolean'],
            'commission_overrides.microstore' => ['nullable', 'array'],
            'commission_overrides.microstore.rate_percent' => ['nullable', 'numeric', 'between:0,100'],
            'commission_overrides.microstore.apply_volume_tiers' => ['nullable', 'boolean'],
            'commission_overrides.celebrity_store' => ['nullable', 'array'],
            'commission_overrides.celebrity_store.rate_percent' => ['nullable', 'numeric', 'between:0,100'],
            'commission_overrides.celebrity_store.apply_volume_tiers' => ['nullable', 'boolean'],
        ]);

        $variants = $data['variants'] ?? null;
        $specifications = $data['specifications'] ?? null;
        $commissionOverrides = $data['commission_overrides'] ?? null;
        $hasCommissionOverrides = array_key_exists('commission_overrides', $data);
        unset($data['variants'], $data['specifications'], $data['commission_overrides']);

        if (array_key_exists('price', $data)) {
            $this->publicationGuard->assertPriceIsManaged($product, $data['price']);
        }

        if (($data['status'] ?? null) === 'active') {
            $this->publicationGuard->assertCanActivate($product);
        }

        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }

        $actor = auth('api')->user();
        $product->recordEditor($actor?->id);
        $data['updated_by'] = $product->updated_by;
        $categoryChanged = (array_key_exists('category_id', $data) && (int) $data['category_id'] !== (int) $product->category_id)
            || (array_key_exists('subcategory_id', $data) && (int) ($data['subcategory_id'] ?? 0) !== (int) ($product->subcategory_id ?? 0));

        DB::transaction(function () use ($product, $data, $variants, $specifications, $commissionOverrides, $hasCommissionOverrides, $categoryChanged, $actor): void {
            $product->update($data);

            if ($categoryChanged) {
                foreach ($product->sources as $source) {
                    $this->pricing->recalculate($source, [
                        'category_id' => $product->category_id,
                        'subcategory_id' => $product->subcategory_id,
                    ], $actor);
                }
            }

            if ($variants !== null) {
                $existingVariants = $product->variants()->get();
                $byId = $existingVariants->keyBy('id');
                $bySku = $existingVariants->whereNotNull('sku')->keyBy('sku');
                $retainedIds = [];
                $hasProductCompareAt = $product->compare_at_price !== null
                    && (float) $product->compare_at_price > (float) $product->price;

                foreach ($variants as $variantData) {
                    $hadExplicitPrice = isset($variantData['price']) && is_numeric($variantData['price']) && (float) $variantData['price'] > 0;
                    if (! $hadExplicitPrice) {
                        $variantData['price'] = $product->price;
                        if ($hasProductCompareAt) {
                            $variantData['compare_at_price'] = $product->compare_at_price;
                        }
                    }

                    $existing = isset($variantData['id'])
                        ? $byId->get((int) $variantData['id'])
                        : (! empty($variantData['sku']) ? $bySku->get($variantData['sku']) : null);

                    if ($existing) {
                        if ($hadExplicitPrice
                            && $existing->compare_at_price !== null
                            && (float) $variantData['price'] >= (float) $existing->compare_at_price) {
                            $variantData['compare_at_price'] = null;
                        }
                        $existing->update($variantData);
                        $retainedIds[] = $existing->id;
                    } else {
                        $created = $product->variants()->create($variantData);
                        $retainedIds[] = $created->id;
                    }
                }

                $product->variants()->whereNotIn('id', $retainedIds)->delete();
            } elseif (array_key_exists('price', $data)) {
                $product->variants()
                    ->where(function (Builder $q): void {
                        $q->whereNull('price')->orWhere('price', '<=', 0);
                    })
                    ->update(['price' => $product->price]);
            }

            if ($specifications !== null) {
                $product->specifications()->delete();
                $product->specifications()->createMany(array_map(fn ($specification) => [
                    'group' => $specification['group'] ?? null,
                    'name' => $specification['name'],
                    'value' => $specification['value'],
                    'sort_order' => $specification['position'] ?? 0,
                ], $specifications));
            }

            if ($hasCommissionOverrides && is_array($commissionOverrides)) {
                $this->commissionRules->syncProductOverrides($product, $commissionOverrides, $actor?->id);
            }
        });

        if ($hasCommissionOverrides) {
            $this->catalogCache->invalidateProducts();
        }

        return $this->success(
            new ProductResource($product->load('category.image', 'subcategory.image', 'creator', 'productImages', 'variants', 'specifications', 'commissionOverrides')),
            'Product updated.'
        );
    }

    public function applyDiscount(Request $request, Product $product): JsonResponse
    {
        $this->authorize('update', $product);

        $data = $request->validate([
            'discounted_price' => ['required_without:discount_percentage', 'prohibits:discount_percentage', 'numeric', 'gt:0'],
            'discount_percentage' => ['required_without:discounted_price', 'prohibits:discounted_price', 'numeric', 'gt:0', 'lt:100'],
            'discount_starts_at' => ['nullable', 'date'],
            'discount_ends_at' => [
                'nullable',
                'date',
                function (string $attribute, mixed $value, $fail) use ($request): void {
                    $startsAt = $request->input('discount_starts_at');
                    if ($value !== null && $startsAt !== null && strtotime((string) $value) <= strtotime((string) $startsAt)) {
                        $fail('The discount ends at must be a date after discount starts at.');
                    }
                },
            ],
        ]);

        $originalPrice = $product->compare_at_price !== null && (float) $product->compare_at_price > (float) $product->price
            ? (float) $product->compare_at_price
            : (float) $product->price;

        if ($originalPrice <= 0) {
            throw ValidationException::withMessages([
                'price' => ['Product must have a positive calculated or base price before applying a discount.'],
            ]);
        }

        $discountedPrice = isset($data['discounted_price'])
            ? round((float) $data['discounted_price'], 2)
            : round($originalPrice * (1 - ((float) $data['discount_percentage'] / 100)), 2);

        if ($discountedPrice <= 0 || $discountedPrice >= $originalPrice) {
            throw ValidationException::withMessages([
                'discounted_price' => ['The discounted price must be greater than zero and less than the original price.'],
            ]);
        }

        try {
            app(ProductPricingService::class)
                ->assertDiscountPreservesProfit($product, $discountedPrice, $originalPrice);
        } catch (\UnexpectedValueException $exception) {
            throw ValidationException::withMessages([
                'discount_percentage' => [$exception->getMessage()],
            ]);
        }

        $actor = auth('api')->user();
        $product->recordEditor($actor?->id);

        DB::transaction(function () use ($product, $discountedPrice, $originalPrice, $data): void {
            $product->update([
                'price' => number_format($discountedPrice, 2, '.', ''),
                'compare_at_price' => number_format($originalPrice, 2, '.', ''),
                'discount_starts_at' => $data['discount_starts_at'] ?? null,
                'discount_ends_at' => $data['discount_ends_at'] ?? null,
                'updated_by' => $product->updated_by,
            ]);

            $product->applyDiscountToVariants($originalPrice, $discountedPrice);
        });

        return $this->success(
            new ProductResource($product->load('category.image', 'subcategory.image', 'creator', 'productImages', 'variants', 'specifications', 'latestSource:product_sources.id,product_sources.product_id,product_sources.cost_breakdown')),
            'Product discount applied.'
        );
    }

    public function removeDiscount(Product $product): JsonResponse
    {
        $this->authorize('update', $product);

        $restoredPrice = $product->compare_at_price !== null && (float) $product->compare_at_price > (float) $product->price
            ? $product->compare_at_price
            : $product->price;

        $actor = auth('api')->user();
        $product->recordEditor($actor?->id);

        DB::transaction(function () use ($product, $restoredPrice): void {
            $product->update([
                'price' => $restoredPrice,
                'compare_at_price' => null,
                'discount_starts_at' => null,
                'discount_ends_at' => null,
                'updated_by' => $product->updated_by,
            ]);

            $product->restoreDiscountedVariants();
        });

        return $this->success(
            new ProductResource($product->load('category.image', 'subcategory.image', 'creator', 'productImages', 'variants', 'specifications', 'latestSource:product_sources.id,product_sources.product_id,product_sources.cost_breakdown')),
            'Product discount removed.'
        );
    }

    #[OA\Delete(
        path: '/products/{product}',
        tags: ['Products'],
        summary: 'Delete product (admin)',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'product', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Product deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ]
    )]
    public function destroy(Product $product): JsonResponse
    {
        $this->authorize('delete', $product);

        $product->delete();

        return $this->success(message: 'Product deleted.');
    }

    public function suggestions(Request $request): JsonResponse
    {
        $query = trim((string) $request->input('q', $request->input('search', '')));
        if ($query === '') {
            return $this->success([
                'categories' => [],
                'products' => [],
                'popular_terms' => [],
            ])->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
        }

        $ttl = (int) config('catalog.search_cache_ttl', 120);
        $data = $this->catalogCache->rememberProducts('suggestions', ['q' => mb_strtolower($query)], function () use ($query): array {
            $categories = $this->search->applyCategorySearch(Category::query(), $query)
                ->limit(4)
                ->get(['id', 'name', 'slug']);

            $matchedProducts = $this->search->applyProductSearch(
                Product::query()
                    ->with(['category:id,name,slug', 'productImages'])
                    ->where('status', 'active'),
                $query,
                includeAdminFields: false,
                applyRelevanceOrder: true,
            )
                ->orderBy('is_featured', 'desc')
                ->orderBy('id', 'desc')
                ->limit(6)
                ->get([
                    'id',
                    'category_id',
                    'name',
                    'slug',
                    'price',
                    'compare_at_price',
                    'discount_starts_at',
                    'discount_ends_at',
                    'brand',
                    'average_rating',
                    'images',
                ]);

            $products = $matchedProducts->map(function (Product $p): array {
                $firstRelationImage = $p->productImages->first()?->path;
                $firstArrayImage = is_array($p->images) ? ($p->images[0] ?? null) : null;
                $fallbackImage = is_string($firstArrayImage)
                    ? $firstArrayImage
                    : ($firstArrayImage['url'] ?? $firstArrayImage['path'] ?? null);

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'slug' => $p->slug,
                    'price' => $p->effectivePrice(),
                    'compare_at_price' => $p->effectiveCompareAtPrice(),
                    'discount_active' => $p->hasActiveDiscount(),
                    'discount_percentage' => $p->discountPercentage(),
                    'brand' => $p->brand,
                    'average_rating' => $p->average_rating,
                    'image' => $firstRelationImage ?: $fallbackImage,
                    'category' => $p->category?->slug,
                    'category_name' => $p->category?->name,
                ];
            })->values()->all();

            $terms = $matchedProducts->pluck('name')
                ->map(fn ($n) => Str::limit($n, 40))
                ->unique()
                ->take(5)
                ->values()
                ->all();

            return [
                'query' => $query,
                'categories' => $categories->toArray(),
                'products' => $products,
                'popular_terms' => $terms,
            ];
        }, $ttl);

        return $this->success($data)
            ->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
    }

    public function related(Request $request, Product $product): JsonResponse
    {
        $data = $this->catalogCache->rememberProducts('related', ['id' => $product->id], function () use ($request, $product): array {
            $query = Product::query()
                ->with(['category', 'subcategory', 'productImages'])
                ->withCount('variants')
                ->where('status', 'active')
                ->where('id', '!=', $product->id);

            if ($product->subcategory_id) {
                $query->where('subcategory_id', $product->subcategory_id);
            } elseif ($product->category_id) {
                $query->where('category_id', $product->category_id);
            }

            $related = $query->limit(8)->get();

            return [
                'items' => ProductResource::collection($related)->resolve($request),
            ];
        }, 600);

        return $this->success($data)
            ->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
    }

    public function alternatives(Request $request, Product $product): JsonResponse
    {
        $data = $this->catalogCache->rememberProducts('alternatives', ['id' => $product->id], function () use ($request, $product): array {
            $price = (float) $product->price;
            $min = $price * 0.70;
            $max = $price * 1.30;

            $query = Product::query()
                ->with(['category', 'subcategory', 'productImages'])
                ->withCount('variants')
                ->where('status', 'active')
                ->where('id', '!=', $product->id);

            if ($product->category_id) {
                $query->where('category_id', $product->category_id);
            }

            $alternatives = $query->whereBetween('price', [$min, $max])
                ->orderByRaw('ABS(price - ?)', [$price])
                ->limit(8)
                ->get();

            return [
                'items' => ProductResource::collection($alternatives)->resolve($request),
            ];
        }, 600);

        return $this->success($data)
            ->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
    }

    private function resolveSort(Request $request): array
    {
        if ($request->filled('sort_by')) {
            return [$request->input('sort_by'), $request->input('sort_dir', 'desc')];
        }

        return match ($request->input('sort', 'featured')) {
            'newest' => ['created_at', 'desc'],
            'popular' => ['review_count', 'desc'],
            'rating' => ['average_rating', 'desc'],
            'price', 'price-low' => ['price', 'asc'],
            'price-high' => ['price', 'desc'],
            'name', 'name-az' => ['name', 'asc'],
            default => ['is_featured', 'desc'],
        };
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'product';
        $slug = $base;
        $suffix = 1;

        while (Product::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    private function productQuery(string $identifier): Builder
    {
        return Product::query()->where(
            is_numeric($identifier) ? 'id' : 'slug',
            $identifier,
        );
    }
}
