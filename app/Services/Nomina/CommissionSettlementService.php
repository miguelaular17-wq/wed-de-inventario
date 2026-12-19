<?php

namespace App\Services\Nomina;

use App\Models\Nomina\NominaEmpleadoAjuste;
use App\Models\Nomina\NominaComisionAbono;
use App\Models\Nomina\NominaComisionDescuento;
use App\Models\Nomina\NominaConfig;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaPeriodoExclusion;
use App\Services\MetaQuincenaService;
use Illuminate\Support\Facades\Schema;

class CommissionSettlementService
{
    public function __construct(
        private AjusteService $ajustes,
        private MerchandiseDeductionService $mercancia,
        private NominaDescuentoComentarios $descuentoComentarios,
        private MetaQuincenaService $metasQuincena,
        private PayrollDebtLedgerService $deudas,
    ) {
    }

    public function limpiarPeriodo(NominaPeriodo $periodo): void
    {
        if (Schema::hasTable('nomina_liquidaciones_comision')) {
            NominaLiquidacionComision::query()->where('periodo_id', $periodo->id)->delete();
        }

        if (Schema::hasTable('nomina_comision_descuentos')) {
            NominaComisionDescuento::query()
                ->where('periodo_id', $periodo->id)
                ->where('tipo', 'PRESTAMO')
                ->delete();

            $reset = NominaComisionDescuento::query()
                ->where('periodo_id', $periodo->id)
                ->where('tipo', '!=', 'PRESTAMO')
                ->where('estado', 'APLICADO')
                ->whereHas('empleado', function ($q) {
                    $q->where('modo_comision', '!=', NominaEmpleado::COMISION_NINGUNA)
                        ->whereNotNull('modo_comision');
                });
            $this->excluirFaltantesDestinoNomina($reset)->update([
                'estado' => 'PENDIENTE',
                'periodo_id' => null,
            ]);
        }
    }

    /** @param  list<int>  $empleadoIds */
    public function limpiarEmpleados(NominaPeriodo $periodo, array $empleadoIds): void
    {
        if ($empleadoIds === []) {
            return;
        }

        if (Schema::hasTable('nomina_liquidaciones_comision')) {
            NominaLiquidacionComision::query()
                ->where('periodo_id', $periodo->id)
                ->whereIn('empleado_id', $empleadoIds)
                ->delete();
        }

        if (! Schema::hasTable('nomina_comision_descuentos')) {
            return;
        }

        NominaComisionDescuento::query()
            ->where('periodo_id', $periodo->id)
            ->whereIn('empleado_id', $empleadoIds)
            ->where('tipo', 'PRESTAMO')
            ->delete();

        $reset = NominaComisionDescuento::query()
            ->where('periodo_id', $periodo->id)
            ->whereIn('empleado_id', $empleadoIds)
            ->where('tipo', '!=', 'PRESTAMO')
            ->where('estado', 'APLICADO');
        $this->excluirFaltantesDestinoNomina($reset)->update([
            'estado' => 'PENDIENTE',
            'periodo_id' => null,
        ]);
    }

    /**
     * Faltantes ya aplicados a nómina no se reabren al recalcular comisiones
     * (evita doble descuento si el registro de sueldo ya los cobró).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\Nomina\NominaComisionDescuento>  $query
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\Nomina\NominaComisionDescuento>
     */
    private function excluirFaltantesDestinoNomina($query)
    {
        if (! Schema::hasColumn('nomina_comision_descuentos', 'destino')) {
            return $query;
        }

        return $query->where(function ($q) {
            $q->where('tipo', '!=', 'FALTANTE')
                ->orWhere('destino', '!=', NominaComisionDescuento::DESTINO_NOMINA)
                ->orWhereNull('destino');
        });
    }

