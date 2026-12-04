<?php

namespace App\Models\V2;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductoLote extends Model
{
    protected $connection = 'pgsql';

    protected $table = 'producto_lotes';

    protected $fillable = [
        'producto_id',
        'sede',
        'numero',
        'cantidad',
        'fecha_vencimiento',
        'notas',
        'actualizado_by',
    ];

    protected $casts = [
        'numero' => 'integer',
        'cantidad' => 'integer',
        'fecha_vencimiento' => 'date',
    ];

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }
}
