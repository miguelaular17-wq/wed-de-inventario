<?php

namespace App\Http\Controllers;

use App\Models\V2\Producto;
use App\Models\V2\ProductoLote;
use App\Services\ProductoLoteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $filtro = (string) $request->query('filtro', 'todos'); // todos|con_lotes|sin_fecha|sin_config
        $perPage = 40;
        $page = max(1, (int) $request->query('page', 1));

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
            $resumenLotes = ProductoLote::query()
                ->where('sede', $sede)
                ->whereIn('producto_id', $ids)
                ->get()
                ->groupBy('producto_id')
                ->map(function ($group) {
                    $conFecha = $group->filter(fn ($l) => $l->fecha_vencimiento !== null)->count();

                    return [
                        'total' => $group->count(),
                        'con_fecha' => $conFecha,
                        'proxima' => optional($group->filter(fn ($l) => $l->fecha_vencimiento)->sortBy('fecha_vencimiento')->first())->fecha_vencimiento,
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
}
