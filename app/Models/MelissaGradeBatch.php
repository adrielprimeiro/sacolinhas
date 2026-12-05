<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MelissaGradeBatch extends Model
{
    protected $table = 'melissa_grade_batches';

    protected $fillable = [
        'user_id',
        'titulo',
        'parceiro',
        'status',
        'total_imagens',
        'total_pares',
        'valor_total_ref',
        'google_sheet_url',
        'log_resumo',
        'exported_at',
    ];

    protected $casts = [
        'total_imagens'   => 'integer',
        'total_pares'     => 'integer',
        'valor_total_ref' => 'float',
        'exported_at'     => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(MelissaGradeBatchItem::class, 'batch_id')->orderBy('ordem');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function recalculateTotals(): void
    {
        $items = $this->items()->get();
        $totalPares = 0;
        $valorTotal = 0.0;
        foreach ($items as $item) {
            $pares = (int) $item->grade_total_calculado;
            $totalPares += $pares;
            $valorTotal += $pares * (float) ($item->preco_site ?? 0);
        }
        $this->update([
            'total_imagens'   => $items->count(),
            'total_pares'     => $totalPares,
            'valor_total_ref' => round($valorTotal, 2),
        ]);
    }
}
