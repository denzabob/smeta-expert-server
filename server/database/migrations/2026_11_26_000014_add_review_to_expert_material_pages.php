<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expert_material_pages', function (Blueprint $table) {
            $table->string('review_status', 24)->nullable();
            $table->longText('review_text')->nullable();
            $table->unsignedInteger('review_revision')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('expert_material_pages')->where('review_revision', '>', 0)->exists()) {
            throw new RuntimeException('Таблица содержит ручные правки страниц.');
        }

        Schema::table('expert_material_pages', function (Blueprint $table) {
            $table->dropColumn(['review_status', 'review_text', 'review_revision']);
        });
    }
};
