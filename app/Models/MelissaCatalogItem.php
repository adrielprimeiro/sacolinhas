<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MelissaCatalogItem extends Model
{
    protected $table = 'melissa_catalog_items';

    protected $fillable = [
        'source',
        'external_id',
        'codigo_ref',
        'modelo',
        'cor',
        'cor_codigo',
        'nome_completo',
        'preco_site',
        'product_url',
        'image_url',
        'local_image_path',
        'has_embedding',
        'is_memory',
        'times_matched',
        'last_synced_at',
    ];

    protected $casts = [
        'preco_site'     => 'float',
        'has_embedding'  => 'boolean',
        'is_memory'      => 'boolean',
        'times_matched'  => 'integer',
        'last_synced_at' => 'datetime',
    ];

    public function getDisplayImageUrlAttribute(): ?string
    {
        if ($this->local_image_path) {
            return asset('storage/' . ltrim($this->local_image_path, '/'));
        }
        return $this->image_url;
    }
}
