<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectMaterialPriceChange extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'project_id', 'material_id', 'material_name', 'role', 'changed_by', 'before', 'after', 'changed_at',
    ];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
        'changed_at' => 'datetime',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public static function latestIdForProject(int $projectId): int
    {
        return (int) static::query()->where('project_id', $projectId)->max('id');
    }
}
