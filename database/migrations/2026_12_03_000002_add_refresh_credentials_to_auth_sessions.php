<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auth_sessions', function (Blueprint $table): void {
            $table->char('refresh_token_hash', 64)->nullable()->unique();
            $table->timestamp('refresh_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('auth_sessions', function (Blueprint $table): void {
            $table->dropUnique(['refresh_token_hash']);
            $table->dropColumn(['refresh_token_hash', 'refresh_expires_at']);
        });
    }
};
