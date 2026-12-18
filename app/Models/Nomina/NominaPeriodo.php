<?php

namespace App\Models\Nomina;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NominaPeriodo extends Model
{
    public const ABIERTO = 'ABIERTO';
    public const CALCULADO = 'CALCULADO';
    public const APROBADO = 'APROBADO';
    public const PAGADO = 'PAGADO';
    public const CERRADO = 'CERRADO';

    protected $table = 'nomina_periodos';

    protected $fillable = [
        'fecha_inicio',
        'fecha_fin',
        'fecha_pago_comision',
        'tasa_bcv',
        'etiqueta',
        'estado',
        'calculado_at',
        'calculado_por',
        'aprobado_at',
        'aprobado_por',
        'pagado_at',
        'pagado_por',
        'comisiones_pagado_at',
        'comisiones_pagado_por',
        'cerrado_at',
        'cerrado_por',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_fin' => 'date',
        'fecha_pago_comision' => 'date',
        'tasa_bcv' => 'decimal:4',
        'calculado_at' => 'datetime',
        'aprobado_at' => 'datetime',
        'pagado_at' => 'datetime',
        'comisiones_pagado_at' => 'datetime',
        'cerrado_at' => 'datetime',
    ];

    public function liquidacionesComision(): HasMany
    {
        return $this->hasMany(NominaLiquidacionComision::class, 'periodo_id');
    }

    public function registros(): HasMany
    {
        return $this->hasMany(NominaRegistro::class, 'periodo_id');
    }

    public function calculadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculado_por');
    }

    public function aprobadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }

    public function pagadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pagado_por');
    }

    public function comisionesPagadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'comisiones_pagado_por');
    }

    public function cerradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }

    /** El supervisor del equipo solo ve la nómina cuando ya está pagada (o cerrada). */
    public function nominaVisibleParaEquipo(): bool
    {
        return in_array($this->estado, [self::PAGADO, self::CERRADO], true);
    }

    /** El TXT de comisiones marcó esta quincena como pagada. */
    public function comisionesPagadas(): bool
    {
        return $this->comisiones_pagado_at !== null;
    }

    /** Bonos, descuentos y retención de comisión se editan hasta el TXT de comisiones. */
    public function comisionesEditables(): bool
    {
        return $this->estado !== self::CERRADO && ! $this->comisionesPagadas();
    }

    public function etiquetaEstadoComisiones(): string
    {
        if ($this->estado === self::ABIERTO) {
            return '—';
        }

        return $this->comisionesPagadas() || $this->estado === self::CERRADO
            ? 'PAGADAS'
            : 'PENDIENTES';
    }

    /** Las comisiones del equipo solo se ven cuando RRHH las marcó pagadas (TXT de comisiones). */
    public function comisionesVisiblesParaEquipo(): bool
    {
        return $this->comisionesPagadas() || $this->estado === self::CERRADO;
    }

    public static function estados(): array
    {
        return [
            self::ABIERTO,
            self::CALCULADO,
            self::APROBADO,
            self::PAGADO,
            self::CERRADO,
        ];
    }
}
