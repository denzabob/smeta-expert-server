<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One AI price recognition request; its rows are drafts, not prices. */
class PriceExtraction extends Model
{
    use \App\Models\Concerns\AccountsStorageReferences;

    public const KIND_TABLE = 'table';
    public const KIND_IMAGES = 'images';
    /** A web page: its snapshot and text are captured by the server. */
    public const KIND_URL = 'url';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    /** Every part was processed. */
    public const STATUS_COMPLETED = 'completed';
    /** Some parts failed, others gave rows. */
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'user_id', 'source_kind', 'status', 'sheet_name', 'finished_at', 'price_import_id', 'confirmed_at',
        'source_url', 'final_url', 'page_title', 'captured_at', 'page_truncated', 'error_code',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'finished_at' => 'datetime',
        'price_import_id' => 'integer',
        'confirmed_at' => 'datetime',
        'captured_at' => 'datetime',
        'page_truncated' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(PriceExtractionSource::class, 'extraction_id')->orderBy('position');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(PriceExtractionPart::class, 'extraction_id')->orderBy('position');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(PriceExtractionRow::class, 'extraction_id');
    }
}
