<?php

declare(strict_types=1);

namespace App\Models\Expert;

use App\Models\Expert\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

final class ExpertVolumeInventoryEntry extends Model
{
    use HasPublicUuid;

    protected $fillable = [
        'title', 'document_type', 'document_date', 'document_number', 'author',
        'first_page', 'last_page',
    ];

    protected $casts = [
        'document_date' => 'date',
        'first_page' => 'integer',
        'last_page' => 'integer',
    ];
}
