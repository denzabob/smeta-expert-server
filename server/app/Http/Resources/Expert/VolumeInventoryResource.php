<?php

declare(strict_types=1);

namespace App\Http\Resources\Expert;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class VolumeInventoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'material_id' => $this->active_material_id,
            'source_name' => $this->source_name,
            'first_page' => $this->first_page,
            'last_page' => $this->last_page,
            'title' => $this->title,
            'document_type' => $this->document_type,
            'document_date' => $this->document_date?->toDateString(),
            'document_number' => $this->document_number,
            'author' => $this->author,
        ];
    }
}
