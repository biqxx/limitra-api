<?php

namespace Tests\Feature\Product;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Catalog\ProductSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-secret-with-at-least-thirty-two-characters']);
        $this->withoutMiddleware(TrackAnalytics::class);
    }

    public function test_storefront_search_handles_multi_word_queries_relevance_and_escaping(): void
    {
        $category = Category::create(['name' => 'Headphones', 'slug' => 'headphones']);

        $jbl = Product::create([
            'category_id' => $category->id,
            'name' => 'JBL Tune 520BT Wireless On-Ear Headphones - Black',
            'slug' => 'jbl-tune-520bt-black',
            'sku' => 'JBL-520-BLK',
            'brand' => 'JBL',
            'description' => 'Pure Bass wireless headphones.',
            'price' => 45000,
            'stock' => 10,
            'status' => 'active',
        ]);

        $descOnly = Product::create([
            'category_id' => $category->id,
            'name' => 'Generic Travel Case',
            'slug' => 'generic-travel-case',
            'sku' => 'CASE-01',
            'brand' => 'Generic',
            'description' => 'Fits 100% of JBL headphones and accessories.',
            'price' => 12000,
            'stock' => 15,
            'status' => 'active',
        ]);

        $exactPrefix = Product::create([
            'category_id' => $category->id,
            'name' => 'JBL Wave Buds',
            'slug' => 'jbl-wave-buds',
            'sku' => 'JBL-WAVE',
            'brand' => 'JBL',
            'description' => 'Compact wireless earbuds.',
            'price' => 30000,
            'stock' => 8,
            'status' => 'active',
        ]);

        Product::create([
            'category_id' => $category->id,
            'name' => 'JBL Draft Headphones',
            'slug' => 'jbl-draft-headphones',
            'sku' => 'JBL-DRAFT',
            'brand' => 'JBL',
            'price' => 50000,
            'stock' => 4,
            'status' => 'draft',
        ]);

        // Out-of-order multi-word storefront search must find the JBL black headphones and ignore drafts.
        $this->getJson('/api/v1/products?q=black+headphones+jbl')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $jbl->id);

        // Exact/prefix name match ranks ahead of description-only matches; explicit sort overrides relevance.
        $relevanceRes = $this->getJson('/api/v1/products?q=JBL')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 3);

        $relevanceIds = array_column($relevanceRes->json('data.items'), 'id');
        $this->assertNotEquals($descOnly->id, $relevanceIds[0]);
        $this->assertEquals($descOnly->id, $relevanceIds[2]);

        $priceSortedRes = $this->getJson('/api/v1/products?q=JBL&sort=price-low')
            ->assertOk();

        $priceSortedIds = array_column($priceSortedRes->json('data.items'), 'id');
        $this->assertSame([$descOnly->id, $exactPrefix->id, $jbl->id], $priceSortedIds);

        // Wildcard characters in q must be escaped so "%" does not match all products.
        $this->getJson('/api/v1/products?q='.urlencode('100%'))
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $descOnly->id);
    }

    public function test_suggestions_endpoint_returns_enriched_products_categories_and_terms(): void
    {
        $category = Category::create(['name' => 'Audio & Speakers', 'slug' => 'audio-speakers']);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Audio Bluetooth Speaker Pro',
            'slug' => 'audio-bluetooth-speaker-pro',
            'sku' => 'AUD-SPK-01',
            'brand' => 'AudioMax',
            'images' => ['https://cdn.example.com/speaker.jpg'],
            'price' => 55000,
            'stock' => 12,
            'status' => 'active',
        ]);

        $this->getJson('/api/v1/products/suggestions?q=Audio')
            ->assertOk()
            ->assertJsonPath('data.query', 'Audio')
            ->assertJsonPath('data.categories.0.name', 'Audio & Speakers')
            ->assertJsonPath('data.products.0.id', $product->id)
            ->assertJsonPath('data.products.0.image', 'https://cdn.example.com/speaker.jpg')
            ->assertJsonPath('data.products.0.category', 'audio-speakers')
            ->assertJsonPath('data.products.0.category_name', 'Audio & Speakers')
            ->assertJsonPath('data.popular_terms.0', 'Audio Bluetooth Speaker Pro');
    }

    public function test_admin_search_supports_all_statuses_exact_sku_id_multi_word_and_explicit_sorts(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::create(['name' => 'Phones & Tablets', 'slug' => 'phones-tablets']);

        $active = Product::create([
            'category_id' => $category->id,
            'name' => 'Samsung Galaxy Ultra Phone',
            'slug' => 'samsung-galaxy-ultra-phone',
            'sku' => 'SAM-ULT-24',
            'brand' => 'Samsung',
            'price' => 950000,
            'stock' => 5,
            'status' => 'active',
        ]);

        $draft = Product::create([
            'category_id' => $category->id,
            'name' => 'Galaxy Watch Draft Edition',
            'slug' => 'galaxy-watch-draft-edition',
            'sku' => 'GAL-DRF-01',
            'brand' => 'Samsung',
            'price' => 120000,
            'stock' => 2,
            'status' => 'draft',
        ]);

        $archived = Product::create([
            'category_id' => $category->id,
            'name' => 'Samsung Charger Archive',
            'slug' => 'samsung-charger-archive',
            'sku' => 'SAM-CHG-09',
            'brand' => 'Samsung',
            'price' => 25000,
            'stock' => 0,
            'status' => 'archived',
        ]);

        // Exact SKU search pins the SKU match first.
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?q=SAM-ULT-24')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $active->id);

        // Exact numeric ID lookup works for admin.
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?q='.$draft->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $draft->id);

        // Out-of-order multi-word search finds draft product too.
        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?q=edition+galaxy+draft')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $draft->id);

        // Explicit sort_by overrides relevance sort across statuses.
        $sorted = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/admin/products?q=Samsung&sort_by=price&sort_dir=asc')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 3);

        $ids = array_column($sorted->json('data.items'), 'id');
        $this->assertSame([$archived->id, $draft->id, $active->id], $ids);
    }

    public function test_postgres_search_query_builder_handles_with_and_without_pg_trgm(): void
    {
        $service = app(ProductSearchService::class);

        $makePgBuilder = function (bool $trgmInstalled): Builder {
            $connection = new class(static fn () => null, $trgmInstalled) extends PostgresConnection
            {
                public function __construct($pdo, private readonly bool $trgmInstalled)
                {
                    parent::__construct($pdo, 'limitra_test', '', ['name' => $trgmInstalled ? 'pg_with_trgm' : 'pg_no_trgm']);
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

        // Without pg_trgm (e.g. non-superuser environment where extension couldn't be created):
        $service->resetCapabilityCache();
        $noTrgmBuilder = $makePgBuilder(false);
        $service->applyProductSearch($noTrgmBuilder, 'samung', includeAdminFields: false, applyRelevanceOrder: true);
        $noTrgmSql = $noTrgmBuilder->toSql();

        $this->assertStringContainsString("websearch_to_tsquery('english', ?)", $noTrgmSql);
        $this->assertStringContainsString('products.search_vector @@', $noTrgmSql);
        $this->assertStringNotContainsString('<%', $noTrgmSql);
        $this->assertStringNotContainsString('word_similarity', $noTrgmSql);

        // With pg_trgm enabled and >= 3 char query:
        $service->resetCapabilityCache();
        $trgmBuilder = $makePgBuilder(true);
        $service->applyProductSearch($trgmBuilder, 'samung', includeAdminFields: false, applyRelevanceOrder: true);
        $trgmSql = $trgmBuilder->toSql();

        $this->assertStringContainsString('<% products.name', $trgmSql);
        $this->assertStringContainsString('<% products.brand', $trgmSql);
        $this->assertStringNotContainsString('<% COALESCE(products.brand', $trgmSql);
        $this->assertStringContainsString('word_similarity(', $trgmSql);

        // With pg_trgm enabled and short 2-char query: skips <% noisy trigram filter.
        $service->resetCapabilityCache();
        $shortBuilder = $makePgBuilder(true);
        $service->applyProductSearch($shortBuilder, 'lg', includeAdminFields: false, applyRelevanceOrder: false);
        $shortSql = $shortBuilder->toSql();

        $this->assertStringNotContainsString('<%', $shortSql);
    }
}
