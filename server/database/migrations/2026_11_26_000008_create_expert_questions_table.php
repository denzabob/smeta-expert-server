<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expert_questions', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('expert_project_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->text('text_verbatim');
            $table->text('text_working')->nullable();
            $table->foreignUuid('source_material_public_id')->nullable()
                ->constrained('expert_project_materials', 'public_id')->nullOnDelete();
            $table->unsignedInteger('source_page_number')->nullable();
            $table->string('origin', 32)->nullable();
            $table->string('status', 32)->default('not_started');
            $table->text('impossible_reason')->nullable();
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['expert_project_id', 'number']);
            $table->index(['expert_project_id', 'status']);
        });

        DB::table('expert_projects')->select(['id', 'research_questions'])
            ->whereNotNull('research_questions')->orderBy('id')->chunkById(100, function ($projects): void {
                foreach ($projects as $project) {
                    $questions = is_string($project->research_questions)
                        ? json_decode($project->research_questions, true)
                        : $project->research_questions;
                    if (! is_array($questions)) {
                        continue;
                    }

                    usort($questions, static fn ($left, $right): int =>
                        (int) (is_array($left) ? ($left['order'] ?? 0) : 0)
                        <=> (int) (is_array($right) ? ($right['order'] ?? 0) : 0));
                    $number = 0;
                    foreach ($questions as $question) {
                        $text = is_array($question) ? ($question['text'] ?? '') : $question;
                        if (! is_string($text) || trim($text) === '') {
                            continue;
                        }

                        DB::table('expert_questions')->insert([
                            'public_id' => (string) Str::uuid(),
                            'expert_project_id' => $project->id,
                            'number' => ++$number,
                            'text_verbatim' => trim($text),
                            'status' => 'not_started',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (DB::table('expert_questions')->exists()) {
            throw new RuntimeException('В делах сохранены вопросы. Удаление таблицы остановлено.');
        }

        Schema::dropIfExists('expert_questions');
    }
};
