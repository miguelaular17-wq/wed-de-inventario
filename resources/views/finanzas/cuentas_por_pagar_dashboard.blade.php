@extends('layouts.app')
@section('title', 'Cuentas por Pagar · Dashboard')

@section('content')
@php
    $S = \App\Services\Finanzas\CuentasPorPagarDashboardService::class;
    $sim = $moneda === 'BS' ? 'Bs. ' : '$';
    $m = fn ($v) => $sim.number_format((float) $v, 2);
    $p = fn ($v) => number_format((float) $v, 1).'%';
    $de = fn ($v) => $resumen['total'] > 0 ? $v / $resumen['total'] * 100 : 0;
    $url = fn (array $x = []) => route('finanzas.cuentas_por_pagar.dashboard', $x + ['mes' => $mes, 'origen' => $origen, 'moneda' => $moneda]);
    $periodo = $mes === 'todos' ? 'del período' : 'del mes';
    $colores = ['#1a4273', '#ea580c', '#0d9488', '#7c3aed', '#ca8a04', '#db2777', '#0284c7', '#65a30d'];
    $nombresEstado = ['pendiente' => 'Pendiente', 'parcial' => 'Abono parcial', 'pagada' => 'Pagada'];
    $top = $proveedores->take(8);
    $resto = $proveedores->slice(8);
    $trozos = $top->values()->map(fn ($x, $i) => ['n' => $x['proveedor'], 'pct' => $x['pct'], 'c' => $colores[$i]])->all();
    if ($resto->isNotEmpty()) {
        $trozos[] = ['n' => 'Otros '.$resto->count().' proveedores', 'pct' => round($resto->sum('pct'), 2), 'c' => '#cbd5e1'];
    }
    $acum = 0; $grad = [];
    foreach ($trozos as $i => $t) {
        $fin = $i === count($trozos) - 1 ? 100 : $acum + $t['pct'];
        $grad[] = "{$t['c']} {$acum}% {$fin}%";
        $acum = $fin;
    }
    $maxEvo = max(1, (float) $evolucion->max('total'));
    $filasJs = $facturas->map(fn ($f) => ['pagar' => $puedeEditar ? $f['pagar'] : null] + $f)->values();
