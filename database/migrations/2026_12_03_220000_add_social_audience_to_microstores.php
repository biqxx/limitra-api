<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('microstores', function (Blueprint $table): void {
            $table->json('social_handles')->nullable();
            $table->unsignedInteger('estimated_followers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('microstores', function (Blueprint $table): void {
            $table->dropColumn(['social_handles', 'estimated_followers']);
        });
    }
};
