<?php

namespace App\Models\Expert;

use Illuminate\Database\Eloquent\Model;

class ExpertMaterialPage extends Model
{
    protected $fillable = [
        'expert_project_material_id',
        'page_number',
        'status',
        'text_content',
        'text_char_count',
        'source_sha256',
        'extractor',
        'extractor_version',
        'error_code',
        'render_status',
        'render_source_sha256',
        'render_version',
        'render_image_path',
        'render_thumbnail_path',
        'render_error_code',
        'rendered_at',
    ];

    protected $casts = [
        'page_number' => 'integer',
        'text_char_count' => 'integer',
        'rendered_at' => 'datetime',
    ];

    public function material()
    {
        return $this->belongsTo(ExpertProjectMaterial::class, 'expert_project_material_id');
    }
}
