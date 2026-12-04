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
            $table->foreignId('microstore_id')->nullable()->constrained()->nullOnDelete();
            $table->index(['microstore_id', 'order_id']);
        });

        // Recover only lines that can be matched to the order's credited store
        // and a product already curated there at the time of checkout.
        DB::table('order_items')->whereExists(function ($query): void {
            $query->selectRaw('1')->from('orders')
                ->join('microstore_products', 'microstore_products.microstore_id', '=', 'orders.microstore_id')
                ->whereColumn('orders.id', 'order_items.order_id')
                ->whereColumn('microstore_products.product_id', 'order_items.product_id')
                ->whereColumn('microstore_products.created_at', '<=', 'orders.created_at');
        })->update([
            'microstore_id' => DB::raw('(SELECT orders.microstore_id FROM orders WHERE orders.id = order_items.order_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropIndex(['microstore_id', 'order_id']);
            $table->dropConstrainedForeignId('microstore_id');
        });
    }
};
