<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProjectMaterialPrice extends Model
{
    public const ROLE_PLATE = 'plate';
    public const ROLE_EDGE = 'edge';
    public const SOURCE_CATALOG = 'catalog_reference';
    public const SOURCE_OBSERVATION = 'observation';
    public const SOURCE_PRICE_LIST = 'price_list_row';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_AGGREGATION = 'aggregation';
    public const METHOD_INDEXED = 'indexed';
    public const PURCHASE_BY_SHEET = 'by_sheet';
    public const PURCHASE_BY_AREA = 'by_area';
    public const PURCHASE_MIN_LOT = 'min_lot';

    protected $fillable = [
        'project_id', 'material_id', 'role', 'source_kind', 'material_price_history_id',
        'material_price_id', 'evidence_record_id', 'source_price', 'source_unit',
        'conversion_factor', 'price_per_calc_unit', 'currency', 'region_id', 'price_date',
        'method', 'sample_json', 'source_details', 'pinned_by', 'pinned_at', 'note', 'last_price_check',
    ];

    protected $casts = [
        'source_price' => 'decimal:4',
        'conversion_factor' => 'decimal:6',
        'price_per_calc_unit' => 'decimal:4',
        'price_date' => 'date',
        'pinned_at' => 'datetime',
        'sample_json' => 'array',
        'source_details' => 'array',
        'last_price_check' => 'array',
        'purchase_rule' => 'array',
    ];

    public function getSourceUrlAttribute(): ?string
    {
        return $this->source_details['source_url'] ?? null;
    }

    public function toPricingArray(): array
    {
        $details = $this->source_details ?? [];
        $sample = $this->sample_json ?? [];

        return [
            ...$this->only([
                'material_id', 'role', 'source_kind', 'source_price', 'source_unit',
                'conversion_factor', 'price_per_calc_unit', 'currency', 'method', 'sample_json', 'pinned_by', 'note',
            ]),
            'material_price_history_id' => $details['material_price_history_id'] ?? $this->material_price_history_id,
            'material_price_id' => $details['material_price_id'] ?? $this->material_price_id,
            'evidence_record_id' => $details['evidence_record_id'] ?? $this->evidence_record_id,
            'price_list_version_id' => $details['price_list_version_id'] ?? null,
            'source_label' => $details['source_label'] ?? null,
            'source_url' => $this->source_url,
            'basis_url' => $details['basis_url'] ?? null,
            'region_id' => $details['region_id'] ?? $this->region_id,
            'region_name' => $details['region_name'] ?? null,
            'price_date' => $this->price_date?->toDateString(),
            'pinned_at' => $this->pinned_at?->toIso8601String(),
            'target_unit' => $details['target_unit'] ?? null,
            'conversion_formula' => $details['conversion_formula'] ?? null,
            'normalization_version' => $details['normalization_version'] ?? null,
            'pricing_issues' => is_array($sample['pricing_issues'] ?? null) ? $sample['pricing_issues'] : [],
            ...($this->last_price_check ? ['last_price_check' => $this->last_price_check] : []),
            ...($this->purchase_rule ? ['purchase_rule' => $this->purchase_rule] : []),
            ...(!empty($details['indexation']) ? ['indexation' => $details['indexation']] : []),
            ...(!empty($details['observation_visibility']) ? ['observation_visibility' => $details['observation_visibility']] : []),
        ];
    }
}
