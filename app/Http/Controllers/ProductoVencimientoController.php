<?php

namespace App\Http\Controllers;

use App\Models\V2\Producto;
use App\Models\V2\ProductoLote;
use App\Services\ProductoLoteService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class ProductoVencimientoController extends Controller
{
    public function __construct(
        private ProductoLoteService $lotes,
    ) {
    }

    public function index(Request $request): View|RedirectResponse
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->route('inventario.index')->with('error', 'Vencimientos solo disponibles con PostgreSQL.');
        }

        $sede = strtoupper((string) $request->session()->get('sede_local', ''));
        if ($sede === '') {
            return redirect()->route('admin.sedes.index');
        }

        $q = trim((string) $request->query('q', ''));
        $categoria = trim((string) $request->query('categoria', ''));
        $filtro = (string) $request->query('filtro', 'todos'); // todos|con_lotes|sin_fecha|sin_config|vencidos|por_vencer
        $perPage = 40;
        $page = max(1, (int) $request->query('page', 1));
        $hoy = now()->toDateString();
        $limitePorVencer = now()->addDays(ProductoLoteService::DIAS_POR_VENCER)->toDateString();

        $baseStock = DB::connection('pgsql')
            ->table('inventario_v2.productos as p')
            ->join('inventario_v2.stock_actual as sa', function ($join) use ($sede) {
                $join->on('p.id', '=', 'sa.producto_id')->where('sa.sede', '=', $sede);
            })
            ->where('p.activo', true)
            ->where(fn ($w) => $w->where('p.oculto', false)->orWhereNull('p.oculto'))
            ->where('sa.existencia', '>', 0);

        $categorias = (clone $baseStock)
            ->whereNotNull('p.categoria')
            ->where('p.categoria', '!=', '')
            ->distinct()
            ->orderBy('p.categoria')
            ->pluck('p.categoria');

        $query = clone $baseStock;

        if ($q !== '') {
            $like = '%'.mb_strtolower($q, 'UTF-8').'%';
            $query->where(function ($w) use ($like) {
                $w->whereRaw('LOWER(p.codigo) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(p.nombre) LIKE ?', [$like]);
            });
        }

        if ($categoria !== '') {
            $query->where('p.categoria', $categoria);
        }

        $tieneTablas = $this->lotes->tablasListas();
        if ($tieneTablas) {
            $query->leftJoin('producto_lote_configs as cfg', function ($join) use ($sede) {
                $join->on('cfg.producto_id', '=', 'p.id')->where('cfg.sede', '=', $sede);
            });

            if ($filtro === 'con_lotes') {
                $query->whereNotNull('cfg.id');
            } elseif ($filtro === 'sin_config') {
                $query->whereNull('cfg.id');
            } elseif ($filtro === 'sin_fecha' && Schema::hasTable('producto_lotes')) {
                $query->whereExists(function ($sub) use ($sede) {
                    $sub->selectRaw('1')
                        ->from('producto_lotes as pl')
                        ->whereColumn('pl.producto_id', 'p.id')
                        ->where('pl.sede', $sede)
                        ->whereNull('pl.fecha_vencimiento');
                });
            } elseif ($filtro === 'vencidos' && Schema::hasTable('producto_lotes')) {
                $query->whereExists(function ($sub) use ($sede, $hoy) {
                    $sub->selectRaw('1')
                        ->from('producto_lotes as pl')
                        ->whereColumn('pl.producto_id', 'p.id')
                        ->where('pl.sede', $sede)
                        ->whereNotNull('pl.fecha_vencimiento')
                        ->whereDate('pl.fecha_vencimiento', '<', $hoy);
                });
            } elseif ($filtro === 'por_vencer' && Schema::hasTable('producto_lotes')) {
                $query->whereExists(function ($sub) use ($sede, $hoy, $limitePorVencer) {
                    $sub->selectRaw('1')
                        ->from('producto_lotes as pl')
                        ->whereColumn('pl.producto_id', 'p.id')
                        ->where('pl.sede', $sede)
                        ->whereNotNull('pl.fecha_vencimiento')
                        ->whereDate('pl.fecha_vencimiento', '>=', $hoy)
                        ->whereDate('pl.fecha_vencimiento', '<=', $limitePorVencer);
                });
            }
        }

        $total = (clone $query)->count();
        $select = ['p.id', 'p.codigo', 'p.nombre', 'p.categoria', 'sa.existencia'];
        if ($tieneTablas) {
            $select[] = 'cfg.cantidad_por_lote';
        } else {
            $select[] = DB::raw('NULL::int as cantidad_por_lote');
        }
        $rows = $query
            ->select($select)
            ->orderBy('p.nombre')
            ->forPage($page, $perPage)
            ->get();

        $ids = $rows->pluck('id')->all();
        $resumenLotes = collect();
        if ($tieneTablas && $ids !== []) {
            $hoyCarbon = now()->startOfDay();
            $limiteCarbon = now()->startOfDay()->addDays(ProductoLoteService::DIAS_POR_VENCER);
            $resumenLotes = ProductoLote::query()
                ->where('sede', $sede)
                ->whereIn('producto_id', $ids)
                ->get()
                ->groupBy('producto_id')
                ->map(function ($group) use ($hoyCarbon, $limiteCarbon) {
                    $conFecha = $group->filter(fn ($l) => $l->fecha_vencimiento !== null);
                    $vencidos = $conFecha->filter(fn ($l) => $l->fecha_vencimiento->lt($hoyCarbon))->count();
                    $porVencer = $conFecha->filter(fn ($l) => ! $l->fecha_vencimiento->lt($hoyCarbon) && $l->fecha_vencimiento->lte($limiteCarbon))->count();
                    $proxima = optional($conFecha->sortBy('fecha_vencimiento')->first())->fecha_vencimiento;

                    return [
                        'total' => $group->count(),
                        'con_fecha' => $conFecha->count(),
                        'vencidos' => $vencidos,
                        'por_vencer' => $porVencer,
                        'proxima' => $proxima,
                    ];
                });
        }

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            $rows,
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('vencimientos.index', [
            'sede' => $sede,
            'q' => $q,
            'categoria' => $categoria,
            'categorias' => $categorias,
            'filtro' => $filtro,
            'productos' => $paginator,
            'resumenLotes' => $resumenLotes,
            'tablasListas' => $tieneTablas,
            'alerta' => $tieneTablas ? $this->lotes->alertaResumen($sede) : ['vencidos' => 0, 'por_vencer' => 0, 'sin_estado' => 0],
            'diasPorVencer' => ProductoLoteService::DIAS_POR_VENCER,
        ]);
    }

    public function show(Request $request, int $id): View|RedirectResponse
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->route('vencimientos.index')->with('error', 'No disponible.');
        }

        $sede = strtoupper((string) $request->session()->get('sede_local', ''));
        if ($sede === '') {
            return redirect()->route('admin.sedes.index');
        }

        $producto = Producto::query()->find($id);
        if (! $producto || ! $producto->activo) {
            return redirect()->route('vencimientos.index')->with('error', 'Producto no encontrado.');
        }

        $existencia = (int) (DB::connection('pgsql')
            ->table('inventario_v2.stock_actual')
            ->where('producto_id', $producto->id)
            ->where('sede', $sede)
            ->value('existencia') ?? 0);

        $lotesGuardados = $this->lotes->lotes($producto->id, $sede);

        return view('vencimientos.show', [
            'producto' => $producto,
            'sede' => $sede,
            'existencia' => $existencia,
            'lotesGuardados' => $lotesGuardados,
            'tablasListas' => $this->lotes->tablasListas(),
            'diasPorVencer' => ProductoLoteService::DIAS_POR_VENCER,
        ]);
    }

    public function store(Request $request, int $id): RedirectResponse
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->route('vencimientos.index')->with('error', 'No disponible.');
        }

        $sede = strtoupper((string) $request->session()->get('sede_local', ''));
        if ($sede === '') {
            return redirect()->route('admin.sedes.index');
        }

        $producto = Producto::query()->find($id);
        if (! $producto) {
            return redirect()->route('vencimientos.index')->with('error', 'Producto no encontrado.');
        }

        if ($this->lotes->lotes($producto->id, $sede)->isNotEmpty()) {
            return redirect()
                ->route('vencimientos.show', $producto->id)
                ->withErrors(['lotes' => 'Los lotes de este producto ya están guardados y no se pueden editar.']);
        }

        $data = $request->validate([
            'lotes' => ['required', 'array', 'min:1'],
            'lotes.*.numero' => ['nullable', 'integer', 'min:1'],
            'lotes.*.cantidad' => ['required', 'integer', 'min:1', 'max:100000'],
            'lotes.*.fecha_vencimiento' => ['required', 'date'],
            'lotes.*.notas' => ['nullable', 'string', 'max:500'],
        ], [
            'lotes.*.fecha_vencimiento.required' => 'Cada lote debe tener fecha de vencimiento.',
            'lotes.*.fecha_vencimiento.date' => 'La fecha de vencimiento no es válida.',
        ]);

        $hoy = now()->startOfDay();
        foreach ($data['lotes'] as $i => $fila) {
            $fecha = Carbon::parse($fila['fecha_vencimiento'])->startOfDay();
            $nota = trim((string) ($fila['notas'] ?? ''));
            if ($fecha->lt($hoy) && mb_strlen($nota) < 3) {
                return redirect()
                    ->back()
                    ->withInput()
                    ->withErrors([
                        "lotes.$i.notas" => 'Si el lote está vencido, indica el estado del producto (mín. 3 caracteres).',
                    ]);
            }
        }

        $this->lotes->guardarManual(
            $producto->id,
            $sede,
            array_values($data['lotes'] ?? []),
            auth()->id()
        );

        return redirect()
            ->route('vencimientos.show', $producto->id)
            ->with('success', 'Lotes y fechas de vencimiento guardados para '.config('inventario.display.'.$sede, $sede).'.');
    }

    public function actualizarEstado(Request $request, int $id): RedirectResponse
    {
        return redirect()
            ->route('vencimientos.show', $id)
            ->withErrors(['lotes' => 'Los lotes ya están guardados y no se pueden editar (tampoco las notas).']);
    }

    public function reportePdf(Request $request): Response|RedirectResponse
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->route('vencimientos.index')->with('error', 'No disponible.');
        }

        $sede = strtoupper((string) $request->session()->get('sede_local', ''));
        if ($sede === '') {
            return redirect()->route('admin.sedes.index');
        }

        $alerta = $this->lotes->lotesAlerta($sede);
        $nombreSede = config('inventario.display.'.$sede, $sede);

        $pdf = Pdf::loadView('vencimientos.reporte_pdf', [
            'sede' => $sede,
            'nombreSede' => $nombreSede,
            'vencidos' => $alerta['vencidos'],
            'porVencer' => $alerta['por_vencer'],
            'diasPorVencer' => ProductoLoteService::DIAS_POR_VENCER,
            'generadoEn' => now()->format('d/m/Y H:i'),
        ])->setPaper('letter', 'landscape');

        $filename = 'vencimientos_'.$sede.'_'.now()->format('Ymd_His').'.pdf';

        return $pdf->download($filename);
    }
}
