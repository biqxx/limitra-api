<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_recalculation_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 32)->index();
            $table->json('scope_payload')->nullable();
            $table->string('status', 24)->default('queued')->index();
            $table->string('batch_id', 64)->nullable()->index();
            $table->unsignedInteger('total_sources')->default(0);
            $table->unsignedInteger('processed_sources')->default(0);
            $table->unsignedInteger('updated_sources')->default(0);
            $table->unsignedInteger('skipped_sources')->default(0);
            $table->unsignedInteger('failed_sources')->default(0);
            $table->unsignedInteger('discounts_preserved')->default(0);
            $table->unsignedInteger('discounts_cleared')->default(0);
            $table->boolean('auto_approve')->default(true);
            $table->boolean('preserve_discounts')->default(true);
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('superseded_by_id')->nullable()->index();
            $table->json('error_sample')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id'], 'pricing_recalc_runs_status_id_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_recalculation_runs');
    }
};
