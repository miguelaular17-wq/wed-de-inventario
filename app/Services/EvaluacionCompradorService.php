<?php

namespace App\Services;

use App\Models\ProveedorComprador;
use App\Support\Sku;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Evaluación de la cartera de cada comprador: sus proveedores (proveedor_compradores) y los productos
 * de esos proveedores, cruzados con stock, ventas del período y fechas de última venta y última compra.
 * Los umbrales de rotación y sobre stock son los mismos de AnalisisInventarioService.
 */
class EvaluacionCompradorService
{
    public const VENTANAS = [30, 60, 90, 180];

    public const VENTANA_DEFAULT = 60;

    public const ANTIGUEDADES = [90, 180, 365];

    public const ANTIGUEDAD_DEFAULT = 180;

    public const DIAS_SIN_ROTACION = 90;

    public const DIAS_NUEVO = 30;

    public const MESES_SOBRESTOCK = 4;

    public const MESES_CRITICO = 6;

    /** Si la última venta registrada es más vieja que esto, se evalúa a esa fecha. */
    private const DIAS_DESFASE = 3;

    public const SIN_ASIGNAR = '__SIN_ASIGNAR__';

    public const ROTACIONES = [
        'normal' => 'Normal (0-30 días)',
        'lenta' => 'Lenta (31-60 días)',
        'riesgo' => 'Riesgo (61-90 días)',
        'sin_rotacion' => 'Sin rotación (+90 días)',
        'nuevo' => 'Recién comprado',
    ];

    public const TRAMOS_EDAD = [
        '0_90' => '0 a 90 días',
        '91_180' => '91 a 180 días',
        '181_365' => '181 a 365 días',
        'mas_365' => 'Más de 1 año',
        'sin_fecha' => 'Sin fecha de compra',
    ];

    /** vista => [etiqueta, orden por defecto] */
    public const VISTAS = [
        'todos' => ['Toda la cartera', 'ventas'],
        'vende' => ['Se venden', 'ventas'],
        'no_vende' => ['No se venden', 'valor'],
        'rotan' => ['Rotan', 'ventas'],
        'no_rotan' => ['No rotan', 'valor'],
        'stock' => ['En stock', 'valor'],
        'quiebre' => ['En quiebre', 'ventas'],
        'sobrestock' => ['Sobre stock', 'exceso'],
        'antiguos' => ['Mucho tiempo en stock', 'antiguedad'],
        'compras' => ['Últimas compras', 'compra'],
    ];

    public const ORDENES = [
        'ventas' => 'Más vendidos ($)',
        'unidades' => 'Más vendidos (unidades)',
        'valor' => 'Mayor valor en stock',
        'stock' => 'Más unidades en stock',
        'cobertura' => 'Mayor cobertura',
        'exceso' => 'Mayor exceso ($)',
        'sin_venta' => 'Más días sin venta',
        'antiguedad' => 'Compra más antigua',
        'compra' => 'Compra más reciente',
        'nombre' => 'Nombre',
    ];

    public function __construct(private GerencialDashboardService $gerencial) {}

    /** @return list<string> */
    public function sedes(): array
    {
        return array_values(config('inventario.sedes_stock', []));
    }

    /**
     * @return array<string, array{clave:string,nombre:string,user_id:?int,proveedores:list<string>}>
     */
    public function compradores(): array
    {
        return $this->asignaciones()['compradores'];
    }

    /** @return array{compradores:array,mapa:array<string,string>} */
    private function asignaciones(): array
    {
        $compradores = [];
        $mapa = [];
        if (! ProveedorComprador::tableReady()) {
            return ['compradores' => [], 'mapa' => []];
        }

        $filas = DB::table('proveedor_compradores as pc')
            ->leftJoin('users as u', 'u.id', '=', 'pc.user_id')
            ->orderBy('pc.proveedor')
            ->get(['pc.proveedor', 'pc.comprador_clave', 'pc.user_id', 'u.name']);

        foreach ($filas as $f) {
            $proveedor = trim((string) $f->proveedor);
            $clave = $this->norm($f->comprador_clave);
            if ($clave === '' && $f->user_id) {
                $clave = 'U'.$f->user_id;
            }
            if ($proveedor === '' || $clave === '') {
                continue;
            }
            $nombre = trim((string) $f->name);
            $compradores[$clave] ??= [
                'clave' => $clave,
                'nombre' => mb_convert_case($nombre !== '' ? $nombre : $clave, MB_CASE_TITLE, 'UTF-8'),
                'user_id' => $f->user_id ? (int) $f->user_id : null,
                'proveedores' => [],
            ];
            $compradores[$clave]['proveedores'][] = $proveedor;
            $mapa[$this->norm($proveedor)] = $clave;
        }
        uasort($compradores, fn ($a, $b) => strcmp($a['nombre'], $b['nombre']));

        return ['compradores' => $compradores, 'mapa' => $mapa];
    }