@endphp
<style>
    .cxd { display:flex; flex-direction:column; gap:16px; }
    .cxd h2 { margin:0; font-size:1.05rem; color:#1a4273; }
    .cxd .sub { margin:3px 0 0; color:#64748b; font-size:.84rem; }
    .cxd-filtros { display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end; }
    .cxd-filtros label { display:flex; flex-direction:column; gap:4px; font-size:.78rem; font-weight:700; color:#475569; margin:0; }
    .cxd select, .cxd input[type=search] { padding:7px 10px; border:1px solid #cbd5e1; border-radius:6px; background:#fff; font-size:.88rem; color:#0f172a; }
    .cxd-kpis { display:grid; grid-template-columns:repeat(5, minmax(0, 1fr)); gap:10px; }
    @media (max-width:900px) { .cxd-kpis { grid-template-columns:repeat(2, minmax(0, 1fr)); } }
    .cxd-kpi { display:flex; flex-direction:column; justify-content:flex-start; align-items:flex-start; text-align:left; background:#fff; border:1px solid #e2e8f0; border-top:4px solid var(--c); border-radius:10px; padding:12px 14px; font:inherit; color:inherit; }
    button.cxd-kpi { cursor:pointer; }
    button.cxd-kpi:hover { box-shadow:0 4px 12px rgba(15,23,42,.1); }
    .cxd-kpi span { display:block; font-size:.76rem; font-weight:700; text-transform:uppercase; color:#64748b; }
    .cxd-kpi strong { display:block; font-size:clamp(1.05rem, 1.8vw, 1.45rem); color:var(--c); margin:4px 0 2px; font-variant-numeric:tabular-nums; }
    .cxd-kpi small { color:#64748b; font-size:.8rem; }
    .cxd-dos { display:grid; grid-template-columns:repeat(auto-fit, minmax(min(100%, 420px), 1fr)); gap:16px; }
    .cxd-dona { display:flex; gap:20px; align-items:center; flex-wrap:wrap; margin-top:14px; }
    .cxd-aro { width:170px; height:170px; border-radius:50%; flex:none; display:grid; place-items:center; }
    .cxd-aro div { width:112px; height:112px; border-radius:50%; background:#fff; display:flex; flex-direction:column; align-items:center; justify-content:center; text-align:center; font-size:.75rem; color:#64748b; }
    .cxd-aro b { color:#0f172a; font-size:.9rem; }
    .cxd-ley { flex:1; min-width:200px; display:grid; grid-template-columns:minmax(0, 1fr); gap:5px; font-size:.82rem; }
    .cxd-ley div { display:flex; gap:8px; align-items:center; }
    .cxd-ley i { width:10px; height:10px; border-radius:3px; flex:none; }
    .cxd-ley span { flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .cxd-evo { display:flex; gap:6px; align-items:flex-end; height:190px; margin-top:14px; }
    .cxd-evo a { flex:1; min-width:0; height:100%; display:flex; flex-direction:column; justify-content:flex-end; align-items:center; text-decoration:none; color:#64748b; font-size:.7rem; }
    .cxd-evo a.act { color:#9a3412; font-weight:800; }
    .cxd-evo .col { width:100%; max-width:38px; display:flex; flex-direction:column; border-radius:4px 4px 0 0; overflow:hidden; margin-bottom:4px; }
    .cxd-evo a.act .col { outline:2px solid #9a3412; outline-offset:1px; }
    .cxd-cab { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:12px; }
    .cxd-scroll { max-height:520px; overflow:auto; }
    .cxd table { width:100%; min-width:0; font-size:.84rem; }
    .cxd table th, .cxd table td { padding:8px; }
    #cxdFacturas { scroll-margin-top:80px; }
    .cxd th { position:sticky; top:0; z-index:1; background:#f1f5f9; white-space:nowrap; }
    .cxd th[data-k] { cursor:pointer; user-select:none; }
    .cxd .n { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
    .cxd tfoot td { font-weight:700; background:#f8fafc; position:sticky; bottom:0; }
    .cxd tr[data-prov] { cursor:pointer; }
    .cxd tr[data-prov]:hover td { background:#fff7ed; }
    .cxd-bar { display:flex; align-items:center; gap:8px; min-width:130px; }
    .cxd-bar div { flex:1; height:8px; background:#e2e8f0; border-radius:99px; overflow:hidden; }
    .cxd-bar i { display:block; height:100%; background:#ea580c; }
    .cxd-bar b { width:52px; text-align:right; font-variant-numeric:tabular-nums; }
    .cxd-chips { display:flex; gap:6px; flex-wrap:wrap; }
    .cxd-chips button { border:1px solid #cbd5e1; background:#fff; color:#475569; border-radius:99px; padding:5px 12px; font-size:.8rem; font-weight:600; cursor:pointer; }
    .cxd-chips button.on { background:#1a4273; border-color:#1a4273; color:#fff; }
    .cxd-tag { font-size:.74rem; padding:2px 8px; border-radius:99px; white-space:nowrap; }
    .cxd-tag.pendiente { background:#ffedd5; color:#9a3412; }
    .cxd-tag.parcial { background:#fef9c3; color:#854d0e; }
    .cxd-tag.pagada { background:#dcfce7; color:#166534; }
    .cxd-vacio { text-align:center; color:#64748b; padding:24px; }
    .cxd-nota { background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af; border-radius:8px; padding:9px 12px; font-size:.82rem; }
</style>

<div class="cxd">
    <div class="panel">
        <div style="display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; align-items:flex-end;">
            <div>
                <h1 style="margin:0 0 4px; color:#9a3412;">Cuentas por Pagar</h1>
                <p class="sub">Facturas {{ $mes === 'todos' ? 'de todos los meses' : 'emitidas en '.$S::nombreMes($mes) }}</p>
            </div>
            <div class="cxd-filtros" id="cxdFiltros" data-url="{{ route('finanzas.cuentas_por_pagar.dashboard') }}">
                <label>Mes
                    <select name="mes" aria-label="Mes">
                        <option value="todos" @selected($mes === 'todos')>Todos los meses</option>
                        @foreach($meses as $mm)<option value="{{ $mm }}" @selected($mes === $mm)>{{ $S::nombreMes($mm) }}</option>@endforeach
                    </select>
                </label>
                <label>Origen
                    <select name="origen" aria-label="Origen">
                        @foreach($S::ORIGENES as $k => $v)<option value="{{ $k }}" @selected($origen === $k)>{{ $v }}</option>@endforeach
                    </select>
                </label>
                @if(count($monedas) > 1)
                <label>Moneda
                    <select name="moneda">
                        @foreach($monedas as $mo)<option value="{{ $mo }}" @selected($moneda === $mo)>{{ $mo === 'BS' ? 'Bolívares' : 'Dólares' }}</option>@endforeach
                    </select>
                </label>
                @endif
            </div>
        </div>
    </div>

    @if($mes !== 'todos' && $cartera['n'] > $estados['abierta']['n'])
        <div class="cxd-nota" style="background:#fff7ed; border-color:#fed7aa; color:#9a3412;">
            Deuda abierta acumulada de todos los meses: <strong>{{ $m($cartera['saldo']) }}</strong> en {{ number_format($cartera['n']) }} facturas.
            <a href="{{ $url(['mes' => 'todos']) }}" style="color:inherit; font-weight:700;">Ver todas</a>
        </div>
    @endif

    <div class="cxd-kpis">
        <button type="button" class="cxd-kpi" data-ir="todas" style="--c:#1a4273;">
            <span>Compras {{ $periodo }}</span><strong>{{ $m($resumen['total']) }}</strong>
            <small>{{ number_format($resumen['n']) }} {{ $resumen['n'] === 1 ? 'factura' : 'facturas' }} · {{ $proveedores->count() }} {{ $proveedores->count() === 1 ? 'proveedor' : 'proveedores' }}</small>
        </button>
        <button type="button" class="cxd-kpi" data-ir="abierta" style="--c:#c2410c;">
            <span>Facturas abiertas</span><strong>{{ number_format($estados['abierta']['n']) }}</strong>
            <small>Saldo {{ $m($estados['abierta']['saldo']) }}@if($estados['parcial']['n']) · {{ number_format($estados['parcial']['n']) }} con abono parcial @endif</small>
        </button>
        <button type="button" class="cxd-kpi" data-ir="pendiente" style="--c:#b45309;">
            <span>Pendientes</span><strong>{{ number_format($estados['pendiente']['n']) }}</strong>
            <small>Sin abono · {{ $m($estados['pendiente']['saldo']) }}</small>
        </button>
        <button type="button" class="cxd-kpi" data-ir="pagada" style="--c:#15803d;">
            <span>Facturas pagadas</span><strong>{{ number_format($estados['pagada']['n']) }}</strong>
            <small>{{ $m($estados['pagada']['total']) }}</small>
        </button>
        <div class="cxd-kpi" style="--c:#0f766e;">
            <span>Monto pagado</span><strong>{{ $m($resumen['pagado']) }}</strong>
            <small>{{ $p($de($resumen['pagado'])) }} del total @if($resumen['descuento'] > 0) · Descuentos {{ $m($resumen['descuento']) }} @endif</small>
        </div>
    </div>

    @if($enTransito['n'] > 0)
        <div class="cxd-nota">Estos totales incluyen {{ $enTransito['n'] }} {{ $enTransito['n'] === 1 ? 'factura' : 'facturas' }} de JRZ en tránsito por {{ $m($enTransito['saldo']) }}. <a href="{{ route('finanzas.cuentas_por_pagar.transito') }}">Revisar y aceptar</a>@if($origen !== 'cpp') · <a href="{{ $url(['origen' => 'cpp']) }}">Ver solo CXP</a>@endif</div>
    @endif

    @if($haySuite)
        <div class="cxd-nota">Suite JRZ solo envía las facturas que tienen saldo. Las que se pagaron por completo en Suite no están incluidas en estos totales.</div>
    @endif

    <div class="cxd-dos">
        <div class="panel">
            <h2>Participación por proveedor</h2>
            <p class="sub">Qué parte del 100% de las compras {{ $periodo }} corresponde a cada uno.</p>
            @if($trozos)
            <div class="cxd-dona">
                <div class="cxd-aro" style="background:conic-gradient({{ implode(',', $grad) }});"><div><b>{{ $sim.number_format($resumen['total']) }}</b>100%</div></div>
                <div class="cxd-ley">
                    @foreach($trozos as $t)<div><i style="background:{{ $t['c'] }};"></i><span title="{{ $t['n'] }}">{{ $t['n'] }}</span><b>{{ $p($t['pct']) }}</b></div>@endforeach
                </div>
            </div>
            @else
                <div class="cxd-vacio">No hay facturas en este período.</div>
            @endif
        </div>
        <div class="panel">
            <h2>Compras por mes</h2>
            <p class="sub"><span style="color:#ea580c;">■</span> Por pagar &nbsp; <span style="color:#16a34a;">■</span> Pagado. Haz clic en un mes para verlo.</p>
            @if($evolucion->isNotEmpty())
            <div class="cxd-evo">
                @foreach($evolucion as $e)
                    <a href="{{ $url(['mes' => $e['mes']]) }}" class="{{ $e['mes'] === $mes ? 'act' : '' }}" title="{{ $e['nombre'] }}: {{ $m($e['total']) }} · por pagar {{ $m($e['saldo']) }}">
                        <div class="col" style="height:{{ max(2, $e['total'] / $maxEvo * 85) }}%; background:#16a34a;">
                            <div style="height:{{ $e['total'] > 0 ? min(100, $e['saldo'] / $e['total'] * 100) : 0 }}%; background:#ea580c;"></div>
                        </div>
                        {{ mb_substr($e['nombre'], 0, 3) }} {{ substr($e['mes'], 2, 2) }}
                    </a>
                @endforeach
            </div>
            @else
                <div class="cxd-vacio">Sin datos.</div>
            @endif
        </div>
    </div>

    <div class="panel">
        <div class="cxd-cab">
            <div><h2>Monto por proveedor</h2><p class="sub">Haz clic en un proveedor para ver sus facturas.</p></div>
            <input type="search" id="cxdBuscarProv" placeholder="Buscar proveedor…" aria-label="Buscar proveedor">
        </div>
        <div class="cxd-scroll">
            <table class="data-table" id="cxdProv">
                <thead><tr>
                    <th data-k="proveedor">Proveedor</th>
                    <th data-k="n" class="n">Facturas</th>
                    <th data-k="abiertas" class="n">Abiertas</th>
                    <th data-k="pagadas" class="n">Pagadas</th>
                    <th data-k="total" class="n">Monto total</th>
                    <th data-k="pagado" class="n">Pagado</th>
                    <th data-k="saldo" class="n">Por pagar</th>
                    <th data-k="pct">% de compras {{ $periodo }}</th>
                    <th data-k="pct_saldo" class="n">% de la deuda</th>
                </tr></thead>
                <tbody>
                @php $maxPct = max(0.01, (float) $proveedores->max('pct')); @endphp
                @forelse($proveedores as $x)
                    <tr data-prov="{{ $x['clave'] }}" data-nombre="{{ $x['proveedor'] }}">
                        <td data-v="{{ $x['proveedor'] }}">{{ $x['proveedor'] }}</td>
                        <td class="n" data-v="{{ $x['n'] }}">{{ $x['n'] }}</td>
                        <td class="n" data-v="{{ $x['abiertas'] }}">{{ $x['abiertas'] }}</td>
                        <td class="n" data-v="{{ $x['pagadas'] }}">{{ $x['pagadas'] }}</td>
                        <td class="n" data-v="{{ $x['total'] }}"><strong>{{ $m($x['total']) }}</strong></td>
                        <td class="n" data-v="{{ $x['pagado'] }}">{{ $m($x['pagado']) }}</td>
                        <td class="n" data-v="{{ $x['saldo'] }}" style="color:{{ $x['saldo'] > 0 ? '#c2410c' : '#166534' }};">{{ $m($x['saldo']) }}</td>
                        <td data-v="{{ $x['pct'] }}"><div class="cxd-bar"><div><i style="width:{{ $x['pct'] / $maxPct * 100 }}%;"></i></div><b>{{ $p($x['pct']) }}</b></div></td>
                        <td class="n" data-v="{{ $x['pct_saldo'] }}">{{ $p($x['pct_saldo']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="cxd-vacio">No hay facturas en este período.</td></tr>
                @endforelse
                </tbody>
                @if($proveedores->isNotEmpty())
                <tfoot><tr>
                    <td>Total</td><td class="n">{{ $resumen['n'] }}</td><td class="n">{{ $resumen['abiertas'] }}</td><td class="n">{{ $resumen['pagadas'] }}</td>
                    <td class="n">{{ $m($resumen['total']) }}</td><td class="n">{{ $m($resumen['pagado']) }}</td><td class="n">{{ $m($resumen['saldo']) }}</td>
                    <td class="n">100%</td><td class="n">{{ $resumen['saldo'] > 0 ? '100%' : '—' }}</td>
                </tr></tfoot>
                @endif
            </table>
        </div>
    </div>

    <div class="panel" id="cxdFacturas">
        <div class="cxd-cab">
            <div><h2>Facturas</h2><p class="sub" id="cxdConteo"></p></div>
            <input type="search" id="cxdBuscarFac" placeholder="Buscar factura o proveedor…" aria-label="Buscar factura">
        </div>
        <div class="cxd-chips" id="cxdChips" style="margin-bottom:12px;">
            <button type="button" data-e="todas" class="on">Todas ({{ $resumen['n'] }})</button>
            <button type="button" data-e="abierta">Abiertas ({{ $estados['abierta']['n'] }})</button>
            <button type="button" data-e="pendiente">Pendientes sin abono ({{ $estados['pendiente']['n'] }})</button>
            <button type="button" data-e="parcial">Abono parcial ({{ $estados['parcial']['n'] }})</button>
            <button type="button" data-e="pagada">Pagadas ({{ $estados['pagada']['n'] }})</button>
            <button type="button" id="cxdQuitarProv" class="on" hidden></button>
        </div>
        <div class="cxd-scroll">
            <table class="data-table">
                <thead><tr><th>Fecha</th><th>Proveedor</th><th>Factura / detalle</th><th class="n">Total</th><th class="n">Pagado</th><th class="n">Por pagar</th><th>Estado</th>@if($puedeEditar)<th></th>@endif</tr></thead>
                <tbody id="cxdCuerpo"></tbody>
            </table>
        </div>
    </div>

    @if($pagos)
    <div class="panel">
        <div class="cxd-cab">
            <div>
                <h2>Pagos a proveedores en Flujo de Caja</h2>
                <p class="sub">Lo pagado {{ $mes === 'todos' ? 'en total' : 'en '.$S::nombreMes($mes) }} con «Pago proveedores» y «Compra de mercancía». Es un dato aparte y no se suma a las facturas de arriba.</p>
            </div>
            <div style="text-align:right;"><strong style="font-size:1.25rem; color:#1a4273;">{{ $m($pagos['total']) }}</strong><div class="sub">{{ number_format($pagos['n']) }} pagos</div></div>
        </div>
        <div class="cxd-scroll" style="max-height:380px;">
            <table class="data-table">
                <thead><tr><th>Proveedor</th><th class="n">Pagos</th><th class="n">Monto pagado</th><th>% de lo pagado {{ $periodo }}</th></tr></thead>
                <tbody>
                @php $maxPago = max(0.01, (float) $pagos['proveedores']->max('pct')); @endphp
                @forelse($pagos['proveedores'] as $x)
                    <tr><td>{{ $x['proveedor'] }}</td><td class="n">{{ $x['n'] }}</td><td class="n">{{ $m($x['total']) }}</td>
                        <td><div class="cxd-bar"><div><i style="width:{{ max(0, $x['pct']) / $maxPago * 100 }}%; background:#1a4273;"></i></div><b>{{ $p($x['pct']) }}</b></div></td></tr>
                @empty
                    <tr><td colspan="4" class="cxd-vacio">No hay pagos a proveedores en este período.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
(function () {
    const $ = id => document.getElementById(id);
    const filtros = $('cxdFiltros');
    filtros.addEventListener('change', () => {
        const q = new URLSearchParams();
        filtros.querySelectorAll('select').forEach(s => q.set(s.name, s.value));
        location.href = filtros.dataset.url + '?' + q;
    });

    const datos = @json($filasJs);
    const estados = @json($nombresEstado);
    const sim = @json($sim);
    const editar = @json((bool) $puedeEditar);
    const dinero = v => sim + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const f = { e: 'todas', prov: '', nombre: '' };

    function pintar() {
        const q = $('cxdBuscarFac').value.trim().toLowerCase();
        const lista = datos.filter(d =>
            (f.e === 'todas' || d.estado === f.e || (f.e === 'abierta' && d.estado !== 'pagada'))
            && (!f.prov || d.clave === f.prov)
            && (!q || (d.proveedor + ' ' + d.detalle).toLowerCase().includes(q)));
        const suma = k => lista.reduce((t, d) => t + d[k], 0);
        $('cxdConteo').textContent = lista.length + (lista.length === 1 ? ' factura' : ' facturas') + ' · Total ' + dinero(suma('total')) + ' · Por pagar ' + dinero(suma('saldo'));
        document.querySelectorAll('#cxdChips [data-e]').forEach(b => b.classList.toggle('on', b.dataset.e === f.e));
        $('cxdQuitarProv').hidden = !f.prov;
        $('cxdQuitarProv').textContent = f.nombre + ' ✕';
        $('cxdCuerpo').innerHTML = lista.map(d => `<tr>
            <td style="white-space:nowrap;">${esc(d.fecha || '-')}</td><td>${esc(d.proveedor)}</td><td>${esc(d.detalle)}<div style="font-size:.72rem;color:#64748b;">${d.origen === 'suite' ? 'Suite JRZ' : 'Finanzas'}</div></td>
            <td class="n">${dinero(d.total)}${d.descuento > 0 ? `<div style="font-size:.72rem;color:#047857;">Descuento ${dinero(d.descuento)}</div>` : ''}</td>
            <td class="n">${dinero(d.pagado)}</td><td class="n"><strong>${dinero(d.saldo)}</strong></td>
            <td><span class="cxd-tag ${d.estado}">${estados[d.estado]}</span>${d.transito ? '<div style="font-size:.72rem;color:#1e40af;margin-top:2px;">En tránsito</div>' : ''}</td>
            ${editar ? `<td>${d.pagar ? `<a href="${esc(d.pagar)}" style="background:#1a4273;color:#fff;border-radius:4px;padding:3px 8px;font-size:.8rem;text-decoration:none;">${d.transito ? 'Revisar' : 'Pagar'}</a>` : ''}</td>` : ''}
        </tr>`).join('') || `<tr><td colspan="${editar ? 8 : 7}" class="cxd-vacio">No hay facturas con este filtro.</td></tr>`;
    }
    const ir = () => { pintar(); $('cxdFacturas').scrollIntoView({ behavior: 'smooth' }); };
    document.querySelectorAll('#cxdChips [data-e]').forEach(b => b.onclick = () => { f.e = b.dataset.e; pintar(); });
    document.querySelectorAll('[data-ir]').forEach(b => b.onclick = () => { Object.assign(f, { e: b.dataset.ir, prov: '', nombre: '' }); $('cxdBuscarFac').value = ''; ir(); });
    $('cxdQuitarProv').onclick = () => { f.prov = ''; pintar(); };
    $('cxdBuscarFac').oninput = pintar;

    const tabla = $('cxdProv'), cuerpo = tabla.tBodies[0];
    cuerpo.querySelectorAll('[data-prov]').forEach(tr => tr.onclick = () => {
        Object.assign(f, { e: 'todas', prov: tr.dataset.prov, nombre: tr.dataset.nombre }); $('cxdBuscarFac').value = ''; ir();
    });
    $('cxdBuscarProv').oninput = e => {
        const q = e.target.value.trim().toLowerCase();
        cuerpo.querySelectorAll('[data-prov]').forEach(tr => tr.hidden = !tr.dataset.nombre.toLowerCase().includes(q));
    };
    tabla.querySelectorAll('th[data-k]').forEach((th, i) => th.onclick = () => {
        const texto = th.dataset.k === 'proveedor';
        const dir = th.dataset.dir ? -th.dataset.dir : (texto ? 1 : -1);
        tabla.querySelectorAll('th').forEach(o => delete o.dataset.dir);
        th.dataset.dir = dir;
        [...cuerpo.querySelectorAll('[data-prov]')]
            .sort((a, b) => dir * (texto ? a.cells[i].dataset.v.localeCompare(b.cells[i].dataset.v) : a.cells[i].dataset.v - b.cells[i].dataset.v))
            .forEach(tr => cuerpo.appendChild(tr));
    });
    pintar();
})();
</script>
@endpush
