<?php

namespace App\Models\Expert;

use App\Models\Expert\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

class ExpertParty extends Model
{
    use HasPublicUuid;

    public const ROLES = ['plaintiff', 'defendant', 'third_party', 'representative', 'customer'];

    protected $fillable = ['expert_project_id', 'role', 'name', 'inn_ogrn', 'contacts'];

    protected $casts = ['contacts' => 'array'];

    public function project()
    {
        return $this->belongsTo(ExpertProject::class, 'expert_project_id');
    }
}
