<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Operation price fixed for a project (pinned with a justification snapshot),
 * or an operation excluded from the project's automatic rows.
 */
class ProjectOperationPrice extends Model
{
    public const STATUS_PINNED = 'pinned';
    public const STATUS_EXCLUDED = 'excluded';

    /** Pinned from the price base (policy result). */
    public const SOURCE_POLICY = 'policy';
    /** Pinned from the previous pricing (no eligible price in the base). */
    public const SOURCE_LEGACY = 'legacy';
    /** Entered by the user for this project. */
    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        'project_id',
        'operation_id',
        'material_key',
        'status',
        'price',
        'unit',
        'source_mode',
        'method',
        'sample_json',
        'note',
        'pinned_by',
        'pinned_at',
    ];

    protected $casts = [
        'material_key' => 'integer',
        'price' => 'decimal:4',
        'sample_json' => 'array',
        'pinned_at' => 'datetime',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(Operation::class);
    }

    public function pinner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pinned_by');
    }

    public function toArrayForApi(): array
    {
        return [
            'id' => $this->id,
            'operation_id' => $this->operation_id,
            'operation_name' => $this->operation?->name,
            'material_id' => $this->material_key > 0 ? $this->material_key : null,
            'status' => $this->status,
            'price' => $this->price !== null ? (float) $this->price : null,
            'unit' => $this->unit,
            'source_mode' => $this->source_mode,
            'method' => $this->method,
            'sample' => $this->sample_json,
            'note' => $this->note,
            'pinned_by' => $this->pinner?->name,
            'pinned_at' => $this->pinned_at?->toDateTimeString(),
        ];
    }
}
