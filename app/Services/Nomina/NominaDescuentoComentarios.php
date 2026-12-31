<?php

namespace App\Services\Nomina;

use App\Models\Nomina\NominaAbonoSueldo;
use App\Models\Nomina\NominaComisionDescuento;
use App\Models\Nomina\NominaDeduccion;
use App\Models\Nomina\NominaDescuentoMercancia;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpleadoAjuste;
use App\Models\Nomina\NominaInasistencia;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaPrestamoAbono;
use App\Models\Nomina\NominaPrestamoCuota;
use App\Models\Nomina\NominaRegistro;
use Illuminate\Support\Facades\Schema;

class NominaDescuentoComentarios
{
    /** @var array<string, \Illuminate\Support\Collection<int|string, mixed>> */
    private array $bolsas = [];

    /**
     * @return list<array{tipo: string, comentario: string, monto: float, grupo: string}>
     */
    public function lineasNomina(NominaRegistro $registro): array
    {
        $desglose = $registro->desglose();
        $periodo = $registro->periodo;
        $empleado = $registro->empleado;
        if (! $periodo || ! $empleado) {
            return [];
        }

        if (! empty($desglose['descuentos_lineas']) && is_array($desglose['descuentos_lineas'])) {
            $lineas = array_values(array_filter(
                $this->normalizar($desglose['descuentos_lineas']),
                fn (array $l) => ! ($l['grupo'] === 'prestamo' && $this->esAbonoDeComision($l['comentario']))
            ));
            $tieneAdelanto = collect($lineas)->contains(fn (array $l) => $l['grupo'] === 'adelanto');
            $montoAdelanto = (float) ($desglose['abonos_sueldo'] ?? 0);
            // Snapshot viejo o incompleto: reconstruir adelantos desde la tabla real.
            if ($montoAdelanto > 0.009 && ! $tieneAdelanto) {
                $vivos = array_values(array_filter(
                    $this->lineasNominaDesdePeriodo($periodo, $empleado),
                    fn (array $l) => $l['grupo'] === 'adelanto'
                ));
                $lineas = array_values(array_merge($lineas, $vivos));
            }

            return $lineas;
        }

        return $this->lineasNominaDesdePeriodo($periodo, $empleado);
    }

    /**
     * @return list<array{tipo: string, comentario: string, monto: float, grupo: string}>
     */
    public function lineasNominaColumnaDeducciones(NominaRegistro $registro): array
    {
        return array_values(array_filter(
            $this->lineasNomina($registro),
            fn (array $l) => in_array($l['grupo'], ['deduccion', 'mercancia', 'faltante_caja'], true)
        ));
    }

    /**
     * @return list<array{tipo: string, comentario: string, monto: float, grupo: string}>
     */
    public function lineasComision(NominaLiquidacionComision $liq): array
    {
        $snap = $liq->snapshot ?? [];
        if (! empty($snap['descuentos_lineas']) && is_array($snap['descuentos_lineas'])) {
            return $this->normalizar($snap['descuentos_lineas']);
        }

        $periodo = $liq->periodo;
        $empleado = $liq->empleado;
        if (! $periodo || ! $empleado) {
            return [];
        }

        return $this->lineasComisionDesdePeriodo($periodo, $empleado);
    }

    /**
     * @return list<array{tipo: string, comentario: string, monto: float, grupo: string}>
     */
    public function lineasNominaDesdePeriodo(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        $lineas = [];

        $deudas = app(PayrollDebtLedgerService::class);
        $adelantosExcluidos = $deudas->idsExcluidos($periodo, \App\Models\Nomina\NominaPeriodoExclusion::ENTIDAD_ABONO_SUELDO);
        $iasExcluidas = $deudas->idsExcluidos($periodo, \App\Models\Nomina\NominaPeriodoExclusion::ENTIDAD_INASISTENCIA);
        foreach ($this->filas(NominaAbonoSueldo::class, $empleado->id, $periodo->id, 'nomina_periodo_id') as $row) {
            if (in_array((int) $row->id, $adelantosExcluidos, true)) {
                continue;
            }
            $lineas[] = $this->linea('Adelanto', $row->motivo ?? null, (float) $row->monto, 'adelanto');
        }
        foreach ($this->filas(NominaInasistencia::class, $empleado->id, $periodo->id, 'nomina_periodo_id') as $row) {
            if (in_array((int) $row->id, $iasExcluidas, true)) {
                continue;
            }
            $lineas[] = $this->linea('Inasistencia', $row->motivo ?? null, (float) $row->monto, 'inasistencia');
        }
        foreach ($this->mercanciaNomina($periodo)->get($empleado->id, []) as $row) {
            $lineas[] = $this->linea('Mercancía', $row->motivo ?? null, (float) $row->monto, 'mercancia');
        }
        foreach ($this->faltantesNomina($periodo, $empleado) as $row) {
            $lineas[] = $this->linea('Faltante de caja', $row->motivo ?? null, (float) $row->monto, 'faltante_caja');
        }
        if (Schema::hasTable('nomina_deducciones')) {
            $excluidas = app(PayrollDebtLedgerService::class)->idsExcluidos($periodo, \App\Models\Nomina\NominaPeriodoExclusion::ENTIDAD_OTRA_DEDUCCION);
            foreach ($this->filas(NominaDeduccion::class, $empleado->id, $periodo->id, 'nomina_periodo_id') as $row) {
                if (in_array((int) $row->id, $excluidas, true)) {
                    continue;
                }
                $lineas[] = $this->linea('Deducción', $row->motivo ?? null, (float) $row->monto, 'deduccion');
            }
        }
        foreach ($this->ajustesNomina($periodo)->get($empleado->id, []) as $row) {
            $lineas[] = $this->linea('Deducción', $row->motivo ?? null, (float) $row->monto, 'deduccion');
        }
        foreach ($this->prestamosNomina($periodo, $empleado) as $linea) {
            $lineas[] = $linea;
        }

        return $this->normalizar($lineas);
    }

