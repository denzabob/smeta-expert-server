<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectPosition;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectPositionsExcelExportService
{
    private const MAX_XLS_ROWS = 65_536;

    public function download(Project $project): StreamedResponse
    {
        $positionsQuery = ProjectPosition::query()
            ->where('project_id', $project->id)
            ->with(['edgeMaterial:id,name'])
            ->orderBy('id');
        $positionCount = (clone $positionsQuery)->count();

        abort_if($positionCount + 1 > self::MAX_XLS_ROWS, 422, 'Формат XLS поддерживает не более 65 535 деталей за один экспорт.');

        return response()->streamDownload(function () use ($positionsQuery, $positionCount): void {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Детали');

            $headers = [
                'ID позиции',
                'Тип',
                'Название',
                'Ширина, мм',
                'Длина, мм',
                'Количество',
                'Материал кромки ID',
                'Материал кромки',
                'Схема кромления',
            ];

            foreach ($headers as $index => $header) {
                $coordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1) . '1';
                $sheet->setCellValueExplicit($coordinate, $header, DataType::TYPE_STRING);
            }

            $sheet->getStyle('A1:I1')->getFont()->setBold(true);
            $sheet->freezePane('A2');

            $widths = [12, 14, 32, 15, 15, 14, 20, 32, 24];
            foreach ($widths as $index => $width) {
                $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
            }

            $positionRow = 2;
            $positionsQuery->chunkById(1000, function ($positions) use ($sheet, &$positionRow): void {
                foreach ($positions as $position) {
                    $values = [
                        $position->id,
                        $position->kind === ProjectPosition::KIND_FACADE ? 'Фасад' : 'Панель',
                        $position->custom_name,
                        $position->width,
                        $position->length,
                        $position->quantity,
                        $position->edge_material_id,
                        $position->edgeMaterial?->name,
                        $position->kind === ProjectPosition::KIND_FACADE ? 'none' : ($position->edge_scheme ?: 'none'),
                    ];

                    foreach ($values as $column => $value) {
                        $coordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column + 1) . $positionRow;
                        if (in_array($column, [0, 3, 4, 5, 6], true)) {
                            if ($value === null || $value === '') {
                                $sheet->setCellValue($coordinate, null);
                            } elseif (is_numeric($value)) {
                                $sheet->setCellValue(
                                    $coordinate,
                                    in_array($column, [0, 5, 6], true) ? (int) $value : (float) $value
                                );
                            } else {
                                $sheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
                            }
                        } else {
                            $sheet->setCellValueExplicit($coordinate, (string) ($value ?? ''), DataType::TYPE_STRING);
                        }
                    }

                    $positionRow++;
                }
            });

            $sheet->setAutoFilter('A1:I' . max(1, $positionCount + 1));

            $schemeSheet = $spreadsheet->createSheet();
            $schemeSheet->setTitle('Коды кромления');
            $schemeRows = [
                ['Код', 'Описание'],
                ['none', 'Без кромки'],
                ['O', 'Вкруг'],
                ['=', 'Две длинные стороны'],
                ['||', 'Две короткие стороны'],
                ['L', 'Г-образно'],
                ['П', 'П-образно'],
                ['long_one', 'Одна длинная сторона'],
                ['short_one', 'Одна короткая сторона'],
            ];
            foreach (EdgeProcessingService::ADDITIONAL_SCHEMES as $code => [, , $label]) {
                $schemeRows[] = [$code, $label];
            }
            foreach ($schemeRows as $rowIndex => $schemeRow) {
                foreach ($schemeRow as $columnIndex => $value) {
                    $coordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1) . ($rowIndex + 1);
                    $schemeSheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);
                }
            }
            $schemeSheet->getStyle('A1:B1')->getFont()->setBold(true);
            $schemeSheet->getColumnDimension('A')->setWidth(22);
            $schemeSheet->getColumnDimension('B')->setWidth(32);

            (new Xls($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'project-' . $project->id . '-details.xls', [
            'Content-Type' => 'application/vnd.ms-excel',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }
}
