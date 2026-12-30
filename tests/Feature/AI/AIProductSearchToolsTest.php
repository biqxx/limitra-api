<?php

namespace Tests\Feature\AI;

use App\AI\AgentService;
use App\AI\Contracts\AgentDriver;
use App\AI\Data\AgentResponse;
use App\AI\Data\ToolContext;
use App\AI\Tools\GetProductDetailsTool;
use App\AI\Tools\GetProductRecommendationsTool;
use App\AI\Tools\SearchProductsTool;
use App\Models\AI\Conversation;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductSpecification;
use App\Models\Product\ProductVariant;
use App\Services\Catalog\ProductSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AIProductSearchToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_service_registers_both_search_and_recommendation_tools(): void
    {
        $capturedTools = [];
        $fakeDriver = new class($capturedTools) implements AgentDriver
        {
            /** @param array<int, string> $capturedTools */
            public function __construct(private array &$capturedTools) {}

            public function complete(
                array $messages,
                array $toolDefinitions,
                string $systemContext = '',
                bool $highReasoning = false,
            ): AgentResponse {
                $this->capturedTools = array_column($toolDefinitions, 'name');

                return new AgentResponse('Done.', [], 'stop');
            }
        };

        $this->app->instance(AgentDriver::class, $fakeDriver);

        $conversation = Conversation::create([
            'platform' => 'web',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        app(AgentService::class)->respond($conversation, 'Find me a phone under 400k');

        $this->assertContains('search_products', $capturedTools);
        $this->assertContains('search_knowledge_base', $capturedTools);
        $this->assertContains('escalate_to_admin', $capturedTools);
        $this->assertNotContains('get_product_recommendations', $capturedTools);
    }

    public function test_search_products_returns_up_to_25_candidates_with_excerpt_and_signals(): void
    {
        $category = Category::create(['name' => 'Gadgets', 'slug' => 'gadgets']);
        for ($i = 1; $i <= 30; $i++) {
            Product::create([
                'category_id' => $category->id,
                'name' => "Limitra Gadget Pro {$i}",
                'slug' => "limitra-gadget-pro-{$i}",
                'sku' => "GAD-{$i}",
                'brand' => 'Limitra',
                'description' => "High quality portable gadget model {$i} with fast USB-C charging.",
                'price' => 20000 + ($i * 500),
                'stock' => 10,
                'status' => 'active',
            ]);
        }

        $tool = app(SearchProductsTool::class);
        $results = $tool->execute(['query' => 'Limitra Gadget'], new ToolContext(null, 1, 'web'));

        $this->assertSame(30, $results['total_matches']);
        $this->assertSame(30, $results['remaining_matches']);
        $this->assertSame(25, $results['returned_count']);
        $this->assertSame(0, $results['offset']);
        $this->assertSame(25, $results['limit']);
        $this->assertTrue($results['has_more']);
        $this->assertSame(25, $results['next_offset']);
        $this->assertCount(25, $results['products']);
        $this->assertArrayHasKey('description_excerpt', $results['products'][0]);
        $this->assertArrayHasKey('signals', $results['products'][0]);
        $this->assertArrayHasKey('popular', $results['products'][0]['signals']);
        $this->assertArrayHasKey('in_user_history', $results['products'][0]['signals']);
        $this->assertArrayNotHasKey('stock', $results['products'][0]);
        $this->assertArrayNotHasKey('sku', $results['products'][0]);
        $this->assertArrayNotHasKey('uploaded_by', $results['products'][0]);
        $this->assertArrayNotHasKey('order_count', $results['products'][0]['signals']);
        $this->assertArrayNotHasKey('cart_count', $results['products'][0]['signals']);
        $this->assertArrayNotHasKey('favourite_count', $results['products'][0]['signals']);
    }

    public function test_search_products_supports_custom_limit_up_to_100_counts_and_exclusions(): void
    {
        $category = Category::create(['name' => 'Smartphones', 'slug' => 'smartphones-paging']);
        for ($i = 1; $i <= 45; $i++) {
            Product::create([
                'category_id' => $category->id,
                'name' => "Nova Phone Series {$i}",
                'slug' => "nova-phone-series-{$i}",
                'sku' => "NOVA-{$i}",
                'brand' => 'Nova',
                'description' => "Reliable Android smartphone variant {$i} with long battery life.",
                'price' => 150000 + ($i * 1000),
                'stock' => 5,
                'status' => 'active',
            ]);
        }

        $tool = app(SearchProductsTool::class);
        $context = new ToolContext(null, 1, 'web');

        $firstPage = $tool->execute([
            'query' => 'Nova Phone',
            'limit' => 40,
            'sort' => 'price_asc',
        ], $context);

        $this->assertSame(45, $firstPage['total_matches']);
        $this->assertSame(45, $firstPage['remaining_matches']);
        $this->assertSame(40, $firstPage['returned_count']);
        $this->assertTrue($firstPage['has_more']);
        $this->assertSame(40, $firstPage['next_offset']);
        $this->assertCount(40, $firstPage['products']);

        $firstIds = array_column($firstPage['products'], 'id');
        $afterExclude = $tool->execute([
            'query' => 'Nova Phone',
            'limit' => 40,
            'exclude_product_ids' => $firstIds,
            'sort' => 'price_asc',
        ], $context);

        $this->assertSame(45, $afterExclude['total_matches']);
        $this->assertSame(5, $afterExclude['remaining_matches']);
        $this->assertSame(5, $afterExclude['returned_count']);
        $this->assertFalse($afterExclude['has_more']);
        $this->assertNull($afterExclude['next_offset']);
        $this->assertSame([], array_intersect($firstIds, array_column($afterExclude['products'], 'id')));

        $offsetPage = $tool->execute([
            'query' => 'Nova Phone',
            'limit' => 10,
            'offset' => 40,
            'sort' => 'price_asc',
        ], $context);

        $this->assertSame(5, $offsetPage['returned_count']);
        $this->assertFalse($offsetPage['has_more']);
        $this->assertSame(array_column($afterExclude['products'], 'id'), array_column($offsetPage['products'], 'id'));
    }

    public function test_search_products_collapses_near_duplicate_listings(): void
    {
        $category = Category::create(['name' => 'Smartphones', 'slug' => 'smartphones-dedupe']);
        Product::create([
            'category_id' => $category->id,
            'name' => 'Huness 14 PM Unlocked Smartphone | 6800mAh Battery, 108MP Camera, 512GB Storage',
            'slug' => 'huness-14-pm-1',
            'sku' => 'HUN-1',
            'brand' => 'Huness',
            'price' => 311015,
            'stock' => 5,
            'status' => 'active',
        ]);
        Product::create([
            'category_id' => $category->id,
            'name' => 'Huness 14 PM Unlocked Smartphone | 6800mAh Battery | 512GB Storage',
            'slug' => 'huness-14-pm-2',
            'sku' => 'HUN-2',
            'brand' => 'Huness',
            'price' => 311015,
            'stock' => 5,
            'status' => 'active',
            'images' => ['https://cdn.example.com/huness.jpg'],
        ]);
        Product::create([
            'category_id' => $category->id,
            'name' => 'Huness 14 PM Unlocked Smartphone: 6800mAh Battery, 512GB Storage, 108MP Camera',
            'slug' => 'huness-14-pm-3',
            'sku' => 'HUN-3',
            'brand' => 'Huness',
            'price' => 311015,
            'stock' => 5,
            'status' => 'active',
        ]);
        $xiaomi = Product::create([
            'category_id' => $category->id,
            'name' => 'Xiaomi Redmi Note 11 Pro 5G 128GB',
            'slug' => 'xiaomi-redmi-note-11-pro',
            'sku' => 'XIA-1',
            'brand' => 'Xiaomi',
            'price' => 393550,
            'stock' => 5,
            'status' => 'active',
        ]);

        $results = app(SearchProductsTool::class)->execute(['category' => 'smartphones-dedupe'], new ToolContext(null, 1, 'web'));

        $this->assertSame(4, $results['total_matches']);
        $this->assertSame(2, $results['returned_count']);
        $this->assertFalse($results['has_more']);
        $this->assertContains($xiaomi->id, array_column($results['products'], 'id'));

        $hunessRows = array_values(array_filter(
            $results['products'],
            static fn (array $p): bool => $p['brand'] === 'Huness',
        ));
        $this->assertCount(1, $hunessRows);
        $this->assertSame('https://cdn.example.com/huness.jpg', $hunessRows[0]['image_url']);
    }

    public function test_ai_product_tools_strip_internal_fields_and_specs(): void
    {
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones']);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Limitra Clean Phone',
            'slug' => 'limitra-clean-phone',
            'sku' => 'INTERNAL-SKU-99',
            'brand' => 'Limitra',
            'description' => "Bright OLED screen with all-day battery.\nUploaded by: Admin Jane\nStock: 42",
            'price' => 250000,
            'stock' => 42,
            'status' => 'active',
        ]);
        ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'INTERNAL-VAR-SKU',
            'attributes' => ['color' => 'Black', 'storage' => '128GB'],
            'price' => 250000,
            'stock' => 17,
            'status' => 'active',
        ]);
        ProductSpecification::create([
            'product_id' => $product->id,
            'group' => 'Display',
            'name' => 'Screen Size',
            'value' => '6.5 inch',
        ]);
        ProductSpecification::create([
            'product_id' => $product->id,
            'group' => 'Internal',
            'name' => 'Uploaded By',
            'value' => 'staff@limitra.com.ng',
        ]);
        ProductSpecification::create([
            'product_id' => $product->id,
            'group' => 'Inventory',
            'name' => 'Stock Count',
            'value' => '42',
        ]);

        $details = app(GetProductDetailsTool::class)->execute(['product_id' => $product->id], new ToolContext(null, 1, 'web'));

        $this->assertArrayNotHasKey('stock', $details);
        $this->assertArrayNotHasKey('sku', $details);
        $this->assertArrayNotHasKey('uploaded_by', $details);
        $this->assertTrue($details['in_stock']);
        $this->assertStringNotContainsString('Admin Jane', (string) $details['description']);
        $this->assertStringNotContainsString('Stock: 42', (string) $details['description']);
        $this->assertCount(1, $details['specifications']);
        $this->assertSame('Screen Size', $details['specifications'][0]['name']);
        $this->assertArrayNotHasKey('stock', $details['variants'][0]);
        $this->assertArrayNotHasKey('sku', $details['variants'][0]);
        $this->assertTrue($details['variants'][0]['in_stock']);
    }

    public function test_get_product_recommendations_matches_fuzzy_fields_categories_and_variant_stock_while_excluding_inactive(): void
    {
        $phones = Category::create(['name' => 'Smartphones', 'slug' => 'smartphones']);

        $samsung = Product::create([
            'category_id' => $phones->id,
            'name' => 'Samsung Galaxy S24 Ultra',
            'slug' => 'samsung-galaxy-s24-ultra',
            'sku' => 'SAM-S24-ULT',
            'brand' => 'Samsung',
            'description' => 'Flagship AMOLED smartphone with 200MP camera.',
            'price' => 950000,
            'stock' => 0,
            'status' => 'active',
            'images' => ['https://cdn.example.com/s24.jpg'],
        ]);

        ProductVariant::create([
            'product_id' => $samsung->id,
            'sku' => 'SAM-S24-ULT-BLK',
            'attributes' => ['color' => 'Black', 'storage' => '256GB'],
            'price' => 950000,
            'stock' => 4,
            'status' => 'active',
        ]);

        Product::create([
            'category_id' => $phones->id,
            'name' => 'Draft Galaxy Phone',
            'slug' => 'draft-galaxy-phone',
            'sku' => 'SAM-DRAFT-01',
            'brand' => 'Samsung',
            'price' => 300000,
            'stock' => 10,
            'status' => 'draft',
        ]);

        $context = new ToolContext(null, 1, 'web');
        $tool = app(GetProductRecommendationsTool::class);

        // Multi-word out-of-order match finds the variant-stocked active product and skips draft.
        $multiWordResult = $tool->execute(['query' => 'ultra samsung'], $context);
        $this->assertSame(1, $multiWordResult['total_found']);
        $this->assertSame($samsung->id, $multiWordResult['products'][0]['id']);
        $this->assertSame('samsung-galaxy-s24-ultra', $multiWordResult['products'][0]['slug']);
        $this->assertSame('Samsung', $multiWordResult['products'][0]['brand']);
        $this->assertSame('https://cdn.example.com/s24.jpg', $multiWordResult['products'][0]['image_url']);
        $this->assertArrayHasKey('popular', $multiWordResult['products'][0]['signals']);
        $this->assertArrayHasKey('in_user_history', $multiWordResult['products'][0]['signals']);
        $this->assertArrayNotHasKey('stock', $multiWordResult['products'][0]);
        $this->assertArrayNotHasKey('order_count', $multiWordResult['products'][0]['signals']);

        // Category match finds the product even though "smartphones" is not in the product title.
        $categoryResult = $tool->execute(['query' => 'smartphones'], $context);
        $this->assertSame(1, $categoryResult['total_found']);
        $this->assertSame($samsung->id, $categoryResult['products'][0]['id']);
    }

    public function test_search_products_tool_handles_multi_word_queries_filters_and_sorting(): void
    {
        $category = Category::create(['name' => 'Headphones', 'slug' => 'headphones']);

        $jblPremium = Product::create([
            'category_id' => $category->id,
            'name' => 'JBL Tune 520BT Wireless Headphones - Black',
            'slug' => 'jbl-tune-520bt-black',
            'sku' => 'JBL-520-BLK',
            'brand' => 'JBL',
            'description' => 'Pure Bass wireless headphones.',
            'price' => 45000,
            'stock' => 10,
            'status' => 'active',
            'images' => ['https://cdn.example.com/jbl-520.jpg'],
        ]);

        $jblBudget = Product::create([
            'category_id' => $category->id,
            'name' => 'JBL Budget Travel Case for Headphones',
            'slug' => 'jbl-budget-travel-case',
            'sku' => 'JBL-CASE-01',
            'brand' => 'JBL',
            'description' => 'Compact protective carry case.',
            'price' => 15000,
            'stock' => 8,
            'status' => 'active',
            'images' => ['https://cdn.example.com/jbl-case.jpg'],
        ]);

        Product::create([
            'category_id' => $category->id,
            'name' => 'Sony WH-1000XM5 Headphones',
            'slug' => 'sony-wh-1000xm5',
            'sku' => 'SONY-XM5',
            'brand' => 'Sony',
            'description' => 'Noise cancelling wireless headphones.',
            'price' => 350000,
            'stock' => 5,
            'status' => 'active',
        ]);

        $context = new ToolContext(null, 1, 'web');
        $tool = app(SearchProductsTool::class);

        // Filtered query respects query, brand, category, and max_price and returns image_url.
        $filtered = $tool->execute([
            'query' => 'black jbl headphones',
            'brand' => 'jbl',
            'category' => 'headphones',
            'max_price' => 50000,
        ], $context);

        $this->assertCount(1, $filtered['products']);
        $this->assertSame($jblPremium->id, $filtered['products'][0]['id']);
        $this->assertSame('https://cdn.example.com/jbl-520.jpg', $filtered['products'][0]['image_url']);

        // Relevance sort prioritizes prefix/title match ahead of case; price_asc sorts by price.
        $byRelevance = $tool->execute([
            'query' => 'JBL Tune',
            'sort' => 'relevance',
        ], $context);
        $this->assertSame($jblPremium->id, $byRelevance['products'][0]['id']);

        $byPrice = $tool->execute([
            'query' => 'JBL',
            'sort' => 'price_asc',
        ], $context);
        $this->assertSame([$jblBudget->id, $jblPremium->id], array_column($byPrice['products'], 'id'));
    }

    public function test_product_search_service_brand_and_relevance_helpers_generate_postgres_trgm_sql(): void
    {
        $service = app(ProductSearchService::class);

        $makePgBuilder = function (bool $trgmInstalled): Builder {
            $connection = new class(static fn () => null, $trgmInstalled) extends PostgresConnection
            {
                public function __construct($pdo, private readonly bool $trgmInstalled)
                {
                    parent::__construct($pdo, 'limitra_test', '', ['name' => $trgmInstalled ? 'ai_pg_with_trgm' : 'ai_pg_no_trgm']);
                }

                public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
                {
                    return $this->trgmInstalled ? (object) ['installed' => 1] : null;
                }

                public function statement($query, $bindings = []): bool
                {
                    return true;
                }
            };

            $baseQuery = new QueryBuilder(
                $connection,
                $connection->getQueryGrammar(),
                $connection->getPostProcessor(),
            );

            return (new Builder($baseQuery))->setModel(new Product);
        };

        // With pg_trgm enabled and >= 3 chars: brand search and relevance emit ILIKE, <%, ts_rank_cd, and word_similarity.
        $service->resetCapabilityCache();
        $trgmBuilder = $makePgBuilder(true);
        $service->applyBrandSearch($trgmBuilder, 'samung');
        $service->applyProductRelevanceOrder($trgmBuilder, 'samung', includeAdminFields: false);
        $trgmSql = $trgmBuilder->toSql();

        $this->assertStringContainsString('products.brand ILIKE ?', $trgmSql);
        $this->assertStringContainsString('? <% products.brand', $trgmSql);
        $this->assertStringContainsString('ts_rank_cd(', $trgmSql);
        $this->assertStringContainsString('word_similarity(', $trgmSql);

        // Without pg_trgm: omits <% and word_similarity while keeping ILIKE and ts_rank_cd.
        $service->resetCapabilityCache();
        $noTrgmBuilder = $makePgBuilder(false);
        $service->applyBrandSearch($noTrgmBuilder, 'samung');
        $service->applyProductRelevanceOrder($noTrgmBuilder, 'samung', includeAdminFields: false);
        $noTrgmSql = $noTrgmBuilder->toSql();

        $this->assertStringContainsString('products.brand ILIKE ?', $noTrgmSql);
        $this->assertStringContainsString('ts_rank_cd(', $noTrgmSql);
        $this->assertStringNotContainsString('<%', $noTrgmSql);
        $this->assertStringNotContainsString('word_similarity(', $noTrgmSql);

        // With pg_trgm enabled and short 2-char brand: omits noisy <% operator.
        $service->resetCapabilityCache();
        $shortBrandBuilder = $makePgBuilder(true);
        $service->applyBrandSearch($shortBrandBuilder, 'lg');
        $shortBrandSql = $shortBrandBuilder->toSql();

        $this->assertStringContainsString('products.brand ILIKE ?', $shortBrandSql);
        $this->assertStringNotContainsString('<%', $shortBrandSql);
    }
}
