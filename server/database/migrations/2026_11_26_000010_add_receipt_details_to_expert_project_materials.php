<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['source', 'received_at', 'received_via', 'cover_material_public_id'];

    public function up(): void
    {
        Schema::table('expert_project_materials', function (Blueprint $table) {
            $table->string('source', 32)->nullable();
            $table->date('received_at')->nullable();
            $table->string('received_via', 32)->nullable();
            $table->foreignUuid('cover_material_public_id')->nullable()
                ->constrained('expert_project_materials', 'public_id')->nullOnDelete();
            $table->index(['expert_project_id', 'received_at'], 'expert_materials_project_received_idx');
        });
    }

    public function down(): void
    {
        $rows = DB::table('expert_project_materials');
        foreach (self::COLUMNS as $column) {
            $rows->orWhereNotNull($column);
        }

        if ($rows->exists()) {
            throw new RuntimeException('Для материалов заполнены сведения о поступлении. Удаление схемы остановлено.');
        }

        Schema::table('expert_project_materials', function (Blueprint $table) {
            $table->dropForeign(['cover_material_public_id']);
            $table->dropIndex('expert_materials_project_received_idx');
            $table->dropColumn(self::COLUMNS);
        });
    }
};
