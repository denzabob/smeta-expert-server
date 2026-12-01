<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI token metering.
 *
 * - ai_token_operations: one row per paid AI action. A reservation is made before the
 *   model call and is then either charged (actual model tokens) or released.
 *   period_start is the calendar month the operation counts in.
 * - ai_token_accounts: one row per user, locked to serialize that user's reservations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_token_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('ai_token_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('operation_key', 150);
            $table->string('feature', 64);
            $table->string('status', 16);
            $table->date('period_start');
            $table->unsignedBigInteger('reserved_tokens');
            $table->unsignedBigInteger('charged_tokens')->default(0);
            // Tokens reported by the provider; kept for released operations too.
            $table->unsignedBigInteger('prompt_tokens')->nullable();
            $table->unsignedBigInteger('completion_tokens')->nullable();
            $table->string('provider', 64)->nullable();
            $table->string('model', 255)->nullable();
            // Plan and monthly limit in force at reservation time (null limit = unlimited).
            $table->string('plan_code')->nullable();
            $table->unsignedBigInteger('limit_snapshot')->nullable();
            $table->string('release_reason', 100)->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'operation_key'], 'ai_token_operations_user_key_unique');
            $table->index(['user_id', 'period_start', 'status'], 'ai_token_operations_user_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_token_operations');
        Schema::dropIfExists('ai_token_accounts');
    }
};
