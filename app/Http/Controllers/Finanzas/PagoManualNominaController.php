<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\Nomina\NominaPagoManual;
use App\Services\Nomina\PagoManualNominaService;
use App\Support\SimpleXlsxWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PagoManualNominaController extends Controller
{
    public function __construct(
        private PagoManualNominaService $pagos,
    ) {
    }

    public function index(Request $request): View
    {
        $filtros = $this->filtros($request);
        $items = $this->consulta($filtros)
            ->with(['empleado.cliente', 'periodo', 'enviadoPor', 'pagadoPor'])
            ->orderByDesc('id')
            ->paginate(40)
            ->withQueryString();

        return view('finanzas.pagos_manual_nomina.index', $filtros + [
            'items' => $items,
            'totalPendienteUsd' => round((float) NominaPagoManual::query()
                ->where('estado', NominaPagoManual::PENDIENTE)
                ->sum('monto_usd'), 2),
        ]);
    }

    public function excel(Request $request): Response
    {
        $filtros = $this->filtros($request);
        $filas = [[
            'Persona', 'Cédula', 'Tipo', 'Quincena', 'Fecha de pago', 'USD', 'Bs', 'Estado', 'Pagado por',
        ]];

        $this->consulta($filtros)
            ->with(['empleado.cliente', 'periodo', 'pagadoPor'])
            ->orderBy('id')
            ->each(function (NominaPagoManual $pago) use (&$filas) {
                $filas[] = [
                    $pago->empleado?->nombre() ?? '',
                    $pago->empleado?->cedula() ?: '',
                    $pago->etiquetaTipo(),
                    $pago->periodo?->etiqueta ?? '',
                    $pago->pagado_at?->format('d/m/Y') ?? '',
                    round((float) $pago->monto_usd, 2),
                    $pago->montoBs(),
                    $pago->estado,
                    $pago->pagadoPor?->name ?? '',
                ];
            });

        $nombre = 'Pagos_manuales_'.date('Y_m_d').'.xlsx';

        return response(SimpleXlsxWriter::toString(['Pagos manuales' => $filas]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
        ]);
    }

    public function pagar(NominaPagoManual $pago): RedirectResponse
    {
        if (! $pago->isPendiente()) {
            return redirect()
                ->route('finanzas.pagos_manual_nomina.index')
                ->withErrors(['pago' => 'Ese pago ya no está pendiente.']);
        }

        return redirect()->to($this->pagos->urlPagar($pago));
    }

    public function deshacer(Request $request, NominaPagoManual $pago): RedirectResponse
    {
        try {
            $this->pagos->deshacerPagado($pago);
        } catch (ValidationException $e) {
            return redirect()
                ->route('finanzas.pagos_manual_nomina.index', $request->query())
                ->withErrors($e->errors());
        }

        return redirect()
            ->route('finanzas.pagos_manual_nomina.index', $request->query())
            ->with('status', 'El pago volvió a pendiente. Si el dinero ya salió, el egreso de caja sigue registrado.');
    }

    /**
     * @return array{estado:string, tipo:?string, periodoId:mixed, desde:?string, hasta:?string}
     */
    private function filtros(Request $request): array
    {
        $estado = (string) $request->query('estado', NominaPagoManual::PENDIENTE);
        if (! in_array($estado, [NominaPagoManual::PENDIENTE, NominaPagoManual::PAGADO, ''], true)) {
            $estado = NominaPagoManual::PENDIENTE;
        }

        $tipo = $request->query('tipo');
        if (! in_array($tipo, [NominaPagoManual::TIPO_NOMINA, NominaPagoManual::TIPO_COMISION], true)) {
            $tipo = null;
        }

        return [
            'estado' => $estado,
            'tipo' => $tipo,
            'periodoId' => $request->query('periodo_id'),
            'desde' => $this->fechaFiltro($request->query('desde')),
            'hasta' => $this->fechaFiltro($request->query('hasta')),
        ];
    }

    /**
     * @param  array{estado:string, tipo:?string, periodoId:mixed, desde:?string, hasta:?string}  $filtros
     */
    private function consulta(array $filtros): Builder
    {
        $query = NominaPagoManual::query();

        if ($filtros['estado'] !== '') {
            $query->where('estado', $filtros['estado']);
        }
        if ($filtros['tipo']) {
            $query->where('tipo', $filtros['tipo']);
        }
        if ($filtros['periodoId']) {
            $query->where('periodo_id', (int) $filtros['periodoId']);
        }
        if ($filtros['desde'] || $filtros['hasta']) {
            $query->whereHas('periodo', function ($periodo) use ($filtros) {
                if ($filtros['desde']) {
                    $periodo->whereDate('fecha_fin', '>=', $filtros['desde']);
                }
                if ($filtros['hasta']) {
                    $periodo->whereDate('fecha_inicio', '<=', $filtros['hasta']);
                }
            });
        }

        return $query;
    }

    private function fechaFiltro(mixed $valor): ?string
    {
        $valor = trim((string) $valor);
        if ($valor === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
            return null;
        }

        return $valor;
    }
}
