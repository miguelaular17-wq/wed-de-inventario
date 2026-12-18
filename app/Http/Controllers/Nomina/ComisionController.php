<?php

namespace App\Http\Controllers\Nomina;

use App\Http\Controllers\Controller;
use App\Models\Nomina\NominaEmpresa;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaLiquidacionComision;
use App\Models\Nomina\NominaPagoManual;
use App\Models\Nomina\NominaPeriodo;
use App\Services\BcvRateService;
use App\Models\Nomina\NominaComisionAbono;
use App\Models\Nomina\NominaComisionDescuento;
use App\Models\Nomina\NominaEmpleadoAjuste;
use App\Models\Nomina\NominaPrestamoPlan;
use App\Models\Nomina\NominaStEgresoAjuste;
use App\Models\Nomina\NominaStEgresoExclusion;
use App\Models\Nomina\NominaPeriodoExclusion;
use App\Services\Nomina\AjusteService;
use App\Services\Nomina\FaltanteCajaService;
use App\Services\Nomina\LoanDiscountPlanService;
use App\Services\Nomina\LoanService;
use App\Services\Nomina\MerchandiseDeductionService;
use App\Services\Nomina\PagoManualNominaService;
use App\Services\Nomina\PayrollBankFileService;
use App\Services\Nomina\PayrollDebtLedgerService;
use App\Services\Nomina\PayrollPeriodService;
use App\Services\Nomina\PayrollSedeAreaTotals;
use App\Support\SimpleXlsxWriter;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ComisionController extends Controller
{
    public function __construct(
        private PayrollBankFileService $bankFile,
        private BcvRateService $bcv,
        private PayrollPeriodService $periods,
        private PayrollSedeAreaTotals $sedeAreaTotals,
        private AjusteService $ajustes,
        private FaltanteCajaService $faltantes,
        private LoanService $loans,
        private LoanDiscountPlanService $planes,
        private MerchandiseDeductionService $mercancia,
        private PagoManualNominaService $pagosManuales,
        private PayrollDebtLedgerService $deudas,
    ) {
    }

    public function index(): View
    {
        $visibles = fn ($q) => $q->visibles();
        $periodos = NominaPeriodo::query()
            ->withCount(['liquidacionesComision as liquidaciones_comision_count' => $visibles])
            ->withSum(['liquidacionesComision as liquidaciones_comision_sum_total_pagar' => $visibles], DB::raw('CASE WHEN total_pagar < 0 THEN 0 ELSE total_pagar END'))
            ->withSum(['liquidacionesComision as liquidaciones_comision_sum_comision_total' => $visibles], 'comision_total')
            ->orderByDesc('fecha_inicio')
            ->get();

        return view('nomina.comisiones.index', [
            'periodos' => $periodos,
        ]);
    }

    public function show(NominaPeriodo $periodo): View
    {
        $liquidaciones = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->visibles()
            ->with(['empleado.cliente', 'empleado.empresa', 'empleado.sedeCatalogo', 'empleado.cargoCatalogo', 'periodo'])
            ->orderBy('id')
            ->get();

        $periodo->setRelation('liquidacionesComision', $liquidaciones);

        $tasaBcv = $this->bcv->tasaParaPeriodo($periodo);
        $datosTxt = $this->datosModalTxt($periodo);

        return view('nomina.comisiones.show', array_merge($datosTxt, [
            'periodo' => $periodo,
            'liquidaciones' => $liquidaciones,
            'bonosComision' => $this->bonosDePeriodo($periodo),
            'tasaBcv' => $tasaBcv,
            'totalesPorGrupo' => $this->sedeAreaTotals->deLiquidaciones($liquidaciones, $tasaBcv),
            'ajustesPeriodo' => $this->ajustesPeriodo($periodo),
            'egresosStManuales' => Schema::hasTable('nomina_st_egreso_ajustes')
                ? NominaStEgresoAjuste::query()
                    ->where('periodo_id', $periodo->id)
                    ->with('creador')
                    ->orderBy('id')
                    ->get()
                    ->groupBy('empleado_id')
                : collect(),
            'egresosStFlujo' => $this->egresosStFlujoDelPeriodo($periodo),
            'egresosStExcluidos' => Schema::hasTable('nomina_st_egreso_exclusiones')
                ? NominaStEgresoExclusion::query()
                    ->where('periodo_id', $periodo->id)
                    ->get()
                    ->groupBy('empleado_id')
                    ->map(fn (Collection $filas) => $filas->pluck('flujo_caja_id')->map(fn ($id) => (int) $id)->all())
                : collect(),
        ]));
    }

    public function modalTxt(NominaPeriodo $periodo): View|RedirectResponse
    {
        if ($periodo->estado === NominaPeriodo::ABIERTO) {
            return redirect()
                ->route('nomina.comisiones.index')
                ->withErrors(['periodo' => 'Calcula la nómina antes de generar el archivo del banco.']);
        }

        return view('nomina.comisiones._modal_txt', array_merge(
            $this->datosModalTxt($periodo),
            ['periodo' => $periodo]
        ));
    }

    /** @return array{personasTxt: Collection, filtrosTxtSedes: Collection, filtrosTxtCargos: Collection, bancoPorEmpresa: Collection, tasaBcv: float|int, enviadosSinEmpresa: array<int>} */
    private function datosModalTxt(NominaPeriodo $periodo): array
    {
        $personasTxt = $this->bankFile->personasComisionesTxt($periodo);

        return [
            'personasTxt' => $personasTxt,
            'filtrosTxtSedes' => $personasTxt->pluck('sede')->unique()->sort()->values(),
            'filtrosTxtCargos' => $personasTxt->pluck('cargo')->unique()->sort()->values(),
            'bancoPorEmpresa' => $this->bankFile->resumenComisionesPorEmpresa($periodo),
            'tasaBcv' => $this->bcv->tasaParaPeriodo($periodo),
            'enviadosSinEmpresa' => $this->pagosManuales->empleadoIdsEnviados($periodo->id, NominaPagoManual::TIPO_COMISION),
            'enviarFinanzasRoute' => route('nomina.comisiones.enviar_finanzas', $periodo),
            'pagoManualTipo' => NominaPagoManual::TIPO_COMISION,
        ];
    }

    public function enviarFinanzas(NominaPeriodo $periodo): RedirectResponse
    {
        if ($periodo->estado === NominaPeriodo::ABIERTO) {
            return redirect()
                ->route('nomina.comisiones.index')
                ->withErrors(['periodo' => 'Calcula las comisiones antes de enviar a Finanzas.']);
        }

        try {
            $resultado = $this->pagosManuales->enviarAFinanzas(
                $periodo,
                NominaPagoManual::TIPO_COMISION,
                (float) $this->bcv->tasaParaPeriodo($periodo),
                auth()->id()
            );
        } catch (ValidationException $e) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors($e->errors());
        }

        return redirect()
            ->route('nomina.comisiones.show', $periodo)
            ->with('status', 'Enviado a Finanzas: '.$resultado['creados'].' persona(s) · $'.number_format($resultado['total_usd'], 2).'.');
    }

    public function relacion(Request $request, NominaPeriodo $periodo)
    {
        if ($periodo->estado === NominaPeriodo::ABIERTO) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['periodo' => 'Calcula la nómina antes de descargar la relación de comisiones.']);
        }

        $liquidaciones = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->visibles()
            ->with(['empleado.cliente', 'empleado.sedeCatalogo', 'empleado.cargoCatalogo'])
            ->orderBy('id')
            ->get();

        if ($liquidaciones->isEmpty()) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['periodo' => 'No hay comisiones calculadas para este período.']);
        }

        $tasaBcv = $this->bcv->tasaParaPeriodo($periodo);
        [$filasVentas, $filasSt, $totalesVentas, $totalesSt] = $this->filasRelacionComisiones($liquidaciones, $tasaBcv);
        $grupo = trim((string) $request->query('grupo', ''));
        if ($grupo !== '') {
            $filasVentas = array_values(array_filter($filasVentas, fn ($fila) => ($fila['grupo_clave'] ?? '') === $grupo));
            $filasSt = array_values(array_filter($filasSt, fn ($fila) => ($fila['grupo_clave'] ?? '') === $grupo));
            if ($filasVentas === [] && $filasSt === []) {
                return redirect()
                    ->route('nomina.comisiones.show', $periodo)
                    ->withErrors(['periodo' => 'Esa sede o área no tiene comisiones en esta quincena.']);
            }
        }
        $referenciaGrupo = $grupo !== '' ? ($filasVentas[0] ?? $filasSt[0] ?? null) : null;
        $grupoTitulo = $referenciaGrupo
            ? ((($referenciaGrupo['grupo_tipo'] ?? '') === 'AREA' ? 'Área' : 'Sede').': '.($referenciaGrupo['sede'] ?? ''))
            : null;
        $nombreBase = 'relacion_comisiones_'.$periodo->id.'_'.$periodo->fecha_inicio?->format('Ymd');

        if ($request->query('formato') === 'zip') {
            return $this->descargarZipPorSedeYArea(
                $periodo,
                $filasVentas,
                $filasSt,
                $nombreBase,
                $tasaBcv
            );
        }

        if ($request->query('formato') === 'xlsx') {
            $xlsx = SimpleXlsxWriter::toString([
                'Supervisores y vendedores' => $this->hojaVentas($filasVentas, $totalesVentas),
                'Servicio técnico' => $this->hojaSt($filasSt, $totalesSt),
            ]);

            return response($xlsx, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$nombreBase.'.xlsx"',
            ]);
        }

        $pdf = Pdf::loadView('nomina.comisiones.pdf-relacion', [
            'periodo' => $periodo,
            'filasVentas' => $filasVentas,
            'filasSt' => $filasSt,
            'totalesVentas' => $totalesVentas,
            'totalesSt' => $totalesSt,
            'tasaBcv' => $tasaBcv,
            'logoPath' => $this->logoNominaPdf(),
            'grupoTitulo' => $grupoTitulo,
        ])->setPaper('a4', 'landscape');

        return $pdf->download($nombreBase.'.pdf');
    }

    public function reporteSedesPdf(NominaPeriodo $periodo)
    {
        if ($periodo->estado === NominaPeriodo::ABIERTO) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['periodo' => 'Calcula la nómina antes de descargar este reporte.']);
        }

        $liquidaciones = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->visibles()
            ->with(['empleado.cliente', 'empleado.sedeCatalogo'])
            ->orderBy('id')
            ->get();

        $tasaBcv = $this->bcv->tasaParaPeriodo($periodo);
        $filas = $this->sedeAreaTotals->conVentasNetas(
            $this->sedeAreaTotals->deLiquidaciones($liquidaciones, $tasaBcv),
            $periodo
        );

        $pdf = Pdf::loadView('nomina.periodos.pdf-totales-sede', [
            'periodo' => $periodo,
            'filas' => $filas,
            'tasaBcv' => $tasaBcv,
            'logoPath' => $this->logoNominaPdf(),
            'titulo' => 'Totales de comisiones por sede',
        ])->setPaper('a4', 'landscape');

        return $pdf->download('totales_sedes_comisiones_'.$periodo->id.'_'.$periodo->fecha_inicio?->format('Ymd').'.pdf');
    }

    public function buscarEmpleados(Request $request, NominaPeriodo $periodo): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $empleados = NominaEmpleado::query()
            ->activos()
            ->buscar($q)
            ->with(['cliente', 'sedeCatalogo', 'cargoCatalogo'])
            ->join('clientes', 'clientes.id', '=', 'nomina_empleados.cliente_id')
            ->select('nomina_empleados.*')
            ->orderBy('clientes.nombre')
            ->limit(12)
            ->get();

        return response()->json($empleados->map(fn (NominaEmpleado $empleado) => [
            'id' => $empleado->id,
            'nombre' => $empleado->nombre(),
            'cedula' => $empleado->cedula() ?: '',
            'sede' => $empleado->nombreSede(),
            'comision' => $empleado->generaComision(),
        ])->values());
    }

    public function registrarAjuste(Request $request, NominaPeriodo $periodo): RedirectResponse
    {
        $tab = $this->tabDeConcepto((string) $request->input('concepto', 'bono'));
        $volver = fn () => redirect()->route('nomina.comisiones.show', ['periodo' => $periodo, 'ajuste' => $tab]);

        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return $volver()->withErrors(['estado' => $msg]);
        }

        $validator = validator($request->all(), [
            'concepto' => ['required', 'in:bono,prestamo,faltante,descuento'],
            'empleado_id' => ['required', 'integer', 'exists:nomina_empleados,id'],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'motivo' => ['nullable', 'string', 'max:500'],
            'formato' => ['nullable', 'in:deduccion,mercancia,PERDIDA,DANO,OTRO'],
        ]);
        if ($validator->fails()) {
            return $volver()->withErrors($validator)->withInput();
        }

        $data = $validator->validated();
        $empleado = NominaEmpleado::query()->with(['cliente', 'cargoCatalogo'])->findOrFail($data['empleado_id']);
        $motivo = trim((string) ($data['motivo'] ?? ''));
        $fecha = $periodo->fecha_fin->toDateString();

        try {
            if (! $empleado->generaComision()) {
                throw ValidationException::withMessages([
                    'empleado_id' => 'Esa persona no genera comisión. El registro no entra en esta quincena.',
                ]);
            }

            $mensaje = match ($data['concepto']) {
                'bono' => $this->registrarBonoComision($empleado, $fecha, (float) $data['monto'], $motivo),
                'prestamo' => $this->registrarPrestamoComision($empleado, $periodo, $fecha, (float) $data['monto'], $motivo),
                'faltante' => $this->registrarFaltanteComision($empleado, $fecha, (float) $data['monto'], $motivo),
                default => $this->registrarDescuentoComision($empleado, $fecha, (float) $data['monto'], $motivo, (string) ($data['formato'] ?? 'deduccion')),
            };
        } catch (ValidationException $e) {
            return $volver()->withErrors($e->errors())->withInput();
        }

        if ($periodo->estado !== NominaPeriodo::ABIERTO) {
            if ($data['concepto'] === 'bono') {
                $this->refrescarLiquidacionTrasBono($periodo, $empleado);
                $mensaje .= ' Se actualizó solo la comisión de esa persona.';
            } elseif ($data['concepto'] === 'prestamo') {
                $aplicado = $this->periods->aplicarPrestamosComisionSiCalculado($empleado, [
                    'inicio' => $periodo->fecha_inicio,
                    'fin' => $periodo->fecha_fin,
                    'etiqueta' => $periodo->etiqueta,
                ], auth()->id());
                if ($aplicado > 0) {
                    $mensaje = 'Se descontaron $'.number_format($aplicado, 2).' de la comisión de '.$empleado->nombre().'.';
                }
            } else {
                $this->periods->recalcularComisiones($periodo, auth()->id());
                $mensaje .= ' Comisiones recalculadas.';
            }
        }

        return $volver()->with('status', $mensaje);
    }

    public function quitarBono(NominaPeriodo $periodo, NominaEmpleadoAjuste $ajuste): RedirectResponse
    {
        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['estado' => $msg]);
        }

        $this->ajustes->quitarBonoComision($ajuste, $periodo);

        if ($periodo->estado !== NominaPeriodo::ABIERTO) {
            $empleado = NominaEmpleado::query()->find($ajuste->empleado_id);
            if ($empleado) {
                $this->refrescarLiquidacionTrasBono($periodo, $empleado);
            }
        }

        return redirect()
            ->route('nomina.comisiones.show', $periodo)
            ->with('status', 'Bono quitado de la quincena.');
    }

    public function guardarBonoRapido(Request $request, NominaPeriodo $periodo, NominaEmpleado $empleado): RedirectResponse|JsonResponse
    {
        $quiereJson = $request->expectsJson() || $request->ajax();

        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            if ($quiereJson) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['estado' => $msg]);
        }

        $data = $request->validate([
            'monto' => ['required', 'numeric', 'min:0'],
        ]);

        if (! $empleado->generaComision()) {
            $msg = 'Esa persona no genera comisión.';
            if ($quiereJson) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['empleado_id' => $msg]);
        }

        $monto = round((float) $data['monto'], 2);
        $actuales = $this->bonosDePeriodo($periodo)->where('empleado_id', (int) $empleado->id)->values();
        $actual = round((float) $actuales->sum('monto'), 2);
        $liqAntes = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->first();

        if (abs($actual - $monto) >= 0.009) {
            foreach ($actuales as $bono) {
                $this->ajustes->quitarBonoComision($bono, $periodo);
            }

            if ($monto >= 0.01) {
                $this->registrarBonoComision(
                    $empleado,
                    $periodo->fecha_fin->toDateString(),
                    $monto,
                    'Bono quincena'
                );
            }
        }

        $liq = null;
        if ($periodo->estado !== NominaPeriodo::ABIERTO) {
            $liq = $this->refrescarLiquidacionTrasBono($periodo, $empleado);
        }

        $mensaje = $monto >= 0.01
            ? 'Bono de $'.number_format($monto, 2).' guardado a '.$empleado->nombre().'.'
            : 'Bono de '.$empleado->nombre().' dejado en $0.00.';

        if ($quiereJson) {
            $bonoMeta = $liq ? $liq->bonoProductosMeta() : (float) ($liqAntes?->bonoProductosMeta() ?? 0);
            $bonoManual = $liq ? $liq->bonoManual() : $monto;
            $abonosTotal = $liq ? round((float) $liq->abonos, 2) : round($bonoManual + $bonoMeta, 2);
            $payload = [
                'ok' => true,
                'message' => $mensaje,
                'empleado_id' => (int) $empleado->id,
                'abonos' => $abonosTotal,
                'bono_manual' => round($bonoManual, 2),
                'bono_meta' => round($bonoMeta, 2),
                'retencion' => $liq ? round((float) $liq->retencion, 2) : null,
                'total_pagar' => $liq ? $liq->totalPagarNeto() : null,
                'comision_total' => $liq ? round((float) $liq->comision_total, 2) : null,
                'delta_abonos' => $liq && $liqAntes
                    ? round((float) $liq->abonos - (float) $liqAntes->abonos, 2)
                    : round($monto - $actual, 2),
                'delta_retencion' => $liq && $liqAntes
                    ? round((float) $liq->retencion - (float) $liqAntes->retencion, 2)
                    : 0.0,
                'delta_pagar' => $liq && $liqAntes
                    ? round($liq->totalPagarNeto() - $liqAntes->totalPagarNeto(), 2)
                    : 0.0,
            ];

            return response()->json($payload);
        }

        return redirect()
            ->route('nomina.comisiones.show', $periodo)
            ->with('status', $mensaje);
    }

    public function opcionesBono(NominaPeriodo $periodo, NominaEmpleado $empleado): JsonResponse
    {
        $liq = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->first();
        if ($liq) {
            $liq->setRelation('periodo', $periodo);
        }

        return response()->json([
            'ok' => true,
            'lineas' => $liq ? $liq->lineasBono() : [],
            'monto' => $liq ? round((float) $liq->abonos, 2) : 0,
            'bono_manual' => $liq ? $liq->bonoManual() : 0,
            'bono_meta' => $liq ? $liq->bonoProductosMeta() : 0,
        ]);
    }

    public function agregarBono(Request $request, NominaPeriodo $periodo, NominaEmpleado $empleado): JsonResponse
    {
        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return response()->json(['ok' => false, 'message' => $msg], 422);
        }

        $data = $request->validate([
            'monto' => ['required', 'numeric', 'min:0.01'],
            'motivo' => ['required', 'string', 'max:500'],
        ]);

        if (! $empleado->generaComision()) {
            return response()->json(['ok' => false, 'message' => 'Esa persona no genera comisión.'], 422);
        }

        $motivo = trim((string) $data['motivo']);
        if ($motivo === '') {
            return response()->json(['ok' => false, 'message' => 'Indica el motivo del bono.'], 422);
        }

        try {
            $this->registrarBonoComision(
                $empleado,
                $periodo->fecha_fin->toDateString(),
                round((float) $data['monto'], 2),
                $motivo
            );
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'No se pudo guardar el bono.',
            ], 422);
        }

        return $this->responderBonoActualizado(
            $periodo,
            $empleado,
            'Bono de $'.number_format((float) $data['monto'], 2).' agregado a '.$empleado->nombre().'.'
        );
    }

    public function anularBono(Request $request, NominaPeriodo $periodo, NominaEmpleado $empleado): JsonResponse
    {
        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return response()->json(['ok' => false, 'message' => $msg], 422);
        }

        $data = $request->validate([
            'origen' => ['required', 'in:ajuste,abono'],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        $id = (int) $data['id'];
        try {
            if ($data['origen'] === 'ajuste') {
                $ajuste = NominaEmpleadoAjuste::query()
                    ->where('empleado_id', $empleado->id)
                    ->findOrFail($id);
                $this->ajustes->quitarBonoComision($ajuste, $periodo);
            } else {
                $abono = NominaComisionAbono::query()
                    ->where('empleado_id', $empleado->id)
                    ->findOrFail($id);
                $pertenece = (int) $abono->periodo_id === (int) $periodo->id
                    || ($abono->estado === 'PENDIENTE'
                        && $abono->fecha
                        && $abono->fecha->toDateString() >= $periodo->fecha_inicio->toDateString()
                        && $abono->fecha->toDateString() <= $periodo->fecha_fin->toDateString());
                if (! $pertenece) {
                    throw ValidationException::withMessages([
                        'abono' => 'Ese abono no está en esta quincena.',
                    ]);
                }
                $abono->estado = 'CANCELADO';
                $abono->periodo_id = null;
                $abono->save();
            }
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'No se pudo anular el bono.',
            ], 422);
        }

        return $this->responderBonoActualizado($periodo, $empleado, 'Bono anulado. Se actualizó solo esta persona.');
    }

    public function opcionesDeduccion(NominaPeriodo $periodo, NominaEmpleado $empleado): JsonResponse
    {
        $saldoFaltante = $this->faltantes->saldoCuenta($empleado);
        $saldoPrestamo = 0.0;
        if (Schema::hasTable('nomina_prestamos')) {
            $saldoPrestamo = round((float) \App\Models\Nomina\NominaPrestamo::query()
                ->where('empleado_id', $empleado->id)
                ->whereIn('estado', ['PENDIENTE', 'ACTIVO'])
                ->where('saldo_pendiente', '>', 0)
                ->sum('saldo_pendiente'), 2);
        }

        $liq = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->first();

        return response()->json([
            'ok' => true,
            'saldo_faltante' => $saldoFaltante,
            'saldo_prestamo' => $saldoPrestamo,
            'lineas' => $liq ? $liq->lineasDescuento() : [],
            'monto' => $liq ? round((float) $liq->descuentos + (float) $liq->prestamos, 2) : 0,
        ]);
    }

    public function anularDeduccion(Request $request, NominaPeriodo $periodo, NominaEmpleado $empleado): JsonResponse
    {
        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return response()->json(['ok' => false, 'message' => $msg], 422);
        }

        $data = $request->validate([
            'origen' => ['required', 'in:comision_descuento,ajuste,mercancia,plan'],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        $id = (int) $data['id'];
        $userId = auth()->id();
        match ($data['origen']) {
            'comision_descuento' => $this->deudas->restaurarPendienteComision(
                NominaComisionDescuento::query()->where('empleado_id', $empleado->id)->findOrFail($id),
                NominaPeriodoExclusion::ENTIDAD_COMISION_DESCUENTO,
                $periodo,
                $userId
            ),
            'ajuste' => $this->deudas->restaurarPendienteComision(
                NominaEmpleadoAjuste::query()->where('empleado_id', $empleado->id)->findOrFail($id),
                NominaPeriodoExclusion::ENTIDAD_AJUSTE,
                $periodo,
                $userId
            ),
            'mercancia' => $this->deudas->restaurarPendienteComision(
                \App\Models\Nomina\NominaDescuentoMercancia::query()->where('empleado_id', $empleado->id)->findOrFail($id),
                NominaPeriodoExclusion::ENTIDAD_MERCANCIA,
                $periodo,
                $userId
            ),
            'plan' => $this->deudas->restaurarPendienteComision(
                NominaPrestamoPlan::query()->where('empleado_id', $empleado->id)->findOrFail($id),
                NominaPeriodoExclusion::ENTIDAD_PLAN,
                $periodo,
                $userId
            ),
        };

        return $this->responderDeduccionActualizada($periodo, $empleado, 'Concepto quitado de la quincena (sigue pendiente).');
    }

    public function aplicarDeduccion(Request $request, NominaPeriodo $periodo, NominaEmpleado $empleado): JsonResponse
    {
        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return response()->json(['ok' => false, 'message' => $msg], 422);
        }

        $data = $request->validate([
            'tipo' => ['required', 'in:descuento,faltante,prestamo'],
            'id' => ['nullable', 'integer', 'min:1'],
            'monto' => ['nullable', 'numeric', 'min:0.01'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            if ($data['tipo'] === 'descuento') {
                $monto = round((float) ($data['monto'] ?? 0), 2);
                $motivo = trim((string) ($data['motivo'] ?? ''));
                if ($monto < 0.01) {
                    throw ValidationException::withMessages(['monto' => 'Indica el monto del descuento.']);
                }
                if ($motivo === '') {
                    $motivo = 'Descuento quincena';
                }
                $this->registrarDescuentoComision(
                    $empleado,
                    $periodo->fecha_fin->toDateString(),
                    $monto,
                    $motivo,
                    'deduccion'
                );
            } elseif ($data['tipo'] === 'faltante') {
                $monto = round((float) ($data['monto'] ?? 0), 2);
                if ($monto < 0.01) {
                    throw ValidationException::withMessages(['monto' => 'Indica cuánto vas a descontar del faltante.']);
                }
                $this->faltantes->descontarDeCuenta(
                    $empleado,
                    $monto,
                    auth()->id(),
                    'Descuento comisión '.$periodo->etiqueta,
                    $periodo->fecha_fin->toDateString(),
                    NominaComisionDescuento::DESTINO_COMISION
                );
            } else {
                $monto = round((float) ($data['monto'] ?? 0), 2);
                if ($monto < 0.01) {
                    throw ValidationException::withMessages(['monto' => 'Indica cuánto vas a descontar del préstamo.']);
                }
                $quincena = [
                    'inicio' => $periodo->fecha_inicio->copy()->startOfDay(),
                    'fin' => $periodo->fecha_fin->copy()->startOfDay(),
                    'etiqueta' => (string) $periodo->etiqueta,
                ];
                $n = $this->planes->programarLibreEmpleado(
                    $empleado,
                    $monto,
                    NominaPrestamoPlan::DESTINO_COMISION,
                    $quincena,
                    auth()->id()
                );
                if ($n < 1) {
                    throw ValidationException::withMessages([
                        'monto' => 'No se pudo programar el descuento del préstamo (sin saldo o ya aplicado en esta quincena).',
                    ]);
                }
            }
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'No se pudo aplicar.',
            ], 422);
        }

        return $this->responderDeduccionActualizada($periodo, $empleado, 'Ajuste aplicado a la quincena.');
    }

    public function guardarDescuentoRapido(Request $request, NominaPeriodo $periodo, NominaEmpleado $empleado): JsonResponse
    {
        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return response()->json(['ok' => false, 'message' => $msg], 422);
        }

        $data = $request->validate([
            'monto' => ['required', 'numeric', 'min:0.01'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $motivo = trim((string) ($data['motivo'] ?? ''));
        if ($motivo === '') {
            $motivo = 'Descuento quincena';
        }

        try {
            $this->registrarDescuentoComision(
                $empleado,
                $periodo->fecha_fin->toDateString(),
                round((float) $data['monto'], 2),
                $motivo,
                'deduccion'
            );
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'No se pudo guardar.',
            ], 422);
        }

        return $this->responderDeduccionActualizada(
            $periodo,
            $empleado,
            'Descuento de $'.number_format((float) $data['monto'], 2).' guardado a '.$empleado->nombre().'.'
        );
    }

    private function responderDeduccionActualizada(NominaPeriodo $periodo, NominaEmpleado $empleado, string $mensaje): JsonResponse
    {
        $liqAntes = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->first();

        $liq = $periodo->estado === NominaPeriodo::ABIERTO
            ? $liqAntes
            : $this->refrescarLiquidacionTrasDeduccion($periodo, $empleado);

        $monto = $liq ? round((float) $liq->descuentos + (float) $liq->prestamos, 2) : 0.0;
        $lineas = $liq
            ? app(\App\Services\Nomina\NominaDescuentoComentarios::class)->lineasComisionDesdePeriodo($periodo, $empleado)
            : [];

        return response()->json([
            'ok' => true,
            'message' => $mensaje,
            'empleado_id' => (int) $empleado->id,
            'monto' => $monto,
            'lineas' => $lineas,
            'retencion' => $liq ? round((float) $liq->retencion, 2) : null,
            'total_pagar' => $liq ? $liq->totalPagarNeto() : null,
            'delta_descuentos' => $liq && $liqAntes
                ? round($monto - ((float) $liqAntes->descuentos + (float) $liqAntes->prestamos), 2)
                : 0.0,
            'delta_retencion' => $liq && $liqAntes
                ? round((float) $liq->retencion - (float) $liqAntes->retencion, 2)
                : 0.0,
            'delta_pagar' => $liq && $liqAntes
                ? round($liq->totalPagarNeto() - $liqAntes->totalPagarNeto(), 2)
                : 0.0,
        ]);
    }

    private function refrescarLiquidacionTrasDeduccion(NominaPeriodo $periodo, NominaEmpleado $empleado): ?NominaLiquidacionComision
    {
        $liq = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->first();
        if (! $liq) {
            return null;
        }

        $descuentosCd = $this->aplicarDescuentosComisionEmpleado($periodo, $empleado);
        $this->ajustes->aplicarComision($periodo, $empleado, NominaEmpleadoAjuste::TIPO_DEDUCCION);
        $this->mercancia->aplicarComision($periodo, $empleado);
        [, $prestamosNuevos] = $this->planes->aplicarLibresEmpleado(
            $empleado,
            $periodo,
            auth()->id(),
            NominaPrestamoPlan::DESTINO_COMISION
        );

        $descuentosAjTotal = $this->ajustes->totalAplicado(
            $periodo,
            $empleado,
            NominaEmpleadoAjuste::DESTINO_COMISION,
            NominaEmpleadoAjuste::TIPO_DEDUCCION
        );
        $descuentosMerTotal = 0.0;
        if (Schema::hasTable('nomina_descuentos_mercancia')) {
            $descuentosMerTotal = (float) \App\Models\Nomina\NominaDescuentoMercancia::query()
                ->where('empleado_id', $empleado->id)
                ->where('nomina_periodo_id', $periodo->id)
                ->where('destino', \App\Models\Nomina\NominaDescuentoMercancia::DESTINO_COMISION)
                ->where('estado', '!=', 'CANCELADO')
                ->sum('monto');
        }

        $descuentos = round($descuentosCd + $descuentosAjTotal + $descuentosMerTotal, 2);

        $prestamos = 0.0;
        if (Schema::hasTable('nomina_prestamo_planes')) {
            $prestamos = (float) NominaPrestamoPlan::query()
                ->where('empleado_id', $empleado->id)
                ->where('destino', NominaPrestamoPlan::DESTINO_COMISION)
                ->where('nomina_periodo_id', $periodo->id)
                ->where('estado', '!=', NominaPrestamoPlan::CANCELADO)
                ->sum('monto');
        }
        $prestamos = round(max($prestamos, (float) $prestamosNuevos), 2);

        $abonos = round((float) $liq->abonos, 2);
        $comisionTotal = round((float) $liq->comision_total, 2);
        $bruto = round($comisionTotal + $abonos, 2);
        $modo = (string) ($liq->modo ?: $empleado->modo_comision);
        $retencionPct = (float) ($liq->retencion_pct ?? \App\Models\Nomina\NominaConfig::getDecimal('retencion_comision_pct', 10));

        if ($empleado->exentoRetencionComision()) {
            $retencionPct = 0.0;
            $retenible = 0.0;
        } elseif ($modo === NominaEmpleado::COMISION_SERVICIO_TECNICO) {
            $retenible = round((float) $liq->comision_telefonia + (float) $liq->comision_otros + $abonos, 2);
        } else {
            $retenible = $bruto;
        }

        $retencion = round($retenible * $retencionPct / 100, 2);
        $totalPagar = NominaLiquidacionComision::pisoPago($bruto - $retencion - $descuentos - $prestamos);

        $lineas = app(\App\Services\Nomina\NominaDescuentoComentarios::class)
            ->lineasComisionDesdePeriodo($periodo, $empleado);
        $snapshot = is_array($liq->snapshot) ? $liq->snapshot : [];
        $snapshot['descuentos_lineas'] = $lineas;

        $liq->forceFill([
            'descuentos' => $descuentos,
            'prestamos' => $prestamos,
            'retencion_pct' => $retencionPct,
            'retencion' => $retencion,
            'total_pagar' => $totalPagar,
            'snapshot' => $snapshot,
        ])->save();

        $registro = \App\Models\Nomina\NominaRegistro::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->first();
        if ($registro) {
            $desglose = $registro->desglose();
            $desglose['prestamos_comision'] = $prestamos;
            if (isset($desglose['liquidacion']) && is_array($desglose['liquidacion'])) {
                $desglose['liquidacion']['descuentos'] = $descuentos;
                $desglose['liquidacion']['prestamos'] = $prestamos;
                $desglose['liquidacion']['retencion'] = $retencion;
                $desglose['liquidacion']['total_pagar'] = $totalPagar;
            }
            $registro->update([
                'total_comisiones' => $totalPagar,
                'observaciones' => json_encode($desglose, JSON_UNESCAPED_UNICODE),
            ]);
        }

        // Silenciar unused en análisis estático: se usa al aplicar pendientes.
        unset($descuentosAj, $descuentosMer);

        return $liq->fresh();
    }

    private function aplicarDescuentosComisionEmpleado(NominaPeriodo $periodo, NominaEmpleado $empleado): float
    {
        if (! Schema::hasTable('nomina_comision_descuentos')) {
            return 0.0;
        }

        $inicio = $periodo->fecha_inicio->toDateString();
        $fin = $periodo->fecha_fin->toDateString();
        $pago = $periodo->fecha_pago_comision?->toDateString()
            ?? $periodo->fecha_fin?->copy()->addDays(3)->toDateString();
        if ($pago && $pago > $fin) {
            $fin = $pago;
        }

        $items = NominaComisionDescuento::query()
            ->where('empleado_id', $empleado->id)
            ->where('tipo', '!=', 'PRESTAMO')
            ->where('estado', '!=', 'CANCELADO')
            ->where(function ($q) use ($periodo, $inicio, $fin) {
                $q->where('periodo_id', $periodo->id)
                    ->orWhere(function ($q2) use ($inicio, $fin) {
                        $q2->where('estado', 'PENDIENTE')
                            ->whereDate('fecha', '>=', $inicio)
                            ->whereDate('fecha', '<=', $fin);
                    });
            })
            ->where(function ($q) {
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
            })
            ->get();

        foreach ($items as $item) {
            if ($item->estado !== 'APLICADO' || (int) $item->periodo_id !== (int) $periodo->id) {
                $item->update([
                    'estado' => 'APLICADO',
                    'periodo_id' => $periodo->id,
                ]);
            }
        }

        return round((float) $items->sum('monto'), 2);
    }

    private function refrescarLiquidacionTrasBono(NominaPeriodo $periodo, NominaEmpleado $empleado): ?NominaLiquidacionComision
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

        $abonosExtra = $this->aplicarAbonosComisionEmpleado($periodo, $empleado);
        $abonos = round($abonosAjuste + $abonosExtra + $liq->bonoProductosMeta(), 2);
        $comisionTotal = round((float) $liq->comision_total, 2);
        $bruto = round($comisionTotal + $abonos, 2);
        $modo = (string) ($liq->modo ?: $empleado->modo_comision);
        $retencionPct = (float) ($liq->retencion_pct ?? \App\Models\Nomina\NominaConfig::getDecimal('retencion_comision_pct', 10));

        if ($empleado->exentoRetencionComision()) {
            $retencionPct = 0.0;
            $retenible = 0.0;
        } elseif ($modo === NominaEmpleado::COMISION_SERVICIO_TECNICO) {
            $retenible = round(
                (float) $liq->comision_telefonia + (float) $liq->comision_otros + $abonos,
                2
            );
        } else {
            $retenible = $bruto;
        }

        $retencion = round($retenible * $retencionPct / 100, 2);
        $descuentos = round((float) $liq->descuentos, 2);
        $prestamos = round((float) $liq->prestamos, 2);
        $totalPagar = NominaLiquidacionComision::pisoPago($bruto - $retencion - $descuentos - $prestamos);

        $liq->forceFill([
            'abonos' => $abonos,
            'retencion_pct' => $retencionPct,
            'retencion' => $retencion,
            'total_pagar' => $totalPagar,
        ])->save();

        return $liq->fresh();
    }

    private function responderBonoActualizado(NominaPeriodo $periodo, NominaEmpleado $empleado, string $mensaje): JsonResponse
    {
        $liqAntes = NominaLiquidacionComision::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->first();

        $liq = $periodo->estado === NominaPeriodo::ABIERTO
            ? $liqAntes
            : $this->refrescarLiquidacionTrasBono($periodo, $empleado);

        if ($liq) {
            $liq->setRelation('periodo', $periodo);
        }

        $abonos = $liq ? round((float) $liq->abonos, 2) : 0.0;
        $lineas = $liq ? $liq->lineasBono() : [];

        return response()->json([
            'ok' => true,
            'message' => $mensaje,
            'empleado_id' => (int) $empleado->id,
            'abonos' => $abonos,
            'bono_manual' => $liq ? $liq->bonoManual() : 0.0,
            'bono_meta' => $liq ? $liq->bonoProductosMeta() : 0.0,
            'lineas' => $lineas,
            'retencion' => $liq ? round((float) $liq->retencion, 2) : null,
            'total_pagar' => $liq ? $liq->totalPagarNeto() : null,
            'comision_total' => $liq ? round((float) $liq->comision_total, 2) : null,
            'delta_abonos' => $liq && $liqAntes
                ? round((float) $liq->abonos - (float) $liqAntes->abonos, 2)
                : 0.0,
            'delta_retencion' => $liq && $liqAntes
                ? round((float) $liq->retencion - (float) $liqAntes->retencion, 2)
                : 0.0,
            'delta_pagar' => $liq && $liqAntes
                ? round($liq->totalPagarNeto() - $liqAntes->totalPagarNeto(), 2)
                : 0.0,
        ]);
    }

    private function aplicarAbonosComisionEmpleado(NominaPeriodo $periodo, NominaEmpleado $empleado): float
    {
        if (! Schema::hasTable('nomina_comision_abonos')) {
            return 0.0;
        }

        $inicio = $periodo->fecha_inicio->toDateString();
        $fin = $periodo->fecha_fin->toDateString();
        $pago = $periodo->fecha_pago_comision?->toDateString()
            ?? $periodo->fecha_fin?->copy()->addDays(3)->toDateString();
        if ($pago && $pago > $fin) {
            $fin = $pago;
        }

        $query = NominaComisionAbono::query()
            ->where('empleado_id', $empleado->id)
            ->where('estado', '!=', 'CANCELADO')
            ->where(function ($q) use ($periodo, $inicio, $fin) {
                $q->where(function ($ya) use ($periodo) {
                    $ya->where('periodo_id', $periodo->id)
                        ->whereIn('estado', ['PENDIENTE', 'APLICADO']);
                })->orWhere(function ($q2) use ($inicio, $fin) {
                    $q2->where('estado', 'PENDIENTE')
                        ->whereNull('periodo_id')
                        ->whereDate('fecha', '>=', $inicio)
                        ->whereDate('fecha', '<=', $fin);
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

    public function aplicarBonos(Request $request, NominaPeriodo $periodo): RedirectResponse
    {
        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['estado' => $msg]);
        }

        $marcadosBonos = array_map('intval', (array) $request->input('ajuste_ids', []));
        $marcadosPlanes = array_map('intval', (array) $request->input('plan_ids', []));
        $marcadosFaltantes = array_map('intval', (array) $request->input('faltante_ids', []));
        $marcadosDescuentos = array_map('intval', (array) $request->input('descuento_ids', []));
        $marcadosMercancia = array_map('intval', (array) $request->input('mercancia_ids', []));
        $ajustes = $this->ajustesPeriodo($periodo);
        $quitados = 0;
        $empleadosBono = [];

        foreach ($ajustes['bonos'] as $bono) {
            if (in_array((int) $bono->id, $marcadosBonos, true)) {
                continue;
            }
            $this->ajustes->quitarBonoComision($bono, $periodo);
            $empleadosBono[] = (int) $bono->empleado_id;
            $quitados++;
        }
        $quitadosBonos = $quitados;
        $userId = auth()->id();
        $quitados += $this->omitirNoMarcados($ajustes['prestamos'], $marcadosPlanes, function ($plan) use ($periodo, $userId) {
            $this->deudas->restaurarPendienteComision($plan, NominaPeriodoExclusion::ENTIDAD_PLAN, $periodo, $userId);
        });
        $quitados += $this->omitirNoMarcados($ajustes['faltantes'], $marcadosFaltantes, function ($item) use ($periodo, $userId) {
            $this->deudas->restaurarPendienteComision($item, NominaPeriodoExclusion::ENTIDAD_COMISION_DESCUENTO, $periodo, $userId);
        });
        $quitados += $this->omitirNoMarcados($ajustes['descuentos'], $marcadosDescuentos, function ($item) use ($periodo, $userId) {
            $this->deudas->restaurarPendienteComision($item, NominaPeriodoExclusion::ENTIDAD_AJUSTE, $periodo, $userId);
        });
        $marcadosOtros = array_map('intval', (array) $request->input('otro_ids', []));
        $quitados += $this->omitirNoMarcados($ajustes['otros'], $marcadosOtros, function ($item) use ($periodo, $userId) {
            $this->deudas->restaurarPendienteComision($item, NominaPeriodoExclusion::ENTIDAD_COMISION_DESCUENTO, $periodo, $userId);
        });
        $quitados += $this->omitirNoMarcados($ajustes['mercancia'], $marcadosMercancia, function ($item) use ($periodo, $userId) {
            $this->deudas->restaurarPendienteComision($item, NominaPeriodoExclusion::ENTIDAD_MERCANCIA, $periodo, $userId);
        });

        // Lo marcado vuelve a poder aplicarse en esta quincena.
        foreach ($marcadosFaltantes as $fid) {
            $this->deudas->quitarExclusion($periodo, NominaPeriodoExclusion::ENTIDAD_COMISION_DESCUENTO, $fid);
        }
        foreach ($marcadosDescuentos as $aid) {
            $this->deudas->quitarExclusion($periodo, NominaPeriodoExclusion::ENTIDAD_AJUSTE, $aid);
        }
        foreach ($marcadosPlanes as $pid) {
            $this->deudas->quitarExclusion($periodo, NominaPeriodoExclusion::ENTIDAD_PLAN, $pid);
        }
        foreach ($marcadosMercancia as $mid) {
            $this->deudas->quitarExclusion($periodo, NominaPeriodoExclusion::ENTIDAD_MERCANCIA, $mid);
        }
        foreach ($marcadosOtros as $oid) {
            $this->deudas->quitarExclusion($periodo, NominaPeriodoExclusion::ENTIDAD_COMISION_DESCUENTO, $oid);
        }

        if ($quitados > 0 && $periodo->estado !== NominaPeriodo::ABIERTO) {
            if ($quitados === $quitadosBonos) {
                foreach (array_unique($empleadosBono) as $empleadoId) {
                    $empleado = NominaEmpleado::query()->find($empleadoId);
                    if ($empleado) {
                        $this->refrescarLiquidacionTrasBono($periodo, $empleado);
                    }
                }
            } else {
                $this->periods->recalcularComisiones($periodo, auth()->id());
            }
        }

        $mensaje = $quitados > 0
            ? 'Selección aplicada. Se quitaron '.$quitados.' concepto(s) de la quincena.'
            : 'Selección aplicada. Lo marcado sigue en la quincena.';

        return redirect()
            ->route('nomina.comisiones.show', $periodo)
            ->with('status', $mensaje);
    }

    public function registrarEgresoSt(Request $request, NominaPeriodo $periodo, NominaEmpleado $empleado): RedirectResponse
    {
        $volver = fn () => redirect()->route('nomina.comisiones.show', $periodo);

        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return $volver()->withErrors(['estado' => $msg]);
        }
        if (! $empleado->es_servicio_tecnico) {
            return $volver()->withErrors(['empleado' => $empleado->nombre().' no es de servicio técnico.']);
        }

        $validator = validator($request->all(), [
            'monto' => ['required', 'numeric', 'not_in:0', 'between:-100000,100000'],
            'motivo' => ['required', 'string', 'min:3', 'max:255'],
        ], [
            'monto.not_in' => 'El monto no puede ser 0.',
            'motivo.required' => 'El motivo es obligatorio.',
            'motivo.min' => 'Escribe un motivo de al menos 3 caracteres.',
        ]);
        if ($validator->fails()) {
            return $volver()->withErrors($validator)->withInput();
        }

        $data = $validator->validated();
        NominaStEgresoAjuste::create([
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleado->id,
            'monto' => round((float) $data['monto'], 2),
            'motivo' => trim($data['motivo']),
            'created_by' => auth()->id(),
        ]);

        $mensaje = $empleado->nombre().': egreso 058 de $'.number_format((float) $data['monto'], 2).' registrado.';
        if ($periodo->estado !== NominaPeriodo::ABIERTO) {
            $this->periods->recalcularComisiones($periodo, auth()->id());
            $mensaje .= ' Comisiones recalculadas.';
        }

        return $volver()->with('status', $mensaje);
    }

    public function quitarEgresoSt(NominaPeriodo $periodo, NominaStEgresoAjuste $ajuste): RedirectResponse
    {
        $volver = fn () => redirect()->route('nomina.comisiones.show', $periodo);

        if ((int) $ajuste->periodo_id !== (int) $periodo->id) {
            abort(404);
        }
        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return $volver()->withErrors(['estado' => $msg]);
        }

        $ajuste->delete();

        $mensaje = 'Egreso 058 manual quitado.';
        if ($periodo->estado !== NominaPeriodo::ABIERTO) {
            $this->periods->recalcularComisiones($periodo, auth()->id());
            $mensaje .= ' Comisiones recalculadas.';
        }

        return $volver()->with('status', $mensaje);
    }

    public function aplicarEgresosSt(Request $request, NominaPeriodo $periodo, NominaEmpleado $empleado): RedirectResponse
    {
        $volver = fn () => redirect()->route('nomina.comisiones.show', $periodo);

        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return $volver()->withErrors(['estado' => $msg]);
        }
        if (! $empleado->es_servicio_tecnico) {
            return $volver()->withErrors(['empleado' => $empleado->nombre().' no es de servicio técnico.']);
        }
        if (! Schema::hasTable('nomina_st_egreso_exclusiones')) {
            return $volver()->withErrors(['estado' => 'Falta migrar la tabla de exclusiones de egresos 058.']);
        }

        $egresos = $this->egresosStFlujoDelPeriodo($periodo)->get($empleado->id, collect());
        $idsDisponibles = $egresos->pluck('id')->map(fn ($id) => (int) $id)->all();
        $marcados = collect($request->input('egreso_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => in_array($id, $idsDisponibles, true))
            ->values()
            ->all();
        $excluir = array_values(array_diff($idsDisponibles, $marcados));

        NominaStEgresoExclusion::query()
            ->where('periodo_id', $periodo->id)
            ->where('empleado_id', $empleado->id)
            ->delete();

        foreach ($excluir as $flujoId) {
            NominaStEgresoExclusion::create([
                'periodo_id' => $periodo->id,
                'empleado_id' => $empleado->id,
                'flujo_caja_id' => $flujoId,
                'created_by' => auth()->id(),
            ]);
        }

        $mensaje = $empleado->nombre().': '
            .count($marcados).' egreso(s) 058 se descuentan'
            .(count($excluir) > 0 ? ', '.count($excluir).' no' : '')
            .'.';

        if ($periodo->estado !== NominaPeriodo::ABIERTO) {
            $this->periods->recalcularComisiones($periodo, auth()->id());
            $mensaje .= ' Comisiones recalculadas.';
        }

        return $volver()->with('status', $mensaje);
    }

    /** @return Collection<int, Collection<int, object>> */
    private function egresosStFlujoDelPeriodo(NominaPeriodo $periodo): Collection
    {
        if (! Schema::hasTable('flujo_cajas') || ! Schema::hasColumn('flujo_cajas', 'nomina_empleado_id')) {
            return collect();
        }

        $detalleExpr = match (true) {
            Schema::hasColumn('flujo_cajas', 'motivo') => "COALESCE(NULLIF(TRIM(motivo), ''), 'Sin detalle')",
            Schema::hasColumn('flujo_cajas', 'descripcion') => "COALESCE(NULLIF(TRIM(descripcion), ''), 'Sin detalle')",
            Schema::hasColumn('flujo_cajas', 'concepto') => "COALESCE(NULLIF(TRIM(concepto), ''), 'Sin detalle')",
            default => "'Sin detalle'",
        };

        $rows = DB::table('flujo_cajas')
            ->where('tipo_gasto', '058 - SERVICIO TECNICO (GARANTIAS)')
            ->whereNotNull('nomina_empleado_id')
            ->whereBetween('fecha', [$periodo->fecha_inicio->toDateString(), $periodo->fecha_fin->toDateString()])
            ->when(Schema::hasColumn('flujo_cajas', 'anulado'), fn ($q) => $q->where(fn ($w) => $w->where('anulado', false)->orWhereNull('anulado')))
            ->orderBy('fecha')
            ->orderBy('id')
            ->select('id', 'fecha', 'nomina_empleado_id', 'monto_usd', 'monto_bs', 'tasa_cambio')
            ->selectRaw($detalleExpr.' as detalle')
            ->selectRaw('CASE
                WHEN monto_usd IS NOT NULL AND monto_usd <> 0 THEN ABS(monto_usd)
                WHEN tasa_cambio IS NOT NULL AND tasa_cambio > 0 THEN ABS(monto_bs) / tasa_cambio
                ELSE 0 END as monto_usd_calc')
            ->get();

        return $rows
            ->map(function ($row) {
                $row->monto_usd_calc = round((float) $row->monto_usd_calc, 2);
                $row->id = (int) $row->id;
                $row->nomina_empleado_id = (int) $row->nomina_empleado_id;

                return $row;
            })
            ->groupBy('nomina_empleado_id');
    }

    public function recalcular(Request $request, NominaPeriodo $periodo): RedirectResponse
    {
        $alcance = (string) $request->input('alcance', 'todos');
        if (! in_array($alcance, ['todos', 'persona'], true)) {
            $alcance = 'todos';
        }

        try {
            if ($alcance === 'persona') {
                $data = $request->validate([
                    'empleado_id' => ['required', 'integer', 'exists:nomina_empleados,id'],
                ], [
                    'empleado_id.required' => 'Elige la persona a recalcular.',
                ]);
                $empleado = NominaEmpleado::query()->findOrFail((int) $data['empleado_id']);
                $this->periods->recalcularComisionesEmpleados($periodo, [$empleado->id], auth()->id());
                $mensaje = 'Comisión de '.$empleado->nombre().' recalculada con las ventas y bonos actuales.';
            } else {
                $this->periods->recalcularComisiones($periodo, auth()->id());
                $mensaje = 'Comisiones recalculadas con ventas, bonos de productos meta y la tasa BCV del día.';
            }
        } catch (ValidationException $e) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors($e->errors())
                ->withInput();
        }

        return redirect()
            ->route('nomina.comisiones.show', $periodo)
            ->with('status', $mensaje);
    }

    public function toggleExentoRetencion(Request $request, NominaPeriodo $periodo, NominaEmpleado $empleado): RedirectResponse
    {
        if ($msg = $this->mensajeSiNoEditable($periodo)) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['estado' => $msg]);
        }

        $exento = $request->boolean('exento_retencion_comision');

        $empleado->exento_retencion_comision = $exento;
        $empleado->save();

        $msg = $exento
            ? $empleado->nombre().': marcado sin retención de comisión.'
            : $empleado->nombre().': se vuelve a aplicar retención de comisión.';

        if ($periodo->estado !== NominaPeriodo::ABIERTO) {
            $this->periods->recalcularComisiones($periodo, auth()->id());
            $msg .= ' Comisiones recalculadas.';
        } else {
            $msg .= ' Usa Recalcular comisiones para actualizar montos.';
        }

        return redirect()
            ->route('nomina.comisiones.show', $periodo)
            ->with('status', $msg);
    }

    private function mensajeSiNoEditable(NominaPeriodo $periodo): ?string
    {
        if ($periodo->comisionesPagadas()) {
            return 'Las comisiones de esta quincena ya están pagadas. Ya no se puede editar.';
        }
        if ($periodo->estado === NominaPeriodo::CERRADO) {
            return 'La quincena está cerrada. Ya no se puede editar.';
        }

        return null;
    }

    public function exportarBanco(NominaPeriodo $periodo, NominaEmpresa $empresa): StreamedResponse|RedirectResponse
    {
        if ($periodo->estado === NominaPeriodo::ABIERTO) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['periodo' => 'Calcula la nómina antes de generar el archivo del banco.']);
        }

        $tasa = $this->bcv->tasaParaPeriodo($periodo);
        $contenido = $this->bankFile->generarComisiones($periodo, $empresa, $tasa);
        $nombre = $this->bankFile->nombreArchivoComisiones($periodo, $empresa);
        $this->periods->marcarComisionesPagadoPorTxt($periodo, auth()->id());

        return response()->streamDownload(function () use ($contenido) {
            echo $contenido;
        }, $nombre, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    public function exportarBancoTodo(Request $request, NominaPeriodo $periodo): StreamedResponse|RedirectResponse
    {
        if ($periodo->estado === NominaPeriodo::ABIERTO) {
            return redirect()
                ->route('nomina.comisiones.show', $periodo)
                ->withErrors(['periodo' => 'Calcula la nómina antes de generar el archivo del banco.']);
        }

        $datos = $request->validate([
            'empleados' => ['required', 'array', 'min:1'],
            'empleados.*' => ['integer'],
        ]);

        $tasa = $this->bcv->tasaParaPeriodo($periodo);
        $contenido = $this->bankFile->generarComisionesSeleccion($periodo, $tasa, $datos['empleados']);
        $nombre = $this->bankFile->nombreArchivoComisionesSeleccion($periodo);
        $this->periods->marcarComisionesPagadoPorTxt($periodo, auth()->id());

        return response()->streamDownload(function () use ($contenido) {
            echo $contenido;
        }, $nombre, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    private function tabDeConcepto(string $concepto): string
    {
        return match ($concepto) {
            'prestamo' => 'prestamos',
            'faltante' => 'faltantes',
            'descuento' => 'descuentos',
            default => 'bonos',
        };
    }

    private function registrarBonoComision(NominaEmpleado $empleado, string $fecha, float $monto, string $motivo): string
    {
        if ($motivo === '') {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo del bono.']);
        }

        $this->ajustes->create($empleado, [
            'fecha' => $fecha,
            'tipo' => NominaEmpleadoAjuste::TIPO_BONIFICACION,
            'destino' => NominaEmpleadoAjuste::DESTINO_COMISION,
            'monto' => $monto,
            'motivo' => $motivo,
        ], auth()->id());

        return 'Bono de $'.number_format($monto, 2).' registrado a '.$empleado->nombre().'.';
    }

    private function registrarPrestamoComision(NominaEmpleado $empleado, NominaPeriodo $periodo, string $fecha, float $monto, string $motivo): string
    {
        $prestamo = $this->loans->create($empleado, [
            'fecha' => $fecha,
            'fecha_inicio' => $fecha,
            'monto_original' => $monto,
            'motivo' => $motivo !== '' ? $motivo : null,
        ], auth()->id());

        $programados = $this->planes->programarLibreEmpleado(
            $empleado,
            $monto,
            NominaPrestamoPlan::DESTINO_COMISION,
            [
                'inicio' => $periodo->fecha_inicio,
                'fin' => $periodo->fecha_fin,
                'etiqueta' => $periodo->etiqueta,
            ],
            auth()->id(),
            $prestamo->id
        );

        if ($programados < 1) {
            throw ValidationException::withMessages([
                'monto' => 'El préstamo se creó, pero no se pudo programar el descuento de esta quincena.',
            ]);
        }

        return 'Préstamo de $'.number_format($monto, 2).' registrado a '.$empleado->nombre().' y programado en esta quincena.';
    }

    private function registrarFaltanteComision(NominaEmpleado $empleado, string $fecha, float $monto, string $motivo): string
    {
        $row = $this->faltantes->create($empleado, [
            'fecha' => $fecha,
            'monto' => $monto,
            'motivo' => $motivo !== '' ? $motivo : null,
        ], auth()->id());

        if (Schema::hasColumn('nomina_comision_descuentos', 'decision')) {
            $row->decision = NominaComisionDescuento::DECISION_DESCONTAR;
        }
        if (Schema::hasColumn('nomina_comision_descuentos', 'destino')) {
            $row->destino = NominaComisionDescuento::DESTINO_COMISION;
        }
        $row->save();

        return 'Faltante de caja de $'.number_format($monto, 2).' registrado a '.$empleado->nombre().'. Se descuenta de esta quincena.';
    }

    private function registrarDescuentoComision(NominaEmpleado $empleado, string $fecha, float $monto, string $motivo, string $formato): string
    {
        if (in_array($formato, ['deduccion', 'mercancia'], true) && $motivo === '') {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo del descuento.']);
        }

        if ($formato === 'mercancia') {
            $this->mercancia->create($empleado, [
                'fecha' => $fecha,
                'destino' => 'COMISION',
                'monto' => $monto,
                'motivo' => $motivo,
            ], auth()->id());

            return 'Descuento de mercancía de $'.number_format($monto, 2).' registrado a '.$empleado->nombre().'.';
        }

        if ($formato === 'deduccion' || $formato === '') {
            $this->ajustes->create($empleado, [
                'fecha' => $fecha,
                'tipo' => NominaEmpleadoAjuste::TIPO_DEDUCCION,
                'destino' => NominaEmpleadoAjuste::DESTINO_COMISION,
                'monto' => $monto,
                'motivo' => $motivo,
            ], auth()->id());

            return 'Deducción de $'.number_format($monto, 2).' registrada a '.$empleado->nombre().'.';
        }

        $tipo = in_array($formato, ['PERDIDA', 'DANO', 'OTRO'], true) ? $formato : 'OTRO';
        NominaComisionDescuento::create([
            'empleado_id' => $empleado->id,
            'fecha' => $fecha,
            'tipo' => $tipo,
            'monto' => round($monto, 2),
            'motivo' => $motivo !== '' ? mb_substr($motivo, 0, 255) : null,
            'estado' => 'PENDIENTE',
            'created_by' => auth()->id(),
        ]);

        $etiqueta = match ($tipo) {
            'PERDIDA' => 'Pérdida',
            'DANO' => 'Daño',
            default => 'Otro descuento',
        };

        return $etiqueta.' de $'.number_format($monto, 2).' registrado a '.$empleado->nombre().'.';
    }

    /**
     * @param  iterable<int, mixed>  $items
     * @param  list<int>  $marcados
     */
    private function omitirNoMarcados(iterable $items, array $marcados, callable $quitar): int
    {
        $quitados = 0;
        foreach ($items as $item) {
            if (in_array((int) $item->id, $marcados, true)) {
                continue;
            }
            $quitar($item);
            $quitados++;
        }

        return $quitados;
    }

    /**
     * @return array{bonos: \Illuminate\Support\Collection, prestamos: \Illuminate\Support\Collection, faltantes: \Illuminate\Support\Collection, descuentos: \Illuminate\Support\Collection, otros: \Illuminate\Support\Collection, mercancia: \Illuminate\Support\Collection}
     */
    private function ajustesPeriodo(NominaPeriodo $periodo): array
    {
        $vacio = collect();
        $schema = \Illuminate\Support\Facades\Schema::class;

        $prestamos = $schema::hasTable('nomina_prestamo_planes')
            ? \App\Models\Nomina\NominaPrestamoPlan::query()
                ->with(['empleado.cliente', 'prestamo'])
                ->where('destino', \App\Models\Nomina\NominaPrestamoPlan::DESTINO_COMISION)
                ->where('estado', '!=', \App\Models\Nomina\NominaPrestamoPlan::CANCELADO)
                ->where(function ($query) use ($periodo) {
                    $query->where('nomina_periodo_id', $periodo->id)
                        ->orWhere(function ($pendiente) use ($periodo) {
                            $pendiente->where('estado', \App\Models\Nomina\NominaPrestamoPlan::PENDIENTE)
                                ->whereDate('quincena_inicio', $periodo->fecha_inicio->toDateString())
                                ->whereDate('quincena_fin', $periodo->fecha_fin->toDateString());
                        });
                })
                ->orderBy('id')
                ->get()
            : $vacio;

        $descuentosComision = $schema::hasTable('nomina_comision_descuentos')
            ? \App\Models\Nomina\NominaComisionDescuento::query()
                ->with(['empleado.cliente'])
                ->where('estado', '!=', 'CANCELADO')
                ->where(function ($query) use ($periodo) {
                    $query->where('periodo_id', $periodo->id)
                        ->orWhere(function ($pendiente) use ($periodo) {
                            // Pendientes de esta quincena por fecha…
                            $pendiente->where('estado', 'PENDIENTE')
                                ->whereDate('fecha', '>=', $periodo->fecha_inicio->toDateString())
                                ->whereDate('fecha', '<=', $periodo->fecha_fin->toDateString());
                        })
                        ->orWhere(function ($pendienteSinPeriodo) {
                            // …o cualquier faltante/descuento aún sin aplicar (fecha de otra quincena).
                            $pendienteSinPeriodo->where('estado', 'PENDIENTE')
                                ->whereNull('periodo_id');
                        });
                })
                ->orderBy('id')
                ->get()
            : $vacio;

        $descuentos = $schema::hasTable('nomina_empleado_ajustes')
            ? NominaEmpleadoAjuste::query()
                ->with(['empleado.cliente'])
                ->where('tipo', NominaEmpleadoAjuste::TIPO_DEDUCCION)
                ->where('destino', NominaEmpleadoAjuste::DESTINO_COMISION)
                ->where('estado', '!=', NominaEmpleadoAjuste::CANCELADO)
                ->where(function ($query) use ($periodo) {
                    $query->where('nomina_periodo_id', $periodo->id)
                        ->orWhere(function ($pendiente) use ($periodo) {
                            $pendiente->where('estado', NominaEmpleadoAjuste::PENDIENTE)
                                ->whereDate('quincena_inicio', $periodo->fecha_inicio->toDateString())
                                ->whereDate('quincena_fin', $periodo->fecha_fin->toDateString());
                        });
                })
                ->orderBy('id')
                ->get()
            : $vacio;

        $mercancia = $schema::hasTable('nomina_descuentos_mercancia')
            ? \App\Models\Nomina\NominaDescuentoMercancia::query()
                ->with(['empleado.cliente'])
                ->where('destino', \App\Models\Nomina\NominaDescuentoMercancia::DESTINO_COMISION)
                ->where('estado', '!=', 'CANCELADO')
                ->where(function ($query) use ($periodo) {
                    $query->where('nomina_periodo_id', $periodo->id)
                        ->orWhere(function ($pendiente) use ($periodo) {
                            $pendiente->where('estado', 'PENDIENTE')
                                ->whereDate('quincena_inicio', $periodo->fecha_inicio->toDateString())
                                ->whereDate('quincena_fin', $periodo->fecha_fin->toDateString());
                        });
                })
                ->orderBy('id')
                ->get()
            : $vacio;

        return [
            'bonos' => $this->bonosDePeriodo($periodo),
            'prestamos' => $prestamos,
            'faltantes' => $descuentosComision->where('tipo', 'FALTANTE')->values(),
            'descuentos' => $descuentos,
            'otros' => $descuentosComision->whereNotIn('tipo', ['FALTANTE', 'PRESTAMO'])->values(),
            'mercancia' => $mercancia,
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, NominaEmpleadoAjuste>
     */
    private function bonosDePeriodo(NominaPeriodo $periodo)
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('nomina_empleado_ajustes')) {
            return collect();
        }

        return NominaEmpleadoAjuste::query()
            ->with(['empleado.cliente'])
            ->where('tipo', NominaEmpleadoAjuste::TIPO_BONIFICACION)
            ->where('destino', NominaEmpleadoAjuste::DESTINO_COMISION)
            ->where('estado', '!=', NominaEmpleadoAjuste::CANCELADO)
            ->where(function ($query) use ($periodo) {
                $query->where('nomina_periodo_id', $periodo->id)
                    ->orWhere(function ($pendiente) use ($periodo) {
                        $pendiente->where('estado', NominaEmpleadoAjuste::PENDIENTE)
                            ->whereDate('quincena_inicio', $periodo->fecha_inicio->toDateString())
                            ->whereDate('quincena_fin', $periodo->fecha_fin->toDateString());
                    });
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, NominaLiquidacionComision>  $liquidaciones
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<string, float>, 3: array<string, float>}
     */
    private function filasRelacionComisiones($liquidaciones, float $tasaBcv): array
    {
        $filasVentas = [];
        $filasSt = [];
        $totalesVentas = $this->totalesVaciosVentas();
        $totalesSt = $this->totalesVaciosSt();

        $ordenadas = $liquidaciones->sortBy(fn ($liq) => mb_strtoupper($liq->empleado?->nombre() ?? '', 'UTF-8'));
        foreach ($ordenadas as $liq) {
            $meta = $this->metaEmpleado($liq);
            $descuentos = round((float) $liq->descuentos + (float) $liq->prestamos, 2);
            $base = [
                'cedula' => $meta['cedula'],
                'nombre' => $meta['nombre'],
                'cargo' => $meta['cargo'],
                'sede' => $meta['sede'],
                'grupo_tipo' => $meta['grupo_tipo'],
                'grupo_clave' => $meta['grupo_clave'],
                'comision' => round((float) $liq->comision_total, 2),
                'abonos' => round((float) $liq->abonos, 2),
                'retencion' => round((float) $liq->retencion, 2),
                'descuentos' => $descuentos,
                'pagar_usd' => $liq->totalPagarNeto(),
                'pagar_bs' => round($liq->totalPagarNeto() * $tasaBcv, 2),
            ];
            $base['total_comisiones'] = round($base['comision'] + $base['abonos'], 2);

            if ($liq->esServicioTecnico()) {
                $comisionSt = $liq->comisionSt();
                $pagarSt = NominaLiquidacionComision::pisoPago($comisionSt - $descuentos);

                $fila = [
                    'cedula' => $meta['cedula'],
                    'nombre' => $meta['nombre'],
                    'cargo' => $meta['cargo'],
                    'sede' => $meta['sede'],
                    'grupo_tipo' => $meta['grupo_tipo'],
                    'grupo_clave' => $meta['grupo_clave'],
                    'facturas_st' => $liq->ventasSt(),
                    'egresos_058' => $liq->egresos058(),
                    'comision' => $comisionSt,
                    'retencion' => 0.0,
                    'descuentos' => $descuentos,
                    'pagar_usd' => $pagarSt,
                    'pagar_bs' => round($pagarSt * $tasaBcv, 2),
                ];
                $filasSt[] = $fila;
                foreach (['facturas_st', 'egresos_058', 'comision', 'retencion', 'descuentos', 'pagar_usd', 'pagar_bs'] as $k) {
                    $totalesSt[$k] = round($totalesSt[$k] + (float) $fila[$k], 2);
                }
            } else {
                $esSupervisor = in_array($liq->modo, array_merge(
                    NominaEmpleado::modosComisionAgregadosSede(),
                    NominaEmpleado::modosComisionAgregadosEquipo()
                ), true);
                $fila = $base + [
                    'ventas' => $liq->totalVentas(),
                    'base_telefonia' => round((float) $liq->base_telefonia, 2),
                    'base_otros' => round((float) $liq->base_otros, 2),
                    'es_supervisor' => $esSupervisor,
                ];
                $filasVentas[] = $fila;
                foreach (['ventas', 'base_telefonia', 'base_otros', 'comision', 'abonos', 'total_comisiones', 'retencion', 'descuentos', 'pagar_usd', 'pagar_bs'] as $k) {
                    $totalesVentas[$k] = round($totalesVentas[$k] + (float) $fila[$k], 2);
                }
            }
        }

        return [$filasVentas, $filasSt, $totalesVentas, $totalesSt];
    }

    /**
     * @return array{cedula: string, nombre: string, cargo: string, sede: string, grupo_tipo: string, grupo_clave: string}
     */
    private function metaEmpleado(NominaLiquidacionComision $liq): array
    {
        $empleado = $liq->empleado;
        $sede = $empleado?->sedeCatalogo;
        $sedeNombre = $sede?->nombre ?? $empleado?->sede ?? 'Sin sede';
        $sedeTipo = $sede?->tipo === 'AREA' ? 'AREA' : 'SEDE';

        return [
            'cedula' => $empleado?->cedula() ?? '',
            'nombre' => $empleado?->nombre() ?? 'Sin nombre',
            'cargo' => $empleado?->nombreCargo() ?? '—',
            'sede' => $sedeNombre,
            'grupo_tipo' => $sedeTipo,
            'grupo_clave' => $sedeTipo.'|'.mb_strtoupper((string) ($sede?->codigo ?? $sedeNombre), 'UTF-8'),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $filasVentas
     * @param  list<array<string, mixed>>  $filasSt
     */
    private function descargarZipPorSedeYArea(
        NominaPeriodo $periodo,
        array $filasVentas,
        array $filasSt,
        string $nombreBase,
        float $tasaBcv
    ) {
        ini_set('memory_limit', '512M');

        try {
            $archivos = [];
            $logoPath = $this->logoNominaPdf();
            $grupos = collect($filasVentas)
                ->merge($filasSt)
                ->pluck('grupo_clave')
                ->unique()
                ->values();

            foreach ($grupos as $grupoClave) {
                $ventasGrupo = array_values(array_filter($filasVentas, fn ($f) => ($f['grupo_clave'] ?? '') === $grupoClave));
                $stGrupo = array_values(array_filter($filasSt, fn ($f) => ($f['grupo_clave'] ?? '') === $grupoClave));
                if ($ventasGrupo === [] && $stGrupo === []) {
                    continue;
                }

                $referencia = $ventasGrupo[0] ?? $stGrupo[0];
                $tipo = ($referencia['grupo_tipo'] ?? 'SEDE') === 'AREA' ? 'Area' : 'Sede';
                $sedeNombre = (string) ($referencia['sede'] ?? 'sin_sede');
                $pdf = Pdf::loadView('nomina.comisiones.pdf-relacion', [
                    'periodo' => $periodo,
                    'filasVentas' => $ventasGrupo,
                    'filasSt' => $stGrupo,
                    'totalesVentas' => $this->totalesDeFilasVentas($ventasGrupo),
                    'totalesSt' => $this->totalesDeFilasSt($stGrupo),
                    'tasaBcv' => $tasaBcv,
                    'logoPath' => $logoPath,
                    'grupoTitulo' => ($tipo === 'Area' ? 'Area' : 'Sede').': '.$sedeNombre,
                ])->setPaper('a4', 'landscape');
                $archivos[$tipo.'_'.$this->slugArchivo($sedeNombre).'.pdf'] = $pdf->output();
                unset($pdf);
            }

            if ($archivos === []) {
                return back()->withErrors(['periodo' => 'No hay comisiones para armar el ZIP.']);
            }

            $binario = SimpleXlsxWriter::zipFiles($archivos);
            if ($binario === '') {
                return back()->withErrors(['periodo' => 'No se pudo armar el ZIP.']);
            }

            return response($binario, 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => 'attachment; filename="'.$nombreBase.'_por_sede_y_area.zip"',
            ]);
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['periodo' => 'No se pudo armar el ZIP.']);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @param  array<string, float>  $totales
     * @return list<list<string|int|float|null>>
     */
    private function hojaVentas(array $filas, array $totales): array
    {
        $cuerpo = array_map(fn ($f) => [
            $f['cedula'], $f['nombre'], $f['cargo'],
            $f['ventas'],
            $f['es_supervisor'] ? null : $f['base_telefonia'],
            $f['es_supervisor'] ? null : $f['base_otros'],
            $f['abonos'], $f['total_comisiones'], $f['retencion'], $f['descuentos'],
            $f['pagar_usd'], $f['pagar_bs'],
        ], $filas);

        return array_merge(
            [[
                'Cédula', 'Empleado', 'Cargo', 'Venta neta', 'Ventas telefonía', 'Ventas otros',
                'Bonos', 'Total comisiones', 'Retención', 'Desc. / préstamos', 'A pagar USD', 'A pagar BCV',
            ]],
            $cuerpo,
            [[
                'TOTALES', count($filas).' empleados', '',
                $totales['ventas'], $totales['base_telefonia'], $totales['base_otros'],
                $totales['abonos'], $totales['total_comisiones'], $totales['retencion'], $totales['descuentos'],
                $totales['pagar_usd'], $totales['pagar_bs'],
            ]]
        );
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @param  array<string, float>  $totales
     * @return list<list<string|int|float|null>>
     */
    private function hojaSt(array $filas, array $totales): array
    {
        $cuerpo = array_map(fn ($f) => [
            $f['cedula'], $f['nombre'],
            $f['facturas_st'], $f['egresos_058'],
            $f['comision'], $f['retencion'], $f['descuentos'],
            $f['pagar_usd'], $f['pagar_bs'],
        ], $filas);

        return array_merge(
            [[
                'Cédula', 'Empleado', 'Facturas ST', 'Egresos',
                'Comisión', 'Retención', 'Desc. / préstamos', 'A pagar USD', 'A pagar BCV',
            ]],
            $cuerpo,
            [[
                'TOTALES', count($filas).' empleados',
                $totales['facturas_st'], $totales['egresos_058'],
                $totales['comision'], $totales['retencion'], $totales['descuentos'],
                $totales['pagar_usd'], $totales['pagar_bs'],
            ]]
        );
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, float>
     */
    private function totalesDeFilasVentas(array $filas): array
    {
        $totales = $this->totalesVaciosVentas();
        foreach ($filas as $fila) {
            foreach ($totales as $k => $v) {
                $totales[$k] = round($v + (float) ($fila[$k] ?? 0), 2);
            }
        }

        return $totales;
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, float>
     */
    private function totalesDeFilasSt(array $filas): array
    {
        $totales = $this->totalesVaciosSt();
        foreach ($filas as $fila) {
            foreach ($totales as $k => $v) {
                $totales[$k] = round($v + (float) ($fila[$k] ?? 0), 2);
            }
        }

        return $totales;
    }

    /** @return array<string, float> */
    private function totalesVaciosVentas(): array
    {
        return [
            'ventas' => 0.0, 'base_telefonia' => 0.0, 'base_otros' => 0.0,
            'comision' => 0.0, 'abonos' => 0.0, 'total_comisiones' => 0.0,
            'retencion' => 0.0, 'descuentos' => 0.0,
            'pagar_usd' => 0.0, 'pagar_bs' => 0.0,
        ];
    }

    /** @return array<string, float> */
    private function totalesVaciosSt(): array
    {
        return [
            'facturas_st' => 0.0, 'egresos_058' => 0.0,
            'comision' => 0.0, 'retencion' => 0.0, 'descuentos' => 0.0,
            'pagar_usd' => 0.0, 'pagar_bs' => 0.0,
        ];
    }

    private function logoNominaPdf(): ?string
    {
        $path = public_path('logo.png');
        if (! is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($raw);
    }

    private function slugArchivo(string $texto): string
    {
        $texto = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto) ?: $texto;
        $texto = (string) preg_replace('/[^A-Za-z0-9]+/', '_', $texto);

        return trim($texto, '_') ?: 'sin_nombre';
    }
}
