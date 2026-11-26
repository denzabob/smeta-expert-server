<?php

namespace App\Http\Resources\Expert;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QuestionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'public_id' => $this->public_id,
            'number' => (int) $this->number,
            'text_verbatim' => $this->text_verbatim,
            'text_working' => $this->text_working,
            'source_material_public_id' => $this->source_material_public_id,
            'source_page_number' => $this->source_page_number,
            'origin' => $this->origin,
            'status' => $this->status,
            'impossible_reason' => $this->impossible_reason,
            'research_object_public_ids' => $this->whenLoaded('researchObjects', fn () => $this->researchObjects->pluck('public_id')->all()),
            'finding_public_ids' => $this->whenLoaded('findings', fn () => $this->findings->pluck('public_id')->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
