<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI price recognition drafts. Nothing here is a price yet: recognized rows wait for the
 * user's decision before an import is created.
 *
 * - price_extractions: one recognition request.
 * - price_extraction_sources: the stored files the prices were read from.
 * - price_extraction_parts: one model call each (a screenshot or a block of table rows).
 * - price_extraction_rows: recognized rows and how they were checked against the source.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_extractions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('source_kind', 16);
            $table->string('status', 16);
            $table->string('sheet_name', 255)->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('price_extraction_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('extraction_id')->constrained('price_extractions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('file_path');
            $table->string('storage_disk', 32);
            $table->string('original_filename');
            $table->string('mime_type', 127);
            $table->unsignedBigInteger('file_size');
            $table->char('sha256', 64);
            $table->timestamps();
        });

        Schema::create('price_extraction_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('extraction_id')->constrained('price_extractions')->cascadeOnDelete();
            $table->foreignId('source_id')->constrained('price_extraction_sources')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('status', 16);
            // Table parts keep the exact rows sent to the model: prices are checked against them.
            $table->json('input_json')->nullable();
            $table->unsignedInteger('estimated_input_tokens');
            $table->foreignId('ai_token_operation_id')->nullable()->constrained('ai_token_operations')->nullOnDelete();
            $table->string('error_code', 64)->nullable();
            $table->unsignedInteger('skipped_rows')->default(0);
            $table->string('provider', 64)->nullable();
            $table->string('model', 255)->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['extraction_id', 'position']);
        });

        Schema::create('price_extraction_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('extraction_id')->constrained('price_extractions')->cascadeOnDelete();
            $table->foreignId('part_id')->constrained('price_extraction_parts')->cascadeOnDelete();
            $table->foreignId('source_id')->constrained('price_extraction_sources')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('name');
            $table->decimal('price', 14, 4);
            // The price exactly as the model copied it from the source.
            $table->string('price_text', 100);
            $table->string('unit', 40)->nullable();
            $table->string('note')->nullable();
            $table->unsignedInteger('source_line')->nullable();
            $table->text('source_excerpt')->nullable();
            $table->string('verification', 16);
            $table->timestamps();

            $table->index(['extraction_id', 'part_id', 'position'], 'price_extraction_rows_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_extraction_rows');
        Schema::dropIfExists('price_extraction_parts');
        Schema::dropIfExists('price_extraction_sources');
        Schema::dropIfExists('price_extractions');
    }
};
