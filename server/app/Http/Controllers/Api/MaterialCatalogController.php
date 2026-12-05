<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AddPriceObservationRequest;
use App\Http\Requests\ParseByUrlRequest;
use App\Http\Requests\StoreCatalogMaterialRequest;
use App\Models\Material;
use App\Models\MaterialPriceHistory;
use App\Models\GenericEvidenceAsset;
use App\Models\UserMaterialLibrary;
use App\Models\UserSettings;
use App\Services\DomainParseService;
use App\Services\Material\EdgeMaterialNormalizer;
use App\Services\MaterialDeduplicationService;
use App\Services\MaterialParseService;
use App\Services\TrustScoreService;
use App\Services\UrlNormalizer;
use App\Services\MaterialConfirmationService;
use App\Services\PriceUnitConversionService;
use App\Services\Storage\ObjectStorage;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MaterialCatalogController extends Controller
{
    protected MaterialParseService $parseService;
    protected TrustScoreService $trustScoreService;
    protected MaterialDeduplicationService $dedupService;
    protected DomainParseService $domainParseService;
    protected UrlNormalizer $urlNormalizer;
    protected MaterialConfirmationService $confirmationService;
    protected EdgeMaterialNormalizer $edgeMaterialNormalizer;
    protected PriceUnitConversionService $priceUnitConversionService;

    public function __construct(
        MaterialParseService $parseService,
        TrustScoreService $trustScoreService,
        MaterialDeduplicationService $dedupService,
        DomainParseService $domainParseService,
        UrlNormalizer $urlNormalizer,
        MaterialConfirmationService $confirmationService,
        EdgeMaterialNormalizer $edgeMaterialNormalizer,
        PriceUnitConversionService $priceUnitConversionService
    ) {
        $this->parseService = $parseService;
        $this->trustScoreService = $trustScoreService;
        $this->dedupService = $dedupService;
        $this->domainParseService = $domainParseService;
        $this->urlNormalizer = $urlNormalizer;
        $this->confirmationService = $confirmationService;
        $this->edgeMaterialNormalizer = $edgeMaterialNormalizer;
        $this->priceUnitConversionService = $priceUnitConversionService;
    }

    // ========================================================================
    // CATALOG BROWSE
    // ========================================================================

    /**
     * GET /api/materials/catalog
     *
     * Browse catalog with mode switching:
     *   mode=my        -> materials owned by the authenticated user
     *   mode=public    -> public catalog enforced server-side:
     *                     explicit public/curated, admin-owned, or system parser materials
     *
     * Filters: type, region_id, trust_level, recent_days, search
     */
    public function catalog(Request $request): JsonResponse
    {
        $user = auth()->user();
        $mode = $this->normalizeCatalogMode((string) $request->input('mode', 'my'));
        $type = $request->input('type');
        $regionId = $request->input('region_id');
        $trustLevel = $request->input('trust_level');
        $recentDays = $request->input('recent_days');
        $search = $request->input('search');
        $perPage = min($request->input('per_page', 50), 200);

        // Default region from user settings
        if (!$regionId && $user) {
            $settings = UserSettings::where('user_id', $user->id)->first();
            if ($settings) {
                $regionId = $settings->region_id;
            }
        }

        $query = Material::where('is_active', true);

        switch ($mode) {
            case 'public':
                $query->inPublicCatalog();
                break;

            case 'my':
            default:
                $query->where('user_id', $user->id);
                break;
        }

        // Filters
        if ($type) {
            $query->where('type', $type);
        }
        if ($trustLevel) {
            $query->where('trust_level', $trustLevel);
        }
        if ($search) {
            $searchNorm = Material::normalizeSearchName($search);
            $query->where(function ($q) use ($searchNorm, $search) {
                $q->where('search_name', 'LIKE', "%{$searchNorm}%")
                  ->orWhere('article', 'LIKE', "%{$search}%")
                  ->orWhere('name', 'LIKE', "%{$search}%");
            });
        }

        // Eager load latest price per region
        $materials = $query->orderByDesc('updated_at')->paginate($perPage);

        // Attach latest price for region + library status
        $materialIds = $materials->pluck('id')->toArray();

        // Get latest observations per material for the selected region
        $latestPrices = $this->getLatestPricesForRegion($materialIds, $regionId);

        // Get library statuses for current user
        $libraryStatuses = [];
        if ($user) {
            $libraryStatuses = UserMaterialLibrary::where('user_id', $user->id)
                ->whereIn('material_id', $materialIds)
                ->pluck('pinned', 'material_id')
                ->toArray();
        }

        // Filter by recent_days (post-query since it depends on observations)
        $items = $materials->getCollection()->map(function ($material) use ($latestPrices, $libraryStatuses, $recentDays) {
            $latestPrice = $latestPrices[$material->id] ?? null;

            // Skip if recent_days filter active and no recent price
            if ($recentDays && $latestPrice) {
                $observedAt = $latestPrice->observed_at ?? $latestPrice->created_at;
                if ($observedAt && $observedAt->lt(now()->subDays((int) $recentDays))) {
                    return null;
                }
            }

            return [
                'id' => $material->id,
                'name' => $material->name,
                'article' => $material->article,
                'type' => $material->type,
                'unit' => $material->unit,
                'price_per_unit' => $material->price_per_unit,
                'min_order_qty' => $material->min_order_qty,
                'order_step' => $material->order_step,
                'source_url' => $material->source_url,
                'visibility' => $material->visibility,
                'trust_score' => $material->trust_score,
                'trust_level' => $material->trust_level,
                'data_origin' => $material->data_origin,
                'user_id' => $material->user_id,
                'region_id' => $material->region_id,
                'is_active' => $material->is_active,
                'created_at' => $material->created_at,
                'updated_at' => $material->updated_at,
                'price_checked_at' => $material->price_checked_at,
                // Dimension fields
                'length_mm' => $material->length_mm,
                'width_mm' => $material->width_mm,
                'thickness_mm' => $material->thickness_mm,
                'facade_thickness_mm' => $material->facade_thickness_mm,
                // Enrichment
                'latest_price' => $latestPrice ? [
                    'price_per_unit' => $latestPrice->price_per_unit,
                    'observed_at' => $latestPrice->observed_at,
                    'source_url' => $latestPrice->source_url,
                    'region_id' => $latestPrice->region_id,
                    'is_verified' => $latestPrice->is_verified,
                    'currency' => $latestPrice->currency,
                ] : null,
                'in_library' => array_key_exists($material->id, $libraryStatuses),
                'pinned' => $libraryStatuses[$material->id] ?? false,
                // Facade fields (if applicable)
                'facade_class' => $material->facade_class,
                'metadata' => $material->metadata,
            ];
        })->filter()->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $materials->currentPage(),
                'last_page' => $materials->lastPage(),
                'per_page' => $materials->perPage(),
                'total' => $materials->total(),
                'mode' => $mode,
                'region_id' => $regionId,
            ],
        ]);
    }

    // ========================================================================
    // CHECK DOMAIN SUPPORT
    // ========================================================================

    /**
     * POST /api/materials/check-domain
     *
     * Check if we have parsing selectors/rules for a given domain.
     * Returns whether auto-parsing is supported and detected material type.
     */
    public function checkDomain(Request $request): JsonResponse
    {
        $request->validate([
            'url' => 'required|url|max:2048',
        ]);

        $url = $request->input('url');
        $userId = auth()->id();

        $domainCheck = $this->domainParseService->checkDomainSupport($url, $userId);

        // Auto-detect material type from URL
        $detectedType = DomainParseService::detectMaterialType(null, $url);

        return response()->json([
            'supported' => $domainCheck['supported'],
            'source' => $domainCheck['source'], // 'chrome_ext', 'system', 'parser_config', null
            'detected_type' => $detectedType,
            'has_selectors' => !empty($domainCheck['selectors']),
            'selector_fields' => $domainCheck['selectors'] ? array_keys($domainCheck['selectors']) : [],
        ]);
    }

    // ========================================================================
    // PARSE BY URL
    // ========================================================================

    /**
     * POST /api/materials/parse-by-url
     *
     * Parse material data from a URL.
     * Returns extracted fields + duplicate candidates + parse_session_id.
     */
    public function parseByUrl(ParseByUrlRequest $request): JsonResponse
    {
        $user = auth()->user();
        $regionId = $request->input('region_id');

        // Default region from user settings
        if (!$regionId && $user) {
            $settings = UserSettings::where('user_id', $user->id)->first();
            $regionId = $settings?->region_id;
        }

        $result = $this->parseService->parseByUrl(
            $request->input('url'),
            $request->input('type'),
            $regionId
        );

        return response()->json($result);
    }

    // ========================================================================
    // STORE (catalog-aware)
    // ========================================================================

    /**
     * POST /api/materials/catalog
     *
     * Create material via catalog flow (with observation + library entry).
     */
    public function store(StoreCatalogMaterialRequest $request): JsonResponse
    {
        $user = auth()->user();
        $validated = $request->validated();

        // Default region from user settings
        $regionId = $validated['observation_region_id'] ?? $validated['region_id'] ?? null;
        if (!$regionId) {
            $settings = UserSettings::where('user_id', $user->id)->first();
            $regionId = $settings?->region_id;
        }

        // Build material data
        $materialData = collect($validated)->only([
            'name', 'article', 'type', 'unit', 'price_per_unit', 'source_url',
            'min_order_qty', 'order_step',
            'thickness', 'waste_factor', 'length_mm', 'width_mm', 'thickness_mm',
            'material_tag', 'region_id', 'visibility', 'metadata', 'operation_ids',
            'facade_class', 'facade_base_type', 'facade_thickness_mm', 'facade_covering',
            'facade_cover_type', 'facade_collection', 'facade_price_group_label',
            'facade_decor_label', 'facade_article_optional',
        ])->toArray();

        $materialData['data_origin'] = $validated['data_origin'] ?? Material::ORIGIN_MANUAL;
        // article is NOT NULL in DB; treat omitted/null as empty string
        $materialData['article'] = $materialData['article'] ?? '';
        // Remove nulls for optional fields so DB column defaults apply (e.g. waste_factor = 1.00)
        $materialData = array_filter($materialData, fn($v) => $v !== null);

        if (($materialData['type'] ?? null) === Material::TYPE_EDGE) {
            $materialData = $this->edgeMaterialNormalizer->normalize($materialData);
        }

        // Build observation data
        $observationData = [
            'price_per_unit' => $validated['price_per_unit'],
            'source_url' => $validated['source_url'],
            'region_id' => $regionId,
            'source_type' => $validated['observation_source_type'] ?? 'manual',
            'screenshot_path' => $validated['screenshot_path'] ?? null,
            'snapshot_path' => $validated['snapshot_path'] ?? null,
            'storage_disk' => $this->smetaStorageDiskForPaths($validated['screenshot_path'] ?? null, $validated['snapshot_path'] ?? null),
            'currency' => 'RUB',
        ];

        $material = $this->parseService->createMaterialWithObservation(
            $materialData,
            $observationData,
            $user->id,
            $validated['parse_session_id'] ?? null
        );
        if ($material->user_id === $user->id) {
            $material->fill(array_intersect_key($materialData, array_flip(['min_order_qty', 'order_step'])));
            if ($material->isDirty()) {
                $material->save();
            }
        }

        // Auto-add to user library
        UserMaterialLibrary::firstOrCreate([
            'user_id' => $user->id,
            'material_id' => $material->id,
        ]);

        Log::info('MaterialCatalog.store', ['material_id' => $material->id, 'user_id' => $user->id]);

        return response()->json($material, 201);
    }

    // ========================================================================
    // SHOW DETAIL
    // ========================================================================

    /**
     * GET /api/materials/catalog/{id}?project_id=N
     *
     * Get detailed material info with trust score breakdown.
     * Optional project_id allows project-specific freshness threshold.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $material = Material::find($id);
        abort_unless($material && Gate::allows('viewCatalog', $material), 404);

        // Get observations
        $observations = MaterialPriceHistory::where('material_id', $material->id)
            ->visibleTo($request->user()->id)
            ->orderByDesc('observed_at')
            ->get();

        $sharedObservations = $observations->where('visibility', MaterialPriceHistory::VISIBILITY_SHARED)->values();
        $trustBreakdown = $this->computeTrustBreakdown($material, $sharedObservations);

        // Latest price
        $latestObs = $sharedObservations->first();

        return response()->json([
            'material' => [
                'id' => $material->id,
                'name' => $material->name,
                'article' => $material->article,
                'type' => $material->type,
                'unit' => $material->unit,
                'price_per_unit' => $material->price_per_unit,
                'min_order_qty' => $material->min_order_qty,
                'order_step' => $material->order_step,
                'source_url' => $material->source_url,
                'visibility' => $material->visibility,
                'trust_score' => $material->trust_score,
                'trust_level' => $material->trust_level,
                'data_origin' => $material->data_origin,
                'user_id' => $material->user_id,
                'region_id' => $material->region_id,
                'is_active' => $material->is_active,
                'thickness' => $material->thickness,
                'thickness_mm' => $material->thickness_mm,
                'length_mm' => $material->length_mm,
                'width_mm' => $material->width_mm,
                'waste_factor' => $material->waste_factor,
                'material_tag' => $material->material_tag,
                'created_at' => $material->created_at,
                'updated_at' => $material->updated_at,
                'price_checked_at' => $material->price_checked_at,
                'last_parsed_at' => $material->last_parsed_at,
                'last_parse_status' => $material->last_parse_status,
                'last_parse_error' => $material->last_parse_error,
                'metadata' => $material->metadata,
                'latest_price' => $latestObs ? [
                    'price_per_unit' => $latestObs->price_per_unit,
                    'observed_at' => $latestObs->observed_at,
                    'source_url' => $latestObs->source_url,
                    'is_verified' => $latestObs->is_verified,
                    'currency' => $latestObs->currency,
                ] : null,
                'observation_count' => $observations->count(),
            ],
            'trust_breakdown' => $trustBreakdown,
            'latest_screenshot' => $this->resolveLatestScreenshot($observations),
            'confirmation_state' => $this->resolveConfirmationState($material, $request),
        ]);
    }

    /**
     * Source-of-truth rule for material proof screenshot.
     *
     * Priority:
     *  1. MaterialPriceHistory.screenshot_path on the latest observation (set by
     *     one-click bridge, manual upload, or parser)
     *  2. GenericEvidenceAsset via evidence_record_id on the latest observation
     *  3. null — no proof screenshot available
     *
     * The returned URL resolves through an authenticated S1-backed file route.
     */
    protected function resolveLatestScreenshot($observations): ?array
    {
        foreach ($observations as $obs) {
            // Priority 1: direct screenshot_path on the observation
            if (!empty($obs->screenshot_path)) {
                $isImage = $this->isImagePath($obs->screenshot_path);
                return [
                    'url'         => url("/api/material-price-histories/{$obs->id}/screenshot?type=screenshot"),
                    'path'        => null,
                    'is_image'    => $isImage,
                    'source'      => $obs->source_type ?? 'unknown',
                    'captured_at' => ($obs->observed_at ?? $obs->created_at)?->toIso8601String(),
                    'exists'      => app(ObjectStorage::class)->exists($obs->storage_disk ?: 'public', $obs->screenshot_path),
                ];
            }

            // Priority 1b: snapshot_path (legacy parser path)
            if (!empty($obs->snapshot_path)) {
                $isImage = $this->isImagePath($obs->snapshot_path);
                return [
                    'url'         => url("/api/material-price-histories/{$obs->id}/screenshot?type=snapshot"),
                    'path'        => null,
                    'is_image'    => $isImage,
                    'source'      => $obs->source_type ?? 'unknown',
                    'captured_at' => ($obs->observed_at ?? $obs->created_at)?->toIso8601String(),
                    'exists'      => app(ObjectStorage::class)->exists($obs->storage_disk ?: 'public', $obs->snapshot_path),
                ];
            }

            // Priority 2: generic evidence asset via evidence_record_id
            if ($obs->evidence_record_id) {
                $asset = GenericEvidenceAsset::where('evidence_record_id', $obs->evidence_record_id)
                    ->where('asset_type', 'screenshot')
                    ->first();
                if ($asset && !empty($asset->file_path)) {
                    $isImage = $this->isImagePath($asset->file_path);
                    return [
                        'url'         => url("/api/generic-evidence-assets/{$asset->id}/file"),
                        'path'        => null,
                        'is_image'    => $isImage,
                        'source'      => $obs->source_type ?? 'chrome_ext',
                        'captured_at' => ($obs->observed_at ?? $obs->created_at)?->toIso8601String(),
                        'exists'      => app(ObjectStorage::class)->exists($asset->storage_disk ?: 'public', $asset->file_path),
                    ];
                }
            }
        }

        return null;
    }

    public function screenshot(Request $request, int $historyId, ObjectStorage $storage)
    {
        $history = MaterialPriceHistory::with('material')->visibleTo($request->user()->id)->find($historyId);
        $material = $history?->material;

        abort_unless($material && Gate::allows('viewCatalog', $material), 404);
        if (!$history->isPrivate() && $material->user_id && (int) $material->user_id !== (int) $request->user()->id) {
            abort(403, 'Доступ запрещен');
        }

        $field = $request->query('type') === 'snapshot' ? 'snapshot_path' : 'screenshot_path';
        $path = $history->{$field};
        abort_unless($path, 404);

        $response = $storage->downloadResponse(
            $history->storage_disk ?: 'public',
            $path,
            'material-' . $material->id . '-history-' . $history->id . '-' . $field . '.' . (pathinfo($path, PATHINFO_EXTENSION) ?: 'bin'),
            $this->isImagePath($path) ? 'image/' . (pathinfo($path, PATHINFO_EXTENSION) === 'jpg' ? 'jpeg' : pathinfo($path, PATHINFO_EXTENSION)) : null,
            true,
        );
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function isImagePath(string $path): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
    }

    private function smetaStorageDiskForPaths(?string $screenshotPath, ?string $snapshotPath): ?string
    {
        foreach ([$screenshotPath, $snapshotPath] as $path) {
            if (is_string($path) && str_starts_with($path, ObjectStorage::PREFIX . '/')) {
                return ObjectStorage::DISK;
            }
        }

        return null;
    }

    private const MATERIAL_TYPE_TO_COST_COMPONENT = [
        'plate'    => 'plate',
        'edge'     => 'edge',
        'facade'   => 'facade',
        'hardware' => 'fitting',
    ];

    /**
     * Resolve price confirmation freshness state for a material.
     *
     * Uses project-specific freshness threshold when project_id is provided.
     * Returns 'not_applicable' state instead of null when conditions are unmet.
     */
    protected function resolveConfirmationState(Material $material, ?Request $request = null): array
    {
        $costComponent = self::MATERIAL_TYPE_TO_COST_COMPONENT[$material->type] ?? null;

        if (!$costComponent) {
            return self::notApplicableState('type_unmapped');
        }

        if (empty($material->source_url)) {
            return self::notApplicableState('no_source_url');
        }

        // Resolve freshness threshold: project setting → default
        $freshnessDays = MaterialConfirmationService::DEFAULT_FRESHNESS_DAYS;
        if ($request) {
            $projectId = $request->input('project_id');
            if ($projectId) {
                $project = \App\Models\Project::find($projectId);
                if ($project && $project->price_confirmation_freshness_days) {
                    $freshnessDays = (int) $project->price_confirmation_freshness_days;
                }
            }
        }

        return $this->confirmationService->evaluate(
            $material->source_url,
            $costComponent,
            $freshnessDays,
        );
    }

    private static function notApplicableState(string $reason): array
    {
        return [
            'state' => 'not_applicable',
            'reason' => $reason,
            'confirmed_at' => null,
            'days_ago' => null,
            'record_id' => null,
        ];
    }

    /**
     * Compute trust score breakdown for display.
     */
    protected function computeTrustBreakdown(Material $material, $observations): array
    {
        $breakdown = [];

        // +40: at least 1 verified observation within 30 days
        $recentVerified = $observations->filter(fn($o) =>
            $o->is_verified && $o->observed_at && $o->observed_at->gte(now()->subDays(30))
        );
        $breakdown[] = [
            'label' => 'Верифицированная цена (30 дней)',
            'points' => $recentVerified->isNotEmpty() ? 40 : 0,
            'max' => 40,
            'met' => $recentVerified->isNotEmpty(),
            'description' => 'Хотя бы 1 подтверждённое наблюдение цены за последние 30 дней',
        ];

        // +20: >=2 independent domains
        $recentObs = $observations->filter(fn($o) =>
            $o->observed_at && $o->observed_at->gte(now()->subDays(60)) && $o->source_url
        );
        $domains = $recentObs->map(fn($o) => parse_url($o->source_url, PHP_URL_HOST))->filter()->unique();
        $breakdown[] = [
            'label' => 'Независимые источники',
            'points' => $domains->count() >= 2 ? 20 : 0,
            'max' => 20,
            'met' => $domains->count() >= 2,
            'description' => "Нужно ≥2 разных домена за 60 дней (сейчас: {$domains->count()})",
        ];

        // +15: complete data + non-manual origin
        $hasCompleteData = !empty($material->name) && !empty($material->article)
            && !empty($material->unit) && !empty($material->type);
        $hasVerifiedOrigin = $material->data_origin !== Material::ORIGIN_MANUAL
            || $observations->where('is_verified', true)->isNotEmpty();
        $met = $hasCompleteData && $hasVerifiedOrigin;
        $breakdown[] = [
            'label' => 'Полнота данных',
            'points' => $met ? 15 : 0,
            'max' => 15,
            'met' => $met,
            'description' => 'Заполнены: название, артикул, ед. изм., тип + источник не ручной',
        ];

        // +10: snapshot — aligned with resolveLatestScreenshot source-of-truth rule
        $latestObs = $observations->first();
        $hasSnapshot = $latestObs && ($latestObs->snapshot_path || $latestObs->screenshot_path);
        if (!$hasSnapshot && $latestObs && $latestObs->evidence_record_id) {
            $hasSnapshot = GenericEvidenceAsset::where('evidence_record_id', $latestObs->evidence_record_id)
                ->where('asset_type', 'screenshot')
                ->exists();
        }
        $breakdown[] = [
            'label' => 'Скриншот/снимок страницы',
            'points' => $hasSnapshot ? 10 : 0,
            'max' => 10,
            'met' => (bool) $hasSnapshot,
            'description' => 'Последнее наблюдение имеет прикреплённый скриншот',
        ];

        // -25: parse fail streak
        $meta = $material->metadata ?? [];
        $failStreak = $meta['parse_fail_streak'] ?? 0;
        $hasFails = in_array($material->last_parse_status, [Material::PARSE_FAILED, Material::PARSE_BLOCKED])
            && $failStreak >= 3;
        $breakdown[] = [
            'label' => 'Ошибки парсинга',
            'points' => $hasFails ? -25 : 0,
            'max' => 0,
            'met' => !$hasFails,
            'description' => $hasFails
                ? "Серия неудачных парсингов: {$failStreak} подряд"
                : 'Нет серии ошибок парсинга',
        ];

        // -20: stale price
        $isStale = false;
        if ($latestObs) {
            $observedAt = $latestObs->observed_at ?? $latestObs->created_at;
            $isStale = $observedAt && $observedAt->lt(now()->subDays(90));
        } else {
            $isStale = true;
        }
        $breakdown[] = [
            'label' => 'Актуальность цены',
            'points' => $isStale ? -20 : 0,
            'max' => 0,
            'met' => !$isStale,
            'description' => $isStale
                ? 'Последняя цена старше 90 дней (или нет наблюдений)'
                : 'Цена актуальна (менее 90 дней)',
        ];

        return $breakdown;
    }

    // ========================================================================
    // UPDATE MATERIAL
    // ========================================================================

    /**
     * PUT /api/materials/catalog/{id}
     *
     * Update material parameters (owner or curator only).
     */
    public function updateMaterial(Request $request, int $id): JsonResponse
    {
        $material = Material::findOrFail($id);
        $user = auth()->user();

        if ($material->user_id !== $user->id && $material->curator_user_id !== $user->id) {
            return response()->json(['error' => 'Нет прав на редактирование'], 403);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:500',
            'article' => 'nullable|string|max:255',
            'type' => 'sometimes|required|string|in:plate,edge,facade,hardware',
            'unit' => 'sometimes|required|string|max:20',
            'min_order_qty' => Material::ORDER_QUANTITY_RULE,
            'order_step' => Material::ORDER_QUANTITY_RULE,
            'source_url' => 'nullable|url|max:2048',
            'visibility' => 'nullable|string|in:private,public,curated',
            'thickness_mm' => 'nullable|numeric|min:0|max:999',
            'length_mm' => 'nullable|integer|min:0|max:99999',
            'width_mm' => 'nullable|integer|min:0|max:99999',
            'waste_factor' => 'nullable|numeric|min:0|max:1',
            'material_tag' => 'nullable|string|max:100',
            'region_id' => 'nullable|integer|exists:regions,id',
        ]);

        // Update thickness decimal from thickness_mm
        if (array_key_exists('thickness_mm', $validated)) {
            $validated['thickness'] = $validated['thickness_mm'] ? round($validated['thickness_mm'], 2) : null;
        }

        $effectiveType = $validated['type'] ?? $material->type;
        if (!in_array($effectiveType, [Material::TYPE_EDGE, Material::TYPE_HARDWARE], true)) {
            foreach (['min_order_qty', 'order_step'] as $field) {
                if (isset($validated[$field])) {
                    throw ValidationException::withMessages([$field => 'Условия закупки задаются для кромки и фурнитуры.']);
                }
                if ($material->{$field} !== null) {
                    $validated[$field] = null;
                }
            }
        }
        if ($effectiveType === Material::TYPE_EDGE) {
            $normalized = $this->edgeMaterialNormalizer->normalize(array_merge(
                $material->only(['name', 'article', 'type', 'length_mm', 'width_mm', 'thickness', 'thickness_mm']),
                $validated,
                ['type' => $effectiveType]
            ));

            foreach (['length_mm', 'width_mm', 'thickness', 'thickness_mm'] as $field) {
                $validated[$field] = $normalized[$field] ?? null;
            }
        }

        // DB constraint safety: waste_factor cannot be NULL on some environments.
        if (array_key_exists('waste_factor', $validated)) {
            $validated['waste_factor'] = $validated['waste_factor'] === null
                ? (float) ($material->waste_factor ?? 1.0)
                : (float) $validated['waste_factor'];
        } elseif (($validated['type'] ?? $material->type) === Material::TYPE_PLATE && $material->waste_factor === null) {
            // Keep plate materials valid even in legacy inconsistent records.
            $validated['waste_factor'] = 1.0;
        }

        // Keep compatibility with environments where not all catalog migrations are applied.
        $validated = $this->filterUpdatableMaterialAttributes($validated);

        if (($validated['visibility'] ?? null) === Material::VISIBILITY_CURATED
            && !$this->materialVisibilitySupportsCurated()) {
            // Graceful fallback for legacy enum('private','public') schemas.
            $validated['visibility'] = Material::VISIBILITY_PUBLIC;
        }

        try {
            $material->update($validated);

            // Recalculate trust only if corresponding columns exist.
            if (Schema::hasColumn('materials', 'trust_score') && Schema::hasColumn('materials', 'trust_level')) {
                $this->trustScoreService->recalculate($material);
            }
        } catch (QueryException $e) {
            Log::error('MaterialCatalog.updateMaterial failed', [
                'material_id' => $id,
                'user_id' => $user->id,
                'payload_keys' => array_keys($validated),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => 'Не удалось сохранить материал из-за несовместимости схемы БД.',
                'message' => 'Проверьте, что на сервере применены миграции каталога материалов.',
            ], 422);
        }

        return response()->json([
            'message' => 'Материал обновлён',
            'material' => $material->fresh(),
        ]);
    }

    // ========================================================================
    // REFRESH (re-parse)
    // ========================================================================

    /**
     * POST /api/materials/{id}/refresh
     *
     * Re-parse material from its source URL.
     */
    public function refresh(Request $request, int $id): JsonResponse
    {
        $material = Material::findOrFail($id);
        $user = auth()->user();

        // Preserve the existing owner/curator refresh permissions.
        if ($material->user_id !== $user->id && $material->curator_user_id !== $user->id) {
            return response()->json(['error' => 'Нет прав на обновление'], 403);
        }

        $regionId = $request->input('region_id');
        if (!$regionId) {
            $settings = UserSettings::where('user_id', $user->id)->first();
            $regionId = $settings?->region_id;
        }

        $result = $this->parseService->refreshMaterial($material, $regionId);

        return response()->json($result);
    }

    // ========================================================================
    // PRICE OBSERVATIONS
    // ========================================================================

    /**
     * GET /api/materials/{id}/price-observations
     *
     * List price observations for a material, filterable by region.
     */
    public function priceObservations(Request $request, int $id): JsonResponse
    {
        $material = Material::find($id);
        abort_unless($material && Gate::allows('view', $material), 404);
        $regionId = $request->input('region_id');

        $query = MaterialPriceHistory::where('material_id', $id)
            ->visibleTo($request->user()->id)
            ->orderByDesc('observed_at');

        if ($regionId) {
            $query->where(function ($q) use ($regionId) {
                $q->where('region_id', $regionId)
                  ->orWhereNull('region_id');
            });
        }

        $observations = $query->get()->map(function ($obs) use ($material) {
            return [
                'id' => $obs->id,
                'price_per_unit' => $obs->price_per_unit,
                'source_price' => $obs->source_price ?? $obs->price_per_unit,
                'source_unit' => $obs->source_unit ?? $material->unit,
                'conversion_factor' => $obs->conversion_factor,
                'source_url' => $obs->source_url,
                'observed_at' => $obs->observed_at,
                'valid_from' => $obs->valid_from,
                'region_id' => $obs->region_id,
                'source_type' => $obs->source_type,
                'visibility' => $obs->visibility,
                'observed_by_user_id' => $obs->observed_by_user_id,
                'is_verified' => $obs->is_verified,
                'currency' => $obs->currency,
                'availability' => $obs->availability,
                'screenshot_url' => $obs->screenshot_path ? url("/api/material-price-histories/{$obs->id}/screenshot?type=screenshot") : null,
                'snapshot_url' => $obs->snapshot_path ? url("/api/material-price-histories/{$obs->id}/screenshot?type=snapshot") : null,
                'created_at' => $obs->created_at,
            ];
        });

        return response()->json([
            'material_id' => $id,
            'observations' => $observations,
        ]);
    }

    /**
     * POST /api/materials/{id}/price-observations
     *
     * Add a manual price observation to an existing material.
     */
    public function addPriceObservation(AddPriceObservationRequest $request): JsonResponse
    {
        $material = $request->material();
        $user = auth()->user();
        $validated = $request->validated();

        // Default region
        $regionId = $validated['region_id'] ?? null;
        if (!$regionId) {
            $settings = UserSettings::where('user_id', $user->id)->first();
            $regionId = $settings?->region_id;
        }

        $sourceUnit = $validated['source_unit'] ?? $material->unit;

        $observation = DB::transaction(function () use ($material, $user, $validated, $regionId, $sourceUnit) {
            $material = Material::query()->lockForUpdate()->findOrFail($material->id);
            $conversion = $this->priceUnitConversionService->convert($material, $validated['price_per_unit'], $sourceUnit);
            $storedPrice = $conversion['ok'] ? $conversion['price_per_calc_unit'] : $validated['price_per_unit'];
            $shared = $user->can('updatePrice', $material);
            abort_unless($shared || $user->can('view', $material), 403);

            $screenshot = $validated['screenshot_path'] ?? null;
            $snapshot = $validated['snapshot_path'] ?? null;
            if (!$shared && ($screenshot !== null || $snapshot !== null)) {
                throw ValidationException::withMessages([
                    'screenshot_path' => 'Для личного наблюдения используйте загрузку подтверждения через расширение.',
                ]);
            }

            $sourceType = $shared ? ($validated['source_type'] ?? MaterialPriceHistory::SOURCE_MANUAL) : MaterialPriceHistory::SOURCE_MANUAL;
            $normalizedUrl = $this->urlNormalizer->normalize($validated['source_url']);
            $observation = MaterialPriceHistory::create([
                'material_id' => $material->id,
                'observed_by_user_id' => $user->id,
                'visibility' => $shared ? MaterialPriceHistory::VISIBILITY_SHARED : MaterialPriceHistory::VISIBILITY_PRIVATE,
                'version' => $material->version,
                'price_per_unit' => $storedPrice,
                'source_price' => $validated['price_per_unit'],
                'source_unit' => $sourceUnit,
                'conversion_factor' => $conversion['ok'] ? $conversion['conversion_factor'] : null,
                'source_url' => $normalizedUrl,
                'raw_source_url' => $validated['source_url'],
                'normalized_source_url' => $normalizedUrl,
                'valid_from' => now()->toDateString(),
                'observed_at' => now(),
                'region_id' => $regionId,
                'source_type' => $sourceType,
                'is_verified' => $sourceType !== MaterialPriceHistory::SOURCE_MANUAL,
                'true_score' => $this->resolveTrueScore($sourceType),
                'currency' => $validated['currency'] ?? 'RUB',
                'availability' => $validated['availability'] ?? null,
                'screenshot_path' => $screenshot,
                'snapshot_path' => $snapshot,
                'storage_disk' => $this->smetaStorageDiskForPaths($screenshot, $snapshot),
            ]);

            if ($shared && $conversion['ok']) {
                $material->update([
                    'price_per_unit' => $storedPrice,
                    'price_checked_at' => now(),
                ]);
                $this->trustScoreService->recalculate($material);
            }

            return $observation;
        });

        Log::info('MaterialCatalog.addPriceObservation', [
            'material_id' => $material->id,
            'observation_id' => $observation->id,
            'user_id' => $user->id,
        ]);

        return response()->json($observation, 201);
    }

    private function resolveTrueScore(string $sourceType): int
    {
        return match ($sourceType) {
            MaterialPriceHistory::SOURCE_MANUAL => 0,
            MaterialPriceHistory::SOURCE_WEB => 100,
            MaterialPriceHistory::SOURCE_CHROME_EXT => 80,
            MaterialPriceHistory::SOURCE_PRICE_LIST => 80,
            default => 100,
        };
    }

    /**
     * Remove attributes that are absent in the current materials table schema.
     */
    private function filterUpdatableMaterialAttributes(array $attributes): array
    {
        if (empty($attributes)) {
            return [];
        }

        $columns = array_flip(Schema::getColumnListing('materials'));

        return array_filter(
            $attributes,
            static fn($_value, $key) => isset($columns[$key]),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Detect whether materials.visibility enum supports the curated value.
     */
    private function materialVisibilitySupportsCurated(): bool
    {
        if (!Schema::hasColumn('materials', 'visibility')) {
            return false;
        }

        try {
            $column = DB::selectOne("SHOW COLUMNS FROM `materials` LIKE 'visibility'");
            $type = mb_strtolower((string) ($column->Type ?? ''));

            if ($type === '') {
                // If type cannot be detected, do not block updates.
                return true;
            }

            return str_contains($type, "'curated'");
        } catch (\Throwable $e) {
            Log::warning('Unable to inspect materials.visibility enum', [
                'error' => $e->getMessage(),
            ]);

            // Non-MySQL or restricted SHOW COLUMNS permissions.
            return true;
        }
    }

    // ========================================================================
    // USER LIBRARY
    // ========================================================================

    /**
     * POST /api/materials/{id}/library
     *
     * Add material to user's personal library.
     */
    public function addToLibrary(Request $request, int $id): JsonResponse
    {
        $material = Material::findOrFail($id);
        $user = auth()->user();

        if (Gate::denies('viewCatalog', $material)) {
            return response()->json(['error' => 'Материал недоступен'], 403);
        }

        $entry = UserMaterialLibrary::firstOrCreate(
            ['user_id' => $user->id, 'material_id' => $material->id],
            [
                'preferred_region_id' => $request->input('preferred_region_id'),
                'notes' => $request->input('notes'),
            ]
        );

        return response()->json([
            'message' => 'Материал добавлен в библиотеку',
            'entry' => $entry,
        ]);
    }

    /**
     * DELETE /api/materials/{id}/library
     *
     * Remove material from user's library.
     */
    public function removeFromLibrary(int $id): JsonResponse
    {
        $user = auth()->user();

        $deleted = UserMaterialLibrary::where('user_id', $user->id)
            ->where('material_id', $id)
            ->delete();

        return response()->json([
            'message' => $deleted ? 'Удалено из библиотеки' : 'Не найдено в библиотеке',
        ]);
    }

    /**
     * PATCH /api/materials/{id}/library
     *
     * Toggle pin / update notes in user's library entry.
     */
    public function updateLibraryEntry(Request $request, int $id): JsonResponse
    {
        $user = auth()->user();

        $entry = UserMaterialLibrary::where('user_id', $user->id)
            ->where('material_id', $id)
            ->firstOrFail();

        $entry->update($request->only(['pinned', 'notes', 'preferred_region_id', 'preferred_price_source_url']));

        return response()->json($entry);
    }

    // ========================================================================
    // MERGE (admin/curator)
    // ========================================================================

    /**
     * POST /api/materials/merge
     *
     * Merge duplicate material into primary.
     * Only available to owner/curator/admin.
     */
    public function merge(Request $request): JsonResponse
    {
        $request->validate([
            'primary_id' => 'required|integer|exists:materials,id',
            'duplicate_id' => 'required|integer|exists:materials,id|different:primary_id',
        ]);

        $primary = Material::findOrFail($request->input('primary_id'));
        $duplicate = Material::findOrFail($request->input('duplicate_id'));

        if (Gate::denies('updatePrice', $primary) || Gate::denies('updatePrice', $duplicate)) {
            return response()->json(['error' => 'Нет прав на слияние'], 403);
        }

        try {
            $result = $this->dedupService->merge(
                $request->input('primary_id'),
                $request->input('duplicate_id')
            );

            $this->trustScoreService->recalculate($result);

            return response()->json([
                'message' => 'Материалы объединены',
                'material' => $result,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    // ========================================================================
    // TRUST SCORE
    // ========================================================================

    /**
     * POST /api/materials/{id}/recalculate-trust
     *
     * Force recalculate trust score for a material.
     */
    public function recalculateTrust(int $id): JsonResponse
    {
        $material = Material::findOrFail($id);
        Gate::authorize('recalculateTrust', $material);

        $material = $this->trustScoreService->recalculate($material);

        return response()->json([
            'trust_score' => $material->trust_score,
            'trust_level' => $material->trust_level,
        ]);
    }

    // ========================================================================
    // HELPERS
    // ========================================================================

    /**
     * Get latest price observation per material for a given region.
     *
     * @return array  [material_id => MaterialPriceHistory]
     */
    protected function getLatestPricesForRegion(array $materialIds, ?int $regionId): array
    {
        if (empty($materialIds)) return [];

        $query = MaterialPriceHistory::whereIn('material_id', $materialIds)->shared();

        if ($regionId) {
            // Prefer region-specific, fallback to region=null
            $query->where(function ($q) use ($regionId) {
                $q->where('region_id', $regionId)
                  ->orWhereNull('region_id');
            });
        }

        $observations = $query->orderByDesc('observed_at')->get();

        // Group by material_id, take first (latest) per material
        $result = [];
        foreach ($observations as $obs) {
            if (!isset($result[$obs->material_id])) {
                $result[$obs->material_id] = $obs;
            }
        }

        return $result;
    }

    private function normalizeCatalogMode(string $mode): string
    {
        // Backward compatibility for older clients; frontend sends only my/public.
        if ($mode === 'own') {
            return 'my';
        }

        return in_array($mode, ['my', 'public'], true) ? $mode : 'my';
    }
}
