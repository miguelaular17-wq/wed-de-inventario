<?php

namespace App\Services\Nomina;

use App\Models\Nomina\NominaAbonoSueldo;
use App\Models\Nomina\NominaAuditLog;
use App\Models\Nomina\NominaComisionDescuento;
use App\Models\Nomina\NominaEmpleadoAjuste;
use App\Models\Nomina\NominaDeduccion;
use App\Models\Nomina\NominaDescuentoMercancia;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaHoraExtra;
use App\Models\Nomina\NominaInasistencia;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaPeriodoExclusion;
use App\Models\Nomina\NominaPrestamoCuota;
use App\Models\Nomina\NominaPrestamoPlan;
use App\Models\Nomina\NominaRegistro;
use App\Services\BcvRateService;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollPeriodService
{
    public function __construct(
        private SalaryAdvanceService $quincenas,
        private PayrollDeductionService $deductions,
        private CommissionCalculationService $commissions,
        private CommissionSettlementService $settlements,
        private LoanDiscountPlanService $loanPlans,
        private AjusteService $ajustes,
        private MerchandiseDeductionService $mercancia,
        private NominaDescuentoComentarios $descuentoComentarios,
        private FaltanteCajaService $faltanteCaja,
        private AttendanceService $attendance,
        private BcvRateService $bcv,
    ) {
    }

    public function abrir(Carbon|string $fecha, ?int $usuarioId = null): NominaPeriodo
    {
        $quincena = $this->quincenas->quincenaDe($fecha);

        return DB::transaction(function () use ($quincena, $usuarioId) {
            $solapado = NominaPeriodo::query()
                ->whereDate('fecha_inicio', '<=', $quincena['fin']->toDateString())
                ->whereDate('fecha_fin', '>=', $quincena['inicio']->toDateString())
                ->exists();

            if ($solapado) {
                throw ValidationException::withMessages([
                    'fecha' => 'Ya existe un período para esa quincena.',
                ]);
            }

            $periodo = NominaPeriodo::create([
                'fecha_inicio' => $quincena['inicio']->toDateString(),
                'fecha_fin' => $quincena['fin']->toDateString(),
                'fecha_pago_comision' => $quincena['fin']->copy()->addDays(3)->toDateString(),
                'etiqueta' => $quincena['etiqueta'],
                'estado' => NominaPeriodo::ABIERTO,
            ]);

            NominaAuditLog::registrar('PERIODO_ABRIR', 'periodo', $periodo->id, null, [
                'etiqueta' => $periodo->etiqueta,
                'estado' => $periodo->estado,
                'usuario_id' => $usuarioId,
            ]);

            return $periodo;
        });
    }

    /**
     * @param  list<int>  $descontarEmpleadoIds  Atajo: descuenta todas las cuotas pendientes de esos empleados.
     * @param  list<array{cuota_id:int, monto?:float|null, destino?:string|null}>  $descuentosCuotas
     */
    public function calcular(
        NominaPeriodo $periodo,
        ?int $usuarioId = null,
        array $descontarEmpleadoIds = [],
        array $descuentosCuotas = [],
        bool $formularioPresente = false
    ): NominaPeriodo {
        $descontarEmpleadoIds = array_values(array_unique(array_map('intval', $descontarEmpleadoIds)));

        return DB::transaction(function () use ($periodo, $usuarioId, $descontarEmpleadoIds, $descuentosCuotas, $formularioPresente) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);
            $this->exigirEstado($periodo, NominaPeriodo::ABIERTO, 'calcular');

            $empleados = NominaEmpleado::query()
                ->with(['cliente', 'sedeCatalogo', 'vendedores'])
                ->where('estado', 'ACTIVO')
                ->where(function ($query) use ($periodo) {
                    $query->whereNull('fecha_ingreso')
                        ->orWhereDate('fecha_ingreso', '<=', $periodo->fecha_fin->toDateString());
                })
                ->orderBy('id')
                ->get();

            if ($empleados->isEmpty()) {
                throw ValidationException::withMessages([
                    'periodo' => 'No hay empleados activos para calcular esta quincena.',
                ]);
            }

            $this->deductions->aplicarAdelantosYAsistencia(
                $periodo->id,
                $periodo->fecha_inicio,
                $periodo->fecha_fin
            );
            $this->commissions->limpiarPeriodo($periodo);
            $this->settlements->limpiarPeriodo($periodo);
            $this->deductions->aplicarFaltantesCajaSinComision($periodo->id);

            $planes = $this->loanPlans->paraCalcular($periodo);
            if ($descuentosCuotas === [] && $descontarEmpleadoIds === [] && ! $formularioPresente) {
                $descuentosCuotas = $planes;
            } else {
                $descuentosCuotas = $this->loanPlans->completarDestinos($descuentosCuotas, $planes);
            }

            $cuotasPendientes = $this->anexarCuotas(
                $this->deductions->cuotasPendientesDelRango($periodo->fecha_inicio, $periodo->fecha_fin),
                $descuentosCuotas
            );
            $porEmpleado = $this->resolverDescuentosPrestamo(
                $cuotasPendientes,
                $descontarEmpleadoIds,
                $descuentosCuotas
            );

            foreach ($empleados as $empleado) {
                $comisionable = $empleado->generaComision();
                $comision = $comisionable
                    ? $this->commissions->calcular($periodo, $empleado)
                    : [
                        'total' => 0.0,
                        'modo' => $empleado->modo_comision ?: NominaEmpleado::COMISION_NINGUNA,
                        'base' => 0.0,
                        'gastos' => 0.0,
                        'lineas' => 0,
                        'base_telefonia' => 0.0,
                        'base_otros' => 0.0,
                        'comision_telefonia' => 0.0,
                        'comision_otros' => 0.0,
                        'pct_telefonia' => 0.0,
                        'pct_otros' => 0.0,
                    ];
                $seleccion = $porEmpleado[$empleado->id] ?? ['cuotas' => collect(), 'montos' => [], 'destinos' => []];
                [$prestamosNomina, $prestamosComision] = $this->aplicarPrestamosSeleccion(
                    $empleado,
                    $seleccion,
                    $comision,
                    $periodo,
                    $usuarioId
                );
                [$libreNomina, $libreComision] = $this->loanPlans->aplicarLibresEmpleado(
                    $empleado,
                    $periodo,
                    $usuarioId
                );
                $prestamosNomina = round($prestamosNomina + $libreNomina, 2);
                $prestamosComision = round($prestamosComision + $libreComision, 2);
                if ($libreComision > 0) {
                    $this->registrarDescuentoPrestamoComision($periodo, $empleado, $libreComision, $usuarioId);
                }

                $liquidacion = $comisionable
                    ? $this->settlements->liquidar($periodo, $empleado, $comision, $prestamosComision)
                    : null;
                $desglose = $this->desglose($periodo, $empleado);
                $desglose['comision'] = $comision;
                $desglose['liquidacion'] = $liquidacion ? [
                    'comision_total' => (float) $liquidacion->comision_total,
                    'abonos' => (float) $liquidacion->abonos,
                    'retencion' => (float) $liquidacion->retencion,
                    'descuentos' => (float) $liquidacion->descuentos,
                    'prestamos' => (float) $liquidacion->prestamos,
                    'total_pagar' => $liquidacion->totalPagarNeto(),
                    'fecha_pago' => $liquidacion->fecha_pago?->toDateString(),
                ] : [
                    'comision_total' => 0.0,
                    'abonos' => 0.0,
                    'retencion' => 0.0,
                    'descuentos' => 0.0,
                    'prestamos' => 0.0,
                    'total_pagar' => 0.0,
                    'fecha_pago' => null,
                ];
                $desglose['prestamos'] = $prestamosNomina;
                $desglose['prestamos_comision'] = $prestamosComision;

                $salarioInfo = $this->salarioDelPeriodo($empleado, $periodo);
                $salario = $salarioInfo['salario'];
                $desglose['valor_dia'] = $salarioInfo['valor_dia'];
                $desglose['dias_trabajados'] = $salarioInfo['dias_trabajados'];
                $desglose['salario_prorrateado'] = $salarioInfo['salario_prorrateado'];
                if ($salarioInfo['desde'] ?? null) {
                    $desglose['salario_desde'] = $salarioInfo['desde'];
                }
                $bonificacionesNomina = $desglose['bonificaciones_nomina'];
                $otrosIngresos = $desglose['horas_extras'] + $bonificacionesNomina;
                $totalDeducciones = $desglose['abonos_sueldo']
                    + $desglose['inasistencias']
                    + $desglose['mercancia']
                    + $desglose['faltante_caja']
                    + $desglose['otras_deducciones']
                    + $desglose['deducciones_ajuste_nomina']
                    + $prestamosNomina;
                $totalPagar = $salario + $otrosIngresos - $totalDeducciones;

                NominaRegistro::create([
                    'periodo_id' => $periodo->id,
                    'empleado_id' => $empleado->id,
                    'salario_base' => $salario,
                    'total_comisiones' => $liquidacion?->totalPagarNeto() ?? 0,
                    'total_bonificaciones' => $bonificacionesNomina,
                    'total_otros_ingresos' => $otrosIngresos,
                    'total_deducciones' => $totalDeducciones,
                    'total_ajustes' => $bonificacionesNomina - $desglose['deducciones_ajuste_nomina'],
                    'total_pagar' => $totalPagar,
                    'observaciones' => json_encode($desglose, JSON_UNESCAPED_UNICODE),
                ]);
            }

            $payload = [
                'estado' => NominaPeriodo::CALCULADO,
                'calculado_at' => now(),
                'calculado_por' => $usuarioId,
            ];
            if (Schema::hasColumn('nomina_periodos', 'tasa_bcv')) {
                // Nómina: congela la tasa del día de cierre de la quincena.
                // Recalcular comisiones después actualiza esta tasa al día del recálculo.
                $payload['tasa_bcv'] = $this->bcv->getRateForDate($periodo->fecha_fin);
            }
            $periodo->update($payload);

            $this->auditarTransicion($periodo, NominaPeriodo::ABIERTO, NominaPeriodo::CALCULADO);

            return $periodo->fresh('registros');
        });
    }

    /**
     * Aplica el descuento de préstamo a comisión ya programado, sin releer ventas.
     * Sirve cuando la quincena ya está calculada y las comisiones todavía no se pagaron.
     */
    public function aplicarPrestamosComisionSiCalculado(
        NominaEmpleado $empleado,
        array $quincena,
        ?int $usuarioId = null
    ): float {
        $inicio = $quincena['inicio'] instanceof Carbon
            ? $quincena['inicio']->toDateString()
            : Carbon::parse($quincena['inicio'])->toDateString();
        $fin = $quincena['fin'] instanceof Carbon
            ? $quincena['fin']->toDateString()
            : Carbon::parse($quincena['fin'])->toDateString();

        $periodo = NominaPeriodo::query()
            ->whereDate('fecha_inicio', $inicio)
            ->whereDate('fecha_fin', $fin)
            ->first();

        if (! $periodo
            || in_array($periodo->estado, [NominaPeriodo::ABIERTO, NominaPeriodo::CERRADO], true)
            || $periodo->comisionesPagadas()
        ) {
            return 0.0;
        }

        return DB::transaction(function () use ($periodo, $empleado, $usuarioId) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);
            $liq = NominaLiquidacionComision::query()
                ->where('periodo_id', $periodo->id)
                ->where('empleado_id', $empleado->id)
                ->lockForUpdate()
                ->first();
            if (! $liq) {
                return 0.0;
            }

            [, $aplicado] = $this->loanPlans->aplicarLibresEmpleado(
                $empleado,
                $periodo,
                $usuarioId,
                NominaPrestamoPlan::DESTINO_COMISION
            );
            $aplicado = round((float) $aplicado, 2);
            if ($aplicado <= 0) {
                return 0.0;
            }

            $this->registrarDescuentoPrestamoComision($periodo, $empleado, $aplicado, $usuarioId);

            $prestamos = round((float) $liq->prestamos + $aplicado, 2);
            $bruto = round((float) $liq->comision_total + (float) $liq->abonos, 2);
            $totalPagar = NominaLiquidacionComision::pisoPago(
                $bruto - (float) $liq->retencion - (float) $liq->descuentos - $prestamos
            );
            $snapshot = $liq->snapshot ?? [];
            $snapshot['descuentos_lineas'] = $this->descuentoComentarios->lineasComisionDesdePeriodo($periodo, $empleado);

            $liq->forceFill([
                'prestamos' => $prestamos,
                'total_pagar' => $totalPagar,
                'snapshot' => $snapshot,
            ])->save();

            $registro = NominaRegistro::query()
                ->where('periodo_id', $periodo->id)
                ->where('empleado_id', $empleado->id)
                ->first();
            if ($registro) {
                $desglose = $registro->desglose();
                $desglose['prestamos_comision'] = $prestamos;
                if (isset($desglose['liquidacion']) && is_array($desglose['liquidacion'])) {
                    $desglose['liquidacion']['prestamos'] = $prestamos;
                    $desglose['liquidacion']['total_pagar'] = $totalPagar;
                }
                $registro->update([
                    'total_comisiones' => $totalPagar,
                    'observaciones' => json_encode($desglose, JSON_UNESCAPED_UNICODE),
                ]);
            }

            NominaAuditLog::registrar('PRESTAMO_COMISION_APLICADO', 'periodo', $periodo->id, null, [
                'empleado_id' => $empleado->id,
                'monto' => $aplicado,
                'prestamos' => $prestamos,
                'total_pagar' => $totalPagar,
                'usuario_id' => $usuarioId,
            ]);

            return $aplicado;
        });
    }

    public function recalcularComisiones(NominaPeriodo $periodo, ?int $usuarioId = null): NominaPeriodo
    {
        return DB::transaction(function () use ($periodo, $usuarioId) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);
            $this->assertPuedeRecalcularComisiones($periodo);

            $this->deductions->revertirPrestamosComisionDelPeriodo($periodo->id);
            $this->loanPlans->deshacerComisionPeriodo($periodo->id);
            $this->ajustes->deshacerComisionPeriodo($periodo->id);
            $this->mercancia->deshacerComisionPeriodo($periodo->id);
            $this->commissions->limpiarPeriodo($periodo);
            $this->settlements->limpiarPeriodo($periodo);

            $empleados = $this->empleadosComisionables($periodo);
            $this->reliquidarComisiones($periodo, $empleados, $usuarioId);

            $payload = [];
            if (Schema::hasColumn('nomina_periodos', 'tasa_bcv')) {
                // Al recalcular comisiones se congela la tasa BCV del día del recálculo.
                $payload['tasa_bcv'] = $this->bcv->getRateForToday();
            }
            if ($payload !== []) {
                $periodo->update($payload);
            }

            NominaAuditLog::registrar('COMISION_RECALCULAR', 'periodo', $periodo->id, null, [
                'etiqueta' => $periodo->etiqueta,
                'estado' => $periodo->estado,
                'tasa_bcv' => $payload['tasa_bcv'] ?? $periodo->tasa_bcv,
                'usuario_id' => $usuarioId,
            ]);

            return $periodo->fresh();
        });
    }

    /**
     * Recalcula comisiones solo de los empleados indicados (p. ej. ajuste puntual).
     * Permite quincenas PAGADO: no toca al resto ni reabre el período.
     *
     * @param  list<int>  $empleadoIds
     */
    public function recalcularComisionesEmpleados(NominaPeriodo $periodo, array $empleadoIds, ?int $usuarioId = null): NominaPeriodo
    {
        $empleadoIds = array_values(array_unique(array_map('intval', $empleadoIds)));
        if ($empleadoIds === []) {
            throw ValidationException::withMessages([
                'empleados' => 'Selecciona al menos un empleado para recalcular.',
            ]);
        }

        return DB::transaction(function () use ($periodo, $empleadoIds, $usuarioId) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);
            $this->assertPuedeRecalcularComisiones($periodo);

            $this->deductions->revertirPrestamosComisionDeEmpleados($periodo->id, $empleadoIds);
            $this->loanPlans->deshacerComisionEmpleados($periodo->id, $empleadoIds);
            $this->ajustes->deshacerComisionEmpleados($periodo->id, $empleadoIds);
            $this->mercancia->deshacerComisionEmpleados($periodo->id, $empleadoIds);
            $this->commissions->limpiarEmpleados($periodo, $empleadoIds);
            $this->settlements->limpiarEmpleados($periodo, $empleadoIds);

            $empleados = $this->empleadosComisionables($periodo)
                ->whereIn('id', $empleadoIds)
                ->values();

            if ($empleados->isEmpty()) {
                throw ValidationException::withMessages([
                    'empleados' => 'Ninguno de los seleccionados tiene comisión activa en esta quincena.',
                ]);
            }

            $this->reliquidarComisiones($periodo, $empleados, $usuarioId);

            NominaAuditLog::registrar('COMISION_RECALCULAR_EMPLEADOS', 'periodo', $periodo->id, null, [
                'etiqueta' => $periodo->etiqueta,
                'estado' => $periodo->estado,
                'empleado_ids' => $empleados->pluck('id')->all(),
                'usuario_id' => $usuarioId,
            ]);

            return $periodo->fresh();
        });
    }

    private function assertPuedeRecalcularComisiones(NominaPeriodo $periodo): void
    {
        if ($periodo->estado === NominaPeriodo::CERRADO) {
            throw ValidationException::withMessages([
                'estado' => 'No se pueden recalcular comisiones de una quincena cerrada.',
            ]);
        }

        if ($periodo->estado === NominaPeriodo::ABIERTO) {
            throw ValidationException::withMessages([
                'estado' => 'Calcula la nómina primero. Después podrás recalcular solo las comisiones.',
            ]);
        }
    }

    /** @return \Illuminate\Support\Collection<int, NominaEmpleado> */
    private function empleadosComisionables(NominaPeriodo $periodo)
    {
        return NominaEmpleado::query()
            ->with(['cliente', 'sedeCatalogo', 'vendedores'])
            ->comisionables()
            ->where('estado', 'ACTIVO')
            ->where(function ($query) use ($periodo) {
                $query->whereNull('fecha_ingreso')
                    ->orWhereDate('fecha_ingreso', '<=', $periodo->fecha_fin->toDateString());
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, NominaEmpleado>  $empleados
     */
    private function reliquidarComisiones(NominaPeriodo $periodo, $empleados, ?int $usuarioId): void
    {
        $descuentosCuotas = $this->loanPlans->planesComisionPendientes($periodo);
        $cuotasPendientes = $this->anexarCuotas(collect(), $descuentosCuotas);
        $porEmpleado = $this->resolverDescuentosPrestamo($cuotasPendientes, [], $descuentosCuotas);

        foreach ($empleados as $empleado) {
            $comision = $this->commissions->calcular($periodo, $empleado);
            $seleccion = $porEmpleado[$empleado->id] ?? ['cuotas' => collect(), 'montos' => [], 'destinos' => []];
            [, $prestamosComision] = $this->aplicarPrestamosSeleccion(
                $empleado,
                $seleccion,
                $comision,
                $periodo,
                $usuarioId
            );
            [, $libreComision] = $this->loanPlans->aplicarLibresEmpleado(
                $empleado,
                $periodo,
                $usuarioId
            );
            $prestamosComision = round($prestamosComision + $libreComision, 2);
            if ($libreComision > 0) {
                $this->registrarDescuentoPrestamoComision($periodo, $empleado, $libreComision, $usuarioId);
            }
            $liquidacion = $this->settlements->liquidar($periodo, $empleado, $comision, $prestamosComision);

            $registro = NominaRegistro::query()
                ->where('periodo_id', $periodo->id)
                ->where('empleado_id', $empleado->id)
                ->first();

            if ($registro) {
                $desglose = $registro->desglose();
                $desglose['comision'] = $comision;
                $desglose['liquidacion'] = [
                    'comision_total' => (float) $liquidacion->comision_total,
                    'abonos' => (float) $liquidacion->abonos,
                    'retencion' => (float) $liquidacion->retencion,
                    'descuentos' => (float) $liquidacion->descuentos,
                    'prestamos' => (float) $liquidacion->prestamos,
                    'total_pagar' => $liquidacion->totalPagarNeto(),
                    'fecha_pago' => $liquidacion->fecha_pago?->toDateString(),
                ];
                $desglose['prestamos_comision'] = $prestamosComision;
                $registro->update([
                    'total_comisiones' => $liquidacion->totalPagarNeto(),
                    'observaciones' => json_encode($desglose, JSON_UNESCAPED_UNICODE),
                ]);
            }
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, NominaPrestamoCuota>  $cuotasPendientes
     * @param  list<int>  $descontarEmpleadoIds
     * @param  list<array{cuota_id:int, monto?:float|null, destino?:string|null}>  $descuentosCuotas
     * @return array<int, array{cuotas: \Illuminate\Support\Collection<int, NominaPrestamoCuota>, montos: array<int, float>, destinos: array<int, string|null>}>
     */
    private function resolverDescuentosPrestamo($cuotasPendientes, array $descontarEmpleadoIds, array $descuentosCuotas): array
    {
        $porId = $cuotasPendientes->keyBy('id');
        $resultado = [];

        $filas = array_values(array_filter($descuentosCuotas, function ($fila) {
            return is_array($fila) && (int) ($fila['cuota_id'] ?? 0) > 0;
        }));

        if ($filas !== []) {
            foreach ($filas as $fila) {
                $cuota = $porId->get((int) $fila['cuota_id']);
                if (! $cuota || ! $cuota->prestamo?->empleado) {
                    continue;
                }
                $empleadoId = (int) $cuota->prestamo->empleado_id;
                $saldo = $cuota->saldo();
                $monto = array_key_exists('monto', $fila) && $fila['monto'] !== null && $fila['monto'] !== ''
                    ? round((float) $fila['monto'], 2)
                    : $saldo;
                $monto = min(max($monto, 0), $saldo);
                if ($monto <= 0) {
                    continue;
                }
                if (! isset($resultado[$empleadoId])) {
                    $resultado[$empleadoId] = ['cuotas' => collect(), 'montos' => [], 'destinos' => []];
                }
                $resultado[$empleadoId]['cuotas']->push($cuota);
                $resultado[$empleadoId]['montos'][(int) $cuota->id] = $monto;
                $destino = $fila['destino'] ?? null;
                $resultado[$empleadoId]['destinos'][(int) $cuota->id] = in_array($destino, [
                    NominaPrestamoPlan::DESTINO_NOMINA,
                    NominaPrestamoPlan::DESTINO_COMISION,
                ], true) ? $destino : null;
            }

            return $resultado;
        }

        $cuotasPorEmpleado = $cuotasPendientes->groupBy(
            fn (NominaPrestamoCuota $cuota) => (int) $cuota->prestamo->empleado_id
        );
        foreach ($descontarEmpleadoIds as $empleadoId) {
            $grupo = $cuotasPorEmpleado->get($empleadoId, collect());
            if ($grupo->isEmpty()) {
                continue;
            }
            $resultado[$empleadoId] = [
                'cuotas' => $grupo->values(),
                'montos' => $grupo->mapWithKeys(fn (NominaPrestamoCuota $cuota) => [(int) $cuota->id => $cuota->saldo()])->all(),
                'destinos' => [],
            ];
        }

        return $resultado;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, NominaPrestamoCuota>  $cuotas
     * @param  list<array{cuota_id:int}>  $descuentosCuotas
     * @return \Illuminate\Support\Collection<int, NominaPrestamoCuota>
     */
    private function anexarCuotas($cuotas, array $descuentosCuotas)
    {
        $ids = collect($descuentosCuotas)
            ->map(fn ($fila) => (int) ($fila['cuota_id'] ?? 0))
            ->filter()
            ->unique()
            ->values();
        $faltan = $ids->diff($cuotas->pluck('id'));
        if ($faltan->isEmpty()) {
            return $cuotas;
        }

        $extra = NominaPrestamoCuota::query()
            ->with(['prestamo.empleado.cliente'])
            ->whereIn('id', $faltan->all())
            ->get();

        return $cuotas->concat($extra)->unique('id')->values();
    }

    /**
     * @param  array{cuotas: \Illuminate\Support\Collection<int, NominaPrestamoCuota>, montos: array<int, float>, destinos: array<int, string|null>}  $seleccion
     * @param  array<string, mixed>  $comision
     * @return array{0:float,1:float}
     */
    private function aplicarPrestamosSeleccion(
        NominaEmpleado $empleado,
        array $seleccion,
        array $comision,
        NominaPeriodo $periodo,
        ?int $usuarioId
    ): array {
        $cuotasNomina = collect();
        $cuotasComision = collect();
        $montosNomina = [];
        $montosComision = [];

        foreach ($seleccion['cuotas'] as $cuota) {
            $id = (int) $cuota->id;
            $destino = $seleccion['destinos'][$id]
                ?? $this->destinoAutomatico($empleado, $comision);
            if ($destino === NominaPrestamoPlan::DESTINO_COMISION && $empleado->generaComision()) {
                $cuotasComision->push($cuota);
                $montosComision[$id] = $seleccion['montos'][$id] ?? $cuota->saldo();
            } else {
                $cuotasNomina->push($cuota);
                $montosNomina[$id] = $seleccion['montos'][$id] ?? $cuota->saldo();
            }
        }

        $prestamosNomina = 0.0;
        $prestamosComision = 0.0;
        $aplicadas = [];

        if ($cuotasNomina->isNotEmpty()) {
            $abonos = $this->deductions->aplicarCuotas(
                $cuotasNomina,
                $periodo->id,
                $usuarioId,
                'Descuento de nómina',
                $montosNomina
            );
            $prestamosNomina = round(collect($abonos)->sum('monto'), 2);
            $aplicadas = array_merge($aplicadas, $cuotasNomina->pluck('id')->all());
        }

        if ($cuotasComision->isNotEmpty()) {
            $abonos = $this->deductions->aplicarCuotas(
                $cuotasComision,
                $periodo->id,
                $usuarioId,
                'Descuento de comisión',
                $montosComision
            );
            $prestamosComision = round(collect($abonos)->sum('monto'), 2);
            $this->registrarDescuentoPrestamoComision($periodo, $empleado, $prestamosComision, $usuarioId);
            $aplicadas = array_merge($aplicadas, $cuotasComision->pluck('id')->all());
        }

        $this->loanPlans->marcarAplicados($periodo, array_map('intval', $aplicadas));

        return [$prestamosNomina, $prestamosComision];
    }

    /**
     * @param  array<string, mixed>  $comision
     */
    private function destinoAutomatico(NominaEmpleado $empleado, array $comision): string
    {
        if ($empleado->generaComision() && (float) ($comision['total'] ?? 0) > 0) {
            return NominaPrestamoPlan::DESTINO_COMISION;
        }

        return NominaPrestamoPlan::DESTINO_NOMINA;
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{empleado: NominaEmpleado, cuotas: \Illuminate\Support\Collection<int, NominaPrestamoCuota>, total: float}>
     */
    public function empleadosConCuotasPendientes(NominaPeriodo $periodo)
    {
        $cuotas = $this->anexarCuotas(
            $this->deductions->cuotasPendientesDelRango($periodo->fecha_inicio, $periodo->fecha_fin),
            $this->loanPlans->paraCalcular($periodo)
        );

        return $cuotas
            ->filter(fn (NominaPrestamoCuota $cuota) => $cuota->prestamo?->empleado)
            ->groupBy(fn (NominaPrestamoCuota $cuota) => (int) $cuota->prestamo->empleado_id)
            ->map(function ($grupo) {
                return [
                    'empleado' => $grupo->first()->prestamo->empleado,
                    'cuotas' => $grupo->values(),
                    'total' => round($grupo->sum(fn (NominaPrestamoCuota $cuota) => $cuota->saldo()), 2),
                ];
            })
            ->sortBy(fn (array $fila) => mb_strtolower($fila['empleado']->nombre()))
            ->values();
    }

    public function revertirCalculo(NominaPeriodo $periodo, ?int $usuarioId = null): NominaPeriodo
    {
        return DB::transaction(function () use ($periodo, $usuarioId) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);

            if (! in_array($periodo->estado, [NominaPeriodo::CALCULADO, NominaPeriodo::APROBADO], true)) {
                throw ValidationException::withMessages([
                    'estado' => 'Solo se puede deshacer un cálculo en estado CALCULADO o APROBADO. Este período está '.$periodo->estado.'.',
                ]);
            }

            $desde = $periodo->estado;

            $this->deductions->deshacerPeriodo($periodo->id);
            $this->loanPlans->deshacerPeriodo($periodo->id);
            $this->commissions->limpiarPeriodo($periodo);
            $this->settlements->limpiarPeriodo($periodo);
            NominaRegistro::query()->where('periodo_id', $periodo->id)->delete();

            $periodo->update([
                'estado' => NominaPeriodo::ABIERTO,
                'calculado_at' => null,
                'calculado_por' => null,
                'aprobado_at' => null,
                'aprobado_por' => null,
            ]);

            NominaAuditLog::registrar('PERIODO_REVERTIR_CALCULO', 'periodo', $periodo->id, [
                'estado' => $desde,
                'usuario_id' => $usuarioId,
            ], [
                'estado' => NominaPeriodo::ABIERTO,
            ]);

            return $periodo->fresh();
        });
    }

    /**
     * Recalcula solo la nómina (sueldo, extras, adelantos, deducciones).
     * No vuelve a leer ventas ni rehace liquidaciones de comisión:
     * eso se hace en Comisiones → Recalcular.
     */
    public function recalcular(NominaPeriodo $periodo, ?int $usuarioId = null): NominaPeriodo
    {
        return DB::transaction(function () use ($periodo, $usuarioId) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);

            if (! in_array($periodo->estado, [NominaPeriodo::CALCULADO, NominaPeriodo::APROBADO], true)) {
                throw ValidationException::withMessages([
                    'estado' => 'Solo se puede recalcular un período en estado CALCULADO o APROBADO. Este período está '.$periodo->estado.'.',
                ]);
            }

            $desde = $periodo->estado;

            $previos = NominaRegistro::query()
                ->where('periodo_id', $periodo->id)
                ->get()
                ->keyBy('empleado_id');

            $liquidaciones = Schema::hasTable('nomina_liquidaciones_comision')
                ? NominaLiquidacionComision::query()
                    ->where('periodo_id', $periodo->id)
                    ->get()
                    ->keyBy('empleado_id')
                : collect();

            $this->deductions->deshacerSoloNominaPeriodo($periodo->id);
            $this->loanPlans->deshacerNominaPeriodo($periodo->id);
            NominaRegistro::query()->where('periodo_id', $periodo->id)->delete();

            $empleados = NominaEmpleado::query()
                ->with(['cliente', 'sedeCatalogo', 'vendedores'])
                ->where('estado', 'ACTIVO')
                ->where(function ($query) use ($periodo) {
                    $query->whereNull('fecha_ingreso')
                        ->orWhereDate('fecha_ingreso', '<=', $periodo->fecha_fin->toDateString());
                })
                ->orderBy('id')
                ->get();

            if ($empleados->isEmpty()) {
                throw ValidationException::withMessages([
                    'periodo' => 'No hay empleados activos para recalcular esta quincena.',
                ]);
            }

            $this->deductions->aplicarAdelantosYAsistencia(
                $periodo->id,
                $periodo->fecha_inicio,
                $periodo->fecha_fin
            );
            $this->deductions->aplicarFaltantesCajaSinComision($periodo->id);

            $planes = $this->loanPlans->paraCalcular($periodo);
            $descuentosCuotas = array_map(
                function (array $fila) {
                    $fila['destino'] = NominaPrestamoPlan::DESTINO_NOMINA;

                    return $fila;
                },
                array_values(array_filter(
                    $planes,
                    fn (array $fila) => ($fila['destino'] ?? NominaPrestamoPlan::DESTINO_NOMINA) !== NominaPrestamoPlan::DESTINO_COMISION
                ))
            );
            $cuotasPendientes = $this->anexarCuotas(
                $this->deductions->cuotasPendientesDelRango($periodo->fecha_inicio, $periodo->fecha_fin),
                $descuentosCuotas
            );
            $porEmpleado = $descuentosCuotas === []
                ? []
                : $this->resolverDescuentosPrestamo($cuotasPendientes, [], $descuentosCuotas);

            foreach ($empleados as $empleado) {
                $prev = $previos->get($empleado->id);
                $prevDesglose = $prev ? (json_decode((string) $prev->observaciones, true) ?: []) : [];
                $liquidacion = $liquidaciones->get($empleado->id);

                $comision = $this->comisionCongelada($liquidacion, $prevDesglose);
                $seleccion = $porEmpleado[$empleado->id] ?? ['cuotas' => collect(), 'montos' => [], 'destinos' => []];
                foreach ($seleccion['cuotas'] as $cuota) {
                    $seleccion['destinos'][(int) $cuota->id] = NominaPrestamoPlan::DESTINO_NOMINA;
                }

                [$prestamosNomina] = $this->aplicarPrestamosSeleccion(
                    $empleado,
                    $seleccion,
                    ['total' => 0.0],
                    $periodo,
                    $usuarioId
                );
                [$libreNomina] = $this->loanPlans->aplicarLibresEmpleado(
                    $empleado,
                    $periodo,
                    $usuarioId
                );
                // Solo suma libres de nómina; los de comisión siguen aplicados y congelados.
                $prestamosNomina = round($prestamosNomina + $libreNomina, 2);
                $prestamosComision = round((float) ($prevDesglose['prestamos_comision'] ?? $liquidacion?->prestamos ?? 0), 2);

                $desglose = $this->desglose($periodo, $empleado);
                $desglose['comision'] = $comision;
                $desglose['liquidacion'] = $this->liquidacionCongelada($liquidacion, $prevDesglose);
                $desglose['prestamos'] = $prestamosNomina;
                $desglose['prestamos_comision'] = $prestamosComision;

                $salarioInfo = $this->salarioDelPeriodo($empleado, $periodo);
                $salario = $salarioInfo['salario'];
                $desglose['valor_dia'] = $salarioInfo['valor_dia'];
                $desglose['dias_trabajados'] = $salarioInfo['dias_trabajados'];
                $desglose['salario_prorrateado'] = $salarioInfo['salario_prorrateado'];
                if ($salarioInfo['desde'] ?? null) {
                    $desglose['salario_desde'] = $salarioInfo['desde'];
                }
                $bonificacionesNomina = $desglose['bonificaciones_nomina'];
                $otrosIngresos = $desglose['horas_extras'] + $bonificacionesNomina;
                $totalDeducciones = $desglose['abonos_sueldo']
                    + $desglose['inasistencias']
                    + $desglose['mercancia']
                    + $desglose['faltante_caja']
                    + $desglose['otras_deducciones']
                    + $desglose['deducciones_ajuste_nomina']
                    + $prestamosNomina;
                $totalPagar = $salario + $otrosIngresos - $totalDeducciones;

                NominaRegistro::create([
                    'periodo_id' => $periodo->id,
                    'empleado_id' => $empleado->id,
                    'salario_base' => $salario,
                    'total_comisiones' => $desglose['liquidacion']['total_pagar'] ?? ($prev?->total_comisiones ?? 0),
                    'total_bonificaciones' => $bonificacionesNomina,
                    'total_otros_ingresos' => $otrosIngresos,
                    'total_deducciones' => $totalDeducciones,
                    'total_ajustes' => $bonificacionesNomina - $desglose['deducciones_ajuste_nomina'],
                    'total_pagar' => $totalPagar,
                    'observaciones' => json_encode($desglose, JSON_UNESCAPED_UNICODE),
                ]);
            }

            $periodo->update([
                'estado' => NominaPeriodo::CALCULADO,
                'calculado_at' => now(),
                'calculado_por' => $usuarioId,
                'aprobado_at' => null,
                'aprobado_por' => null,
            ]);

            NominaAuditLog::registrar('PERIODO_RECALCULAR_NOMINA', 'periodo', $periodo->id, [
                'estado' => $desde,
                'usuario_id' => $usuarioId,
            ], [
                'estado' => NominaPeriodo::CALCULADO,
                'sin_ventas' => true,
            ]);

            return $periodo->fresh('registros');
        });
    }

    /**
     * Recalcula nómina solo de los empleados indicados (ajustes de la quincena).
     * No toca ventas/comisiones ni el resto de recibos.
     *
     * @param  list<int>  $empleadoIds
     */
    public function recalcularEmpleados(NominaPeriodo $periodo, array $empleadoIds, ?int $usuarioId = null): NominaPeriodo
    {
        $empleadoIds = array_values(array_unique(array_filter(array_map('intval', $empleadoIds))));
        if ($empleadoIds === []) {
            return $periodo;
        }

        return DB::transaction(function () use ($periodo, $empleadoIds, $usuarioId) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);

            if (! in_array($periodo->estado, [NominaPeriodo::CALCULADO, NominaPeriodo::APROBADO], true)) {
                throw ValidationException::withMessages([
                    'estado' => 'Solo se puede recalcular un período en estado CALCULADO o APROBADO. Este período está '.$periodo->estado.'.',
                ]);
            }

            $this->deductions->aplicarAdelantosYAsistencia(
                $periodo->id,
                $periodo->fecha_inicio,
                $periodo->fecha_fin,
                $empleadoIds
            );
            $this->deductions->aplicarFaltantesCajaSinComision($periodo->id, $empleadoIds);

            $previos = NominaRegistro::query()
                ->where('periodo_id', $periodo->id)
                ->whereIn('empleado_id', $empleadoIds)
                ->get()
                ->keyBy('empleado_id');

            $liquidaciones = Schema::hasTable('nomina_liquidaciones_comision')
                ? NominaLiquidacionComision::query()
                    ->where('periodo_id', $periodo->id)
                    ->whereIn('empleado_id', $empleadoIds)
                    ->get()
                    ->keyBy('empleado_id')
                : collect();

            $empleados = NominaEmpleado::query()
                ->with(['cliente', 'sedeCatalogo', 'vendedores'])
                ->whereIn('id', $empleadoIds)
                ->orderBy('id')
                ->get();

            foreach ($empleados as $empleado) {
                $prev = $previos->get($empleado->id);
                $prevDesglose = $prev ? (json_decode((string) $prev->observaciones, true) ?: []) : [];
                $liquidacion = $liquidaciones->get($empleado->id);

                $desglose = $this->desglose($periodo, $empleado);
                $desglose['comision'] = $this->comisionCongelada($liquidacion, $prevDesglose);
                $desglose['liquidacion'] = $this->liquidacionCongelada($liquidacion, $prevDesglose);
                $prestamosNomina = round((float) ($prevDesglose['prestamos'] ?? 0), 2);
                $prestamosComision = round((float) ($prevDesglose['prestamos_comision'] ?? $liquidacion?->prestamos ?? 0), 2);
                $desglose['prestamos'] = $prestamosNomina;
                $desglose['prestamos_comision'] = $prestamosComision;

                $salarioInfo = $this->salarioDelPeriodo($empleado, $periodo);
                $salario = $salarioInfo['salario'];
                $desglose['valor_dia'] = $salarioInfo['valor_dia'];
                $desglose['dias_trabajados'] = $salarioInfo['dias_trabajados'];
                $desglose['salario_prorrateado'] = $salarioInfo['salario_prorrateado'];
                if ($salarioInfo['desde'] ?? null) {
                    $desglose['salario_desde'] = $salarioInfo['desde'];
                }
                $bonificacionesNomina = $desglose['bonificaciones_nomina'];
                $otrosIngresos = $desglose['horas_extras'] + $bonificacionesNomina;
                $totalDeducciones = $desglose['abonos_sueldo']
                    + $desglose['inasistencias']
                    + $desglose['mercancia']
                    + $desglose['faltante_caja']
                    + $desglose['otras_deducciones']
                    + $desglose['deducciones_ajuste_nomina']
                    + $prestamosNomina;
                $totalPagar = $salario + $otrosIngresos - $totalDeducciones;

                NominaRegistro::query()->updateOrCreate(
                    [
                        'periodo_id' => $periodo->id,
                        'empleado_id' => $empleado->id,
                    ],
                    [
                        'salario_base' => $salario,
                        'total_comisiones' => $desglose['liquidacion']['total_pagar'] ?? ($prev?->total_comisiones ?? 0),
                        'total_bonificaciones' => $bonificacionesNomina,
                        'total_otros_ingresos' => $otrosIngresos,
                        'total_deducciones' => $totalDeducciones,
                        'total_ajustes' => $bonificacionesNomina - $desglose['deducciones_ajuste_nomina'],
                        'total_pagar' => $totalPagar,
                        'observaciones' => json_encode($desglose, JSON_UNESCAPED_UNICODE),
                    ]
                );
            }

            if ($periodo->estado === NominaPeriodo::APROBADO) {
                $periodo->update([
                    'estado' => NominaPeriodo::CALCULADO,
                    'aprobado_at' => null,
                    'aprobado_por' => null,
                    'calculado_at' => now(),
                    'calculado_por' => $usuarioId,
                ]);
            } else {
                $periodo->update([
                    'calculado_at' => now(),
                    'calculado_por' => $usuarioId,
                ]);
            }

            NominaAuditLog::registrar('PERIODO_RECALCULAR_EMPLEADOS', 'periodo', $periodo->id, null, [
                'empleado_ids' => $empleadoIds,
                'usuario_id' => $usuarioId,
                'sin_ventas' => true,
            ]);

            return $periodo->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $prevDesglose
     * @return array<string, mixed>
     */
    private function comisionCongelada(?NominaLiquidacionComision $liquidacion, array $prevDesglose): array
    {
        if (isset($prevDesglose['comision']) && is_array($prevDesglose['comision'])) {
            return $prevDesglose['comision'];
        }

        if (! $liquidacion) {
            return [
                'total' => 0.0,
                'modo' => NominaEmpleado::COMISION_NINGUNA,
                'base' => 0.0,
                'gastos' => 0.0,
                'lineas' => 0,
                'base_telefonia' => 0.0,
                'base_otros' => 0.0,
                'comision_telefonia' => 0.0,
                'comision_otros' => 0.0,
                'pct_telefonia' => 0.0,
                'pct_otros' => 0.0,
            ];
        }

        return [
            'total' => (float) $liquidacion->comision_total,
            'modo' => $liquidacion->modo,
            'base' => (float) $liquidacion->base_total,
            'gastos' => $liquidacion->egresos058(),
            'lineas' => (int) (($liquidacion->snapshot ?? [])['lineas'] ?? 0),
            'base_telefonia' => (float) $liquidacion->base_telefonia,
            'base_otros' => (float) $liquidacion->base_otros,
            'comision_telefonia' => (float) $liquidacion->comision_telefonia,
            'comision_otros' => (float) $liquidacion->comision_otros,
            'pct_telefonia' => (float) $liquidacion->pct_telefonia,
            'pct_otros' => (float) $liquidacion->pct_otros,
        ];
    }

    /**
     * @param  array<string, mixed>  $prevDesglose
     * @return array<string, mixed>
     */
    private function liquidacionCongelada(?NominaLiquidacionComision $liquidacion, array $prevDesglose): array
    {
        if (isset($prevDesglose['liquidacion']) && is_array($prevDesglose['liquidacion'])) {
            return $prevDesglose['liquidacion'];
        }

        if (! $liquidacion) {
            return [
                'comision_total' => 0.0,
                'abonos' => 0.0,
                'retencion' => 0.0,
                'descuentos' => 0.0,
                'prestamos' => 0.0,
                'total_pagar' => 0.0,
                'fecha_pago' => null,
            ];
        }

        return [
            'comision_total' => (float) $liquidacion->comision_total,
            'abonos' => (float) $liquidacion->abonos,
            'retencion' => (float) $liquidacion->retencion,
            'descuentos' => (float) $liquidacion->descuentos,
            'prestamos' => (float) $liquidacion->prestamos,
            'total_pagar' => $liquidacion->totalPagarNeto(),
            'fecha_pago' => $liquidacion->fecha_pago?->toDateString(),
        ];
    }

    public function aprobar(NominaPeriodo $periodo, ?int $usuarioId = null): NominaPeriodo
    {
        if (! $periodo->registros()->exists()) {
            throw ValidationException::withMessages([
                'periodo' => 'El período no contiene recibos calculados.',
            ]);
        }

        return $this->transicionar(
            $periodo,
            NominaPeriodo::CALCULADO,
            NominaPeriodo::APROBADO,
            'aprobado_at',
            'aprobado_por',
            $usuarioId
        );
    }

    public function pagar(NominaPeriodo $periodo, ?int $usuarioId = null): NominaPeriodo
    {
        return $this->transicionar(
            $periodo,
            NominaPeriodo::APROBADO,
            NominaPeriodo::PAGADO,
            'pagado_at',
            'pagado_por',
            $usuarioId
        );
    }

    /** Marca PAGADO al descargar el TXT de nómina, desde CALCULADO o APROBADO. */
    public function marcarPagadoPorTxt(NominaPeriodo $periodo, ?int $usuarioId = null): NominaPeriodo
    {
        return DB::transaction(function () use ($periodo, $usuarioId) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);

            if (in_array($periodo->estado, [NominaPeriodo::PAGADO, NominaPeriodo::CERRADO, NominaPeriodo::ABIERTO], true)) {
                return $periodo;
            }

            $desde = $periodo->estado;
            $periodo->forceFill([
                'estado' => NominaPeriodo::PAGADO,
                'pagado_at' => now(),
                'pagado_por' => $usuarioId,
            ])->save();

            $this->auditarTransicion($periodo, $desde, NominaPeriodo::PAGADO);

            return $periodo->fresh();
        });
    }

    /** Marca comisiones como pagadas al descargar el TXT de comisiones (independiente de la nómina). */
    public function marcarComisionesPagadoPorTxt(NominaPeriodo $periodo, ?int $usuarioId = null): NominaPeriodo
    {
        return DB::transaction(function () use ($periodo, $usuarioId) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);

            if ($periodo->estado === NominaPeriodo::ABIERTO || $periodo->comisiones_pagado_at) {
                return $periodo;
            }

            $periodo->forceFill([
                'comisiones_pagado_at' => now(),
                'comisiones_pagado_por' => $usuarioId,
            ])->save();

            return $periodo->fresh();
        });
    }

    public function cerrar(NominaPeriodo $periodo, ?int $usuarioId = null): NominaPeriodo
    {
        return $this->transicionar(
            $periodo,
            NominaPeriodo::PAGADO,
            NominaPeriodo::CERRADO,
            'cerrado_at',
            'cerrado_por',
            $usuarioId
        );
    }

    /**
     * @return array{horas_extras:float,inasistencias:float,abonos_sueldo:float,mercancia:float,prestamos:float}
     */
    private function desglose(NominaPeriodo $periodo, NominaEmpleado $empleado): array
    {
        $prestamos = NominaPrestamoCuota::query()
            ->where('nomina_periodo_id', $periodo->id)
            ->whereHas('prestamo', fn ($query) => $query->where('empleado_id', $empleado->id))
            ->with('abono')
            ->get()
            ->sum(fn (NominaPrestamoCuota $cuota) => (float) ($cuota->abono?->monto ?? 0));

        $deudas = app(PayrollDebtLedgerService::class);
        $extras = NominaHoraExtra::query()
            ->where('empleado_id', $empleado->id)
            ->where('nomina_periodo_id', $periodo->id);
        $deudas->aplicarExclusionAQuery($extras, $periodo, NominaPeriodoExclusion::ENTIDAD_HORA_EXTRA);
        $inasistencias = NominaInasistencia::query()
            ->where('empleado_id', $empleado->id)
            ->where('nomina_periodo_id', $periodo->id);
        $deudas->aplicarExclusionAQuery($inasistencias, $periodo, NominaPeriodoExclusion::ENTIDAD_INASISTENCIA);
        $adelantos = NominaAbonoSueldo::query()
            ->where('empleado_id', $empleado->id)
            ->where('nomina_periodo_id', $periodo->id);
        $deudas->aplicarExclusionAQuery($adelantos, $periodo, NominaPeriodoExclusion::ENTIDAD_ABONO_SUELDO);

        return [
            'horas_extras' => round((float) $extras->sum('monto'), 2),
            'inasistencias' => round((float) $inasistencias->sum('monto'), 2),
            'abonos_sueldo' => round((float) $adelantos->sum('monto'), 2),
            'mercancia' => $this->mercanciaNomina($periodo, $empleado),
            'faltante_caja' => $this->faltanteCaja->totalAplicadoNomina($periodo, $empleado),
            'otras_deducciones' => $this->otrasDeduccionesNomina($periodo, $empleado),
            'deducciones_ajuste_nomina' => $this->ajustes->totalAplicado(
                $periodo,
                $empleado,
                NominaEmpleadoAjuste::DESTINO_NOMINA,
                NominaEmpleadoAjuste::TIPO_DEDUCCION
            ),
            'bonificaciones_nomina' => $this->ajustes->totalAplicado(
                $periodo,
                $empleado,
                NominaEmpleadoAjuste::DESTINO_NOMINA,
                NominaEmpleadoAjuste::TIPO_BONIFICACION
            ),
            'prestamos' => round((float) $prestamos, 2),
            'descuentos_lineas' => $this->descuentoComentarios->lineasNominaDesdePeriodo($periodo, $empleado),
        ];
    }

    private function otrasDeduccionesNomina(NominaPeriodo $periodo, NominaEmpleado $empleado): float
    {
        if (! Schema::hasTable('nomina_deducciones')) {
            return 0.0;
        }

        $query = NominaDeduccion::query()
            ->where('empleado_id', $empleado->id)
            ->where('nomina_periodo_id', $periodo->id);

        app(PayrollDebtLedgerService::class)->aplicarExclusionAQuery(
            $query,
            $periodo,
            NominaPeriodoExclusion::ENTIDAD_OTRA_DEDUCCION
        );

        return round((float) $query->sum('monto'), 2);
    }

    private function mercanciaNomina(NominaPeriodo $periodo, NominaEmpleado $empleado): float
    {
        $query = NominaDescuentoMercancia::query()
            ->where('empleado_id', $empleado->id)
            ->where('nomina_periodo_id', $periodo->id)
            ->where(function ($q) {
                $q->where('destino', NominaDescuentoMercancia::DESTINO_NOMINA)
                    ->orWhereNull('destino');
            });

        app(PayrollDebtLedgerService::class)->aplicarExclusionAQuery(
            $query,
            $periodo,
            NominaPeriodoExclusion::ENTIDAD_MERCANCIA
        );

        return round((float) $query->sum('monto'), 2);
    }

    /**
     * Si el empleado entró después de iniciar la quincena, se pagan solo los días
     * trabajados × valor día (salario mensual / 30).
     *
     * @return array{salario:float,valor_dia:float,dias_trabajados:?int,salario_prorrateado:bool,desde?:string}
     */
    private function salarioDelPeriodo(NominaEmpleado $empleado, NominaPeriodo $periodo): array
    {
        $valorDia = $this->attendance->valorDia($empleado);

        if ($empleado->tipo_salario === 'SOLO_COMISION') {
            return [
                'salario' => 0.0,
                'valor_dia' => $valorDia,
                'dias_trabajados' => null,
                'salario_prorrateado' => false,
            ];
        }

        $inicioPeriodo = $periodo->fecha_inicio->copy()->startOfDay();
        $finPeriodo = $periodo->fecha_fin->copy()->startOfDay();
        $ingreso = $empleado->fecha_ingreso?->copy()->startOfDay();

        if ($ingreso && $ingreso->greaterThan($inicioPeriodo) && $ingreso->lessThanOrEqualTo($finPeriodo)) {
            $dias = $ingreso->diffInDays($finPeriodo) + 1;

            return [
                'salario' => round($valorDia * $dias, 2),
                'valor_dia' => $valorDia,
                'dias_trabajados' => $dias,
                'salario_prorrateado' => true,
                'desde' => $ingreso->toDateString(),
            ];
        }

        $salario = match ($empleado->tipo_salario) {
            'MENSUAL' => round((float) $empleado->salario_base / 2, 2),
            default => round((float) $empleado->salario_base, 2),
        };

        return [
            'salario' => $salario,
            'valor_dia' => $valorDia,
            'dias_trabajados' => null,
            'salario_prorrateado' => false,
        ];
    }

    private function transicionar(
        NominaPeriodo $periodo,
        string $desde,
        string $hacia,
        string $fechaCampo,
        string $usuarioCampo,
        ?int $usuarioId
    ): NominaPeriodo {
        return DB::transaction(function () use (
            $periodo,
            $desde,
            $hacia,
            $fechaCampo,
            $usuarioCampo,
            $usuarioId
        ) {
            $periodo = NominaPeriodo::query()->lockForUpdate()->findOrFail($periodo->id);
            $this->exigirEstado($periodo, $desde, strtolower($hacia));

            $periodo->update([
                'estado' => $hacia,
                $fechaCampo => now(),
                $usuarioCampo => $usuarioId,
            ]);

            $this->auditarTransicion($periodo, $desde, $hacia);

            return $periodo->fresh();
        });
    }

    private function exigirEstado(NominaPeriodo $periodo, string $esperado, string $accion): void
    {
        if ($periodo->estado !== $esperado) {
            throw ValidationException::withMessages([
                'estado' => "No se puede {$accion} un período en estado {$periodo->estado}.",
            ]);
        }
    }

    private function registrarDescuentoPrestamoComision(
        NominaPeriodo $periodo,
        NominaEmpleado $empleado,
        float $monto,
        ?int $usuarioId
    ): void {
        if ($monto <= 0 || ! Schema::hasTable('nomina_comision_descuentos')) {
            return;
        }

        NominaComisionDescuento::create([
            'empleado_id' => $empleado->id,
            'fecha' => $periodo->fecha_fin->toDateString(),
            'tipo' => 'PRESTAMO',
            'monto' => $monto,
            'motivo' => 'Cuota de préstamo descontada de la comisión',
            'estado' => 'APLICADO',
            'periodo_id' => $periodo->id,
            'created_by' => $usuarioId,
        ]);
    }

    private function auditarTransicion(NominaPeriodo $periodo, string $desde, string $hacia): void
    {
        NominaAuditLog::registrar('PERIODO_'.$hacia, 'periodo', $periodo->id, [
            'estado' => $desde,
        ], [
            'estado' => $hacia,
        ]);
    }
}
