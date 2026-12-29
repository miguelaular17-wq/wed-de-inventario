@extends('layouts.app')

@section('title', 'Evaluación de compradores')

@use('App\Services\EvaluacionCompradorService', 'Ev')
@php
    $n = fn ($v) => number_format((float) $v);
    $hace = fn ($d) => $d == 0 ? 'hoy' : ($d == 1 ? 'hace 1 día' : 'hace '.number_format($d).' días');
    $usd = fn ($v) => '$'.number_format((float) $v);
    $usd2 = fn ($v) => '$'.number_format((float) $v, 2);
    $fecha = fn ($d) => $d ? substr($d, 8, 2).'/'.substr($d, 5, 2).'/'.substr($d, 0, 4) : '—';
    $meses = fn ($v) => $v === null ? '—' : ($v > 99 ? '+99 m' : number_format($v, 1).' m');
    $url = fn (array $extra = [], string $ancla = '') => route('gerencial.compradores', array_filter(array_merge($f, $extra), fn ($v) => $v !== '' && $v !== null)).($ancla ? '#'.$ancla : '');
    $ver = fn (string $vista, array $extra = []) => $url(['vista' => $vista] + $extra, 'detalle');
    $titulo = $f['comprador'] === '' ? 'Todos los compradores' : ($compradores[$f['comprador']]['nombre'] ?? 'Sin comprador asignado');
    $colores = ['normal' => '#059669', 'lenta' => '#eab308', 'riesgo' => '#ea580c', 'sin_rotacion' => '#dc2626', 'nuevo' => '#0ea5e9',
        '0_90' => '#059669', '91_180' => '#eab308', '181_365' => '#ea580c', 'mas_365' => '#dc2626', 'sin_fecha' => '#94a3b8'];
    $tonos = ['Quiebre' => 'rojo', 'Sin rotación' => 'rojo', 'Sobre stock crítico' => 'naranja', 'Sobre stock' => 'ambar',
        'Sin ventas en el período' => 'ambar', 'Recién comprado' => 'azul', 'Saludable' => 'verde', 'Sin stock' => 'gris'];
    $esCompras = $l['vista'] === 'compras';
@endphp

