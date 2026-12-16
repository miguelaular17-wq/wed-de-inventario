<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\V2\Producto;
use App\Services\ProductoEdicionService;
use App\Services\ProductoImagenStorage;
use App\Services\ProductoLoteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function __construct(
        private ProductoEdicionService $ediciones,
        private ProductoLoteService $lotes,
    ) {
    }

    public function index(Request $request)
    {
        $sedes = config('inventario.sedes_stock');
        $sede = strtoupper($request->query('sede', $sedes[0] ?? ''));
        $search = $request->query('buscar', '');
        $filtroOculto = (string) $request->query('oculto', ''); // '' = visibles, '1' = ocultos, 'todos' = ambos
        $todas = $sede === 'TODAS'; // stock sumado de todas las sedes

        $perPage = 50;
        $page = \Illuminate\Pagination\Paginator::resolveCurrentPage() ?: 1;

        if (config('database.default') === 'pgsql') {
            $query = DB::connection('pgsql')->table('inventario_v2.productos as p')
                ->where('p.activo', true);

            // Filtro oculto: '' = solo visibles (default), '1' = solo ocultos (flag global, no por sede)
            if ($filtroOculto === '1') {
                $query->where('p.oculto', true);
            } elseif ($filtroOculto !== 'todos') {
                $query->where(fn ($q) => $q->where('p.oculto', false)->orWhereNull('p.oculto'));
            }

            if ($search) {
                $query->where(function($q) use ($search) {
                    $q->where('p.codigo', 'ilike', '%' . $search . '%')
                      ->orWhere('p.nombre', 'ilike', '%' . $search . '%');
                });
            }

            // Subqueries to fetch stock and dates for the specific sede
            if ($todas) {
                // Todas las sedes: stock sumado (con el detalle por sede) y fechas más recientes.
                $stockAgg = DB::connection('pgsql')->table('inventario_v2.stock_actual')
                    ->selectRaw('producto_id, SUM(existencia) as existencia, json_object_agg(sede, existencia) as por_sede')
                    ->groupBy('producto_id');
                $ventasAgg = DB::connection('pgsql')->table('inventario_v2.ventas_historicas')
                    ->selectRaw('producto_id, MAX(ultima_venta) as ultima_venta, MAX(ultima_compra) as ultima_compra')
                    ->groupBy('producto_id');
                $query->leftJoinSub($stockAgg, 'sa', 'p.id', '=', 'sa.producto_id');
                $query->leftJoinSub($ventasAgg, 'vh', 'p.id', '=', 'vh.producto_id');
            } else {
                $query->leftJoin('inventario_v2.stock_actual as sa', function($join) use ($sede) {
                    $join->on('p.id', '=', 'sa.producto_id')
                         ->where('sa.sede', '=', $sede);
                });
                $query->leftJoin('inventario_v2.ventas_historicas as vh', function($join) use ($sede) {
                    $join->on('p.id', '=', 'vh.producto_id')
                         ->where('vh.sede', '=', $sede);
                });
            }

            $total = $query->count();

            $query->select([
                'p.id', 'p.codigo', 'p.nombre as producto', 'p.categoria', 'p.proveedor', 'p.oculto',
                'sa.existencia as stock',
                'vh.ultima_venta', 'vh.ultima_compra',
            ]);
            if ($todas) {
                $query->addSelect('sa.por_sede');
            }
            $query->orderBy('p.nombre');
            
            \Illuminate\Support\Facades\Log::info('ProductController Index Query', [
                'filtroOculto' => $filtroOculto,
                'total' => $total,
                'sql' => $query->toSql(),
                'bindings' => $query->getBindings()
            ]);

            $items = $query->forPage($page, $perPage)->get();
            
            // Convert to Collection + aplicar ediciones manuales (prioridad sobre sync)
            $items = $this->ediciones->aplicarAColeccion(
                collect($items)->map(function ($item) {
                    $item = (array) $item;
                    if (array_key_exists('por_sede', $item)) {
                        $item['stock_sedes'] = $this->detalleSedes($item['por_sede']);
                        unset($item['por_sede']);
                    }

                    return $item;
                })
            );
        } else {
            // SQLite fallback
            $query = Product::query()->with(['sedeMetrics' => function($q) use ($sede) {
                $q->where('sede', $sede);
            }]);

            if ($search) {
                $query->where(function($q) use ($search) {
                    $q->where('cod_centro', 'like', '%' . $search . '%')
                      ->orWhere('producto', 'like', '%' . $search . '%');
                });
            }

            $total = $query->count();
            $query->orderBy('producto');
            
            $items = $query->forPage($page, $perPage)->get()->map(function($product) {
                $metric = $product->sedeMetrics->first();
                return [
                    'id' => $product->id,
                    'codigo' => $product->cod_centro,
                    'producto' => $product->producto,
                    'categoria' => $product->categoria,
                    'proveedor' => $product->proveedor,
                    'stock' => $metric ? $metric->existencia : 0,
                    'ultima_venta' => $metric ? $metric->ultima_venta : null,
                    'ultima_compra' => null, // Not tracked in old sqlite model
                    'venta_promedio' => 0,
                    'ventas_60d' => 0,
                ];
            });
        }

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        if (config('database.default') === 'pgsql') {
            $categoriasTree = DB::connection('pgsql')->table('inventario_v2.productos')
                ->select('categoria', 'subcategoria')
                ->where('activo', true)
                ->where(fn ($q) => $q->where('oculto', false)->orWhereNull('oculto'))
                ->whereNotNull('categoria')
                ->where('categoria', '!=', '')
                ->distinct()
                ->get()
                ->groupBy('categoria')
                ->map(function ($items) {
                    return $items->pluck('subcategoria')->filter(function ($val) { return $val !== null && $val !== ''; })->values()->toArray();
                })->toArray();
        } else {
            $categoriasTree = Product::whereNotNull('categoria')->where('categoria', '!=', '')->distinct()->pluck('categoria')
                ->mapWithKeys(function ($cat) {
                    return [$cat => []];
                })->toArray();
        }

        return view('admin.productos.index', [
            'rows'             => $paginator,
            'search'           => $search,
            'sede'             => $sede,
            'sedes'            => $sedes,
            'sedeSeleccionada' => $sede,
            'buscar'           => $search,
            'categoriasTree'   => $categoriasTree,
            'filtroOculto'     => $filtroOculto,
        ]);
    }

    /**
     * Detalle de stock por sede para el modal (solo sedes con existencia, de mayor a menor).
     *
     * @return list<array{sede:string,stock:int}>
     */
    private function detalleSedes(mixed $json): array
    {
        $mapa = is_string($json) ? (json_decode($json, true) ?: []) : [];
        $out = [];
        foreach ($mapa as $sede => $existencia) {
            if ((float) $existencia > 0) {
                $out[] = ['sede' => (string) config('inventario.display.'.$sede, $sede), 'stock' => (int) round((float) $existencia)];
            }
        }
        usort($out, fn ($a, $b) => $b['stock'] <=> $a['stock']);

        return $out;
    }

    public function show(Request $request, int $id): View|RedirectResponse
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->route('admin.productos.index')->with('error', 'Producto no disponible.');
        }

        $producto = Producto::query()->find($id);
        if (! $producto) {
            return redirect()->route('admin.productos.index')->with('error', 'Producto no encontrado.');
        }

        $sede = strtoupper((string) $request->query('sede', config('inventario.sedes_stock')[0] ?? ''));
        $efectivo = $this->ediciones->efectivo($producto);
        $stocks = DB::connection('pgsql')->table('inventario_v2.stock_actual')
            ->where('producto_id', $producto->id)
            ->orderBy('sede')
            ->get(['sede', 'existencia']);

        $existenciaSede = (int) ($stocks->firstWhere('sede', $sede)?->existencia ?? 0);
        $loteConfig = $this->lotes->config($producto->id, $sede);
        $cantidadPorLote = (int) ($loteConfig?->cantidad_por_lote ?: ($efectivo['lote_inicial'] ?? 0));
        $lotesGuardados = $this->lotes->lotes($producto->id, $sede);
        $lotesPrevistos = $cantidadPorLote > 0
            ? $this->lotes->calcularLotes($existenciaSede, $cantidadPorLote)
            : [];

        return view('admin.productos.show', [
            'producto' => $producto,
            'efectivo' => $efectivo,
            'sede' => $sede,
            'sedes' => config('inventario.sedes_stock'),
            'stocks' => $stocks,
            'editando' => $request->boolean('editar'),
            'lotesDisponibles' => $this->lotes->tablasListas(),
            'existenciaSede' => $existenciaSede,
            'cantidadPorLote' => $cantidadPorLote,
            'lotesGuardados' => $lotesGuardados,
            'lotesPrevistos' => $lotesPrevistos,
        ]);
    }

    public function guardarLotes(Request $request, int $id): RedirectResponse
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->route('admin.productos.index')->with('error', 'Producto no disponible.');
        }

        $producto = Producto::query()->find($id);
        if (! $producto) {
            return redirect()->route('admin.productos.index')->with('error', 'Producto no encontrado.');
        }

        $data = $request->validate([
            'sede' => ['required', 'string', 'max:32'],
            'cantidad_por_lote' => ['required', 'integer', 'min:1', 'max:100000'],
            'lotes' => ['nullable', 'array'],
            'lotes.*.numero' => ['required', 'integer', 'min:1'],
            'lotes.*.fecha_vencimiento' => ['required', 'date'],
            'lotes.*.notas' => ['nullable', 'string', 'max:500'],
        ]);

        $this->lotes->guardar(
            $producto->id,
            $data['sede'],
            (int) $data['cantidad_por_lote'],
            $data['lotes'] ?? [],
            auth()->id()
        );

        return redirect()
            ->route('admin.productos.show', ['id' => $producto->id, 'sede' => $data['sede']])
            ->with('success', 'Lotes y fechas de vencimiento guardados.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->route('admin.productos.index')->with('error', 'Producto no disponible.');
        }

        $producto = Producto::query()->find($id);
        if (! $producto) {
            return redirect()->route('admin.productos.index')->with('error', 'Producto no encontrado.');
        }

        $data = $request->validate([
            'nombre' => ['nullable', 'string', 'max:2000'],
            'categoria' => ['nullable', 'string', 'max:256'],
            'subcategoria' => ['nullable', 'string', 'max:256'],
            'proveedor' => ['nullable', 'string', 'max:256'],
            'precio_unidad' => ['nullable', 'numeric', 'min:0'],
            'precio_mayor' => ['nullable', 'numeric', 'min:0'],
            'lote_inicial' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'url_imagen' => ['nullable', 'string', 'max:500'],
            'descripcion_ampliada' => ['nullable', 'string', 'max:5000'],
            'sede' => ['nullable', 'string', 'max:32'],
        ]);

        $this->ediciones->guardar($producto, $data, auth()->id());

        Cache::forget('catalogo_categorias');
        Cache::forget('catalogo_subcategorias');
        Cache::forget('catalogo_cat_subcat_map');

        return redirect()
            ->route('admin.productos.show', ['id' => $producto->id, 'sede' => $data['sede'] ?? null])
            ->with('success', 'Edición guardada. El catálogo usa estos datos; el sincronizador no los pisa.');
    }

    public function restaurarSync(Request $request, int $id): RedirectResponse
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->route('admin.productos.index')->with('error', 'Producto no disponible.');
        }

        $producto = Producto::query()->find($id);
        if (! $producto) {
            return redirect()->route('admin.productos.index')->with('error', 'Producto no encontrado.');
        }

        $this->ediciones->restaurar($producto);

        return redirect()
            ->route('admin.productos.show', ['id' => $producto->id, 'sede' => $request->input('sede')])
            ->with('success', 'Se restauró la información del sincronizador (se borró la edición manual).');
    }

    /** Sube una imagen nueva para el producto (queda como edición manual de url_imagen). */
    public function subirImagen(Request $request, int $id, ProductoImagenStorage $storage): RedirectResponse
    {
        $producto = $this->productoPgsql($id);
        if ($producto instanceof RedirectResponse) {
            return $producto;
        }

        $data = $request->validate([
            'imagen' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'sede' => ['nullable', 'string', 'max:32'],
        ], [
            'imagen.required' => 'Elige una imagen.',
            'imagen.image' => 'El archivo debe ser una imagen.',
            'imagen.mimes' => 'Usa una imagen JPG, PNG o WEBP.',
            'imagen.max' => 'La imagen no puede pasar de 8 MB.',
        ]);

        $anterior = $this->ediciones->efectivo($producto)['edicion']?->url_imagen;
        $url = $storage->guardar($producto->id, $request->file('imagen'));
        $this->ediciones->guardar($producto, ['url_imagen' => $url], auth()->id());
        $storage->borrarSiPropia($anterior);
        $this->limpiarCachesProducto();

        return redirect()
            ->route('admin.productos.show', ['id' => $producto->id, 'sede' => $data['sede'] ?? null])
            ->with('success', 'Imagen actualizada.');
    }

    /** Quita la imagen editada y vuelve a la del sincronizador. */
    public function quitarImagen(Request $request, int $id, ProductoImagenStorage $storage): RedirectResponse
    {
        $producto = $this->productoPgsql($id);
        if ($producto instanceof RedirectResponse) {
            return $producto;
        }

        $anterior = $this->ediciones->efectivo($producto)['edicion']?->url_imagen;
        $this->ediciones->guardar($producto, ['url_imagen' => null], auth()->id());
        $storage->borrarSiPropia($anterior);
        $this->limpiarCachesProducto();

        return redirect()
            ->route('admin.productos.show', ['id' => $producto->id, 'sede' => $request->input('sede')])
            ->with('success', 'Se quitó la imagen editada; se usa la del sincronizador.');
    }

    /** Activa o desactiva un producto (inactivo = no aparece en catálogos ni stock). */
    public function toggleActivo(Request $request, int $id): RedirectResponse
    {
        $producto = $this->productoPgsql($id);
        if ($producto instanceof RedirectResponse) {
            return $producto;
        }

        $producto->activo = ! (bool) $producto->activo;
        $producto->save();
        $this->limpiarCachesProducto();

        return redirect()
            ->route('admin.productos.show', ['id' => $producto->id, 'sede' => $request->input('sede')])
            ->with('success', $producto->activo ? 'Producto activado.' : 'Producto desactivado: ya no aparece en catálogos ni stock.');
    }

    private function productoPgsql(int $id): Producto|RedirectResponse
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->route('admin.productos.index')->with('error', 'Producto no disponible.');
        }

        return Producto::query()->find($id)
            ?? redirect()->route('admin.productos.index')->with('error', 'Producto no encontrado.');
    }

    private function limpiarCachesProducto(): void
    {
        Cache::forget('inventario_v2.productos_updated_at');
        Cache::forget('catalogo_categorias');
        Cache::forget('catalogo_subcategorias');
        Cache::forget('catalogo_cat_subcat_map');
        Cache::forget('existencias_categorias');
        Cache::forget('existencias_proveedores');
        Cache::forget('vendedor_jrz_proveedores');
        Cache::forget('dashboard.productos_activos');
    }

    /**
     * Oculta o restaura un producto en todas las sedes, catálogos y vistas.
     */
    public function toggleOculto($id)
    {
        if (config('database.default') !== 'pgsql') {
            return redirect()->back()->with('error', 'Producto no encontrado.');
        }

        $producto = Producto::find($id);
        if (! $producto) {
            return redirect()->back()->with('error', 'Producto no encontrado.');
        }

        $producto->oculto = ! (bool) $producto->oculto;
        $producto->save();

        // Invalida cachés de catálogo / inventario para que deje de verse de inmediato.
        Cache::forget('inventario_v2.productos_updated_at');
        Cache::forget('catalogo_categorias');
        Cache::forget('catalogo_subcategorias');
        Cache::forget('catalogo_cat_subcat_map');
        Cache::forget('existencias_categorias');
        Cache::forget('existencias_proveedores');
        Cache::forget('vendedor_jrz_proveedores');
        Cache::forget('dashboard.productos_activos');

        $label = $producto->oculto
            ? 'ocultado en todos los catálogos y vistas'
            : 'restaurado (vuelve a verse en catálogos)';

        return redirect()->back()->with('success', "Producto {$label}.");
    }

    public function exportJson(Request $request)
    {
        $categorias = $request->input('categorias', []);
        $subcategorias = $request->input('subcategorias', []);
        $conExistencia = $request->input('con_existencia', 0);

        if (config('database.default') === 'pgsql') {
            // PostgreSQL: fetch all active, visible products with global existencia
            $query = DB::connection('pgsql')
                ->table('inventario_v2.productos as p')
                ->leftJoin(
                    DB::connection('pgsql')->raw('(
                        SELECT producto_id, SUM(existencia) as existencia_global
                        FROM inventario_v2.stock_actual
                        GROUP BY producto_id
                    ) as sg'),
                    'p.id', '=', 'sg.producto_id'
                )
                ->where('p.activo', true)
                ->where(fn ($q) => $q->where('p.oculto', false)->orWhereNull('p.oculto'));

            if (!empty($categorias)) {
                $query->whereIn('p.categoria', $categorias);
            }
            if (!empty($subcategorias)) {
                $query->whereIn('p.subcategoria', $subcategorias);
            }
            if ($conExistencia) {
                $query->whereRaw('COALESCE(sg.existencia_global, 0) > 0');
            }

            $productos = $this->ediciones->aplicarAColeccion(
                $query->orderBy('p.nombre')
                    ->select([
                        'p.id',
                        'p.codigo',
                        'p.nombre',
                        'p.categoria',
                        'p.subcategoria',
                        'p.proveedor',
                        'p.precio_unidad',
                        'p.precio_mayor',
                        'p.url_imagen',
                        DB::connection('pgsql')->raw('COALESCE(sg.existencia_global, 0) as existencia_global'),
                    ])
                    ->get()
            );
        } else {
            // SQLite fallback
            $query = Product::with('sedeMetrics');

            if (!empty($categorias)) {
                $query->whereIn('categoria', $categorias);
            }
            
            $productos = $query->get()->map(function($p) {
                return (object)[
                    'id'               => $p->id,
                    'codigo'           => $p->cod_centro,
                    'nombre'           => $p->producto,
                    'categoria'        => $p->categoria,
                    'subcategoria'     => '',
                    'proveedor'        => $p->proveedor ?? '',
                    'precio_unidad'    => 0,
                    'precio_mayor'     => 0,
                    'existencia_global' => $p->sedeMetrics->sum('existencia'),
                    'url_imagen'       => $p->url_imagen ?? '',
                ];
            });

            if ($conExistencia) {
                $productos = $productos->filter(function($p) {
                    return $p->existencia_global > 0;
                })->values();
            }
        }

        $output = $productos->map(function($p) {
            $cat = trim($p->categoria ?? '');
            $sub = trim($p->subcategoria ?? '');
            $categories = $cat;
            if ($sub && $sub !== $cat) {
                $categories = $cat . ',' . $sub;
            }

            $urlImagen = $p->url_imagen ?? '';

            return [
                'id'                  => (int) $p->id,
                'codigo'              => trim(explode('/', $p->codigo ?? '')[0]),
                'descripcion'         => trim($p->nombre ?? ''),
                'descripcion_ampliada' => null,
                'precio1'             => (float) ($p->precio_unidad ?? 0),
                'precio2'             => (float) ($p->precio_unidad ?? 0),
                'precio3'             => (float) ($p->precio_mayor ?? 0),
                'existencia'          => (float) ($p->existencia_global ?? 0),
                'url_imagen'          => $urlImagen,
                'categories'          => strtoupper($categories),
                'codigo_padre'        => null,
                'atributo'            => null,
                'termino'             => null,
            ];
        })->values();

        $filename = 'productos_' . date('Y-m-d_His') . '.json';
        $json = json_encode($output, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return response($json, 200, [
            'Content-Type'        => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length'      => strlen($json),
        ]);
    }
}
