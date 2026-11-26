<?php

namespace App\Models\Expert;

use App\Models\Expert\Concerns\HasPublicUuid;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ExpertQuestion extends Model
{
    use HasPublicUuid;

    public const ORIGINS = ['ruling', 'additional', 'court_session', 'expert_initiative'];

    public const STATUSES = ['not_started', 'in_progress', 'conclusion_formulated', 'conclusion_confirmed', 'impossible_to_answer'];

    protected $fillable = [
        'expert_project_id', 'number', 'text_verbatim', 'text_working', 'source_material_public_id',
        'source_page_number', 'origin', 'status', 'impossible_reason', 'responsible_user_id',
    ];

    protected $casts = ['number' => 'integer', 'source_page_number' => 'integer'];

    public function project() { return $this->belongsTo(ExpertProject::class, 'expert_project_id'); }
    public function sourceMaterial() { return $this->belongsTo(ExpertProjectMaterial::class, 'source_material_public_id', 'public_id'); }
    public function responsibleUser() { return $this->belongsTo(User::class, 'responsible_user_id'); }
    public function researchObjects() { return $this->belongsToMany(ExpertResearchObject::class, 'expert_question_research_object', 'expert_question_id', 'expert_research_object_id'); }
    public function findings() { return $this->belongsToMany(ExpertFinding::class, 'expert_question_finding', 'expert_question_id', 'expert_finding_id'); }
}
