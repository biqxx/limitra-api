<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('LOCK TABLE videos IN SHARE ROW EXCLUSIVE MODE');
            }

            $mainId = DB::table('videos')->where('status', 'published')
                ->orderByDesc('is_featured')->orderByDesc('id')->value('id');

            if ($mainId === null) {
                DB::table('videos')->where('is_featured', true)->update(['is_featured' => false]);

                return;
            }

            DB::table('videos')->where('id', '!=', $mainId)->where('is_featured', true)
                ->update(['is_featured' => false]);
            DB::table('videos')->where('id', $mainId)->update(['is_featured' => true]);
        });
    }

    public function down(): void
    {
        // The previous selection cannot be recovered.
    }
};
