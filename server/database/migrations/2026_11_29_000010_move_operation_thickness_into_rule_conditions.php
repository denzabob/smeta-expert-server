<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * operations.min_thickness / max_thickness were stored but never used in calculations;
 * only operation_application_rules.conditions_json.thickness is applied.
 *
 * Copy the operation range into each rule of that operation that has no thickness
 * condition yet. Copied conditions are marked with "thickness_origin" = "operation"
 * so down() removes exactly what this migration added. operations columns are kept.
 */
return new class extends Migration
{
    private const MARKER_KEY = 'thickness_origin';
    private const MARKER_VALUE = 'operation';

    public function up(): void
    {
        $rows = DB::table('operation_application_rules as rules')
            ->join('operations', 'operations.id', '=', 'rules.operation_id')
            ->where(function ($query) {
                $query->whereNotNull('operations.min_thickness')
                    ->orWhereNotNull('operations.max_thickness');
            })
            ->select([
                'rules.id',
                'rules.conditions_json',
                'operations.min_thickness',
                'operations.max_thickness',
            ])
            ->orderBy('rules.id')
            ->get();

        foreach ($rows as $row) {
            $conditions = $this->decode($row->conditions_json);

            if (isset($conditions['thickness']) && is_array($conditions['thickness']) && $conditions['thickness'] !== []) {
                continue;
            }

            $thickness = array_filter([
                'min' => $row->min_thickness !== null ? (float) $row->min_thickness : null,
                'max' => $row->max_thickness !== null ? (float) $row->max_thickness : null,
            ], fn ($value) => $value !== null);

            if ($thickness === []) {
                continue;
            }

            $conditions['thickness'] = $thickness;
            $conditions[self::MARKER_KEY] = self::MARKER_VALUE;

            DB::table('operation_application_rules')
                ->where('id', $row->id)
                ->update(['conditions_json' => json_encode($conditions)]);
        }
    }

    public function down(): void
    {
        DB::table('operation_application_rules')
            ->whereNotNull('conditions_json')
            ->orderBy('id')
            ->get(['id', 'conditions_json'])
            ->each(function ($row) {
                $conditions = $this->decode($row->conditions_json);

                if (($conditions[self::MARKER_KEY] ?? null) !== self::MARKER_VALUE) {
                    return;
                }

                unset($conditions['thickness'], $conditions[self::MARKER_KEY]);

                DB::table('operation_application_rules')
                    ->where('id', $row->id)
                    ->update(['conditions_json' => $conditions === [] ? null : json_encode($conditions)]);
            });
    }

    private function decode(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
};
