@php
    $P = $panel;
    $t = $P['total'];
    $m = fn ($v, $d = 0) => '$'.number_format((float) $v, $d);
    $n = fn ($v) => number_format((float) $v);
    $delta = $t['delta_ventas_usd'];
    $url = fn (array $x) => route('admin.dashboard', array_filter($x + ['periodo' => $P['periodo'], 'sede' => $P['sedeSel']]));
    $cats = collect($P['categorias']);
    $catTotal = max(0.01, (float) $t['ventas_usd']);
    $colores = ['#1a4273', '#0d9488', '#ea580c', '#7c3aed', '#ca8a04', '#db2777', '#0284c7', '#94a3b8'];
    $kpis = [
        ['Venta neta', $m($t['ventas_usd']), $delta === null ? 'Sin comparación' : (($delta > 0 ? '▲ +' : '▼ ').number_format($delta, 1).'% vs período anterior'), $delta !== null && $delta < 0 ? '#dc2626' : '#16a34a'],
        ['Facturas', $n($t['facturas']), 'Ticket promedio '.$m($t['ticket'], 2), '#1a4273'],
        ['Utilidad', $m($t['margen_usd']), 'Margen '.number_format($t['margen_pct'], 1).'% de la venta', '#0d9488'],
        ['Devoluciones', $m($t['devoluciones_usd']), $n($t['devoluciones']).' notas · '.number_format($t['dev_pct'], 1).'% de la venta', '#ea580c'],
        ['Unidades vendidas', $n($t['unidades']), 'Unidades netas de devoluciones', '#7c3aed'],
        ['Inventario a costo', $m($t['inventario_valor']), $n($t['inventario_unidades']).' unidades · '.$n($P['skus']).' productos con stock', '#0284c7'],
    ];
    $alertas = [
        ['Sin venta hace 90 días', $P['alertas']['sin_venta']['n'], $m($P['alertas']['sin_venta']['valor']).' a costo', '#64748b', 'pgSinVenta'],
        ['Por agotarse (≤ 7 días)', $P['alertas']['por_agotar'], number_format($P['alertas']['agotados'] ?? 0).' ya en cero · ritmo al '.\Carbon\Carbon::parse($P['ritmoHasta'])->format('d/m'), '#dc2626', 'pgAgotar'],
        ['Exceso de stock (≥ 120 días)', $P['alertas']['exceso'], $m($P['alertas']['valor_exceso'] ?? 0).' a costo', '#ca8a04', 'pgExceso'],
        ['Lotes vencidos', $P['alertas']['vencidos'], 'Productos por sede', '#991b1b', 'pgLotes'],
        ['Lotes por vencer (30 días)', $P['alertas']['por_vencer'], 'Productos por sede', '#ea580c', 'pgLotes'],
    ];
