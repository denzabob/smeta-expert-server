<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A paid AI action in the token ledger. Written only through AiTokenMeter.
 */
class AiTokenOperation extends Model
{
    public const STATUS_RESERVED = 'reserved';
    public const STATUS_CHARGED = 'charged';
    public const STATUS_RELEASED = 'released';

    protected $fillable = [
        'user_id',
        'operation_key',
        'feature',
        'status',
        'period_start',
        'reserved_tokens',
        'charged_tokens',
        'prompt_tokens',
        'completion_tokens',
        'provider',
        'model',
        'plan_code',
        'limit_snapshot',
        'release_reason',
        'expires_at',
        'finished_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'period_start' => 'date',
        'reserved_tokens' => 'integer',
        'charged_tokens' => 'integer',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'limit_snapshot' => 'integer',
        'expires_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
