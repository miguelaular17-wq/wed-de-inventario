<?php

namespace App\Models\Nomina;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NominaPeriodoAjusteLinea extends Model
{
    /** Ajuste al salario de la quincena (crédito / a favor). */
    public const TIPO_SALARIO = 'SALARIO';

    /** Inasistencia registrada de más: se devuelve el descuento. */
    public const TIPO_INASISTENCIA = 'INASISTENCIA';

    public const TIPO_BONIFICACION = 'BONIFICACION';

    public const TIPO_DEDUCCION = 'DEDUCCION';

    /** @var list<string> */
    public const TIPOS = [
        self::TIPO_SALARIO,
        self::TIPO_INASISTENCIA,
        self::TIPO_BONIFICACION,
        self::TIPO_DEDUCCION,
    ];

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

    /** Crédito a favor del empleado (sale en TXT si no se le pagó). */
    public function esCredito(): bool
    {
        return $this->tipo !== self::TIPO_DEDUCCION;
    }

    public function esBono(): bool
    {
        return $this->esCredito();
    }

    public function etiquetaTipo(): string
    {
        return match ($this->tipo) {
            self::TIPO_SALARIO => 'Ajuste de salario',
            self::TIPO_INASISTENCIA => 'Inasistencia de más',
            self::TIPO_BONIFICACION => 'Bonificación',
            self::TIPO_DEDUCCION => 'Deducción',
            default => (string) $this->tipo,
        };
    }

    /** Tipo que se guarda en nomina_empleado_ajustes. */
    public function tipoEmpleadoAjuste(): string
    {
        return $this->esCredito()
            ? NominaEmpleadoAjuste::TIPO_BONIFICACION
            : NominaEmpleadoAjuste::TIPO_DEDUCCION;
    }

    public static function etiquetaDe(string $tipo): string
    {
        return (new static(['tipo' => $tipo]))->etiquetaTipo();
    }

    public static function esCreditoTipo(string $tipo): bool
    {
        return $tipo !== self::TIPO_DEDUCCION;
    }

    public static function normalizarTipo(?string $tipo): string
    {
        $tipo = strtoupper(trim((string) $tipo));

        return in_array($tipo, self::TIPOS, true) ? $tipo : self::TIPO_BONIFICACION;
    }
}
