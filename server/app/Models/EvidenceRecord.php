<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EvidenceRecord extends Model
{
    use \App\Models\Concerns\AccountsStorageReferences;

    protected $table = 'evidence_records';

    protected $fillable = [
        'uuid',
        'cost_component',
        'source_type',
        'capture_method',
        'verification_status',
        'source_url',
        'source_domain',
        'observed_price',
        'currency',
        'observed_at',
        'extracted_name',
        'extracted_article',
        'metadata_json',
        'confidence_score',
        'trust_score',
        'created_by',
    ];

    protected $casts = [
        'observed_price' => 'decimal:2',
        'observed_at' => 'datetime',
        'metadata_json' => 'array',
        'confidence_score' => 'integer',
        'trust_score' => 'integer',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isPrivateMaterialObservation(): bool
    {
        return ($this->metadata_json['material_observation_visibility'] ?? null) === MaterialPriceHistory::VISIBILITY_PRIVATE;
    }

    public function scopeVisibleForMaterialPricing(Builder $query, ?int $userId = null): Builder
    {
        return $query->where(function (Builder $visible) use ($userId) {
            $visible->whereNull('metadata_json->material_observation_visibility')
                ->orWhere('metadata_json->material_observation_visibility', '!=', MaterialPriceHistory::VISIBILITY_PRIVATE);
            if ($userId !== null) {
                $visible->orWhere('created_by', $userId);
            }
        });
    }

    public function assets(): HasMany
    {
        return $this->hasMany(GenericEvidenceAsset::class, 'evidence_record_id');
    }

    public function links(): HasMany
    {
        return $this->hasMany(EvidenceLink::class, 'evidence_record_id');
    }

    public function materialPriceHistories(): HasMany
    {
        return $this->hasMany(MaterialPriceHistory::class, 'evidence_record_id');
    }

    public function evidenceItems(): HasMany
    {
        return $this->hasMany(EstimateEvidenceItem::class, 'evidence_record_id');
    }

    public function laborEvidenceSource(): HasOne
    {
        return $this->hasOne(LaborEvidenceSource::class, 'evidence_record_id');
    }
}
