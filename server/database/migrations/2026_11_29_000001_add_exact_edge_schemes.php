<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PREVIOUS_SCHEMES = ['none', 'O', '=', '||', 'L', 'П', 'long_one', 'short_one'];

    private const ADDITIONAL_SCHEMES = [
        'top',
        'left',
        'top_right',
        'bottom_left',
        'bottom_right',
        'right_bottom_left',
        'top_right_bottom',
        'top_bottom_left',
    ];

    private const COLUMNS = [
        ['project_positions', 'edge_scheme', "NOT NULL DEFAULT 'none'"],
        ['detail_types', 'edge_processing', 'NOT NULL'],
    ];

    public function up(): void
    {
        $this->changeEnum([...self::PREVIOUS_SCHEMES, ...self::ADDITIONAL_SCHEMES]);
    }

    public function down(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            if (DB::table($table)->whereIn($column, self::ADDITIONAL_SCHEMES)->exists()) {
                throw new \RuntimeException("Cannot remove edge schemes still in use in {$table}.{$column}.");
            }
        }

        $this->changeEnum(self::PREVIOUS_SCHEMES);
    }

    private function changeEnum(array $schemes): void
    {
        $values = implode(',', array_map(static fn (string $scheme) => DB::getPdo()->quote($scheme), $schemes));

        foreach (self::COLUMNS as [$table, $column, $definition]) {
            DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` ENUM({$values}) {$definition}");
        }
    }
};