    /**
     * @return list<array{tipo: string, comentario: string, monto: float, grupo: string}>
     */
    public function lineasComisionDesdePeriodo(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        $lineas = [];

        foreach ($this->descuentosComision($periodo)->get($empleado->id, []) as $row) {
            $tipoRaw = strtoupper((string) $row->tipo);
            $tipo = match ($tipoRaw) {
                'PRESTAMO' => 'Préstamo',
                'FALTANTE' => 'Faltante de caja',
                default => 'Descuento',
            };
            $grupo = match ($tipoRaw) {
                'PRESTAMO' => 'prestamo',
                'FALTANTE' => 'faltante_caja',
                default => 'descuento',
            };
            $lineas[] = $this->linea($tipo, $row->motivo ?? null, (float) $row->monto, $grupo, (int) $row->id, 'comision_descuento');
        }

        foreach ($this->ajustesComision($periodo)->get($empleado->id, []) as $row) {
            $lineas[] = $this->linea('Deducción', $row->motivo ?? null, (float) $row->monto, 'descuento', (int) $row->id, 'ajuste');
        }

        foreach ($this->mercanciaComision($periodo)->get($empleado->id, []) as $row) {
            $lineas[] = $this->linea('Mercancía', $row->motivo ?? null, (float) $row->monto, 'descuento', (int) $row->id, 'mercancia');
        }

        foreach ($this->planesComision($periodo)->get($empleado->id, []) as $row) {
            $lineas[] = $this->linea(
                'Préstamo',
                $row->etiqueta ?: ($row->prestamo->motivo ?? 'Préstamo'),
                (float) $row->monto,
                'prestamo',
                (int) $row->id,
                'plan'
            );
        }

        return $this->normalizar($lineas);
    }

    private function planesComision(NominaPeriodo $periodo): \Illuminate\Support\Collection
    {
        return $this->bolsa('planes-comision|'.$periodo->id, function () use ($periodo) {
            if (! Schema::hasTable('nomina_prestamo_planes')) {
                return collect();
            }

            return \App\Models\Nomina\NominaPrestamoPlan::query()
                ->with('prestamo')
                ->where('destino', \App\Models\Nomina\NominaPrestamoPlan::DESTINO_COMISION)
                ->where('estado', '!=', \App\Models\Nomina\NominaPrestamoPlan::CANCELADO)
                ->where('nomina_periodo_id', $periodo->id)
                ->orderBy('id')
                ->get()
                ->groupBy('empleado_id');
        });
    }

    /**
     * @param  class-string  $modelo
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    private function filas(string $modelo, int $empleadoId, int $periodoId, string $periodoCol)
    {
        if (! Schema::hasTable((new $modelo)->getTable())) {
            return collect();
        }

        $bolsa = $this->bolsa($modelo.'|'.$periodoCol.'|'.$periodoId, function () use ($modelo, $periodoCol, $periodoId) {
            return $modelo::query()
                ->where($periodoCol, $periodoId)
                ->orderBy('id')
                ->get()
                ->groupBy('empleado_id');
        });

        return $bolsa->get($empleadoId, collect());
    }

    /**
     * @return list<array{tipo: string, comentario: string, monto: float, grupo: string}>
     */
    private function prestamosNomina(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        $lineas = [];
        foreach ($this->cuotasPeriodo($periodo)->get($empleado->id, []) as $cuota) {
                $monto = (float) ($cuota->abono?->monto ?? $cuota->monto_pagado ?? 0);
                if ($monto <= 0 || $this->esAbonoDeComision($cuota->abono?->observacion)) {
                    continue;
                }
                $comentario = $cuota->abono?->observacion
                    ?: $cuota->prestamo?->motivo
                    ?: 'Cuota de préstamo';
                $lineas[] = $this->linea('Préstamo', $comentario, $monto, 'prestamo');
        }

        foreach ($this->abonosPeriodo($periodo)->get($empleado->id, []) as $abono) {
                if ($abono->cuota_id || $this->esAbonoDeComision($abono->observacion)) {
                    continue;
                }
                $lineas[] = $this->linea(
                    'Préstamo',
                    $abono->observacion ?: $abono->prestamo?->motivo,
                    (float) $abono->monto,
                    'prestamo'
                );
        }

        return $lineas;
    }

