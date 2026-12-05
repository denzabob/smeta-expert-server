<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectMaterialPrice;
use App\Models\ProjectMaterialPriceChange;
use App\Models\ProjectRevision;
use App\Service\ReportService;
use Illuminate\Support\Facades\DB;

/**
 * Сервис для создания и управления снимками проектов (revisions)
 * 
 * Обеспечивает:
 * - Детерминированную сериализацию JSON (сортировка ключей)
 * - Вычисление SHA256 хеша для контроля целостности
 * - Единый источник истины через ReportService
 */
class SnapshotService
{
    public function __construct(
        private ReportService $reportService
    ) {}

    /**
     * Создать новую ревизию (snapshot) проекта
     * 
     * @param Project $project Проект для фиксации
     * @param int $userId ID пользователя, создающего ревизию
     * @return ProjectRevision Созданная ревизия
     */
    public function createSnapshot(Project $project, int $userId, array $extraSnapshot = []): ProjectRevision
    {
        $prepared = $this->buildSnapshotData($project, $extraSnapshot);

        return $this->createSnapshotFromPrepared($project, $userId, $prepared);
    }

    /**
     * Собрать snapshot и hash без создания ревизии.
     *
     * @return array{snapshot: array<string, mixed>, canonical_json: string, snapshot_hash: string}
     */
    public function buildSnapshotData(Project $project, array $extraSnapshot = []): array
    {
        $lastChangeId = config('smeta.pricing.project_pins_enabled')
            ? ProjectMaterialPriceChange::latestIdForProject($project->id)
            : 0;
        $reportDto = $this->reportService->buildReport($project);
        $snapshot = $reportDto->toArray();
        if ($lastChangeId > 0) {
            $snapshot['last_material_price_change_id'] = $lastChangeId;
        }

        // Keep the canonical hash of warning-free estimates compatible with older revisions.
        if ($snapshot['totals']['pricing_issues_count'] === 0) {
            unset($snapshot['totals']['pricing_issues'], $snapshot['totals']['pricing_issues_count']);
            foreach (['plates', 'edges'] as $section) {
                foreach (array_keys($snapshot[$section]) as $key) {
                    unset($snapshot[$section][$key]['pricing_issues']);
                }
            }
        }

        return $this->prepareSnapshot($snapshot, $extraSnapshot);
    }

    /** @return array{snapshot: array<string, mixed>, canonical_json: string, snapshot_hash: string} */
    public function prepareSnapshot(array $snapshot, array $extraSnapshot): array
    {
        if (!empty($extraSnapshot)) {
            $snapshot = array_replace_recursive($snapshot, $extraSnapshot);
        }

        // Keep the PDF layout of revisions saved before standalone sample rendering.
        foreach (['plates', 'edges'] as $section) {
            foreach ($snapshot[$section] ?? [] as $row) {
                if (($row['price_pin']['source_kind'] ?? null) === ProjectMaterialPrice::SOURCE_AGGREGATION) {
                    $snapshot['show_standalone_material_price_samples'] = true;
                    break 2;
                }
            }
        }

        $canonicalJson = $this->canonicalizeJson($snapshot);

        return [
            'snapshot' => $snapshot,
            'canonical_json' => $canonicalJson,
            'snapshot_hash' => hash('sha256', $canonicalJson),
        ];
    }

    /**
     * @param  array{snapshot?: array<string, mixed>, canonical_json: string, snapshot_hash: string}  $prepared
     */
    public function createSnapshotFromPrepared(Project $project, int $userId, array $prepared): ProjectRevision
    {
        return DB::transaction(function () use ($project, $userId, $prepared) {
            // 4. Получить следующий номер ревизии для проекта
            Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            $latestNumber = ProjectRevision::query()
                ->where('project_id', $project->id)
                ->lockForUpdate()
                ->max('number');
            $nextNumber = ((int) ($latestNumber ?? 0)) + 1;

            // 5. Создать запись ревизии
            $revision = ProjectRevision::create([
                'project_id' => $project->id,
                'created_by_user_id' => $userId,
                'number' => $nextNumber,
                'status' => 'locked',
                'snapshot_json' => $prepared['canonical_json'],
                'snapshot_hash' => $prepared['snapshot_hash'],
                'app_version' => config('app.version', '1.0.0'),
                'calculation_engine_version' => $this->getCalculationEngineVersion(),
                'locked_at' => now(),
            ]);

            return $revision;
        });
    }

    /**
     * Канонизировать JSON: рекурсивно отсортировать ключи и вернуть строку
     * 
     * @param array $data Данные для канонизации
     * @return string Детерминированная JSON-строка
     */
    public function canonicalizeJson(array $data): string
    {
        $canonical = $this->sortKeysRecursive($data);
        return json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Рекурсивно отсортировать ключи массива
     * 
     * @param mixed $data Данные для сортировки
     * @return mixed Данные с отсортированными ключами
     */
    private function sortKeysRecursive($data)
    {
        if (!is_array($data)) {
            return $data;
        }

        // Проверить, является ли массив ассоциативным
        if ($this->isAssociativeArray($data)) {
            // Отсортировать ключи
            ksort($data, SORT_STRING);
        }

        // Рекурсивно обработать значения
        foreach ($data as $key => $value) {
            $data[$key] = $this->sortKeysRecursive($value);
        }

        return $data;
    }

    /**
     * Проверить, является ли массив ассоциативным
     * 
     * @param array $array Массив для проверки
     * @return bool True если ассоциативный
     */
    private function isAssociativeArray(array $array): bool
    {
        if (empty($array)) {
            return false;
        }
        return array_keys($array) !== range(0, count($array) - 1);
    }

    /**
     * Получить версию движка расчётов
     * 
     * @return string Версия движка
     */
    private function getCalculationEngineVersion(): string
    {
        if (config('smeta.pricing.project_pins_enabled')) {
            return config('smeta.pricing.project_pins_engine_version', '1.1.0');
        }

        return config('smeta.calculation_engine_version', '1.0.0');
    }

    /**
     * Восстановить проект из ревизии (future use)
     * 
     * @param ProjectRevision $revision Ревизия для восстановления
     * @return array Данные снимка
     */
    public function restoreFromSnapshot(ProjectRevision $revision): array
    {
        // Проверить целостность хеша
        if (!$revision->verifySnapshot()) {
            throw new \RuntimeException('Snapshot hash verification failed');
        }

        return json_decode($revision->snapshot_json, true);
    }
}
