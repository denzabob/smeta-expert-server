<?php
namespace App\Models\Expert;
use App\Models\Expert\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
class ExpertResearchObject extends Model
{
    use HasPublicUuid;
    protected $fillable = [
        'expert_project_id', 'name', 'type', 'description', 'sort_order', 'address',
        'cadastral_numbers', 'characteristics', 'expert_project_material_id', 'plan_reference',
    ];
    protected $casts = ['sort_order' => 'integer', 'cadastral_numbers' => 'array'];
    public function project() { return $this->belongsTo(ExpertProject::class, 'expert_project_id'); }
    public function findings() { return $this->hasMany(ExpertFinding::class, 'research_object_id'); }
    public function planMaterial() { return $this->belongsTo(ExpertProjectMaterial::class, 'expert_project_material_id'); }
    public function questions() { return $this->belongsToMany(ExpertQuestion::class, 'expert_question_research_object', 'expert_research_object_id', 'expert_question_id'); }
}