    /** Las cuotas cobradas de la comisión se registran como abono de nómina con esta observación. */
    private function esAbonoDeComision(?string $observacion): bool
    {
        return str_starts_with(mb_strtolower(trim((string) $observacion)), 'descuento de comisión');
    }

    /**
     * @param  callable(): \Illuminate\Support\Collection  $cargar
     */
    private function bolsa(string $clave, callable $cargar): \Illuminate\Support\Collection
    {
        if (! array_key_exists($clave, $this->bolsas)) {
            $this->bolsas[$clave] = $cargar();
        }

        return $this->bolsas[$clave];
    }

    private function mercanciaNomina(NominaPeriodo $periodo): \Illuminate\Support\Collection
    {
        return $this->bolsa('mercancia-nomina|'.$periodo->id, function () use ($periodo) {
            if (! Schema::hasTable('nomina_descuentos_mercancia')) {
                return collect();
            }

            $query = NominaDescuentoMercancia::query()
                ->where('nomina_periodo_id', $periodo->id)
                ->where(function ($q) {
                    $q->where('destino', NominaDescuentoMercancia::DESTINO_NOMINA)->orWhereNull('destino');
                });
            app(PayrollDebtLedgerService::class)->aplicarExclusionAQuery(
                $query,
                $periodo,
                \App\Models\Nomina\NominaPeriodoExclusion::ENTIDAD_MERCANCIA
            );

            return $query
                ->orderBy('id')
                ->get()
                ->groupBy('empleado_id');
        });
    }

