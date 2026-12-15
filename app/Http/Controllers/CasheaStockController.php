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

        // No guardar filas gigantes en sesión: solo lo necesario + path
        $vista = array_map(fn ($f) => [
            'hoja' => $f['hoja'],
            'fila_excel' => $f['fila_excel'],
            'id_cashea' => $f['id_cashea'],
            'sku' => $f['sku'],
            'titulo' => $f['titulo'],
            'stock_cashea' => $f['stock_cashea'],
            'stock_nuevo' => $f['stock_nuevo'],
            'cambia' => $f['cambia'],
            'match' => $f['match'],
            'codigo_local' => $f['codigo_local'],
            'nombre_local' => $f['nombre_local'],
            'estado' => $f['estado'],
        ], $plan['filas']);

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
