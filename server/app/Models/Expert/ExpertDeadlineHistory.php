<?php

namespace App\Models\Expert;

use App\Models\Expert\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

class ExpertDeadlineHistory extends Model
{
    use HasPublicUuid;

    protected $table = 'expert_deadline_history';

    protected $fillable = ['expert_project_id', 'old_deadline', 'new_deadline', 'basis_material_id'];

    protected $casts = ['old_deadline' => 'date', 'new_deadline' => 'date'];

    public function project()
    {
        return $this->belongsTo(ExpertProject::class, 'expert_project_id');
    }

    public function basisMaterial()
    {
        return $this->belongsTo(ExpertProjectMaterial::class, 'basis_material_id');
    }
}
