<?php

namespace App\Services\Nomina;

use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaEmpleadoAjuste;
use App\Models\Nomina\NominaEmpresa;
use App\Models\Nomina\NominaInasistencia;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaPeriodoAjuste;
use App\Models\Nomina\NominaPeriodoAjusteLinea;
use App\Models\Nomina\NominaRegistro;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ajuste de nómina de período: salario, inasistencia de más, bonificación o deducción faltante.
 * Misma lógica de pago que el diferencial de comisión:
 * - Crédito (salario / inasistencia / bono) + No se le pagó → el TXT paga el monto.
 * - Ya se le pagó → se registra en la quincena; el TXT no vuelve a pagar.
 * Las deducciones solo se registran (no generan pago en TXT).
 */
class PayrollPeriodAdjustmentService
{
    public function __construct(
        private AjusteService $ajustes,
        private PayrollPeriodService $periods,
    ) {
    }

    /** @return Collection<int, NominaRegistro> */
    public function registros(NominaPeriodo $periodo): Collection
    {
        return NominaRegistro::query()
            ->where('periodo_id', $periodo->id)
            ->with(['empleado.cliente', 'empleado.empresa', 'empleado.sedeCatalogo', 'empleado.cargoCatalogo'])
            ->get()
            ->filter(fn (NominaRegistro $r) => $r->empleado !== null)
            ->sortBy(fn (NominaRegistro $r) => mb_strtolower($r->empleado->nombre()))
            ->values();
    }

    /**
     * Inasistencias vigentes de la quincena por empleado.
     *
     * @return Collection<int, array{cantidad:float,monto:float,valor_dia:float}>
     */
    public function resumenInasistencias(NominaPeriodo $periodo): Collection
    {
        return NominaInasistencia::query()
            ->where('nomina_periodo_id', $periodo->id)
            ->where(function ($q) {
                $q->whereNull('estado')->orWhere('estado', '!=', 'CANCELADO');
            })
            ->get(['empleado_id', 'cantidad', 'monto', 'valor_unitario'])
            ->groupBy(fn ($r) => (int) $r->empleado_id)
            ->map(function (Collection $grupo) {
                $cantidad = round((float) $grupo->sum('cantidad'), 2);
                $monto = round((float) $grupo->sum('monto'), 2);
                $valorDia = $cantidad > 0
                    ? round($monto / $cantidad, 2)
                    : round((float) $grupo->avg('valor_unitario'), 2);

                return [
                    'cantidad' => $cantidad,
                    'monto' => $monto,
                    'valor_dia' => $valorDia,
                ];
            });
    }

    /**
     * @param  array<int, array{tipo:string,monto:float,no_pagado:bool,detalle?:?string}>  $filas  empleado_id => datos
     * @return Collection<int, array<string, mixed>>
     */
    public function previsualizar(NominaPeriodo $periodo, array $filas): Collection
    {
        $regs = $this->registros($periodo)->keyBy(fn (NominaRegistro $r) => (int) $r->empleado_id);
        $inas = $this->resumenInasistencias($periodo);

        return collect($filas)
            ->map(function (array $fila, int $empleadoId) use ($regs, $inas) {
                $reg = $regs->get($empleadoId);
                if (! $reg) {
                    return null;
                }
                $tipo = NominaPeriodoAjusteLinea::normalizarTipo($fila['tipo'] ?? null);
                $salarioQuincena = round((float) $reg->salario_base, 2);
                $salarioNuevo = array_key_exists('salario_nuevo', $fila) && $fila['salario_nuevo'] !== null
                    ? round((float) $fila['salario_nuevo'], 2)
                    : null;
                $diasDevolver = array_key_exists('inasistencias_devolver', $fila) && $fila['inasistencias_devolver'] !== null
                    ? round((float) $fila['inasistencias_devolver'], 2)
                    : null;
                $resumenIna = $inas->get($empleadoId);
                $monto = round((float) $fila['monto'], 2);
                $salarioSubio = true;

                if ($tipo === NominaPeriodoAjusteLinea::TIPO_SALARIO && $salarioNuevo !== null) {
                    $diff = round($salarioNuevo - $salarioQuincena, 2);
                    $monto = abs($diff);
                    $salarioSubio = $diff >= 0;
                }

                if ($tipo === NominaPeriodoAjusteLinea::TIPO_INASISTENCIA && $diasDevolver !== null && $resumenIna) {
                    $cargadas = (float) $resumenIna['cantidad'];
                    $dias = min(max(0.0, $diasDevolver), $cargadas);
                    $monto = round($dias * (float) $resumenIna['valor_dia'], 2);
                    $diasDevolver = $dias;
                }

                $noPagado = (bool) $fila['no_pagado'];
                $esCredito = NominaPeriodoAjusteLinea::esCreditoTipo($tipo) && $salarioSubio;
                $aPagar = ($esCredito && $noPagado) ? max(0.0, $monto) : 0.0;

                return [
                    'empleado_id' => $empleadoId,
                    'tipo' => $tipo,
                    'monto' => $monto,
                    'no_pagado' => $noPagado,
                    'total_nomina' => (float) $reg->total_pagar,
                    'salario_quincena' => $salarioQuincena,
                    'salario_nuevo' => $salarioNuevo,
                    'inasistencias_cargadas' => $resumenIna['cantidad'] ?? 0.0,
                    'inasistencias_devolver' => $diasDevolver,
                    'es_credito' => $esCredito,
                    'a_pagar' => $aPagar,
                    'detalle' => trim((string) ($fila['detalle'] ?? '')) ?: null,
                    'empleado' => $reg->empleado,
                ];
            })
            ->filter()
            ->filter(fn (array $f) => $f['monto'] > 0)
            ->values();
    }

