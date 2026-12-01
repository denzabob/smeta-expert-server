<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->date('valuation_date')->nullable()->after('price_confirmation_freshness_days');
            $table->json('price_policy')->nullable()->after('valuation_date');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['valuation_date', 'price_policy']);
        });
    }
};
