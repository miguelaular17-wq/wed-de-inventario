<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cierre diario de una caja principal: foto del saldo al terminar el día.
 * Mientras esté vigente, ningún movimiento con fecha <= `fecha` se crea, borra ni cambia.
 */
class TesoreriaCajaCierre extends Model
{
    protected $table = 'tesoreria_caja_cierres';

    protected $guarded = [];

    protected $casts = [
        'fecha' => 'date',
        'desde' => 'date',
        'saldo_inicial' => 'float',
        'ingresos' => 'float',
        'egresos' => 'float',
        'saldo_final' => 'float',
        'saldo_inicial_eur' => 'float',
        'ingresos_eur' => 'float',
        'egresos_eur' => 'float',
        'saldo_final_eur' => 'float',
        'fisico' => 'float',
        'fisico_eur' => 'float',
        'diferencia' => 'float',
        'diferencia_eur' => 'float',
        'anulado_at' => 'datetime',
    ];

    public function caja(): BelongsTo
    {
        return $this->belongsTo(TesoreriaCaja::class, 'caja_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Cierres que siguen en pie (no reabiertos). */
    public function scopeVigentes(Builder $query): Builder
    {
        return $query->whereNull('anulado_at');
    }

    public function vigente(): bool
    {
        return $this->anulado_at === null;
    }
}
