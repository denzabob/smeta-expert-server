<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A stored source file of recognized prices. Visible only to its owner. */
class PriceExtractionSource extends Model
{
    use \App\Models\Concerns\AccountsStorageReferences;

    protected $fillable = [
        'extraction_id',
        'user_id',
        'position',
        'file_path',
        'storage_disk',
        'original_filename',
        'mime_type',
        'file_size',
        'sha256',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'position' => 'integer',
        'file_size' => 'integer',
    ];

    protected $hidden = ['file_path', 'storage_disk'];

    public function extraction(): BelongsTo
    {
        return $this->belongsTo(PriceExtraction::class, 'extraction_id');
    }
}
