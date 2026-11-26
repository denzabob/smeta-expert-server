<?php

namespace App\Models\Expert;

use App\Models\Expert\Concerns\HasPublicUuid;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ExpertProject extends Model
{
    use HasPublicUuid;

    protected $fillable = ['user_id', 'name', 'domain', 'work_type', 'customer', 'object_summary', 'address', 'research_date', 'research_questions', 'status',
        'contract_number', 'contract_date', 'contract_subject', 'procedure_basis', 'case_number', 'court_name',
        'judge', 'ruling_date', 'expertise_kind', 'expertise_composition', 'expert_organization',
        'appointed_experts', 'ruling_material_public_id', 'received_at', 'deadline_at', 'issued_at',
        'cost', 'deposit_amount', 'payment_status', 'invoice_material_public_id'];
    protected $casts = ['contract_date' => 'date', 'research_date' => 'date', 'research_questions' => 'array',
        'ruling_date' => 'date', 'appointed_experts' => 'array', 'received_at' => 'date',
        'deadline_at' => 'date', 'issued_at' => 'date', 'cost' => 'decimal:2', 'deposit_amount' => 'decimal:2'];

    public function user() { return $this->belongsTo(User::class); }
    public function researchObjects() { return $this->hasMany(ExpertResearchObject::class)->orderBy('sort_order'); }
    public function conversations() { return $this->hasMany(ExpertConversation::class); }
    public function materials() { return $this->hasMany(ExpertProjectMaterial::class); }
    public function volumes() { return $this->hasMany(ExpertVolume::class, 'expert_project_id'); }
    public function findings() { return $this->hasMany(ExpertFinding::class); }
    public function parties() { return $this->hasMany(ExpertParty::class); }
    public function deadlineHistory() { return $this->hasMany(ExpertDeadlineHistory::class)->orderBy('id'); }
    public function invoiceMaterial() { return $this->belongsTo(ExpertProjectMaterial::class, 'invoice_material_public_id', 'public_id'); }
    public function questions() { return $this->hasMany(ExpertQuestion::class, 'expert_project_id')->orderBy('number'); }
}
