<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Resumen gerencial para el panel de administración: ventas, inventario, productos y alertas por sede. */
class PanelGerencialService
{
    public const PERIODOS = ['mes' => 'Este mes', 'mes_anterior' => 'Mes anterior', 'quincena' => 'Quincena actual'];

    private const DIAS_VENCER = 30;

    private const DIAS_SIN_VENTA = 90;

    public function __construct(private GerencialDashboardService $ger, private ProductRepository $productos) {}

    public function armar(?string $periodo, ?string $sede): array
    {
        $sedes = $this->ger->sedesVentas();
        $periodo = isset(self::PERIODOS[$periodo]) ? $periodo : 'mes';
        $sede = in_array($sede = strtoupper(trim((string) $sede)), $sedes, true) ? $sede : '';
        $clave = 'panel_gerencial_v4_'.$periodo.'_'.($sede ?: 'todas').'_'.md5((string) $this->productos->lastStockUpdate());

        return ['periodo' => $periodo, 'sedeSel' => $sede, 'sedes' => $sedes, 'periodos' => self::PERIODOS]
            + Cache::remember($clave, 600, fn () => $this->calcular($periodo, $sede));
    }

    private function calcular(string $periodo, string $sede): array
    {
        $p = $this->ger->resolverPeriodo($periodo, null, null);
        $r = $this->ger->resumen($p, $sede ?: 'todas', null, null, null);
        $skus = $this->skus();
        $porSede = collect($r['por_sede'])->map(function (array $f) use ($skus) {
            $f['ticket'] = $f['facturas'] > 0 ? round($f['ventas_brutas'] / $f['facturas'], 2) : 0.0;
            $f['dev_pct'] = $f['ventas_brutas'] > 0 ? round($f['devoluciones_usd'] / $f['ventas_brutas'] * 100, 1) : 0.0;
            $f['skus'] = $skus[$f['sede']] ?? 0;

            return $f;
        })->all();
        $total = $r['total'];
        $total['ticket'] = $total['facturas'] > 0 ? round($total['ventas_brutas'] / $total['facturas'], 2) : 0.0;
        $total['dev_pct'] = $total['ventas_brutas'] > 0 ? round($total['devoluciones_usd'] / $total['ventas_brutas'] * 100, 1) : 0.0;

        $sedes = $sede ? [$sede] : $this->ger->sedesVentas();
        [$ritmoDesde, $ritmoHasta] = $this->ventanaRitmo();
        $ritmo = $this->ritmo($sedes, $ritmoDesde, $ritmoHasta);
        $ultimaVenta = $this->ultimaVenta();
        $alertas = [
            'sin_venta' => $this->valorSinVenta($sedes),
            'por_agotar' => $ritmo->filter(fn ($x) => $x['existencia'] > 0 && $x['cobertura'] <= 7)->count(),
            'agotados' => $ritmo->filter(fn ($x) => $x['existencia'] <= 0)->count(),
            'exceso' => $ritmo->filter(fn ($x) => $x['cobertura'] >= 120)->count(),
            'vencidos' => 0,
            'por_vencer' => 0,
        ];
        $lotes = $this->lotes($sedes);
        $alertas['vencidos'] = $lotes->where('dias', '<', 0)->count();
        $alertas['por_vencer'] = $lotes->where('dias', '>=', 0)->count();
        $alertas['valor_exceso'] = round($ritmo->filter(fn ($x) => $x['cobertura'] >= 120)->sum('valor'), 2);

        return [
            'etiqueta' => $p['etiqueta'],
            'ultimaVenta' => $ultimaVenta,
            'ritmoHasta' => $ritmoHasta->toDateString(),
            'periodoIncompleto' => $ultimaVenta !== null && $ultimaVenta < $p['fin']->toDateString(),
            'total' => $total,
            'porSede' => $porSede,
            'diario' => $diario = $this->rellenarDias($r['diario'], $p['inicio'], $p['fin']),
            'anterior' => $this->alinearAnterior($this->diarioAnterior($p, $sedes), $p, count($diario)),
            'tops' => $r['tops'],
            'categorias' => collect($r['tops']['categorias'] ?? [])->map(fn ($c) => [
                'nombre' => $c['nombre'],
                'ventas' => $c['ventas_usd'],
            ])->all(),
            'skus' => $sede ? ($skus[$sede] ?? 0) : ($skus['TOTAL'] ?? 0),
            'productosActivos' => app(DashboardStatsService::class)->productosActivos(),
            'alertas' => $alertas,
            'porAgotar' => $ritmo->filter(fn ($x) => $x['existencia'] > 0 && $x['cobertura'] <= 7)->sortByDesc('v30')->take(8)->values()->all(),
            'exceso' => $ritmo->filter(fn ($x) => $x['cobertura'] >= 120)->sortByDesc('valor')->take(8)->values()->all(),
            'lotes' => $lotes->take(8)->values()->all(),
            'sinVenta' => $this->sinVentaTop($sedes),
        ];
    }

