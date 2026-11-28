<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expert_volume_inventory_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique('exp_inventory_public_uq');
            $table->unsignedBigInteger('expert_volume_id');
            $table->unsignedBigInteger('expert_project_material_id')->nullable();
            $table->string('source_name');
            $table->unsignedInteger('first_page');
            $table->unsignedInteger('last_page');
            $table->string('title');
            $table->string('document_type', 100);
            $table->date('document_date')->nullable();
            $table->string('document_number', 100)->nullable();
            $table->string('author')->nullable();
            $table->timestamps();

            $table->index(['expert_volume_id', 'expert_project_material_id', 'first_page'], 'exp_inventory_volume_range_idx');
            $table->foreign('expert_volume_id', 'exp_inventory_volume_fk')
                ->references('id')->on('expert_volumes')->cascadeOnDelete();
            $table->foreign('expert_project_material_id', 'exp_inventory_material_fk')
                ->references('id')->on('expert_project_materials')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('expert_volume_inventory_entries')->exists()) {
            throw new RuntimeException('В томах есть записи описи. Удаление таблицы остановлено.');
        }

        Schema::dropIfExists('expert_volume_inventory_entries');
    }
};
