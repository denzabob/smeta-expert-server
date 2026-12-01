<?php

namespace App\Services;

use App\Models\GenericEvidenceAsset;

/**
 * Operation price justification for the price evidence report, built from the
 * revision snapshot (operations[].pricing, operation_exclusions). Evidence files of
 * the used sources are attached so the PDF can embed screenshots.
 */
class OperationPriceJustificationPresenter
{
    /**
     * @param array<string, mixed> $snapshot revision snapshot
     * @param int|null $viewerId user the report is built for: another user's price-list
     *                           files are named but not embedded
     * @return array{operations: array<int, array<string, mixed>>, exclusions: array<int, array<string, mixed>>}
     */
    public function present(array $snapshot, ?int $viewerId = null): array
    {
        $operations = [];

        foreach ((array) ($snapshot['operations'] ?? []) as $operation) {
            $pricing = is_array($operation['pricing'] ?? null) ? $operation['pricing'] : null;
            if ($pricing === null) {
                continue;
            }

            $parts = [];
            foreach ((array) ($pricing['parts'] ?? []) as $part) {
                $sources = is_array($part['used'] ?? null)
                    ? $part['used']
                    : (is_array($part['sample']['used'] ?? null) ? $part['sample']['used'] : []);

                $parts[] = [
                    ...$part,
                    'sources' => array_values($sources),
                ];
            }

            $operations[] = [
                'name' => $operation['name'] ?? 'Операция',
                'quantity' => $operation['quantity'] ?? null,
                'unit' => $operation['unit'] ?? null,
                'cost_per_unit' => $operation['cost_per_unit'] ?? null,
                'total_cost' => $operation['total_cost'] ?? null,
                'mode' => $pricing['mode'] ?? null,
                'method' => $pricing['method'] ?? null,
                'issues' => (array) ($pricing['issues'] ?? []),
                'parts' => $parts,
            ];
        }

        $this->attachEvidenceAssets($operations, $viewerId);

        return [
            'operations' => $operations,
            'exclusions' => array_values((array) ($snapshot['operation_exclusions'] ?? [])),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $operations
     */
    private function attachEvidenceAssets(array &$operations, ?int $viewerId): void
    {
        $recordIds = [];
        foreach ($operations as $operation) {
            foreach ($operation['parts'] as $part) {
                foreach ($part['sources'] as $source) {
                    if (!empty($source['evidence_record_id'])) {
                        $recordIds[] = (int) $source['evidence_record_id'];
                    }
                }
            }
        }

        $assets = $recordIds === []
            ? collect()
            : GenericEvidenceAsset::query()
                ->whereIn('evidence_record_id', array_unique($recordIds))
                ->orderBy('id')
                ->get()
                ->groupBy('evidence_record_id');

        foreach ($operations as &$operation) {
            foreach ($operation['parts'] as &$part) {
                foreach ($part['sources'] as &$source) {
                    $source['evidence_assets'] = ($assets->get((int) ($source['evidence_record_id'] ?? 0)) ?? collect())
                        ->map(function (GenericEvidenceAsset $asset) use ($viewerId) {
                            // A whole price list stays with its owner, also inside reports.
                            $hidden = ($asset->metadata_json['price_import_file'] ?? false)
                                && ($viewerId === null || (int) $asset->uploaded_by !== $viewerId);

                            return [
                                'id' => $asset->id,
                                'name' => $asset->original_filename,
                                'mime_type' => $asset->mime_type,
                                'file_path' => $hidden ? null : $asset->file_path,
                                'storage_disk' => $hidden ? null : $asset->storage_disk,
                            ];
                        })
                        ->values()
                        ->all();
                }
                unset($source);
            }
            unset($part);
        }
        unset($operation);
    }
}
