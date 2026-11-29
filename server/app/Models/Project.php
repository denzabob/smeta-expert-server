<?php
// app/Models/Project.php
namespace App\Models;

use App\Support\ProjectPublicId;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    use \App\Models\Concerns\AccountsStorageReferences;

    use HasFactory;

    protected $fillable = [
        'public_id',
        'user_id',
        'number',
        'expert_name',
        'address',
        'region_id',
        'waste_coefficient',
        'repair_coefficient',
        'waste_plate_coefficient',
        'waste_edge_coefficient',
        'waste_operations_coefficient',
        'apply_waste_to_plate',
        'apply_waste_to_edge',
        'apply_waste_to_operations',
        'use_area_calc_mode',
        'default_plate_material_id',
        'default_edge_material_id',
        'facade_width_allowance_mm',
        'facade_height_allowance_mm',
        'text_blocks',
        'report_settings',
        'waste_plate_description',
        'show_waste_plate_description',
        'waste_edge_description',
        'show_waste_edge_description',
        'waste_operations_description',
        'show_waste_operations_description',
        'normohour_rate',
        'normohour_region',
        'normohour_date',
        'normohour_method',
        'normohour_justification',
        'price_confirmation_freshness_days',
        'valuation_date',
        'price_policy',
        'operation_price_policy',
    ];

    // Автоматически загружать связанные данные при сериализации
    protected $with = ['profileRates'];

    protected $casts = [
        'text_blocks' => 'json',
        'report_settings' => 'array',
        'waste_plate_description' => 'json',
        'waste_edge_description' => 'json',
        'waste_operations_description' => 'json',
        'normohour_date' => 'date',
        'archived_at' => 'datetime',
        'price_confirmation_freshness_days' => 'integer',
        'valuation_date' => 'date',
        'price_policy' => 'array',
        'operation_price_policy' => 'array',
        'use_area_calc_mode' => 'boolean',
        'apply_waste_to_plate' => 'boolean',
        'apply_waste_to_edge' => 'boolean',
        'apply_waste_to_operations' => 'boolean',
        'facade_width_allowance_mm' => 'integer',
        'facade_height_allowance_mm' => 'integer',
    ];

    public static function defaultMaterialPricePolicy(): array
    {
        return [
            'sources' => ['pinned', 'catalog_reference'],
            'max_observation_age_days' => 90,
            'region_strict' => false,
            'aggregation' => 'single',
            'min_sources' => 1,
        ];
    }

    /**
     * Operation price policy: same structure as the material policy plus
     * - enabled: false keeps the previous operation pricing (existing projects);
     * - allow_unverified: also use prices without evidence or older than the age limit;
     * - max_variation: coefficient of variation above which a spread warning is shown.
     */
    public static function defaultOperationPricePolicy(): array
    {
        return [
            'enabled' => true,
            'sources' => ['project_price_lists', 'own_observations', 'shared_observations'],
            'max_observation_age_days' => 90,
            'region_strict' => false,
            'aggregation' => 'mean',
            'min_sources' => 2,
            'allow_unverified' => false,
            'max_variation' => 0.33,
        ];
    }

    public function getOperationPricePolicyAttribute(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $stored = is_array($value) ? $value : [];
        $policy = array_replace(self::defaultOperationPricePolicy(), $stored);
        if (!is_array($policy['sources'] ?? null) || $policy['sources'] === []) {
            $policy['sources'] = self::defaultOperationPricePolicy()['sources'];
        }

        return $policy;
    }

    public function getPricePolicyAttribute(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $stored = is_array($value) ? $value : [];
        $policy = array_replace(self::defaultMaterialPricePolicy(), $stored);
        if (!is_array($policy['sources'] ?? null) || $policy['sources'] === []) {
            $policy['sources'] = self::defaultMaterialPricePolicy()['sources'];
        }

        return $policy;
    }

    protected static function booted(): void
    {
        static::creating(function (Project $project): void {
            if (empty($project->public_id)) {
                $project->public_id = ProjectPublicId::generate();
            }
        });
    }

    public function resolveRouteBinding($value, $field = null)
    {
        $identifier = trim((string) $value);

        return $this->newQuery()
            ->where('public_id', $identifier)
            ->when(ctype_digit($identifier), fn ($query) => $query->orWhere($this->getKeyName(), (int) $identifier))
            ->first();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function positions()
    {
        return $this->hasMany(ProjectPosition::class);
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class);
    }

    public function fittings()
    {
        return $this->hasMany(ProjectFitting::class);
    }

    public function manualOperations()
    {
        return $this->hasMany(ProjectManualOperation::class);
    }

    public function normohourSources()
    {
        return $this->hasMany(ProjectNormohourSource::class);
    }

    public function laborWorks()
    {
        return $this->hasMany(ProjectLaborWork::class)->orderBy('sort_order');
    }

    public function region()
    {
        return $this->belongsTo(Region::class);
    }

    public function profileRates()
    {
        return $this->hasMany(ProjectProfileRate::class);
    }

    public function revisions()
    {
        return $this->hasMany(ProjectRevision::class)->orderByDesc('number');
    }

    public function revisionRuns()
    {
        return $this->hasMany(RevisionRun::class)->latest('id');
    }

    public function evidenceRuns()
    {
        return $this->hasMany(EstimateEvidenceRun::class)->latest('id');
    }

    public function latestRevision()
    {
        return $this->hasOne(ProjectRevision::class)->latestOfMany('number');
    }

    public function priceListVersionLinks()
    {
        return $this->hasMany(ProjectPriceListVersion::class);
    }

    public function priceListVersions()
    {
        return $this->belongsToMany(PriceListVersion::class, 'project_price_list_versions')
            ->withPivot('role', 'linked_at')
            ->withTimestamps();
    }

    public function laborEvidenceSources()
    {
        return $this->belongsToMany(LaborEvidenceSource::class, 'project_labor_evidence_sources')
            ->withTimestamps();
    }
}
