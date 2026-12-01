<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One model call: a screenshot or a block of table rows. */
class PriceExtractionPart extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_DONE = 'done';
    /** Processed, no prices found; not charged. */
    public const STATUS_EMPTY = 'empty';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'extraction_id',
        'source_id',
        'position',
        'status',
        'input_json',
        'estimated_input_tokens',
        'ai_token_operation_id',
        'error_code',
        'skipped_rows',
        'provider',
        'model',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'position' => 'integer',
        'input_json' => 'array',
        'estimated_input_tokens' => 'integer',
        'skipped_rows' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function extraction(): BelongsTo
    {
        return $this->belongsTo(PriceExtraction::class, 'extraction_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(PriceExtractionSource::class, 'source_id');
    }

    public function tokenOperation(): BelongsTo
    {
        return $this->belongsTo(AiTokenOperation::class, 'ai_token_operation_id');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(PriceExtractionRow::class, 'part_id')->orderBy('position');
    }
}
