<?php

namespace App\Http\Resources\Expert;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VolumeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'public_id' => $this->public_id,
            'number' => (int) $this->number,
            'title' => $this->title,
            'sheet_from' => $this->sheet_from,
            'sheet_to' => $this->sheet_to,
            'materials_count' => isset($this->materials_count) ? (int) $this->materials_count : null,
        ];
    }
}
