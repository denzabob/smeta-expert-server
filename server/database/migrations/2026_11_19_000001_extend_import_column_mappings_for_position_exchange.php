<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEGACY_FIELDS = ['width', 'length', 'qty', 'name', 'ignore'];

    private const SUPPORTED_FIELDS = [
        'width',
        'length',
        'qty',
        'name',
        'ignore',
        'kind',
        'price_item_code',
        'height',
        'position_id',
        'edge_material_id',
        'edge_material_name',
        'edge_scheme',
    ];

    public function up(): void
    {
        if (!Schema::hasColumn('import_column_mappings', 'field')) {
            return;
        }

        DB::statement('ALTER TABLE `import_column_mappings` MODIFY `field` ENUM(' . $this->enumValues(self::SUPPORTED_FIELDS) . ') NULL');
    }

    public function down(): void
    {
        if (!Schema::hasColumn('import_column_mappings', 'field')) {
            return;
        }

        $hasUnsupportedMappings = DB::table('import_column_mappings')
            ->whereNotIn('field', self::LEGACY_FIELDS)
            ->exists();

        if ($hasUnsupportedMappings) {
            throw new \RuntimeException('Cannot roll back import mapping fields while non-legacy mappings exist.');
        }

        DB::statement('ALTER TABLE `import_column_mappings` MODIFY `field` ENUM(' . $this->enumValues(self::LEGACY_FIELDS) . ') NULL');
    }

    private function enumValues(array $values): string
    {
        return implode(',', array_map(
            static fn (string $value): string => DB::getPdo()->quote($value),
            $values,
        ));
    }
};
