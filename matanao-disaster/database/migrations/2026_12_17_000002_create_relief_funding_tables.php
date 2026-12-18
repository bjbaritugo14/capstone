<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relief_funding_locks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('revision')->default(0);
        });
        DB::table('relief_funding_locks')->insert(['id' => 1]);

        Schema::create('relief_funding_budgets', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('funding_period');
            $table->string('funding_source');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 16);
            $table->unsignedBigInteger('total_centavos');
            $table->string('reserve_type', 10);
            $table->unsignedBigInteger('reserve_value');
            $table->unsignedBigInteger('reserve_centavos');
            $table->unsignedBigInteger('prior_committed_centavos')->default(0);
            $table->unsignedBigInteger('prior_released_centavos')->default(0);
            $table->json('weights');
            $table->text('remarks')->nullable();
            $table->timestamps();
        });

        Schema::create('relief_funding_reviews', function (Blueprint $table): void {
            $table->id();
            // Preserve the review and financial references if the source report is deleted.
            $table->unsignedBigInteger('report_id')->unique();
            $table->unsignedBigInteger('duplicate_of_report_id')->nullable()->index();
            $table->json('confirmed_distinct_from')->nullable();
            $table->json('deferred_budgets')->nullable();
            $table->unsignedBigInteger('verified_cost_centavos')->nullable();
            $table->unsignedBigInteger('prior_assistance_centavos')->nullable();
            $table->text('cost_basis')->nullable();
            $table->string('severity', 10)->nullable();
            $table->string('priority', 10)->nullable();
            $table->text('override_reason')->nullable();
            $table->text('disposition_reason')->nullable();
            $table->json('original_recommendation')->nullable();
            $table->unsignedBigInteger('reviewed_by');
            $table->timestamps();
        });

        Schema::create('relief_funding_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('budget_id')->constrained('relief_funding_budgets');
            $table->string('status', 16);
            $table->unsignedBigInteger('generated_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->char('fingerprint', 64);
            $table->json('overrides');
            $table->json('snapshot');
            $table->timestamps();
            $table->index(['budget_id', 'status']);
        });

        Schema::create('relief_funding_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('budget_id')->constrained('relief_funding_budgets');
            $table->foreignId('batch_id')->constrained('relief_funding_batches');
            $table->unsignedBigInteger('report_id');
            $table->unsignedBigInteger('active_report_id')->nullable();
            $table->unsignedBigInteger('verified_cost_centavos');
            $table->unsignedBigInteger('unmet_need_centavos');
            $table->unsignedBigInteger('amount_centavos');
            $table->string('status', 16);
            $table->json('assessment');
            $table->timestamps();
            $table->unique(['budget_id', 'active_report_id']);
            $table->unique(['batch_id', 'report_id']);
            $table->index(['report_id', 'status']);
        });

        Schema::create('relief_funding_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('allocation_id')->constrained('relief_funding_allocations');
            $table->unsignedBigInteger('actor_id');
            $table->string('action', 16);
            $table->unsignedBigInteger('amount_centavos');
            $table->text('reference')->nullable();
            $table->timestamp('recorded_at');
            $table->unique(['allocation_id', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relief_funding_transactions');
        Schema::dropIfExists('relief_funding_allocations');
        Schema::dropIfExists('relief_funding_batches');
        Schema::dropIfExists('relief_funding_reviews');
        Schema::dropIfExists('relief_funding_budgets');
        Schema::dropIfExists('relief_funding_locks');
    }
};
