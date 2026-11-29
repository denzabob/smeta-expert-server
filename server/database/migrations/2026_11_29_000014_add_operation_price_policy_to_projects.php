<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operation price policy per project (same structure as the material price_policy).
 *
 * Existing projects keep the previous operation pricing: their policy is stored as
 * {"enabled": false} until the user switches it on in project settings. New projects
 * (NULL column) get the default policy with enabled = true (Project::defaultOperationPricePolicy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->json('operation_price_policy')->nullable();
        });

        DB::table('projects')->update(['operation_price_policy' => json_encode(['enabled' => false])]);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('operation_price_policy');
        });
    }
};
