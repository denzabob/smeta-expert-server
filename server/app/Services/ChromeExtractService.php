<?php

namespace App\Services;

use App\Models\ChromeExtLog;
use App\Models\Material;
use App\Models\MaterialPriceHistory;
use App\Models\ParserSupplierCollectProfile;
use App\Models\User;
use App\Models\UserMaterialLibrary;
use App\Services\Material\EdgeMaterialNormalizer;
use App\Services\MaterialTypes\MaterialTypeDetectionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ChromeExtractService
{
    public function __construct(
        private readonly MaterialDimensionParser $dimensionParser,
        private readonly MaterialTypeDetectionService $materialTypeDetection,
        private readonly EdgeMaterialNormalizer $edgeMaterialNormalizer
    ) {
    }

    /**
     * UTM and tracking query parameters to strip from URLs.
     */
    private const TRACKING_PARAMS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term',
        'yclid', 'gclid', 'fbclid', 'etext', 'ybaip', 'pm_source',
        'callibri', '_openstat', 'from', 'rs', 'rec',
    ];

    /**
     * Strip tracking/UTM parameters from URL and ensure it fits the DB column.
     */
    public static function cleanUrl(?string $url): ?string
    {
        if (!$url) return null;

        $parsed = parse_url($url);
        if (!$parsed || empty($parsed['host'])) return mb_substr($url, 0, 2048);

        // Clean query string
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $params);
            foreach (self::TRACKING_PARAMS as $p) {
                unset($params[$p]);
            }
            $parsed['query'] = !empty($params) ? http_build_query($params) : null;
        }

        // Rebuild URL
        $clean = ($parsed['scheme'] ?? 'https') . '://' . $parsed['host'];
        if (!empty($parsed['port'])) $clean .= ':' . $parsed['port'];
        $clean .= $parsed['path'] ?? '/';
        if (!empty($parsed['query'])) $clean .= '?' . $parsed['query'];
        return mb_substr($clean, 0, 2048);
    }

    /**
     * Allowed unit values and their aliases mapping.
     */
    public const UNIT_MAP = [
        // Exact
        'м²'    => 'м²',
        'м.п.'  => 'м.п.',
        'шт'    => 'шт',
        'шт.'   => 'шт',
        'м кв'  => 'м²',
        'м кв.' => 'м²',
        'кв.м'  => 'м²',
        'кв.м.' => 'м²',
        'кв м'  => 'м²',
        'м2'    => 'м²',
        'м.п'   => 'м.п.',
        'мп'    => 'м.п.',
        'м.пог' => 'м.п.',
        'м.пог.'=> 'м.п.',
        'пог.м' => 'м.п.',
        'пог.м.'=> 'м.п.',
        'пог м' => 'м.п.',
        'штука' => 'шт',
        'штук'  => 'шт',
        'шт'    => 'шт',
        'пара'  => 'шт',
        'компл' => 'шт',
        'компл.'=> 'шт',
        'комплект' => 'шт',
        'набор' => 'шт',
        'упак'  => 'шт',
        'упак.' => 'шт',
        'упаковка' => 'шт',
        'лист'  => 'шт',
        'рулон' => 'шт',
    ];

    public const VALID_UNITS = ['м²', 'м.п.', 'шт'];

    public function resolveMaterialType(
        string $title,
        ?string $url = null,
        ?string $source = null,
        ?string $existingType = null
    ): array {
        return $this->materialTypeDetection->resolve(
            title: $title,
            url: $url,
            source: $source,
            existingType: $existingType
        );
    }

    public static function unitForMaterialType(string $materialType): string
    {
        return MaterialTypeDetectionService::unitForType($materialType);
    }

    public function resolveDimensions(
        string $title,
        string $materialType,
        array $extractedFields = [],
        ?string $source = null,
        bool $logFailed = false
    ): array {
        if ($materialType === 'hardware') {
            return [
                'length_mm' => null,
                'width_mm' => null,
                'thickness_mm' => null,
                'parse_result' => null,
            ];
        }

        $manualLength = $this->toNullableFloat($extractedFields['length'] ?? null);
        $manualWidth = $this->toNullableFloat($extractedFields['width'] ?? null);
        $manualThickness = $this->toNullableFloat($extractedFields['thickness'] ?? null);

        $parsed = $this->dimensionParser->parse(
            rawText: $title,
            materialType: $materialType,
            source: $source ?? 'chrome_ext',
            options: ['log_failed' => $logFailed]
        );

        $resolved = $this->dimensionParser->mergeWithManual(
            parsed: $parsed,
            manualLengthMm: $manualLength,
            manualWidthMm: $manualWidth,
            manualThicknessMm: $materialType === 'plate' ? $manualThickness : null,
            requireLengthWidth: in_array($materialType, ['plate', 'edge'], true)
        );

        if ($materialType === 'edge') {
            return [
                'length_mm' => $resolved->lengthMm !== null ? (int) round($resolved->lengthMm) : null,
                'width_mm' => $resolved->widthMm !== null ? round($resolved->widthMm, 2) : null,
                'thickness_mm' => null,
                'parse_result' => $resolved,
            ];
        }

        return [
            'length_mm' => $resolved->lengthMm !== null ? (int) round($resolved->lengthMm) : null,
            'width_mm' => $resolved->widthMm !== null ? (int) round($resolved->widthMm) : null,
            'thickness_mm' => $resolved->thicknessMm !== null ? round($resolved->thicknessMm, 2) : null,
            'parse_result' => $resolved,
        ];
    }

    private function toNullableFloat(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }

        $clean = trim((string) $value);
        if ($clean === '') {
            return null;
        }

        $clean = str_replace(',', '.', $clean);
        if (!is_numeric($clean)) {
            return null;
        }

        return (float) $clean;
    }

    /**
     * Normalize unit value to standard form.
     */
    public static function normalizeUnit(?string $raw): ?string
    {
        if (!$raw) return null;
        $raw = mb_strtolower(trim($raw), 'UTF-8');
        return self::UNIT_MAP[$raw] ?? null;
    }

    /**
     * Parse price string to decimal number.
     * Handles: "1 234.56", "1234,56", "1 234,56 ₽", "от 1234 руб", etc.
     */
    public static function parsePrice(?string $raw): ?float
    {
        if (!$raw) return null;

        // Remove currency symbols and text
        $cleaned = preg_replace('/[₽$€¥£]/', '', $raw);
        $cleaned = preg_replace('/\b(руб|рублей|рубля|р|rub|usd|eur|RUB)\b\.?/ui', '', $cleaned);
        $cleaned = preg_replace('/\b(от|до|от\s+|до\s+|цена|price|за\s+шт|\/шт|\/м2|\/м\.п\.)\b/ui', '', $cleaned);
        $cleaned = trim($cleaned);

        // Handle thousand separators: "1 234.56" or "1 234,56"
        // If both , and . exist: figure out which is decimal
        if (preg_match('/^[\d\s]+[,.][\d]{1,2}$/', $cleaned)) {
            // Last separator is decimal
            $cleaned = preg_replace('/\s/', '', $cleaned);
            $cleaned = str_replace(',', '.', $cleaned);
        } else {
            // Remove spaces (thousand separators)
            $cleaned = preg_replace('/\s/', '', $cleaned);
            // Replace comma with dot
            $cleaned = str_replace(',', '.', $cleaned);
            // If multiple dots, keep only last as decimal
            $dotCount = substr_count($cleaned, '.');
            if ($dotCount > 1) {
                $parts = explode('.', $cleaned);
                $decimal = array_pop($parts);
                $cleaned = implode('', $parts) . '.' . $decimal;
            }
        }

        // Extract number
        if (preg_match('/(\d+\.?\d*)/', $cleaned, $m)) {
            $val = (float) $m[1];
            return $val > 0 ? $val : null;
        }

        return null;
    }

    /**
     * Parse currency from raw price string.
     */
    public static function parseCurrency(?string $raw): string
    {
        if (!$raw) return 'RUB';

        if (preg_match('/[$]|usd/ui', $raw)) return 'USD';
        if (preg_match('/[€]|eur/ui', $raw)) return 'EUR';
        // Default Russian
        return 'RUB';
    }

    /**
     * Extract domain from URL.
     */
    public static function extractDomain(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) return null;
        return preg_replace('/^www\./', '', strtolower($host));
    }

    /**
     * Find matching template for a URL.
     */
    public function findTemplate(string $url, ?int $userId = null): ?ParserSupplierCollectProfile
    {
        $domain = self::extractDomain($url);
        if (!$domain) return null;

        // Try user-specific templates first, then system defaults
        $query = ParserSupplierCollectProfile::where('supplier_name', $domain)
            ->where('source', 'chrome_ext')
            ->where('status', 'active')
            ->where(function ($q) use ($userId) {
                $q->where('user_id', $userId)
                    ->orWhere('visibility', 'public')
                    ->orWhereNull('user_id');
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$userId ?? 0])
            ->orderByDesc('is_default')
            ->orderByDesc('version');

        $templates = $query->get();

        foreach ($templates as $template) {
            if ($this->matchesUrlPattern($url, $template->url_patterns)) {
                return $template;
            }
        }

        // Fallback: any template for this domain
        return $templates->first();
    }

    /**
     * Check if URL matches any of the template's patterns.
     */
    protected function matchesUrlPattern(string $url, ?array $patterns): bool
    {
        if (empty($patterns)) return true; // No patterns = matches all on this domain

        foreach ($patterns as $pattern) {
            if (isset($pattern['regex'])) {
                if (preg_match('/' . str_replace('/', '\/', $pattern['regex']) . '/i', $url)) {
                    return true;
                }
            }
            if (isset($pattern['path_contains'])) {
                if (str_contains($url, $pattern['path_contains'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Validate extracted fields. Returns array of errors.
     *
     * @param array $fields Extracted fields (title, price, article, thickness, length, width)
     * @param string|null $url Source URL (used for edge detection)
     */
    public function validateExtractedFields(
        array $fields,
        ?string $url = null,
        ?array $resolvedDimensions = null,
        ?array $typeResolution = null
    ): array
    {
        $errors = [];

        // Title required
        if (empty($fields['title'])) {
            $errors[] = 'Название материала обязательно';
        }

        // Price must parse to number
        if (!empty($fields['price'])) {
            $price = self::parsePrice($fields['price']);
            if ($price === null) {
                $errors[] = 'Цена не распознана как число: ' . $fields['price'];
            }
        } else {
            $errors[] = 'Цена обязательна';
        }

        $title = trim($fields['title'] ?? '');
        $typeResolution = $typeResolution
            ?? $this->resolveMaterialType($title, $url, 'chrome_ext_validate');
        $materialType = $typeResolution['resolved_type'] ?? Material::TYPE_HARDWARE;

        $resolvedDimensions = $resolvedDimensions
            ?? $this->resolveDimensions($title, $materialType, $fields, 'chrome_ext_validate', false);

        if ($materialType === Material::TYPE_PLATE) {
            $hasThickness = $resolvedDimensions['thickness_mm'] !== null;
            $hasLength = $resolvedDimensions['length_mm'] !== null;
            $hasWidth = $resolvedDimensions['width_mm'] !== null;

            if (!$hasThickness) {
                $errors[] = 'Толщина не указана и не распознана из названия';
            }
            if (!$hasLength || !$hasWidth) {
                $errors[] = 'Размеры (длина × ширина) не указаны и не распознаны из названия';
            }
        }
        // Edge and hardware: dimensions are optional — no validation errors for them

        return $errors;
    }

    /**
     * Determine trust level for extracted data.
     *
     * @param string|null $url Source URL (used for edge/hardware type detection)
     */
    public function determineTrustLevel(
        array $fields,
        array $errors,
        array $dataSources = [],
        ?string $url = null,
        ?array $resolvedDimensions = null,
        ?array $typeResolution = null
    ): array
    {
        if (!empty($errors)) {
            return [
                'is_verified' => false,
                'trust_level' => Material::TRUST_UNVERIFIED,
            ];
        }

        $hasTitle = !empty($fields['title']);
        $hasPrice = !empty($fields['price']);
        $hasArticle = !empty($fields['article']);

        $title = trim($fields['title'] ?? '');
        $typeResolution = $typeResolution
            ?? $this->resolveMaterialType($title, $url, 'chrome_ext_validate');
        $materialType = $typeResolution['resolved_type'] ?? Material::TYPE_HARDWARE;
        $resolvedDimensions = $resolvedDimensions
            ?? $this->resolveDimensions($title, $materialType, $fields, 'chrome_ext_validate', false);

        // For hardware: dimensions are not needed for trust
        // For edge: only edge dims (length, width) matter
        // For plate: all 3 dims needed
        $hasDims = false;
        if ($materialType === Material::TYPE_EDGE) {
            $hasDims = $resolvedDimensions['length_mm'] !== null && $resolvedDimensions['width_mm'] !== null;
        } elseif ($materialType === Material::TYPE_PLATE) {
            $hasDims = $resolvedDimensions['thickness_mm'] !== null
                && $resolvedDimensions['length_mm'] !== null
                && $resolvedDimensions['width_mm'] !== null;
        } else {
            // Hardware/facade/fitting-like types don't require dimensions for trust baseline.
            $hasDims = true;
        }

        // Check if any dimension was manually entered (not from auto/capture/schema)
        $dimFields = ['thickness', 'length', 'width'];
        $hasManualDims = false;
        if (!empty($dataSources)) {
            foreach ($dimFields as $df) {
                if (!empty($fields[$df]) && ($dataSources[$df] ?? '') === 'manual') {
                    $hasManualDims = true;
                    break;
                }
            }
        }

        // Full auto-collected data: VERIFIED
        // If dims are manually entered, cap at PARTIAL (manual dims don't elevate trust)
        if ($hasTitle && $hasPrice && $hasDims && $hasArticle && !$hasManualDims) {
            return [
                'is_verified' => true,
                'trust_level' => Material::TRUST_VERIFIED,
            ];
        }

        if ($hasTitle && $hasPrice && $hasDims) {
            return [
                'is_verified' => false,
                'trust_level' => Material::TRUST_PARTIAL,
            ];
        }

        if ($hasTitle && $hasPrice) {
            return [
                'is_verified' => false,
                'trust_level' => Material::TRUST_PARTIAL,
            ];
        }

        return [
            'is_verified' => false,
            'trust_level' => Material::TRUST_UNVERIFIED,
        ];
    }

    /**
     * Create or update material from chrome extension extracted data.
     *
     * @return array{material: Material, observation: MaterialPriceHistory, is_new: bool, dedup_match: ?string}
     */
    public function createOrUpdateMaterial(
        int $userId,
        string $url,
        array $extractedFields,
        ?int $regionId = null,
        ?int $templateId = null,
        array $dataSources = []
    ): array {
        $domain = self::extractDomain($url);
        $title = trim($extractedFields['title'] ?? '');
        $typeResolution = $this->resolveMaterialType($title, $url, 'chrome_ext_create');
        $materialType = $typeResolution['resolved_type'] ?? Material::TYPE_HARDWARE;
        $resolvedDimensions = $this->resolveDimensions(
            title: $title,
            materialType: $materialType,
            extractedFields: $extractedFields,
            source: 'chrome_ext_create',
            logFailed: true
        );

        $errors = $this->validateExtractedFields($extractedFields, $url, $resolvedDimensions, $typeResolution);
        $trustInfo = $this->determineTrustLevel($extractedFields, $errors, $dataSources, $url, $resolvedDimensions, $typeResolution);

        $article = trim($extractedFields['article'] ?? '');
        $price = self::parsePrice($extractedFields['price'] ?? null);
        $currency = self::parseCurrency($extractedFields['price'] ?? null);

        $unit = self::unitForMaterialType($materialType);

        if ($materialType === Material::TYPE_EDGE) {
            $normalizedEdge = $this->edgeMaterialNormalizer->normalize([
                'type' => Material::TYPE_EDGE,
                'name' => $title,
                'article' => $article,
                'length_mm' => $resolvedDimensions['length_mm'],
                'width_mm' => $resolvedDimensions['width_mm'],
                'thickness' => $this->toNullableFloat($extractedFields['thickness'] ?? null),
                'thickness_mm' => null,
            ]);

            $lengthMm = $normalizedEdge['length_mm'] ?? null;
            $widthMm = $normalizedEdge['width_mm'] ?? null;
            $thicknessMm = $normalizedEdge['thickness_mm'] ?? null;
            $thicknessDecimal = $normalizedEdge['thickness'] ?? null;
        } elseif ($materialType === Material::TYPE_HARDWARE) {
            $thicknessMm = null;
            $lengthMm = null;
            $widthMm = null;
            $thicknessDecimal = null;
        } else {
            $thicknessMm = $resolvedDimensions['thickness_mm'] !== null
                ? (int) round((float) $resolvedDimensions['thickness_mm'])
                : null;
            $lengthMm = $resolvedDimensions['length_mm'];
            $widthMm = $resolvedDimensions['width_mm'];
            $thicknessDecimal = $thicknessMm ? round($thicknessMm, 2) : null;
        }

        // If critical errors and no price, log and fail
        if (!$title || $price === null) {
            $this->logAction($userId, $url, $domain, 'extract', 'failed', $extractedFields, $errors, $templateId);
            return [
                'material' => null,
                'observation' => null,
                'is_new' => false,
                'dedup_match' => null,
                'errors' => $errors,
                'status' => 'failed',
            ];
        }

        // Deduplication
        $dedupService = new MaterialDeduplicationService();
        $normalizedUrl = MaterialDeduplicationService::normalizeUrl($url);
        $cleanedUrl = self::cleanUrl($url);
        $actor = User::findOrFail($userId);
        $candidates = $dedupService->findDuplicates($url, $article, $title, $unit, $materialType, $actor);

        return DB::transaction(function () use (
            $userId, $url, $normalizedUrl, $cleanedUrl, $domain, $title, $article, $unit, $price, $currency,
            $thicknessMm, $lengthMm, $widthMm, $thicknessDecimal, $materialType,
            $regionId, $templateId, $trustInfo, $extractedFields, $errors, $dataSources,
            $candidates, $typeResolution, $actor
        ) {
            // Check for high-confidence match
            $matches = $candidates->where('confidence', 'high');
            $highMatch = $matches->first(fn ($candidate) => $actor->can('updatePrice', $candidate['material'])) ?? $matches->first();
            $material = $highMatch ? Material::query()->lockForUpdate()->find($highMatch['material']->id) : null;
            if ($material && !$actor->canAny(['updatePrice', 'view'], $material)) {
                $material = null;
            }

            $isNew = $material === null;
            $dedupMatch = $material ? $highMatch['reason'] : null;
            $privateObservation = $material && !$actor->can('updatePrice', $material);
            $effectiveTypeResolution = $typeResolution;

            if ($material && !$privateObservation) {
                $existingType = trim((string) ($material->type ?? ''));
                $resolvedTypeForRecord = $materialType;
                $resolvedUnitForRecord = $unit;

                if ($existingType !== '' && $existingType !== $materialType) {
                    $effectiveTypeResolution = $this->resolveMaterialType($title, $url, 'chrome_ext_update', $existingType);
                    $resolvedTypeForRecord = $existingType;
                    $resolvedUnitForRecord = $material->unit ?: self::unitForMaterialType($existingType);
                } elseif ($existingType !== '') {
                    $resolvedTypeForRecord = $existingType;
                    $resolvedUnitForRecord = $material->unit ?: self::unitForMaterialType($existingType);
                }

                // Update fields if they improve the record
                if ($article && !$material->article) {
                    $material->article = $article;
                }
                if ($normalizedUrl && !$material->source_url) {
                    $material->source_url = $cleanedUrl ?: $normalizedUrl;
                }

                // Update dimensions if provided
                if ($resolvedTypeForRecord === Material::TYPE_EDGE) {
                    $material->length_mm = $lengthMm ?? $material->length_mm;
                    $material->width_mm = null;
                    $material->thickness = $thicknessDecimal ?? $material->thickness;
                    $material->thickness_mm = $thicknessMm;
                } else {
                    if ($thicknessMm && !$material->thickness_mm) {
                        $material->thickness_mm = $thicknessMm;
                        $material->thickness = $thicknessDecimal;
                    }
                    if ($lengthMm && !$material->length_mm) {
                        $material->length_mm = $lengthMm;
                    }
                    if ($widthMm && !$material->width_mm) {
                        $material->width_mm = $widthMm;
                    }
                }

                if ($material->type === null || trim((string) $material->type) === '') {
                    $material->type = $resolvedTypeForRecord;
                }

                $material->unit = $resolvedUnitForRecord;
                $material->price_per_unit = $price;
                $material->price_checked_at = now();
                $material->last_parsed_at = now();
                $material->last_parse_status = Material::PARSE_OK;
                $material->data_origin = Material::ORIGIN_CHROME_EXT;

                $meta = is_array($material->metadata) ? $material->metadata : [];
                if (!empty($dataSources)) {
                    $meta['field_sources'] = $dataSources;
                }
                $meta['material_type_resolution'] = $effectiveTypeResolution;
                $material->metadata = $meta;

                $material->save();
            } elseif ($isNew) {
                $meta = [];
                if (!empty($dataSources)) {
                    $meta['field_sources'] = $dataSources;
                }
                $meta['material_type_resolution'] = $effectiveTypeResolution;

                // Create new material
                $material = Material::create([
                    'user_id' => $userId,
                    'origin' => 'parser',
                    'name' => $title,
                    'article' => $article,
                    'type' => $materialType,
                    'unit' => $unit,
                    'price_per_unit' => $price,
                    'source_url' => $cleanedUrl ?: ($normalizedUrl ?? $url),
                    'thickness' => $thicknessDecimal,
                    'thickness_mm' => $thicknessMm,
                    'length_mm' => $lengthMm,
                    'width_mm' => $widthMm,
                    'is_active' => true,
                    'version' => 1,
                    'data_origin' => Material::ORIGIN_CHROME_EXT,
                    'trust_level' => $trustInfo['trust_level'],
                    'trust_score' => $trustInfo['is_verified'] ? 70 : 30,
                    'last_parsed_at' => now(),
                    'last_parse_status' => Material::PARSE_OK,
                    'region_id' => $regionId,
                    'visibility' => Material::VISIBILITY_PRIVATE,
                    'price_checked_at' => now(),
                    'metadata' => $meta,
                ]);
            }

            // Create observation (price history entry)
            $sourceUnit = $unit ?: $material->unit;
            $unitConversion = app(PriceUnitConversionService::class)->convert($material, $price, $sourceUnit);
            $observation = MaterialPriceHistory::create([
                'material_id' => $material->id,
                'observed_by_user_id' => $userId,
                'visibility' => $privateObservation ? MaterialPriceHistory::VISIBILITY_PRIVATE : MaterialPriceHistory::VISIBILITY_SHARED,
                'version' => $material->version ?? 1,
                'valid_from' => now()->toDateString(),
                'price_per_unit' => $unitConversion['ok'] ? $unitConversion['price_per_calc_unit'] : $price,
                'source_price' => $price,
                'source_unit' => $sourceUnit,
                'conversion_factor' => $unitConversion['ok'] ? $unitConversion['conversion_factor'] : null,
                'source_url' => $cleanedUrl ?: $url,
                'raw_source_url' => $url,
                'normalized_source_url' => $cleanedUrl ?: $normalizedUrl ?: $url,
                'region_id' => $regionId,
                'observed_at' => now(),
                'source_type' => MaterialPriceHistory::SOURCE_CHROME_EXT,
                'is_verified' => $trustInfo['is_verified'],
                'true_score' => 80,
                'currency' => $currency,
            ]);

            // Add to user's library
            UserMaterialLibrary::firstOrCreate(
                ['user_id' => $userId, 'material_id' => $material->id],
                ['preferred_region_id' => $regionId]
            );

            // Log success
            $status = empty($errors) ? 'success' : 'partial';
            $this->logAction($userId, $url, $domain, 'extract', $status, $extractedFields, $errors, $templateId, $material->id);

            return [
                'material' => $material->fresh(),
                'observation' => $observation,
                'is_new' => $isNew,
                'dedup_match' => $dedupMatch,
                'errors' => $errors,
                'status' => $status,
                'type_resolution' => $effectiveTypeResolution,
            ];
        });
    }

    /**
     * Save or update a chrome extension template.
     */
    public function saveTemplate(
        int $userId,
        string $domain,
        string $name,
        array $selectors,
        ?array $urlPatterns = null,
        ?array $extractionRules = null,
        ?array $validationRules = null,
        ?array $testCase = null,
        bool $isDefault = false
    ): ParserSupplierCollectProfile {
        // Check for existing template with same name + domain + user
        $existing = ParserSupplierCollectProfile::where('supplier_name', $domain)
            ->where('user_id', $userId)
            ->where('name', $name)
            ->first();

        if ($existing) {
            // Increment version
            $existing->selectors = $selectors;
            $existing->url_patterns = $urlPatterns;
            $existing->extraction_rules = $extractionRules;
            $existing->validation_rules = $validationRules;
            $existing->test_case = $testCase;
            $existing->version = $existing->version + 1;

            // Build config_override from selectors for backward compatibility
            $existing->config_override = $this->buildConfigOverride($selectors, $urlPatterns, $extractionRules);
            $existing->save();

            $this->logAction($userId, $domain, $domain, 'save_template', 'success', [
                'template_id' => $existing->id,
                'version' => $existing->version,
            ]);

            return $existing;
        }

        // Reset other defaults if this is default
        if ($isDefault) {
            ParserSupplierCollectProfile::where('supplier_name', $domain)
                ->where('user_id', $userId)
                ->update(['is_default' => false]);
        }

        $profile = ParserSupplierCollectProfile::create([
            'supplier_name' => $domain,
            'name' => $name,
            'user_id' => $userId,
            'selectors' => $selectors,
            'url_patterns' => $urlPatterns,
            'extraction_rules' => $extractionRules,
            'validation_rules' => $validationRules,
            'test_case' => $testCase,
            'config_override' => $this->buildConfigOverride($selectors, $urlPatterns, $extractionRules),
            'is_default' => $isDefault,
            'source' => 'chrome_ext',
            'visibility' => 'private',
            'status' => 'active',
            'version' => 1,
        ]);

        $this->logAction($userId, $domain, $domain, 'save_template', 'success', [
            'template_id' => $profile->id,
            'version' => 1,
        ]);

        return $profile;
    }

    /**
     * Build config_override JSON for backward compatibility with parser system.
     */
    protected function buildConfigOverride(array $selectors, ?array $urlPatterns, ?array $extractionRules): array
    {
        return [
            'source' => 'chrome_ext',
            'selectors' => $selectors,
            'url_patterns' => $urlPatterns ?? [],
            'extraction_rules' => $extractionRules ?? [],
        ];
    }

    /**
     * Log chrome extension action.
     */
    protected function logAction(
        int $userId,
        string $url,
        ?string $domain,
        string $action,
        string $status,
        ?array $extractedFields = null,
        ?array $errors = null,
        ?int $templateId = null,
        ?int $materialId = null
    ): void {
        try {
            ChromeExtLog::create([
                'user_id' => $userId,
                'url' => mb_substr($url, 0, 2048),
                'domain' => $domain ?? self::extractDomain($url) ?? 'unknown',
                'action' => $action,
                'status' => $status,
                'extracted_fields' => $extractedFields,
                'errors' => $errors,
                'template_id' => $templateId,
                'material_id' => $materialId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Chrome ext log failed', [
                'error' => $e->getMessage(),
                'action' => $action,
                'url' => $url,
            ]);
        }
    }
}
