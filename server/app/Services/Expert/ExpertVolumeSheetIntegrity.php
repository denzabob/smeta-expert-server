<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Models\Expert\ExpertVolume;
use Illuminate\Support\Facades\DB;

final class ExpertVolumeSheetIntegrity
{
    public function inspect(ExpertVolume $volume): array
    {
        $rows = DB::table('expert_project_materials as m')
            ->join('expert_material_pages as p', 'p.expert_project_material_id', '=', 'm.id')
            ->leftJoin('expert_material_page_sheets as s', function ($join) use ($volume): void {
                $join->on('s.expert_material_page_id', '=', 'p.id')->where('s.expert_volume_id', '=', $volume->id);
            })
            ->where('m.expert_volume_id', $volume->id)
            ->where('m.expert_project_id', $volume->expert_project_id)
            ->orderBy('m.id')->orderBy('p.page_number')
            ->get(['m.public_id', 'm.original_name', 'p.page_number', 's.sheet_number', 's.side']);

        $assigned = [];
        $locations = [];
        $outside = [];
        $unassigned = 0;
        foreach ($rows as $row) {
            if ($row->side === null) {
                $unassigned++;
            }
            if ($row->sheet_number === null) {
                continue;
            }

            $number = (int) $row->sheet_number;
            $assigned[$number] = true;
            $location = [
                'material_id' => $row->public_id,
                'material_name' => $row->original_name,
                'page_number' => (int) $row->page_number,
            ];
            $key = $number.':'.$row->side;
            $locations[$key] ??= ['sheet_number' => $number, 'side' => $row->side, 'pages' => []];
            $locations[$key]['pages'][] = $location;

            if (($volume->sheet_from !== null && $number < $volume->sheet_from)
                || ($volume->sheet_to !== null && $number > $volume->sheet_to)) {
                $outside[] = ['sheet_number' => $number, 'side' => $row->side, 'page' => $location];
            }
        }

        $numbers = array_keys($assigned);
        sort($numbers, SORT_NUMERIC);
        $duplicates = array_values(array_filter($locations, static fn (array $item) => count($item['pages']) > 1));
        usort($duplicates, static fn (array $a, array $b) => [$a['sheet_number'], $a['side']] <=> [$b['sheet_number'], $b['side']]);

        return [
            'missing_ranges' => $this->gaps(
                $numbers,
                $volume->sheet_from ?? ($numbers[0] ?? null),
                $volume->sheet_to ?? ($numbers === [] ? null : $numbers[array_key_last($numbers)]),
            ),
            'duplicates' => $duplicates,
            'out_of_range' => $outside,
            'unassigned_pages' => $unassigned,
        ];
    }

    /** @param list<int> $numbers */
    private function gaps(array $numbers, ?int $from, ?int $to): array
    {
        if ($from === null || $to === null || $from > $to) {
            return [];
        }

        $ranges = [];
        $next = $from;
        foreach ($numbers as $number) {
            if ($number < $from) {
                continue;
            }
            if ($number > $to) {
                break;
            }
            if ($number > $next) {
                $ranges[] = ['from' => $next, 'to' => $number - 1];
            }
            $next = $number + 1;
        }
        if ($next <= $to) {
            $ranges[] = ['from' => $next, 'to' => $to];
        }

        return $ranges;
    }
}
