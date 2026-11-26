<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->ensurePivotTable(
            'expert_question_research_object',
            ['expert_question_id', 'expert_research_object_id'],
            ['expert_question_id', 'expert_research_object_id'],
            'eqro_pk',
            'eqro_object_idx',
            ['expert_research_object_id'],
            [
                ['name' => 'eqro_question_fk', 'column' => 'expert_question_id', 'table' => 'expert_questions'],
                ['name' => 'eqro_object_fk', 'column' => 'expert_research_object_id', 'table' => 'expert_research_objects'],
            ],
            function (Blueprint $table): void {
                $table->foreignId('expert_question_id');
                $table->foreignId('expert_research_object_id');
                $table->primary(['expert_question_id', 'expert_research_object_id'], 'eqro_pk');
                $table->index('expert_research_object_id', 'eqro_object_idx');
                $table->foreign('expert_question_id', 'eqro_question_fk')
                    ->references('id')->on('expert_questions')->cascadeOnDelete();
                $table->foreign('expert_research_object_id', 'eqro_object_fk')
                    ->references('id')->on('expert_research_objects')->cascadeOnDelete();
            },
        );

        $this->ensurePivotTable(
            'expert_question_finding',
            ['expert_question_id', 'expert_finding_id'],
            ['expert_question_id', 'expert_finding_id'],
            'eqf_pk',
            'eqf_finding_idx',
            ['expert_finding_id'],
            [
                ['name' => 'eqf_question_fk', 'column' => 'expert_question_id', 'table' => 'expert_questions'],
                ['name' => 'eqf_finding_fk', 'column' => 'expert_finding_id', 'table' => 'expert_findings'],
            ],
            function (Blueprint $table): void {
                $table->foreignId('expert_question_id');
                $table->foreignId('expert_finding_id');
                $table->primary(['expert_question_id', 'expert_finding_id'], 'eqf_pk');
                $table->index('expert_finding_id', 'eqf_finding_idx');
                $table->foreign('expert_question_id', 'eqf_question_fk')
                    ->references('id')->on('expert_questions')->cascadeOnDelete();
                $table->foreign('expert_finding_id', 'eqf_finding_fk')
                    ->references('id')->on('expert_findings')->cascadeOnDelete();
            },
        );
    }

    /**
     * Create a missing pivot table or finish the indexes and foreign keys when a
     * previous MariaDB DDL statement left its columns or earlier constraints in place.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $primaryColumns
     * @param  list<string>  $indexColumns
     * @param  list<array{name: string, column: string, table: string}>  $foreignKeys
     */
    private function ensurePivotTable(
        string $tableName,
        array $columns,
        array $primaryColumns,
        string $primaryName,
        string $indexName,
        array $indexColumns,
        array $foreignKeys,
        Closure $create,
    ): void {
        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, $create);
        }

        $missingColumns = array_values(array_filter($columns, fn (string $column): bool => ! Schema::hasColumn($tableName, $column)));
        if ($missingColumns !== []) {
            throw new RuntimeException(sprintf(
                'Таблица %s существует с неполной схемой (нет столбцов: %s). Автоматическое изменение остановлено.',
                $tableName,
                implode(', ', $missingColumns),
            ));
        }

        $columnDefinitions = collect(DB::select(
            'SELECT COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable '
                .'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [DB::connection()->getDatabaseName(), $tableName],
        ))->keyBy('column_name');
        foreach ($columns as $column) {
            $definition = $columnDefinitions->get($column);
            if ($definition === null
                || ! preg_match('/^bigint(?:\(\d+\))?\s+unsigned$/i', $definition->column_type)
                || $definition->is_nullable !== 'NO') {
                throw new RuntimeException("Столбец {$tableName}.{$column} имеет несовместимый тип или допускает NULL; автоматическое изменение остановлено.");
            }
        }

        $this->ensurePrimaryIndex($tableName, $primaryColumns, $primaryName);
        $this->ensureSecondaryIndex($tableName, $indexName, $indexColumns);
        foreach ($foreignKeys as $foreignKey) {
            $this->ensureForeignKey($tableName, $foreignKey['name'], $foreignKey['column'], $foreignKey['table']);
        }
    }

    /** @param list<string> $columns */
    private function ensurePrimaryIndex(string $tableName, array $columns, string $indexName): void
    {
        $primary = collect(Schema::getIndexes($tableName))->first(fn (array $index): bool => $index['primary']);
        if ($primary !== null) {
            if ($primary['columns'] !== $columns) {
                throw new RuntimeException("Таблица {$tableName} имеет другой первичный ключ; автоматическое изменение остановлено.");
            }

            return;
        }

        $hasNull = DB::table($tableName)->where(function ($query) use ($columns): void {
            foreach ($columns as $column) {
                $query->orWhereNull($column);
            }
        })->exists();
        $hasDuplicates = DB::table($tableName)
            ->select($columns)
            ->groupBy($columns)
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        if ($hasNull || $hasDuplicates) {
            throw new RuntimeException("Таблица {$tableName} содержит строки, несовместимые с составным первичным ключом.");
        }

        Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName): void {
            $table->primary($columns, $indexName);
        });
    }

    /** @param list<string> $columns */
    private function ensureSecondaryIndex(string $tableName, string $indexName, array $columns): void
    {
        foreach (Schema::getIndexes($tableName) as $index) {
            if ($index['name'] === $indexName) {
                if ($index['columns'] !== $columns || $index['unique'] || $index['primary']) {
                    throw new RuntimeException("Индекс {$indexName} таблицы {$tableName} имеет несовместимые параметры.");
                }

                return;
            }

            if ($index['columns'] === $columns && ! $index['unique'] && ! $index['primary']) {
                return;
            }

            if ($index['columns'] === $columns && $index['unique']) {
                throw new RuntimeException("Для {$tableName} существует несовместимый уникальный индекс по столбцам ".implode(', ', $columns).'.');
            }
        }

        Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName): void {
            $table->index($columns, $indexName);
        });
    }

    private function ensureForeignKey(string $tableName, string $name, string $column, string $referencedTable): void
    {
        foreach (Schema::getForeignKeys($tableName) as $foreignKey) {
            if ($foreignKey['columns'] !== [$column]) {
                continue;
            }

            if ($foreignKey['foreign_table'] === $referencedTable
                && $foreignKey['foreign_columns'] === ['id']
                && $foreignKey['on_delete'] === 'cascade') {
                return;
            }

            throw new RuntimeException("Внешний ключ по {$tableName}.{$column} ссылается на другую схему.");
        }

        if (! Schema::hasTable($referencedTable)) {
            throw new RuntimeException("Целевая таблица {$referencedTable} для {$tableName}.{$column} отсутствует.");
        }

        $hasOrphans = DB::table($tableName.' as relation_source')
            ->leftJoin($referencedTable.' as relation_target', 'relation_source.'.$column, '=', 'relation_target.id')
            ->whereNull('relation_target.id')
            ->exists();
        if ($hasOrphans) {
            throw new RuntimeException("Таблица {$tableName} содержит ссылки без соответствующих записей в {$referencedTable}; FK не добавлен.");
        }

        Schema::table($tableName, function (Blueprint $table) use ($name, $column, $referencedTable): void {
            $table->foreign($column, $name)
                ->references('id')->on($referencedTable)->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $tables = ['expert_question_research_object', 'expert_question_finding'];
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Связи вопросов содержат данные. Удаление таблиц остановлено.');
            }
        }

        foreach (array_reverse($tables) as $table) {
            if (Schema::hasTable($table)) {
                Schema::dropIfExists($table);
            }
        }
    }
};
