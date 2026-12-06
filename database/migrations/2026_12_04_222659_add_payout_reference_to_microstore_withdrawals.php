<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('microstore_withdrawals', function (Blueprint $table) {
            $table->string('payout_reference', 100)->nullable()->unique();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('microstore_withdrawals', function (Blueprint $table) {
            $table->dropUnique(['payout_reference']);
            $table->dropColumn('payout_reference');
        });
    }
};
