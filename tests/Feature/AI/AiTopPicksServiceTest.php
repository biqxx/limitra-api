<?php

namespace Tests\Feature\AI;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Services\AI\AiTopPicksService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiTopPicksServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TrackAnalytics::class);
    }

    public function test_two_stage_ai_pipeline_ideates_searches_verifies_and_publishes_top_picks(): void
    {
        config([
            'ai.openrouter.api_key' => 'test-openrouter-key',
            'ai.openrouter.base_url' => 'https://openrouter.ai/api/v1',
            'ai.openrouter.product_content_models' => ['google/gemini-2.5-flash-lite'],
        ]);

        $electronics = Category::create(['name' => 'Electronics', 'slug' => 'electronics', 'active' => true]);
        $beauty = Category::create(['name' => 'Beauty & Personal Care', 'slug' => 'beauty', 'active' => true]);
        $fashion = Category::create(['name' => 'Fashion', 'slug' => 'fashion', 'active' => true]);
        $adult = Category::create(['name' => 'Adult', 'slug' => 'adult', 'active' => true, 'age_gated' => true]);

        $powerBank = Product::create([
            'category_id' => $electronics->id,
            'name' => 'Oraimo 20000mAh Fast Charging Power Bank',
            'slug' => 'oraimo-power-bank',
            'brand' => 'Oraimo',
            'description' => 'Reliable high-capacity power bank built for everyday Nigerian power needs.',
            'price' => 28000,
            'compare_at_price' => 35000,
            'stock' => 15,
            'status' => 'active',
            'images' => ['https://cdn.example.com/powerbank.jpg'],
        ]);

        $earbuds = Product::create([
            'category_id' => $electronics->id,
            'name' => 'JBL Wireless Bluetooth Earbuds',
            'slug' => 'jbl-wireless-earbuds',
            'brand' => 'JBL',
            'description' => 'Crisp bass wireless earbuds with 24-hour charging case.',
            'price' => 45000,
            'stock' => 8,
            'status' => 'active',
            'images' => ['https://cdn.example.com/earbuds.jpg'],
        ]);

        $extraElectronics = Product::create([
            'category_id' => $electronics->id,
            'name' => 'Extra Electronics Cable',
            'slug' => 'extra-electronics-cable',
            'brand' => 'Generic',
            'price' => 5000,
            'stock' => 20,
            'status' => 'active',
            'images' => ['https://cdn.example.com/cable.jpg'],
        ]);

        $wig = Product::create([
            'category_id' => $beauty->id,
            'name' => 'Glueless Human Hair Bob Wig 12 Inch',
            'slug' => 'glueless-bob-wig',
            'brand' => 'Amecire',
            'description' => 'Soft natural hairline glueless bob wig.',
            'price' => 65000,
            'compare_at_price' => 80000,
            'stock' => 6,
            'status' => 'active',
            'images' => ['https://cdn.example.com/wig.jpg'],
        ]);

        $sneakers = Product::create([
            'category_id' => $fashion->id,
            'name' => 'Classic White Men Sneakers',
            'slug' => 'classic-men-sneakers',
            'brand' => 'Nike',
            'description' => 'Everyday breathable sneakers.',
            'price' => 42000,
            'stock' => 10,
            'status' => 'active',
            'images' => ['https://cdn.example.com/sneakers.jpg'],
        ]);

        // Ineligible products: out of stock, imageless, and age-gated.
        $outOfStock = Product::create([
            'category_id' => $electronics->id,
            'name' => 'Out of Stock Power Bank',
            'slug' => 'oos-power-bank',
            'price' => 25000,
            'stock' => 0,
            'status' => 'active',
            'images' => ['https://cdn.example.com/oos.jpg'],
        ]);
        $noImage = Product::create([
            'category_id' => $beauty->id,
            'name' => 'Imageless Serum',
            'slug' => 'imageless-serum',
            'price' => 12000,
            'stock' => 10,
            'status' => 'active',
        ]);
        $adultItem = Product::create([
            'category_id' => $adult->id,
            'name' => 'Adult Wellness Kit',
            'slug' => 'adult-wellness-kit',
            'price' => 20000,
            'stock' => 10,
            'status' => 'active',
            'is_age_gated' => true,
            'images' => ['https://cdn.example.com/adult.jpg'],
        ]);

        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::sequence()
                // Stage 1: AI ideates hot Nigerian search concepts.
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'concepts' => [
                                    ['query' => 'power bank', 'category_slug' => 'electronics', 'min_price_ngn' => 10000, 'max_price_ngn' => 60000, 'rationale' => 'Essential backup power in Nigeria'],
                                    ['query' => 'wireless earbuds', 'category_slug' => 'electronics', 'min_price_ngn' => 10000, 'max_price_ngn' => 80000, 'rationale' => 'Popular commuter audio'],
                                    ['query' => 'human hair wig', 'category_slug' => 'beauty', 'min_price_ngn' => 20000, 'max_price_ngn' => 150000, 'rationale' => 'Top Nigerian beauty purchase'],
                                    ['query' => 'sneakers', 'category_slug' => 'fashion', 'min_price_ngn' => 15000, 'max_price_ngn' => 100000, 'rationale' => 'Everyday footwear'],
                                ],
                            ]),
                        ],
                    ]],
                ], 200)
                // Stage 3: AI verifies shortlist (also tries returning a 3rd electronics item and an ineligible ID to test server guards).
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'picks' => [
                                    ['product_id' => $powerBank->id, 'reason' => 'Must-have fast power bank in Nigeria.'],
                                    ['product_id' => $wig->id, 'reason' => 'High-demand glueless bob wig.'],
                                    ['product_id' => $earbuds->id, 'reason' => 'Great wireless audio value.'],
                                    ['product_id' => $extraElectronics->id, 'reason' => 'Should be capped by max 2 per category.'],
                                    ['product_id' => $adultItem->id, 'reason' => 'Must be rejected because not in eligible shortlist.'],
                                    ['product_id' => $sneakers->id, 'reason' => 'Clean everyday sneakers.'],
                                ],
                            ]),
                        ],
                    ]],
                ], 200),
        ]);

        $service = app(AiTopPicksService::class);
        $result = $service->refresh(limit: 4);

        $this->assertSame('ai', $result['source']);
        $this->assertSame([$powerBank->id, $wig->id, $earbuds->id, $sneakers->id], $result['product_ids']);
        $this->assertNotContains($extraElectronics->id, $result['product_ids']);
        $this->assertNotContains($outOfStock->id, $result['product_ids']);
        $this->assertNotContains($noImage->id, $result['product_ids']);
        $this->assertNotContains($adultItem->id, $result['product_ids']);

        // Live /home endpoint serves the curated top_picks.
        $homeRes = $this->getJson('/api/v1/home')->assertOk();
        $topPickIds = array_column($homeRes->json('data.top_picks'), 'id');
        $this->assertContains($powerBank->id, $topPickIds);
        $this->assertContains($wig->id, $topPickIds);
        $this->assertNotContains($adultItem->id, $topPickIds);
        $this->assertNotContains($outOfStock->id, $topPickIds);

        // /api/v1/products?top_picks=1 returns curated picks in exact AI rank order.
        $shopTopRes = $this->getJson('/api/v1/products?top_picks=1&sort=relevance&per_page=30')->assertOk();
        $shopIds = array_column($shopTopRes->json('data.items'), 'id');
        $this->assertSame([$powerBank->id, $wig->id, $earbuds->id, $sneakers->id], array_slice($shopIds, 0, 4));

        // If an AI-picked item later goes out of stock, resolveForHome skips it automatically.
        $powerBank->update(['stock' => 0]);
        $resolvedAfterOos = $service->resolveForHome(limit: 4)->pluck('id')->all();
        $this->assertNotContains($powerBank->id, $resolvedAfterOos);
    }

    public function test_hybrid_fallback_samples_per_category_so_newest_uploads_do_not_dominate(): void
    {
        config(['ai.openrouter.api_key' => null]);

        $phones = Category::create(['name' => 'Phones', 'slug' => 'phones', 'active' => true]);
        $beauty = Category::create(['name' => 'Beauty', 'slug' => 'beauty', 'active' => true]);

        $olderPhone = Product::create([
            'category_id' => $phones->id,
            'name' => 'Samsung Galaxy Phone',
            'slug' => 'samsung-galaxy-phone',
            'brand' => 'Samsung',
            'price' => 240000,
            'stock' => 5,
            'status' => 'active',
            'images' => ['https://cdn.example.com/phone.jpg'],
        ]);

        // Flood newer product IDs with a single category.
        for ($i = 1; $i <= 15; $i++) {
            Product::create([
                'category_id' => $beauty->id,
                'name' => "Beauty Product {$i}",
                'slug' => "beauty-product-{$i}",
                'brand' => 'Glow',
                'price' => 25000,
                'stock' => 10,
                'status' => 'active',
                'images' => ["https://cdn.example.com/b{$i}.jpg"],
            ]);
        }

        $resolved = app(AiTopPicksService::class)->resolveForHome(limit: 4);
        $ids = $resolved->pluck('id')->all();
        $this->assertContains($olderPhone->id, $ids);
    }

    public function test_hybrid_fallback_runs_cleanly_when_openrouter_is_unavailable(): void
    {
        config(['ai.openrouter.api_key' => null]);

        $catA = Category::create(['name' => 'Phones', 'slug' => 'phones', 'active' => true]);
        $catB = Category::create(['name' => 'Home', 'slug' => 'home', 'active' => true]);

        $featured = Product::create([
            'category_id' => $catA->id,
            'name' => 'Featured Smartphone',
            'slug' => 'featured-smartphone',
            'brand' => 'Samsung',
            'price' => 240000,
            'stock' => 5,
            'status' => 'active',
            'is_featured' => true,
            'images' => ['https://cdn.example.com/phone.jpg'],
        ]);

        $homeItem = Product::create([
            'category_id' => $catB->id,
            'name' => 'Digital Air Fryer',
            'slug' => 'digital-air-fryer',
            'brand' => 'Binatone',
            'price' => 75000,
            'compare_at_price' => 95000,
            'stock' => 10,
            'status' => 'active',
            'images' => ['https://cdn.example.com/fryer.jpg'],
        ]);

        $result = app(AiTopPicksService::class)->refresh(limit: 4);

        $this->assertSame('hybrid', $result['source']);
        $this->assertContains($featured->id, $result['product_ids']);
        $this->assertContains($homeItem->id, $result['product_ids']);
    }
}