@endphp
<style>
    .pg { display:flex; flex-direction:column; gap:18px; margin:20px 0 28px; }
    .pg-top { display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; }
    .pg-top h2, .pg h3 { margin:0; color:#1e293b; }
    .pg-top h2 { font-size:1.15rem; }
    .pg h3 { font-size:1rem; margin-bottom:10px; }
    .pg-chips { display:flex; gap:6px; flex-wrap:wrap; }
    .pg-chips a { padding:5px 12px; border-radius:99px; border:1px solid #cbd5e1; color:#475569; text-decoration:none; font-size:.82rem; font-weight:600; background:#fff; }
    .pg-chips a.on { background:#1a4273; border-color:#1a4273; color:#fff; }
    .pg-k { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; }
    .pg-k div, .pg-a a { background:#fff; border:1px solid #e2e8f0; border-left:4px solid var(--c); border-radius:10px; padding:12px 14px; }
    .pg-k span, .pg-a span { display:block; font-size:.74rem; font-weight:700; text-transform:uppercase; color:#64748b; }
    .pg-k strong { display:block; font-size:1.35rem; color:#0f172a; margin:3px 0; font-variant-numeric:tabular-nums; }
    .pg-k small, .pg-a small, .pg .sub { color:#64748b; font-size:.78rem; }
    .pg-a { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; }
    .pg-a a { text-decoration:none; color:inherit; }
    .pg-a strong { display:block; font-size:1.25rem; color:var(--c); }
    .pg-dos { display:grid; grid-template-columns:repeat(auto-fit, minmax(min(100%, 380px), 1fr)); gap:18px; }
    .pg-card { background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:16px; min-width:0; }
    .pg-scroll { overflow:auto; }
    .pg table { width:100%; border-collapse:collapse; font-size:.82rem; }
    .pg-scroll table { min-width:980px; }
    .pg th { text-align:left; background:#f8fafc; color:#475569; font-size:.72rem; text-transform:uppercase; padding:7px; white-space:nowrap; }
    .pg td { padding:7px; border-top:1px solid #f1f5f9; vertical-align:top; }
    .pg .r { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
    .pg tr.tot td { font-weight:700; background:#f8fafc; }
    .pg-bar { display:flex; align-items:center; gap:8px; }
    .pg-bar i { height:8px; border-radius:99px; background:#1a4273; min-width:2px; }
    .pg-cat { display:grid; grid-template-columns:minmax(0,1fr) auto; gap:4px 10px; font-size:.82rem; align-items:center; }
    .pg-cat .b { grid-column:1 / -1; height:7px; background:#e2e8f0; border-radius:99px; overflow:hidden; margin-bottom:4px; }
    .pg-cat .b i { display:block; height:100%; }
    .pg-up { color:#16a34a; } .pg-down { color:#dc2626; }
    .pg-sede { color:inherit; font-weight:700; text-decoration:none; }
</style>

<section class="pg" data-tour="panel-gerencial">
    <div class="pg-top">
        <div>
            <h2>Resumen gerencial{{ $P['sedeSel'] ? ' · '.$P['sedeSel'] : '' }}</h2>
            <div class="sub">{{ $P['etiqueta'] }} · ventas netas de devoluciones</div>
            @if(!empty($P['periodoIncompleto']))
                <div class="sub" style="color:#b45309;font-weight:700;">Las ventas llegan hasta el {{ \Carbon\Carbon::parse($P['ultimaVenta'])->format('d/m/Y') }}. La comparación usa el período completo.</div>
            @endif
        </div>
        <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
            <div class="pg-chips">
                @foreach($P['periodos'] as $k => $v)<a href="{{ $url(['periodo' => $k]) }}" class="{{ $P['periodo'] === $k ? 'on' : '' }}">{{ $v }}</a>@endforeach
            </div>
            <div class="pg-chips">
                <a href="{{ $url(['sede' => '']) }}" class="{{ $P['sedeSel'] ? '' : 'on' }}">Todas</a>
                @foreach($P['sedes'] as $s)
                    <a href="{{ $url(['sede' => $s]) }}" class="{{ $P['sedeSel'] === $s ? 'on' : '' }}">{{ $s }}</a>
                @endforeach
            </div>
            @accesible('gerencial.dashboard')
                <a href="{{ route('gerencial.dashboard', array_filter(['periodo' => $P['periodo'], 'sede' => $P['sedeSel']])) }}" class="btn secondary">Ver detalle gerencial</a>
            @endaccesible
        </div>
    </div>

    <div class="pg-k">
        @foreach($kpis as [$l, $v, $s, $c])<div style="--c:{{ $c }}"><span>{{ $l }}</span><strong>{{ $v }}</strong><small @if($l === 'Venta neta') style="color:{{ $c }};font-weight:700;" @endif>{{ $s }}</small></div>@endforeach
    </div>

    <div class="pg-a">
        @foreach($alertas as [$l, $v, $s, $c, $id])<a href="#{{ $id }}" style="--c:{{ $c }}"><span>{{ $l }}</span><strong>{{ $n($v) }}</strong><small>{{ $s }}</small></a>@endforeach
    </div>

    <div class="pg-card">
        <h3>Ventas por día</h3>
        <div class="sub">Línea punteada: mismo número de días del período anterior.</div>
        <div style="height:260px; margin-top:8px;"><canvas id="pgDiario"></canvas></div>
    </div>

    <div class="pg-card">
        <h3>Sedes</h3>
        <div class="pg-scroll"><table>
            <thead><tr><th>Sede</th><th class="r">Venta neta</th><th style="width:16%;">Participación</th><th class="r">vs anterior</th><th class="r">Facturas</th><th class="r">Ticket</th><th class="r">Margen</th><th class="r">Devol.</th><th class="r">Inventario</th><th class="r">Und. stock</th><th class="r">Productos</th></tr></thead>
            <tbody>
            @php $maxV = max(1, collect($P['porSede'])->max('ventas_usd')); @endphp
            @foreach(collect($P['porSede'])->sortByDesc('ventas_usd') as $f)
                @php $part = $t['ventas_usd'] > 0 ? $f['ventas_usd'] / $t['ventas_usd'] * 100 : 0; @endphp
                <tr>
                    <td><a class="pg-sede" href="{{ $url(['sede' => $f['sede']]) }}">{{ $f['sede'] }}</a></td>
                    <td class="r"><strong>{{ $m($f['ventas_usd']) }}</strong></td>
                    <td><div class="pg-bar"><i style="width:{{ max(0, $f['ventas_usd']) / $maxV * 100 }}%"></i><span>{{ number_format($part, 1) }}%</span></div></td>
                    <td class="r {{ ($f['delta_ventas_usd'] ?? 0) < 0 ? 'pg-down' : 'pg-up' }}">{{ $f['delta_ventas_usd'] === null ? '—' : (($f['delta_ventas_usd'] > 0 ? '+' : '').number_format($f['delta_ventas_usd'], 1).'%') }}</td>
                    <td class="r">{{ $n($f['facturas']) }}</td>
                    <td class="r">{{ $m($f['ticket'], 2) }}</td>
                    <td class="r">{{ number_format($f['margen_pct'], 1) }}%</td>
                    <td class="r">{{ number_format($f['dev_pct'], 1) }}%</td>
                    <td class="r">{{ $m($f['inventario_valor']) }}</td>
                    <td class="r">{{ $n($f['inventario_unidades']) }}</td>
                    <td class="r">{{ $n($f['skus']) }}</td>
                </tr>
            @endforeach
                <tr class="tot"><td>Total</td><td class="r">{{ $m($t['ventas_usd']) }}</td><td></td><td class="r">{{ $delta === null ? '—' : number_format($delta, 1).'%' }}</td><td class="r">{{ $n($t['facturas']) }}</td><td class="r">{{ $m($t['ticket'], 2) }}</td><td class="r">{{ number_format($t['margen_pct'], 1) }}%</td><td class="r">{{ number_format($t['dev_pct'], 1) }}%</td><td class="r">{{ $m($t['inventario_valor']) }}</td><td class="r">{{ $n($t['inventario_unidades']) }}</td><td class="r">{{ $n($P['skus']) }}</td></tr>
            </tbody>
        </table></div>
    </div>

    <div class="pg-dos">
        <div class="pg-card">
            <h3>Ventas y stock por sede</h3>
            <div style="height:280px;"><canvas id="pgSedes"></canvas></div>
        </div>
        <div class="pg-card">
            <h3>Ventas por categoría</h3>
            <div class="pg-cat">
                @forelse($cats as $i => $c)
                    <span>{{ $c['nombre'] }}</span><strong>{{ $m($c['ventas']) }} · {{ number_format($c['ventas'] / $catTotal * 100, 1) }}%</strong>
                    <div class="b"><i style="width:{{ max(0, $c['ventas']) / max(1, $cats->max('ventas')) * 100 }}%; background:{{ $colores[$i % 8] }}"></i></div>
                @empty<p class="sub">Sin ventas en el período.</p>@endforelse
            </div>
        </div>
    </div>

    <div class="pg-dos">
        @foreach(['productos' => 'Productos más vendidos', 'vendedores' => 'Mejores vendedores'] as $k => $titulo)
        <div class="pg-card">
            <h3>{{ $titulo }}</h3>
            <table><tbody>
                @forelse($P['tops'][$k] ?? [] as $i => $x)
                    <tr><td style="width:24px;color:#94a3b8;">{{ $i + 1 }}</td><td>{{ $x['nombre'] }}</td><td class="r">{{ $n($x['unidades']) }} und</td><td class="r"><strong>{{ $m($x['ventas_usd']) }}</strong></td></tr>
                @empty<tr><td class="sub">Sin ventas en el período.</td></tr>@endforelse
            </tbody></table>
        </div>
        @endforeach
    </div>

    <div class="pg-dos">
        <div class="pg-card" id="pgAgotar">
            <h3>Por agotarse</h3><div class="sub">Con existencia y menos de 7 días de stock, ordenados por lo que más se vendió hasta el {{ \Carbon\Carbon::parse($P['ritmoHasta'])->format('d/m/Y') }}.</div>
            <table><tbody>
                @forelse($P['porAgotar'] as $x)<tr><td>{{ $x['nombre'] }}<div class="sub">{{ $x['sede'] }}</div></td><td class="r">{{ $n($x['existencia']) }} und</td><td class="r pg-down"><strong>{{ $x['cobertura'] }} días</strong></td></tr>
                @empty<tr><td class="sub">Ningún producto por agotarse.</td></tr>@endforelse
            </tbody></table>
        </div>
        <div class="pg-card" id="pgExceso">
            <h3>Exceso de stock</h3><div class="sub">Más de 120 días de stock al ritmo de los 30 días hasta el {{ \Carbon\Carbon::parse($P['ritmoHasta'])->format('d/m/Y') }}.</div>
            <table><tbody>
                @forelse($P['exceso'] as $x)<tr><td>{{ $x['nombre'] }}<div class="sub">{{ $x['sede'] }}</div></td><td class="r">{{ $n($x['cobertura']) }} días</td><td class="r"><strong>{{ $m($x['valor']) }}</strong></td></tr>
                @empty<tr><td class="sub">Sin excesos detectados.</td></tr>@endforelse
            </tbody></table>
        </div>
        <div class="pg-card" id="pgSinVenta">
            <h3>Sin venta hace 90 días</h3><div class="sub">Mayor valor inmovilizado a costo.</div>
            <table><tbody>
                @forelse($P['sinVenta'] as $x)<tr><td>{{ $x['nombre'] }}<div class="sub">{{ $x['sede'] }} · {{ $x['ultima'] ? 'última venta '.$x['ultima'] : 'nunca vendido' }}</div></td><td class="r">{{ $n($x['existencia']) }} und</td><td class="r"><strong>{{ $m($x['valor']) }}</strong></td></tr>
                @empty<tr><td class="sub">Sin productos detenidos.</td></tr>@endforelse
            </tbody></table>
        </div>
        <div class="pg-card" id="pgLotes">
            <h3>Vencimientos</h3><div class="sub">Lotes vencidos o que vencen en 30 días.</div>
            <table><tbody>
                @forelse($P['lotes'] as $x)<tr><td>{{ $x['nombre'] }}<div class="sub">{{ $x['sede'] }} · {{ $n($x['cantidad']) }} und</div></td><td class="r {{ $x['dias'] < 0 ? 'pg-down' : '' }}"><strong>{{ $x['dias'] < 0 ? 'Venció hace '.abs($x['dias']).' d' : ($x['dias'] === 0 ? 'Vence hoy' : 'Vence en '.$x['dias'].' d') }}</strong><div class="sub">{{ $x['fecha'] }}</div></td></tr>
                @empty<tr><td class="sub">No hay lotes vencidos ni por vencer.</td></tr>@endforelse
            </tbody></table>
        </div>
    </div>
</section>

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const diario = @json($P['diario']), anterior = @json($P['anterior']);
    const sedes = @json(collect($P['porSede'])->sortByDesc('ventas_usd')->values());
    const usd = v => '$' + Number(v).toLocaleString('en-US', { maximumFractionDigits: 0 });
    new Chart(document.getElementById('pgDiario'), {
        data: { labels: diario.map(d => d.fecha.slice(5)), datasets: [
            { type: 'bar', label: 'Período', data: diario.map(d => d.ventas_usd), backgroundColor: 'rgba(26,66,115,.8)', borderRadius: 4 },
            { type: 'line', label: 'Período anterior', data: anterior, borderColor: '#ea580c', borderDash: [5, 4], pointRadius: 0, tension: .3 },
        ] },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { ticks: { callback: usd } } }, plugins: { tooltip: { callbacks: { label: c => c.dataset.label + ': ' + usd(c.raw) } } } },
    });
    new Chart(document.getElementById('pgSedes'), {
        type: 'bar',
        data: { labels: sedes.map(s => s.sede), datasets: [
            { label: 'Venta neta', data: sedes.map(s => s.ventas_usd), backgroundColor: '#1a4273', yAxisID: 'y' },
            { label: 'Inventario a costo', data: sedes.map(s => s.inventario_valor), backgroundColor: '#7dd3fc', yAxisID: 'y1' },
        ] },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { ticks: { callback: usd } }, y1: { position: 'right', grid: { display: false }, ticks: { callback: usd } } } },
    });
});
</script>
@endpush
