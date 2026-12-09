<?php

namespace App\Http\Controllers;

use App\Services\Profiler;

use App\Models\Notification;
use App\Models\PedidoSolicitado;
use App\Models\User;
use App\Services\AnalisisInventarioService;
use App\Services\InventoryBreakReportService;
use App\Services\ProductRepository;
use App\Services\VentasCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompradorController extends Controller
{
    public function __construct(
        private ProductRepository $products,
        private VentasCalculator $ventas,
        private AnalisisInventarioService $analisis,
        private InventoryBreakReportService $inventoryBreakReport,
    ) {}

    /**
     * Display the Comprador panel showing products to buy and poor distributions.
     */
    public function index(Request $request): View|RedirectResponse
    {
        @ini_set('memory_limit', '1536M');
        Profiler::start('CompradorController::index');
        $tp = (float) $request->query('tp', 60);
        $tv = (float) config('inventario.tiempo_venta_sede', 15);
        $sedes = config('inventario.sedes_stock');
        if ((string) $request->query('tab') === 'cobranzas') {
            return redirect()->route('cobranza.index');
        }
        $activeTab = $this->resolveActiveTab($request);
        $user = $request->user();
        $requestedTab = (string) $request->query('tab', '');
        if (
            $user
            && $requestedTab !== ''
            && in_array($requestedTab, ['productos', 'proveedores', 'sobrestock', 'qpedir', 'publicidad'], true)
            && ! $user->canAccessComprasTab($this->comprasTabKey($requestedTab, $request))
        ) {
            return redirect()->to($user->defaultComprasUrl());
        }
        if ($user && ! $user->canAccessComprasTab($this->comprasTabKey($activeTab, $request))) {
            return redirect()->to($user->defaultComprasUrl());
        }
        $needsPurchaseData = in_array($activeTab, ['productos', 'proveedores'], true);
        $needsAnalysis = $activeTab === 'sobrestock';
        $needsPublicidad = $activeTab === 'publicidad';
        $needsQPedir = $activeTab === 'qpedir';
        $needsCatalogFilters = in_array($activeTab, ['productos', 'proveedores', 'sobrestock'], true);
        $paginatorOpts = ['path' => $request->url(), 'query' => $request->query()];
        $paginatedItems = new LengthAwarePaginator([], 0, 25, 1, $paginatorOpts);
        $paginatedAnalysis = new LengthAwarePaginator([], 0, 50, 1, $paginatorOpts + ['pageName' => 'page']);
        $byProvider = collect();
        $categorias = [];
        $proveedores = [];
        $subcatMap = [];
        $search = trim((string) $request->query('q', ''));
        $category = (string) $request->query('categoria', 'Ninguno');
        $proveedor = (string) $request->query('proveedor', 'Ninguno');
        $subcategoria = (string) $request->query('subcategoria', 'Ninguno');
        $statusFilter = (string) $request->query('status', 'Todos');
        $sedeDestinoFilter = (string) $request->query('sede_destino', 'Todas');
        $sortFirst = (string) $request->query('sort_first', 'codigo');
        $dirFirst = (string) $request->query('dir_first', 'asc');
        $ssFilters = $this->filtrosSobrestock($request);
        $sortBy = (string) $request->query('ss_sort', 'prioridad');
        $sortDir = (string) $request->query('ss_dir', 'desc');
        $resumenRiesgo = [
            'rotacion' => [],
            'sobrestock' => [],
            'estados' => [],
            'semaforo' => ['verde' => 0, 'amarillo' => 0, 'naranja' => 0, 'rojo' => 0],
        ];
        $resumenPorSede = [];
        $analysisItems = collect();
        $topInmovilizados = collect();
        $topCompraUrgente = collect();
        $topRedistribucion = collect();
        $dashboardStats = [
            'total_analizados' => 0,
            'valor_inmovilizado' => 0,
            'count_compra_urgente' => 0,
            'count_redistribuir' => 0,
            'count_saludables' => 0,
        ];

        if (config('database.default') === 'pgsql') {
            $tp = (float) $request->query('tp', 60);
            $tv = (float) config('inventario.tiempo_venta_sede', 15);
            $sedes = config('inventario.sedes_stock');

            $search = trim((string) $request->query('q', ''));
            $category = (string) $request->query('categoria', 'Ninguno');
            $proveedor = (string) $request->query('proveedor', 'Ninguno');
            $subcategoria = (string) $request->query('subcategoria', 'Ninguno');
            $statusFilter = (string) $request->query('status', 'Todos'); // Todos, Comprar, MalaDistribucion
            $sedeDestinoFilter = (string) $request->query('sede_destino', 'Todas');
            $sortFirst = (string) $request->query('sort_first', 'codigo');
            $dirFirst = (string) $request->query('dir_first', 'asc');
            $page = (int) $request->query('page', 1);
            $perPage = 25;

            $bindings = [
                'tp' => $tp,
            ];

            $whereClauses = [];
            if ($category !== 'Ninguno') {
                $whereClauses[] = "p.categoria = :categoria";
                $bindings['categoria'] = $category;
            }
            if ($subcategoria !== 'Ninguno') {
                $whereClauses[] = "p.subcategoria = :subcategoria";
                $bindings['subcategoria'] = $subcategoria;
            }
            if ($proveedor !== 'Ninguno') {
                $whereClauses[] = "p.proveedor = :proveedor";
                $bindings['proveedor'] = $proveedor;
            }
            if ($search !== '') {
                $whereClauses[] = "(LOWER(p.codigo) LIKE :search OR LOWER(p.nombre) LIKE :search)";
                $bindings['search'] = '%' . mb_strtolower($search) . '%';
            }

            $whereSql = $whereClauses ? 'AND ' . implode(' AND ', $whereClauses) : '';

            if ($needsPurchaseData) {
            $cteSql = "
                WITH product_metrics AS (
                    SELECT 
                        p.id,
                        p.codigo,
                        p.nombre,
                        p.categoria,
                        p.subcategoria,
                        p.proveedor,
                        p.precio_unidad,
                        p.precio_mayor,
                        p.excluir_compras,
                        COALESCE(SUM(sa.existencia), 0) as total_stock,
                        COALESCE(SUM(ROUND((vh.ventas_60d / 60) * :tp)), 0) as total_demand,
                        COUNT(CASE WHEN COALESCE(sa.existencia, 0) < ROUND((COALESCE(vh.ventas_60d, 0) / 60) * :tp) THEN 1 END) as shortages_count,
                        COUNT(CASE WHEN COALESCE(sa.existencia, 0) > ROUND((COALESCE(vh.ventas_60d, 0) / 60) * :tp) THEN 1 END) as surpluses_count
                        " . ($sedeDestinoFilter !== 'Todas' ? ", MAX(CASE WHEN sa.sede = :sede_destino AND COALESCE(sa.existencia, 0) < ROUND((COALESCE(vh.ventas_60d, 0) / 60) * :tp) THEN 1 ELSE 0 END) as has_target_shortage" : "") . "
                    FROM inventario_v2.productos p
                    LEFT JOIN inventario_v2.stock_actual sa ON p.id = sa.producto_id
                    LEFT JOIN inventario_v2.ventas_historicas vh ON p.id = vh.producto_id AND sa.sede = vh.sede
                    WHERE p.activo = true {$whereSql}
                    GROUP BY p.id, p.codigo, p.nombre, p.categoria, p.subcategoria, p.proveedor, p.precio_unidad, p.precio_mayor, p.excluir_compras
                ),
                classified_products AS (
                    SELECT *,
                        CASE 
                            WHEN total_stock < total_demand THEN 'COMPRAR'
                            WHEN total_stock >= total_demand AND shortages_count > 0 AND surpluses_count > 0 THEN 'MALA DISTRIBUCIÓN'
                            ELSE 'OK'
                        END as status
                    FROM product_metrics
                )
                SELECT * 
                FROM classified_products
                WHERE status IN ('COMPRAR', 'MALA DISTRIBUCIÓN')
            ";

            if ($statusFilter === 'Comprar') {
                $cteSql .= " AND status = 'COMPRAR'";
            } elseif ($statusFilter === 'MalaDistribucion') {
                $cteSql .= " AND status = 'MALA DISTRIBUCIÓN'";
            }
            if ($sedeDestinoFilter !== 'Todas') {
                $cteSql .= " AND has_target_shortage = 1";
                $bindings['sede_destino'] = $sedeDestinoFilter;
            }

            // Cachear el resultado de la CTE (determinista mientras el stock no cambie).
            // Clave = hash de (MAX(updated_at) del stock + todos los parámetros de filtro).
            // TTL 1800s. Con cache HIT evita los ~400ms de la CTE en cada request.
            $stockTs  = $this->products->lastStockUpdate();
            $cacheKey = 'comprador_cte_' . md5(serialize([
                'ts'     => $stockTs,
                'tp'     => $tp,
                'cat'    => $category,
                'sub'    => $subcategoria,
                'prov'   => $proveedor,
                'q'      => $search,
                'status' => $statusFilter,
                'sede_dest' => $sedeDestinoFilter,
                'sort'   => $sortFirst,
                'dir'    => $dirFirst,
            ]));

            $orderByClause = 'ORDER BY codigo ASC';
            if ($sortFirst === 'stock') {
                $orderByClause = 'ORDER BY total_stock ' . ($dirFirst === 'desc' ? 'DESC' : 'ASC');
            } elseif ($sortFirst === 'demanda') {
                $orderByClause = 'ORDER BY total_demand ' . ($dirFirst === 'desc' ? 'DESC' : 'ASC');
            }

            Profiler::start('CompradorController::index CTE query');
            $allDbItems = \Illuminate\Support\Facades\Cache::remember($cacheKey, 1800, function () use ($cteSql, $bindings, $orderByClause) {
                return \Illuminate\Support\Facades\DB::connection('pgsql')->select(
                    $cteSql . ' ' . $orderByClause,
                    $bindings
                );
            });
            Profiler::stop('CompradorController::index CTE query');
            $totalCount = count($allDbItems);

            $offset  = ($page - 1) * $perPage;
            $dbItems = array_slice($allDbItems, $offset, $perPage);

            $items = collect();
            if (count($dbItems) > 0) {
                $productIds = array_map(fn($item) => (int) $item->id, $dbItems);

                $dbStocks = \Illuminate\Support\Facades\DB::connection('pgsql')
                    ->table('stock_actual')
                    ->whereIn('producto_id', $productIds)
                    ->get(['producto_id', 'sede', 'existencia']);
                
                $stocksByProduct = [];
                foreach ($dbStocks as $row) {
                    $stocksByProduct[(int) $row->producto_id][$row->sede] = (int) $row->existencia;
                }

                $dbVentas = \Illuminate\Support\Facades\DB::connection('pgsql')
                    ->table('ventas_historicas')
                    ->whereIn('producto_id', $productIds)
                    ->get(['producto_id', 'sede', 'venta_promedio', 'ventas_60d', 'ultima_venta', 'ultima_compra']);

                $ventasByProduct = [];
                foreach ($dbVentas as $row) {
                    $ventasByProduct[(int) $row->producto_id][$row->sede] = [
                        'venta_promedio' => (float) $row->venta_promedio,
                        'ventas_60d' => (float) $row->ventas_60d,
                        'ultima_venta' => $row->ultima_venta,
                        'ultima_compra' => $row->ultima_compra,
                    ];
                }

                foreach ($dbItems as $item) {
                    $productoId = (int) $item->id;
                    $stockMap = $stocksByProduct[$productoId] ?? [];
                    $ventaMap = $ventasByProduct[$productoId] ?? [];

                    $stocks = [];
                    $sedeDemands = [];
                    $shortages = [];
                    $surpluses = [];
                    $ultimasVentas = [];
                    $ultimasCompras = [];

                    foreach ($sedes as $sede) {
                        $stockVal = $stockMap[$sede] ?? 0;
                        $ventaSede = $ventaMap[$sede] ?? null;
                        $salesVal = $ventaSede ? (float) $ventaSede['ventas_60d'] : 0.0;
                        $demandVal = ($salesVal / 60) * $tp;
                        $demandInt = (int) round($demandVal);

                        $stocks[$sede] = $stockVal;
                        $sedeDemands[$sede] = $demandInt;

                        if ($stockVal < $demandInt) {
                            $shortages[$sede] = $demandInt - $stockVal;
                        } elseif ($stockVal > $demandInt) {
                            $surpluses[$sede] = $stockVal - $demandInt;
                        }

                        $uv = $ventaSede['ultima_venta'] ?? null;
                        $ultimasVentas[$sede] = $uv ? date('d/m/Y', strtotime((string) $uv)) : null;
                        $uc = $ventaSede['ultima_compra'] ?? null;
                        $ultimasCompras[$sede] = $uc ? date('d/m/Y', strtotime((string) $uc)) : null;
                    }

                    $items->push([
                        'cod_centro' => $item->codigo,
                        'producto' => $item->nombre,
                        'categoria' => $item->categoria ?? '—',
                        'subcategoria' => $item->subcategoria ?? '—',
                        'total_stock' => (int) $item->total_stock,
                        'total_demanda' => (int) $item->total_demand,
                        'status' => $item->status,
                        'shortages' => $shortages,
                        'surpluses' => $surpluses,
                        'stocks' => $stocks,
                        'demands' => $sedeDemands,
                        'ultimas_ventas' => $ultimasVentas,
                        'ultimas_compras' => $ultimasCompras,
                    ]);
                }
            }

            $paginatedItems = new \Illuminate\Pagination\LengthAwarePaginator(
                $items,
                $totalCount,
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );

            // Tab 2: productos a COMPRAR — derivados de $allDbItems sin segunda CTE.
            // Antes: segunda CTE idéntica (~182ms) + stocks/ventas redundantes (~130ms).
            // Ahora: filtro PHP O(n) sobre resultados ya en memoria + 2 queries SQL para stocks/ventas.
            $dbToBuy = array_values(array_filter(
                $allDbItems,
                fn ($item) => $item->status === 'COMPRAR'
            ));

            $toBuyProductIds = array_map(fn ($r) => (int) $r->id, $dbToBuy);

            // Cachear stocks/ventas de COMPRAR junto con la CTE (misma vigencia).
            // Con cache HIT elimina ~165ms SQL (stock 66ms + ventas 99ms).
            $tab2CacheKey = $cacheKey . '_tab2';
            [$stocksByProduct, $ventasByProduct] = \Illuminate\Support\Facades\Cache::remember(
                $tab2CacheKey,
                1800,
                function () use ($toBuyProductIds) {
                    $stocks = [];
                    $ventas = [];
                    if (! empty($toBuyProductIds)) {
                        $dbStocks2 = \Illuminate\Support\Facades\DB::connection('pgsql')
                            ->table('stock_actual')
                            ->whereIn('producto_id', $toBuyProductIds)
                            ->get(['producto_id', 'sede', 'existencia']);
                        foreach ($dbStocks2 as $row) {
                            $stocks[(int) $row->producto_id][$row->sede] = (int) $row->existencia;
                        }

                        $dbVentas2 = \Illuminate\Support\Facades\DB::connection('pgsql')
                            ->table('ventas_historicas')
                            ->whereIn('producto_id', $toBuyProductIds)
                            ->get(['producto_id', 'sede', 'ventas_60d']);
                        foreach ($dbVentas2 as $row) {
                            $ventas[(int) $row->producto_id][$row->sede] = (float) $row->ventas_60d;
                        }
                    }
                    return [$stocks, $ventas];
                }
            );

            $productsToBuy = collect();
            foreach ($dbToBuy as $row) {
                $pId = (int) $row->id;
                $pStocks = [];
                $pDemands = [];
                foreach ($sedes as $sede) {
                    $stockVal = $stocksByProduct[$pId][$sede] ?? 0;
                    $salesVal = $ventasByProduct[$pId][$sede] ?? 0.0;
                    $demandVal = ($salesVal / 60) * $tp;
                    $pStocks[$sede] = $stockVal;
                    $pDemands[$sede] = (int) round($demandVal);
                }

                $productsToBuy->push([
                    'id' => $pId,
                    'cod_centro' => $row->codigo,
                    'producto'   => $row->nombre,
                    'categoria'  => $row->categoria ?? '—',
                    'subcategoria' => $row->subcategoria ?? '—',
                    'proveedor'  => ($row->proveedor ?: 'Sin Proveedor'),
                    'excluir_compras' => (bool) ($row->excluir_compras ?? false),
                    'total_stock'  => (int) $row->total_stock,
                    'total_demanda' => (int) $row->total_demand,
                    'faltante'   => (int) ($row->total_demand - $row->total_stock),
                    'stocks'     => $pStocks,
                    'demands'    => $pDemands,
                ]);
            }

            $byProvider = $productsToBuy->groupBy('proveedor')->map(function ($items, $providerName) {
                return [
                    'proveedor' => $providerName,
                    'total_productos' => $items->count(),
                    'total_unidades' => $items->sum('faltante'),
                    'productos' => $items->values(),
                ];
            })->sortByDesc('total_unidades')->values();
            }

            if ($needsCatalogFilters) {
            $stockUpdatedAt = $this->products->lastStockUpdate();
            $stockUpdateMd5 = md5((string) $stockUpdatedAt);

            $categorias = \Illuminate\Support\Facades\Cache::remember("comprador_categorias_{$stockUpdateMd5}", 1800, function () {
                return \Illuminate\Support\Facades\DB::connection('pgsql')
                    ->table('productos')
                    ->where('activo', true)
                    ->where(fn ($q) => $q->where('oculto', false)->orWhereNull('oculto'))
                    ->whereNotNull('categoria')
                    ->where('categoria', '!=', '')
                    ->distinct()
                    ->orderBy('categoria')
                    ->pluck('categoria')
                    ->all();
            });

            $proveedores = \Illuminate\Support\Facades\Cache::remember("comprador_proveedores_{$stockUpdateMd5}", 1800, function () {
                return \Illuminate\Support\Facades\DB::connection('pgsql')
                    ->table('productos')
                    ->where('activo', true)
                    ->where(fn ($q) => $q->where('oculto', false)->orWhereNull('oculto'))
                    ->whereNotNull('proveedor')
                    ->where('proveedor', '!=', '')
                    ->distinct()
                    ->orderBy('proveedor')
                    ->pluck('proveedor')
                    ->all();
            });

            $subcatDb = \Illuminate\Support\Facades\Cache::remember("comprador_subcats_{$stockUpdateMd5}", 1800, function () {
                return \Illuminate\Support\Facades\DB::connection('pgsql')
                    ->table('productos')
                    ->where('activo', true)
                    ->where(fn ($q) => $q->where('oculto', false)->orWhereNull('oculto'))
                    ->whereNotNull('categoria')
                    ->where('categoria', '!=', '')
                    ->whereNotNull('subcategoria')
                    ->where('subcategoria', '!=', '')
                    ->select(['categoria', 'subcategoria'])
                    ->distinct()
                    ->get();
            });
            
            $subcatMap = [];
            foreach ($subcatDb as $row) {
                $subcatMap[$row->categoria][] = $row->subcategoria;
            }
            foreach ($subcatMap as $cat => $subcats) {
                sort($subcatMap[$cat]);
            }
            }

            if ($needsAnalysis) {
            $ssFilters = $this->filtrosSobrestock($request);

            Profiler::start('AnalisisInventarioService::getAnalysis');
            $analysisItems = $this->analisis->getAnalysis($ssFilters);
            Profiler::stop('AnalisisInventarioService::getAnalysis');

            [$analysisItems, $sortBy, $sortDir] = $this->ordenarSobrestock($analysisItems, $request);

            $resumenRiesgo = $this->analisis->getResumenRiesgo($analysisItems);
            $resumenPorSede = $this->analisis->getResumenPorSede($analysisItems, $ssFilters);

            $pageSobreStock = (int) $request->query('page', $request->query('page_sobre_stock', 1));
            $perPageSS = 50;

            $slicedItems = $analysisItems->slice(($pageSobreStock - 1) * $perPageSS, $perPageSS)->values();

            if ($slicedItems->isNotEmpty()) {
                $productIds = $slicedItems->pluck('id')->all();

                $dbStocks = \Illuminate\Support\Facades\DB::connection('pgsql')
                    ->table('stock_actual')
                    ->whereIn('producto_id', $productIds)
                    ->get(['producto_id', 'sede', 'existencia']);
                
                $stockByProduct = [];
                foreach ($dbStocks as $row) {
                    $stockByProduct[(int) $row->producto_id][$row->sede] = (int) $row->existencia;
                }

                $dbVentas = \Illuminate\Support\Facades\DB::connection('pgsql')
                    ->table('ventas_historicas')
                    ->whereIn('producto_id', $productIds)
                    ->get(['producto_id', 'sede', 'venta_promedio', 'ventas_60d', 'ultima_venta', 'ultima_compra']);

                $ventasByProduct = [];
                foreach ($dbVentas as $row) {
                    $ventasByProduct[(int) $row->producto_id][$row->sede] = [
                        'venta_promedio' => (float) $row->venta_promedio,
                        'ventas_60d' => (float) $row->ventas_60d,
                        'ultima_venta' => $row->ultima_venta,
                        'ultima_compra' => $row->ultima_compra,
                    ];
                }

                $slicedItems = $slicedItems->map(function ($item) use ($stockByProduct, $ventasByProduct) {
                    $productId = (int) $item['id'];
                    $item['stocks_por_sede'] = $stockByProduct[$productId] ?? [];
                    $item['ventas_por_sede'] = $ventasByProduct[$productId] ?? [];
                    return $item;
                });
            }

            $paginatedAnalysis = new \Illuminate\Pagination\LengthAwarePaginator(
                $slicedItems,
                $analysisItems->count(),
                $perPageSS,
                $pageSobreStock,
                ['path' => $request->url(), 'query' => $request->query(), 'pageName' => 'page']
            );

            // FASE 2: Calcular Dashboard Ejecutivo y Top Reportes
            $topInmovilizados = $analysisItems->filter(fn($i) => in_array($i['accion_recomendada'], ['Liquidar por falta de rotación', 'Detener compra por exceso']))
                ->sortByDesc('valor_inmovilizado')->take(100)->values();
            $topCompraUrgente = $analysisItems->filter(fn($i) => $i['accion_recomendada'] === 'Comprar urgente')
                ->sortByDesc('oportunidad_compra')->take(100)->values();
            $topRedistribucion = $analysisItems->filter(fn($i) => $i['accion_recomendada'] === 'Redistribuir')
                ->sortByDesc('cantidad_sugerida')->take(100)->values();

            $dashboardStats = [
                'total_analizados' => $analysisItems->count(),
                'valor_inmovilizado' => $analysisItems->filter(fn($i) => in_array($i['accion_recomendada'], ['Liquidar por falta de rotación', 'Detener compra por exceso']))->sum('valor_inmovilizado'),
                'count_compra_urgente' => $analysisItems->filter(fn($i) => $i['accion_recomendada'] === 'Comprar urgente')->count(),
                'count_redistribuir' => $analysisItems->filter(fn($i) => $i['accion_recomendada'] === 'Redistribuir')->count(),
                'count_saludables' => $analysisItems->filter(fn($i) => in_array($i['accion_recomendada'], ['Mantener', 'Revisar compra']))->count(),
            ];
            }
        } else {
            if ($needsPurchaseData || $needsCatalogFilters) {
            // Load all products (we can use the central sede JRZ or any)
            Profiler::start('ProductRepository::loadForSede (SQLite path)');
            $rawProducts = $this->products->loadForSede('JRZ');
            Profiler::stop('ProductRepository::loadForSede (SQLite path)');
            $allProducts = $rawProducts;

            $search = trim((string) $request->query('q', ''));
            $category = (string) $request->query('categoria', 'Ninguno');
            $proveedor = (string) $request->query('proveedor', 'Ninguno');
            $subcategoria = (string) $request->query('subcategoria', 'Ninguno');
            $statusFilter = (string) $request->query('status', 'Todos'); // Todos, Comprar, MalaDistribucion

            if ($search !== '' || $category !== 'Ninguno' || $proveedor !== 'Ninguno' || $subcategoria !== 'Ninguno') {
                $qLower = mb_strtolower($search);
                $rawProducts = $rawProducts->filter(function (array $row) use ($category, $proveedor, $subcategoria, $qLower) {
                    if ($category !== 'Ninguno' && ($row['categoria'] ?? '') !== $category) {
                        return false;
                    }
                    if ($proveedor !== 'Ninguno' && ($row['proveedor'] ?? '') !== $proveedor) {
                        return false;
                    }
                    if ($subcategoria !== 'Ninguno' && ($row['subcategoria'] ?? '') !== $subcategoria) {
                        return false;
                    }
                    if ($qLower === '') {
                        return true;
                    }
                    return str_contains(mb_strtolower((string) ($row['cod_centro'] ?? '')), $qLower)
                        || str_contains(mb_strtolower((string) ($row['producto'] ?? '')), $qLower);
                });
            }

            $items = collect();

            foreach ($rawProducts as $product) {
                $stocks = $product['stocks'] ?? [];
                $ventasInternas = $product['ventas_internas'] ?? [];

                $totalStock = array_sum($stocks);
                $totalDemand = 0;
                $sedeDemands = [];
                $shortages = [];
                $surpluses = [];

                foreach ($sedes as $sede) {
                    $stockVal = (int) ($stocks[$sede] ?? 0);
                    $salesVal = (float) ($ventasInternas[$sede] ?? 0);
                    $demandVal = ($salesVal / 60) * $tp;
                    $demandInt = (int) round($demandVal);

                    $totalDemand += $demandInt;
                    $sedeDemands[$sede] = $demandInt;

                    if ($stockVal < $demandInt) {
                        $shortages[$sede] = $demandInt - $stockVal;
                    } elseif ($stockVal > $demandInt) {
                        $surpluses[$sede] = $stockVal - $demandInt;
                    }
                }

                $necesitaCompra = $totalStock < $totalDemand;
                $malaDistribucion = !$necesitaCompra && count($shortages) > 0 && count($surpluses) > 0;

                if (!$necesitaCompra && !$malaDistribucion) {
                    continue;
                }

                if ($sedeDestinoFilter !== 'Todas') {
                    if (!isset($shortages[$sedeDestinoFilter]) || $shortages[$sedeDestinoFilter] <= 0) {
                        continue;
                    }
                }

                $status = $necesitaCompra ? 'COMPRAR' : 'MALA DISTRIBUCIÓN';

                if ($statusFilter === 'Comprar' && $status !== 'COMPRAR') {
                    continue;
                }
                if ($statusFilter === 'MalaDistribucion' && $status !== 'MALA DISTRIBUCIÓN') {
                    continue;
                }

                $items->push([
                    'cod_centro' => $product['cod_centro'],
                    'producto' => $product['producto'],
                    'categoria' => $product['categoria'] ?? '—',
                    'subcategoria' => $product['subcategoria'] ?? '—',
                    'total_stock' => $totalStock,
                    'total_demanda' => $totalDemand,
                    'status' => $status,
                    'shortages' => $shortages,
                    'surpluses' => $surpluses,
                    'stocks' => $stocks,
                    'demands' => $sedeDemands,
                    'ultimas_ventas' => $product['ultimas_ventas'] ?? [],
                    'ultimas_compras' => $product['ultimas_compras'] ?? [],
                ]);
            }

            // Paginate the collection manually for performance
            $page = (int) $request->query('page', 1);
            $perPage = 25;
            $paginatedItems = new \Illuminate\Pagination\LengthAwarePaginator(
                $items->slice(($page - 1) * $perPage, $perPage)->values(),
                $items->count(),
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );

            $productsToBuy = collect();
            foreach ($allProducts as $product) {
                $stocks = $product['stocks'] ?? [];
                $ventasInternas = $product['ventas_internas'] ?? [];
                $totalStock = array_sum($stocks);
                $totalDemand = 0;
                $pDemands = [];
                foreach ($sedes as $sede) {
                    $salesVal = (float) ($ventasInternas[$sede] ?? 0);
                    $demandVal = ($salesVal / 60) * $tp;
                    $demandInt = (int) round($demandVal);
                    $totalDemand += $demandInt;
                    $pDemands[$sede] = $demandInt;
                }
                if ($totalStock < $totalDemand) {
                    $productsToBuy->push([
                        'cod_centro' => $product['cod_centro'],
                        'producto' => $product['producto'],
                        'categoria' => $product['categoria'] ?? '—',
                        'subcategoria' => $product['subcategoria'] ?? '—',
                        'proveedor' => $product['proveedor'] ?: 'Sin Proveedor',
                        'total_stock' => $totalStock,
                        'total_demanda' => $totalDemand,
                        'faltante' => $totalDemand - $totalStock,
                        'stocks' => $stocks,
                        'demands' => $pDemands,
                    ]);
                }
            }

            $byProvider = $productsToBuy->groupBy('proveedor')->map(function ($items, $providerName) {
                return [
                    'proveedor' => $providerName,
                    'total_productos' => $items->count(),
                    'total_unidades' => $items->sum('faltante'),
                    'productos' => $items,
                ];
            })->sortByDesc('total_unidades')->values();

            $categorias = $allProducts->pluck('categoria')->filter()->unique()->sort()->values()->all();
            $proveedores = $allProducts->pluck('proveedor')->filter()->unique()->sort()->values()->all();

            $subcatMap = [];
            foreach ($allProducts as $p) {
                $cat = $p['categoria'] ?? '';
                $subcat = $p['subcategoria'] ?? '';
                if ($cat !== '' && $subcat !== '') {
                    $subcatMap[$cat][$subcat] = true;
                }
            }
            foreach ($subcatMap as $cat => $subcats) {
                $subcatMap[$cat] = array_keys($subcats);
                sort($subcatMap[$cat]);
            }
            }

            if ($needsAnalysis) {
            // ── Tab 3: Análisis de Inventario (Sobre Stock / Sin Rotación) ──
            $ssFilters = $this->filtrosSobrestock($request);

            Profiler::start('AnalisisInventarioService::getAnalysis');
            $analysisItems = $this->analisis->getAnalysis($ssFilters);
            Profiler::stop('AnalisisInventarioService::getAnalysis');

            [$analysisItems, $sortBy, $sortDir] = $this->ordenarSobrestock($analysisItems, $request);

            // Compute risk summaries BEFORE pagination
            $resumenRiesgo = $this->analisis->getResumenRiesgo($analysisItems);
            $resumenPorSede = $this->analisis->getResumenPorSede($analysisItems);

            // Paginate
            $pageSobreStock = (int) $request->query('page', $request->query('page_sobre_stock', 1));
            $perPageSS = 50;
            $paginatedAnalysis = new \Illuminate\Pagination\LengthAwarePaginator(
                $analysisItems->slice(($pageSobreStock - 1) * $perPageSS, $perPageSS)->values(),
                $analysisItems->count(),
                $perPageSS,
                $pageSobreStock,
                ['path' => $request->url(), 'query' => $request->query(), 'pageName' => 'page']
            );

            $dashboardStats = [
                'total_analizados' => $analysisItems->count(),
                'valor_inmovilizado' => 0,
                'count_compra_urgente' => 0,
                'count_redistribuir' => 0,
                'count_saludables' => 0,
            ];
            }
        }

        $publicitadosData = [];
        $advertisedProductIds = [];
        $puedeVerEquipoPublicidad = auth()->user()->canViewTeamPublicidad();
        $publicidadUsuarios = collect();
        $puedeMarcarMeta = auth()->user()->canAccess('meta');
        $metaSedesPorProducto = [];
        $sedesMetaDisponibles = [];
        if ($puedeMarcarMeta) {
            $metasService = app(\App\Services\MetaQuincenaService::class);
            $operables = $metasService->sedesOperables(auth()->user());
            foreach ($metasService->sedesMetaPorProducto() as $productoMetaId => $sedesMeta) {
                $visibles = array_values(array_intersect($sedesMeta, $operables));
                if ($visibles !== []) {
                    $metaSedesPorProducto[$productoMetaId] = $visibles;
                }
            }
            $sedesMetaDisponibles = array_values(array_intersect($metasService->sedesDisponibles(), $operables));
        }

        if (($needsPublicidad || $needsAnalysis) && config('database.default') === 'pgsql') {
            $authId = auth()->id();
            if ($needsPublicidad) {
            $publicitadosQuery = \Illuminate\Support\Facades\DB::connection('pgsql')
                ->table('publicidad_productos as pub')
                ->join('productos as p', 'pub.producto_id', '=', 'p.id')
                ->where(fn ($q) => $q->where('p.oculto', false)->orWhereNull('p.oculto'))
                ->leftJoin(
                    \Illuminate\Support\Facades\DB::raw('(SELECT producto_id, SUM(existencia) as total_stock FROM stock_actual GROUP BY producto_id) sa'),
                    'p.id', '=', 'sa.producto_id'
                )
                ->leftJoin(
                    \Illuminate\Support\Facades\DB::raw("(SELECT producto_id,
                        MAX(ultima_venta) as ultima_venta,
                        SUM(venta_promedio) as promedio_venta_total
                    FROM ventas_historicas GROUP BY producto_id) vh"),
                    'p.id', '=', 'vh.producto_id'
                )
                ->select([
                    'p.id',
                    'p.codigo',
                    'p.nombre',
                    'p.categoria',
                    'p.proveedor',
                    'pub.user_id',
                    'pub.fecha_publicidad',
                    'pub.ultima_venta_original',
                    \Illuminate\Support\Facades\DB::raw('COALESCE(sa.total_stock, 0) as total_stock'),
                    'vh.ultima_venta as ultima_venta_actual',
                    \Illuminate\Support\Facades\DB::raw("(
                        SELECT SUM(CAST(m.cantidad AS INTEGER)) 
                        FROM movimientos m 
                        WHERE m.producto_id = p.id 
                          AND m.tipo = 'AJUSTE' 
                          AND m.usuario = 'sistema_sync' 
                          AND m.created_at >= pub.fecha_publicidad
                    ) as cantidad_vendida_desde_pub"),
                ]);

            if (! $puedeVerEquipoPublicidad) {
                $publicitadosQuery->where('pub.user_id', $authId);
            }

            $publicitados = $publicitadosQuery
                ->orderBy('pub.fecha_publicidad', 'desc')
                ->get();

            $userNames = User::whereIn('id', $publicitados->pluck('user_id')->filter()->unique())
                ->pluck('name', 'id');

            if ($puedeVerEquipoPublicidad) {
                $publicidadUsuarios = User::query()
                    ->where(function ($q) use ($publicitados) {
                        $q->where('role', User::ROLE_MARKETING)
                            ->orWhereIn('id', $publicitados->pluck('user_id')->filter()->unique());
                    })
                    ->orderBy('name')
                    ->get(['id', 'name']);
            }

            foreach ($publicitados as $row) {
                $tuvoVentas = false;
                if ($row->ultima_venta_actual) {
                    $dateActual = \Carbon\Carbon::parse($row->ultima_venta_actual);
                    $datePub = \Carbon\Carbon::parse($row->fecha_publicidad);
                    if ($row->ultima_venta_original === null 
                        || $dateActual->gt(\Carbon\Carbon::parse($row->ultima_venta_original)) 
                        || $dateActual->greaterThanOrEqualTo($datePub->startOfDay())
                    ) {
                        $tuvoVentas = true;
                    }
                }
                
                $publicitadosData[] = [
                    'id' => $row->id,
                    'codigo' => $row->codigo,
                    'producto' => $row->nombre,
                    'categoria' => $row->categoria,
                    'proveedor' => $row->proveedor,
                    'total_stock' => (int)$row->total_stock,
                    'fecha_publicidad' => \Carbon\Carbon::parse($row->fecha_publicidad)->format('d/m/Y H:i'),
                    'fecha_publicidad_iso' => \Carbon\Carbon::parse($row->fecha_publicidad)->toDateString(),
                    'ultima_venta_original' => $row->ultima_venta_original ? \Carbon\Carbon::parse($row->ultima_venta_original)->format('d/m/Y') : 'Sin datos',
                    'ultima_venta_actual' => $row->ultima_venta_actual ? \Carbon\Carbon::parse($row->ultima_venta_actual)->format('d/m/Y') : 'Sin datos',
                    'tuvo_ventas' => $tuvoVentas,
                    'cantidad_vendida_desde_pub' => $row->cantidad_vendida_desde_pub ? (int) $row->cantidad_vendida_desde_pub : 0,
                    'user_id' => $row->user_id,
                    'usuario' => $userNames[$row->user_id] ?? 'Sin asignar',
                    'es_propia' => (int) $row->user_id === (int) $authId,
                ];
            }
            }

            $advertisedProductIds = \Illuminate\Support\Facades\DB::connection('pgsql')
                ->table('publicidad_productos')
                ->where('user_id', $authId)
                ->pluck('producto_id')
                ->toArray();
        }

        $qPedirDate = $request->query('q_pedir_date');
        $pedidosSolicitados = collect();
        $qPedirStats = [];
        $qPedirCount = 0;
        $qPedirCerrados = 0;
        if (Schema::hasTable('pedidos_solicitados')) {
            if ($needsQPedir) {
                $qPedirCerrados = $this->cerrarPedidosYaComprados($request->user()?->id);
            }
            $pendientes = PedidoSolicitado::query()->where('estado', 'pendiente');
            $qPedirCount = (int) (clone $pendientes)
                ->selectRaw('COUNT(DISTINCT producto) as aggregate')
                ->value('aggregate');
            if ($needsQPedir) {
            $query = PedidoSolicitado::query()->where('estado', 'pendiente');
            if ($qPedirDate) {
                $query->whereDate('created_at', $qPedirDate);
            }
            $pedidosSolicitados = $query
                ->selectRaw('producto, MAX(estado) as estado, MAX(codigo) as codigo, MAX(categoria) as categoria, MAX(producto_id) as producto_id, COUNT(*) as frecuencia, MAX(created_at) as created_at')
                ->groupBy('producto')
                ->orderByDesc('frecuencia')
                ->get();

            $stockByCodigo = $this->stockGlobalPorCodigos(
                $pedidosSolicitados->pluck('codigo')->filter()->unique()->values()->all()
            );
            $pedidosSolicitados = $pedidosSolicitados->map(function ($pedido) use ($stockByCodigo) {
                $codigo = strtoupper(trim((string) $pedido->codigo));
                $pedido->stock_global = (int) ($stockByCodigo[$codigo] ?? 0);
                $pedido->tiene_existencia = $pedido->stock_global > 0;

                return $pedido;
            });

            $stockFilter = $request->query('q_pedir_stock', 'todos');
            if ($stockFilter === 'con') {
                $pedidosSolicitados = $pedidosSolicitados->filter(fn ($p) => $p->tiene_existencia)->values();
            } elseif ($stockFilter === 'sin') {
                $pedidosSolicitados = $pedidosSolicitados->filter(fn ($p) => ! $p->tiene_existencia)->values();
            }

            $qPedirCount = $pedidosSolicitados->count();

            $qPedirStats['global'] = PedidoSolicitado::selectRaw('estado, COUNT(*) as count')->groupBy('estado')->pluck('count', 'estado')->toArray();
            $qPedirStats['categorias'] = PedidoSolicitado::selectRaw('categoria, estado, COUNT(*) as count')
                ->whereNotNull('categoria')
                ->groupBy('categoria', 'estado')
                ->get()
                ->groupBy('categoria')
                ->map(fn($items) => $items->pluck('count', 'estado')->toArray())
                ->toArray();
            }
        }

        Profiler::start('CompradorController::index Blade render');
        $viewResult = view('comprador.index', [
            'productos' => $paginatedItems,
            'sobreStock' => $paginatedAnalysis,
            'categorias' => $categorias,
            'proveedores' => $proveedores,
            'subcategoriasByCategoria' => $subcatMap,
            'byProvider' => $byProvider,
            'q' => $search,
            'tp' => $tp,
            'selectedCategoria' => $category,
            'selectedProveedor' => $proveedor,
            'selectedSubcategoria' => $subcategoria,
            'statusFilter' => $statusFilter,
            'sedeDestinoFilter' => $sedeDestinoFilter ?? 'Todas',
            'sortFirst' => $sortFirst,
            'dirFirst' => $dirFirst,
            'ssFilters' => $ssFilters,
            'ssSortBy' => $sortBy,
            'ssSortDir' => $sortDir,
            'resumenRiesgo' => $resumenRiesgo,
            'resumenPorSede' => $resumenPorSede,
            'sedes' => config('inventario.sedes_stock'),
            'sedeDisplay' => config('inventario.display'),
            'publicitadosData' => $publicitadosData,
            'advertisedProductIds' => $advertisedProductIds,
            'puedeVerEquipoPublicidad' => $puedeVerEquipoPublicidad,
            'publicidadUsuarios' => $publicidadUsuarios,
            'puedeMarcarMeta' => $puedeMarcarMeta,
            'metaSedesPorProducto' => $metaSedesPorProducto,
            'sedesMetaDisponibles' => $sedesMetaDisponibles,
            // FASE 2
            'topInmovilizados' => $topInmovilizados ?? collect(),
            'topCompraUrgente' => $topCompraUrgente ?? collect(),
            'topRedistribucion' => $topRedistribucion ?? collect(),
            'dashboardStats' => $dashboardStats ?? [],
            'analysisItems' => $analysisItems ?? collect(),
            'pedidosSolicitados' => $pedidosSolicitados,
            'qPedirStats' => $qPedirStats,
            'qPedirCount' => $qPedirCount,
            'qPedirCerrados' => $qPedirCerrados,
            'qPedirStockFilter' => $request->query('q_pedir_stock', 'todos'),
            'activeTab' => $activeTab,
        ]);
        Profiler::stop('CompradorController::index Blade render');
        Profiler::stop('CompradorController::index');
        return $viewResult;
    }

    /** Sobre Stock con productos en 0: activado por defecto para Marketing (para publicitarlos). */
    private function incluirSinStock(Request $request): bool
    {
        if ($request->has('ss_sin_stock')) {
            return $request->boolean('ss_sin_stock');
        }

        return (bool) $request->user()?->isMarketing();
    }

    private function filtrosSobrestock(Request $request): array
    {
        return [
            'categoria' => (string) $request->query('ss_categoria', 'Ninguno'),
            'subcategoria' => (string) $request->query('ss_subcategoria', 'Ninguno'),
            'proveedor' => (string) $request->query('ss_proveedor', 'Ninguno'),
            'sede' => (string) $request->query('ss_sede', 'Todas'),
            'rotacion_filter' => (string) $request->query('ss_rotacion', 'Todos'),
            'sobrestock_filter' => (string) $request->query('ss_sobrestock', 'Todos'),
            'estado_filter' => (string) $request->query('ss_estado', 'Todos'),
            'semaforo_filter' => (string) $request->query('ss_semaforo', 'Todos'),
            'min_dias_sin_venta' => $request->query('ss_min_dias'),
            'min_existencia' => $request->query('ss_min_stock'),
            'buscar' => $this->resolveBuscarFilter($request),
            'incluir_sin_stock' => $this->incluirSinStock($request),
        ];
    }

    /**
     * @return array{0: Collection, 1: string, 2: string}
     */
    private function ordenarSobrestock(Collection $items, Request $request): array
    {
        $sortBy = (string) $request->query('ss_sort', 'prioridad');
        $sortDir = (string) $request->query('ss_dir', 'desc');
        $validSorts = ['prioridad', 'dias_sin_venta', 'total_stock', 'meses_inventario', 'codigo', 'producto'];
        if (! in_array($sortBy, $validSorts, true)) {
            $sortBy = 'prioridad';
        }

        $items = $sortDir === 'asc'
            ? $items->sortBy($sortBy)->values()
            : $items->sortByDesc($sortBy)->values();

        return [$items, $sortBy, $sortDir];
    }

    private function resolveBuscarFilter(Request $request): string
    {
        $ssBuscar = trim((string) $request->query('ss_buscar', ''));
        if ($ssBuscar !== '') {
            return $ssBuscar;
        }

        return trim((string) $request->query('q', ''));
    }

    /**
     * Si la última compra del producto cae desde 7 días antes de la solicitud
     * (o después), la marca como comprada con el proveedor del catálogo y esa fecha.
     */
    private function cerrarPedidosYaComprados(?int $userId): int
    {
        if (config('database.default') !== 'pgsql') {
            return 0;
        }

        $grupos = PedidoSolicitado::query()
            ->where('estado', 'pendiente')
            ->selectRaw('producto, MAX(codigo) as codigo, MAX(producto_id) as producto_id, MAX(created_at) as ultima_solicitud')
            ->groupBy('producto')
            ->get();

        if ($grupos->isEmpty()) {
            return 0;
        }

        $ids = $grupos->pluck('producto_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $codigos = $grupos->pluck('codigo')->filter()->map(fn ($c) => strtoupper(trim((string) $c)))->filter(fn ($c) => $c !== '' && $c !== 'MANUAL')->unique()->values()->all();
        if ($ids === [] && $codigos === []) {
            return 0;
        }

        $compras = DB::connection('pgsql')
            ->table('inventario_v2.productos as p')
            ->leftJoin(DB::raw("(
                SELECT producto_id,
                    MAX(ultima_compra) FILTER (
                        WHERE ultima_compra >= DATE '1990-01-01'
                          AND ultima_compra <= CURRENT_DATE + 1
                    ) AS ultima_compra
                FROM inventario_v2.ventas_historicas
                GROUP BY producto_id
            ) as vh"), 'vh.producto_id', '=', 'p.id')
            ->where(function ($query) use ($ids, $codigos) {
                if ($ids !== []) {
                    $query->whereIn('p.id', $ids);
                }
                if ($codigos !== []) {
                    $method = $ids !== [] ? 'orWhereIn' : 'whereIn';
                    $query->{$method}(DB::raw('UPPER(TRIM(p.codigo))'), $codigos);
                }
            })
            ->get(['p.id', 'p.codigo', 'p.proveedor', 'vh.ultima_compra']);

        $porId = [];
        $porCodigo = [];
        foreach ($compras as $row) {
            if (! $row->ultima_compra) {
                continue;
            }
            $porId[(int) $row->id] = $row;
            $porCodigo[strtoupper(trim((string) $row->codigo))] = $row;
        }

        $cerrados = 0;
        foreach ($grupos as $grupo) {
            $codigo = strtoupper(trim((string) $grupo->codigo));
            $info = $porId[(int) $grupo->producto_id] ?? $porCodigo[$codigo] ?? null;
            if (! $info || ! $info->ultima_compra) {
                continue;
            }

            $compraDia = substr((string) $info->ultima_compra, 0, 10);
            $desde = \Carbon\Carbon::parse($grupo->ultima_solicitud)->subDays(7)->toDateString();
            // Compra desde 7 días antes del pedido (incluida esa semana) o después.
            if ($compraDia < $desde) {
                continue;
            }

            $proveedor = trim((string) ($info->proveedor ?? ''));
            if ($proveedor === '') {
                continue;
            }

            $updated = PedidoSolicitado::query()
                ->where('producto', $grupo->producto)
                ->where('estado', 'pendiente')
                ->update([
                    'estado' => 'comprado',
                    'compra_proveedor' => mb_substr($proveedor, 0, 255),
                    'fecha_compra' => $compraDia,
                    'fecha_despacho_estimada' => null,
                    'atendido_at' => now(),
                    'atendido_por' => $userId,
                ]);
            if ($updated > 0) {
                $cerrados++;
            }
        }

        return $cerrados;
    }

    /**
     * Stock global (suma de sedes) indexado por código de producto en mayúsculas.
     *
     * @param  list<string>  $codigos
     * @return array<string, int>
     */
    private function stockGlobalPorCodigos(array $codigos): array
    {
        $codigos = array_values(array_unique(array_filter(array_map(
            static fn ($c) => strtoupper(trim((string) $c)),
            $codigos
        ), static fn ($c) => $c !== '')));

        if ($codigos === []) {
            return [];
        }

        try {
            if (config('database.default') === 'pgsql') {
                $rows = DB::connection('pgsql')
                    ->table('inventario_v2.productos as p')
                    ->leftJoin('inventario_v2.stock_actual as sa', 'p.id', '=', 'sa.producto_id')
                    ->whereIn(DB::raw('UPPER(TRIM(p.codigo))'), $codigos)
                    ->groupBy(DB::raw('UPPER(TRIM(p.codigo))'))
                    ->selectRaw('UPPER(TRIM(p.codigo)) as codigo')
                    ->selectRaw('COALESCE(SUM(sa.existencia), 0) as stock')
                    ->get();
            } elseif (Schema::hasTable('stock_actual') && Schema::hasTable('productos')) {
                $rows = DB::table('productos as p')
                    ->leftJoin('stock_actual as sa', 'p.id', '=', 'sa.producto_id')
                    ->whereIn(DB::raw('UPPER(TRIM(p.codigo))'), $codigos)
                    ->groupBy(DB::raw('UPPER(TRIM(p.codigo))'))
                    ->selectRaw('UPPER(TRIM(p.codigo)) as codigo')
                    ->selectRaw('COALESCE(SUM(sa.existencia), 0) as stock')
                    ->get();
            } else {
                return [];
            }
        } catch (\Throwable $e) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->codigo] = (int) $row->stock;
        }

        return $out;
    }

    private function comprasTabKey(string $activeTab, Request $request): string
    {
        if ($activeTab === 'productos') {
            return (string) $request->query('status') === 'Comprar' ? 'necesidad' : 'distribucion';
        }

        return $activeTab;
    }

    private function denyUnlessComprasTab(string $tab): void
    {
        $user = request()->user();
        if (! $user || ! $user->canAccessComprasTab($tab)) {
            abort(403, 'Acceso denegado. Permisos insuficientes.');
        }
    }

    private function resolveActiveTab(Request $request): string
    {
        $user = $request->user();
        $tab = (string) $request->query('tab', '');
        $allowed = ['productos', 'proveedores', 'sobrestock', 'qpedir', 'publicidad'];
        if (in_array($tab, $allowed, true)) {
            $key = $this->comprasTabKey($tab, $request);
            if (! $user || $user->canAccessComprasTab($key)) {
                return $tab;
            }
        }

        if ($request->filled('q_pedir_date') && (! $user || $user->canAccessComprasTab('qpedir'))) {
            return 'qpedir';
        }

        if (
            ($request->has('ss_categoria') || $request->filled('ss_buscar') || $request->has('ss_sort'))
            && (! $user || $user->canAccessComprasTab('sobrestock'))
        ) {
            return 'sobrestock';
        }

        if ($user) {
            $params = $user->defaultComprasRouteParams();
            if (($params['tab'] ?? '') !== '') {
                return $params['tab'];
            }
        }

        if ($user && method_exists($user, 'isMarketing') && $user->isMarketing()) {
            return 'sobrestock';
        }

        return 'productos';
    }

    /**
     * Export products at or below the selected stock, calculated from invoice details.
     */
    public function exportInventoryBreak(Request $request): StreamedResponse|RedirectResponse
    {
        $this->denyUnlessComprasTab('sobrestock');
        $branches = config('inventario.sedes_stock', []);
        $data = $request->validate([
            'stock_minimo' => ['required', 'integer', 'min:0', 'max:1000000'],
            'dias' => ['required', 'integer', 'min:1', 'max:365'],
            'sede' => ['nullable', 'string', Rule::in($branches)],
        ]);

        if (config('database.default') !== 'pgsql' || ! Schema::hasTable('ventas_detalle')) {
            return back()->withErrors([
                'quiebre' => 'El reporte requiere la base PostgreSQL y el detalle de facturas sincronizado.',
            ]);
        }

        $minimumStock = (int) $data['stock_minimo'];
        $days = (int) $data['dias'];
        $branch = isset($data['sede']) && $data['sede'] !== '' ? $data['sede'] : null;
        $rows = $this->inventoryBreakReport->generate($minimumStock, $days, $branch);
        $filename = 'quiebre_inventario_' . date('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                'Código',
                'Producto',
                'Sede',
                'Stock actual',
                'Total vendido',
            ], ';');

            foreach ($rows as $row) {
                fputcsv($output, [
                    $row['codigo'],
                    $row['producto'],
                    config('inventario.display.' . $row['sede'], $row['sede']),
                    $row['stock_actual'],
                    $row['total_vendido'],
                ], ';');
            }

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Notify the supervisor(s) of a sede about a poor product distribution.
     */
    public function notifyRedistribution(Request $request): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $this->denyUnlessComprasTab('distribucion');
        $data = $request->validate([
            'codigo' => ['required', 'string'],
            'producto' => ['required', 'string'],
            'sede_destino' => ['required', 'string'],
            'sede_origen' => ['required', 'string'],
            'cantidad' => ['required', 'integer', 'min:1'],
        ]);

        $destSede = strtoupper($data['sede_destino']);
        $origSede = strtoupper($data['sede_origen']);

        // Find supervisors or users assigned to that target sede
        $receivers = User::where('sede', $destSede)->get();

        if ($receivers->isEmpty()) {
            // Fallback to all supervisors if no specific sede user is found
            $receivers = User::where('role', User::ROLE_SUPERVISOR)->get();
        }

        if ($receivers->isEmpty()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'errors' => ['notify' => ['No se encontraron usuarios o supervisores asignados a la sede ' . $destSede . ' para notificar.']]
                ], 422);
            }
            return back()->withErrors(['notify' => 'No se encontraron usuarios o supervisores asignados a la sede ' . $destSede . ' para notificar.']);
        }

        $message = sprintf(
            'Alerta de Redistribución: El producto "%s" (%s) tiene desabasto en la sede %s. Se sugiere realizar un traslado de %d unidades desde la sede %s, la cual cuenta con excedentes.',
            $data['producto'],
            $data['codigo'],
            $destSede,
            $data['cantidad'],
            $origSede
        );

        foreach ($receivers as $receiver) {
            Notification::create([
                'sender_id' => $request->user()->id,
                'receiver_id' => $receiver->id,
                'message' => $message,
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Notificación de redistribución enviada con éxito al personal de la sede ' . $destSede . '.'
            ]);
        }

        return back()->with('status', 'Notificación de redistribución enviada con éxito al personal de la sede ' . $destSede . '.');
    }

    /**
     * Export the filtered products list as CSV/Excel.
     */
    public function export(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $user = $request->user();
        if (
            ! $user
            || (
                ! $user->canAccessComprasTab('distribucion')
                && ! $user->canAccessComprasTab('necesidad')
                && ! $user->canAccessComprasTab('proveedores')
            )
        ) {
            abort(403, 'Acceso denegado. Permisos insuficientes.');
        }
        $tp = (float) $request->query('tp', 60);
        $tv = (float) config('inventario.tiempo_venta_sede', 15);
        $sedes = config('inventario.sedes_stock');

        // Load all products
        $rawProducts = $this->products->loadForSede('JRZ');

        $search = trim((string) $request->query('q', ''));
        $category = (string) $request->query('categoria', 'Ninguno');
        $proveedor = (string) $request->query('proveedor', 'Ninguno');
        $subcategoria = (string) $request->query('subcategoria', 'Ninguno');
        $statusFilter = (string) $request->query('status', 'Todos');

        if ($search !== '' || $category !== 'Ninguno' || $proveedor !== 'Ninguno' || $subcategoria !== 'Ninguno') {
            $qLower = mb_strtolower($search);
            $rawProducts = $rawProducts->filter(function (array $row) use ($category, $proveedor, $subcategoria, $qLower) {
                if ($category !== 'Ninguno' && ($row['categoria'] ?? '') !== $category) {
                    return false;
                }
                if ($proveedor !== 'Ninguno' && ($row['proveedor'] ?? '') !== $proveedor) {
                    return false;
                }
                if ($subcategoria !== 'Ninguno' && ($row['subcategoria'] ?? '') !== $subcategoria) {
                    return false;
                }
                if ($qLower === '') {
                    return true;
                }
                return str_contains(mb_strtolower((string) ($row['cod_centro'] ?? '')), $qLower)
                    || str_contains(mb_strtolower((string) ($row['producto'] ?? '')), $qLower);
            });
        }

        $items = collect();

        foreach ($rawProducts as $product) {
            $stocks = $product['stocks'] ?? [];
            $ventasInternas = $product['ventas_internas'] ?? [];

            $totalStock = array_sum($stocks);
            $totalDemand = 0;
            $shortages = [];
            $surpluses = [];

            foreach ($sedes as $sede) {
                $stockVal = (int) ($stocks[$sede] ?? 0);
                $salesVal = (float) ($ventasInternas[$sede] ?? 0);
                $demandVal = ($salesVal / 60) * $tp;
                $demandInt = (int) round($demandVal);

                $totalDemand += $demandInt;

                if ($stockVal < $demandInt) {
                    $shortages[$sede] = $demandInt - $stockVal;
                } elseif ($stockVal > $demandInt) {
                    $surpluses[$sede] = $stockVal - $demandInt;
                }
            }

            $necesitaCompra = $totalStock < $totalDemand;
            $malaDistribucion = !$necesitaCompra && count($shortages) > 0 && count($surpluses) > 0;

            if (!$necesitaCompra && !$malaDistribucion) {
                continue;
            }

            $status = $necesitaCompra ? 'COMPRAR' : 'MALA DISTRIBUCIÓN';

            if ($statusFilter === 'Comprar' && $status !== 'COMPRAR') {
                continue;
            }
            if ($statusFilter === 'MalaDistribucion' && $status !== 'MALA DISTRIBUCIÓN') {
                continue;
            }

            // Suggestions string builder
            $detallesStr = '';
            if ($necesitaCompra) {
                $detallesStr = 'Faltan ' . ($totalDemand - $totalStock) . ' unidades globalmente.';
            } else {
                // SUGGESTED TRANSFERS
                $redistributions = [];
                reset($surpluses);
                reset($shortages);
                $tempSurpluses = $surpluses;
                $tempShortages = $shortages;

                foreach ($tempShortages as $destSede => $needed) {
                    foreach ($tempSurpluses as $origSede => $available) {
                        if ($needed <= 0 || $available <= 0) continue;
                        $transferAmt = min($needed, $available);
                        $redistributions[] = "Mover {$transferAmt} de {$origSede} a {$destSede}";
                        $needed -= $transferAmt;
                        $tempSurpluses[$origSede] -= $transferAmt;
                    }
                }
                $detallesStr = implode(' | ', $redistributions);
            }

            $items->push([
                'cod_centro' => $product['cod_centro'],
                'producto' => $product['producto'],
                'categoria' => $product['categoria'] ?? '—',
                'subcategoria' => $product['subcategoria'] ?? '—',
                'total_stock' => $totalStock,
                'total_demanda' => $totalDemand,
                'status' => $status,
                'detalles' => $detallesStr,
            ]);
        }

        // Generate CSV output with BOM (for Excel Spanish accent support)
        $out = "\ufeff";
        $out .= "Código;Producto;Categoría;Subcategoría;Stock Global;Demanda Global;Estado;Detalles / Sugerencias\n";

        foreach ($items as $item) {
            $prodEscaped = str_replace(';', ',', $item['producto']);
            $catEscaped = str_replace(';', ',', $item['categoria']);
            $subcatEscaped = str_replace(';', ',', $item['subcategoria']);
            $detailsEscaped = str_replace(';', ',', $item['detalles']);

            $out .= sprintf(
                "%s;%s;%s;%s;%d;%d;%s;%s\n",
                $item['cod_centro'],
                $prodEscaped,
                $catEscaped,
                $subcatEscaped,
                $item['total_stock'],
                $item['total_demanda'],
                $item['status'],
                $detailsEscaped
            );
        }

        $filename = 'compras_global_' . date('Y-m-d_His') . '.csv';

        return response($out, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /**
     * Excel con todos los productos del análisis de sobrestock que cumplen los filtros (no solo la página visible).
     */
    public function exportSobrestock(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->denyUnlessComprasTab('sobrestock');
        @ini_set('memory_limit', '1536M');

        $items = collect();
        if (config('database.default') === 'pgsql') {
            [$items] = $this->ordenarSobrestock($this->analisis->getAnalysis($this->filtrosSobrestock($request)), $request);
        }

        $sedes = config('inventario.sedes_stock', []);
        $display = config('inventario.display', []);

        $stockPorProducto = [];
        foreach ($items->pluck('id')->chunk(2000) as $ids) {
            $filas = DB::connection('pgsql')
                ->table('stock_actual')
                ->whereIn('producto_id', $ids->all())
                ->get(['producto_id', 'sede', 'existencia']);
            foreach ($filas as $fila) {
                $stockPorProducto[(int) $fila->producto_id][$fila->sede] = (int) $fila->existencia;
            }
        }

        $semaforos = ['verde' => 'Verde', 'amarillo' => 'Amarillo', 'naranja' => 'Naranja', 'rojo' => 'Rojo'];
        $encabezado = ['Semáforo', 'Código', 'Producto', 'Proveedor', 'Categoría', 'Subcategoría', 'Stock total'];
        foreach ($sedes as $sede) {
            $encabezado[] = 'Stock '.($display[$sede] ?? $sede);
        }
        array_push(
            $encabezado,
            'Costo unit.', 'Cant. compra', 'Costo en tienda', 'Días sin venta', 'Rotación', 'Meses inv',
            'Sobrestock', 'Acción recomendada', 'Valor inmovilizado', 'Últ. venta', 'Últ. compra'
        );

        $filas = [$encabezado];
        foreach ($items as $item) {
            $fila = [
                $semaforos[$item['semaforo']] ?? '',
                (string) $item['codigo'],
                (string) $item['producto'],
                (string) $item['proveedor'],
                (string) $item['categoria'],
                (string) $item['subcategoria'],
                (int) $item['total_stock'],
            ];
            foreach ($sedes as $sede) {
                $fila[] = $stockPorProducto[$item['id']][$sede] ?? 0;
            }
            $meses = $item['meses_inventario'];
            array_push(
                $fila,
                round((float) $item['ultimo_costo_compra'], 2),
                (int) $item['ultima_cantidad_compra'],
                round((float) $item['precio_unidad'], 2),
                $item['dias_sin_venta'] >= 999 ? '' : (int) $item['dias_sin_venta'],
                (string) $item['rotacion'],
                $meses !== null && $meses < 999 ? (float) $meses : '∞',
                (string) $item['sobrestock'],
                (string) $item['accion_recomendada'],
                round((float) $item['valor_inmovilizado'], 2),
                $item['ultima_venta'] ?? '',
                $item['ultima_compra'] ?? '',
            );
            $filas[] = $fila;
        }
        if (count($filas) === 1) {
            $filas[] = ['Sin productos con los filtros seleccionados'];
        }

        $nombre = 'analisis_inventario_'.now()->format('Y-m-d_His').'.xlsx';

        return response(\App\Support\SimpleXlsxWriter::toString(['Análisis inventario' => $filas]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
        ]);
    }

    /**
     * Toggle advertising status on a product.
     */
    public function togglePublicidad(Request $request): \Illuminate\Http\JsonResponse
    {
        $this->denyUnlessComprasTab('publicidad');
        $data = $request->validate([
            'producto_id' => ['required', 'integer'],
            'fecha_publicidad' => ['nullable', 'date'],
        ]);
        
        $productoId = $data['producto_id'];
        
        if (config('database.default') !== 'pgsql') {
            return response()->json([
                'success' => true,
                'status' => 'removed',
                'message' => 'Campaña de publicidad no disponible en SQLite.'
            ]);
        }
        
        $userId = auth()->id();
        $user = auth()->user();
        
        $exists = \Illuminate\Support\Facades\DB::connection('pgsql')
            ->table('publicidad_productos')
            ->where('producto_id', $productoId)
            ->when(! $user->isAdmin(), fn ($q) => $q->where('user_id', $userId))
            ->first();
            
        if ($exists) {
            $delete = \Illuminate\Support\Facades\DB::connection('pgsql')
                ->table('publicidad_productos')
                ->where('producto_id', $productoId);
            if (! $user->isAdmin()) {
                $delete->where('user_id', $userId);
            }
            $delete->delete();
                
            return response()->json([
                'success' => true,
                'status' => 'removed',
                'message' => 'Producto retirado de la campaña de publicidad.'
            ]);
        }

        $alreadyTaken = \Illuminate\Support\Facades\DB::connection('pgsql')
            ->table('publicidad_productos')
            ->where('producto_id', $productoId)
            ->first();

        if ($alreadyTaken) {
            return response()->json([
                'success' => false,
                'status' => 'taken',
                'message' => 'Este producto ya está en campaña de otro usuario.',
            ], 409);
        }

        $lastSaleRow = \Illuminate\Support\Facades\DB::connection('pgsql')
            ->table('ventas_historicas')
            ->where('producto_id', $productoId)
            ->select(\Illuminate\Support\Facades\DB::raw('MAX(ultima_venta) as ultima_venta'))
            ->first();
        
        $lastSaleDate = $lastSaleRow ? $lastSaleRow->ultima_venta : null;
        $fechaPublicidad = isset($data['fecha_publicidad']) ? \Carbon\Carbon::parse($data['fecha_publicidad']) : now();
        
        \Illuminate\Support\Facades\DB::connection('pgsql')
            ->table('publicidad_productos')
            ->insert([
                'producto_id' => $productoId,
                'user_id' => $userId,
                'fecha_publicidad' => $fechaPublicidad,
                'ultima_venta_original' => $lastSaleDate,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            
        return response()->json([
            'success' => true,
            'status' => 'added',
            'message' => 'Producto marcado para campaña de publicidad con éxito.'
        ]);
    }

    /**
     * Marca varios productos en campaña con la misma fecha (líneas publicadas el mismo día).
     */
    public function publicitarVarios(Request $request): \Illuminate\Http\JsonResponse
    {
        $this->denyUnlessComprasTab('publicidad');
        $data = $request->validate([
            'producto_ids' => ['required', 'array', 'min:1', 'max:500'],
            'producto_ids.*' => ['integer'],
            'fecha_publicidad' => ['nullable', 'date'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['producto_ids'])));

        if (config('database.default') !== 'pgsql') {
            return response()->json([
                'success' => true,
                'added' => [],
                'skipped' => $ids,
                'message' => 'Campaña de publicidad no disponible en SQLite.',
            ]);
        }

        $db = \Illuminate\Support\Facades\DB::connection('pgsql');

        $yaEnCampana = $db->table('publicidad_productos')
            ->whereIn('producto_id', $ids)
            ->pluck('producto_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $nuevos = array_values(array_diff($ids, $yaEnCampana));

        if ($nuevos === []) {
            return response()->json([
                'success' => true,
                'added' => [],
                'skipped' => $ids,
                'message' => 'Todos los productos seleccionados ya estaban en campaña.',
            ]);
        }

        $ultimasVentas = $db->table('ventas_historicas')
            ->whereIn('producto_id', $nuevos)
            ->groupBy('producto_id')
            ->select('producto_id', \Illuminate\Support\Facades\DB::raw('MAX(ultima_venta) as ultima_venta'))
            ->pluck('ultima_venta', 'producto_id');

        $fechaPublicidad = isset($data['fecha_publicidad']) ? \Carbon\Carbon::parse($data['fecha_publicidad']) : now();
        $userId = auth()->id();
        $now = now();

        $rows = array_map(fn (int $id) => [
            'producto_id' => $id,
            'user_id' => $userId,
            'fecha_publicidad' => $fechaPublicidad,
            'ultima_venta_original' => $ultimasVentas[$id] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $nuevos);

        $db->table('publicidad_productos')->insertOrIgnore($rows);

        $agregados = $db->table('publicidad_productos')
            ->whereIn('producto_id', $nuevos)
            ->where('user_id', $userId)
            ->pluck('producto_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $omitidos = array_values(array_diff($ids, $agregados));

        $mensaje = count($agregados) . ' producto(s) marcados en campaña.';
        if ($omitidos !== []) {
            $mensaje .= ' ' . count($omitidos) . ' ya estaban en campaña y se omitieron.';
        }

        return response()->json([
            'success' => true,
            'added' => $agregados,
            'skipped' => $omitidos,
            'message' => $mensaje,
        ]);
    }

    public function toggleExclusion(Request $request, $id)
    {
        $user = $request->user();
        if (
            ! $user
            || (
                ! $user->canAccessComprasTab('distribucion')
                && ! $user->canAccessComprasTab('necesidad')
            )
        ) {
            abort(403, 'Acceso denegado. Permisos insuficientes.');
        }
        $current = \Illuminate\Support\Facades\DB::connection('pgsql')
            ->table('inventario_v2.productos')
            ->where('id', $id)
            ->value('excluir_compras');

        \Illuminate\Support\Facades\DB::connection('pgsql')
            ->table('inventario_v2.productos')
            ->where('id', $id)
            ->update(['excluir_compras' => !$current]);

        return response()->json(['status' => 'success', 'excluido' => !$current]);
    }
}