    /** @return array{corte:string,desde:string,dias:int,desfasado:bool} */
    public function periodo(int $dias): array
    {
        $hoy = CarbonImmutable::today();
        $corte = $hoy;
        $ultima = DB::table('ventas_detalle')->where('fecha', '<=', $hoy->toDateString())->max('fecha');
        if ($ultima) {
            $ultima = CarbonImmutable::parse(substr((string) $ultima, 0, 10))->startOfDay();
            if ($ultima->lt($hoy->subDays(self::DIAS_DESFASE))) {
                $corte = $ultima;
            }
        }

        return [
            'corte' => $corte->toDateString(),
            'desde' => $corte->subDays($dias - 1)->toDateString(),
            'dias' => $dias,
            'desfasado' => ! $corte->equalTo($hoy),
        ];
    }

    /**
     * @param  array{comprador:string,dias:int,sede:string,categoria:string,proveedor:string,antiguedad:int}  $f
     */
    public function evaluar(array $f): array
    {
        $this->ampliarMemoria();
        ['compradores' => $compradores, 'mapa' => $mapa] = $this->asignaciones();
        $periodo = $this->periodo($f['dias']);
        $antiguedad = $f['antiguedad'];

        $base = $compradores === [] ? [] : $this->base($periodo, $f['sede'], $mapa);

        $categorias = [];
        $proveedores = [];
        $porComprador = [];
        $seleccion = [];
        $provFiltro = $this->norm($f['proveedor']);

        foreach ($base as $p) {
            $c = $p['comprador'];
            $enSeleccion = $f['comprador'] === '' ? $c !== self::SIN_ASIGNAR : $c === $f['comprador'];
            if ($enSeleccion) {
                $categorias[$p['categoria']] = true;
                $proveedores[$this->norm($p['proveedor'])] ??= $p['proveedor'];
            }
            if ($f['categoria'] !== '' && $p['categoria'] !== $f['categoria']) {
                continue;
            }
            if ($provFiltro !== '' && $this->norm($p['proveedor']) !== $provFiltro) {
                continue;
            }
            $p['antiguo'] = $p['stock'] > 0 && $p['dias_compra'] !== null && $p['dias_compra'] > $antiguedad;
            if ($p['activo']) {
                $porComprador[$c] ??= $this->acumulado();
                $this->acumular($porComprador[$c], $p);
            }
            if ($enSeleccion) {
                $seleccion[] = $p;
            }
        }

        $comparativo = [];
        foreach ($compradores as $clave => $c) {
            $comparativo[] = ['clave' => $clave, 'nombre' => $c['nombre'], 'asignados' => count($c['proveedores'])]
                + $this->cerrar($porComprador[$clave] ?? $this->acumulado(), $f['dias']);
        }
        $sinAsignar = isset($porComprador[self::SIN_ASIGNAR])
            ? ['clave' => self::SIN_ASIGNAR, 'nombre' => 'Sin comprador asignado', 'asignados' => 0]
                + $this->cerrar($porComprador[self::SIN_ASIGNAR], $f['dias'])
            : null;

        $total = $this->acumulado();
        $porCategoria = [];
        $porProveedor = [];
        $rotacion = array_fill_keys(array_keys(self::ROTACIONES), ['n' => 0, 'valor' => 0.0]);
        $edad = array_fill_keys(array_keys(self::TRAMOS_EDAD), ['n' => 0, 'valor' => 0.0]);
        foreach ($seleccion as $p) {
            if (! $p['activo']) {
                continue;
            }
            $this->acumular($total, $p);
            $porCategoria[$p['categoria']] ??= $this->acumulado();
            $this->acumular($porCategoria[$p['categoria']], $p);
            $porProveedor[$p['proveedor']] ??= $this->acumulado();
            $this->acumular($porProveedor[$p['proveedor']], $p);
            if ($p['stock'] > 0) {
                $rotacion[$p['rotacion']]['n']++;
                $rotacion[$p['rotacion']]['valor'] += $p['valor'];
                $t = $this->tramoEdad($p['dias_compra']);
                $edad[$t]['n']++;
                $edad[$t]['valor'] += $p['valor'];
            }
        }

        ksort($categorias, SORT_NATURAL | SORT_FLAG_CASE);
        asort($proveedores, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'periodo' => $periodo,
            'compradores' => $compradores,
            'comparativo' => $comparativo,
            'sinAsignar' => $sinAsignar,
            'kpis' => $this->cerrar($total, $f['dias']),
            'porCategoria' => $this->ranking($porCategoria, $f['dias']),
            'porProveedor' => $this->ranking($porProveedor, $f['dias']),
            'rotacion' => $rotacion,
            'edad' => $edad,
            'categorias' => array_map('strval', array_keys($categorias)),
            'proveedores' => array_values($proveedores),
            'productos' => $seleccion,
        ];
    }

