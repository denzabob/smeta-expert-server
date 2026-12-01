<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crypto_operations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->string('kind', 32);
            $table->unsignedSmallInteger('quantity');
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->dateTime('expires_at');
            $table->string('policy_version', 32);
            $table->string('plan_code');
            $table->unsignedBigInteger('limit_snapshot')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'request_id']);
            $table->index(['user_id', 'period_start']);
            $table->index('expires_at');
        });

        Schema::create('crypto_operation_slots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('operation_id')->constrained('crypto_operations')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('status', 24);
            $table->dateTime('started_at')->nullable();
            $table->dateTime('hold_until')->nullable();
            $table->string('reported_outcome', 12)->nullable();
            $table->dateTime('reported_at')->nullable();
            $table->foreignId('usage_event_id')->nullable()->unique()->constrained('usage_events')->nullOnDelete();
            $table->timestamps();

            $table->unique(['operation_id', 'position']);
            $table->index(['status', 'hold_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crypto_operation_slots');
        Schema::dropIfExists('crypto_operations');
    }
};
