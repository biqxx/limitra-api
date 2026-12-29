<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OWNER_EMAILS = [
        'a.dunju@limitra.com.ng',
        'bjquyum@limitra.com.ng',
    ];

    public function up(): void
    {
        Schema::table('product_update_queue_items', function (Blueprint $table): void {
            $table->foreignId('claimed_by')
                ->nullable()
                ->after('requested_by')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('worker_id', 64)
                ->nullable()
                ->after('claimed_by')
                ->index();
            $table->unsignedSmallInteger('max_attempts')
                ->default(3)
                ->after('attempts');
            $table->timestamp('lease_expires_at')
                ->nullable()
                ->after('started_at')
                ->index();
            $table->timestamp('next_attempt_at')
                ->nullable()
                ->after('lease_expires_at')
                ->index();

            $table->index(['status', 'next_attempt_at', 'id'], 'puqi_status_next_id_idx');
            $table->index(['status', 'lease_expires_at'], 'puqi_status_lease_idx');
        });

        $now = now();

        DB::table('permissions')->updateOrInsert(
            ['name' => 'catalog.bulk_update_queue'],
            [
                'domain' => 'catalog',
                'description' => 'Bulk enqueue catalog products into the extension update queue and manage queue runs (owner-only explicit grant).',
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        DB::table('roles')->updateOrInsert(
            ['name' => 'catalog_bulk_update_owner'],
            [
                'display_name' => 'Catalog Bulk Update Owner',
                'description' => 'Exclusive owner permission to enqueue all products for extension price/stock refresh.',
                'is_system' => true,
                'is_super_admin' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        $bulkPermId = DB::table('permissions')->where('name', 'catalog.bulk_update_queue')->value('id');
        $bulkRoleId = DB::table('roles')->where('name', 'catalog_bulk_update_owner')->value('id');
        $aiRoleId = DB::table('roles')->where('name', 'catalog_ai_owner')->value('id');

        if ($bulkPermId && $bulkRoleId) {
            DB::table('permission_role')->insertOrIgnore([
                'role_id' => $bulkRoleId,
                'permission_id' => $bulkPermId,
            ]);
        }

        $ownerIds = DB::table('users')
            ->whereRaw('LOWER(email) IN (?, ?)', self::OWNER_EMAILS)
            ->pluck('id');

        foreach ($ownerIds as $ownerId) {
            foreach (array_filter([$aiRoleId, $bulkRoleId]) as $roleId) {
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
        $bulkRoleId = DB::table('roles')->where('name', 'catalog_bulk_update_owner')->value('id');
        $bulkPermId = DB::table('permissions')->where('name', 'catalog.bulk_update_queue')->value('id');
        $aiRoleId = DB::table('roles')->where('name', 'catalog_ai_owner')->value('id');

        if ($bulkRoleId) {
            DB::table('role_user')->where('role_id', $bulkRoleId)->delete();
            DB::table('permission_role')->where('role_id', $bulkRoleId)->delete();
            DB::table('roles')->where('id', $bulkRoleId)->delete();
        }

        if ($bulkPermId) {
            DB::table('permission_role')->where('permission_id', $bulkPermId)->delete();
            DB::table('permissions')->where('id', $bulkPermId)->delete();
        }

        if ($aiRoleId) {
            $bjUserId = DB::table('users')
                ->whereRaw('LOWER(email) = ?', ['bjquyum@limitra.com.ng'])
                ->value('id');
            if ($bjUserId) {
                DB::table('role_user')
                    ->where('role_id', $aiRoleId)
                    ->where('user_id', $bjUserId)
                    ->delete();
            }
        }

        Schema::table('product_update_queue_items', function (Blueprint $table): void {
            $table->dropIndex('puqi_status_next_id_idx');
            $table->dropIndex('puqi_status_lease_idx');
            $table->dropConstrainedForeignId('claimed_by');
            $table->dropColumn([
                'worker_id',
                'max_attempts',
                'lease_expires_at',
                'next_attempt_at',
            ]);
        });
    }
};
