<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expert_question_research_object', function (Blueprint $table) {
            $table->foreignId('expert_question_id')->constrained('expert_questions')->cascadeOnDelete();
            $table->foreignId('expert_research_object_id')->constrained('expert_research_objects')->cascadeOnDelete();
            $table->primary(['expert_question_id', 'expert_research_object_id'], 'expert_question_object_pk');
            $table->index('expert_research_object_id', 'expert_question_object_object_idx');
        });

        Schema::create('expert_question_finding', function (Blueprint $table) {
            $table->foreignId('expert_question_id')->constrained('expert_questions')->cascadeOnDelete();
            $table->foreignId('expert_finding_id')->constrained('expert_findings')->cascadeOnDelete();
            $table->primary(['expert_question_id', 'expert_finding_id'], 'expert_question_finding_pk');
            $table->index('expert_finding_id', 'expert_question_finding_finding_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('expert_question_research_object')->exists() || DB::table('expert_question_finding')->exists()) {
            throw new RuntimeException('Вопросы связаны с объектами или результатами. Удаление связей остановлено.');
        }

        Schema::dropIfExists('expert_question_finding');
        Schema::dropIfExists('expert_question_research_object');
    }
};
