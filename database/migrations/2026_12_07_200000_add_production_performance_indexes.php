<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->index('product_id', 'order_items_product_id_idx');
            $table->index('variant_id', 'order_items_variant_id_idx');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->index(['status', 'created_at'], 'orders_status_created_at_idx');
            $table->index(['payment_status', 'created_at'], 'orders_payment_status_created_at_idx');
            $table->index(['user_id', 'created_at'], 'orders_user_id_created_at_idx');
            $table->index('shipping_address_id', 'orders_shipping_address_id_idx');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->index(['status', 'category_id', 'price'], 'products_status_category_price_idx');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['status', 'created_at'], 'payments_status_created_at_idx');
        });

        Schema::table('inventory_reservations', function (Blueprint $table): void {
            $table->index(['order_id', 'status'], 'inventory_reservations_order_status_idx');
        });

        Schema::table('checkout_quote_items', function (Blueprint $table): void {
            $table->index('checkout_quote_id', 'checkout_quote_items_quote_id_idx');
        });

        // PostgreSQL functional indexes for case-insensitive LOWER(email) lookups
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS users_lower_email_idx ON users (LOWER(email))');
            DB::statement('CREATE INDEX IF NOT EXISTS password_reset_tokens_lower_email_idx ON password_reset_tokens (LOWER(email))');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS users_lower_email_idx');
            DB::statement('DROP INDEX IF EXISTS password_reset_tokens_lower_email_idx');
        }

        Schema::table('checkout_quote_items', function (Blueprint $table): void {
            $table->dropIndex('checkout_quote_items_quote_id_idx');
        });

        Schema::table('inventory_reservations', function (Blueprint $table): void {
            $table->dropIndex('inventory_reservations_order_status_idx');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_status_created_at_idx');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex('products_status_category_price_idx');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_status_created_at_idx');
            $table->dropIndex('orders_payment_status_created_at_idx');
            $table->dropIndex('orders_user_id_created_at_idx');
            $table->dropIndex('orders_shipping_address_id_idx');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropIndex('order_items_product_id_idx');
            $table->dropIndex('order_items_variant_id_idx');
        });
    }
};
