<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MelissaGradeBatchItem extends Model
{
    protected $table = 'melissa_grade_batch_items';

    protected $fillable = [
        'batch_id',
        'ordem',
        'original_filename',
        'print_image_path',
        'crop_image_path',
        'catalog_item_id',
        'modelo',
        'codigo_ref',
        'cor',
        'preco_site',
        'product_url',
        'matched_image_url',
        'match_source',
        'match_confidence',
        'candidates_json',
        'grade_json',
        'grade_total_lido',
        'grade_total_calculado',
        'grade_divergencia',
        'confirmado',
        'memorizado',
    ];

    protected $casts = [
        'ordem'                 => 'integer',
        'preco_site'            => 'float',
        'match_confidence'      => 'float',
        'candidates_json'       => 'array',
        'grade_json'            => 'array',
        'grade_total_lido'      => 'integer',
        'grade_total_calculado' => 'integer',
        'grade_divergencia'     => 'boolean',
        'confirmado'            => 'boolean',
        'memorizado'            => 'boolean',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(MelissaGradeBatch::class, 'batch_id');
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(MelissaCatalogItem::class, 'catalog_item_id');
    }

    public function getPrintUrlAttribute(): string
    {
        return asset('storage/' . ltrim($this->print_image_path, '/'));
    }

    public function getCropUrlAttribute(): ?string
    {
        return $this->crop_image_path ? asset('storage/' . ltrim($this->crop_image_path, '/')) : null;
    }
}