    /**
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    private function faltantesNomina(NominaPeriodo $periodo, NominaEmpleado $empleado): \Illuminate\Support\Collection
    {
        $filas = $this->bolsa('faltantes|'.$periodo->id, function () use ($periodo) {
            if (! Schema::hasTable('nomina_comision_descuentos')) {
                return collect();
            }

            $query = NominaComisionDescuento::query()
                ->where('periodo_id', $periodo->id)
                ->where('tipo', 'FALTANTE');
            app(PayrollDebtLedgerService::class)->aplicarExclusionAQuery(
                $query,
                $periodo,
                \App\Models\Nomina\NominaPeriodoExclusion::ENTIDAD_COMISION_DESCUENTO
            );

            return $query
                ->orderBy('id')
                ->get()
                ->groupBy('empleado_id');
        })->get($empleado->id, collect());

        if (! Schema::hasColumn('nomina_comision_descuentos', 'destino')) {
            return $empleado->generaComision() ? collect() : $filas;
        }

        return $filas->filter(function ($row) use ($empleado) {
            if ($row->destino === NominaComisionDescuento::DESTINO_NOMINA) {
                return true;
            }

            return $row->destino === null && ! $empleado->generaComision();
        })->values();
    }

    private function ajustesNomina(NominaPeriodo $periodo): \Illuminate\Support\Collection
    {
        return $this->bolsa('ajustes-nomina|'.$periodo->id, function () use ($periodo) {
            if (! Schema::hasTable('nomina_empleado_ajustes')) {
                return collect();
            }

            $query = NominaEmpleadoAjuste::query()
                ->where('nomina_periodo_id', $periodo->id)
                ->where('destino', NominaEmpleadoAjuste::DESTINO_NOMINA)
                ->where('tipo', NominaEmpleadoAjuste::TIPO_DEDUCCION);
            app(\App\Services\Nomina\PayrollDebtLedgerService::class)->aplicarExclusionAQuery(
                $query,
                $periodo,
                \App\Models\Nomina\NominaPeriodoExclusion::ENTIDAD_AJUSTE
            );

            return $query
                ->orderBy('id')
                ->get()
                ->groupBy('empleado_id');
        });
    }

    private function descuentosComision(NominaPeriodo $periodo): \Illuminate\Support\Collection
    {
        return $this->bolsa('descuentos-comision|'.$periodo->id, function () use ($periodo) {
            if (! Schema::hasTable('nomina_comision_descuentos')) {
                return collect();
            }

            return NominaComisionDescuento::query()
                ->where('periodo_id', $periodo->id)
                ->where(function ($q) {
                    $q->where('tipo', '!=', 'FALTANTE')
                        ->orWhere(function ($f) {
                            $f->where('tipo', 'FALTANTE');
                            if (Schema::hasColumn('nomina_comision_descuentos', 'destino')) {
                                $f->where(function ($d) {
                                    $d->where('destino', NominaComisionDescuento::DESTINO_COMISION)
                                        ->orWhereNull('destino');
                                });
                            }
                        });
                })
                ->orderBy('id')
                ->get()
                ->groupBy('empleado_id');
        });
    }

    private function ajustesComision(NominaPeriodo $periodo): \Illuminate\Support\Collection
    {
        return $this->bolsa('ajustes-comision|'.$periodo->id, function () use ($periodo) {
            if (! Schema::hasTable('nomina_empleado_ajustes')) {
                return collect();
            }

            return NominaEmpleadoAjuste::query()
                ->where('nomina_periodo_id', $periodo->id)
                ->where('destino', NominaEmpleadoAjuste::DESTINO_COMISION)
                ->where('tipo', NominaEmpleadoAjuste::TIPO_DEDUCCION)
                ->orderBy('id')
                ->get()
                ->groupBy('empleado_id');
        });
    }

    private function mercanciaComision(NominaPeriodo $periodo): \Illuminate\Support\Collection
    {
        return $this->bolsa('mercancia-comision|'.$periodo->id, function () use ($periodo) {
            if (! Schema::hasTable('nomina_descuentos_mercancia')) {
                return collect();
            }

            return NominaDescuentoMercancia::query()
                ->where('nomina_periodo_id', $periodo->id)
                ->where('destino', NominaDescuentoMercancia::DESTINO_COMISION)
                ->orderBy('id')
                ->get()
                ->groupBy('empleado_id');
        });
    }

    private function cuotasPeriodo(NominaPeriodo $periodo): \Illuminate\Support\Collection
    {
        return $this->bolsa('cuotas|'.$periodo->id, function () use ($periodo) {
            if (! Schema::hasTable('nomina_prestamo_cuotas')) {
                return collect();
            }

            return NominaPrestamoCuota::query()
                ->where('nomina_periodo_id', $periodo->id)
                ->with(['prestamo', 'abono'])
                ->get()
                ->groupBy(fn ($cuota) => (int) ($cuota->prestamo->empleado_id ?? 0));
        });
    }

    private function abonosPeriodo(NominaPeriodo $periodo): \Illuminate\Support\Collection
    {
        return $this->bolsa('abonos|'.$periodo->id, function () use ($periodo) {
            if (! Schema::hasTable('nomina_prestamo_abonos')) {
                return collect();
            }

            return NominaPrestamoAbono::query()
                ->where('tipo', NominaPrestamoAbono::TIPO_NOMINA)
                ->whereDate('fecha', '>=', $periodo->fecha_inicio->toDateString())
                ->whereDate('fecha', '<=', $periodo->fecha_fin->toDateString())
                ->with('prestamo')
                ->get()
                ->groupBy(fn ($abono) => (int) ($abono->prestamo->empleado_id ?? 0));
        });
    }

    /**
     * @param  list<array<string, mixed>>  $lineas
     * @return list<array{tipo: string, comentario: string, monto: float, grupo: string, id:?int, origen:?string}>
     */
    private function normalizar(array $lineas): array
    {
        $out = [];
        foreach ($lineas as $linea) {
            $monto = round((float) ($linea['monto'] ?? 0), 2);
            if ($monto == 0.0) {
                continue;
            }
            $out[] = $this->linea(
                (string) ($linea['tipo'] ?? 'Descuento'),
                $linea['comentario'] ?? null,
                $monto,
                (string) ($linea['grupo'] ?? 'descuento'),
                isset($linea['id']) ? (int) $linea['id'] : null,
                isset($linea['origen']) ? (string) $linea['origen'] : null
            );
        }

        return $out;
    }

    /**
     * @return array{tipo: string, comentario: string, monto: float, grupo: string, id:?int, origen:?string}
     */
    private function linea(string $tipo, ?string $comentario, float $monto, string $grupo, ?int $id = null, ?string $origen = null): array
    {
        $comentario = trim((string) $comentario);

        return [
            'tipo' => $tipo,
            'comentario' => $comentario !== '' ? $comentario : 'Sin comentario',
            'monto' => round($monto, 2),
            'grupo' => $grupo,
            'id' => $id,
            'origen' => $origen,
        ];
    }
}
