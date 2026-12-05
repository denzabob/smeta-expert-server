<?php

use App\Models\Operation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $operations = [
            [
                'name' => 'Демонтаж мебели',
                'unit' => 'шт.',
                'description' => 'Добавьте, если для ремонта нужно снять мебель или её элементы. Укажите число демонтируемых единиц. Учитывайте работу один раз, здесь или в разделе нормо-часов.',
            ],
            [
                'name' => 'Монтаж мебели',
                'unit' => 'шт.',
                'description' => 'Добавьте, если после ремонта нужно установить мебель или её элементы. Укажите число устанавливаемых единиц. Учитывайте работу один раз, здесь или в разделе нормо-часов.',
            ],
            [
                'name' => 'Доставка материалов и деталей',
                'unit' => 'рейс',
                'description' => 'Укажите число рейсов, необходимых для ремонта. Добавляйте только доставку, которая оплачивается отдельно от цены материалов и накладных расходов.',
            ],
            [
                'name' => 'Выезд специалиста',
                'unit' => 'выезд',
                'description' => 'Укажите число необходимых посещений объекта, оплачиваемых отдельно от монтажа, демонтажа и других работ.',
            ],
            [
                'name' => 'Утилизация демонтированных деталей',
                'unit' => 'партия',
                'description' => 'Укажите число отдельно оплачиваемых партий демонтированных деталей, передаваемых на утилизацию. Учитывайте затраты один раз, здесь или в накладных расходах.',
            ],
        ];

        DB::transaction(function () use ($operations): void {
            $now = now();
            foreach ($operations as $operation) {
                $identity = [
                    'user_id' => null,
                    'origin' => 'system',
                    'name' => $operation['name'],
                ];

                if (DB::table('operations')->where($identity)->exists()) {
                    continue;
                }

                DB::table('operations')->insert($operation + $identity + [
                    'search_name' => Operation::normalizeSearchName($operation['name']),
                    'category' => 'Устранение недостатков',
                    'operation_kind' => Operation::KIND_OTHER,
                    'visibility' => Operation::VISIBILITY_CURATED,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        // Keep catalogue IDs so rolling back cannot delete project rows or price evidence.
    }
};
