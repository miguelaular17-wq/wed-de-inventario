<?php

namespace App\Http\Controllers;

use App\Services\Finanzas\EstadoResultadosService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EstadoResultadosController extends Controller
{
    public function __construct(
        private EstadoResultadosService $er,
    ) {}

    public function index(Request $request)
    {
        $desde = Carbon::parse($request->input('desde', now()->startOfMonth()->toDateString()))->startOfDay();
        $hasta = Carbon::parse($request->input('hasta', now()->toDateString()))->startOfDay();
        if ($hasta->lt($desde)) {
            [$desde, $hasta] = [$hasta, $desde];
        }

        $sede = trim((string) $request->input('sede', ''));
        $sede = $sede !== '' ? $sede : null;

        $reporte = $this->er->armar($desde, $hasta, $sede);
        $sedesFiltro = $this->er->columnas(null);

        return view('finanzas.estado_resultados', [
            'reporte' => $reporte,
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'sede' => $sede,
            'sedesFiltro' => $sedesFiltro,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $desde = Carbon::parse($request->input('desde', now()->startOfMonth()->toDateString()))->startOfDay();
        $hasta = Carbon::parse($request->input('hasta', now()->toDateString()))->startOfDay();
        if ($hasta->lt($desde)) {
            [$desde, $hasta] = [$hasta, $desde];
        }
        $sede = trim((string) $request->input('sede', ''));
        $sede = $sede !== '' ? $sede : null;

        $reporte = $this->er->armar($desde, $hasta, $sede);
        $filename = 'estado_resultados_'.$desde->format('Ymd').'_'.$hasta->format('Ymd').'.csv';

        return response()->streamDownload(function () use ($reporte) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $cols = $reporte['columnas'];
            fputcsv($out, array_merge(['Concepto'], $cols, ['TOTAL', '% TOTAL']));

            $writeLinea = function (array $linea) use ($out, $cols) {
                $row = [$linea['concepto']];
                foreach ($cols as $c) {
                    $row[] = number_format((float) ($linea['montos'][$c] ?? 0), 2, '.', '');
                }
                $row[] = number_format((float) ($linea['montos']['_TOTAL'] ?? 0), 2, '.', '');
                $pct = $linea['pcts']['_TOTAL'] ?? null;
                $row[] = $pct === null ? '' : number_format((float) $pct, 2, '.', '').'%';
                fputcsv($out, $row);
            };

            fputcsv($out, ['INGRESOS OPERACIONALES']);
            foreach ($reporte['ingresos'] as $l) {
                $writeLinea($l);
            }
            fputcsv($out, []);
            fputcsv($out, ['GASTOS DE PERSONAL (NÓMINA)']);
            foreach ($reporte['personal'] as $l) {
                $writeLinea($l);
            }
            foreach ($reporte['secciones'] as $sec) {
                fputcsv($out, []);
                fputcsv($out, [$sec['titulo']]);
                foreach ($sec['lineas'] as $l) {
                    $writeLinea($l);
                }
            }
            if (! empty($reporte['otros_flujo'])) {
                fputcsv($out, []);
                fputcsv($out, ['OTROS']);
                foreach ($reporte['otros_flujo'] as $l) {
                    $writeLinea($l);
                }
            }
            fputcsv($out, []);
            fputcsv($out, ['RESUMEN']);
            foreach (['venta_neta', 'gastos', 'resultado'] as $k) {
                $writeLinea($reporte['totales'][$k]);
            }
            fputcsv($out, []);
            fputcsv($out, [$reporte['nota']]);
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
