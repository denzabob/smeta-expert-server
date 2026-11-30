<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Price imports feed the operation price base.
 *
 * - price_imports: who the prices come from (organization), when (price_date), where
 *   (source_url), region and visibility of the resulting prices; evidence_record_id is
 *   the evidence of the whole price list (its file and/or link), shared by all rows.
 * - price_import_items.observation_id: the price-base observation created when the row
 *   is linked to an operation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_imports', function (Blueprint $table) {
            $table->string('organization_name', 255)->nullable();
            $table->date('price_date')->nullable();
            $table->string('source_url', 2000)->nullable();
            $table->foreignId('region_id')->nullable()->constrained('regions')->nullOnDelete();
            $table->string('visibility', 16)->default('shared');
            $table->foreignId('evidence_record_id')->nullable()->constrained('evidence_records')->nullOnDelete();
        });

        // Existing imports were uploaded without a visibility choice: keep their prices private.
        DB::table('price_imports')->update(['visibility' => 'private']);

        Schema::table('price_import_items', function (Blueprint $table) {
            $table->foreignId('observation_id')->nullable()->constrained('operation_price_observations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('price_import_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('observation_id');
        });

        Schema::table('price_imports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('evidence_record_id');
            $table->dropConstrainedForeignId('region_id');
            $table->dropColumn(['organization_name', 'price_date', 'source_url', 'visibility']);
        });
    }
};
