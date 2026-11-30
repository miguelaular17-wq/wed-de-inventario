<?php

namespace App\Http\Controllers\Nomina;

use App\Http\Controllers\Controller;
use App\Models\Nomina\NominaEmpresa;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaPeriodoAjuste;
use App\Models\Nomina\NominaPeriodoAjusteLinea;
use App\Services\BcvRateService;
use App\Services\Nomina\PayrollPeriodAdjustmentService;
use App\Support\SimpleXlsxWriter;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PeriodoAjusteController extends Controller
{
    public function __construct(
        private PayrollPeriodAdjustmentService $ajustes,
        private BcvRateService $bcv,
    ) {
    }

    public function index(NominaPeriodo $periodo): View|RedirectResponse
    {
        if ($redirect = $this->exigirCalculado($periodo)) {
            return $redirect;
        }

        return view('nomina.periodos.ajustes.index', [
            'periodo' => $periodo,
            'ajustes' => NominaPeriodoAjuste::query()
                ->where('periodo_id', $periodo->id)
                ->with(['lineas', 'creador'])
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    public function create(NominaPeriodo $periodo): View|RedirectResponse
    {
        if ($redirect = $this->exigirCalculado($periodo)) {
            return $redirect;
        }

        $periodoPagado = in_array($periodo->estado, [NominaPeriodo::PAGADO, NominaPeriodo::CERRADO], true);

        return $this->formulario($periodo, [
            'motivo' => '',
            'fecha_pago' => now()->toDateString(),
            'tasa_bcv' => $this->bcv->getRateForToday(),
            'filas' => [],
            'default_pagado' => $periodoPagado ? 'si' : 'no',
        ]);
    }

    public function store(Request $request, NominaPeriodo $periodo): View|RedirectResponse
    {
        if ($redirect = $this->exigirCalculado($periodo)) {
            return $redirect;
        }

        $data = $request->validate([
            'motivo' => ['required', 'string', 'min:3', 'max:255'],
            'fecha_pago' => ['required', 'date'],
            'tasa_bcv' => ['required', 'numeric', 'gt:0'],
            'empleados' => ['nullable', 'array'],
            'empleados.*' => ['integer'],
            'tipo' => ['nullable', 'array'],
            'tipo.*' => ['in:'.implode(',', NominaPeriodoAjusteLinea::TIPOS)],
            'monto' => ['nullable', 'array'],
            'monto.*' => ['nullable', 'numeric', 'min:0'],
            'salario_nuevo' => ['nullable', 'array'],
            'salario_nuevo.*' => ['nullable', 'numeric', 'min:0'],
            'inasistencias_devolver' => ['nullable', 'array'],
            'inasistencias_devolver.*' => ['nullable', 'numeric', 'min:0'],
            'detalle' => ['nullable', 'array'],
            'detalle.*' => ['nullable', 'string', 'max:255'],
            'pagado' => ['nullable', 'array'],
            'accion' => ['nullable', 'in:previsualizar,guardar'],
        ], [
            'motivo.required' => 'Escribe el motivo del ajuste.',
            'tasa_bcv.gt' => 'La tasa BCV debe ser mayor a cero.',
        ]);

        $salariosQuincena = $this->ajustes->registros($periodo)
            ->mapWithKeys(fn ($r) => [(int) $r->empleado_id => round((float) $r->salario_base, 2)]);
        $inasistencias = $this->ajustes->resumenInasistencias($periodo);

        $filas = [];
        foreach ($data['empleados'] ?? [] as $empleadoId) {
            $id = (int) $empleadoId;
            $tipo = NominaPeriodoAjusteLinea::normalizarTipo($data['tipo'][$id] ?? null);
            $monto = (float) ($data['monto'][$id] ?? 0);
            $salarioNuevo = $request->filled('salario_nuevo.'.$id)
                ? round((float) $request->input('salario_nuevo.'.$id), 2)
                : null;
            $salarioViejo = $salariosQuincena->get($id);
            $diasDevolver = $request->filled('inasistencias_devolver.'.$id)
                ? round((float) $request->input('inasistencias_devolver.'.$id), 2)
                : null;
            $detalle = trim((string) ($data['detalle'][$id] ?? ''));
            $resumenIna = $inasistencias->get($id);

            if ($tipo === NominaPeriodoAjusteLinea::TIPO_SALARIO && $salarioNuevo !== null && $salarioViejo !== null) {
                $monto = abs(round($salarioNuevo - (float) $salarioViejo, 2));
                $detalleSalario = 'Salario quincena $'.number_format((float) $salarioViejo, 2, '.', '')
                    .' → $'.number_format($salarioNuevo, 2, '.', '');
                $detalle = $detalle !== '' ? $detalleSalario.' · '.$detalle : $detalleSalario;
            }

            if ($tipo === NominaPeriodoAjusteLinea::TIPO_INASISTENCIA && $diasDevolver !== null && $resumenIna) {
                $cargadas = (float) $resumenIna['cantidad'];
                $dias = min(max(0.0, $diasDevolver), $cargadas);
                $monto = round($dias * (float) $resumenIna['valor_dia'], 2);
                $diasDevolver = $dias;
                $detalleIna = 'Inasistencias '.$this->fmtDias($cargadas).' cargadas → se devuelven '.$this->fmtDias($dias)
                    .' ($'.number_format($monto, 2, '.', '').')';
                $detalle = $detalle !== '' ? $detalleIna.' · '.$detalle : $detalleIna;
            }

            $filas[$id] = [
                'tipo' => $tipo,
                'monto' => $monto,
                'no_pagado' => $request->input('pagado.'.$id) === 'no',
                'detalle' => $detalle,
                'salario_nuevo' => $salarioNuevo,
                'salario_viejo' => $salarioViejo !== null ? (float) $salarioViejo : null,
                'inasistencias_devolver' => $diasDevolver,
            ];
        }

        $valores = [
            'motivo' => $data['motivo'],
            'fecha_pago' => $data['fecha_pago'],
            'tasa_bcv' => (float) $data['tasa_bcv'],
            'filas' => $filas,
            'default_pagado' => in_array($periodo->estado, [NominaPeriodo::PAGADO, NominaPeriodo::CERRADO], true) ? 'si' : 'no',
        ];

        if (($data['accion'] ?? 'guardar') === 'previsualizar') {
            return $this->formulario($periodo, $valores, $this->ajustes->previsualizar($periodo, $filas));
        }

        $ajuste = $this->ajustes->crear(
            $periodo,
            $data['motivo'],
            $data['fecha_pago'],
            (float) $data['tasa_bcv'],
            $filas,
            auth()->id()
        );

        return redirect()
            ->route('nomina.periodos.ajustes.show', [$periodo, $ajuste])
            ->with('status', 'Ajuste guardado. Si hubo ajuste de salario, también se actualizó la ficha del trabajador. Los créditos «No se le pagó» salen en el TXT por empresa.');
    }

    public function show(NominaPeriodo $periodo, NominaPeriodoAjuste $ajuste): View
    {
        abort_unless((int) $ajuste->periodo_id === (int) $periodo->id, 404);
        $ajuste->load(['lineas.empleado.cliente', 'lineas.empleado.empresa', 'lineas.empleado.sedeCatalogo', 'creador']);

        return view('nomina.periodos.ajustes.show', [
            'periodo' => $periodo,
            'ajuste' => $ajuste,
            'lineas' => $ajuste->lineas->sortBy(fn ($l) => mb_strtolower($l->empleado?->nombre() ?? ''))->values(),
            'bancoPorEmpresa' => $this->ajustes->resumenPorEmpresa($ajuste),
        ]);
    }

    public function destroy(NominaPeriodo $periodo, NominaPeriodoAjuste $ajuste): RedirectResponse
    {
        abort_unless((int) $ajuste->periodo_id === (int) $periodo->id, 404);
        if ($periodo->estado === NominaPeriodo::CERRADO) {
            return back()->withErrors(['estado' => 'La quincena está cerrada; no se puede eliminar el ajuste.']);
        }

        $this->ajustes->eliminar($ajuste, auth()->id());

        return redirect()
            ->route('nomina.periodos.ajustes.index', $periodo)
            ->with('status', 'Ajuste eliminado. Los movimientos asociados quedaron anulados.');
    }

    public function banco(NominaPeriodo $periodo, NominaPeriodoAjuste $ajuste, NominaEmpresa $empresa): StreamedResponse
    {
        abort_unless((int) $ajuste->periodo_id === (int) $periodo->id, 404);
        $ajuste->load('lineas.empleado.cliente');
        $contenido = $this->ajustes->generarTxt($ajuste, $empresa);

        return response()->streamDownload(function () use ($contenido) {
            echo $contenido;
        }, $this->ajustes->nombreArchivo($ajuste, $empresa), [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    public function reporte(Request $request, NominaPeriodo $periodo, NominaPeriodoAjuste $ajuste): Response
    {
        abort_unless((int) $ajuste->periodo_id === (int) $periodo->id, 404);
        $ajuste->load(['lineas.empleado.cliente', 'lineas.empleado.empresa', 'lineas.empleado.sedeCatalogo', 'creador']);
        $tasa = (float) $ajuste->tasa_bcv;
        $filas = $ajuste->lineas
            ->sortBy(fn ($l) => mb_strtolower($l->empleado?->nombre() ?? ''))
            ->map(fn ($l) => [
                'cedula' => $l->empleado?->cedula() ?? '',
                'nombre' => $l->empleado?->nombre() ?? '—',
                'empresa' => $l->empleado?->empresa?->codigo ?? 'Sin empresa',
                'tipo' => $l->etiquetaTipo(),
                'situacion' => $l->no_pagado ? 'No se le pagó' : 'Ya se le pagó',
                'monto' => (float) $l->monto,
                'a_pagar' => (float) $l->a_pagar,
                'a_pagar_bs' => round((float) $l->a_pagar * $tasa, 2),
                'detalle' => $l->detalle ?? '',
            ])
            ->values()
            ->all();

        $nombreBase = 'ajuste_nomina_'.$periodo->id.'_'.$ajuste->id.'_'.$ajuste->fecha_pago->format('Ymd');
        if ($request->query('formato') === 'xlsx') {
            $hoja = [['Cédula', 'Empleado', 'Empresa', 'Tipo', 'Situación', 'Monto USD', 'A pagar USD', 'A pagar Bs', 'Detalle']];
            foreach ($filas as $f) {
                $hoja[] = [$f['cedula'], $f['nombre'], $f['empresa'], $f['tipo'], $f['situacion'], $f['monto'], $f['a_pagar'], $f['a_pagar_bs'], $f['detalle']];
            }

            return response(SimpleXlsxWriter::toString(['Ajuste nómina' => $hoja]), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$nombreBase.'.xlsx"',
            ]);
        }

        $logo = is_file(public_path('logo.png'))
            ? 'data:image/png;base64,'.base64_encode((string) file_get_contents(public_path('logo.png')))
            : null;

        return Pdf::loadView('nomina.periodos.ajustes.pdf', [
            'periodo' => $periodo,
            'ajuste' => $ajuste,
            'filas' => $filas,
            'tasa' => $tasa,
            'logoPath' => $logo,
        ])->setPaper('a4', 'landscape')->download($nombreBase.'.pdf');
    }

    /**
     * @param  array{motivo:string,fecha_pago:string,tasa_bcv:float,filas:array,default_pagado:string}  $valores
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>|null  $vistaPrevia
     */
    private function formulario(NominaPeriodo $periodo, array $valores, $vistaPrevia = null): View
    {
        return view('nomina.periodos.ajustes.create', [
            'periodo' => $periodo,
            'valores' => $valores,
            'registros' => $this->ajustes->registros($periodo),
            'inasistencias' => $this->ajustes->resumenInasistencias($periodo),
            'vistaPrevia' => $vistaPrevia,
            'periodoPagado' => in_array($periodo->estado, [NominaPeriodo::PAGADO, NominaPeriodo::CERRADO], true),
        ]);
    }

    private function fmtDias(float $dias): string
    {
        $txt = rtrim(rtrim(number_format($dias, 2, '.', ''), '0'), '.');

        return $txt.' día'.($dias == 1.0 ? '' : 's');
    }

    private function exigirCalculado(NominaPeriodo $periodo): ?RedirectResponse
    {
        if ($periodo->estado === NominaPeriodo::ABIERTO) {
            return redirect()
                ->route('nomina.periodos.show', $periodo)
                ->withErrors(['estado' => 'Primero calcula la quincena para poder hacer ajustes de salario, inasistencias, bonos o deducciones.']);
        }

        return null;
    }
}
