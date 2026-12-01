<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One price of one operation from one source: organization, price and unit,
 * date, region and evidence. Shared observations feed the common price base.
 */
class OperationPriceObservation extends Model
{
    public const VISIBILITY_SHARED = 'shared';
    public const VISIBILITY_PRIVATE = 'private';

    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_PRICE_LIST = 'price_list';
    public const ORIGIN_LEGACY_SOURCE = 'legacy_source';
    /** Row of a price import (PriceImportsView) linked to an operation. */
    public const ORIGIN_IMPORT = 'import';

    /** Source unit equals the operation unit. */
    public const CONVERSION_IDENTITY = 'identity';
    /** Factor stated by the user or the price list (target units per source unit). */
    public const CONVERSION_DECLARED = 'declared';
    /** Price per sheet: converted per material sheet size at calculation time. */
    public const CONVERSION_SHEET_AREA = 'sheet_area';
    /** No way to convert (legacy rows only). */
    public const CONVERSION_MISSING = 'missing';

    protected $fillable = [
        'operation_id',
        'observed_by_user_id',
        'visibility',
        'origin',
        'organization_name',
        'supplier_id',
        'price_list_version_id',
        'operation_price_id',
        'source_price',
        'source_unit',
        'currency',
        'conversion_method',
        'conversion_factor',
        'price_per_unit',
        'region_id',
        'observed_at',
        'source_url',
        'evidence_record_id',
        'is_documented',
        'note',
        'correction_note',
    ];

    protected $casts = [
        'source_price' => 'decimal:4',
        'conversion_factor' => 'decimal:6',
        'price_per_unit' => 'decimal:4',
        'observed_at' => 'datetime',
        'is_documented' => 'boolean',
    ];

    public function operation(): BelongsTo
    {
        return $this->belongsTo(Operation::class);
    }

    public function observer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'observed_by_user_id');
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function priceListVersion(): BelongsTo
    {
        return $this->belongsTo(PriceListVersion::class);
    }

    public function evidenceRecord(): BelongsTo
    {
        return $this->belongsTo(EvidenceRecord::class);
    }

    public function isShared(): bool
    {
        return $this->visibility === self::VISIBILITY_SHARED;
    }

    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        return $query->where(function (Builder $visible) use ($userId) {
            $visible->where('visibility', self::VISIBILITY_SHARED)
                ->orWhere('observed_by_user_id', $userId);
        });
    }
}
