<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expert_volumes', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('expert_project_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('title', 255);
            $table->unsignedInteger('sheet_from')->nullable();
            $table->unsignedInteger('sheet_to')->nullable();
            $table->timestamps();
            $table->unique(['expert_project_id', 'number']);
        });

        Schema::table('expert_project_materials', function (Blueprint $table) {
            $table->foreignId('expert_volume_id')->nullable()->constrained('expert_volumes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('expert_volumes')->exists()
            || DB::table('expert_project_materials')->whereNotNull('expert_volume_id')->exists()) {
            throw new RuntimeException('Тома или их связи с материалами сохранены. Удаление схемы остановлено.');
        }

        Schema::table('expert_project_materials', function (Blueprint $table) {
            $table->dropForeign(['expert_volume_id']);
            $table->dropColumn('expert_volume_id');
        });

        Schema::dropIfExists('expert_volumes');
    }
};