    public function pertenece(array $p, string $vista): bool
    {
        return match ($vista) {
            'compras' => $p['ultima_compra'] !== null,
            'vende' => $p['unidades'] > 0,
            'no_vende' => $p['stock'] > 0 && $p['unidades'] <= 0,
            'rotan' => $p['stock'] > 0 && in_array($p['rotacion'], ['normal', 'lenta', 'riesgo'], true),
            'no_rotan' => $p['stock'] > 0 && $p['rotacion'] === 'sin_rotacion',
            'stock' => $p['stock'] > 0,
            'quiebre' => $p['quiebre'],
            'sobrestock' => $p['sobrestock'],
            'antiguos' => $p['antiguo'],
            default => true,
        } && ($vista === 'compras' || $p['activo']);
    }

    public function listar(array $productos, string $vista, string $orden, string $buscar = '', string $rotacion = '', ?string $desde = null, ?string $hasta = null): array
    {
        $buscar = $this->norm($buscar);
        $out = [];
        foreach ($productos as $p) {
            if (! $this->pertenece($p, $vista)) {
                continue;
            }
            if ($rotacion !== '' && $p['rotacion'] !== $rotacion) {
                continue;
            }
            if ($vista === 'compras' && (($desde && $p['ultima_compra'] < $desde) || ($hasta && $p['ultima_compra'] > $hasta))) {
                continue;
            }
            if ($buscar !== '' && ! str_contains($this->norm($p['codigo_completo'].' '.$p['nombre']), $buscar)) {
                continue;
            }
            $out[] = $p;
        }

        $campo = [
            'ventas' => 'ventas', 'unidades' => 'unidades', 'valor' => 'valor', 'stock' => 'stock',
            'cobertura' => 'cobertura', 'exceso' => 'exceso', 'sin_venta' => 'dias_venta',
        ][$orden] ?? null;

        usort($out, function ($a, $b) use ($orden, $campo) {
            $r = match (true) {
                $campo === 'dias_venta' => ($b['dias_venta'] ?? PHP_INT_MAX) <=> ($a['dias_venta'] ?? PHP_INT_MAX),
                $campo !== null => ($b[$campo] ?? -1) <=> ($a[$campo] ?? -1),
                $orden === 'antiguedad' => strcmp($a['ultima_compra'] ?? '9999', $b['ultima_compra'] ?? '9999'),
                $orden === 'compra' => strcmp($b['ultima_compra'] ?? '', $a['ultima_compra'] ?? ''),
                default => 0,
            };

            if ($r === 0 && $orden !== 'nombre') {
                $r = $orden === 'compra' ? $b['compra_monto'] <=> $a['compra_monto'] : $b['valor'] <=> $a['valor'];
            }

            return $r ?: strcmp($a['nombre'], $b['nombre']);
        });

        return $out;
    }

    /** @return array<string, list<array>> */
    public function destacados(array $productos, int $n = 6): array
    {
        $out = [];
        foreach (['vende' => 'ventas', 'quiebre' => 'ventas', 'sobrestock' => 'exceso', 'no_rotan' => 'valor', 'antiguos' => 'valor', 'compras' => 'compra'] as $vista => $orden) {
            $out[$vista] = array_slice($this->listar($productos, $vista, $orden), 0, $n);
        }

        return $out;
    }

