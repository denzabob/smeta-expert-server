<?php

use App\Models\OperationPrice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * materials.operation_ids ("Связанные операции") was stored but never used in
 * calculations. Turn each binding into an automatic application rule for those
 * materials so that the binding actually applies.
 *
 * - One rule per (material owner, operation): applies_to = material_id, the first
 *   material in material_id, the full list in conditions_json.material_ids.
 * - Only plate materials owned by a user: rules match the position's main material.
 * - Skipped (logged): the user already has an automatic rule for the operation, or a
 *   system rule already applies the operation to all plates, the operation is not
 *   visible to the user, or the material is not a plate.
 * - Created rules carry conditions_json.migrated_from so down() removes only them.
 *   materials.operation_ids is left untouched.
 */
return new class extends Migration
{
    private const MARKER_KEY = 'migrated_from';
    private const MARKER_VALUE = 'material_operation_ids';

    public function up(): void
    {
        $skipped = [];
        $groups = [];

        DB::table('materials')
            ->whereNotNull('operation_ids')
            ->orderBy('id')
            ->select(['id', 'user_id', 'type', 'operation_ids'])
            ->chunk(500, function ($materials) use (&$groups, &$skipped) {
                foreach ($materials as $material) {
                    $operationIds = $this->decodeIds($material->operation_ids);
                    if ($operationIds === []) {
                        continue;
                    }

                    if ($material->user_id === null || $material->type !== 'plate') {
                        $skipped[] = ['material_id' => $material->id, 'reason' => 'not_user_plate_material'];
                        continue;
                    }

                    foreach ($operationIds as $operationId) {
                        $groups[$material->user_id . ':' . $operationId]['user_id'] = (int) $material->user_id;
                        $groups[$material->user_id . ':' . $operationId]['operation_id'] = $operationId;
                        $groups[$material->user_id . ':' . $operationId]['material_ids'][] = (int) $material->id;
                    }
                }
            });

        $created = 0;

        foreach ($groups as $group) {
            $userId = $group['user_id'];
            $operation = DB::table('operations')->where('id', $group['operation_id'])->first();

            if (!$operation || ($operation->user_id !== null && (int) $operation->user_id !== $userId)) {
                $skipped[] = [...$group, 'reason' => 'operation_not_available'];
                continue;
            }

            $hasUserRule = DB::table('operation_application_rules')
                ->where('operation_id', $operation->id)
                ->where('user_id', $userId)
                ->where('mode', 'automatic')
                ->exists();

            if ($hasUserRule) {
                $skipped[] = [...$group, 'reason' => 'user_rule_exists'];
                continue;
            }

            $hasSystemPlateRule = DB::table('operation_application_rules')
                ->where('operation_id', $operation->id)
                ->whereNull('user_id')
                ->where('mode', 'automatic')
                ->where('is_enabled', true)
                ->where('applies_to', 'material_type')
                ->where('material_type', 'plate')
                ->exists();

            if ($hasSystemPlateRule) {
                $skipped[] = [...$group, 'reason' => 'system_rule_covers_plates'];
                continue;
            }

            [$quantitySource, $pricingUnit] = $this->quantityFor($operation);
            $materialIds = array_values(array_unique($group['material_ids']));

            $conditions = [self::MARKER_KEY => self::MARKER_VALUE];
            if (count($materialIds) > 1) {
                $conditions['material_ids'] = $materialIds;
            }
            $thickness = array_filter([
                'min' => $operation->min_thickness !== null ? (float) $operation->min_thickness : null,
                'max' => $operation->max_thickness !== null ? (float) $operation->max_thickness : null,
            ], fn ($value) => $value !== null);
            if ($thickness !== []) {
                $conditions['thickness'] = $thickness;
            }

            DB::table('operation_application_rules')->insert([
                'operation_id' => $operation->id,
                'user_id' => $userId,
                'mode' => 'automatic',
                'applies_to' => 'material_id',
                'material_type' => 'plate',
                'material_id' => $materialIds[0],
                'quantity_source' => $quantitySource,
                'pricing_unit' => $pricingUnit,
                'tariff_binding_type' => 'operation_resolver',
                'tariff_operation_id' => $operation->id,
                'tariff_binding_json' => null,
                'conditions_json' => json_encode($conditions),
                'quantity_config_json' => null,
                'priority' => 1,
                'is_enabled' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $created++;
        }

        Log::info('migration.material_operation_ids_to_rules', [
            'created_rules' => $created,
            'skipped' => $skipped,
        ]);
    }

    public function down(): void
    {
        DB::table('operation_application_rules')
            ->whereNotNull('conditions_json')
            ->where('applies_to', 'material_id')
            ->orderBy('id')
            ->get(['id', 'conditions_json'])
            ->each(function ($row) {
                $conditions = json_decode((string) $row->conditions_json, true);

                if (is_array($conditions) && ($conditions[self::MARKER_KEY] ?? null) === self::MARKER_VALUE) {
                    DB::table('operation_application_rules')->where('id', $row->id)->delete();
                }
            });
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function quantityFor(object $operation): array
    {
        $unit = OperationPrice::normalizeUnit($operation->unit);

        return match ($operation->operation_kind) {
            'cutting' => ['position_area_m2', 'м²'],
            'edging' => ['edge_length', 'м.п.'],
            'drilling' => ['holes_count', 'шт.'],
            default => match ($unit) {
                'м²' => ['position_area_m2', 'м²'],
                'м.п.' => ['edge_length', 'м.п.'],
                default => ['position_quantity', $unit ?? 'шт.'],
            },
        };
    }

    /**
     * @return array<int>
     */
    private function decodeIds(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $decoded), fn (int $id) => $id > 0)));
    }
};
