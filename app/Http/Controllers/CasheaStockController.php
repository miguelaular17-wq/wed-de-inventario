<?php

namespace App\Http\Controllers;

use App\Services\Cashea\CasheaStockExcelService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CasheaStockController extends Controller
{
    private const DIR = 'private/cashea_stock';

    public function __construct(private CasheaStockExcelService $service) {}

    public function index()
    {
        $sedes = array_values(array_unique(array_merge(
            config('inventario.sedes_locales', []),
            config('inventario.sedes_finanzas_extra', [])
        )));
        sort($sedes);

        return view('cashea.stock_index', [
            'sedes' => $sedes,
        ]);
    }

    public function preview(Request $request)
    {
        $data = $request->validate([
            'archivo' => ['required', 'file', 'extensions:xlsx,xls', 'max:20480'],
            'sede' => ['nullable', 'string', 'max:40'],
        ], [
            'archivo.required' => 'Sube el Excel de Edición masiva de Cashea.',
            'archivo.extensions' => 'El archivo debe ser .xlsx o .xls.',
        ]);

        $file = $request->file('archivo');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        $token = (string) Str::uuid();
        Storage::disk('local')->makeDirectory(self::DIR);
        $path = $file->storeAs(self::DIR, $token.'.'.$ext, 'local');
        $full = Storage::disk('local')->path($path);

        $sede = trim((string) ($data['sede'] ?? ''));
        $sede = $sede !== '' ? $sede : null;

        try {
            $plan = $this->service->revisar($full, $sede);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);

            return back()->with('error', $e->getMessage());
        }

        $vista = $this->vista($plan['filas']);

        $request->session()->put('cashea_stock.'.$token, [
            'path' => $path,
            'ext' => $ext,
            'sede' => $sede,
            'nombre' => $file->getClientOriginalName(),
            'filas' => $plan['filas'],
            'totales' => $plan['totales'],
            'hojas' => $plan['hojas'],
        ]);

        return view('cashea.stock_preview', [
            'token' => $token,
            'nombre' => $file->getClientOriginalName(),
            'sede' => $sede,
            'filas' => $vista,
            'totales' => $plan['totales'],
            'hojas' => $plan['hojas'],
        ]);
    }

    /** Buscador de productos locales para asignar a mano a una fila. */
    public function productos(Request $request, string $token)
    {
        $plan = $request->session()->get('cashea_stock.'.$token);
        abort_unless(is_array($plan), 404);

        return response()->json(
            $this->service->buscarProductos((string) $request->query('q', ''), $plan['sede'] ?? null)
        );
    }

    /** Asigna (o deshace) a mano el producto local de una fila; devuelve la fila renderizada y los totales. */
    public function asignar(Request $request, string $token)
    {
        $plan = $request->session()->get('cashea_stock.'.$token);
        if (! is_array($plan) || empty($plan['filas'])) {
            return response()->json(['message' => 'La revisión expiró. Vuelve a subir el Excel.'], 410);
        }

        $data = $request->validate([
            'idx' => ['required', 'integer', 'min:0'],
            'producto_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $idx = (int) $data['idx'];
        if (! isset($plan['filas'][$idx])) {
            return response()->json(['message' => 'Fila no encontrada.'], 404);
        }

        try {
            $plan['filas'][$idx] = $this->service->asignar(
                $plan['filas'][$idx],
                isset($data['producto_id']) ? (int) $data['producto_id'] : null,
                $plan['sede'] ?? null,
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $plan['totales'] = $this->service->totalesDe($plan['filas']);
        $request->session()->put('cashea_stock.'.$token, $plan);

        $fila = $this->vista([$idx => $plan['filas'][$idx]])[0];

        return response()->json([
            'html' => view('cashea._stock_fila', ['f' => $fila])->render(),
            'totales' => $plan['totales'],
        ]);
    }

    /**
     * Solo lo necesario para pintar (no se envían las filas crudas del Excel).
     *
     * @param  array<int, array<string,mixed>>  $filas  indexadas por posición en el plan
     * @return list<array<string,mixed>>
     */
    private function vista(array $filas): array
    {
        $out = [];
        foreach ($filas as $idx => $f) {
            $out[] = [
                'idx' => $idx,
                'hoja' => $f['hoja'],
                'fila_excel' => $f['fila_excel'],
                'id_cashea' => $f['id_cashea'],
                'sku' => $f['sku'],
                'titulo' => $f['titulo'],
                'stock_cashea' => $f['stock_cashea'],
                'stock_nuevo' => $f['stock_nuevo'],
                'cambia' => $f['cambia'],
                'match' => $f['match'],
                'manual' => (bool) ($f['manual'] ?? false),
                'tiene_auto' => ! empty($f['auto']),
                'codigo_local' => $f['codigo_local'],
                'nombre_local' => $f['nombre_local'],
                'estado' => $f['estado'],
            ];
        }

        return $out;
    }

    public function descargar(Request $request, string $token)
    {
        $plan = $request->session()->get('cashea_stock.'.$token);
        if (! is_array($plan) || empty($plan['filas'])) {
            return redirect()->route('cashea.stock.index')
                ->with('error', 'La revisión expiró. Vuelve a subir el Excel.');
        }

        $original = Storage::disk('local')->path($plan['path']);
        $bin = $this->service->generarExcel($original, $plan['filas']);
        $base = pathinfo((string) ($plan['nombre'] ?? 'Cashea'), PATHINFO_FILENAME);
        $nombre = $base.'_stock_'.now()->format('Ymd_His').'.xlsx';

        return response($bin, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
        ]);
    }
}
