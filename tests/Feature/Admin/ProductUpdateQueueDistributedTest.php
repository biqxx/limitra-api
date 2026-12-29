<?php

namespace Tests\Feature\Admin;

use App\Models\Product\Product;
use App\Models\Product\ProductSource;
use App\Models\Product\ProductUpdateQueueItem;
use App\Models\User;
use App\Models\User\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductUpdateQueueDistributedTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRoles(string $email, string $legacyRole, array $roleNames): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'role' => $legacyRole,
        ]);

        $roleIds = Role::query()->whereIn('name', $roleNames)->pluck('id')->all();
        $user->roles()->sync($roleIds);

        return $user;
    }

    public function test_owner_permissions_allow_both_owners_and_block_other_super_admins(): void
    {
        $dj = $this->createUserWithRoles('a.dunju@limitra.com.ng', 'admin', ['admin', 'catalog_ai_owner', 'catalog_bulk_update_owner']);
        $bj = $this->createUserWithRoles('bjquyum@limitra.com.ng', 'admin', ['admin', 'catalog_ai_owner', 'catalog_bulk_update_owner']);
        $other = $this->createUserWithRoles('moshood@limitra.com.ng', 'admin', ['admin']);

        foreach ([$dj, $bj] as $owner) {
            $this->actingAs($owner, 'api')
                ->getJson('/api/v1/admin/settings/ai-recategorize/runs')
                ->assertOk();
            $this->actingAs($owner, 'api')
                ->getJson('/api/v1/admin/settings/product-update-queue/status')
                ->assertOk();
        }

        $this->actingAs($other, 'api')
            ->getJson('/api/v1/admin/settings/ai-recategorize/runs')
            ->assertForbidden();
        $this->actingAs($other, 'api')
            ->getJson('/api/v1/admin/settings/product-update-queue/status')
            ->assertForbidden();
        $this->actingAs($other, 'api')
            ->postJson('/api/v1/admin/roles', [
                'name' => 'sneaky_bulk_queue_role',
                'display_name' => 'Sneaky',
                'permissions' => ['catalog.bulk_update_queue'],
            ])
            ->assertForbidden();
    }

    public function test_bulk_enqueue_atomic_claim_conflict_and_release(): void
    {
        $owner = $this->createUserWithRoles('a.dunju@limitra.com.ng', 'admin', ['admin', 'catalog_ai_owner', 'catalog_bulk_update_owner']);
        $staffB = $this->createUserWithRoles('staffb@limitra.com.ng', 'admin', ['admin']);

        $p1 = Product::factory()->create(['status' => 'active']);
        $p2 = Product::factory()->create(['status' => 'active']);

        ProductSource::query()->create([
            'product_id' => $p1->id,
            'supplier' => 'amazon',
            'external_product_id' => 'B000000001',
            'supplier_url' => 'https://www.amazon.com/dp/B000000001',
            'supplier_price' => 19.99,
            'supplier_currency' => 'USD',
        ]);
        ProductSource::query()->create([
            'product_id' => $p2->id,
            'supplier' => 'ebay',
            'external_product_id' => '123456789012',
            'supplier_url' => 'https://www.ebay.com/itm/123456789012',
            'supplier_price' => 29.99,
            'supplier_currency' => 'USD',
        ]);

        // Bulk enqueue twice: second call skips both already queued
        $this->actingAs($owner, 'api')
            ->postJson('/api/v1/admin/settings/product-update-queue/enqueue-all', ['scope' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.enqueued_count', 2)
            ->assertJsonPath('data.already_queued_count', 0);

        $this->actingAs($owner, 'api')
            ->postJson('/api/v1/admin/settings/product-update-queue/enqueue-all', ['scope' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.enqueued_count', 0)
            ->assertJsonPath('data.already_queued_count', 2);

        // Two distinct workers claim disjoint items
        $claimA = $this->actingAs($owner, 'api')
            ->postJson('/api/v1/admin/sourcing/update-queue/claim-next', [
                'limit' => 1,
                'worker_id' => 'worker-a',
            ])
            ->assertOk();
        $claimB = $this->actingAs($staffB, 'api')
            ->postJson('/api/v1/admin/sourcing/update-queue/claim-next', [
                'limit' => 1,
                'worker_id' => 'worker-b',
            ])
            ->assertOk();

        $itemA = $claimA->json('data.items.0');
        $itemB = $claimB->json('data.items.0');
        $this->assertNotNull($itemA);
        $this->assertNotNull($itemB);
        $this->assertNotSame($itemA['id'], $itemB['id']);

        // Worker B cannot complete Worker A's active lease
        $this->actingAs($staffB, 'api')
            ->postJson("/api/v1/admin/sourcing/update-queue/{$itemA['id']}/complete", [
                'worker_id' => 'worker-b',
                'price' => 21.99,
                'currency' => 'USD',
            ])
            ->assertStatus(409);

        // Worker A releases item with cooldown; it becomes delayed pending
        $this->actingAs($owner, 'api')
            ->postJson("/api/v1/admin/sourcing/update-queue/{$itemA['id']}/release", [
                'worker_id' => 'worker-a',
                'retry_after_seconds' => 900,
                'reason' => 'Amazon rate limited (429).',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ProductUpdateQueueItem::STATUS_PENDING);

        $freshA = ProductUpdateQueueItem::query()->findOrFail($itemA['id']);
        $this->assertNotNull($freshA->next_attempt_at);
        $this->assertTrue($freshA->next_attempt_at->isFuture());

        // Claim-next returns empty because item A is cooling down and item B is leased
        $this->actingAs($owner, 'api')
            ->postJson('/api/v1/admin/sourcing/update-queue/claim-next', [
                'limit' => 1,
                'worker_id' => 'worker-a',
            ])
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }
}
