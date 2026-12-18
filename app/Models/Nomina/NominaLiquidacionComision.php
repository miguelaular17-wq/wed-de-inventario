<?php

namespace App\Models\Nomina;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NominaLiquidacionComision extends Model
{
    protected $table = 'nomina_liquidaciones_comision';

    protected $guarded = [];

    protected $casts = [
        'base_total' => 'decimal:2',
        'base_telefonia' => 'decimal:2',
        'base_otros' => 'decimal:2',
        'pct_telefonia' => 'decimal:4',
        'pct_otros' => 'decimal:4',
        'comision_telefonia' => 'decimal:2',
        'comision_otros' => 'decimal:2',
        'comision_total' => 'decimal:2',
        'abonos' => 'decimal:2',
        'retencion_pct' => 'decimal:4',
        'retencion' => 'decimal:2',
        'descuentos' => 'decimal:2',
        'prestamos' => 'decimal:2',
        'total_pagar' => 'decimal:2',
        'fecha_pago' => 'date',
        'snapshot' => 'array',
    ];

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(NominaPeriodo::class, 'periodo_id');
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NominaEmpleado::class, 'empleado_id');
    }

    public function scopeVisibles($query)
    {
        return $query
            ->where('modo', '!=', NominaEmpleado::COMISION_NINGUNA)
            ->whereHas('empleado', fn ($q) => $q->comisionables());
    }

    public function totalVentas(): float
    {
        $total = (float) $this->base_total;
        if ($total > 0) {
            return $total;
        }

        return round((float) $this->base_telefonia + (float) $this->base_otros, 2);
    }

    /** El pago de comisión no baja de 0 aunque descuentos/préstamos superen el neto. */
    public static function pisoPago(float $monto): float
    {
        return round(max(0, $monto), 2);
    }

    public function totalPagarNeto(): float
    {
        return self::pisoPago((float) $this->total_pagar);
    }

    public function esServicioTecnico(): bool
    {
        return $this->modo === NominaEmpleado::COMISION_SERVICIO_TECNICO;
    }

    public function ventasSt(): float
    {
        $snap = $this->snapshot ?? [];
        if (array_key_exists('ventas_st', $snap)) {
            return round((float) $snap['ventas_st'], 2);
        }

        if ($this->esServicioTecnico()) {
            return round($this->baseStNeta() + $this->egresos058(), 2);
        }

        return 0.0;
    }

    public function egresos058(): float
    {
        $snap = $this->snapshot ?? [];

        if (array_key_exists('gastos', $snap)) {
            return round((float) $snap['gastos'], 2);
        }

        if (array_key_exists('egresos_058_usd', $snap)) {
            return round((float) $snap['egresos_058_usd'], 2);
        }

        return 0.0;
    }

    public function baseStNeta(): float
    {
        $snap = $this->snapshot ?? [];
        if (array_key_exists('base_st', $snap)) {
            return round((float) $snap['base_st'], 2);
        }

        return round(max(0, $this->ventasSt() - $this->egresos058()), 2);
    }

    public function ventasOtrosProductos(): float
    {
        return round((float) $this->base_telefonia + (float) $this->base_otros, 2);
    }

    /** Venta neta de teléfonos Samsung excluida del modo sin Honor/Samsung. */
    public function ventasSamsungExcluidas(): float
    {
        $snap = $this->snapshot ?? [];

        return round((float) ($snap['ventas_samsung_excluidas'] ?? 0), 2);
    }

    /** Venta neta de teléfonos Honor excluida del modo sin Honor/Samsung. */
    public function ventasHonorExcluidas(): float
    {
        $snap = $this->snapshot ?? [];

        return round((float) ($snap['ventas_honor_excluidas'] ?? 0), 2);
    }

    /** Total Samsung + Honor quitado de la base de comisión. */
    public function ventasHonorSamsungExcluidas(): float
    {
        $snap = $this->snapshot ?? [];
        if (array_key_exists('ventas_honor_samsung_excluidas', $snap)) {
            return round((float) $snap['ventas_honor_samsung_excluidas'], 2);
        }

        return round($this->ventasSamsungExcluidas() + $this->ventasHonorExcluidas(), 2);
    }

    public function comisionOtrosProductos(): float
    {
        return round((float) $this->comision_telefonia + (float) $this->comision_otros, 2);
    }

    /** Bono automático por productos meta (valor $/u. × unidades vendidas). */
    public function bonoProductosMeta(): float
    {
        $snap = $this->snapshot ?? [];

        return round((float) ($snap['bono_productos_meta'] ?? 0), 2);
    }

    /** Bonos manuales / abonos, sin el bono automático de productos meta. */
    public function bonoManual(): float
    {
        return round(max(0, (float) $this->abonos - $this->bonoProductosMeta()), 2);
    }

    /**
     * Desglose de abonos de la quincena: meta automática (solo lectura) y bonos que se pueden anular.
     *
     * @return list<array{tipo: string, comentario: string, monto: float, origen: ?string, id: ?int}>
     */
    public function lineasBono(): array
    {
        $periodo = $this->periodo;
        $empleadoId = (int) $this->empleado_id;
        if (! $periodo || $empleadoId <= 0) {
            return [];
        }

        $lineas = [];
        $meta = $this->bonoProductosMeta();
        if ($meta > 0.009) {
            $lineas[] = [
                'tipo' => 'Meta',
                'comentario' => 'Bono de productos meta (sale de las ventas)',
                'monto' => $meta,
                'origen' => null,
                'id' => null,
            ];
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('nomina_empleado_ajustes')) {
            $bonos = NominaEmpleadoAjuste::query()
                ->where('empleado_id', $empleadoId)
                ->where('tipo', NominaEmpleadoAjuste::TIPO_BONIFICACION)
                ->where('destino', NominaEmpleadoAjuste::DESTINO_COMISION)
                ->where('estado', NominaEmpleadoAjuste::APLICADO)
                ->where('nomina_periodo_id', $periodo->id)
                ->orderBy('id')
                ->get();

            foreach ($bonos as $bono) {
                $lineas[] = [
                    'tipo' => 'Bono',
                    'comentario' => trim((string) $bono->motivo) !== '' ? (string) $bono->motivo : 'Bono de comisión',
                    'monto' => round((float) $bono->monto, 2),
                    'origen' => 'ajuste',
                    'id' => (int) $bono->id,
                ];
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('nomina_comision_abonos')) {
            $abonos = NominaComisionAbono::query()
                ->where('empleado_id', $empleadoId)
                ->where('estado', 'APLICADO')
                ->where('periodo_id', $periodo->id)
                ->orderBy('id')
                ->get();

            foreach ($abonos as $abono) {
                $lineas[] = [
                    'tipo' => 'Abono',
                    'comentario' => trim((string) $abono->motivo) !== '' ? (string) $abono->motivo : 'Abono de comisión',
                    'monto' => round((float) $abono->monto, 2),
                    'origen' => 'abono',
                    'id' => (int) $abono->id,
                ];
            }
        }

        $suma = round(array_sum(array_column($lineas, 'monto')), 2);
        $resto = round((float) $this->abonos - $suma, 2);
        if (abs($resto) >= 0.01) {
            $lineas[] = [
                'tipo' => 'Bono',
                'comentario' => 'Otros abonos de la quincena',
                'monto' => $resto,
                'origen' => null,
                'id' => null,
            ];
        }

        return $lineas;
    }

    public function comisionSt(): float
    {
        $snap = $this->snapshot ?? [];
        if (array_key_exists('comision_st', $snap)) {
            return round((float) $snap['comision_st'], 2);
        }

        return round(max(0, (float) $this->comision_total - $this->comisionOtrosProductos()), 2);
    }

    /**
     * @return list<array{tipo: string, comentario: string, monto: float, grupo: string}>
     */
    public function lineasDescuento(): array
    {
        return app(\App\Services\Nomina\NominaDescuentoComentarios::class)->lineasComision($this);
    }

    /**
     * Retención aplicable a la fila de Supervisores (Otros productos + abonos).
     * En ST la comisión de servicio técnico no retiene.
     */
    public function retencionOtrosProductos(?float $pct = null): float
    {
        if ($this->empleado?->exentoRetencionComision()) {
            return 0.0;
        }

        $porcentaje = $pct ?? (float) $this->retencion_pct;
        if ($porcentaje <= 0) {
            // Solo cae al % global si la fila no guardó pct (legacy).
            // Si retencion_pct es 0 a propósito (exento), ya retornamos arriba.
            if ((float) $this->retencion_pct === 0.0 && (float) $this->retencion === 0.0) {
                return 0.0;
            }
            $porcentaje = NominaConfig::getDecimal('retencion_comision_pct', 10);
        }

        $retenible = round($this->comisionOtrosProductos() + (float) $this->abonos, 2);

        return round($retenible * $porcentaje / 100, 2);
    }
}
