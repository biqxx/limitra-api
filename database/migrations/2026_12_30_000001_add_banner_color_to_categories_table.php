<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('categories') && ! Schema::hasColumn('categories', 'banner_color')) {
            Schema::table('categories', function (Blueprint $table): void {
                $table->string('banner_color', 40)->nullable()->after('icon');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('categories') && Schema::hasColumn('categories', 'banner_color')) {
            Schema::table('categories', function (Blueprint $table): void {
                $table->dropColumn('banner_color');
            });
        }
    }
};
