<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('supplier_orders')) {
            Schema::table('supplier_orders', function (Blueprint $table): void {
                if (! Schema::hasColumn('supplier_orders', 'quantity')) {
                    $table->unsignedInteger('quantity')->default(1)->after('order_item_id');
                }
                if (! Schema::hasColumn('supplier_orders', 'external_product_id')) {
                    $table->string('external_product_id', 120)->nullable()->after('supplier');
                }
                if (! Schema::hasColumn('supplier_orders', 'external_variant_id')) {
                    $table->string('external_variant_id', 120)->nullable()->after('external_product_id');
                }
                if (! Schema::hasColumn('supplier_orders', 'supplier_product_url')) {
                    $table->text('supplier_product_url')->nullable()->after('external_variant_id');
                }
                if (! Schema::hasColumn('supplier_orders', 'purchased_by')) {
                    $table->foreignId('purchased_by')->nullable()->after('purchased_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('supplier_orders', 'batch_reference')) {
                    $table->string('batch_reference', 64)->nullable()->index()->after('external_supplier_order_id');
                }
            });

            Schema::table('supplier_orders', function (Blueprint $table): void {
                try {
                    $table->index(['order_item_id', 'status'], 'supplier_orders_order_item_status_idx');
                } catch (\Throwable) {
                    // Index already exists
                }
            });
        }

        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            $now = now();

            DB::table('permissions')->updateOrInsert(
                ['name' => 'procurement.purchase'],
                [
                    'domain' => 'procurement',
                    'description' => 'Access the supplier buy queue, bulk-add ordered items to supplier carts in the extension, and mark ordered items as purchased from suppliers.',
                    'is_system' => true,
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );

            $permissionId = DB::table('permissions')->where('name', 'procurement.purchase')->value('id');
            $adminRoleId = DB::table('roles')->where('name', 'admin')->value('id');

            if ($permissionId && $adminRoleId && Schema::hasTable('permission_role')) {
                DB::table('permission_role')->insertOrIgnore([
                    'role_id' => $adminRoleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            $permissionId = DB::table('permissions')->where('name', 'procurement.purchase')->value('id');
            if ($permissionId && Schema::hasTable('permission_role')) {
                DB::table('permission_role')->where('permission_id', $permissionId)->delete();
            }
            DB::table('permissions')->where('name', 'procurement.purchase')->delete();
        }

        if (Schema::hasTable('supplier_orders')) {
            Schema::table('supplier_orders', function (Blueprint $table): void {
                try {
                    $table->dropIndex('supplier_orders_order_item_status_idx');
                } catch (\Throwable) {
                }

                if (Schema::hasColumn('supplier_orders', 'purchased_by')) {
                    $table->dropConstrainedForeignId('purchased_by');
                }

                $dropCols = array_values(array_filter([
                    Schema::hasColumn('supplier_orders', 'quantity') ? 'quantity' : null,
                    Schema::hasColumn('supplier_orders', 'external_product_id') ? 'external_product_id' : null,
                    Schema::hasColumn('supplier_orders', 'external_variant_id') ? 'external_variant_id' : null,
                    Schema::hasColumn('supplier_orders', 'supplier_product_url') ? 'supplier_product_url' : null,
                    Schema::hasColumn('supplier_orders', 'batch_reference') ? 'batch_reference' : null,
                ]));

                if ($dropCols !== []) {
                    $table->dropColumn($dropCols);
                }
            });
        }
    }
};
