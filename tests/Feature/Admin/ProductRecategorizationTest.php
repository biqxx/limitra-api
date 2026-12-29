<?php

namespace Tests\Feature\Admin;

use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductCategorySuggestion;
use App\Models\User;
use App\Models\User\Role;
use App\Services\Catalog\CatalogCache;
use App\Services\Sourcing\ProductRecategorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductRecategorizationTest extends TestCase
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

    public function test_only_explicit_owner_can_access_ai_recategorize_endpoints(): void
    {
        $owner = $this->createUserWithRoles('a.dunju@limitra.com.ng', 'admin', ['admin', 'catalog_ai_owner']);
        $otherSuperAdmin = $this->createUserWithRoles('other-admin@limitra.com.ng', 'admin', ['admin']);
        $staff = $this->createUserWithRoles('staff@limitra.com.ng', 'staff', ['staff']);

        $this->actingAs($owner, 'api')
            ->getJson('/api/v1/admin/settings/ai-recategorize/runs')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($otherSuperAdmin, 'api')
            ->getJson('/api/v1/admin/settings/ai-recategorize/runs')
            ->assertForbidden();

        $this->actingAs($staff, 'api')
            ->getJson('/api/v1/admin/settings/ai-recategorize/runs')
            ->assertForbidden();
    }

    public function test_other_super_admin_cannot_grant_owner_only_permission_to_role(): void
    {
        $otherSuperAdmin = $this->createUserWithRoles('other-admin@limitra.com.ng', 'admin', ['admin']);

        $this->actingAs($otherSuperAdmin, 'api')
            ->postJson('/api/v1/admin/roles', [
                'name' => 'sneaky_ai_role',
                'display_name' => 'Sneaky AI Role',
                'permissions' => ['catalog.ai_recategorize'],
            ])
            ->assertForbidden();
    }

    public function test_dry_run_cascade_validation_apply_and_rollback(): void
    {
        config()->set('ai.openrouter.api_key', 'test-key');
        config()->set('ai.openrouter.base_url', 'https://openrouter.test/api/v1');
        config()->set('ai.openrouter.recategorize_models', ['pass1/model']);
        config()->set('ai.openrouter.recategorize_cascade_models', ['pass2/model']);

        $owner = $this->createUserWithRoles('a.dunju@limitra.com.ng', 'admin', ['admin', 'catalog_ai_owner']);

        $beauty = Category::query()->create(['name' => 'Beauty & Personal Care', 'slug' => 'beauty', 'active' => true]);
        $hairCare = Category::query()->create(['name' => 'Hair Care', 'slug' => 'hair-care', 'parent_id' => $beauty->id, 'active' => true]);
        $fragrance = Category::query()->create(['name' => 'Fragrance', 'slug' => 'fragrance', 'active' => true]);
        $perfumes = Category::query()->create(['name' => 'Perfumes', 'slug' => 'perfumes', 'parent_id' => $fragrance->id, 'active' => true]);

        $p1 = Product::factory()->create([
            'name' => 'Dior Sauvage EDP 100ml',
            'category_id' => $beauty->id,
            'subcategory_id' => $hairCare->id,
            'status' => 'active',
        ]);
        $p2 = Product::factory()->create([
            'name' => 'Silk Bonnet',
            'category_id' => $beauty->id,
            'subcategory_id' => $hairCare->id,
            'status' => 'active',
        ]);
        $p3 = Product::factory()->create([
            'name' => 'Unisex Oud Mist',
            'category_id' => $beauty->id,
            'subcategory_id' => $hairCare->id,
            'status' => 'active',
        ]);

        Http::fakeSequence('https://openrouter.test/api/v1/chat/completions')
            ->push([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'results' => [
                                [
                                    'product_id' => $p1->id,
                                    'category_id' => $fragrance->id,
                                    'subcategory_id' => $perfumes->id,
                                    'confidence' => 0.96,
                                    'keep_current' => false,
                                    'reason' => 'EDP perfume belongs in Fragrance > Perfumes.',
                                ],
                                [
                                    'product_id' => $p2->id,
                                    'category_id' => $beauty->id,
                                    'subcategory_id' => $perfumes->id, // mismatched parent -> must be nulled
                                    'confidence' => 0.92,
                                    'keep_current' => false,
                                    'reason' => 'Bad child ID test.',
                                ],
                                [
                                    'product_id' => $p3->id,
                                    'category_id' => $fragrance->id,
                                    'subcategory_id' => $perfumes->id,
                                    'confidence' => 0.78, // triggers pass 2 cascade
                                    'keep_current' => false,
                                    'reason' => 'Oud mist likely Fragrance.',
                                ],
                            ],
                        ]),
                    ],
                ]],
            ])
            ->push([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'results' => [
                                [
                                    'product_id' => $p3->id,
                                    'category_id' => $fragrance->id,
                                    'subcategory_id' => $perfumes->id,
                                    'confidence' => 0.93,
                                    'keep_current' => false,
                                    'reason' => 'Confirmed Fragrance > Perfumes on pass 2.',
                                ],
                            ],
                        ]),
                    ],
                ]],
            ]);

        $service = app(ProductRecategorizationService::class);
        $run = $service->startRun($owner, ['scope' => 'active', 'batch_size' => 25, 'use_cascade' => true], sync: true);

        $this->assertSame('completed', $run->status);
        $this->assertSame(3, $run->processed_products);
        $this->assertSame(3, $run->suggested_changes);
        $this->assertSame(3, $run->high_confidence_changes);

        $s2 = ProductCategorySuggestion::query()->where('run_id', $run->id)->where('product_id', $p2->id)->firstOrFail();
        $this->assertNull($s2->new_subcategory_id);

        $s3 = ProductCategorySuggestion::query()->where('run_id', $run->id)->where('product_id', $p3->id)->firstOrFail();
        $this->assertSame(2, $s3->pass_number);
        $this->assertSame('pass2/model', $s3->model_used);

        $s2->update(['status' => ProductCategorySuggestion::STATUS_REJECTED]);

        $versionBefore = app(CatalogCache::class)->productsVersion();
        $applyResult = $service->applyRun($run, $owner, 0.90, false, false);
        $this->assertSame(2, $applyResult['applied_count']);
        $this->assertNotSame($versionBefore, app(CatalogCache::class)->productsVersion());

        $this->assertSame($fragrance->id, $p1->fresh()->category_id);
        $this->assertSame($perfumes->id, $p1->fresh()->subcategory_id);
        $this->assertSame($beauty->id, $p2->fresh()->category_id); // rejected stays unchanged
        $this->assertSame($fragrance->id, $p3->fresh()->category_id);

        $rollbackResult = $service->rollbackRun($run->fresh(), $owner);
        $this->assertSame(2, $rollbackResult['restored_count']);
        $this->assertSame($beauty->id, $p1->fresh()->category_id);
        $this->assertSame($hairCare->id, $p1->fresh()->subcategory_id);
        $this->assertSame($beauty->id, $p3->fresh()->category_id);
    }
}
