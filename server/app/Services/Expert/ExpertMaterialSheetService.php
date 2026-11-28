<?php

declare(strict_types=1);

namespace App\Services\Expert;

use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ExpertMaterialSheetService
{
    public const MAX_SHEET_NUMBER = 4294967295;

    public function __construct(
        private readonly ExpertVolumeSheetIntegrity $integrity,
        private readonly ExpertMaterialSheetRecognition $recognition,
    ) {}

    public function read(ExpertProjectMaterial $material, bool $withIntegrity = true): array
    {
        $volume = $material->volume()->where('expert_project_id', $material->expert_project_id)->first();
        if ($volume === null) {
            return ['volume' => null, 'revision' => null, 'pages' => []];
        }

        $rows = DB::table('expert_material_pages as p')
            ->leftJoin('expert_material_page_sheets as s', function ($join) use ($volume): void {
                $join->on('p.id', '=', 's.expert_material_page_id')->where('s.expert_volume_id', '=', $volume->id);
            })
            ->where('p.expert_project_material_id', $material->id)
            ->orderBy('p.page_number')
            ->get(['p.page_number', 'p.render_status', 'p.render_thumbnail_path', 's.sheet_number', 's.side', 's.source']);

        return [
            'volume' => [
                'id' => $volume->public_id,
                'number' => $volume->number,
                'title' => $volume->title,
                'sheet_from' => $volume->sheet_from,
                'sheet_to' => $volume->sheet_to,
            ],
            'revision' => hash('sha256', json_encode([
                $volume->public_id,
                $rows->map(static fn ($row) => [$row->page_number, $row->sheet_number, $row->side, $row->source])->all(),
            ], JSON_THROW_ON_ERROR)),
            'pages' => $rows->map(static fn ($row) => [
                'page_number' => (int) $row->page_number,
                'sheet_number' => $row->sheet_number === null ? null : (int) $row->sheet_number,
                'side' => $row->side,
                'source' => $row->source,
                'thumbnail_available' => $row->render_status === 'rendered' && (bool) $row->render_thumbnail_path,
            ])->all(),
            ...($withIntegrity ? ['integrity' => $this->integrity->inspect($volume)] : []),
        ];
    }

    public function write(ExpertProjectMaterial $material, array $input): array
    {
        return DB::transaction(function () use ($material, $input): array {
            $locked = ExpertProjectMaterial::query()->lockForUpdate()->findOrFail($material->getKey());
            $current = $this->read($locked, withIntegrity: false);
            if ($current['volume'] === null || $current['volume']['id'] !== $input['volume_id']
                || $current['revision'] !== $input['revision']) {
                throw new ConflictHttpException('Том или нумерация изменились. Обновите список листов и повторите действие.');
            }

            if ($input['action'] === 'fill_range') {
                $this->fillRange($locked, $input, $current['pages']);
            } elseif ($input['action'] === 'accept_recognized') {
                $this->acceptRecognized($locked, $input);
            } else {
                $this->setPage($locked, $input);
            }

            return $this->read($locked);
        }, 3);
    }

    private function acceptRecognized(ExpertProjectMaterial $material, array $input): void
    {
        $pageNumber = (int) $input['page_number'];
        $recognition = $this->recognition->status($material);
        $proposal = $recognition['proposals'][$pageNumber] ?? null;
        if ($proposal === null || $recognition['id'] !== $input['recognition_id']) {
            throw ValidationException::withMessages(['page_number' => 'Предложение устарело. Запустите распознавание снова.']);
        }

        $page = $material->pages()->where('page_number', $pageNumber)->first(['id', 'source_sha256']);
        if ($page === null || $page->source_sha256 !== $proposal['source_sha256']) {
            throw new ConflictHttpException('Страница изменилась. Запустите распознавание снова.');
        }

        $occupied = DB::table('expert_material_page_sheets')
            ->where('expert_material_page_id', $page->id)->where('expert_volume_id', $material->expert_volume_id)->exists();
        if ($occupied) {
            throw new ConflictHttpException('У страницы уже есть отметка. Снимите её, если хотите принять предложение.');
        }

        $this->save([$this->row($material, (int) $page->id, $proposal['side'], $proposal['sheet_number'], 'recognized')]);
    }

    private function setPage(ExpertProjectMaterial $material, array $input): void
    {
        $pageId = $material->pages()->where('page_number', (int) $input['page_number'])->value('id');
        if ($pageId === null) {
            throw ValidationException::withMessages(['page_number' => 'Эта страница PDF ещё недоступна.']);
        }

        if ($input['action'] === 'clear') {
            DB::table('expert_material_page_sheets')
                ->where('expert_material_page_id', $pageId)->where('expert_volume_id', $material->expert_volume_id)->delete();

            return;
        }

        $number = $input['side'] === 'unnumbered' ? null : (int) $input['sheet_number'];
        $this->save([$this->row($material, (int) $pageId, $input['side'], $number, 'manual')]);
    }

    private function fillRange(ExpertProjectMaterial $material, array $input, array $currentPages): void
    {
        $from = (int) $input['from_page'];
        $to = (int) $input['to_page'];
        $start = (int) $input['start_sheet'];
        if ($to < $from || $start + $to - $from > self::MAX_SHEET_NUMBER) {
            throw ValidationException::withMessages(['to_page' => 'Проверьте порядок страниц и конечный номер листа.']);
        }

        $pages = $material->pages()->whereBetween('page_number', [$from, $to])->get(['id', 'page_number']);
        if ($pages->count() !== $to - $from + 1) {
            throw ValidationException::withMessages(['to_page' => 'Часть страниц этого диапазона ещё недоступна.']);
        }

        if (empty($input['overwrite'])) {
            foreach ($currentPages as $page) {
                if ($page['page_number'] >= $from && $page['page_number'] <= $to && $page['side'] !== null) {
                    throw ValidationException::withMessages(['overwrite' => 'В диапазоне есть отметки. Подтвердите их замену.']);
                }
            }
        }

        foreach ($pages->chunk(200) as $chunk) {
            $this->save($chunk->map(fn ($page) => $this->row(
                $material, (int) $page->id, 'front', $start + $page->page_number - $from, 'range',
            ))->all());
        }
    }

    private function row(ExpertProjectMaterial $material, int $pageId, string $side, ?int $number, string $source): array
    {
        $now = now();

        return [
            'expert_material_page_id' => $pageId,
            'expert_volume_id' => $material->expert_volume_id,
            'side' => $side,
            'sheet_number' => $number,
            'source' => $source,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function save(array $rows): void
    {
        DB::table('expert_material_page_sheets')->upsert(
            $rows, ['expert_material_page_id', 'expert_volume_id'], ['side', 'sheet_number', 'source', 'updated_at'],
        );
    }
}