    /**
     * @param  list<array{fecha:string,ventas_usd:float}>  $puntos
     * @return list<array{fecha:string,ventas_usd:float}>
     */
    private function rellenarDias(array $puntos, Carbon $inicio, Carbon $fin): array
    {
        $map = [];
        foreach ($puntos as $punto) {
            $map[substr((string) $punto['fecha'], 0, 10)] = (float) $punto['ventas_usd'];
        }
        $out = [];
        for ($dia = $inicio->copy(); $dia->lte($fin); $dia->addDay()) {
            $fecha = $dia->toDateString();
            $out[] = ['fecha' => $fecha, 'ventas_usd' => round($map[$fecha] ?? 0, 2)];
        }

        return $out;
    }

    /** @param  array<string, float>  $porFecha */
    private function alinearAnterior(array $porFecha, array $p, int $dias): array
    {
        $out = [];
        $dia = $p['anterior_inicio']->copy();
        for ($i = 0; $i < $dias; $i++) {
            $out[] = $dia->lte($p['anterior_fin']) ? round($porFecha[$dia->toDateString()] ?? 0, 2) : 0.0;
            $dia->addDay();
        }

        return $out;
    }

    /** @return array<string, float> */
    private function diarioAnterior(array $p, array $sedes): array
    {
        if (! Schema::hasTable('ventas_documentos')) {
            return [];
        }

        return DB::table('ventas_documentos')
            ->whereBetween('fecha', [$p['anterior_inicio']->toDateString(), $p['anterior_fin']->toDateString()])
            ->whereIn(DB::raw('UPPER(TRIM(sede))'), $sedes)
            ->whereRaw("LOWER(TRIM(COALESCE(estado, ''))) = 'registrado'")
            ->selectRaw('fecha')
            ->selectRaw("SUM(CASE WHEN UPPER(tipo_documento)='DEV' THEN -ABS(total_neto_usd) ELSE ABS(total_neto_usd) END) as v")
            ->groupBy('fecha')
            ->pluck('v', 'fecha')
            ->mapWithKeys(fn ($v, $fecha) => [substr((string) $fecha, 0, 10) => round((float) $v, 2)])
            ->all();
    }

    private function skus(): array
    {
        if (! Schema::hasTable('stock_actual')) {
            return [];
        }
        $q = DB::table('stock_actual')->where('existencia', '>', 0);
        $out = $q->clone()->selectRaw('UPPER(TRIM(sede)) as sede, COUNT(DISTINCT producto_id) as n')->groupBy(DB::raw('UPPER(TRIM(sede))'))
            ->pluck('n', 'sede')->map(fn ($n) => (int) $n)->all();
        $out['TOTAL'] = $q->whereIn(DB::raw('UPPER(TRIM(sede))'), $this->ger->sedesVentas())->distinct()->count('producto_id');

        return $out;
    }

    private function costo(): string
    {
        return Schema::hasColumn('productos', 'costo_actual') ? 'COALESCE(p.costo_actual, 0)' : '0';
    }

    private function ultimaVenta(): ?string
    {
        if (! Schema::hasTable('ventas_documentos')) {
            return null;
        }
        $fecha = DB::table('ventas_documentos')->max('fecha');

        return $fecha ? substr((string) $fecha, 0, 10) : null;
    }

    /** @return array{0:Carbon,1:Carbon} */
    private function ventanaRitmo(): array
    {
        $hasta = now('America/Caracas')->startOfDay();
        $ultima = $this->ultimaVenta();
        if ($ultima && $ultima < $hasta->toDateString()) {
            $hasta = Carbon::parse($ultima, 'America/Caracas')->startOfDay();
        }

        return [$hasta->copy()->subDays(29), $hasta];
    }

