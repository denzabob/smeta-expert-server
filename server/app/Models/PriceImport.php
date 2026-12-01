<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PriceImport extends Model
{
    use \App\Models\Concerns\AccountsStorageReferences;

    use HasFactory;

    public const TYPE_EXCEL = 'excel';
    public const TYPE_MANUAL = 'manual';
    /** Created from reviewed AI recognition rows (see PriceExtraction). */
    public const TYPE_AI = 'ai';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'user_id',
        'type',
        'status',
        'file_path',
        'storage_disk',
        'organization_name',
        'price_date',
        'source_url',
        'region_id',
        'visibility',
        'evidence_record_id',
    ];

    protected $casts = [
        'price_date' => 'date',
    ];

    protected $hidden = ['file_path', 'storage_disk'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PriceImportItem::class, 'import_id');
    }
}
