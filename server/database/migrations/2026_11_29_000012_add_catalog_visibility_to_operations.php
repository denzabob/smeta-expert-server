<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared operation catalog.
 *
 * - visibility: private (only the owner), public (published to the catalog by a user),
 *   curated (checked by an administrator). Existing user operations stay private,
 *   system/parser operations (no owner) become curated.
 * - catalog_operation_id: links a personal operation to a catalog operation, so that
 *   shared prices of the catalog operation can apply to it (block 4b).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->string('visibility', 16)->default('private')->after('origin');
            $table->foreignId('catalog_operation_id')
                ->nullable()
                ->after('visibility')
                ->constrained('operations')
                ->nullOnDelete();

            $table->index(['visibility', 'operation_kind'], 'operations_visibility_kind_idx');
        });

        DB::table('operations')->whereNull('user_id')->update(['visibility' => 'curated']);
    }

    public function down(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->dropIndex('operations_visibility_kind_idx');
            $table->dropConstrainedForeignId('catalog_operation_id');
            $table->dropColumn('visibility');
        });
    }
};
