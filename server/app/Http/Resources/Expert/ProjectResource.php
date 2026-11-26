<?php
namespace App\Http\Resources\Expert;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
class ProjectResource extends JsonResource
{
    public function toArray(Request $request): array { return ['public_id'=>$this->public_id,'name'=>$this->name,'domain'=>$this->domain,'work_type'=>$this->work_type,'customer'=>$this->customer,
        'procedure_basis' => $this->procedure_basis,
        'case_number' => $this->case_number,
        'court_name' => $this->court_name,
        'judge' => $this->judge,
        'ruling_date' => $this->ruling_date?->toDateString(),
        'expertise_kind' => $this->expertise_kind,
        'expertise_composition' => $this->expertise_composition,
        'expert_organization' => $this->expert_organization,
        'appointed_experts' => $this->appointed_experts,
        'ruling_material_public_id' => $this->ruling_material_public_id,
        'contract_number' => $this->contract_number,
        'contract_date' => $this->contract_date?->toDateString(),
        'contract_subject' => $this->contract_subject,
        'received_at' => $this->received_at?->toDateString(),
        'deadline_at' => $this->deadline_at?->toDateString(),
        'issued_at' => $this->issued_at?->toDateString(),
        'deadline_history' => DeadlineHistoryResource::collection($this->whenLoaded('deadlineHistory')),
        'cost' => $this->cost,
        'deposit_amount' => $this->deposit_amount,
        'payment_status' => $this->payment_status,
        'invoice_material_public_id' => $this->invoice_material_public_id,
        'questions' => QuestionResource::collection($this->whenLoaded('questions')),
        'object_summary'=>$this->object_summary,'address'=>$this->address,'research_date'=>$this->research_date?->toDateString(),'research_questions'=>$this->research_questions ?? [],'status'=>$this->status,'counts'=>$this->when(isset($this->research_objects_count),fn()=>['research_objects'=>(int)$this->research_objects_count,'conversations'=>(int)$this->conversations_count,'materials'=>(int)$this->materials_count,'findings'=>(int)$this->findings_count]),'research_objects'=>ResearchObjectResource::collection($this->whenLoaded('researchObjects')),'conversations'=>ConversationResource::collection($this->whenLoaded('conversations')),'materials'=>MaterialResource::collection($this->whenLoaded('materials')),'findings'=>FindingResource::collection($this->whenLoaded('findings')),'parties'=>PartyResource::collection($this->whenLoaded('parties')),'created_at'=>$this->created_at?->toIso8601String(),'updated_at'=>$this->updated_at?->toIso8601String()]; }
}
