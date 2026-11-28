<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expert_material_page_sheets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('expert_material_page_id');
            $table->unsignedBigInteger('expert_volume_id')->nullable();
            $table->unsignedInteger('sheet_number')->nullable();
            $table->string('side', 16);
            $table->string('source', 16);
            $table->timestamps();

            $table->unique(['expert_material_page_id', 'expert_volume_id'], 'exp_page_sheet_page_volume_uniq');
            $table->index(['expert_volume_id', 'sheet_number'], 'exp_page_sheet_volume_number_idx');
            $table->foreign('expert_material_page_id', 'exp_page_sheet_page_fk')
                ->references('id')->on('expert_material_pages')->cascadeOnDelete();
            $table->foreign('expert_volume_id', 'exp_page_sheet_volume_fk')
                ->references('id')->on('expert_volumes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('expert_material_page_sheets')->exists()) {
            throw new RuntimeException('Сохранена нумерация листов дела. Откат остановлен.');
        }

        Schema::dropIfExists('expert_material_page_sheets');
    }
};