    /**
     * @param  array<string, mixed>  $calculo
     */
    public function liquidar(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        array $calculo,
        float $prestamos = 0
    ): NominaLiquidacionComision {
        $bonoMeta = $this->metasQuincena->bonoComisionResponsable(
            (int) $empleado->id,
            $periodo->fecha_inicio,
            $periodo->fecha_fin
        );
        $abonos = $this->aplicarAbonos($periodo, $empleado)
            + $this->ajustes->aplicarComision($periodo, $empleado, NominaEmpleadoAjuste::TIPO_BONIFICACION)
            + (float) ($bonoMeta['total'] ?? 0);
        $descuentos = $this->aplicarDescuentos($periodo, $empleado)
            + $this->ajustes->aplicarComision($periodo, $empleado, NominaEmpleadoAjuste::TIPO_DEDUCCION)
            + $this->mercancia->aplicarComision($periodo, $empleado);
        $comisionTotal = round((float) ($calculo['total'] ?? 0), 2);
        $bruto = round($comisionTotal + $abonos, 2);
        $calculo['bono_productos_meta'] = (float) ($bonoMeta['total'] ?? 0);
        $calculo['bono_productos_meta_lineas'] = $bonoMeta['lineas'] ?? [];
        $modo = (string) ($calculo['modo'] ?? $empleado->modo_comision);
        $retencionPct = NominaConfig::getDecimal('retencion_comision_pct', 10);
        if ($empleado->exentoRetencionComision()) {
            $retencionPct = 0.0;
            $retenible = 0.0;
        } elseif ($modo === NominaEmpleado::COMISION_SERVICIO_TECNICO) {
            // Retención solo sobre la parte de Otros productos (+ abonos), no sobre ST.
            $retenible = round(
                (float) ($calculo['comision_telefonia'] ?? 0)
                + (float) ($calculo['comision_otros'] ?? 0)
                + $abonos,
                2
            );
        } else {
            $retenible = $bruto;
        }
        $retencion = round($retenible * $retencionPct / 100, 2);
        $prestamos = round($prestamos, 2);
        $totalPagar = NominaLiquidacionComision::pisoPago($bruto - $retencion - $descuentos - $prestamos);
        $fechaPago = $periodo->fecha_pago_comision
            ?? $periodo->fecha_fin?->copy()->addDays(3);

        $calculo['descuentos_lineas'] = $this->descuentoComentarios->lineasComisionDesdePeriodo($periodo, $empleado);

        return NominaLiquidacionComision::create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleado->id,
            'modo' => $calculo['modo'] ?? $empleado->modo_comision,
            'base_total' => $calculo['base'] ?? 0,
            'base_telefonia' => $calculo['base_telefonia'] ?? 0,
            'base_otros' => $calculo['base_otros'] ?? 0,
            'pct_telefonia' => $calculo['pct_telefonia'] ?? 0,
            'pct_otros' => $calculo['pct_otros'] ?? 0,
            'comision_telefonia' => $calculo['comision_telefonia'] ?? 0,
            'comision_otros' => $calculo['comision_otros'] ?? 0,
            'comision_total' => $comisionTotal,
            'abonos' => $abonos,
            'retencion_pct' => $retencionPct,
            'retencion' => $retencion,
            'descuentos' => $descuentos,
            'prestamos' => $prestamos,
            'total_pagar' => $totalPagar,
            'fecha_pago' => $fechaPago?->toDateString(),
            'snapshot' => $calculo,
        ]);
    }

    private function aplicarAbonos(NominaPeriodo $periodo, NominaEmpleado $empleado): float
    {
        if (! Schema::hasTable('nomina_comision_abonos')) {
            return 0.0;
        }

        $query = NominaComisionAbono::query()
            ->where('empleado_id', $empleado->id)
            ->where('estado', '!=', 'CANCELADO')
            ->where(function ($q) use ($periodo) {
                // Ya vinculados a esta quincena, o pendientes en rango, o pendientes
                // asignados explícitamente (periodo_id) aunque la fecha esté fuera.
                $q->where(function ($ya) use ($periodo) {
                    $ya->where('periodo_id', $periodo->id)
                        ->whereIn('estado', ['PENDIENTE', 'APLICADO']);
                })->orWhere(function ($q2) use ($periodo) {
                    [$desde, $hasta] = $this->rangoFechasComision($periodo);
                    $q2->where('estado', 'PENDIENTE')
                        ->whereNull('periodo_id')
                        ->whereDate('fecha', '>=', $desde)
                        ->whereDate('fecha', '<=', $hasta);
                });
            });
        $this->deudas->aplicarExclusionAQuery($query, $periodo, NominaPeriodoExclusion::ENTIDAD_ABONO_COMISION);
        $items = $query->get();

        foreach ($items as $item) {
            if ($item->estado === 'APLICADO' && (int) $item->periodo_id === (int) $periodo->id) {
                continue;
            }
            $item->update([
                'estado' => 'APLICADO',
                'periodo_id' => $periodo->id,
            ]);
        }

        return round((float) $items->sum('monto'), 2);
    }

    private function aplicarDescuentos(NominaPeriodo $periodo, NominaEmpleado $empleado): float
    {
        if (! Schema::hasTable('nomina_comision_descuentos')) {
            return 0.0;
        }

        $query = NominaComisionDescuento::query()
            ->where('empleado_id', $empleado->id)
            ->where('tipo', '!=', 'PRESTAMO')
            ->where('estado', '!=', 'CANCELADO')
            ->where(function ($q) use ($periodo) {
                $q->where(function ($ya) use ($periodo) {
                    $ya->where('periodo_id', $periodo->id)
                        ->whereIn('estado', ['PENDIENTE', 'APLICADO']);
                })->orWhere(function ($q2) use ($periodo) {
                    [$desde, $hasta] = $this->rangoFechasComision($periodo);
                    $q2->where('estado', 'PENDIENTE')
                        ->whereNull('periodo_id')
                        ->whereDate('fecha', '>=', $desde)
                        ->whereDate('fecha', '<=', $hasta);
                });
            })
            ->where(function ($q) {
                // Faltante de caja: solo si ya se decidió descontar en comisión.
                $q->where('tipo', '!=', 'FALTANTE')
                    ->orWhere(function ($f) {
                        $f->where('tipo', 'FALTANTE');
                        if (Schema::hasColumn('nomina_comision_descuentos', 'decision')) {
                            $f->where('decision', NominaComisionDescuento::DECISION_DESCONTAR);
                        }
                        if (Schema::hasColumn('nomina_comision_descuentos', 'destino')) {
                            $f->where(function ($d) {
                                $d->where('destino', NominaComisionDescuento::DESTINO_COMISION)
                                    ->orWhereNull('destino');
                            });
                        }
                    });
            });
        $this->deudas->aplicarExclusionAQuery($query, $periodo, NominaPeriodoExclusion::ENTIDAD_COMISION_DESCUENTO);
        $items = $query->get();

        foreach ($items as $item) {
            if ($item->estado === 'APLICADO' && (int) $item->periodo_id === (int) $periodo->id) {
                continue;
            }
            $item->update([
                'estado' => 'APLICADO',
                'periodo_id' => $periodo->id,
            ]);
        }

        return round((float) $items->sum('monto'), 2);
    }

    /**
     * @return array{0:string,1:string}
     */
    private function rangoFechasComision(NominaPeriodo $periodo): array
    {
        $inicio = $periodo->fecha_inicio->toDateString();
        $fin = $periodo->fecha_fin->toDateString();
        $pago = $periodo->fecha_pago_comision?->toDateString()
            ?? $periodo->fecha_fin?->copy()->addDays(3)->toDateString();

        if ($pago && $pago > $fin) {
            $fin = $pago;
        }

        return [$inicio, $fin];
    }

    /**
     * Vuelve a sumar bonos de la liquidación sin releer ventas.
     * Sirve cuando se agrega un bono y la comisión de la quincena ya está calculada.
     */
    public function refrescarAbonosLiquidacion(NominaPeriodo $periodo, NominaEmpleado $empleado): ?NominaLiquidacionComision
    {
        $liq = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->first();
        if (! $liq) {
            return null;
        }

        $this->ajustes->aplicarComision($periodo, $empleado, NominaEmpleadoAjuste::TIPO_BONIFICACION);
        $abonosAjuste = $this->ajustes->totalAplicado(
            $periodo,
            $empleado,
            NominaEmpleadoAjuste::DESTINO_COMISION,
            NominaEmpleadoAjuste::TIPO_BONIFICACION
        );
        $bonoMeta = $this->metasQuincena->bonoComisionResponsable(
            (int) $empleado->id,
            $periodo->fecha_inicio,
            $periodo->fecha_fin
        );
        $abonos = round($abonosAjuste + $this->aplicarAbonos($periodo, $empleado) + (float) ($bonoMeta['total'] ?? 0), 2);
        $comisionTotal = round((float) $liq->comision_total, 2);
        $bruto = round($comisionTotal + $abonos, 2);
        $modo = (string) ($liq->modo ?: $empleado->modo_comision);
        $retencionPct = (float) ($liq->retencion_pct ?? NominaConfig::getDecimal('retencion_comision_pct', 10));

        if ($empleado->exentoRetencionComision()) {
            $retencionPct = 0.0;
            $retenible = 0.0;
        } elseif ($modo === NominaEmpleado::COMISION_SERVICIO_TECNICO) {
            $retenible = round((float) $liq->comision_telefonia + (float) $liq->comision_otros + $abonos, 2);
        } else {
            $retenible = $bruto;
        }

        $retencion = round($retenible * $retencionPct / 100, 2);
        $totalPagar = NominaLiquidacionComision::pisoPago(
            $bruto - $retencion - (float) $liq->descuentos - (float) $liq->prestamos
        );

        $liq->forceFill([
            'abonos' => $abonos,
            'retencion_pct' => $retencionPct,
            'retencion' => $retencion,
            'total_pagar' => $totalPagar,
        ])->save();

        return $liq->fresh();
    }
}
