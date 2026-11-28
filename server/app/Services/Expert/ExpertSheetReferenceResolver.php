<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Models\Expert\ExpertProject;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ExpertSheetReferenceResolver
{
    public const MAX_RANGE = 1000;

    public function resolveText(ExpertProject $project, string $reference): array
    {
        $pattern = '/^\s*т(?:ом)?\s*\.?\s*(\d{1,10})\s*,?\s*л\s*\.?\s*д\s*\.?\s*(\d{1,10})\s*(об\.?|оборот)?(?:\s*[-–—]\s*(\d{1,10})\s*(об\.?|оборот)?)?\s*$/iu';
        if (preg_match($pattern, $reference, $matches, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw ValidationException::withMessages(['reference' => 'Укажите том и лист, например «т. 4, л.д. 120 об.».']);
        }
        [, $volume, $from, $fromSide, $to, $toSide] = $matches;
        $volume = (int) $volume;
        $from = (int) $from;
        $to = $to === null ? $from : (int) $to;
        $startBack = $fromSide !== null;
        $endBack = $matches[4] === null ? $startBack : $toSide !== null;
        if (min($volume, $from, $to) < 1 || max($volume, $from, $to) > ExpertMaterialSheetService::MAX_SHEET_NUMBER
            || $from > $to || ($from === $to && $startBack && ! $endBack) || $to - $from >= self::MAX_RANGE) {
            throw ValidationException::withMessages(['reference' => 'Проверьте номера тома, листов и порядок границ диапазона.']);
        }

        $targetVolume = $project->volumes()->where('number', $volume)->first();
        if ($targetVolume === null) {
            throw new NotFoundHttpException('В этом деле нет указанного тома.');
        }

        $rows = DB::table('expert_material_page_sheets as s')
            ->join('expert_material_pages as p', 'p.id', '=', 's.expert_material_page_id')
            ->join('expert_project_materials as m', 'm.id', '=', 'p.expert_project_material_id')
            ->where('m.expert_project_id', $project->id)->where('m.expert_volume_id', $targetVolume->id)
            ->where('s.expert_volume_id', $targetVolume->id)->where('m.extension', 'pdf')
            ->whereBetween('s.sheet_number', [$from, $to])
            ->whereIn('s.side', ['front', 'back'])
            ->orderBy('s.sheet_number')->orderByRaw('CASE WHEN s.side = ? THEN 0 ELSE 1 END', ['front'])
            ->get(['m.public_id as material_id', 'm.original_name as material_name', 'p.page_number', 'p.render_status', 's.sheet_number', 's.side']);

        $startKey = $from * 2 + (int) $startBack;
        $endKey = $to * 2 + (int) $endBack;
        $positions = [];
        $pages = [];
        $covered = [];
        foreach ($rows as $row) {
            $number = (int) $row->sheet_number;
            $key = $number * 2 + (int) ($row->side === 'back');
            if ($key < $startKey || $key > $endKey) {
                continue;
            }
            if (isset($positions[$key])) {
                throw new ConflictHttpException('По ссылке найдено несколько страниц. Проверьте повтор номера в томе.');
            }
            $positions[$key] = true;
            $covered[$number] = true;
            $pages[] = $this->page($row, $volume);
        }
        if (! isset($positions[$startKey], $positions[$endKey]) || count($covered) !== $to - $from + 1) {
            throw new NotFoundHttpException('В нумерации тома найдены не все листы по этой ссылке.');
        }

        return [
            'label' => $this->formatRange($volume, $from, $startBack, $to, $endBack),
            'numbering_changed' => false,
            'pages' => $pages,
        ];
    }

    public function resolvePhysical(ExpertProject $project, string $materialId, int $first, int $last, ?string $citation): array
    {
        if ($last < $first || $last - $first >= self::MAX_RANGE) {
            throw ValidationException::withMessages(['last_page' => 'Проверьте диапазон страниц PDF.']);
        }
        $material = $project->materials()->where('public_id', $materialId)->where('extension', 'pdf')->firstOrFail();
        $volume = $material->volume()->where('expert_project_id', $project->id)->first();
        $rows = DB::table('expert_material_pages as p')
            ->leftJoin('expert_material_page_sheets as s', function ($join) use ($volume): void {
                $join->on('s.expert_material_page_id', '=', 'p.id')
                    ->whereNotNull('s.expert_volume_id')->where('s.expert_volume_id', $volume?->id);
            })
            ->where('p.expert_project_material_id', $material->id)
            ->whereBetween('p.page_number', [$first, $last])->orderBy('p.page_number')
            ->get(['p.page_number', 'p.render_status', 's.sheet_number', 's.side']);
        if ($rows->count() !== $last - $first + 1) {
            throw new NotFoundHttpException('Одна или несколько страниц PDF недоступны.');
        }

        $pages = $rows->map(function ($row) use ($material, $volume): array {
            $row->material_id = $material->public_id;
            $row->material_name = $material->original_name;

            return $this->page($row, $volume?->number);
        })->all();
        $label = 'стр. '.$first.($first === $last ? '' : '–'.$last).' PDF';
        if ($first === $last) {
            $label = $pages[0]['label'];
        } elseif ($volume !== null && $this->isContinuous($pages)) {
            $start = $pages[0];
            $end = $pages[array_key_last($pages)];
            $label = $this->formatRange($volume->number, $start['sheet_number'], $start['side'] === 'back', $end['sheet_number'], $end['side'] === 'back');
        }

        return [
            'label' => $label,
            'numbering_changed' => $citation !== null && $citation !== $label,
            'pages' => $pages,
        ];
    }

    private function page(object $row, ?int $volume): array
    {
        $number = $row->sheet_number === null ? null : (int) $row->sheet_number;
        $pageNumber = (int) $row->page_number;
        $label = 'стр. '.$pageNumber.' PDF';
        if ($volume !== null && $number !== null) {
            $label = $this->formatRange($volume, $number, $row->side === 'back', $number, $row->side === 'back');
        } elseif ($volume !== null && $row->side === 'unnumbered') {
            $label = 'т. '.$volume.', лист без номера';
        }

        return [
            'material_id' => $row->material_id,
            'material_name' => $row->material_name,
            'page_number' => $pageNumber,
            'sheet_number' => $number,
            'side' => $row->side,
            'label' => $label,
            'rendered' => $row->render_status === 'rendered',
        ];
    }

    private function isContinuous(array $pages): bool
    {
        $previous = null;
        foreach ($pages as $page) {
            if ($page['sheet_number'] === null) {
                return false;
            }
            if ($previous !== null) {
                $number = $page['sheet_number'];
                $last = $previous['sheet_number'];
                $reverse = $number === $last && $previous['side'] === 'front' && $page['side'] === 'back';
                if (! $reverse && ($number !== $last + 1 || $page['side'] !== 'front')) {
                    return false;
                }
            }
            $previous = $page;
        }

        return true;
    }

    private function formatRange(int $volume, int $from, bool $startBack, int $to, bool $endBack): string
    {
        $label = 'т. '.$volume.', л.д. '.$from.($startBack ? ' об.' : '');

        return $from === $to && $startBack === $endBack ? $label : $label.'–'.$to.($endBack ? ' об.' : '');
    }
}