@push('head')
<style>
    .ev-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(135px, 1fr)); gap: 10px; margin: 12px 0 16px; }
    .ev-kpi { display: block; background: #f8fafc; border: 1px solid #e2e8f0; border-left: 4px solid #1e3a8a; border-radius: 10px; padding: 10px 12px; color: inherit; text-decoration: none; }
    a.ev-kpi:hover { background: #eef2ff; }
    .ev-kpi span { display: block; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: #64748b; font-weight: 700; }
    .ev-kpi strong { display: block; font-size: 1.4rem; margin: 2px 0; }
    .ev-kpi small { color: #64748b; font-size: .78rem; }
    .ev-kpi.verde { border-left-color: #059669; } .ev-kpi.rojo { border-left-color: #dc2626; } .ev-kpi.ambar { border-left-color: #d97706; } .ev-kpi.azul { border-left-color: #0ea5e9; }
    .ev-table { font-size: .84rem; }
    .ev-table th, .ev-table td { padding: 7px 7px; }
    .ev-table th { white-space: normal; }
    .ev-table td.num, .ev-table th.num { text-align: right; }
    .ev-table td.num { white-space: nowrap; }
    .ev-table tr.is-sel td { background: #eef2ff; }
    .ev-sub { display: block; color: #64748b; font-size: .75rem; }
    .ev-bar { display: flex; height: 18px; border-radius: 9px; overflow: hidden; background: #e2e8f0; margin: 10px 0 12px; }
    .ev-leg { display: grid; grid-template-columns: 12px 1fr auto auto; gap: 8px; align-items: center; padding: 5px 0; border-bottom: 1px solid #f1f5f9; color: inherit; text-decoration: none; font-size: .88rem; }
    .ev-leg i { width: 12px; height: 12px; border-radius: 3px; }
    .ev-leg b { min-width: 80px; text-align: right; }
    .nomina-page .gerencial-grid-2.ev-grid { grid-template-columns: repeat(auto-fit, minmax(min(320px, 100%), 1fr)); }
    .ev-top { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(300px, 100%), 1fr)); gap: 14px; margin-top: 16px; }
    .ev-top .nomina-card { margin: 0; min-width: 0; }
    .ev-top-h { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; margin-bottom: 6px; }
    .ev-top-h h3 { margin: 0; font-size: 1rem; }
    .ev-top-h a { font-size: .8rem; white-space: nowrap; }
    .ev-item { display: flex; justify-content: space-between; gap: 10px; padding: 6px 0; border-top: 1px solid #f1f5f9; font-size: .85rem; }
    .ev-item > div:last-child { text-align: right; white-space: nowrap; }
    .ev-badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: .72rem; font-weight: 700; white-space: nowrap; }
    .ev-badge.rojo { background: #fee2e2; color: #991b1b; } .ev-badge.naranja { background: #ffedd5; color: #9a3412; }
    .ev-badge.ambar { background: #fef3c7; color: #92400e; } .ev-badge.azul { background: #e0f2fe; color: #075985; }
    .ev-badge.verde { background: #d1fae5; color: #065f46; } .ev-badge.gris { background: #f1f5f9; color: #475569; }
    .ev-scroll { max-height: 420px; overflow: auto; }
    .ev-scroll th { position: sticky; top: 0; background: #f8fafc; z-index: 1; }
    .ev-aviso { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; padding: 10px 14px; border-radius: 8px; margin-top: 12px; }
    .ev-card { margin-top: 16px; }
    .ev-card h3 { margin-top: 0; }
    #detalle { scroll-margin-top: 140px; }
</style>
@endpush

@section('content')
<div class="panel nomina-page">
    <div class="panel-header-flex">
        <div>
            <h1 style="margin:0;">Evaluación de compradores</h1>
            @include('gerencial._tabs')
            <p class="muted" style="margin:8px 0 0;">Cartera de cada comprador según sus proveedores asignados. Ventas del {{ $fecha($periodo['desde']) }} al {{ $fecha($periodo['corte']) }}.</p>
        </div>
    </div>

    @if($compradores === [])
        <div class="ev-aviso">Todavía no hay proveedores asignados a compradores.</div>
    @else
    @if($periodo['desfasado'])
        <div class="ev-aviso">La última venta sincronizada es del {{ $fecha($periodo['corte']) }}. La evaluación se calcula a esa fecha.</div>
    @endif

    <form method="GET" action="{{ route('gerencial.compradores') }}" class="nomina-card gerencial-filtros ev-form" style="margin-top:14px;">
        <input type="hidden" name="vista" value="{{ $l['vista'] }}">
        <div class="nomina-form-grid">
            <div class="field">
                <label for="ev-comprador">Comprador</label>
                <select id="ev-comprador" name="comprador" onchange="this.form.proveedor.value=''; this.form.categoria.value=''; this.form.requestSubmit();">
                    <option value="">Todos</option>
                    @foreach($compradores as $c)
                        <option value="{{ $c['clave'] }}" @selected($f['comprador'] === (string) $c['clave'])>{{ $c['nombre'] }}</option>
                    @endforeach
                    <option value="{{ Ev::SIN_ASIGNAR }}" @selected($f['comprador'] === Ev::SIN_ASIGNAR)>Sin comprador asignado</option>
                </select>
            </div>
            <div class="field">
                <label for="ev-dias">Período de ventas</label>
                <select id="ev-dias" name="dias">
                    @foreach(Ev::VENTANAS as $d)
                        <option value="{{ $d }}" @selected($f['dias'] === $d)>Últimos {{ $d }} días</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="ev-sede">Sede</label>
                <select id="ev-sede" name="sede">
                    <option value="">Todas (incluye JRZ)</option>
                    @foreach($sedes as $s)
                        <option value="{{ $s }}" @selected($f['sede'] === $s)>{{ config('inventario.display.'.$s, $s) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="ev-categoria">Categoría</label>
                <select id="ev-categoria" name="categoria">
                    <option value="">Todas</option>
                    @foreach(array_unique(array_filter(array_merge([$f['categoria']], $categorias), 'strlen')) as $cat)
                        <option value="{{ $cat }}" @selected($f['categoria'] === $cat)>{{ $cat }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="ev-proveedor">Proveedor</label>
                <select id="ev-proveedor" name="proveedor">
                    <option value="">Todos</option>
                    @foreach(array_unique(array_filter(array_merge([$f['proveedor']], $proveedores), 'strlen')) as $prov)
                        <option value="{{ $prov }}" @selected($f['proveedor'] === $prov)>{{ $prov }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="ev-antiguedad">Mucho tiempo en stock</label>
                <select id="ev-antiguedad" name="antiguedad">
                    @foreach(Ev::ANTIGUEDADES as $d)
                        <option value="{{ $d }}" @selected($f['antiguedad'] === $d)>Más de {{ $d }} días</option>
                    @endforeach
                </select>
            </div>
            <div class="field" style="display:flex;gap:8px;align-items:flex-end;">
                <button class="btn primary" type="submit">Aplicar</button>
                <a class="btn" href="{{ route('gerencial.compradores') }}">Limpiar</a>
            </div>
        </div>
    </form>

    <div class="nomina-card ev-card">
        <h3>Comparativo por comprador</h3>
        <div class="table-wrap">
            <table class="data-table ev-table">
                <thead><tr>
                    <th>Comprador</th><th class="num">Productos</th><th class="num">Ventas</th>
                    <th class="num">Inventario</th><th class="num">Se venden</th><th class="num">Rotan</th>
                    <th class="num">Quiebre</th><th class="num">Sobre stock</th><th class="num">Sin rotación</th><th class="num">+{{ $f['antiguedad'] }} días</th>
                </tr></thead>
                <tbody>
                @foreach(array_filter(array_merge($comparativo, [$sinAsignar])) as $c)
                    <tr class="{{ $f['comprador'] === (string) $c['clave'] ? 'is-sel' : '' }}">
                        <td><a href="{{ $url(['comprador' => $c['clave'], 'proveedor' => '']) }}"><strong>{{ $c['nombre'] }}</strong></a>
                            <span class="ev-sub">{{ $n($c['proveedores']) }} proveedores · {{ $n($c['categorias']) }} categorías</span></td>
                        <td class="num">{{ $n($c['productos']) }}</td>
                        <td class="num">{{ $usd($c['ventas']) }}<span class="ev-sub">{{ $c['margen'] }}% margen</span></td>
                        <td class="num">{{ $usd($c['valor']) }}<span class="ev-sub">{{ $meses($c['cobertura']) }} cobertura</span></td>
                        <td class="num">{{ $c['pct_vende'] }}%</td>
                        <td class="num">{{ $c['pct_rotan'] }}%</td>
                        <td class="num">{{ $n($c['quiebre']) }}<span class="ev-sub">{{ $c['pct_quiebre'] }}%</span></td>
                        <td class="num">{{ $n($c['sobrestock']) }}<span class="ev-sub">{{ $usd($c['exceso']) }} exceso</span></td>
                        <td class="num">{{ $usd($c['valor_no_rotan']) }}<span class="ev-sub">{{ $c['pct_inmovilizado'] }}%</span></td>
                        <td class="num">{{ $usd($c['valor_antiguos']) }}<span class="ev-sub">{{ $c['pct_antiguo'] }}%</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="muted" style="margin:8px 0 0;font-size:.8rem;">Quiebre: % de los productos vendidos. Sin rotación y +{{ $f['antiguedad'] }} días: % del valor del inventario. «Todos» no incluye los productos sin comprador asignado.</p>
    </div>

    <h2 style="margin:22px 0 0;">{{ $titulo }}
        @if($f['comprador'] !== '')<a href="{{ $url(['comprador' => '', 'proveedor' => '']) }}" style="font-size:.85rem;font-weight:600;margin-left:8px;">Ver todos</a>@endif
    </h2>
    <p class="muted" style="margin:4px 0 0;">{{ $n($kpis['productos']) }} productos activos en {{ $n($kpis['proveedores']) }} proveedores y {{ $n($kpis['categorias']) }} categorías.</p>

    <div class="ev-kpis">
        <a class="ev-kpi" href="{{ $ver('vende') }}"><span>Ventas</span><strong>{{ $usd($kpis['ventas']) }}</strong><small>{{ $n($kpis['unidades']) }} unidades</small></a>
        <div class="ev-kpi"><span>Utilidad</span><strong>{{ $usd($kpis['utilidad']) }}</strong><small>Margen {{ $kpis['margen'] }}%</small></div>
        <a class="ev-kpi" href="{{ $ver('stock') }}"><span>En stock</span><strong>{{ $n($kpis['stock']) }}</strong><small>{{ $usd($kpis['valor']) }} · {{ $n($kpis['stock_unidades']) }} und.</small></a>
        <div class="ev-kpi"><span>Cobertura</span><strong>{{ $meses($kpis['cobertura']) }}</strong><small>Meses de inventario</small></div>
        <a class="ev-kpi azul" href="{{ $ver('compras', ['compra_desde' => $periodo['desde']]) }}"><span>Comprados en el período</span><strong>{{ $n($kpis['compras']) }}</strong><small>{{ $usd($kpis['monto_compras']) }} en última compra</small></a>
    </div>
    <div class="ev-kpis">
        <a class="ev-kpi verde" href="{{ $ver('vende') }}"><span>Se venden</span><strong>{{ $n($kpis['vende']) }}</strong><small>{{ $kpis['pct_vende'] }}% de la cartera</small></a>
        <a class="ev-kpi ambar" href="{{ $ver('no_vende') }}"><span>No se venden</span><strong>{{ $n($kpis['no_vende']) }}</strong><small>{{ $usd($kpis['valor_no_vende']) }} en stock</small></a>
        <a class="ev-kpi verde" href="{{ $ver('rotan') }}"><span>Rotan</span><strong>{{ $n($kpis['rotan']) }}</strong><small>{{ $kpis['pct_rotan'] }}% de los que tienen stock</small></a>
        <a class="ev-kpi rojo" href="{{ $ver('no_rotan') }}"><span>No rotan</span><strong>{{ $n($kpis['no_rotan']) }}</strong><small>{{ $usd($kpis['valor_no_rotan']) }} ({{ $kpis['pct_inmovilizado'] }}%)</small></a>
        <a class="ev-kpi rojo" href="{{ $ver('quiebre') }}"><span>En quiebre</span><strong>{{ $n($kpis['quiebre']) }}</strong><small>Vendieron {{ $usd($kpis['ventas_quiebre']) }}</small></a>
        <a class="ev-kpi ambar" href="{{ $ver('sobrestock') }}"><span>Sobre stock</span><strong>{{ $n($kpis['sobrestock']) }}</strong><small>{{ $usd($kpis['exceso']) }} de exceso</small></a>
        <a class="ev-kpi ambar" href="{{ $ver('antiguos') }}"><span>Más de {{ $f['antiguedad'] }} días</span><strong>{{ $n($kpis['antiguos']) }}</strong><small>{{ $usd($kpis['valor_antiguos']) }} ({{ $kpis['pct_antiguo'] }}%)</small></a>
    </div>

    <div class="gerencial-grid-2 ev-grid">
        @foreach([['Rotación del stock', 'Según días desde la última venta', $rotacion, Ev::ROTACIONES, true], ['Antigüedad del stock', 'Según días desde la última compra', $edad, Ev::TRAMOS_EDAD, false]] as [$t, $sub, $grupos, $etiquetas, $enlazar])
            <div class="nomina-card" style="margin:0;">
                <h3 style="margin:0;">{{ $t }}</h3>
                <p class="muted" style="margin:2px 0 0;">{{ $sub }}. La barra muestra el valor del inventario.</p>
                <div class="ev-bar">
                    @foreach($grupos as $k => $g)
                        @if($g['valor'] > 0)<div title="{{ $etiquetas[$k] }}" style="width:{{ $g['valor'] / max(1, $kpis['valor']) * 100 }}%;background:{{ $colores[$k] }};"></div>@endif
                    @endforeach
                </div>
                @foreach($grupos as $k => $g)
                    @php $tag = $enlazar ? 'a' : 'div'; @endphp
                    <{{ $tag }} class="ev-leg" @if($enlazar) href="{{ $ver('stock', ['rotacion' => $k]) }}" @endif>
                        <i style="background:{{ $colores[$k] }};"></i><span>{{ $etiquetas[$k] }}</span>
                        <span class="muted">{{ $n($g['n']) }} prod.</span><b>{{ $usd($g['valor']) }}</b>
                    </{{ $tag }}>
                @endforeach
            </div>
        @endforeach
    </div>

    <div class="ev-top">
        @foreach(['vende' => 'Más vendidos', 'quiebre' => 'Quiebres con más venta', 'sobrestock' => 'Mayor sobre stock', 'no_rotan' => 'Más dinero sin rotar', 'antiguos' => 'Más de '.$f['antiguedad'].' días en stock', 'compras' => 'Últimos productos comprados'] as $vista => $t)
            <div class="nomina-card">
                <div class="ev-top-h"><h3>{{ $t }}</h3><a href="{{ $ver($vista, $vista === 'antiguos' ? ['orden' => 'valor'] : []) }}">Ver todos</a></div>
                @forelse($destacados[$vista] as $p)
                    <div class="ev-item">
                        <div>{{ $p['nombre'] }}<span class="ev-sub">{{ $p['codigo'] }} · {{ $p['proveedor'] }}</span></div>
                        <div>
                        @switch($vista)
                            @case('vende') @case('quiebre') <strong>{{ $usd($p['ventas']) }}</strong><span class="ev-sub">{{ $n($p['unidades']) }} und. · stock {{ $n($p['stock']) }}</span> @break
                            @case('sobrestock') <strong>{{ $usd($p['exceso']) }}</strong><span class="ev-sub">{{ $meses($p['cobertura']) }} · stock {{ $n($p['stock']) }}</span> @break
                            @case('no_rotan') <strong>{{ $usd($p['valor']) }}</strong><span class="ev-sub">{{ $p['dias_venta'] === null ? 'Nunca vendido' : $n($p['dias_venta']).' días sin venta' }}</span> @break
                            @case('antiguos') <strong>{{ $usd($p['valor']) }}</strong><span class="ev-sub">{{ $n($p['dias_compra']) }} días</span> @break
                            @default <strong>{{ $fecha($p['ultima_compra']) }}</strong><span class="ev-sub">{{ $p['compra_cant'] > 0 ? $n($p['compra_cant']).' und. · '.$usd($p['compra_monto']) : 'stock '.$n($p['stock']) }}</span>
                        @endswitch
                        </div>
                    </div>
                @empty
                    <p class="muted">Sin productos.</p>
                @endforelse
            </div>
        @endforeach
    </div>

    @foreach([['categoria', 'Por categoría', $porCategoria], ['proveedor', 'Por proveedor', $porProveedor]] as [$campo, $t, $grupos])
        <div class="nomina-card ev-card">
            <h3>{{ $t }} ({{ $n(count($grupos)) }})
                @if($f[$campo] !== '')<a href="{{ $url([$campo => '']) }}" style="font-size:.85rem;margin-left:8px;">Quitar filtro</a>@endif
            </h3>
            <div class="table-wrap ev-scroll">
                <table class="data-table ev-table">
                    <thead><tr>
                        <th>{{ $campo === 'categoria' ? 'Categoría' : 'Proveedor' }}</th><th class="num">Productos</th><th class="num">Ventas</th>
                        <th class="num">Inventario</th><th class="num">Se venden</th><th class="num">No se venden</th>
                        <th class="num">No rotan</th><th class="num">Quiebre</th><th class="num">Sobre stock</th><th class="num">+{{ $f['antiguedad'] }} días</th>
                    </tr></thead>
                    <tbody>
                    @forelse($grupos as $g)
                        <tr>
                            <td><a href="{{ $url([$campo => $g['nombre']]) }}">{{ $g['nombre'] }}</a></td>
                            <td class="num">{{ $n($g['productos']) }}</td>
                            <td class="num">{{ $usd($g['ventas']) }}@if($g['ventas'] > 0)<span class="ev-sub">{{ $g['margen'] }}% margen</span>@endif</td>
                            <td class="num">{{ $usd($g['valor']) }}@if($g['cobertura'] !== null)<span class="ev-sub">{{ $meses($g['cobertura']) }} cobertura</span>@endif</td>
                            @foreach(['vende', 'no_vende', 'no_rotan', 'quiebre', 'sobrestock', 'antiguos'] as $v)
                                <td class="num">@if($g[$v] > 0)<a href="{{ $ver($v, [$campo => $g['nombre']]) }}">{{ $n($g[$v]) }}</a>@else<span class="muted">0</span>@endif</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="10" class="muted">No hay productos con estos filtros.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endforeach

    <div class="nomina-card ev-card" id="detalle">
        <div class="ev-top-h">
            <h3 style="font-size:1.15rem;">Detalle de productos: {{ Ev::VISTAS[$l['vista']][0] }} ({{ $n($detalle->total()) }})</h3>
            <a class="btn" href="{{ route('gerencial.compradores.export', array_filter($f + $l, fn ($v) => $v !== '' && $v !== null)) }}">Exportar Excel</a>
        </div>
        <nav class="gerencial-tabs">
            @foreach(Ev::VISTAS as $v => [$etq])
                <a href="{{ $ver($v) }}" class="{{ $l['vista'] === $v ? 'is-active' : '' }}">{{ $etq }}@if($v !== 'compras') ({{ $n($v === 'todos' ? $kpis['productos'] : $kpis[$v]) }})@endif</a>
            @endforeach
        </nav>
        <form method="GET" action="{{ route('gerencial.compradores') }}#detalle" class="gerencial-filtros ev-form">
            @foreach($f as $k => $v)@if($v !== '')<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif @endforeach
            <input type="hidden" name="vista" value="{{ $l['vista'] }}">
            <div class="nomina-form-grid" style="margin-bottom:12px;">
                <div class="field"><label for="ev-buscar">Producto</label><input id="ev-buscar" name="buscar" value="{{ $l['buscar'] }}" placeholder="Código o nombre"></div>
                <div class="field"><label for="ev-orden">Ordenar por</label>
                    <select id="ev-orden" name="orden">@foreach(Ev::ORDENES as $k => $etq)<option value="{{ $k }}" @selected($l['orden'] === $k)>{{ $etq }}</option>@endforeach</select></div>
                <div class="field"><label for="ev-rot">Rotación</label>
                    <select id="ev-rot" name="rotacion"><option value="">Todas</option>@foreach(Ev::ROTACIONES as $k => $etq)<option value="{{ $k }}" @selected($l['rotacion'] === $k)>{{ $etq }}</option>@endforeach</select></div>
                @if($esCompras)
                    <div class="field"><label for="ev-cd">Comprado desde</label><input id="ev-cd" type="date" name="compra_desde" value="{{ $l['compra_desde'] }}"></div>
                    <div class="field"><label for="ev-ch">Comprado hasta</label><input id="ev-ch" type="date" name="compra_hasta" value="{{ $l['compra_hasta'] }}"></div>
                @endif
                <div class="field"><button class="btn primary" type="submit">Filtrar</button></div>
            </div>
        </form>
        <div class="table-wrap">
            <table class="data-table ev-table">
                <thead><tr>
                    @if($esCompras)<th>Fecha compra</th>@endif
                    <th>Producto</th><th>Proveedor / categoría</th><th>Estado</th>
                    @if($esCompras)<th class="num">Cant. comprada</th><th class="num">Monto compra</th>@endif
                    <th class="num">Stock</th><th class="num">Valor stock</th><th class="num">Vendido</th><th class="num">Ventas</th>
                    <th class="num">Cobertura</th>
                    @if($l['vista'] === 'sobrestock')<th class="num">Exceso</th>@endif
                    <th>Última venta</th>
                    @unless($esCompras)<th>Última compra</th>@endunless
                </tr></thead>
                <tbody>
                @forelse($detalle as $p)
                    @php $estado = $svc->estado($p); @endphp
                    <tr>
                        @if($esCompras)<td style="white-space:nowrap;"><strong>{{ $fecha($p['ultima_compra']) }}</strong><span class="ev-sub">{{ $hace($p['dias_compra']) }}</span></td>@endif
                        <td>{{ $p['nombre'] }}<span class="ev-sub">{{ $p['codigo'] }}@if($f['comprador'] === '') · {{ $compradores[$p['comprador']]['nombre'] ?? '' }}@endif</span></td>
                        <td>{{ $p['proveedor'] }}<span class="ev-sub">{{ $p['categoria'] }}</span></td>
                        <td><span class="ev-badge {{ $tonos[$estado] }}">{{ $estado }}</span></td>
                        @if($esCompras)
                            <td class="num">{{ $p['compra_cant'] > 0 ? $n($p['compra_cant']) : '—' }}</td>
                            <td class="num">{{ $p['compra_monto'] > 0 ? $usd2($p['compra_monto']) : '—' }}</td>
                        @endif
                        <td class="num">{{ $n($p['stock']) }}</td>
                        <td class="num">{{ $usd2($p['valor']) }}</td>
                        <td class="num">{{ $n($p['unidades']) }}</td>
                        <td class="num">{{ $usd2($p['ventas']) }}</td>
                        <td class="num">{{ $meses($p['cobertura']) }}</td>
                        @if($l['vista'] === 'sobrestock')<td class="num">{{ $usd2($p['exceso']) }}</td>@endif
                        <td style="white-space:nowrap;">{{ $p['ultima_venta'] ? $fecha($p['ultima_venta']) : 'Nunca' }}@if($p['ultima_venta'])<span class="ev-sub">{{ $hace($p['dias_venta']) }}</span>@endif</td>
                        @unless($esCompras)<td style="white-space:nowrap;">{{ $fecha($p['ultima_compra']) }}@if($p['ultima_compra'])<span class="ev-sub">{{ $hace($p['dias_compra']) }}</span>@endif</td>@endunless
                    </tr>
                @empty
                    <tr><td colspan="12" class="muted">No hay productos en este listado.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $detalle->onEachSide(1)->links('pagination::bootstrap-4') }}
    </div>

    <details class="nomina-card ev-card">
        <summary style="cursor:pointer;font-weight:700;">Cómo se calcula</summary>
        <ul class="muted" style="line-height:1.6;">
            <li><strong>Cartera:</strong> productos de los proveedores asignados al comprador que tienen stock, se vendieron o se compraron en el período.</li>
            <li><strong>Se venden / No se venden:</strong> con unidades netas vendidas en el período, o con stock y sin ventas en el período. Las devoluciones se restan.</li>
            <li><strong>Rotan / No rotan:</strong> productos con stock cuya última venta fue hace {{ Ev::DIAS_SIN_ROTACION }} días o menos, o hace más (o nunca). Si se compró hace {{ Ev::DIAS_NUEVO }} días o menos y no ha rotado, cuenta como recién comprado.</li>
            <li><strong>Quiebre:</strong> se vendió en el período y hoy no tiene stock. Se omiten los productos excluidos de compras.</li>
            <li><strong>Sobre stock:</strong> se vende, pero el stock alcanza para más de {{ Ev::MESES_SOBRESTOCK }} meses (crítico sobre {{ Ev::MESES_CRITICO }}). El exceso es el valor por encima de {{ Ev::MESES_SOBRESTOCK }} meses.</li>
            <li><strong>Mucho tiempo en stock:</strong> tiene stock y su última compra fue hace más de {{ $f['antiguedad'] }} días.</li>
            <li><strong>Últimas compras:</strong> se guarda la última compra de cada producto (fecha, cantidad y costo). La compra es de toda la empresa; al filtrar una sede, el indicador solo cuenta los productos con stock o ventas en ella.</li>
            <li><strong>Inventario y cobertura:</strong> stock por costo. La cobertura de la cartera es ese valor dividido entre el costo mensual de lo vendido.</li>
        </ul>
    </details>
    @endif
</div>
@endsection

@push('scripts')
<script>
// Envío propio: el combinador global de filtros conservaría la página y los filtros anteriores.
document.querySelectorAll('form.ev-form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        e.stopPropagation();
        const destino = new URL(form.getAttribute('action'), location.origin);
        const params = new URLSearchParams();
        new FormData(form).forEach(function (v, k) { if (v !== '') params.append(k, v); });
        location.href = destino.pathname + '?' + params.toString() + destino.hash;
    });
});
</script>
@endpush
