<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expert_projects', function (Blueprint $table) {
            $table->date('received_at')->nullable();
            $table->date('deadline_at')->nullable();
            $table->date('issued_at')->nullable();
        });

        Schema::create('expert_deadline_history', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('expert_project_id')->constrained()->cascadeOnDelete();
            $table->date('old_deadline')->nullable();
            $table->date('new_deadline');
            $table->foreignId('basis_material_id')->nullable()
                ->constrained('expert_project_materials')->nullOnDelete();
            $table->timestamps();
            $table->index(['expert_project_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('expert_projects')->whereNotNull('received_at')
            ->orWhereNotNull('deadline_at')->orWhereNotNull('issued_at')->exists()
            || DB::table('expert_deadline_history')->exists()) {
            throw new RuntimeException('В карточках есть даты или история сроков. Удаление схемы остановлено.');
        }

        Schema::dropIfExists('expert_deadline_history');

        Schema::table('expert_projects', function (Blueprint $table) {
            $table->dropColumn(['received_at', 'deadline_at', 'issued_at']);
        });
    }
};
