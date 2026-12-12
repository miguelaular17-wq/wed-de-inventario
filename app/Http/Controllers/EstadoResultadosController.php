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
        [$mes, $desde, $hasta] = $this->periodoMensual($request);

        $sede = trim((string) $request->input('sede', ''));
        $sede = $sede !== '' ? $sede : null;

        // Siempre consolidado: la vista muestra una tabla por pestaña (sede o Grupo Palacio).
        $reporte = $this->er->armar($desde, $hasta, null);
        $sedesFiltro = $this->er->columnas(null);
        if ($sede !== null && ! in_array($sede, $sedesFiltro, true)) {
            $sede = null;
        }

        return view('finanzas.estado_resultados', [
            'reporte' => $reporte,
            'mes' => $mes,
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'sede' => $sede,
            'sedesFiltro' => $sedesFiltro,
        ]);
    }

    public function guardarInventarios(Request $request)
    {
        $data = $request->validate([
            'mes' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'sede' => ['nullable', 'string', 'max:40'],
            'inventario_inicial' => ['nullable', 'array'],
            'inventario_inicial.*' => ['nullable', 'numeric'],
            'inventario_final' => ['nullable', 'array'],
            'inventario_final.*' => ['nullable', 'numeric'],
        ]);

        $mes = $data['mes'];
        $iniciales = $data['inventario_inicial'] ?? [];
        $finales = $data['inventario_final'] ?? [];
        $sedes = array_values(array_unique(array_merge(array_keys($iniciales), array_keys($finales))));
        $ahora = now();
        $userId = auth()->id();

        foreach ($sedes as $sedeKey) {
            $sedeNorm = strtoupper(trim((string) $sedeKey));
            // Admin / sin sede no es columna de sede (va en Grupo Palacio).
            if ($sedeNorm === '' || in_array($sedeNorm, ['ADMON', '_SIN_SEDE', 'OTROS'], true)) {
                continue;
            }
            $ini = round((float) ($iniciales[$sedeKey] ?? 0), 2);
            $fin = round((float) ($finales[$sedeKey] ?? 0), 2);

            \Illuminate\Support\Facades\DB::table('estado_resultados_inventarios')->updateOrInsert(
                ['mes' => $mes, 'sede' => $sedeNorm],
                [
                    'inventario_inicial' => $ini,
                    'inventario_final' => $fin,
                    'updated_by' => $userId,
                    'updated_at' => $ahora,
                    'created_at' => $ahora,
                ]
            );
        }

        $query = ['mes' => $mes];
        if (! empty($data['sede'])) {
            $query['sede'] = $data['sede'];
        }

        return redirect()
            ->route('finanzas.estado_resultados', $query)
            ->with('status', 'Inventarios inicial y final guardados para '.$mes.'.');
    }

    public function export(Request $request): StreamedResponse
    {
        [$mes, $desde, $hasta] = $this->periodoMensual($request);

        $reporte = $this->er->armar($desde, $hasta, null);
        $filename = 'estado_resultados_'.$mes.'.csv';

        return response()->streamDownload(function () use ($reporte) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $cols = $reporte['columnas'];
            fputcsv($out, array_merge(['Concepto'], $cols, ['GRUPO PALACIO', '% GRUPO PALACIO']));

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

            foreach ($reporte['bloques'] ?? [] as $bloque) {
                if (! empty($bloque['titulo'])) {
                    fputcsv($out, []);
                    fputcsv($out, [$bloque['titulo']]);
                }
                foreach ($bloque['lineas'] ?? [] as $l) {
                    $writeLinea($l);
                }
            }
            if (! empty($reporte['nota'])) {
                fputcsv($out, []);
                fputcsv($out, [$reporte['nota']]);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * El ER es mensual: un mes calendario completo (01 → último día).
     *
     * @return array{0: string, 1: Carbon, 2: Carbon} mes Y-m, desde, hasta
     */
    private function periodoMensual(Request $request): array
    {
        $raw = trim((string) $request->input('mes', ''));
        if ($raw === '' && $request->filled('desde')) {
            // Compatibilidad con enlaces viejos que mandaban desde/hasta.
            $raw = Carbon::parse($request->input('desde'))->format('Y-m');
        }
        if ($raw === '' || ! preg_match('/^\d{4}-\d{2}$/', $raw)) {
            $raw = now()->format('Y-m');
        }

        $inicio = Carbon::createFromFormat('Y-m-d', $raw.'-01')->startOfMonth()->startOfDay();
        $fin = $inicio->copy()->endOfMonth()->startOfDay();

        return [$raw, $inicio, $fin];
    }
}