    /** Existencia y ventas de 30 días por producto y sede, con días de cobertura. */
    private function ritmo(array $sedes, Carbon $desde, Carbon $hasta)
    {
        if (! Schema::hasTable('stock_actual') || ! Schema::hasTable('ventas_detalle')) {
            return collect();
        }
        $ventas = DB::table('ventas_detalle as vd')
            ->whereBetween('vd.fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->whereIn(DB::raw('UPPER(TRIM(vd.sede))'), $sedes)
            ->whereNotNull('vd.producto_id')
            ->when(Schema::hasColumn('ventas_detalle', 'anulado'), fn ($q) => $q->where('vd.anulado', false))
            ->selectRaw('vd.producto_id, UPPER(TRIM(vd.sede)) as sede')
            ->selectRaw("SUM(CASE WHEN UPPER(vd.tipo_documento)='DEV' THEN -ABS(vd.cantidad) ELSE ABS(vd.cantidad) END) as v30")
            ->groupBy('vd.producto_id', DB::raw('UPPER(TRIM(vd.sede))'));

        return DB::table('stock_actual as sa')
            ->join('productos as p', 'p.id', '=', 'sa.producto_id')
            ->leftJoinSub($ventas, 'v', fn ($j) => $j->on('v.producto_id', '=', 'sa.producto_id')->whereRaw('v.sede = UPPER(TRIM(sa.sede))'))
            ->whereIn(DB::raw('UPPER(TRIM(sa.sede))'), $sedes)
            ->whereRaw('COALESCE(v.v30, 0) > 0')
            ->selectRaw('p.nombre, UPPER(TRIM(sa.sede)) as sede, sa.existencia, v.v30, sa.existencia * '.$this->costo().' as valor')
            ->get()
            ->map(fn ($x) => [
                'nombre' => (string) $x->nombre,
                'sede' => (string) $x->sede,
                'existencia' => (int) $x->existencia,
                'v30' => round((float) $x->v30, 2),
                'cobertura' => (int) floor(max(0, (int) $x->existencia) / ((float) $x->v30 / 30)),
                'valor' => round((float) $x->valor, 2),
            ]);
    }

    private function lotes(array $sedes)
    {
        if (! Schema::hasTable('producto_lotes')) {
            return collect();
        }
        $hoy = now('America/Caracas')->startOfDay();

        return DB::table('producto_lotes as l')
            ->join('productos as p', 'p.id', '=', 'l.producto_id')
            ->whereIn(DB::raw('UPPER(TRIM(l.sede))'), $sedes)
            ->where('l.cantidad', '>', 0)
            ->whereNotNull('l.fecha_vencimiento')
            ->whereDate('l.fecha_vencimiento', '<=', $hoy->copy()->addDays(self::DIAS_VENCER)->toDateString())
            ->selectRaw('l.producto_id, UPPER(TRIM(l.sede)) as sede, MIN(l.fecha_vencimiento) as fecha, SUM(l.cantidad) as cantidad, MIN(p.nombre) as nombre')
            ->groupBy('l.producto_id', DB::raw('UPPER(TRIM(l.sede))'))
            ->orderBy('fecha')
            ->get()
            ->map(fn ($l) => [
                'nombre' => (string) $l->nombre,
                'sede' => (string) $l->sede,
                'cantidad' => (float) $l->cantidad,
                'fecha' => substr((string) $l->fecha, 0, 10),
                'dias' => (int) $hoy->diffInDays(Carbon::parse($l->fecha)->startOfDay(), false),
            ]);
    }

    /** Productos con existencia que no se venden en esa sede desde hace 90 días. */
    private function querySinVenta(array $sedes)
    {
        if (! Schema::hasTable('ventas_historicas') || ! Schema::hasTable('stock_actual') || ! Schema::hasTable('productos')) {
            return null;
        }

        return DB::table('stock_actual as sa')
            ->join('productos as p', 'p.id', '=', 'sa.producto_id')
            ->leftJoin('ventas_historicas as vh', fn ($j) => $j->on('vh.producto_id', '=', 'sa.producto_id')->whereRaw('UPPER(TRIM(vh.sede)) = UPPER(TRIM(sa.sede))'))
            ->whereIn(DB::raw('UPPER(TRIM(sa.sede))'), $sedes)
            ->where('sa.existencia', '>', 0)
            ->where(fn ($q) => $q->whereNull('vh.ultima_venta')->orWhereDate('vh.ultima_venta', '<', now('America/Caracas')->subDays(self::DIAS_SIN_VENTA)->toDateString()));
    }

    private function valorSinVenta(array $sedes): array
    {
        $q = $this->querySinVenta($sedes);
        if (! $q) {
            return ['n' => 0, 'valor' => 0.0];
        }
        $r = $q->selectRaw('COUNT(*) as n, SUM(sa.existencia * '.$this->costo().') as valor')->first();

        return ['n' => (int) ($r->n ?? 0), 'valor' => round((float) ($r->valor ?? 0), 2)];
    }

    private function sinVentaTop(array $sedes): array
    {
        $q = $this->querySinVenta($sedes);

        return $q ? $q->selectRaw('p.nombre, UPPER(TRIM(sa.sede)) as sede, sa.existencia, vh.ultima_venta, sa.existencia * '.$this->costo().' as valor')
            ->orderByDesc('valor')->limit(8)->get()
            ->map(fn ($x) => ['nombre' => $x->nombre, 'sede' => $x->sede, 'existencia' => (int) $x->existencia,
                'ultima' => $x->ultima_venta ? substr((string) $x->ultima_venta, 0, 10) : null, 'valor' => round((float) $x->valor, 2)])->all() : [];
    }

}
