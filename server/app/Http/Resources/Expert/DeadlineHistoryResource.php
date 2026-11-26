<?php

namespace App\Http\Resources\Expert;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DeadlineHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'public_id' => $this->public_id,
            'old_deadline' => $this->old_deadline?->toDateString(),
            'new_deadline' => $this->new_deadline?->toDateString(),
            'basis_material_public_id' => $this->whenLoaded('basisMaterial', fn () => $this->basisMaterial?->public_id),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
