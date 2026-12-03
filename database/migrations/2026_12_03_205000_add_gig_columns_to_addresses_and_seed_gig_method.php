<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('addresses', function (Blueprint $table): void {
            if (! Schema::hasColumn('addresses', 'gig_station_id')) {
                $table->unsignedInteger('gig_station_id')->nullable()->after('redstar_town_id');
            }
            if (! Schema::hasColumn('addresses', 'gig_service_centre_id')) {
                $table->unsignedInteger('gig_service_centre_id')->nullable()->after('gig_station_id');
            }
            if (! Schema::hasColumn('addresses', 'latitude')) {
                $table->decimal('latitude', 10, 7)->nullable()->after('gig_service_centre_id');
            }
            if (! Schema::hasColumn('addresses', 'longitude')) {
                $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            }
        });

        if (Schema::hasTable('delivery_methods')) {
            $now = now();
            $gigId = DB::table('delivery_methods')->where('code', 'gig')->value('id');

            if (! $gigId) {
                $gigId = DB::table('delivery_methods')->insertGetId([
                    'code' => 'gig',
                    'name' => 'GIG Logistics',
                    'type' => 'standard',
                    'active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('delivery_methods')->where('id', $gigId)->update([
                    'name' => 'GIG Logistics',
                    'active' => true,
                    'updated_at' => $now,
                ]);
            }

            $redstarId = DB::table('delivery_methods')->where('code', 'redstar')->value('id');
            if ($redstarId) {
                DB::table('delivery_methods')->where('id', $redstarId)->update([
                    'active' => false,
                    'updated_at' => $now,
                ]);

                if (Schema::hasTable('delivery_zone_method')) {
                    $pivots = DB::table('delivery_zone_method')->where('delivery_method_id', $redstarId)->get();
                    foreach ($pivots as $pivot) {
                        $exists = DB::table('delivery_zone_method')
                            ->where('delivery_zone_id', $pivot->delivery_zone_id)
                            ->where('delivery_method_id', $gigId)
                            ->exists();

                        if (! $exists) {
                            DB::table('delivery_zone_method')->insert([
                                'delivery_zone_id' => $pivot->delivery_zone_id,
                                'delivery_method_id' => $gigId,
                                'base_fee' => $pivot->base_fee ?? 0,
                                'per_kg_fee' => $pivot->per_kg_fee ?? 0,
                                'minimum_order' => $pivot->minimum_order,
                                'free_shipping_threshold' => $pivot->free_shipping_threshold,
                                'estimated_days_min' => $pivot->estimated_days_min ?? 2,
                                'estimated_days_max' => $pivot->estimated_days_max ?? 5,
                                'active' => true,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('addresses', function (Blueprint $table): void {
            foreach (['longitude', 'latitude', 'gig_service_centre_id', 'gig_station_id'] as $col) {
                if (Schema::hasColumn('addresses', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
