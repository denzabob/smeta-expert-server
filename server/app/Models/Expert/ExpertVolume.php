<?php

namespace App\Models\Expert;

use App\Models\Expert\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

class ExpertVolume extends Model
{
    use HasPublicUuid;

    protected $fillable = ['expert_project_id', 'number', 'title', 'sheet_from', 'sheet_to'];

    protected $casts = ['number' => 'integer', 'sheet_from' => 'integer', 'sheet_to' => 'integer'];

    public function project() { return $this->belongsTo(ExpertProject::class, 'expert_project_id'); }
    public function materials() { return $this->hasMany(ExpertProjectMaterial::class, 'expert_volume_id'); }
}
