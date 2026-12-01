<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_price_histories', function (Blueprint $table) {
            $table->foreignId('observed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('visibility', ['private', 'shared'])->default('shared');
            $table->index(['material_id', 'visibility', 'observed_at'], 'mph_material_visibility_observed_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('material_price_histories')->where('visibility', 'private')->exists()
            || DB::table('evidence_records')->where('metadata_json->material_observation_visibility', 'private')->exists()) {
            throw new RuntimeException('Cannot remove price observation visibility while private observations exist.');
        }

        Schema::table('material_price_histories', function (Blueprint $table) {
            $table->dropIndex('mph_material_visibility_observed_idx');
            $table->dropConstrainedForeignId('observed_by_user_id');
            $table->dropColumn('visibility');
        });
    }
};
