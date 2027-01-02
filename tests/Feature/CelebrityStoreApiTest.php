<?php

namespace Tests\Feature;

use App\Http\Middleware\TrackAnalytics;
use App\Models\Settings\BusinessSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CelebrityStoreApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-secret-with-at-least-thirty-two-characters']);
        $this->withoutMiddleware(TrackAnalytics::class);
    }

    public function test_celebrity_stores_and_microstores_have_separate_endpoints_and_isolation(): void
    {
        Notification::fake();

        BusinessSetting::updateOrCreate(
            ['key' => 'microstores.require_moderation'],
            ['value' => false, 'type' => 'boolean', 'group' => 'microstores']
        );

        $user = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $audience = [
            'social_handles' => [
                ['platform' => 'Instagram', 'handle' => '@creator'],
                ['platform' => 'YouTube', 'handle' => 'https://youtube.com/@creator'],
            ],
            'estimated_followers' => 25000,
        ];

        $this->actingAs($user, 'api')->postJson('/api/v1/my-microstore', ['name' => 'Incomplete'])
            ->assertUnprocessable()->assertJsonValidationErrors(['social_handles', 'estimated_followers', 'phone']);

        // Register a regular microstore
        $microstoreRes = $this->actingAs($user, 'api')
            ->postJson('/api/v1/my-microstore', ['name' => 'Creator Pick', 'phone' => '+2348012345678', ...$audience])
            ->assertCreated()
            ->assertJsonPath('data.type', 'microstore')
            ->assertJsonPath('data.moderation_status', 'pending')
            ->assertJsonPath('data.social_handles', $audience['social_handles']);

        // Register a celebrity store for the same user via the dedicated endpoint
        $celebrityRes = $this->actingAs($user, 'api')
            ->postJson('/api/v1/my-celebrity-store', ['name' => 'Star Vault', ...$audience])
            ->assertCreated()
            ->assertJsonPath('data.type', 'celebrity')
            ->assertJsonPath('data.status', 'pending_review');

        $microstoreId = $microstoreRes->json('data.id');
        $celebrityId = $celebrityRes->json('data.id');

        foreach (['microstores' => $microstoreRes, 'celebrity-stores' => $celebrityRes] as $path => $application) {
            $slug = $application->json('data.slug');
            $this->getJson("/api/v1/{$path}")->assertOk()->assertJsonCount(0, 'data.items');
            $this->getJson("/api/v1/{$path}/{$slug}")->assertNotFound();
            $this->getJson("/api/v1/{$path}/{$slug}/products")->assertNotFound();
            $this->getJson("/api/v1/{$path}/{$slug}/chat")->assertNotFound();
            $this->postJson("/api/v1/{$path}/{$slug}/clicks", ['product_id' => 1])->assertNotFound();
            $this->actingAs($admin, 'api')->getJson("/api/v1/admin/{$path}")
                ->assertOk()->assertJsonPath('data.items.0.estimated_followers', 25000)
                ->assertJsonPath('data.items.0.social_handles', $audience['social_handles']);
        }

        $this->actingAs($admin, 'api')->postJson("/api/v1/admin/microstores/{$microstoreId}/moderate", [
            'moderation_status' => 'approved',
        ])->assertUnprocessable()->assertJsonValidationErrors('social_review_confirmed');

        $this->postJson("/api/v1/admin/celebrity-stores/{$celebrityId}/moderate", [
            'moderation_status' => 'rejected', 'moderation_notes' => 'Please update your audience estimate.',
        ])->assertOk();
        $this->actingAs($user, 'api')->patchJson('/api/v1/my-celebrity-store/application', [
            ...$audience, 'estimated_followers' => 26000,
        ])->assertOk()->assertJsonPath('data.estimated_followers', 26000)
            ->assertJsonPath('data.moderation_status', 'pending')->assertJsonPath('data.moderation_notes', null);
        $this->getJson('/api/v1/celebrity-stores/'.$celebrityRes->json('data.slug'))->assertNotFound();

        // Admin celebrity-stores endpoint cannot moderate a regular microstore
        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/celebrity-stores/{$microstoreId}/moderate", [
                'moderation_status' => 'approved',
                'social_review_confirmed' => true,
            ])
            ->assertNotFound();

        // Admin approves each via its respective endpoint
        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/microstores/{$microstoreId}/moderate", [
                'moderation_status' => 'approved',
                'social_review_confirmed' => true,
            ])
            ->assertOk();

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/admin/celebrity-stores/{$celebrityId}/moderate", [
                'moderation_status' => 'approved',
                'social_review_confirmed' => true,
            ])
            ->assertOk();

        // Public endpoints only return stores of their respective type
        $this->getJson('/api/v1/microstores')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $microstoreId);

        $this->getJson('/api/v1/celebrity-stores')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $celebrityId)
            ->assertJsonMissingPath('data.items.0.social_handles')
            ->assertJsonMissingPath('data.items.0.estimated_followers');

        $this->getJson('/api/v1/microstores/'.$microstoreRes->json('data.slug'))
            ->assertOk()->assertJsonMissingPath('data.social_handles')->assertJsonMissingPath('data.estimated_followers');
    }
}
