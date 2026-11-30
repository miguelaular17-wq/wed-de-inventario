<?php

namespace App\Models\Nomina;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NominaPeriodoAjusteLinea extends Model
{
    protected $table = 'nomina_periodo_ajuste_lineas';

    protected $fillable = [
        'ajuste_id',
        'empleado_id',
        'tipo',
        'monto',
        'no_pagado',
        'total_nomina',
        'a_pagar',
        'detalle',
        'empleado_ajuste_id',
    ];

    protected $casts = [
        'monto' => 'decimal:2',
        'no_pagado' => 'boolean',
        'total_nomina' => 'decimal:2',
        'a_pagar' => 'decimal:2',
    ];

    public function ajuste(): BelongsTo
    {
        return $this->belongsTo(NominaPeriodoAjuste::class, 'ajuste_id');
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NominaEmpleado::class, 'empleado_id');
    }

    public function empleadoAjuste(): BelongsTo
    {
        return $this->belongsTo(NominaEmpleadoAjuste::class, 'empleado_ajuste_id');
    }

    public function esBono(): bool
    {
        return $this->tipo === NominaEmpleadoAjuste::TIPO_BONIFICACION;
    }
}