    public function estado(array $p): string
    {
        return match (true) {
            $p['quiebre'] => 'Quiebre',
            $p['stock'] <= 0 => 'Sin stock',
            $p['rotacion'] === 'sin_rotacion' => 'Sin rotación',
            $p['rotacion'] === 'nuevo' => 'Recién comprado',
            $p['sobrestock'] => $p['cobertura'] > self::MESES_CRITICO ? 'Sobre stock crítico' : 'Sobre stock',
            $p['unidades'] <= 0 => 'Sin ventas en el período',
            default => 'Saludable',
        };
    }

    private function base(array $periodo, string $sede, array $mapa): array
    {
        $key = 'eval_comprador_v1_'.md5(json_encode([$periodo, $sede, $mapa]));

        return Cache::remember($key, 600, fn () => $this->cargar($periodo, $sede, $mapa));
    }

    private function cargar(array $periodo, string $sede, array $mapa): array
    {
        $sedes = $sede !== '' ? [$sede] : $this->sedes();
        $cols = array_flip(Schema::getColumnListing('productos'));
        $col = fn (string $c, string $def = 'NULL') => isset($cols[$c]) ? "{$c} as {$c}" : "{$def} as {$c}";

        $q = DB::table('productos');
        if (isset($cols['activo'])) {
            $q->whereRaw('activo = TRUE');
        }
        if (isset($cols['oculto'])) {
            $q->whereRaw('(oculto = FALSE OR oculto IS NULL)');
        }
        $productos = $q->selectRaw(implode(', ', [
            'id', 'codigo', 'nombre', 'categoria', 'subcategoria', 'proveedor',
            $col('costo_actual', '0'), $col('ultimo_costo_compra', '0'), $col('ultima_cantidad_compra', '0'), $col('excluir_compras', '0'),
        ]))->get();

        $stock = DB::table('stock_actual')
            ->whereIn('sede', $sedes)
            ->where('existencia', '>', 0)
            ->groupBy('producto_id')
            ->selectRaw('producto_id, SUM(existencia) as stock')
            ->pluck('stock', 'producto_id')->all();

        $limite = CarbonImmutable::today()->addDay()->toDateString();
        $valida = fn (string $c) => "{$c} >= '1990-01-01' AND {$c} <= '{$limite}'";
        $marcas = implode(',', array_fill(0, count($sedes), '?'));
        $fechas = [];
        if (Schema::hasTable('ventas_historicas')) {
            $filas = DB::table('ventas_historicas')
                ->groupBy('producto_id')
                ->selectRaw('producto_id')
                ->selectRaw('MAX(CASE WHEN sede IN ('.$marcas.') AND '.$valida('ultima_venta').' THEN ultima_venta END) as uv', $sedes)
                ->selectRaw('MAX(CASE WHEN '.$valida('ultima_compra').' THEN ultima_compra END) as uc')
                ->get();
            foreach ($filas as $r) {
                $fechas[(int) $r->producto_id] = [$r->uv ? substr((string) $r->uv, 0, 10) : null, $r->uc ? substr((string) $r->uc, 0, 10) : null];
            }
            unset($filas);
        }

        $ventas = [];
        $vq = DB::table('ventas_detalle as vd')
            ->whereBetween('vd.fecha', [$periodo['desde'], $periodo['corte']])
            ->whereIn('vd.sede', $sedes)
            ->whereNotNull('vd.producto_id');
        if (Schema::hasColumn('ventas_detalle', 'anulado')) {
            $vq->whereRaw('vd.anulado = FALSE');
        }
        $filas = $vq->groupBy('vd.producto_id')
            ->selectRaw('vd.producto_id')
            ->selectRaw($this->gerencial->sqlUnidadesNetas().' as unidades')
            ->selectRaw($this->gerencial->sqlImporte('neto').' as ventas')
            ->selectRaw($this->gerencial->sqlImporte('costo').' as costo_venta')
            ->selectRaw("MAX(CASE WHEN UPPER(vd.tipo_documento) = 'FAC' THEN vd.fecha END) as uv")
            ->get();
        foreach ($filas as $r) {
            $ventas[(int) $r->producto_id] = $r;
        }
        unset($filas);

        $corteTs = strtotime($periodo['corte'].' 00:00:00 UTC');
        $diasCache = [];
        $dias = function (?string $d) use (&$diasCache, $corteTs): ?int {
            if ($d === null) {
                return null;
            }

            return $diasCache[$d] ??= max(0, (int) round(($corteTs - strtotime($d.' 00:00:00 UTC')) / 86400));
        };
        $meses = $periodo['dias'] / 30;

        $out = [];
        foreach ($productos as $p) {
            $id = (int) $p->id;
            $prov = trim((string) $p->proveedor);
            $comprador = $mapa[$this->norm($prov)] ?? self::SIN_ASIGNAR;
            [$uv, $uc] = $fechas[$id] ?? [null, null];
            $v = $ventas[$id] ?? null;
            if ($v && $v->uv) {
                $uvd = substr((string) $v->uv, 0, 10);
                $uv = $uv === null || $uvd > $uv ? $uvd : $uv;
            }
            $st = (float) ($stock[$id] ?? 0);
            $unid = $v ? (float) $v->unidades : 0.0;
            // La compra es de toda la empresa: al filtrar una sede solo cuenta si el producto está o se movió en ella.
            $compradoPeriodo = $uc !== null && $uc >= $periodo['desde'] && ($sede === '' || $st > 0 || $unid > 0);
            $activo = $st > 0 || $unid > 0 || $compradoPeriodo;
            if (! $activo && ($uc === null || $comprador === self::SIN_ASIGNAR)) {
                continue;
            }

            $costoCompra = (float) $p->ultimo_costo_compra;
            $costo = (float) $p->costo_actual > 0 ? (float) $p->costo_actual : max(0.0, $costoCompra);
            $cantCompra = max(0.0, (float) $p->ultima_cantidad_compra);
            $dv = $dias($uv);
            $dc = $dias($uc);

            $rotacion = match (true) {
                $dv !== null && $dv <= 30 => 'normal',
                $dv !== null && $dv <= 60 => 'lenta',
                $dv !== null && $dv <= self::DIAS_SIN_ROTACION => 'riesgo',
                $dc !== null && $dc <= self::DIAS_NUEVO => 'nuevo',
                default => 'sin_rotacion',
            };
            $mensual = $unid > 0 ? $unid / $meses : 0.0;
            $cobertura = $mensual > 0 ? $st / $mensual : null;
            $sobre = $st > 0 && $cobertura !== null && $cobertura > self::MESES_SOBRESTOCK;
            $monto = $v ? (float) $v->ventas : 0.0;

            $out[] = [
                'id' => $id,
                'codigo' => Sku::principal($p->codigo),
                'codigo_completo' => (string) $p->codigo,
                'nombre' => (string) $p->nombre,
                'categoria' => trim((string) $p->categoria) ?: 'Sin categoría',
                'subcategoria' => trim((string) $p->subcategoria),
                'proveedor' => $prov !== '' ? $prov : 'Sin proveedor',
                'comprador' => $comprador,
                'activo' => $activo,
                'stock' => $st,
                'costo' => $costo,
                'valor' => $st * $costo,
                'unidades' => $unid,
                'ventas' => $monto,
                'costo_venta' => $v ? (float) $v->costo_venta : 0.0,
                'ultima_venta' => $uv,
                'dias_venta' => $dv,
                'ultima_compra' => $uc,
                'dias_compra' => $dc,
                'compra_cant' => $cantCompra,
                'compra_costo' => $costoCompra,
                'compra_monto' => $cantCompra * ($costoCompra > 0 ? $costoCompra : $costo),
                'comprado_periodo' => $compradoPeriodo,
                'rotacion' => $rotacion,
                'cobertura' => $cobertura,
                'quiebre' => $st <= 0 && $unid > 0 && ! $p->excluir_compras,
                'sobrestock' => $sobre,
                'exceso' => $sobre ? ($st - $mensual * self::MESES_SOBRESTOCK) * $costo : 0.0,
            ];
        }

        return $out;
    }

