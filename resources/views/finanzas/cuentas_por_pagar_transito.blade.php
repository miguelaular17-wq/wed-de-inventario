@extends('layouts.app')
@section('title', 'Cuentas en tránsito')

@php
    $filas = $facturas->map(fn ($f) => [
        'id' => $f->id,
        'fecha' => $f->fecha?->format('Y-m-d') ?? '',
        'fac' => (string) $f->numero_documento,
        'prov' => $f->proveedor ?: ($f->codigo_proveedor ?: 'Proveedor Suite'),
        'cod' => (string) $f->codigo_proveedor,
        'total' => (float) $f->total_usd,
        'pagado' => round((float) $f->pagos_suite_sum_monto_usd, 2),
        'saldo' => $f->saldoPorPagarUsd(),
        'credito' => (bool) $f->credito,
    ])->values();
@endphp

@section('content')
<style>
    .cxt-bar { display:flex; gap:10px; flex-wrap:wrap; align-items:center; padding:12px 16px; border-bottom:1px solid #e2e8f0; }
    .cxt-bar input, .cxt-bar select { padding:7px 10px; border:1px solid #cbd5e1; border-radius:6px; background:#fff; max-width:100%; }
    .cxt-bar input { flex:1 1 240px; }
    .cxt-b { border-radius:4px; padding:3px 10px; font-size:.8rem; cursor:pointer; border:1px solid #bae6fd; background:#e0f2fe; color:#0284c7; }
    .cxt-b.ok { background:#9a3412; border-color:#9a3412; color:#fff; margin-left:4px; }
    .cxt-msg { margin-top:12px; padding:10px 14px; border-radius:8px; border:1px solid; }
</style>
<div class="panel" style="margin-bottom:16px;">
    <h1 style="margin:0 0 6px; color:#9a3412;">Cuentas por Pagar</h1>
    @if(session('success'))
        <div class="cxt-msg" style="background:#ecfdf5; color:#166534; border-color:#a7f3d0;">{{ session('success') }} <a href="{{ route('finanzas.cuentas_por_pagar') }}">Ver en CXP</a></div>
    @endif
    @if(session('error') || $errors->any())
        <div class="cxt-msg" style="background:#fef2f2; color:#991b1b; border-color:#fecaca;">{{ session('error') ?: implode(' ', $errors->all()) }}</div>
    @endif
</div>

<div class="panel" style="padding:0; overflow:hidden; border:1.5px solid #bfdbfe;">
    <div style="padding:12px 16px; border-bottom:1px solid #bfdbfe; background:#eff6ff; display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; align-items:flex-end;">
        <div>
            <h2 style="margin:0; font-size:1rem; color:#1e40af;">Cuentas en tránsito — JRZ</h2>
            <p style="margin:4px 0 0; color:#1e40af; font-size:.85rem;">Facturas de compra que vienen de Suite JRZ. Acepta cada una para pasarla a CXP y poder pagarla.</p>
        </div>
        <div style="color:#64748b; font-size:.8rem; text-align:right;">
            {{ $syncedAt ? 'Última sincronización: '.\Illuminate\Support\Carbon::parse($syncedAt)->timezone(config('app.timezone'))->format('Y-m-d H:i') : 'Aún sin sincronizar desde JRZ' }}
            <div id="cxtConteo" style="margin-top:2px; font-weight:600; color:#1e40af;"></div>
        </div>
    </div>
    @if(! $listo)
        <p style="padding:16px; margin:0; color:#991b1b;">Falta ejecutar la migración de aceptación de cuentas por pagar.</p>
    @else
    <div class="cxt-bar">
        <input type="search" id="cxtQ" placeholder="Buscar por factura o proveedor" aria-label="Buscar" value="{{ is_string(request('q')) ? request('q') : '' }}">
        <select id="cxtProv" aria-label="Proveedor"><option value="">Todos los proveedores</option>
            @foreach($filas->pluck('prov')->unique()->sort() as $prov)<option>{{ $prov }}</option>@endforeach
        </select>
        <select id="cxtMes" aria-label="Mes"><option value="">Todos los meses</option>
            @foreach($filas->map(fn ($f) => substr($f['fecha'], 0, 7))->filter()->unique()->sortDesc() as $mes)<option value="{{ $mes }}">{{ \App\Services\Finanzas\CuentasPorPagarDashboardService::nombreMes($mes) }}</option>@endforeach
        </select>
        <select id="cxtOrden" aria-label="Orden">
            <option value="rec">Más recientes</option><option value="ant">Más antiguas</option><option value="saldo">Mayor saldo</option>
        </select>
    </div>
    <div class="table-wrap">
        <table class="data-table" style="width:100%;">
            <thead><tr style="background:#eff6ff;">
                <th>Fecha</th><th>FAC</th><th>Proveedor</th>
                <th style="text-align:right;">Total factura</th><th style="text-align:right;">Pagado Suite</th><th style="text-align:right;">Saldo por pagar</th>
                <th style="text-align:center;">Acciones</th>
            </tr></thead>
            <tbody id="cxtCuerpo"></tbody>
        </table>
    </div>
    <div style="text-align:center; padding:10px;" id="cxtMasWrap" hidden><button type="button" class="cxt-b" id="cxtMas">Mostrar más</button></div>
    @endif
</div>

<div id="cxtDet" class="modal-overlay" style="display:none; z-index:1200;">
    <div class="panel modal-box" role="dialog" aria-modal="true" aria-labelledby="cxtDetTitulo" style="width:95%; max-width:900px; position:relative; padding:18px 22px; border-radius:12px; max-height:95vh; overflow-y:auto;">
        <button type="button" class="modal-close" data-cerrar aria-label="Cerrar" style="position:absolute; right:15px; top:15px; background:none; border:none; font-size:20px; cursor:pointer;">&times;</button>
        <h3 id="cxtDetTitulo" style="margin:0 0 12px; font-size:1.1rem; color:#1e40af;"></h3>
        <div id="cxtDetCuerpo"></div>
        <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:14px;">
            <button type="button" class="cxt-b" data-cerrar style="padding:8px 16px;">Cerrar</button>
            @if($puedeEditar)<button type="button" class="cxt-b ok" id="cxtDetOk" style="padding:8px 16px;">Aceptar</button>@endif
        </div>
    </div>
</div>
@if($puedeEditar) @include('finanzas.partials.cxp_condiciones') @endif
@endsection

@push('scripts')
@if($listo)
<script>
(function () {
    const $ = id => document.getElementById(id);
    const filas = @json($filas), editar = @json((bool) $puedeEditar);
    const urlDet = @json(route('finanzas.cuentas_por_pagar.transito.detalle', 0)).replace(/0$/, '');
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = v => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const $m = v => '$' + num(v);
    const n = v => `<td style="text-align:right;">${v}</td>`;
    const buscar = id => filas.find(f => f.id === Number(id));
    let limite = 100, actual = null;

    function pintar() {
        const q = $('cxtQ').value.trim().toLowerCase(), p = $('cxtProv').value, m = $('cxtMes').value, o = $('cxtOrden').value;
        const lista = filas.filter(f => (!p || f.prov === p) && (!m || f.fecha.startsWith(m)) && (!q || (f.fac + ' ' + f.prov + ' ' + f.cod).toLowerCase().includes(q)));
        if (o === 'ant') lista.reverse();
        if (o === 'saldo') lista.sort((a, b) => b.saldo - a.saldo);
        $('cxtConteo').textContent = lista.length + ' en tránsito · ' + $m(lista.reduce((t, f) => t + f.saldo, 0));
        $('cxtMasWrap').hidden = lista.length <= limite;
        $('cxtCuerpo').innerHTML = lista.slice(0, limite).map(f => `<tr>
            <td>${f.fecha || '-'}</td><td>${esc(f.fac)}</td>
            <td>${esc(f.prov)}<div style="color:#94a3b8;font-size:.78rem;">${esc(f.cod)}${f.credito ? ' · Crédito' : ''}</div></td>
            ${n($m(f.total))}${n($m(f.pagado))}<td style="text-align:right;font-weight:600;color:#c2410c;">${$m(f.saldo)}</td>
            <td style="text-align:center;white-space:nowrap;"><button type="button" class="cxt-b" data-ver="${f.id}">Ver</button>${editar ? `<button type="button" class="cxt-b ok" data-ok="${f.id}">Aceptar</button>` : ''}</td>
        </tr>`).join('') || `<tr><td colspan="7" style="text-align:center;color:#64748b;padding:16px;">${filas.length ? 'No hay facturas con este filtro.' : 'No hay cuentas en tránsito pendientes de aceptar.'}</td></tr>`;
    }
    function aceptar(f) {
        $('cxtDet').style.display = 'none';
        abrirCondicionesCxp({ url: urlDet + f.id + '/aceptar', titulo: 'Aceptar FAC ' + f.fac, info: f.prov, base: f.saldo, boton: 'Aceptar y pasar a CXP' });
    }
    const tabla = (titulo, cols, rows, fmt, vacio) => `<h4 style="margin:12px 0 8px;font-size:.95rem;color:#1e40af;">${titulo}</h4>` + (rows.length
        ? `<div class="table-wrap"><table class="data-table" style="width:100%;"><thead><tr>${cols.map(c => `<th>${c}</th>`).join('')}</tr></thead><tbody>${rows.map(r => `<tr>${r.map((v, i) => fmt[i] ? n(fmt[i](v)) : `<td>${esc(v || '-')}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`
        : `<p style="color:#64748b;margin:0;">${vacio}</p>`);
    async function ver(f) {
        actual = f;
        $('cxtDetTitulo').textContent = 'FAC ' + f.fac + ' — ' + f.prov;
        $('cxtDetCuerpo').textContent = 'Cargando…';
        $('cxtDet').style.display = 'flex';
        try {
            const r = await fetch(urlDet + f.id, { headers: { Accept: 'application/json' } });
            if (!r.ok) throw new Error();
            const d = await r.json();
            if (actual !== f) return;
            $('cxtDetCuerpo').innerHTML = tabla('Ítems de la factura', ['Código', 'Descripción', 'Cant.', 'Costo', 'Total'], d.items, { 2: num, 3: $m, 4: $m }, 'Sin ítems.')
                + tabla('Pagos en Suite', ['Fecha', 'Pago', 'Método', 'Referencia', 'Monto'], d.pagos, { 4: $m }, 'Sin pagos reportados en Suite.');
        } catch (e) { $('cxtDetCuerpo').textContent = 'No se pudo cargar el detalle.'; }
    }
    ['cxtQ', 'cxtProv', 'cxtMes', 'cxtOrden'].forEach(id => $(id).addEventListener('input', () => { limite = 100; pintar(); }));
    $('cxtMas').onclick = () => { limite += 200; pintar(); };
    $('cxtCuerpo').addEventListener('click', e => {
        const b = e.target.closest('button');
        if (b) (b.dataset.ok ? aceptar : ver)(buscar(b.dataset.ok || b.dataset.ver));
    });
    $('cxtDet').addEventListener('click', e => { if (e.target === $('cxtDet') || e.target.closest('[data-cerrar]')) $('cxtDet').style.display = 'none'; });
    if ($('cxtDetOk')) $('cxtDetOk').onclick = () => aceptar(actual);
    pintar();
})();
</script>
@endif
@endpush