    /**
     * @param  array<int, array{tipo:string,monto:float,no_pagado:bool,detalle?:?string}>  $filas
     */
    public function crear(
        NominaPeriodo $periodo,
        string $motivo,
        string $fechaPago,
        float $tasaBcv,
        array $filas,
        ?int $userId
    ): NominaPeriodoAjuste {
        $lineas = $this->previsualizar($periodo, $filas);
        if ($lineas->isEmpty()) {
            throw ValidationException::withMessages([
                'empleados' => 'Selecciona al menos una persona e indica un monto mayor a cero.',
            ]);
        }

        return DB::transaction(function () use ($periodo, $motivo, $fechaPago, $tasaBcv, $lineas, $userId) {
            $ajuste = NominaPeriodoAjuste::query()->create([
                'periodo_id' => $periodo->id,
                'motivo' => $motivo,
                'fecha_pago' => $fechaPago,
                'tasa_bcv' => $tasaBcv,
                'created_by' => $userId,
            ]);

            foreach ($lineas as $fila) {
                /** @var NominaEmpleado $empleado */
                $empleado = $fila['empleado'];
                $tipoLinea = NominaPeriodoAjusteLinea::normalizarTipo($fila['tipo'] ?? null);
                $etiquetaConcepto = NominaPeriodoAjusteLinea::etiquetaDe($tipoLinea);
                $esCredito = (bool) ($fila['es_credito'] ?? NominaPeriodoAjusteLinea::esCreditoTipo($tipoLinea));
                $empleadoAjuste = $this->ajustes->create($empleado, [
                    'tipo' => $esCredito
                        ? NominaEmpleadoAjuste::TIPO_BONIFICACION
                        : NominaEmpleadoAjuste::TIPO_DEDUCCION,
                    'destino' => NominaEmpleadoAjuste::DESTINO_NOMINA,
                    'monto' => $fila['monto'],
                    'motivo' => $etiquetaConcepto.' · '.$motivo.($fila['detalle'] ? ' · '.$fila['detalle'] : ''),
                    'fecha' => $periodo->fecha_fin?->toDateString() ?: $fechaPago,
                ], $userId);

                $empleadoAjuste->update([
                    'estado' => NominaEmpleadoAjuste::APLICADO,
                    'nomina_periodo_id' => $periodo->id,
                    'quincena_inicio' => $periodo->fecha_inicio?->toDateString(),
                    'quincena_fin' => $periodo->fecha_fin?->toDateString(),
                    'etiqueta' => $periodo->etiqueta,
                ]);

                $ajuste->lineas()->create([
                    'empleado_id' => $fila['empleado_id'],
                    'tipo' => $tipoLinea,
                    'monto' => $fila['monto'],
                    'no_pagado' => $fila['no_pagado'],
                    'total_nomina' => $fila['total_nomina'],
                    'a_pagar' => $fila['a_pagar'],
                    'detalle' => $fila['detalle'],
                    'empleado_ajuste_id' => $empleadoAjuste->id,
                ]);
            }

            // Recalcular con el salario viejo + bono/deducción de la diferencia.
            // La ficha se actualiza después para no duplicar el monto en esta quincena.
            if (in_array($periodo->estado, [NominaPeriodo::CALCULADO, NominaPeriodo::APROBADO], true)) {
                $this->periods->recalcular($periodo, $userId);
            }

            foreach ($lineas as $fila) {
                if (($fila['tipo'] ?? '') !== NominaPeriodoAjusteLinea::TIPO_SALARIO) {
                    continue;
                }
                if ($fila['salario_nuevo'] === null) {
                    continue;
                }
                /** @var NominaEmpleado $empleado */
                $empleado = $fila['empleado'];
                $this->actualizarSalarioFicha($empleado, (float) $fila['salario_nuevo'], $userId);
            }

            return $ajuste->fresh(['lineas.empleado']);
        });
    }

    /**
     * Convierte el salario de quincena al valor de ficha según MENSUAL / QUINCENAL.
     */
    public function salarioFichaDesdeQuincena(NominaEmpleado $empleado, float $salarioQuincena): float
    {
        $salarioQuincena = round($salarioQuincena, 2);

        return match ($empleado->tipo_salario) {
            'MENSUAL' => round($salarioQuincena * 2, 2),
            default => $salarioQuincena,
        };
    }