    private function acumulado(): array
    {
        return [
            'productos' => 0, 'stock' => 0, 'vende' => 0, 'no_vende' => 0, 'rotan' => 0, 'no_rotan' => 0,
            'quiebre' => 0, 'sobrestock' => 0, 'antiguos' => 0, 'compras' => 0,
            'stock_unidades' => 0.0, 'unidades' => 0.0, 'ventas' => 0.0, 'costo_venta' => 0.0, 'valor' => 0.0,
            'valor_no_vende' => 0.0, 'valor_no_rotan' => 0.0, 'valor_sobrestock' => 0.0, 'exceso' => 0.0,
            'valor_antiguos' => 0.0, 'ventas_quiebre' => 0.0, 'monto_compras' => 0.0,
            '_cats' => [], '_provs' => [],
        ];
    }

    private function acumular(array &$a, array $p): void
    {
        $a['productos']++;
        $a['_cats'][$p['categoria']] = true;
        $a['_provs'][$p['proveedor']] = true;
        $a['unidades'] += $p['unidades'];
        $a['ventas'] += $p['ventas'];
        $a['costo_venta'] += $p['costo_venta'];
        if ($p['unidades'] > 0) {
            $a['vende']++;
        }
        if ($p['stock'] > 0) {
            if ($p['rotacion'] === 'sin_rotacion') {
                $a['no_rotan']++;
                $a['valor_no_rotan'] += $p['valor'];
            } elseif ($p['rotacion'] !== 'nuevo') {
                $a['rotan']++;
            }
            $a['stock']++;
            $a['stock_unidades'] += $p['stock'];
            $a['valor'] += $p['valor'];
            if ($p['unidades'] <= 0) {
                $a['no_vende']++;
                $a['valor_no_vende'] += $p['valor'];
            }
        }
        if ($p['quiebre']) {
            $a['quiebre']++;
            $a['ventas_quiebre'] += $p['ventas'];
        }
        if ($p['sobrestock']) {
            $a['sobrestock']++;
            $a['valor_sobrestock'] += $p['valor'];
            $a['exceso'] += $p['exceso'];
        }
        if ($p['antiguo']) {
            $a['antiguos']++;
            $a['valor_antiguos'] += $p['valor'];
        }
        if ($p['comprado_periodo']) {
            $a['compras']++;
            $a['monto_compras'] += $p['compra_monto'];
        }
    }

