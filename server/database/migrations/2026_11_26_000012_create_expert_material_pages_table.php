<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expert_material_pages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('expert_project_material_id');
            $table->unsignedInteger('page_number');
            $table->string('status', 32)->default('pending');
            $table->longText('text_content')->nullable();
            $table->unsignedInteger('text_char_count')->default(0);
            $table->char('source_sha256', 64)->nullable();
            $table->string('extractor', 64)->nullable();
            $table->string('extractor_version', 32)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->foreign('expert_project_material_id', 'exp_mat_pages_material_fk')
                ->references('id')
                ->on('expert_project_materials')
                ->cascadeOnDelete();
            $table->unique(
                ['expert_project_material_id', 'page_number'],
                'exp_mat_pages_material_page_uq',
            );
            $table->index(
                ['expert_project_material_id', 'status'],
                'exp_mat_pages_material_status_idx',
            );
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('expert_material_pages')) {
            return;
        }

        if (DB::table('expert_material_pages')->exists()) {
            throw new RuntimeException('Удаление постраничного индекса остановлено: исходные PDF сохранены, индекс можно пересоздать.');
        }

        Schema::dropIfExists('expert_material_pages');
    }
};
