<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expert_research_objects', function (Blueprint $table) {
            $table->string('address', 500)->nullable();
            $table->json('cadastral_numbers')->nullable();
            $table->text('characteristics')->nullable();
            $table->foreignId('expert_project_material_id')->nullable()
                ->constrained('expert_project_materials')->nullOnDelete();
            $table->string('plan_reference', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('expert_research_objects', function (Blueprint $table) {
            $table->dropForeign(['expert_project_material_id']);
            $table->dropColumn([
                'address',
                'cadastral_numbers',
                'characteristics',
                'expert_project_material_id',
                'plan_reference',
            ]);
        });
    }
};