    private function cerrar(array $a, int $dias): array
    {
        $pct = fn ($x, $y) => $y > 0 ? round($x / $y * 100, 1) : 0.0;
        $a['categorias'] = count($a['_cats']);
        $a['proveedores'] = count($a['_provs']);
        unset($a['_cats'], $a['_provs']);
        $a['utilidad'] = $a['ventas'] - $a['costo_venta'];
        $a['margen'] = $pct($a['utilidad'], $a['ventas']);
        $a['pct_vende'] = $pct($a['vende'], $a['productos']);
        $a['pct_rotan'] = $pct($a['rotan'], $a['stock']);
        $a['pct_quiebre'] = $pct($a['quiebre'], $a['vende']);
        $a['pct_inmovilizado'] = $pct($a['valor_no_rotan'], $a['valor']);
        $a['pct_antiguo'] = $pct($a['valor_antiguos'], $a['valor']);
        $costoMensual = $a['costo_venta'] / ($dias / 30);
        $a['cobertura'] = $costoMensual > 0 ? $a['valor'] / $costoMensual : null;

        return $a;
    }

    private function ranking(array $grupos, int $dias): array
    {
        $out = [];
        foreach ($grupos as $nombre => $a) {
            $out[] = ['nombre' => (string) $nombre] + $this->cerrar($a, $dias);
        }
        usort($out, fn ($x, $y) => [$y['ventas'], $y['valor']] <=> [$x['ventas'], $x['valor']]);

        return $out;
    }

    private function tramoEdad(?int $d): string
    {
        return match (true) {
            $d === null => 'sin_fecha',
            $d <= 90 => '0_90',
            $d <= 180 => '91_180',
            $d <= 365 => '181_365',
            default => 'mas_365',
        };
    }

    private function norm(?string $s): string
    {
        return mb_strtoupper(trim((string) $s), 'UTF-8');
    }

    private function ampliarMemoria(): void
    {
        $limite = ini_get('memory_limit');
        if ($limite !== '-1' && preg_match('/^(\d+)M$/i', (string) $limite, $m) && (int) $m[1] < 512) {
            ini_set('memory_limit', '512M');
        }
    }
}
