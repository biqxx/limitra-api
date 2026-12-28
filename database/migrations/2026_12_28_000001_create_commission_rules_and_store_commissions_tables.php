<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('commission_channel_configs')) {
            Schema::create('commission_channel_configs', function (Blueprint $table): void {
                $table->id();
                $table->string('channel', 40)->unique();
                $table->unsignedInteger('global_rate_basis_points')->default(0);
                $table->string('tier_application_mode', 20)->default('marginal');
                $table->string('tier_rate_behavior', 20)->default('additive');
                $table->boolean('is_active')->default(true);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        $now = now();
        DB::table('commission_channel_configs')->insertOrIgnore([
            [
                'channel' => 'affiliate',
                'global_rate_basis_points' => 500,
                'tier_application_mode' => 'marginal',
                'tier_rate_behavior' => 'additive',
                'is_active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'channel' => 'microstore',
                'global_rate_basis_points' => 1000,
                'tier_application_mode' => 'marginal',
                'tier_rate_behavior' => 'additive',
                'is_active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'channel' => 'celebrity_store',
                'global_rate_basis_points' => 1500,
                'tier_application_mode' => 'marginal',
                'tier_rate_behavior' => 'additive',
                'is_active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        if (! Schema::hasTable('commission_category_rates')) {
            Schema::create('commission_category_rates', function (Blueprint $table): void {
                $table->id();
                $table->string('channel', 40);
                $table->foreignId('category_id')->constrained('categories')->cascadeOnDelete();
                $table->unsignedInteger('rate_basis_points');
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['channel', 'category_id']);
                $table->index(['category_id', 'channel']);
            });
        }

        if (! Schema::hasTable('commission_volume_tiers')) {
            Schema::create('commission_volume_tiers', function (Blueprint $table): void {
                $table->id();
                $table->string('channel', 40);
                $table->string('name', 120);
                $table->decimal('min_monthly_sales_ngn', 14, 2);
                $table->unsignedInteger('rate_basis_points');
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['channel', 'min_monthly_sales_ngn'], 'comm_vol_tiers_channel_min_unique');
                $table->index(['channel', 'sort_order']);
            });
        }

        if (! Schema::hasTable('product_commission_overrides')) {
            Schema::create('product_commission_overrides', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->string('channel', 40);
                $table->unsignedInteger('rate_basis_points');
                $table->boolean('apply_volume_tiers')->default(false);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['product_id', 'channel']);
                $table->index(['channel', 'product_id']);
            });
        }

        if (! Schema::hasTable('store_commissions')) {
            Schema::create('store_commissions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('microstore_id')->constrained('microstores')->cascadeOnDelete();
                $table->string('channel', 40);
                $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
                $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->string('commission_month', 7);
                $table->decimal('sale_amount', 14, 2);
                $table->unsignedInteger('base_rate_basis_points')->default(0);
                $table->integer('tier_bonus_basis_points')->default(0);
                $table->unsignedInteger('effective_rate_basis_points')->default(0);
                $table->string('rate_source', 40)->default('global');
                $table->decimal('commission_amount', 14, 2);
                $table->string('status', 20)->default('pending');
                $table->timestamp('settled_at')->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(['microstore_id', 'order_item_id']);
                $table->index(['microstore_id', 'commission_month', 'status'], 'store_comm_store_month_status_idx');
                $table->index(['order_id']);
            });
        }

        if (! Schema::hasTable('commission_tier_adjustments')) {
            Schema::create('commission_tier_adjustments', function (Blueprint $table): void {
                $table->id();
                $table->string('channel', 40);
                $table->foreignId('affiliate_id')->nullable()->constrained('affiliates')->cascadeOnDelete();
                $table->foreignId('microstore_id')->nullable()->constrained('microstores')->cascadeOnDelete();
                $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
                $table->string('commission_month', 7);
                $table->string('tier_name', 120)->nullable();
                $table->decimal('threshold_ngn', 14, 2)->default(0);
                $table->decimal('prior_sales_ngn', 14, 2)->default(0);
                $table->integer('delta_basis_points')->default(0);
                $table->decimal('adjustment_amount', 14, 2);
                $table->string('status', 20)->default('applied');
                $table->string('idempotency_key', 160)->unique();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['channel', 'commission_month'], 'comm_tier_adj_channel_month_idx');
                $table->index(['affiliate_id', 'commission_month'], 'comm_tier_adj_aff_month_idx');
                $table->index(['microstore_id', 'commission_month'], 'comm_tier_adj_store_month_idx');
            });
        }

        Schema::table('affiliate_commissions', function (Blueprint $table): void {
            if (! Schema::hasColumn('affiliate_commissions', 'base_rate_basis_points')) {
                $table->unsignedInteger('base_rate_basis_points')->nullable()->after('commission_percent');
            }
            if (! Schema::hasColumn('affiliate_commissions', 'tier_bonus_basis_points')) {
                $table->integer('tier_bonus_basis_points')->nullable()->after('base_rate_basis_points');
            }
            if (! Schema::hasColumn('affiliate_commissions', 'rate_source')) {
                $table->string('rate_source', 40)->nullable()->after('tier_bonus_basis_points');
            }
            if (! Schema::hasColumn('affiliate_commissions', 'commission_month')) {
                $table->string('commission_month', 7)->nullable()->after('rate_source');
                $table->index(['affiliate_id', 'commission_month'], 'aff_comm_aff_month_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_commissions', function (Blueprint $table): void {
            if (Schema::hasColumn('affiliate_commissions', 'commission_month')) {
                $table->dropIndex('aff_comm_aff_month_idx');
            }
            foreach (['commission_month', 'rate_source', 'tier_bonus_basis_points', 'base_rate_basis_points'] as $col) {
                if (Schema::hasColumn('affiliate_commissions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::dropIfExists('commission_tier_adjustments');
        Schema::dropIfExists('store_commissions');
        Schema::dropIfExists('product_commission_overrides');
        Schema::dropIfExists('commission_volume_tiers');
        Schema::dropIfExists('commission_category_rates');
        Schema::dropIfExists('commission_channel_configs');
    }
};
