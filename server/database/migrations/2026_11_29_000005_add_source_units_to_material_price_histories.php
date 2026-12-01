<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_price_histories', function (Blueprint $table) {
            $table->decimal('source_price', 18, 4)->nullable()->after('price_per_unit');
            $table->string('source_unit', 50)->nullable()->after('source_price');
            $table->decimal('conversion_factor', 18, 6)->nullable()->after('source_unit');
        });
    }

    public function down(): void
    {
        Schema::table('material_price_histories', function (Blueprint $table) {
            $table->dropColumn(['source_price', 'source_unit', 'conversion_factor']);
        });
    }
};
