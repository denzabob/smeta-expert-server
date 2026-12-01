<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The user's review of recognized rows.
 *
 * - price_extraction_rows: the decision and the corrected values; the recognized values
 *   stay unchanged. price_import_item_id is the import row created on confirmation.
 * - price_extractions.price_import_id: the import created from the accepted rows.
 * - operation_price_observations.correction_note: what a person changed or vouched for in
 *   a recognized price; shown in the price justification report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_extractions', function (Blueprint $table) {
            $table->foreignId('price_import_id')->nullable()->constrained('price_imports')->nullOnDelete();
            $table->dateTime('confirmed_at')->nullable();
        });

        Schema::table('price_extraction_rows', function (Blueprint $table) {
            $table->string('decision', 16)->default('pending');
            $table->string('edited_name')->nullable();
            $table->decimal('edited_price', 14, 4)->nullable();
            $table->string('edited_unit', 40)->nullable();
            // The user accepted a table price that the automatic check could not confirm.
            $table->boolean('confirmed_unverified')->default(false);
            $table->dateTime('decided_at')->nullable();
            $table->foreignId('price_import_item_id')->nullable()->constrained('price_import_items')->nullOnDelete();
        });

        Schema::table('operation_price_observations', function (Blueprint $table) {
            $table->string('correction_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('operation_price_observations', function (Blueprint $table) {
            $table->dropColumn('correction_note');
        });

        Schema::table('price_extraction_rows', function (Blueprint $table) {
            $table->dropConstrainedForeignId('price_import_item_id');
            $table->dropColumn(['decision', 'edited_name', 'edited_price', 'edited_unit', 'confirmed_unverified', 'decided_at']);
        });

        Schema::table('price_extractions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('price_import_id');
            $table->dropColumn('confirmed_at');
        });
    }
};
