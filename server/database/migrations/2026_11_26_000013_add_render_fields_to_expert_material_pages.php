<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expert_material_pages', function (Blueprint $table) {
            $table->string('render_status', 32)->default('pending');
            $table->char('render_source_sha256', 64)->nullable();
            $table->string('render_version', 32)->nullable();
            $table->string('render_image_path', 255)->nullable();
            $table->string('render_thumbnail_path', 255)->nullable();
            $table->string('render_error_code', 64)->nullable();
            $table->timestamp('rendered_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('expert_material_pages')) {
            return;
        }

        Schema::table('expert_material_pages', function (Blueprint $table) {
            $table->dropColumn([
                'render_status',
                'render_source_sha256',
                'render_version',
                'render_image_path',
                'render_thumbnail_path',
                'render_error_code',
                'rendered_at',
            ]);
        });
    }
};