    private function actualizarSalarioFicha(NominaEmpleado $empleado, float $salarioQuincenaNuevo, ?int $userId): void
    {
        if ($empleado->tipo_salario === 'SOLO_COMISION') {
            return;
        }

        $nuevoFicha = $this->salarioFichaDesdeQuincena($empleado, $salarioQuincenaNuevo);
        $viejoFicha = round((float) $empleado->salario_base, 2);
        if (abs($nuevoFicha - $viejoFicha) < 0.005) {
            return;
        }

        $empleado->update(['salario_base' => $nuevoFicha]);

        if (class_exists(\App\Models\Nomina\NominaAuditLog::class)) {
            \App\Models\Nomina\NominaAuditLog::registrar('EMPLEADO_SALARIO_AJUSTE', 'empleado', $empleado->id, [
                'salario_base' => $viejoFicha,
            ], [
                'salario_base' => $nuevoFicha,
                'salario_quincena_nuevo' => round($salarioQuincenaNuevo, 2),
                'tipo_salario' => $empleado->tipo_salario,
                'user_id' => $userId,
            ]);
        }
    }

    public function eliminar(NominaPeriodoAjuste $ajuste, ?int $userId = null): void
    {
        DB::transaction(function () use ($ajuste) {
            $ajuste->load('lineas.empleadoAjuste');
            foreach ($ajuste->lineas as $linea) {
                if ($linea->empleadoAjuste && $linea->empleadoAjuste->estado !== NominaEmpleadoAjuste::CANCELADO) {
                    $linea->empleadoAjuste->update([
                        'estado' => NominaEmpleadoAjuste::CANCELADO,
                        'nomina_periodo_id' => null,
                        'motivo' => trim($linea->empleadoAjuste->motivo.' | Anulado al eliminar el ajuste de nómina'),
                    ]);
                }
            }
            $periodo = $ajuste->periodo;
            $ajuste->delete();

            if ($periodo && in_array($periodo->estado, [NominaPeriodo::CALCULADO, NominaPeriodo::APROBADO], true)) {
                $this->periods->recalcular($periodo, $userId);
            }
        });
    }

    /**
     * @return Collection<int, object{empresa:?NominaEmpresa,empleados:int,usd:float,personas:Collection}>
     */
    public function resumenPorEmpresa(NominaPeriodoAjuste $ajuste): Collection
    {
        return $ajuste->lineas
            ->filter(fn (NominaPeriodoAjusteLinea $l) => $l->empleado && (float) $l->a_pagar > 0)
            ->groupBy(fn (NominaPeriodoAjusteLinea $l) => (string) ($l->empleado->empresa_id ?: '0'))
            ->map(fn (Collection $grupo) => (object) [
                'empresa' => $grupo->first()->empleado->empresa,
                'empleados' => $grupo->count(),
                'usd' => round((float) $grupo->sum('a_pagar'), 2),
                'personas' => $grupo
                    ->map(fn (NominaPeriodoAjusteLinea $l) => (object) [
                        'id' => (int) $l->empleado_id,
                        'nombre' => $l->empleado->nombre(),
                        'cedula' => $l->empleado->cedula(),
                        'usd' => round((float) $l->a_pagar, 2),
                    ])
                    ->sortBy(fn ($p) => mb_strtolower($p->nombre))
                    ->values(),
            ])
            ->sortBy(fn ($f) => $f->empresa?->codigo ?? 'zzzz')
            ->values();
    }

    public function generarTxt(NominaPeriodoAjuste $ajuste, NominaEmpresa $empresa): string
    {
        $tasa = (float) $ajuste->tasa_bcv;
        if ($tasa <= 0) {
            throw ValidationException::withMessages([
                'tasa_bcv' => 'El ajuste no tiene tasa BCV.',
            ]);
        }

        $lineas = [];
        foreach ($ajuste->lineas as $linea) {
            if ((int) ($linea->empleado?->empresa_id) !== (int) $empresa->id) {
                continue;
            }
            $usd = (float) $linea->a_pagar;
            if ($usd <= 0) {
                continue;
            }
            $cedula = $linea->empleado->cedula();
            if (preg_replace('/\D+/', '', $cedula) === '') {
                continue;
            }
            $lineas[] = PayrollBankFileService::formatearLinea($cedula, round($usd * $tasa, 2), $ajuste->fecha_pago);
        }

        if ($lineas === []) {
            throw ValidationException::withMessages([
                'empresa' => 'Esa empresa no tiene montos a pagar en este ajuste.',
            ]);
        }

        return implode("\r\n", $lineas)."\r\n";
    }

    public function nombreArchivo(NominaPeriodoAjuste $ajuste, NominaEmpresa $empresa): string
    {
        return 'nomina_ajuste_'.$empresa->codigo.'_'.$ajuste->periodo_id.'_'.$ajuste->id
            .'_'.$ajuste->fecha_pago->format('Ymd').'.txt';
    }
}
