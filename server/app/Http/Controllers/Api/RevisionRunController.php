<?php

namespace App\Http\Controllers\Api;

use App\Evidence\CaptureSource;
use App\Evidence\CostDriverType;
use App\Evidence\EvidenceFeatures;
use App\Http\Controllers\Controller;
use App\Jobs\RunRevisionUpdateJob;
use App\Models\EvidenceArtifact;
use App\Models\EvidenceAsset;
use App\Models\FinishedProductPriceEvidenceAsset;
use App\Models\FinishedProductPriceSource;
use App\Models\GenericEvidenceAsset;
use App\Models\MaterialPriceHistory;
use App\Models\Project;
use App\Models\ProjectMaterialPrice;
use App\Models\ProjectPosition;
use App\Models\ProjectRevision;
use App\Models\RevisionRun;
use App\Models\RevisionRunItem;
use App\Service\ReportService;
use App\Services\FinishedProductFacadeRevisionRowAssembler;
use App\Services\FinishedProductPositionSnapshotReader;
use App\Services\MaterialConfirmationService;
use App\Services\ProjectReportReadinessService;
use App\Services\SnapshotService;
use App\Services\Storage\ObjectStorage;
use App\Services\UrlNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RevisionRunController extends Controller
{
    public function __construct(
        private SnapshotService $snapshotService,
        private UrlNormalizer $urlNormalizer,
        private ReportService $reportService,
        private FinishedProductPositionSnapshotReader $finishedProductSnapshotReader,
        private FinishedProductFacadeRevisionRowAssembler $finishedProductFacadeRevisionRowAssembler,
        private MaterialConfirmationService $materialConfirmationService,
        private ProjectReportReadinessService $reportReadinessService,
    ) {}

    public function start(Project $project): JsonResponse
    {
        $this->authorize('update', $project);

        $prepared = $this->snapshotService->buildSnapshotData($project);
        $report = $prepared['snapshot'];
        if (($report['totals']['total_is_valid'] ?? true) === false) {
            return response()->json([
                'success' => false,
                'error' => 'invalid_estimate',
                'message' => 'Смета содержит ошибки и не может быть использована',
            ], 422);
        }

        if (!$this->reportReadinessService->hasMeaningfulEstimateContent($report)) {
            return response()->json([
                'success' => false,
                'code' => 'empty_project',
                'message' => 'Доказательства пока нельзя создать: сначала подготовьте смету.',
            ], 422);
        }

        $reportItems = $this->collectReportItems($project, $report);
        $freshnessDays = $this->resolveFreshnessDays($project);

        $run = RevisionRun::create([
            'project_id' => $project->id,
            'initiator_user_id' => auth()->id(),
            'status' => RevisionRun::STATUS_PENDING,
            'total_items' => count($reportItems),
        ]);

        foreach ($reportItems as $reportItem) {
            $sourceUrl = $this->urlNormalizer->normalize($reportItem['source_url'] ?? null);
            $fresh = $this->freshPinnedMaterialCoverage(
                $reportItem['price_pin'] ?? [], (int) ($reportItem['material_id'] ?? 0),
                $freshnessDays, (int) $project->user_id,
            );

            $initialStatus = $reportItem['initial_status'] ?? RevisionRunItem::STATUS_PENDING;
            $initialMessage = $reportItem['initial_message']
                ?? ($sourceUrl ? null : 'Нет source URL');

            $item = RevisionRunItem::create([
                'revision_run_id' => $run->id,
                'project_position_id' => $reportItem['project_position_id'] ?? null,
                'project_fitting_id' => $reportItem['project_fitting_id'] ?? null,
                'material_id' => $reportItem['material_id'] ?? null,
                'source_url' => $fresh['source_url'] ?? $sourceUrl,
                'status' => $fresh ? RevisionRunItem::STATUS_OK : $initialStatus,
                'message' => $fresh ? 'Подтверждено свежим наблюдением закреплённой цены' : $initialMessage,
                'reason_code' => $fresh ? RevisionRunItem::REASON_FRESH_PINNED_OBSERVATION : null,
                'price_history_id' => $fresh['price_history_id'] ?? null,
                'cost_driver_type' => $reportItem['cost_driver_type'] ?? null,
                'evidence_subject_type' => $reportItem['evidence_subject_type'] ?? null,
                'evidence_subject_id' => $reportItem['evidence_subject_id'] ?? null,
            ]);

            // Internal-only cost drivers (e.g. operations) are pre-resolved:
            // create an EvidenceArtifact inline instead of deferring to scraping.
            if (in_array($reportItem['cost_driver_type'] ?? null, CostDriverType::internalOnlyTypes(), true)) {
                EvidenceArtifact::create([
                    'uuid'                 => (string) Str::uuid(),
                    'revision_run_id'      => $run->id,
                    'revision_run_item_id' => $item->id,
                    'mode'                 => EvidenceArtifact::MODE_AUTO,
                    'capture_source'       => CaptureSource::INTERNAL,
                    'cost_driver_type'     => $reportItem['cost_driver_type'],
                    'extracted_price'      => $reportItem['_operation_price'] ?? $reportItem['_labor_rate'] ?? $reportItem['_expense_amount'] ?? null,
                    'currency'             => 'RUB',
                    'extracted_name'       => $reportItem['_operation_name'] ?? $reportItem['_labor_title'] ?? $reportItem['_expense_name'] ?? null,
                    // Expenses get trust_score=50: user-declared amount with no
                    // independent verification.  Operations/labor use 100 (computed).
                    'trust_score'          => ($reportItem['cost_driver_type'] === CostDriverType::EXPENSE) ? 50 : 100,
                    'captured_at'          => now(),
                    'created_by'           => auth()->id(),
                ]);
            }
        }

        $run->update(['ok_items' => $run->items()->where('status', RevisionRunItem::STATUS_OK)->count()]);
        RunRevisionUpdateJob::dispatch($run->id, false);

        return response()->json([
            'success' => true,
            'run_id' => $run->id,
            'status' => $run->status,
            'total_items' => $run->total_items,
        ], 201);
    }

    public function show(Project $project, int $runId): JsonResponse
    {
        $this->authorize('view', $project);
        $relations = [
                'items.position.finishedProductSpecification',
                'items.position.facadeMaterial',
                'items.position.material',
                'items.position.edgeMaterial',
                'items.projectFitting.material',
                'items.material',
                'items.priceHistory' => fn ($history) => $history->visibleTo((int) $project->user_id),
                'items.evidenceSubject',
                'items.evidenceArtifacts:id,revision_run_item_id,capture_source,mode,extracted_price,currency,source_url_raw,source_domain,captured_at,created_at,trust_score',
                'items.evidenceArtifacts.assets:id,evidence_artifact_id,asset_type,mime_type,original_filename,file_size',
            ];

        $run = RevisionRun::with($relations)
            ->where('project_id', $project->id)
            ->findOrFail($runId);

        if (auth()->user()?->can('update', $project) && $this->syncEvidenceItems($run)) {
            $run = RevisionRun::with($relations)
                ->where('project_id', $project->id)
                ->findOrFail($runId);
        }

        $freshnessDays = $this->resolveFreshnessDays($project);
        $pins = $this->materialPinsForCoverage($project);
        $run->items->each(function ($item) use ($freshnessDays, $project, $pins) {
            $artifact = $item->evidenceArtifacts->first();
            $coverage = $this->resolveEvidenceCoverage($item, $freshnessDays, (int) $project->user_id, $pins);
            if ($item->price_history_id && !$item->priceHistory) {
                $item->price_history_id = null;
            }

            $item->resolved_capture_source = $artifact?->capture_source;
            if (!$item->resolved_capture_source && $coverage['confirmed']) {
                $item->resolved_capture_source = CaptureSource::MANUAL;
            }
            $item->has_evidence = $coverage['has_screenshot'] || $coverage['has_document'];
            $item->evidence_coverage = $coverage;
        });

        return response()->json([
            'run' => $run,
            'items' => $run->items,
        ]);
    }

    public function retry(Project $project, int $runId): JsonResponse
    {
        $this->authorize('update', $project);
        $run = RevisionRun::where('project_id', $project->id)->findOrFail($runId);
        RunRevisionUpdateJob::dispatch($run->id, true);

        return response()->json([
            'success' => true,
            'run_id' => $run->id,
            'status' => $run->fresh()->status,
        ]);
    }

    public function manual(Request $request, int $runId, int $itemId): JsonResponse
    {
        $validated = $request->validate([
            'price_per_unit' => 'required|numeric|min:0.01',
            'currency' => 'required|string|max:10',
            'source_url' => 'nullable|url|max:2048',
            'region_id' => 'nullable|integer',
            'screenshot_file' => 'required|file|image|max:10240',
        ]);

        $item = RevisionRunItem::with(['run.project', 'material', 'projectFitting.material', 'position.material', 'position.edgeMaterial', 'position.facadeMaterial'])
            ->where('revision_run_id', $runId)
            ->findOrFail($itemId);
        $this->authorize('update', $item->run->project);

        $material = $item->material
            ?: $item->projectFitting?->material
            ?: $item->position?->facadeMaterial
            ?: $item->position?->edgeMaterial
            ?: $item->position?->material;
        if (!$material) {
            if ($item->position && $this->finishedProductSnapshotReader->supports($item->position)) {
                return response()->json([
                    'error' => 'Для фасадов нового spec-rooted пути ручное подтверждение через legacy material flow не поддерживается.',
                ], 422);
            }

            return response()->json(['error' => 'Материал позиции не найден'], 422);
        }

        $uploadedFile = $validated['screenshot_file'];
        $accountFiles = app(\App\Services\Storage\AccountFileStorage::class);
        $upload = $accountFiles->prepareUploaded('screenshots/manual', $uploadedFile, (int) $request->user()->id);
        $path = $upload->path();
        $rawUrl = $validated['source_url'] ?? $item->source_url ?? $material->source_url;
        $normalized = $this->urlNormalizer->normalize($rawUrl);

        // File upload above is non-transactional; DB writes below are atomic.
        // The account lifecycle compensates the object if DB finalization fails.
        $actor = $request->user();
        $result = $accountFiles->commit([$upload], function () use ($item, $material, $validated, $path, $rawUrl, $normalized, $uploadedFile, $actor) {
            $artifact = EvidenceArtifact::create([
                'uuid'                  => (string) Str::uuid(),
                'material_id'           => $material->id,
                'revision_run_id'       => $item->revision_run_id,
                'revision_run_item_id'  => $item->id,
                'mode'                  => EvidenceArtifact::MODE_MANUAL,
                'capture_source'        => CaptureSource::MANUAL,
                'cost_driver_type'      => $item->cost_driver_type,
                'source_url_raw'        => $rawUrl,
                'source_url_normalized' => $normalized,
                'source_domain'         => $normalized ? (parse_url($normalized, PHP_URL_HOST) ?: null) : null,
                'extracted_price'       => (float) $validated['price_per_unit'],
                'currency'              => strtoupper((string) $validated['currency']),
                'screenshot_path'       => $path,
                'storage_disk'          => ObjectStorage::DISK,
                'trust_score'           => 60,
                'captured_at'           => now(),
                'created_by'            => auth()->id(),
            ]);

            EvidenceAsset::create([
                'uuid'                 => (string) Str::uuid(),
                'evidence_artifact_id' => $artifact->id,
                'asset_type'           => 'screenshot',
                'file_path'            => $path,
                'storage_disk'         => ObjectStorage::DISK,
                'original_filename'    => $uploadedFile->getClientOriginalName(),
                'mime_type'            => $uploadedFile->getClientMimeType(),
                'file_size'            => $uploadedFile->getSize(),
            ]);

            $history = MaterialPriceHistory::create([
                'material_id' => $material->id,
                'observed_by_user_id' => $actor->id,
                'visibility' => $actor->can('updatePrice', $material)
                    ? MaterialPriceHistory::VISIBILITY_SHARED
                    : MaterialPriceHistory::VISIBILITY_PRIVATE,
                'version' => (int) ($material->version ?? 1),
                'valid_from' => now()->toDateString(),
                'price_per_unit' => (float) $validated['price_per_unit'],
                'source_url' => $normalized,
                'raw_source_url' => $rawUrl,
                'normalized_source_url' => $normalized,
                'screenshot_path' => $path,
                'storage_disk' => ObjectStorage::DISK,
                'observed_at' => now(),
                'region_id' => $validated['region_id'] ?? $item->run->project->region_id,
                'source_type' => MaterialPriceHistory::SOURCE_MANUAL,
                'is_verified' => false,
                'true_score' => 0,
                'currency' => strtoupper((string) $validated['currency']),
                'evidence_artifact_id' => $artifact->id,
                'evidence_mode' => EvidenceArtifact::MODE_MANUAL,
            ]);

            $item->update([
                'status' => RevisionRunItem::STATUS_OK,
                'message' => 'Закрыто вручную',
                'source_url' => $normalized,
                'price_history_id' => $history->id,
                ...($item->reason_code === RevisionRunItem::REASON_FRESH_PINNED_OBSERVATION ? ['reason_code' => null] : []),
            ]);

            $this->refreshRunCounters($item->run);

            return $history;
        });

        return response()->json([
            'success' => true,
            'item' => $item->fresh(),
            'price_history_id' => $result->id,
        ]);
    }

    public function finalize(Project $project, int $runId): JsonResponse
    {
        $this->authorize('update', $project);

        $existingRun = RevisionRun::with('projectRevision')
            ->where('project_id', $project->id)
            ->findOrFail($runId);

        if ($existingRun->projectRevision) {
            return $this->finalizedRevisionResponse($project, $existingRun->projectRevision);
        }

        if ($existingRun->status === RevisionRun::STATUS_FINALIZED) {
            $existingRevision = $this->findRevisionForRun($project, $runId);
            if ($existingRevision) {
                $existingRun->update(['project_revision_id' => $existingRevision->id]);

                return $this->finalizedRevisionResponse($project, $existingRevision);
            }
        }

        $preparedBaseSnapshot = $this->snapshotService->buildSnapshotData($project);
        $report = $preparedBaseSnapshot['snapshot'];
        if (($report['totals']['total_is_valid'] ?? true) === false) {
            return response()->json([
                'success' => false,
                'error' => 'invalid_estimate',
                'message' => 'Смета содержит ошибки и не может быть использована',
            ], 422);
        }

        if (!$this->reportReadinessService->hasMeaningfulEstimateContent($report)) {
            return response()->json([
                'success' => false,
                'code' => 'empty_project',
                'message' => 'Доказательства пока нельзя создать: сначала подготовьте смету.',
            ], 422);
        }

        $relations = [
            'items.position.finishedProductSpecification', 'items.position.facadeMaterial',
            'items.priceHistory' => fn ($history) => $history->visibleTo((int) $project->user_id),
            'items.material', 'items.projectFitting', 'items.evidenceArtifacts.assets', 'items.evidenceSubject',
        ];
        $run = RevisionRun::with($relations)
            ->where('project_id', $project->id)
            ->findOrFail($runId);

        if ($this->syncEvidenceItems($run)) {
            $run = RevisionRun::with($relations)
                ->where('project_id', $project->id)
                ->findOrFail($runId);
        }

        $blockers = $run->items->where('status', '!=', RevisionRunItem::STATUS_OK)->values();
        $pricingIssues = $report['totals']['pricing_issues'] ?? [];
        if ($blockers->isNotEmpty()) {
            foreach ($blockers as $item) {
                if ($item->price_history_id && !$item->priceHistory) {
                    $item->price_history_id = null;
                }
            }

            return response()->json([
                'success' => false,
                'message' => 'Есть незакрытые позиции обоснования',
                'blockers' => $blockers,
                'pricing_issues' => $pricingIssues,
            ], 409);
        }

        $hasBlockingPricingIssues = collect($pricingIssues)->contains(
            fn (array $row) => array_diff($row['pricing_issues'], ['price_not_pinned']) !== []
        );
        if ($hasBlockingPricingIssues && config('smeta.pricing.strict_issues')) {
            return response()->json([
                'success' => false,
                'code' => 'pricing_issues',
                'message' => 'Перед выпуском ревизии исправьте замечания к ценам и размерам материалов.',
                'pricing_issues' => $pricingIssues,
            ], 409);
        }

        $justifications = $run->items->map(function (RevisionRunItem $item) {
            $artifact = $item->evidenceArtifacts->first();

            // Internal-only cost drivers (operations, labor_work, expenses): read from evidenceSubject + artifact
            if (in_array($item->cost_driver_type, CostDriverType::internalOnlyTypes(), true)) {
                $subject = $item->evidenceSubject;
                $isLaborWork = $item->cost_driver_type === CostDriverType::LABOR_WORK;
                $isExpense   = $item->cost_driver_type === CostDriverType::EXPENSE;

                // source_type: operations = price_list, labor_work = rate_computation,
                // expenses = user_declared (unverified user input)
                $sourceType = $isExpense ? 'user_declared' : ($isLaborWork ? 'rate_computation' : 'price_list');

                // Enrich expense rows with document path when a supporting document was attached.
                $expenseDocExtra = [];
                if ($isExpense && $artifact) {
                    $docAsset = $artifact->assets->firstWhere('asset_type', 'document');
                    $expenseDocExtra = [
                        'expense_document_path' => $docAsset?->file_path,
                        'expense_document_mime' => $docAsset?->mime_type,
                    ];
                }

                // Enrich labor_work rows with hours, basis, note, total_cost, and steps.
                // Steps are loaded lazily inside this branch only to avoid polymorphic eager-load
                // issues on Expense/Operation subjects that have no steps() relation.
                $laborWorkExtra = [];
                if ($isLaborWork && $subject instanceof \App\Models\ProjectLaborWork) {
                    $subject->loadMissing('steps');
                    $laborWorkExtra = [
                        'labor_work_hours'      => (float) $subject->hours,
                        'labor_work_basis'      => $subject->basis ?? null,
                        'labor_work_note'       => $subject->note ?? null,
                        'labor_work_total_cost' => $subject->cost,
                        'labor_work_steps'      => $subject->steps->map(fn ($s) => [
                            'title' => $s->title,
                            'hours' => (float) $s->hours,
                            'basis' => $s->basis ?? null,
                            'note'  => $s->note ?? null,
                        ])->toArray(),
                    ];
                }

                return array_merge([
                    'project_position_id' => null,
                    'project_fitting_id'  => null,
                    'material_id'         => null,
                    'name'                => $subject?->name ?? $subject?->title ?? $artifact?->extracted_name ?? ($item->cost_driver_type . ' #' . $item->evidence_subject_id),
                    'article'             => null,
                    'unit'                => $subject?->unit ?? ($isLaborWork ? 'н/ч' : null),
                    'material_type'       => null,
                    'price_history_id'    => null,
                    'source_url'          => null,
                    'observed_at'         => $artifact?->captured_at?->toIso8601String(),
                    'screenshot_path'     => null,
                    'price_per_unit'      => $artifact?->extracted_price !== null ? (float) $artifact->extracted_price : null,
                    'currency'            => $artifact?->currency ?? 'RUB',
                    'true_score'          => $artifact?->trust_score,
                    'source_type'         => $sourceType,
                    'capture_source'      => $artifact?->capture_source,
                    'cost_driver_type'    => $item->cost_driver_type,
                    'source_domain'       => null,
                ], $laborWorkExtra, $expenseDocExtra);
            }

            if (
                $item->cost_driver_type === CostDriverType::FACADE
                && $item->position
                && $this->finishedProductSnapshotReader->supports($item->position)
            ) {
                return $this->finishedProductFacadeRevisionRowAssembler
                    ->buildRevisionReportRow($item->position);
            }

            // Material-based cost drivers (plate, edge, fitting, facade): existing path
            $h = $item->priceHistory;
            $material = $item->material;
            $fitting = $item->projectFitting;
            $imageLocator = $this->priceJustificationImageLocator($h, $artifact);

            return [
                'project_position_id' => $item->project_position_id,
                'project_fitting_id' => $item->project_fitting_id,
                'material_id' => $item->material_id,
                'name' => $material?->name
                    ?? $fitting?->name
                    ?? ('Материал #' . ($item->material_id ?: $item->project_fitting_id ?: '—')),
                'article' => $material?->article ?? $fitting?->article,
                'unit' => $material?->unit ?? $fitting?->unit,
                'material_type' => $material?->type,
                'price_history_id' => $h?->id,
                ...($h?->isPrivate() ? ['observation_visibility' => MaterialPriceHistory::VISIBILITY_PRIVATE] : []),
                'source_url' => $item->source_url,
                'observed_at' => $h?->observed_at?->toIso8601String(),
                ...$imageLocator,
                'price_per_unit' => $h?->price_per_unit,
                'currency' => $h?->currency,
                'true_score' => $h?->true_score,
                'source_type' => $h?->source_type,
                'capture_source' => $item->reason_code === RevisionRunItem::REASON_FRESH_PINNED_OBSERVATION
                    ? ($artifact?->capture_source ?? CaptureSource::MANUAL)
                    : $artifact?->capture_source,
                'cost_driver_type' => $item->cost_driver_type,
                'source_domain' => $artifact?->source_domain,
            ];
        })->values()->toArray();

        $totalItems = count($justifications);
        $withEvidence = collect($justifications)->filter(fn ($j) => !empty($j['capture_source']))->count();
        $bySource = collect($justifications)
            ->filter(fn ($j) => !empty($j['capture_source']))
            ->groupBy('capture_source')
            ->map->count()
            ->toArray();

        $evidenceSummary = [
            'total_items' => $totalItems,
            'with_evidence' => $withEvidence,
                'coverage_pct' => $totalItems > 0 ? round(($withEvidence / $totalItems) * 100, 1) : 0,
                'by_capture_source' => $bySource,
            ];

        $evidenceSnapshotExtra = [
            'estimate_snapshot_hash' => $preparedBaseSnapshot['snapshot_hash'],
            'price_justifications' => $justifications,
            'evidence_summary' => $evidenceSummary,
            'revision_run_id' => $run->id,
        ];
        $preparedEvidenceSnapshot = $this->snapshotService->prepareSnapshot($report, $evidenceSnapshotExtra);
        $existingActualEvidenceRevision = $this->findUnchangedEvidenceRevision($project, $preparedEvidenceSnapshot['snapshot']);

        try {
            $revision = DB::transaction(function () use ($project, $runId, $preparedEvidenceSnapshot, $existingActualEvidenceRevision) {
                Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

                $lockedRun = RevisionRun::query()
                    ->where('project_id', $project->id)
                    ->lockForUpdate()
                    ->findOrFail($runId);

                if ($lockedRun->project_revision_id) {
                    return ProjectRevision::query()->findOrFail($lockedRun->project_revision_id);
                }

                if ($lockedRun->status === RevisionRun::STATUS_FINALIZED) {
                    $existingRevision = $this->findRevisionForRun($project, $runId);
                    if ($existingRevision) {
                        $lockedRun->update(['project_revision_id' => $existingRevision->id]);

                        return $existingRevision;
                    }
                }

                if ($existingActualEvidenceRevision) {
                    $lockedRun->update([
                        'status' => RevisionRun::STATUS_FINALIZED,
                        'project_revision_id' => $existingActualEvidenceRevision->id,
                        'finished_at' => now(),
                    ]);

                    return $existingActualEvidenceRevision;
                }

                $revision = $this->snapshotService->createSnapshotFromPrepared(
                    $project,
                    auth()->id(),
                    $preparedEvidenceSnapshot
                );

                $lockedRun->update([
                    'status' => RevisionRun::STATUS_FINALIZED,
                    'project_revision_id' => $revision->id,
                    'finished_at' => now(),
                ]);

                return $revision;
            }, 3);
        } catch (QueryException $exception) {
            if ($this->isDuplicateRevisionNumberException($exception)) {
                $existingRun = RevisionRun::with('projectRevision')
                    ->where('project_id', $project->id)
                    ->find($runId);
                $existingRevision = $existingRun?->projectRevision ?: $this->findRevisionForRun($project, $runId);

                if ($existingRevision) {
                    if ($existingRun && !$existingRun->project_revision_id) {
                        $existingRun->update(['project_revision_id' => $existingRevision->id]);
                    }

                    return $this->finalizedRevisionResponse($project, $existingRevision);
                }

                return response()->json([
                    'success' => false,
                    'message' => 'Документ уже формируется. Обновите страницу и повторите попытку.',
                ], 409);
            }

            throw $exception;
        }

        if ($existingActualEvidenceRevision && $revision->is($existingActualEvidenceRevision)) {
            return $this->finalizedRevisionResponse(
                $project,
                $revision,
                'unchanged',
                'Документ подтверждения цен уже актуален. Изменений после последнего формирования нет.'
            );
        }

        return $this->finalizedRevisionResponse($project, $revision, 'created');
    }

    /** @return array{screenshot_path: ?string, snapshot_path: ?string, storage_disk: ?string} */
    private function priceJustificationImageLocator(?MaterialPriceHistory $history, ?EvidenceArtifact $artifact): array
    {
        $historyScreenshotPath = $history?->screenshot_path ?: $history?->snapshot_path;
        $artifactImageAsset = $artifact?->assets?->first(fn ($asset) =>
            str_starts_with((string) $asset->mime_type, 'image/')
            || in_array($asset->asset_type, ['image', 'screenshot'], true)
        );
        $screenshotPath = $historyScreenshotPath
            ?: $artifact?->screenshot_path
            ?: $artifactImageAsset?->file_path;
        $storageDisk = $historyScreenshotPath
            ? ($history?->storage_disk ?: $artifact?->storage_disk ?: $artifactImageAsset?->storage_disk)
            : ($artifact?->storage_disk ?: $artifactImageAsset?->storage_disk);

        return [
            'screenshot_path' => $screenshotPath,
            'snapshot_path' => $history?->snapshot_path,
            'storage_disk' => $storageDisk,
        ];
    }

    private function finalizedRevisionResponse(Project $project, ProjectRevision $revision, string $status = 'created', ?string $message = null): JsonResponse
    {
        $snapshot = $this->reportReadinessService->decodeRevisionSnapshot($revision);

        return response()->json([
            'success' => true,
            'status' => $status,
            'message' => $message,
            'pricing_issues' => $snapshot['totals']['pricing_issues'] ?? [],
            'revision' => [
                'id' => $revision->id,
                'number' => $revision->number,
            ],
            'pdf' => [
                'smeta' => url("/api/projects/{$project->id}/revisions/{$revision->number}/pdf"),
                'price_justification' => url("/api/projects/{$project->id}/revisions/{$revision->number}/price-justification.pdf"),
            ],
        ]);
    }

    private function findRevisionForRun(Project $project, int $runId): ?ProjectRevision
    {
        return ProjectRevision::query()
            ->where('project_id', $project->id)
            ->where('snapshot_json', 'like', '%"revision_run_id":' . $runId . '%')
            ->orderByDesc('number')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $currentEvidenceSnapshot
     */
    private function findUnchangedEvidenceRevision(Project $project, array $currentEvidenceSnapshot): ?ProjectRevision
    {
        $currentComparableHash = $this->reportReadinessService->comparableEvidenceHash($currentEvidenceSnapshot);

        $latest = ProjectRevision::query()
            ->where('project_id', $project->id)
            ->whereIn('status', ['locked', 'published'])
            ->orderByDesc('number')
            ->get()
            ->first(function (ProjectRevision $revision) use ($currentComparableHash) {
                if (!$this->reportReadinessService->revisionHasPriceEvidence($revision)) {
                    return false;
                }

                $snapshot = $this->reportReadinessService->decodeRevisionSnapshot($revision);

                return is_array($snapshot)
                    && hash_equals($currentComparableHash, $this->reportReadinessService->comparableEvidenceHash($snapshot));
            });

        return $latest instanceof ProjectRevision ? $latest : null;
    }

    private function isDuplicateRevisionNumberException(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23000'
            && str_contains((string) ($exception->errorInfo[2] ?? $exception->getMessage()), 'project_revisions_project_id_number_unique');
    }

    /**
     * Attach an optional document/receipt to an expense revision item.
     * Bumps the artifact trust_score from 50 → 75 (capped).
     *
     * File upload is non-transactional; DB writes are atomic.
     * If the transaction fails, the uploaded file remains as an orphan on disk.
     */
    public function attachDocument(Request $request, int $runId, int $itemId): JsonResponse
    {
        if (!EvidenceFeatures::expensesDocumentEnabled()) {
            return response()->json(['error' => 'Expense document enrichment is not enabled'], 403);
        }

        $validated = $request->validate([
            'document_file' => 'required|file|mimes:jpeg,png,webp,pdf|max:10240',
        ]);

        $item = RevisionRunItem::with(['run.project', 'evidenceArtifacts'])
            ->where('revision_run_id', $runId)
            ->findOrFail($itemId);

        $this->authorize('update', $item->run->project);

        if ($item->cost_driver_type !== CostDriverType::EXPENSE) {
            return response()->json(['error' => 'Document attachment is only available for expense items'], 422);
        }

        if ($item->run->status === RevisionRun::STATUS_FINALIZED) {
            return response()->json(['error' => 'Cannot attach documents to a finalized run'], 409);
        }

        $artifact = $item->evidenceArtifacts->first();
        if (!$artifact) {
            return response()->json(['error' => 'No evidence artifact found for this item'], 422);
        }

        $uploadedFile = $validated['document_file'];
        $accountFiles = app(\App\Services\Storage\AccountFileStorage::class);
        $upload = $accountFiles->prepareUploaded('evidence/documents/expenses', $uploadedFile, (int) $request->user()->id);
        $path = $upload->path();

        $asset = $accountFiles->commit([$upload], function () use ($artifact, $uploadedFile, $path) {
            $asset = EvidenceAsset::create([
                'uuid'                 => (string) Str::uuid(),
                'evidence_artifact_id' => $artifact->id,
                'asset_type'           => 'document',
                'file_path'            => $path,
                'storage_disk'         => ObjectStorage::DISK,
                'original_filename'    => $uploadedFile->getClientOriginalName(),
                'mime_type'            => $uploadedFile->getClientMimeType(),
                'file_size'            => $uploadedFile->getSize(),
            ]);

            // Bump trust_score to 75 (user-declared + supporting document).
            // Idempotent: stays at 75 for additional uploads.
            if ($artifact->trust_score < 75) {
                $artifact->update(['trust_score' => 75]);
            }

            return $asset;
        });

        return response()->json([
            'success' => true,
            'asset' => [
                'id' => $asset->id,
                'uuid' => $asset->uuid,
                'asset_type' => $asset->asset_type,
                'mime_type' => $asset->mime_type,
                'original_filename' => $asset->original_filename,
                'file_size' => $asset->file_size,
            ],
            'trust_score' => $artifact->fresh()->trust_score,
        ]);
    }

    private function refreshRunCounters(RevisionRun $run): void
    {
        $total = $run->items()->count();
        $ok = $run->items()->where('status', RevisionRunItem::STATUS_OK)->count();
        $failed = $total - $ok;

        $run->update([
            'status' => $failed === 0 ? RevisionRun::STATUS_READY : RevisionRun::STATUS_NEEDS_MANUAL,
            'total_items' => $total,
            'ok_items' => $ok,
            'failed_items' => $failed,
            'finished_at' => $failed === 0 ? now() : null,
        ]);
    }

    private function syncEvidenceItems(RevisionRun $run): bool
    {
        if ($run->status === RevisionRun::STATUS_FINALIZED) {
            return false;
        }

        $run->loadMissing([
            'project',
            'items.position.finishedProductSpecification',
            'items.position.facadeMaterial',
            'items.position.material',
            'items.position.edgeMaterial',
            'items.projectFitting.material',
            'items.material',
            'items.evidenceArtifacts.assets',
        ]);
        $freshnessDays = $this->resolveFreshnessDays($run->project);
        $pins = $this->materialPinsForCoverage($run->project);
        $changed = false;

        foreach ($run->items as $item) {
            $coverage = $this->resolveEvidenceCoverage($item, $freshnessDays, (int) $run->project->user_id, $pins);
            $reused = !empty($coverage['reused_pinned_observation']);
            if ($coverage['confirmed'] && ($item->status !== RevisionRunItem::STATUS_OK
                || ($reused && ($item->price_history_id !== $coverage['price_history_id']
                    || $item->reason_code !== RevisionRunItem::REASON_FRESH_PINNED_OBSERVATION)))) {
                $item->update([
                    'status' => RevisionRunItem::STATUS_OK,
                    'message' => $reused ? 'Подтверждено свежим наблюдением закреплённой цены' : 'Подтверждено существующими доказательствами цены',
                    'source_url' => $coverage['source_url'] ?: $item->source_url,
                    'price_history_id' => $coverage['price_history_id'] ?: $item->price_history_id,
                    ...($reused ? ['reason_code' => RevisionRunItem::REASON_FRESH_PINNED_OBSERVATION] : []),
                ]);
                $changed = true;
                continue;
            }

            if (!$coverage['confirmed'] && $item->status === RevisionRunItem::STATUS_OK) {
                $item->update([
                    'status' => RevisionRunItem::STATUS_NEEDS_MANUAL,
                    'message' => 'Требуется обновить подтверждение цены',
                    ...($item->reason_code === RevisionRunItem::REASON_FRESH_PINNED_OBSERVATION ? ['reason_code' => null] : []),
                ]);
                $changed = true;
            }
        }

        if ($changed) {
            $this->refreshRunCounters($run);
        }

        return $changed;
    }

    private function materialPinsForCoverage(Project $project): array
    {
        if (!config('smeta.pricing.project_pins_enabled')) {
            return [];
        }

        return ProjectMaterialPrice::query()->where('project_id', $project->id)->get()
            ->mapWithKeys(fn (ProjectMaterialPrice $pin) => [$pin->role . ':' . $pin->material_id => $pin->toPricingArray()])->all();
    }

    private function resolveEvidenceCoverage(RevisionRunItem $item, int $freshnessDays, int $userId, array $pins): array
    {
        if (in_array($item->cost_driver_type, CostDriverType::internalOnlyTypes(), true)) {
            $artifact = $item->evidenceArtifacts->first();

            return [
                'confirmed' => true,
                'reasons' => [],
                'source_url' => null,
                'material_id' => null,
                'price_history_id' => null,
                'evidence_date' => $artifact?->captured_at?->toIso8601String(),
                'has_screenshot' => false,
                'has_document' => false,
                'is_outdated' => false,
            ];
        }

        if ($item->cost_driver_type === CostDriverType::FACADE && $item->position) {
            return $this->resolveFacadeCoverage($item, $freshnessDays);
        }

        $wasReused = $item->reason_code === RevisionRunItem::REASON_FRESH_PINNED_OBSERVATION;
        if ($item->status === RevisionRunItem::STATUS_OK && !$wasReused) {
            return $this->resolveMaterialCoverage($item, $freshnessDays, $userId);
        }

        $pin = $pins[$item->cost_driver_type . ':' . $item->material_id] ?? [];

        $fresh = $this->freshPinnedMaterialCoverage($pin, (int) $item->material_id, $freshnessDays, $userId);
        if ($fresh) {
            return $fresh;
        }
        if ($wasReused) {
            return $this->coverageResult(false, ['outdated_price'], $item->source_url, (int) $item->material_id);
        }

        return $this->resolveMaterialCoverage($item, $freshnessDays, $userId);
    }

    private function freshPinnedMaterialCoverage(array $pin, int $materialId, int $freshnessDays, int $userId): ?array
    {
        if (($pin['source_kind'] ?? null) === ProjectMaterialPrice::SOURCE_OBSERVATION) {
            $sources = [[
                'source_kind' => ProjectMaterialPrice::SOURCE_OBSERVATION,
                'source_id' => $pin['material_price_history_id'],
                'source_price' => $pin['source_price'],
                'source_url' => $pin['source_url'],
            ]];
        } elseif (($pin['source_kind'] ?? null) === ProjectMaterialPrice::SOURCE_AGGREGATION) {
            $sources = array_filter($pin['sample_json']['sources'] ?? [], fn (array $source) => !empty($source['included']));
        } else {
            return null;
        }

        $histories = MaterialPriceHistory::visibleTo($userId)->where('material_id', $materialId)
            ->whereIn('id', array_column($sources, 'source_id'))->get()->keyBy('id');
        $coverage = null;
        foreach ($sources as $source) {
            $history = $histories->get($source['source_id']);
            $date = $history?->observed_at ?? $history?->valid_from;
            if ($source['source_kind'] !== ProjectMaterialPrice::SOURCE_OBSERVATION || !$date
                || $date->isFuture() || $date->lt(now()->subDays($freshnessDays))
                || abs((float) ($history->source_price ?? $history->price_per_unit) - (float) $source['source_price']) >= 0.00005) {
                return null;
            }

            $proof = $this->resolveMaterialProof($history, $userId);
            $url = $this->urlNormalizer->normalize($source['source_url'] ?? $history->source_url);
            if (!$url && !$proof['has_screenshot'] && !$proof['has_document']) {
                return null;
            }
            if (!$coverage || $date->toIso8601String() > $coverage['evidence_date']) {
                $coverage = $this->coverageResult(true, [], $url, $materialId, $history->id, $date->toIso8601String(),
                    $proof['has_screenshot'], $proof['has_document']) + ['reused_pinned_observation' => true];
            }
        }

        return $coverage;
    }

    private function resolveMaterialCoverage(RevisionRunItem $item, int $freshnessDays, int $userId): array
    {
        $material = $item->material
            ?: $item->projectFitting?->material
            ?: match ($item->cost_driver_type) {
                CostDriverType::PLATE => $item->position?->material,
                CostDriverType::EDGE => $item->position?->edgeMaterial,
                CostDriverType::FACADE => $item->position?->facadeMaterial,
                default => null,
            };

        if (!$material) {
            return $this->coverageResult(false, ['no_linked_material'], $item->source_url);
        }

        $latest = MaterialPriceHistory::visibleTo($userId)
            ->where('material_id', $material->id)
            ->orderByDesc('observed_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $sourceUrl = $this->urlNormalizer->normalize($item->source_url ?: $material->source_url ?: $latest?->source_url);
        $proof = $this->resolveMaterialProof($latest, $userId);
        $evidenceDate = $latest?->observed_at ?? $latest?->created_at;
        $isOutdated = $evidenceDate ? $evidenceDate->lt(now()->subDays($freshnessDays)) : true;
        $reasons = [];

        if (!$sourceUrl) {
            $reasons[] = 'no_source_url';
        }

        if (!$latest) {
            $reasons[] = 'no_evidence_record';
        } elseif ($isOutdated) {
            $reasons[] = 'outdated_price';
        }

        if (!$proof['has_screenshot'] && !$proof['has_document']) {
            $reasons[] = 'no_screenshot_or_document';
        }

        if (in_array($material->last_parse_status, ['failed', 'blocked'], true)) {
            $reasons[] = $material->last_parse_status === 'blocked'
                ? 'source_unavailable'
                : 'parse_failed';
        }

        $costComponent = $item->cost_driver_type ?: $this->costComponentForMaterialType($material->type);
        $freshRecord = $sourceUrl && $costComponent
            ? $this->materialConfirmationService->getFreshRecord($sourceUrl, $costComponent, $freshnessDays, $userId)
            : null;
        if ($freshRecord) {
            $recordProof = $this->resolveEvidenceRecordProof($freshRecord->id, $userId);
            $proof['has_screenshot'] = $proof['has_screenshot'] || $recordProof['has_screenshot'];
            $proof['has_document'] = $proof['has_document'] || $recordProof['has_document'];
            $evidenceDate = $freshRecord->observed_at ?? $freshRecord->created_at ?? $evidenceDate;
            $isOutdated = false;
            $reasons = array_values(array_diff($reasons, ['no_evidence_record', 'outdated_price', 'no_screenshot_or_document']));
        }

        $confirmed = $sourceUrl && ($proof['has_screenshot'] || $proof['has_document']) && !$isOutdated;

        return $this->coverageResult(
            $confirmed,
            $confirmed ? [] : array_values(array_unique($reasons ?: ['no_evidence_record'])),
            $sourceUrl,
            (int) $material->id,
            $latest?->id,
            $evidenceDate?->toIso8601String(),
            $proof['has_screenshot'],
            $proof['has_document'],
            $isOutdated,
        );
    }

    private function resolveFacadeCoverage(RevisionRunItem $item, int $freshnessDays): array
    {
        if (!$item->position) {
            return $this->coverageResult(false, ['no_linked_material'], $item->source_url);
        }

        $facade = $this->resolveFacadePriceEvidence($item->position, $item->material_id, $freshnessDays);

        return $this->coverageResult(
            $facade['confirmed'],
            $facade['confirmed'] ? [] : $facade['reasons'],
            $facade['source_url'],
            $item->material_id ?: $item->position->facade_material_id,
            null,
            $facade['evidence_date'],
            $facade['has_screenshot'],
            $facade['has_document'],
            $facade['is_outdated'],
        );
    }

    private function coverageResult(
        bool $confirmed,
        array $reasons,
        ?string $sourceUrl = null,
        ?int $materialId = null,
        ?int $priceHistoryId = null,
        ?string $evidenceDate = null,
        bool $hasScreenshot = false,
        bool $hasDocument = false,
        bool $isOutdated = false,
    ): array {
        return [
            'confirmed' => $confirmed,
            'reasons' => array_values(array_unique($reasons)),
            'source_url' => $sourceUrl,
            'material_id' => $materialId,
            'price_history_id' => $priceHistoryId,
            'evidence_date' => $evidenceDate,
            'has_screenshot' => $hasScreenshot,
            'has_document' => $hasDocument,
            'is_outdated' => $isOutdated,
        ];
    }

    private function resolveMaterialProof(?MaterialPriceHistory $history, int $userId): array
    {
        if (!$history) {
            return ['has_screenshot' => false, 'has_document' => false];
        }

        $hasScreenshot = !empty($history->screenshot_path) || !empty($history->snapshot_path);
        $hasDocument = false;

        if (!$hasScreenshot && $history->evidence_record_id) {
            $recordProof = $this->resolveEvidenceRecordProof((int) $history->evidence_record_id, $userId);
            $hasScreenshot = $recordProof['has_screenshot'];
            $hasDocument = $recordProof['has_document'];
        }

        if ($history->evidence_artifact_id) {
            $artifactProof = EvidenceAsset::query()
                ->where('evidence_artifact_id', $history->evidence_artifact_id)
                ->selectRaw("MAX(CASE WHEN asset_type = 'screenshot' THEN 1 ELSE 0 END) as has_screenshot")
                ->selectRaw("MAX(CASE WHEN asset_type = 'document' THEN 1 ELSE 0 END) as has_document")
                ->first();
            $hasScreenshot = $hasScreenshot || (bool) ($artifactProof?->has_screenshot ?? false);
            $hasDocument = $hasDocument || (bool) ($artifactProof?->has_document ?? false);
        }

        return ['has_screenshot' => $hasScreenshot, 'has_document' => $hasDocument];
    }

    private function resolveEvidenceRecordProof(int $recordId, int $userId): array
    {
        $assets = GenericEvidenceAsset::query()
            ->where('evidence_record_id', $recordId)
            ->whereHas('evidenceRecord', fn ($record) => $record->visibleForMaterialPricing($userId))
            ->pluck('asset_type');

        return [
            'has_screenshot' => $assets->contains('screenshot'),
            'has_document' => $assets->contains(fn ($type) => in_array($type, ['document', 'file'], true)),
        ];
    }

    private function costComponentForMaterialType(?string $materialType): ?string
    {
        return match ($materialType) {
            'plate' => CostDriverType::PLATE,
            'edge' => CostDriverType::EDGE,
            'facade' => CostDriverType::FACADE,
            'hardware' => CostDriverType::FITTING,
            default => null,
        };
    }

    private function resolveFreshnessDays(Project $project): int
    {
        return (int) ($project->price_confirmation_freshness_days ?: MaterialConfirmationService::DEFAULT_FRESHNESS_DAYS);
    }

    private function resolveFacadePriceEvidence(ProjectPosition $position, ?int $materialId, int $freshnessDays): array
    {
        $specificationId = (int) ($position->finished_product_specification_id ?? 0);
        if ($specificationId <= 0 && $this->finishedProductSnapshotReader->supports($position)) {
            $snapshot = $this->finishedProductSnapshotReader->read($position);
            $specificationId = (int) ($snapshot['reference_id'] ?? 0);
        }

        $query = FinishedProductPriceSource::query()
            ->with(['evidenceAssets' => function ($assets) {
                $assets->orderByDesc('captured_at')->orderByDesc('id');
            }])
            ->whereNotIn('status', [
                FinishedProductPriceSource::STATUS_INVALID,
                FinishedProductPriceSource::STATUS_SUPERSEDED,
            ]);

        if ($specificationId > 0) {
            $query->where('finished_product_specification_id', $specificationId);
        } elseif ($materialId || $position->facade_material_id) {
            $query->where('finished_product_material_id', $materialId ?: $position->facade_material_id);
        } else {
            return [
                'confirmed' => false,
                'reasons' => ['no_linked_material'],
                'source_url' => null,
                'evidence_date' => null,
                'has_screenshot' => false,
                'has_document' => false,
                'is_outdated' => false,
            ];
        }

        $source = $query->orderByDesc('effective_date')
            ->orderByDesc('captured_at')
            ->orderByDesc('id')
            ->first();

        if (!$source) {
            return [
                'confirmed' => false,
                'reasons' => ['no_evidence_record'],
                'source_url' => null,
                'evidence_date' => null,
                'has_screenshot' => false,
                'has_document' => false,
                'is_outdated' => false,
            ];
        }

        $asset = $source->evidenceAssets
            ->first(fn (FinishedProductPriceEvidenceAsset $candidate) => in_array($candidate->asset_type, [
                FinishedProductPriceEvidenceAsset::TYPE_SCREENSHOT,
                FinishedProductPriceEvidenceAsset::TYPE_IMAGE,
                FinishedProductPriceEvidenceAsset::TYPE_FILE,
                FinishedProductPriceEvidenceAsset::TYPE_LINK,
            ], true) && ($candidate->file_path || $candidate->source_url));
        $assetType = $asset?->asset_type;
        $hasScreenshot = in_array($assetType, [
            FinishedProductPriceEvidenceAsset::TYPE_SCREENSHOT,
            FinishedProductPriceEvidenceAsset::TYPE_IMAGE,
        ], true);
        $hasDocument = in_array($assetType, [
            FinishedProductPriceEvidenceAsset::TYPE_FILE,
            FinishedProductPriceEvidenceAsset::TYPE_LINK,
        ], true);
        $evidenceDate = $asset?->captured_at ?? $source->captured_at ?? $source->effective_date ?? $source->created_at;
        $isOutdated = $evidenceDate ? $evidenceDate->lt(now()->subDays($freshnessDays)) : true;
        $sourceUrl = $this->urlNormalizer->normalize($asset?->source_url ?: data_get($source->metadata, 'source_url'));
        $reasons = [];

        if (!$sourceUrl && !$asset?->file_path) {
            $reasons[] = 'no_source_url';
        }

        if (!$hasScreenshot && !$hasDocument) {
            $reasons[] = 'no_screenshot_or_document';
        }

        if ($isOutdated) {
            $reasons[] = $hasScreenshot ? 'outdated_screenshot' : 'outdated_price';
        }

        return [
            'confirmed' => ($hasScreenshot || $hasDocument) && !$isOutdated,
            'reasons' => array_values(array_unique($reasons)),
            'source_url' => $sourceUrl,
            'evidence_date' => $evidenceDate?->toIso8601String(),
            'has_screenshot' => $hasScreenshot,
            'has_document' => $hasDocument,
            'is_outdated' => $isOutdated,
        ];
    }

    private function collectReportItems(Project $project, array $report): array
    {
        $positions = $project->positions()
            ->where('kind', ProjectPosition::KIND_PANEL)
            ->with(['material', 'edgeMaterial', 'facadeMaterial'])
            ->get();

        $items = [];

        foreach ((array) ($report['plates'] ?? []) as $plate) {
            $materialId = (int) ($plate['id'] ?? 0);
            if ($materialId <= 0) {
                continue;
            }

            $position = $positions->first(fn(ProjectPosition $pos) => (int) $pos->material_id === $materialId);
            if (!$position) {
                continue;
            }

            $items['plate:' . $materialId] = [
                'project_position_id' => $position->id,
                'material_id' => $materialId,
                'source_url' => $plate['source_url'] ?? $position->material?->source_url,
                'price_pin' => $plate['price_pin'] ?? null,
                'cost_driver_type' => CostDriverType::PLATE,
                'evidence_subject_type' => 'project_position',
                'evidence_subject_id' => $position->id,
            ];
        }

        foreach ((array) ($report['edges'] ?? []) as $edge) {
            $materialId = (int) ($edge['id'] ?? 0);
            if ($materialId <= 0) {
                continue;
            }

            $position = $positions->first(fn(ProjectPosition $pos) => (int) $pos->edge_material_id === $materialId);
            if (!$position) {
                continue;
            }

            $items['edge:' . $materialId] = [
                'project_position_id' => $position->id,
                'project_fitting_id' => null,
                'material_id' => $materialId,
                'source_url' => $edge['source_url'] ?? $position->edgeMaterial?->source_url,
                'price_pin' => $edge['price_pin'] ?? null,
                'cost_driver_type' => CostDriverType::EDGE,
                'evidence_subject_type' => 'project_position',
                'evidence_subject_id' => $position->id,
            ];
        }

        $fittings = $project->fittings()->with('material')->get();
        foreach ($fittings as $fitting) {
            $material = $fitting->material;
            if (!$material) {
                continue;
            }

            $items['hardware_fitting:' . $fitting->id] = [
                'project_position_id' => null,
                'project_fitting_id' => $fitting->id,
                'material_id' => $material->id,
                'source_url' => $fitting->source_url ?: $material->source_url,
                'cost_driver_type' => CostDriverType::FITTING,
                'evidence_subject_type' => 'project_fitting',
                'evidence_subject_id' => $fitting->id,
            ];
        }

        // Facade materials — manual-only items (no auto-scraping)
        if (EvidenceFeatures::facadeEvidenceEnabled()) {
            $facadePositions = $project->positions()
                ->where('kind', ProjectPosition::KIND_FACADE)
                ->with(['facadeMaterial', 'finishedProductSpecification'])
                ->get();

            foreach ($facadePositions as $pos) {
                $snapshotFacade = $this->finishedProductSnapshotReader->supports($pos)
                    ? $this->finishedProductSnapshotReader->read($pos)
                    : null;
                $material = $pos->facadeMaterial;

                if ($snapshotFacade === null && !$material) {
                    continue;
                }

                $itemKey = $snapshotFacade !== null
                    ? ('facade:finished_product_specification:' . $snapshotFacade['reference_id'])
                    : ('facade:' . $material->id);

                if (isset($items[$itemKey])) {
                    continue;
                }

                $items[$itemKey] = [
                    'project_position_id' => $pos->id,
                    'project_fitting_id' => null,
                    'material_id' => $material?->id,
                    'source_url' => $material?->source_url,
                    'cost_driver_type' => CostDriverType::FACADE,
                    'evidence_subject_type' => 'project_position',
                    'evidence_subject_id' => $pos->id,
                    'initial_status' => RevisionRunItem::STATUS_NEEDS_MANUAL,
                    'initial_message' => $snapshotFacade !== null
                        ? 'Фасады: зафиксирована snapshot-цена, требуется ручное подтверждение источников'
                        : 'Фасады: только ручное подтверждение',
                ];
            }
        }

        // Operations — internal evidence, auto-closed at creation.
        // Dedup key uses operation_id. The report's aggregateOperationsForReport()
        // guarantees one OperationAggregateDto per unique (id, name, unit, price).
        // In practice each operation_id appears once because OperationPriceResolver
        // returns one price per operation. If that invariant ever breaks, the first
        // occurrence wins (matching existing facade dedup behaviour).
        if (EvidenceFeatures::operationsEvidenceEnabled()) {
            foreach ((array) ($report['operations'] ?? []) as $op) {
                $operationId = (int) ($op['id'] ?? 0);
                if ($operationId <= 0) {
                    continue;
                }

                if (isset($items['operation:' . $operationId])) {
                    continue;
                }

                $items['operation:' . $operationId] = [
                    'project_position_id' => null,
                    'project_fitting_id' => null,
                    'material_id' => null,
                    'source_url' => null,
                    'cost_driver_type' => CostDriverType::OPERATION,
                    'evidence_subject_type' => 'operation',
                    'evidence_subject_id' => $operationId,
                    'initial_status' => RevisionRunItem::STATUS_OK,
                    'initial_message' => 'Внутренний источник: прайс-лист поставщика',
                    // Transient metadata for EvidenceArtifact creation in start();
                    // not stored in revision_run_items.
                    '_operation_price' => (float) ($op['cost_per_unit'] ?? 0),
                    '_operation_name' => $op['name'] ?? '',
                    '_operation_unit' => $op['unit'] ?? '',
                ];
            }
        }

        // Labor works — internal evidence, auto-closed at creation.
        // One item per ProjectLaborWork row. The rate (₽/hour) comes from
        // the project's profile rate or normohour_rate fallback.
        if (EvidenceFeatures::laborWorkEvidenceEnabled()) {
            foreach ((array) ($report['labor_works'] ?? []) as $lw) {
                $lwId = (int) ($lw['id'] ?? 0);
                if ($lwId <= 0) {
                    continue;
                }

                if (isset($items['labor_work:' . $lwId])) {
                    continue;
                }

                $items['labor_work:' . $lwId] = [
                    'project_position_id' => null,
                    'project_fitting_id' => null,
                    'material_id' => null,
                    'source_url' => null,
                    'cost_driver_type' => CostDriverType::LABOR_WORK,
                    'evidence_subject_type' => 'project_labor_work',
                    'evidence_subject_id' => $lwId,
                    'initial_status' => RevisionRunItem::STATUS_OK,
                    'initial_message' => 'Внутренний источник: расчёт ставки нормо-часа',
                    // Transient metadata for EvidenceArtifact creation in start();
                    // not stored in revision_run_items.
                    '_labor_rate' => (float) ($lw['rate_per_hour'] ?? 0),
                    '_labor_title' => $lw['title'] ?? '',
                    '_labor_unit' => 'н/ч',
                ];
            }
        }

        // Expenses — user-declared costs, auto-closed at creation.
        // One item per Expense row. The amount comes from the user's input.
        // ExpenseDto maps Expense.name → 'type' and Expense.amount → 'cost'.
        if (EvidenceFeatures::expensesEvidenceEnabled()) {
            foreach ((array) ($report['expenses'] ?? []) as $exp) {
                $expId = (int) ($exp['id'] ?? 0);
                if ($expId <= 0) {
                    continue;
                }

                if (isset($items['expense:' . $expId])) {
                    continue;
                }

                $items['expense:' . $expId] = [
                    'project_position_id' => null,
                    'project_fitting_id' => null,
                    'material_id' => null,
                    'source_url' => null,
                    'cost_driver_type' => CostDriverType::EXPENSE,
                    'evidence_subject_type' => 'expense',
                    'evidence_subject_id' => $expId,
                    'initial_status' => RevisionRunItem::STATUS_OK,
                    'initial_message' => 'Пользовательский расход: сумма задана вручную',
                    // Transient metadata for EvidenceArtifact creation in start();
                    // not stored in revision_run_items.
                    '_expense_amount' => (float) ($exp['cost'] ?? 0),
                    '_expense_name' => $exp['type'] ?? '',
                ];
            }
        }

        return array_values($items);
    }
}
