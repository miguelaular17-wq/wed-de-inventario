<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Parte de un ingreso repartido entre facturas de Cobranza o contratos. */
class CobranzaMovimientoAplicacion extends Model
{
    protected $table = 'cobranza_movimiento_aplicaciones';

    protected $fillable = [
        'movimiento_id', 'tipo', 'destino_id', 'modo', 'monto_usd', 'detalle',
    ];

    protected $casts = [
        'monto_usd' => 'decimal:2',
        'detalle' => 'array',
    ];

    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(CobranzaMovimiento::class, 'movimiento_id');
    }
}
