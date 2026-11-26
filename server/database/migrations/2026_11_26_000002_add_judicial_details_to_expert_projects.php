<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'procedure_basis', 'case_number', 'court_name', 'judge', 'ruling_date',
        'expertise_kind', 'expertise_composition', 'expert_organization', 'appointed_experts',
        'ruling_material_public_id',
    ];

    public function up(): void
    {
        Schema::table('expert_projects', function (Blueprint $table) {
            $table->string('procedure_basis')->nullable();
            $table->string('case_number')->nullable();
            $table->string('court_name')->nullable();
            $table->string('judge')->nullable();
            $table->date('ruling_date')->nullable();
            $table->string('expertise_kind')->nullable();
            $table->string('expertise_composition')->nullable();
            $table->string('expert_organization')->nullable();
            $table->json('appointed_experts')->nullable();
            $table->foreignUuid('ruling_material_public_id')->nullable()
                ->constrained('expert_project_materials', 'public_id')->nullOnDelete();
        });
    }

    public function down(): void
    {
        $rows = DB::table('expert_projects');
        foreach (self::COLUMNS as $column) {
            $rows->orWhereNotNull($column);
        }
        if ($rows->exists()) {
            throw new RuntimeException('В карточках дел заполнены реквизиты. Удаление столбцов остановлено.');
        }

        Schema::table('expert_projects', function (Blueprint $table) {
            $table->dropForeign(['ruling_material_public_id']);
            $table->dropColumn(self::COLUMNS);
        });
    }
};
