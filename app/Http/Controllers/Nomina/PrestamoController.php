<?php

namespace App\Http\Controllers\Nomina;

use App\Http\Controllers\Controller;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaPrestamo;
use App\Models\Nomina\NominaPrestamoAbono;
use App\Models\Nomina\NominaPrestamoPlan;
use App\Services\BcvRateService;
use App\Services\Nomina\LoanDiscountPlanService;
use App\Services\Nomina\LoanPaymentService;
use App\Services\Nomina\LoanService;
use App\Services\Nomina\PayrollPeriodService;
use App\Services\Nomina\QuincenaMovimientosExcelService;
use App\Services\Nomina\SalaryAdvanceService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class PrestamoController extends Controller
{
    public function __construct(
        private LoanService $loans,
        private LoanPaymentService $payments,
        private LoanDiscountPlanService $planes,
        private SalaryAdvanceService $quincenas,
        private BcvRateService $bcv,
        private QuincenaMovimientosExcelService $excelQuincena,
        private PayrollPeriodService $periods,
    ) {
    }

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $fecha = $request->filled('fecha')
            ? Carbon::parse($request->query('fecha'))->toDateString()
            : now()->toDateString();
        $quincena = $this->quincenas->quincenaDe(now());
        $deudores = $this->loans->deudores($q !== '' ? $q : null);
        $planes = $this->planes->planesDeQuincena($quincena);
        $planesPorEmpleado = $planes
            ->where('estado', NominaPrestamoPlan::PENDIENTE)
            ->groupBy('empleado_id');
        $planesPorEmpleado = $this->sumarPlanesComisionPendientes($planesPorEmpleado);

        $resultadosAlta = collect();
        if ($q !== '') {
            $resultadosAlta = NominaEmpleado::query()
                ->activos()
                ->buscar($q)
                ->with(['cliente', 'sedeCatalogo', 'cargoCatalogo'])
                ->join('clientes', 'clientes.id', '=', 'nomina_empleados.cliente_id')
                ->select('nomina_empleados.*')
                ->orderBy('clientes.nombre')
                ->limit(20)
                ->get();
        }

        $empleadoIds = $deudores->pluck('empleado.id')->filter()->all();
        $historialPorEmpleado = NominaPrestamo::query()
            ->with('abonos')
            ->whereIn('empleado_id', $empleadoIds)
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get()
            ->groupBy('empleado_id');

        $delDia = $this->loans->delDia($fecha);
        $txtPorEmpresa = $delDia
            ->groupBy(fn ($prestamo) => (string) ($prestamo->empleado?->empresa_id ?: '0'))
            ->map(function ($grupo) {
                $empleado = $grupo->first()->empleado;

                return (object) [
                    'empresa' => $empleado?->empresa,
                    'empleados' => $grupo->pluck('empleado_id')->unique()->count(),
                    'usd' => round((float) $grupo->sum('monto_original'), 2),
                ];
            })
            ->sortBy(fn ($fila) => $fila->empresa?->nombre ?? 'zzzz')
            ->values();

        return view('nomina.prestamos.index', [
            'q' => $q,
            'fecha' => $fecha,
            'quincena' => $quincena,
            'deudores' => $deudores,
            'planesPorEmpleado' => $planesPorEmpleado,
            'kpis' => $this->planes->kpis($quincena, $deudores),
            'tasaBcv' => $this->bcv->getRateForToday(),
            'resultadosAlta' => $resultadosAlta,
            'delDia' => $delDia,
            'txtPorEmpresa' => $txtPorEmpresa,
            'historialPorEmpleado' => $historialPorEmpleado,
        ]);
    }

    public function exportarExcel(Request $request): Response
    {
        $quincena = $this->excelQuincena->resolverDesdeRequest(
            $request->query('inicio'),
            $request->query('fecha')
        );

        return $this->excelQuincena->descargar('prestamos', $quincena);
    }

    public function storeEscritorio(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'empleado_id' => ['required', 'integer', 'exists:nomina_empleados,id'],
            'fecha' => ['required', 'date'],
            'monto_original' => ['required', 'numeric', 'min:0.01'],
            'motivo' => ['nullable', 'string'],
            'q' => ['nullable', 'string'],
        ]);

        $empleado = NominaEmpleado::query()->findOrFail($data['empleado_id']);
        $prestamo = $this->loans->create($empleado, [
            'fecha' => $data['fecha'],
            'fecha_inicio' => $data['fecha'],
            'monto_original' => $data['monto_original'],
            'motivo' => $data['motivo'] ?? null,
        ], auth()->id());

        return redirect()
            ->route('nomina.prestamos.index', [
                'q' => $data['q'] ?? '',
                'fecha' => $data['fecha'],
            ])
            ->with('status', 'Préstamo #'.$prestamo->id.' registrado a '.$empleado->nombre().'. Descarga el TXT de su empresa.');
    }

    public function store(Request $request, NominaEmpleado $empleado): RedirectResponse
    {
        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'monto_original' => ['required', 'numeric', 'min:0.01'],
            'motivo' => ['nullable', 'string'],
        ]);

        $data['fecha_inicio'] = $data['fecha'];
        $this->loans->create($empleado, $data, auth()->id());

        return redirect()
            ->route('nomina.empleados.show', ['empleado' => $empleado, 'tab' => 'prestamos'])
            ->with('status', 'Préstamo registrado. Los pagos se aplican al saldo total.');
    }

    public function cobrar(Request $request, NominaEmpleado $empleado): RedirectResponse
    {
        $data = $request->validate([
            'modo' => ['required', 'in:PAGO,NOMINA,COMISION'],
            'fecha' => ['required', 'date'],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'tipo' => ['nullable', 'in:EFECTIVO,TRANSFERENCIA,EXTRAORDINARIO,AJUSTE,DESCUENTO_NOMINA'],
            'prestamo_id' => ['nullable', 'integer'],
            'observacion' => ['nullable', 'string'],
            'q' => ['nullable', 'string'],
        ]);

        $prestamoId = ! empty($data['prestamo_id']) ? (int) $data['prestamo_id'] : null;
        $quincena = $this->quincenaParaCobro($data['modo'], $data['fecha']);

        if ($data['modo'] === 'PAGO') {
            $tipo = $data['tipo'] ?? NominaPrestamoAbono::TIPO_EFECTIVO;
            $this->loans->pagarEmpleado(
                $empleado,
                (float) $data['monto'],
                $tipo,
                $data['fecha'],
                $data['observacion'] ?? null,
                auth()->id(),
                $prestamoId
            );
            $mensaje = 'Pago registrado a '.$empleado->nombre().'.';
        } else {
            $destino = $data['modo'] === 'COMISION'
                ? NominaPrestamoPlan::DESTINO_COMISION
                : NominaPrestamoPlan::DESTINO_NOMINA;
            $n = $this->planes->programarLibreEmpleado(
                $empleado,
                (float) $data['monto'],
                $destino,
                $quincena,
                auth()->id(),
                $prestamoId
            );
            $aplicado = 0.0;
            if ($n > 0 && $destino === NominaPrestamoPlan::DESTINO_COMISION) {
                $aplicado = $this->periods->aplicarPrestamosComisionSiCalculado($empleado, $quincena, auth()->id());
            }
            $mensaje = $n > 0
                ? "Quedó programado el descuento por {$destino} para {$empleado->nombre()} en {$quincena['etiqueta']}."
                : "No se pudo programar el descuento en {$quincena['etiqueta']}: ya hay uno aplicado en esa quincena o no quedó saldo libre.";
            if ($aplicado > 0) {
                $mensaje = 'Se descontaron $'.number_format($aplicado, 2).' de la comisión de '.$empleado->nombre().' en '.$quincena['etiqueta'].'.';
            }
        }

        return redirect()
            ->route('nomina.prestamos.index', ['q' => $data['q'] ?? ''])
            ->with('status', $mensaje);
    }

    public function abonar(Request $request, NominaPrestamo $prestamo): RedirectResponse
    {
        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'tipo' => ['required', 'in:DESCUENTO_NOMINA,EFECTIVO,TRANSFERENCIA,EXTRAORDINARIO,AJUSTE'],
            'observacion' => ['nullable', 'string'],
        ]);

        $this->payments->registrarAbono($prestamo, $data, auth()->id());

        return redirect()
            ->route('nomina.empleados.show', ['empleado' => $prestamo->empleado_id, 'tab' => 'prestamos'])
            ->with('status', 'Pago a préstamo registrado.');
    }

    public function cancelar(Request $request, NominaPrestamo $prestamo): RedirectResponse
    {
        $data = $request->validate([
            'observacion' => ['nullable', 'string'],
        ]);

        $this->loans->cancelar($prestamo, $data['observacion'] ?? null);

        return redirect()
            ->route('nomina.empleados.show', ['empleado' => $prestamo->empleado_id, 'tab' => 'prestamos'])
            ->with('status', 'Préstamo cancelado. El historial se conserva.');
    }

    public function exportarTxt(Request $request): StreamedResponse|RedirectResponse
    {
        $fecha = $request->filled('fecha')
            ? Carbon::parse($request->query('fecha'))
            : now();
        $tasa = $this->bcv->getRateForToday();

        try {
            if ($request->filled('prestamo')) {
                $prestamo = NominaPrestamo::query()->with(['empleado.cliente', 'empleado.empresa'])->findOrFail((int) $request->query('prestamo'));
                $contenido = $this->loans->generarTxtPrestamo($prestamo, $tasa);
                $nombre = $this->loans->nombreArchivoPrestamo($prestamo);

                return response()->streamDownload(function () use ($contenido) {
                    echo $contenido;
                }, $nombre, [
                    'Content-Type' => 'text/plain; charset=UTF-8',
                ]);
            }

            $archivos = $this->loans->archivosTxtDelDia($fecha, $tasa);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()
                ->route('nomina.prestamos.index', ['fecha' => $fecha->toDateString()])
                ->withErrors($e->errors());
        }

        $empresaId = $request->query('empresa');
        if ($empresaId !== null && $empresaId !== '') {
            $archivo = $archivos->first(fn ($a) => (int) ($a->empresa?->id ?? 0) === (int) $empresaId);
            if (! $archivo) {
                return redirect()
                    ->route('nomina.prestamos.index', ['fecha' => $fecha->toDateString()])
                    ->withErrors(['empresa' => 'Esa empresa no tiene préstamos en esta fecha.']);
            }

            return response()->streamDownload(function () use ($archivo) {
                echo $archivo->contenido;
            }, $archivo->archivo, [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        if ($archivos->count() === 1) {
            $archivo = $archivos->first();

            return response()->streamDownload(function () use ($archivo) {
                echo $archivo->contenido;
            }, $archivo->archivo, [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'prestamos_zip_');
        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);

            return redirect()
                ->route('nomina.prestamos.index', ['fecha' => $fecha->toDateString()])
                ->withErrors(['fecha' => 'No se pudo armar el ZIP de préstamos.']);
        }
        foreach ($archivos as $archivo) {
            $zip->addFromString($archivo->archivo, $archivo->contenido);
        }
        $zip->close();
        $binario = file_get_contents($tmp);
        @unlink($tmp);

        return response()->streamDownload(function () use ($binario) {
            echo $binario;
        }, $this->loans->nombreZipDelDia($fecha), [
            'Content-Type' => 'application/zip',
        ]);
    }

    /** @deprecated Mantener por compatibilidad; el escritorio ya no usa cuotas. */
    public function programar(Request $request): RedirectResponse
    {
        return redirect()->route('nomina.prestamos.index')
            ->with('status', 'Los préstamos son en modo libre. Usa el modal del deudor para programar el descuento.');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, NominaPrestamoPlan>>  $planesPorEmpleado
     * @return \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, NominaPrestamoPlan>>
     */
    private function sumarPlanesComisionPendientes($planesPorEmpleado)
    {
        $periodosQuery = NominaPeriodo::query()
            ->where('estado', '!=', NominaPeriodo::CERRADO);
        if (Schema::hasColumn('nomina_periodos', 'comisiones_pagado_at')) {
            $periodosQuery->whereNull('comisiones_pagado_at');
        }
        $periodos = $periodosQuery->get(['fecha_inicio', 'fecha_fin']);
        if ($periodos->isEmpty()) {
            return $planesPorEmpleado;
        }

        $extra = NominaPrestamoPlan::query()
            ->where('destino', NominaPrestamoPlan::DESTINO_COMISION)
            ->where('estado', NominaPrestamoPlan::PENDIENTE)
            ->where(function ($query) use ($periodos) {
                foreach ($periodos as $periodo) {
                    $query->orWhere(function ($inner) use ($periodo) {
                        $inner->whereDate('quincena_inicio', $periodo->fecha_inicio->toDateString())
                            ->whereDate('quincena_fin', $periodo->fecha_fin->toDateString());
                    });
                }
            })
            ->get()
            ->groupBy('empleado_id');

        foreach ($extra as $empleadoId => $planes) {
            $actuales = $planesPorEmpleado->get($empleadoId, collect());
            $planesPorEmpleado[$empleadoId] = $actuales->concat($planes)->unique('id')->values();
        }

        return $planesPorEmpleado;
    }

    /**
     * Descuento a comisión: prioriza el período de nómina abierto/calculado de esa fecha
     * (o el último calculado si la fecha ya cayó en la quincena siguiente).
     * Nómina/pago: usa la quincena calendario de la fecha del formulario.
     *
     * @return array{inicio:Carbon,fin:Carbon,etiqueta:string}
     */
    private function quincenaParaCobro(string $modo, string $fecha): array
    {
        if ($modo !== 'COMISION') {
            return $this->quincenas->quincenaDe($fecha);
        }

        // Solo usa el período de nómina si cubre esa fecha. Si aún no existe
        // (p. ej. ya estamos en la quincena siguiente), usa el calendario:
        // si no, caía a la última CALCULADA y chocaba con planes ya APLICADOS.
        $periodo = NominaPeriodo::query()
            ->whereDate('fecha_inicio', '<=', $fecha)
            ->whereDate('fecha_fin', '>=', $fecha)
            ->where('estado', '!=', NominaPeriodo::CERRADO)
            ->orderByDesc('fecha_inicio')
            ->first();

        if ($periodo) {
            return [
                'inicio' => $periodo->fecha_inicio->copy()->startOfDay(),
                'fin' => $periodo->fecha_fin->copy()->startOfDay(),
                'etiqueta' => (string) $periodo->etiqueta,
            ];
        }

        return $this->quincenas->quincenaDe($fecha);
    }
}
