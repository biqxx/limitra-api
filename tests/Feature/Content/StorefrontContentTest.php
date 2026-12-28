<?php

namespace Tests\Feature\Content;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Content\BlogPost;
use App\Models\Content\CareerJob;
use App\Models\Content\ContentEntry;
use App\Models\Content\Video;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontContentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-secret-with-at-least-thirty-two-characters']);
        $this->withoutMiddleware(TrackAnalytics::class);
    }

    public function test_public_content_page_and_home_payload(): void
    {
        ContentEntry::create([
            'slug' => 'about-us',
            'title' => 'About Limitra',
            'body' => '<p>Limitra is the leading African e-commerce ecosystem.</p>',
            'status' => 'published',
            'published_at' => now(),
        ]);

        $this->getJson('/api/v1/content/about-us')
            ->assertOk()
            ->assertJsonPath('data.title', 'About Limitra');

        $this->getJson('/api/v1/home')
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=60, public, stale-while-revalidate=300')
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'categories',
                    'full_categories',
                    'featured_products',
                    'flash_deals',
                    'trending_products',
                    'new_arrivals',
                    'promotions',
                    'featured_videos',
                    'hero_slides',
                    'home_cards',
                    'deals_offers',
                    'microstores',
                    'celebrity_stores',
                ],
            ]);
    }

    public function test_admin_content_page_lifecycle_and_publish(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        // Create draft
        $createRes = $this->actingAs($admin, 'api')
            ->postJson('/api/v1/admin/content', [
                'title' => 'Terms of Service',
                'slug' => 'terms',
                'body' => 'Original draft terms',
                'status' => 'draft',
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.status', 'draft');

        $entryId = $createRes->json('data.id');

        // Cannot view draft publicly
        $this->getJson('/api/v1/content/terms')
            ->assertNotFound();

        // Publish
        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/content/{$entryId}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        // Now accessible publicly
        $this->getJson('/api/v1/content/terms')
            ->assertOk()
            ->assertJsonPath('data.title', 'Terms of Service');
    }

    public function test_admin_can_find_and_publish_help_faq_by_slug(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'api');

        $body = json_encode([['How do I track my order?', 'Open My Orders.']]);
        $id = $this->postJson('/api/v1/admin/content', [
            'title' => 'Help Center FAQ',
            'slug' => 'help-center-faq',
            'body' => $body,
            'status' => 'published',
        ])->assertCreated()->json('data.id');

        ContentEntry::create(['slug' => 'another-content-entry', 'title' => 'Another entry']);
        $this->getJson('/api/v1/admin/content?slug=help-center-faq&per_page=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $id);
        $this->getJson('/api/v1/content/help-center-faq')->assertOk()->assertJsonPath('data.body', $body);

        $this->putJson("/api/v1/admin/content/$id", ['body' => '[]', 'status' => 'published'])->assertOk();
        $this->getJson('/api/v1/content/help-center-faq')->assertOk()->assertJsonPath('data.body', '[]');
    }

    public function test_blog_post_lifecycle_and_public_filtering(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $post = BlogPost::create([
            'title' => 'E-Commerce Trends 2026',
            'slug' => 'ecommerce-trends-2026',
            'author_id' => $admin->id,
            'excerpt' => 'Key trends in global trade',
            'content' => 'Full article contents on logistics and payments...',
            'category' => 'Technology',
            'status' => 'published',
            'published_at' => now(),
        ]);

        $this->getJson('/api/v1/blog/posts?category=Technology')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.slug', 'ecommerce-trends-2026')
            ->assertJsonPath('data.items.0.author.username', $admin->username)
            ->assertJsonMissingPath('data.items.0.author.email');

        $this->getJson('/api/v1/blog/posts/ecommerce-trends-2026')
            ->assertOk()
            ->assertJsonPath('data.title', 'E-Commerce Trends 2026')
            ->assertJsonPath('data.author.username', $admin->username)
            ->assertJsonMissingPath('data.author.email');

        // Admin can update
        $this->actingAs($admin, 'api')
            ->patchJson("/api/v1/admin/blog/posts/{$post->id}", [
                'title' => 'E-Commerce Trends 2026 (Updated)',
            ])
            ->assertOk()
            ->assertJsonPath('data.title', 'E-Commerce Trends 2026 (Updated)');
    }

    public function test_home_videos_follow_admin_visibility_and_main_selection(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'api');

        $main = $this->postJson('/api/v1/admin/videos', [
            'title' => 'Original main',
            'url' => 'https://example.com/main.mp4',
            'is_featured' => true,
        ])->assertCreated()->json('data.id');

        $regular = [];
        for ($index = 1; $index <= 5; $index++) {
            $regular[] = Video::create([
                'title' => "Video $index",
                'slug' => "video-$index",
                'url' => 'https://example.com/video.mp4',
                'status' => 'published',
            ])->id;
        }

        $draft = $this->postJson('/api/v1/admin/videos', [
            'title' => 'New main candidate',
            'url' => 'https://example.com/draft.mp4',
            'status' => 'draft',
            'is_featured' => true,
        ])->assertCreated()->assertJsonPath('data.is_featured', false)->json('data.id');

        $this->patchJson("/api/v1/admin/videos/$draft", ['is_featured' => true])
            ->assertOk()->assertJsonPath('data.is_featured', false);
        $this->getJson('/api/v1/home')->assertOk()
            ->assertJsonCount(4, 'data.featured_videos')
            ->assertJsonPath('data.featured_videos.0.id', $main)
            ->assertJsonPath('data.featured_videos.1.id', $regular[4])
            ->assertJsonPath('data.featured_videos.3.id', $regular[2]);
        $this->getJson("/api/v1/videos/$draft")->assertNotFound();

        $this->patchJson("/api/v1/admin/videos/$draft", ['status' => 'published'])
            ->assertOk()->assertJsonPath('data.is_featured', false);
        $this->patchJson("/api/v1/admin/videos/$draft", ['is_featured' => true])
            ->assertOk()->assertJsonPath('data.is_featured', true);
        $this->assertDatabaseHas('videos', ['id' => $main, 'is_featured' => false]);
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.featured_videos.0.id', $draft);

        $this->patchJson("/api/v1/admin/videos/$draft", ['status' => 'draft'])
            ->assertOk()->assertJsonPath('data.is_featured', false);
        $this->getJson('/api/v1/home')->assertOk()
            ->assertJsonCount(4, 'data.featured_videos')
            ->assertJsonPath('data.featured_videos.0.id', $regular[4])
            ->assertJsonPath('data.featured_videos.0.is_featured', true);
        $this->getJson('/api/v1/admin/videos?page=2&per_page=2')->assertOk()
            ->assertJsonPath('data.pagination.total', 7)
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.totals.published', 6);
    }

    public function test_first_published_video_becomes_main_and_cannot_be_removed_without_a_replacement(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $main = $this->postJson('/api/v1/admin/videos', [
            'title' => 'First video',
            'url' => 'https://example.com/video.mp4',
            'status' => 'published',
        ])->assertCreated()->assertJsonPath('data.is_featured', true)->json('data.id');

        $this->patchJson("/api/v1/admin/videos/$main", ['status' => 'draft'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->deleteJson("/api/v1/admin/videos/$main")
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.featured_videos.0.id', $main);
    }

    public function test_public_videos_filter_published_product_tags_before_paginating(): void
    {
        foreach ([
            ['tagged-video', 'published', 'Demos', [42]],
            ['legacy-tagged-video', 'published', 'Reviews', ['42']],
            ['draft-tagged-video', 'draft', 'Drafts', [42]],
            ['different-product', 'published', 'Demos', [99]],
        ] as [$slug, $status, $category, $tags]) {
            Video::create([
                'title' => $slug,
                'slug' => $slug,
                'status' => $status,
                'url' => 'https://example.com/video.mp4',
                'category' => $category,
                'tagged_product_ids' => $tags,
            ]);
        }

        $this->getJson('/api/v1/videos?product_id=42&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.items.0.slug', 'tagged-video')
            ->assertJsonPath('data.categories', ['Demos', 'Reviews']);
        $this->getJson('/api/v1/videos?product_id=42&category=Reviews')
            ->assertOk()
            ->assertJsonPath('data.items.0.slug', 'legacy-tagged-video');
    }

    public function test_video_events_and_counters(): void
    {
        $video = Video::create([
            'title' => 'Unboxing Limitra Phone',
            'slug' => 'unboxing-limitra-phone',
            'url' => 'https://youtube.com/watch?v=sample123',
            'status' => 'published',
            'views_count' => 10,
            'likes_count' => 5,
        ]);

        $this->postJson("/api/v1/videos/{$video->id}/events", [
            'event_type' => 'play',
        ])->assertOk();

        $this->postJson("/api/v1/videos/{$video->id}/events", [
            'event_type' => 'like',
        ])->assertOk();

        $this->assertEquals(11, $video->fresh()->views_count);
        $this->assertEquals(6, $video->fresh()->likes_count);
    }

    public function test_newsletter_subscribe_and_unsubscribe(): void
    {
        $res = $this->postJson('/api/v1/newsletter/subscriptions', [
            'email' => 'Subscriber@Example.com',
            'source' => 'popup',
        ]);

        $res->assertStatus(202)
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('newsletter_subscriptions', [
            'email' => 'subscriber@example.com',
            'status' => 'subscribed',
        ]);

        // Unsubscribe
        $this->postJson('/api/v1/newsletter/unsubscribe', [
            'email' => 'subscriber@example.com',
        ])->assertOk();

        $this->assertDatabaseHas('newsletter_subscriptions', [
            'email' => 'subscriber@example.com',
            'status' => 'unsubscribed',
        ]);
    }

    public function test_career_job_listing_and_application_submission(): void
    {
        $job = CareerJob::create([
            'title' => 'Senior Backend Engineer',
            'slug' => 'senior-backend-engineer',
            'department' => 'Engineering',
            'location' => 'Lagos / Remote',
            'description' => 'Build high-scale fintech systems',
            'status' => 'open',
        ]);

        $this->getJson('/api/v1/jobs')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1);

        $this->getJson('/api/v1/jobs/senior-backend-engineer')
            ->assertOk()
            ->assertJsonPath('data.title', 'Senior Backend Engineer');

        // Apply to job
        $this->postJson("/api/v1/jobs/{$job->id}/applications", [
            'name' => 'Jane Dev',
            'email' => 'jane@example.com',
            'cv_url' => 'https://storage.limitra.test/cv/jane.pdf',
            'cover_letter' => 'Excited to apply!',
        ])->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('career_applications', [
            'career_job_id' => $job->id,
            'email' => 'jane@example.com',
        ]);
    }
}
