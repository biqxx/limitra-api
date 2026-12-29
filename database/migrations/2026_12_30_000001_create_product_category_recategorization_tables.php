<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_category_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 32)->default('queued')->index();
            $table->string('scope', 32)->default('all');
            $table->json('scope_payload')->nullable();
            $table->string('batch_id', 100)->nullable()->index();
            $table->string('primary_model', 120)->nullable();
            $table->string('cascade_model', 120)->nullable();
            $table->boolean('use_cascade')->default(true);
            $table->unsignedInteger('total_products')->default(0);
            $table->unsignedInteger('processed_products')->default(0);
            $table->unsignedInteger('suggested_changes')->default(0);
            $table->unsignedInteger('high_confidence_changes')->default(0);
            $table->unsignedInteger('medium_confidence_changes')->default(0);
            $table->unsignedInteger('low_confidence_changes')->default(0);
            $table->unsignedInteger('applied_changes')->default(0);
            $table->unsignedInteger('failed_batches')->default(0);
            $table->text('last_error')->nullable();
            $table->json('summary')->nullable();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('rolled_back_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();
        });

        Schema::create('product_category_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('product_category_runs')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('old_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('old_subcategory_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('new_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('new_subcategory_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->decimal('confidence', 4, 3)->default(0);
            $table->boolean('keep_current')->default(false);
            $table->boolean('has_change')->default(false)->index();
            $table->string('status', 24)->default('pending')->index();
            $table->string('reason', 500)->nullable();
            $table->string('model_used', 120)->nullable();
            $table->unsignedTinyInteger('pass_number')->default(1);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->unique(['run_id', 'product_id']);
            $table->index(['run_id', 'has_change', 'status', 'confidence'], 'pcs_run_change_status_conf_idx');
        });

        $now = now();

        DB::table('permissions')->updateOrInsert(
            ['name' => 'catalog.ai_recategorize'],
            [
                'domain' => 'catalog',
                'description' => 'Trigger, review, apply, and roll back AI bulk product recategorization runs (owner-only explicit grant).',
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        DB::table('roles')->updateOrInsert(
            ['name' => 'catalog_ai_owner'],
            [
                'display_name' => 'Catalog AI Owner',
                'description' => 'Exclusive owner permission to trigger and manage AI bulk product recategorization.',
                'is_system' => true,
                'is_super_admin' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        $permissionId = DB::table('permissions')->where('name', 'catalog.ai_recategorize')->value('id');
        $roleId = DB::table('roles')->where('name', 'catalog_ai_owner')->value('id');

        if ($permissionId && $roleId) {
            DB::table('permission_role')->insertOrIgnore([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        }

        if ($roleId) {
            $ownerId = DB::table('users')
                ->whereRaw('LOWER(email) = ?', ['a.dunju@limitra.com.ng'])
                ->value('id');

            if ($ownerId) {
                DB::table('role_user')->insertOrIgnore([
                    'user_id' => $ownerId,
                    'role_id' => $roleId,
                    'assigned_by' => null,
                    'is_primary' => false,
                    'assigned_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('name', 'catalog_ai_owner')->value('id');
        $permissionId = DB::table('permissions')->where('name', 'catalog.ai_recategorize')->value('id');

        if ($roleId) {
            DB::table('role_user')->where('role_id', $roleId)->delete();
            DB::table('permission_role')->where('role_id', $roleId)->delete();
            DB::table('roles')->where('id', $roleId)->delete();
        }

        if ($permissionId) {
            DB::table('permission_role')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        Schema::dropIfExists('product_category_suggestions');
        Schema::dropIfExists('product_category_runs');
    }
};
