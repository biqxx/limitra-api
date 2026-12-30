<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('supplier_orders')
            ->whereRaw("UPPER(COALESCE(procurement_cost_currency, 'USD')) != 'NGN'")
            ->where('exchange_rate', '<=', 1.0001)
            ->where('procurement_cost_amount', '>', 0)
            ->get([
                'id',
                'order_item_id',
                'quantity',
                'procurement_cost_amount',
                'procurement_cost_currency',
                'shipping_cost_amount',
                'customs_cost_amount',
            ]);

        foreach ($rows as $row) {
            if (! $row->order_item_id) {
                continue;
            }

            $productId = DB::table('order_items')->where('id', $row->order_item_id)->value('product_id');
            if (! $productId) {
                continue;
            }

            $source = DB::table('product_sources')
                ->where('product_id', $productId)
                ->orderByDesc('id')
                ->first(['id', 'cost_breakdown', 'approved_price_quote_id', 'current_price_quote_id']);

            if (! $source) {
                continue;
            }

            $breakdownRaw = null;
            if ($source->approved_price_quote_id) {
                $breakdownRaw = DB::table('product_price_quotes')
                    ->where('id', $source->approved_price_quote_id)
                    ->value('cost_breakdown');
            }
            if ($breakdownRaw === null && $source->current_price_quote_id) {
                $breakdownRaw = DB::table('product_price_quotes')
                    ->where('id', $source->current_price_quote_id)
                    ->value('cost_breakdown');
            }
            if ($breakdownRaw === null) {
                $breakdownRaw = $source->cost_breakdown;
            }

            $breakdown = is_string($breakdownRaw) ? json_decode($breakdownRaw, true) : (is_array($breakdownRaw) ? $breakdownRaw : null);
            if (! is_array($breakdown)) {
                continue;
            }

            $currency = strtoupper(trim((string) ($row->procurement_cost_currency ?: 'USD')));
            $breakdownCurrency = strtoupper(trim((string) ($breakdown['supplier_currency'] ?? '')));
            $rate = (float) ($breakdown['supplier_effective_rate_ngn'] ?? 0);

            if ($breakdownCurrency !== $currency || $rate <= 1.0) {
                continue;
            }

            $qty = max(1, (int) ($row->quantity ?: 1));
            $updates = [
                'exchange_rate' => round($rate, 4),
                'local_cost_amount' => round(((float) $row->procurement_cost_amount) * $rate, 2),
                'updated_at' => now(),
            ];

            if ((float) ($row->shipping_cost_amount ?? 0) <= 0.0) {
                $unitShippingAndTax = (float) ($breakdown['sales_tax_ngn'] ?? 0)
                    + (float) ($breakdown['air_cargo_ngn'] ?? 0)
                    + (float) ($breakdown['processing_fee_ngn'] ?? 0)
                    + (! empty($breakdown['local_shipping_included']) ? (float) ($breakdown['local_shipping_ngn'] ?? 0) : 0.0);
                $updates['shipping_cost_amount'] = round($unitShippingAndTax * $qty, 2);
            }

            if ((float) ($row->customs_cost_amount ?? 0) <= 0.0) {
                $updates['customs_cost_amount'] = round(((float) ($breakdown['customs_ngn'] ?? 0)) * $qty, 2);
            }

            DB::table('supplier_orders')
                ->where('id', $row->id)
                ->update($updates);
        }
    }

    public function down(): void
    {
        // Data backfill migration; safe no-op on rollback.
    }
};
