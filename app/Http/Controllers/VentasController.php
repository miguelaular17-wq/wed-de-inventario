<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PaginatesCollections;
use App\Services\ProductRepository;
use App\Services\VentasCalculator;
use App\Services\VentasFilterService;
use App\Services\RequisicionPersonalizadaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VentasController extends Controller
{
    use PaginatesCollections;

    public function __construct(
        private ProductRepository $products,
        private VentasCalculator $ventas,
        private VentasFilterService $filters,
        private RequisicionPersonalizadaService $reqPersonalizada,
    ) {}

    public function index(Request $request): mixed
    {
        // Catálogo multisede: armar loadForSede pica ~350 MB y /ventas suma vista + filtros (512M ya no alcanza).
        @ini_set('memory_limit', '1536M');
        \App\Services\Profiler::start('VentasController::index');
        \App\Services\Profiler::start('VentasController::index buildIndexData');
        $viewData = $this->buildIndexData($request);
        \App\Services\Profiler::stop('VentasController::index buildIndexData');

        if ($request->header('X-Partial') === 'content') {
            \App\Services\Profiler::start('VentasController::index Blade _content');
            $view = view('ventas._content', $viewData)->render();
            \App\Services\Profiler::stop('VentasController::index Blade _content');
            \App\Services\Profiler::stop('VentasController::index');
            return response($view);
        }

        \App\Services\Profiler::start('VentasController::index Blade index');
        $view = view('ventas.index', $viewData)->render();
        \App\Services\Profiler::stop('VentasController::index Blade index');
        \App\Services\Profiler::stop('VentasController::index');
        return response($view);
    }

    private function buildIndexData(Request $request): array
    {
        $sede = (string) $request->session()->get('sede_local');

        if ($request->filled('tiempo_pronostico')) {
            $request->session()->put(
                'tiempo_pronostico',
                max(1, (int) $request->input('tiempo_pronostico'))
            );
        }

        $tp = (float) $request->session()->get('tiempo_pronostico', config('inventario.tiempo_pronostico_default'));

        $accion = (string) $request->query('accion', 'Ninguno');
        if ($accion === 'COMPARAR CON DEPOSITO') {
            $accion = 'COMPARAR CON SEDE';
        }
        $comparar = VentasFilterService::esAccionComparar($accion);
        $sedeComparar = $comparar
            ? (VentasFilterService::sedeCompararValida((string) $request->query('comparar_sede', ''), $sede)
                ?? VentasFilterService::sedeCompararDefault($sede))
            : '';

        $filterInput = [
            'q' => trim((string) $request->query('q', '')),
            'categoria' => (string) $request->query('categoria', 'Ninguno'),
            'subcategoria' => (string) $request->query('subcategoria', 'Ninguno'),
            'accion' => $accion,
            'req_opc' => (string) $request->query('req_opc', 'Todos'),
            'req_color' => (string) $request->query('req_color', 'Todos'),
            'comparar_sede' => $sedeComparar,
            'tiempo_pronostico' => $tp,
        ];

        \App\Services\Profiler::start('VentasController::buildIndexData loadForSede');
        $products = $this->products->loadForSede($sede);
        \App\Services\Profiler::stop('VentasController::buildIndexData loadForSede');
        
        \App\Services\Profiler::start('VentasController::buildIndexData filter');
        if ($filterInput['q'] !== '' || $filterInput['categoria'] !== 'Ninguno' || $filterInput['subcategoria'] !== 'Ninguno') {
            $qLower = mb_strtolower($filterInput['q']);
            $products = $products->filter(function (array $row) use ($filterInput, $qLower) {
                if ($filterInput['categoria'] !== 'Ninguno' && ($row['categoria'] ?? '') !== $filterInput['categoria']) {
                    return false;
                }
                if ($filterInput['subcategoria'] !== 'Ninguno' && ($row['subcategoria'] ?? '') !== $filterInput['subcategoria']) {
                    return false;
                }
                if ($qLower === '') {
                    return true;
                }

                return str_contains(mb_strtolower((string) ($row['cod_centro'] ?? '')), $qLower)
                    || str_contains(mb_strtolower((string) ($row['producto'] ?? '')), $qLower);
            })->values();
        }
        \App\Services\Profiler::stop('VentasController::buildIndexData filter');

        \App\Services\Profiler::start('VentasController::buildIndexData ventas->calcular');
        $calculated = $this->ventas->calcular($products, $sede, $tp, $comparar, $comparar ? $sedeComparar : null);
        \App\Services\Profiler::stop('VentasController::buildIndexData ventas->calcular');
        
        \App\Services\Profiler::start('VentasController::buildIndexData filters->apply & paginate');
        $filtered = $this->filters->apply($calculated, $filterInput);
        $rows = $this->paginateCollection($filtered, $request);
        \App\Services\Profiler::stop('VentasController::buildIndexData filters->apply & paginate');
        
        \App\Services\Profiler::start('VentasController::buildIndexData prepare return');
        $res = [
            'sede' => $sede,
            'rows' => $rows,
            'calculatedCount' => $calculated->count(),
            'filters' => $filterInput,
            'categorias' => $this->filters->categorias($calculated),
            'subcategorias' => $this->filters->subcategorias(
                $calculated,
                $filterInput['categoria'] !== 'Ninguno' ? $filterInput['categoria'] : null
            ),
            'accionesCombo' => $this->filters->accionesCombo(),
            'sedesOpc' => $this->filters->sedesOpc($calculated),
            'reqFiltersVisible' => $filterInput['accion'] === 'HACER REQUISICION',
            'compararVisible' => $comparar,
            'sedesComparables' => VentasFilterService::sedesComparables($sede),
            'compararTotal' => $filtered->count(),
            'tiempoPronostico' => (int) $tp,
            'minimoInv' => (int) config('inventario.minimo_inv_solicitar', 6),
            'sedesStock' => collect(config('inventario.sedes_stock'))
                ->reject(fn ($s) => $s === $sede)
                ->values()
                ->all(),
            'stockUpdatedAt' => $this->products->lastStockUpdate(),
        ];
        \App\Services\Profiler::stop('VentasController::buildIndexData prepare return');
        return $res;
    }

    public function sync(Request $request): JsonResponse
    {
        $since = (string) $request->query('since', '');

        $updatedAt = collect([$this->products->lastStockUpdate()])
            ->filter()
            ->map(fn ($value) => is_string($value) ? $value : (string) $value)
            ->max();
        $changed = $since && $updatedAt !== $since;

        return response()->json([
            'updated_at' => $updatedAt,
            'changed' => $changed,
        ]);
    }

    public function mayorDemanda(Request $request): View
    {
        @ini_set('memory_limit', '1536M');
        $sede = (string) $request->session()->get('sede_local');

        if ($request->filled('tiempo_pronostico')) {
            $request->session()->put(
                'tiempo_pronostico',
                max(1, (int) $request->input('tiempo_pronostico'))
            );
        }

        $tp = (float) $request->session()->get('tiempo_pronostico', config('inventario.tiempo_pronostico_default'));

        $filterInput = [
            'q' => trim((string) $request->query('q', '')),
            'categoria' => (string) $request->query('categoria', 'Ninguno'),
            'subcategoria' => (string) $request->query('subcategoria', 'Ninguno'),
        ];

        $products = $this->products->loadForSede($sede);
        
        if ($filterInput['q'] !== '' || $filterInput['categoria'] !== 'Ninguno' || $filterInput['subcategoria'] !== 'Ninguno') {
            $qLower = mb_strtolower($filterInput['q']);
            $products = $products->filter(function (array $row) use ($filterInput, $qLower) {
                if ($filterInput['categoria'] !== 'Ninguno' && ($row['categoria'] ?? '') !== $filterInput['categoria']) {
                    return false;
                }
                if ($filterInput['subcategoria'] !== 'Ninguno' && ($row['subcategoria'] ?? '') !== $filterInput['subcategoria']) {
                    return false;
                }
                if ($qLower === '') {
                    return true;
                }

                return str_contains(mb_strtolower((string) ($row['cod_centro'] ?? '')), $qLower)
                    || str_contains(mb_strtolower((string) ($row['producto'] ?? '')), $qLower);
            })->values();
        }

        $calculated = $this->ventas->calcular($products, $sede, $tp);

        // Filter: only products where this branch sells more than any other branch
        // AND the action is strictly 'HACER REQUISICION'
        $filtered = $calculated->filter(function (array $row) use ($sede) {
            if (($row['accion'] ?? '') !== 'HACER REQUISICION') {
                return false;
            }

            $ventas15d = $row['ventas_internas_15d'] ?? [];
            $localSales = (int) ($row['venta'] ?? 0);

            if ($localSales <= 0) {
                return false;
            }

            $maxOtherSales = 0;
            foreach ($ventas15d as $s => $qty) {
                if ($s !== $sede) {
                    $maxOtherSales = max($maxOtherSales, (int) $qty);
                }
            }

            return $localSales > $maxOtherSales;
        });

        // Sort by local sales descending (mayor demanda)
        $sorted = $filtered->sortByDesc(fn(array $row) => (int) ($row['venta'] ?? 0))->values();

        $manuales = $this->reqPersonalizada->loadManuales($sede);
        $manualByCod = $manuales->groupBy('codigo');

        $sorted = $sorted->map(function (array $row) use ($manualByCod) {
            $entries = $manualByCod->get($row['cod_centro'], collect());
            $manualesList = $entries->map(fn ($m) => [
                'id'        => $m->id,
                'sede_origen' => $m->sede_origen,
                'cantidad'  => (int) $m->cantidad,
                'pendiente' => $m->isPendiente(),
            ])->values()->all();

            return array_merge($row, [
                'manuales_list' => $manualesList,
            ]);
        });

        $rows = $this->paginateCollection($sorted, $request);

        // Get categories and subcategories
        $categorias = $calculated->pluck('categoria')->filter()->unique()->sort()->values()->all();
        $subcategorias = [];
        if ($filterInput['categoria'] !== 'Ninguno') {
            $subcategorias = $calculated->where('categoria', $filterInput['categoria'])->pluck('subcategoria')->filter()->unique()->sort()->values()->all();
        }

        $viewData = [
            'sede' => $sede,
            'rows' => $rows,
            'calculatedCount' => $sorted->count(),
            'filters' => $filterInput,
            'categorias' => $categorias,
            'subcategorias' => $subcategorias,
            'tiempoPronostico' => (int) $tp,
            'sedesStock' => collect(config('inventario.sedes_stock'))
                ->reject(fn ($s) => $s === $sede)
                ->values()
                ->all(),
            'stockUpdatedAt' => $this->products->lastStockUpdate(),
        ];

        if ($request->header('X-Partial') === 'content') {
            return view('ventas.mayor_demanda_content', $viewData);
        }

        return view('ventas.mayor_demanda', $viewData);
    }
}
