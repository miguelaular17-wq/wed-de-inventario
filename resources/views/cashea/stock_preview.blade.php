@extends('layouts.app')

@section('title', 'Cashea · Revisión de stock')

@push('head')
<style>
    .csp { max-width: 1320px; margin: 0 auto; }
    .csp-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
    .csp-head h1 { margin: 0; }
    .csp-meta { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    .csp-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: #f1f5f9; color: #475569; font-size: .76rem; font-weight: 600; max-width: 100%; }
    .csp-chip b { color: #0f172a; }
    .csp-actions { display: flex; gap: 8px; flex-wrap: wrap; }

    .csp-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin: 18px 0 14px; }
    .csp-kpi { text-align: left; cursor: pointer; border: 1px solid #e2e8f0; border-left: 4px solid var(--c); background: #fff; border-radius: 12px; padding: 12px 14px; transition: box-shadow .15s, transform .15s, background .15s; font: inherit; }
    .csp-kpi:hover { box-shadow: 0 4px 14px rgba(15, 23, 42, .08); transform: translateY(-1px); }
    .csp-kpi.is-on { background: var(--bg); box-shadow: 0 0 0 2px var(--c) inset; }
    .csp-kpi small { display: block; font-size: .7rem; letter-spacing: .04em; text-transform: uppercase; font-weight: 700; color: #64748b; }
    .csp-kpi strong { display: block; font-size: 1.7rem; line-height: 1.2; color: var(--c); }
    .csp-kpi span { font-size: .74rem; color: #94a3b8; }

    .csp-tools { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 12px; padding: 10px 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; }
    .csp-tools input[type=search], .csp-tools select { padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; font-size: .86rem; }
    .csp-tools input[type=search] { flex: 1 1 260px; min-width: 200px; }
    .csp-tools label.csp-check { display: inline-flex; align-items: center; gap: 6px; font-size: .84rem; color: #475569; cursor: pointer; }
    .csp-count { margin-left: auto; font-size: .82rem; color: #64748b; }

    .csp-wrap { border: 1px solid #e2e8f0; border-radius: 12px; overflow: auto; max-height: 68vh; background: #fff; }
    .csp-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .86rem; }
    .csp-table thead th { position: sticky; top: 0; z-index: 2; background: #f1f5f9; color: #475569; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; padding: 10px 12px; text-align: left; border-bottom: 1px solid #e2e8f0; white-space: nowrap; }
    .csp-table td { padding: 10px 12px; border-bottom: 1px solid #eef2f7; vertical-align: top; }
    .csp-table tbody tr:hover td { background: #f8fafc; }
    .csp-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .csp-row { box-shadow: inset 3px 0 0 var(--c); }
    .csp-row.is-hidden { display: none; }

    .csp-hoja { display: inline-block; padding: 2px 8px; border-radius: 6px; background: #eef2ff; color: #3730a3; font-size: .72rem; font-weight: 700; white-space: nowrap; }
    .csp-sku { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .8rem; color: #0f172a; }
    .csp-sku-note { display: block; font-size: .68rem; color: #94a3b8; margin-top: 2px; }
    .csp-titulo { max-width: 340px; line-height: 1.35; color: #1e293b; }
    .csp-codigo { font-weight: 800; color: #0f172a; }
    .csp-local { display: block; font-size: .76rem; color: #64748b; margin-top: 2px; line-height: 1.3; max-width: 320px; }
    .csp-via { display: inline-block; margin-top: 4px; padding: 1px 7px; border-radius: 999px; font-size: .64rem; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
    .csp-via.v-ok { background: #dcfce7; color: #166534; }
    .csp-via.v-warn { background: #fef3c7; color: #92400e; }
    .csp-via.v-manual { background: #dbeafe; color: #1d4ed8; }
    .csp-sin { color: #b91c1c; font-size: .8rem; font-weight: 600; margin-right: 6px; }

    .csp-asignar { cursor: pointer; border: 1px dashed #dc2626; background: #fff; color: #b91c1c; border-radius: 8px; padding: 3px 10px; font-size: .76rem; font-weight: 700; }
    .csp-asignar:hover { background: #fef2f2; }
    .csp-link { cursor: pointer; border: 0; background: none; color: #2563eb; font-size: .72rem; font-weight: 700; padding: 0 0 0 8px; text-decoration: underline; }
    .csp-link-warn { color: #b45309; }

    .csp-picker { margin-top: 8px; width: 340px; max-width: 100%; }
    .csp-picker-q { width: 100%; padding: 7px 10px; border: 1px solid #2563eb; border-radius: 8px; font-size: .84rem; box-sizing: border-box; }
    .csp-picker-res { margin-top: 4px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fff; max-height: 240px; overflow: auto; box-shadow: 0 6px 18px rgba(15, 23, 42, .1); display: none; }
    .csp-opt { display: flex; justify-content: space-between; gap: 10px; align-items: center; padding: 7px 10px; cursor: pointer; border-bottom: 1px solid #f1f5f9; }
    .csp-opt:last-child { border-bottom: 0; }
    .csp-opt:hover { background: #eff6ff; }
    .csp-opt b { display: block; font-size: .82rem; color: #0f172a; }
    .csp-opt small { display: block; color: #64748b; font-size: .74rem; line-height: 1.25; }
    .csp-opt .st { white-space: nowrap; font-weight: 800; font-size: .8rem; padding: 2px 8px; border-radius: 6px; background: #f1f5f9; color: #334155; }
    .csp-opt .st.cero { background: #fee2e2; color: #991b1b; }
    .csp-opt-msg { padding: 10px; color: #94a3b8; font-size: .8rem; }
    .csp-row.is-busy { opacity: .5; pointer-events: none; }

    .csp-stock { display: inline-flex; align-items: center; gap: 6px; justify-content: flex-end; }
    .csp-old { color: #94a3b8; text-decoration: line-through; }
    .csp-arrow { color: #94a3b8; }
    .csp-new { font-weight: 800; font-size: 1rem; color: var(--c); }
    .csp-delta { display: inline-block; margin-left: 4px; padding: 1px 6px; border-radius: 6px; font-size: .7rem; font-weight: 700; }
    .csp-delta.up { background: #dcfce7; color: #166534; }
    .csp-delta.down { background: #fee2e2; color: #991b1b; }

    .csp-badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: .68rem; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; white-space: nowrap; background: var(--bg); color: var(--c); border: 1px solid var(--c); }
    .csp-empty { padding: 28px; text-align: center; color: #94a3b8; display: none; }
    .csp-foot { margin-top: 12px; display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; align-items: center; }
    .csp-hint { font-size: .8rem; color: #64748b; }
    .csp-toast { position: fixed; right: 18px; bottom: 18px; background: #991b1b; color: #fff; padding: 10px 14px; border-radius: 10px; font-size: .84rem; box-shadow: 0 6px 20px rgba(0,0,0,.2); z-index: 50; display: none; }
</style>
@endpush

@section('content')
@php
    $filas = collect($filas);
    $estados = [
        'actualizar' => ['label' => 'Se actualizará', 'sub' => 'El stock cambia', 'c' => '#16a34a', 'bg' => '#f0fdf4'],
        'igual' => ['label' => 'Ya coincide', 'sub' => 'Sin cambios', 'c' => '#0369a1', 'bg' => '#f0f9ff'],
        'sin_match' => ['label' => 'Sin match', 'sub' => 'Puedes asignarles un producto a mano', 'c' => '#dc2626', 'bg' => '#fef2f2'],
    ];
    $hojasLista = $filas->pluck('hoja')->unique()->values();
@endphp
<div class="panel csp">
    <div class="csp-head">
        <div>
            <h1>Cashea · Revisión de stock</h1>
            <div class="csp-meta">
                <span class="csp-chip" title="{{ $nombre }}">Archivo: <b>{{ \Illuminate\Support\Str::limit($nombre, 48) }}</b></span>
                <span class="csp-chip"><b>{{ number_format($totales['total']) }}</b> productos</span>
                <span class="csp-chip"><b>{{ count($hojas) }}</b> {{ count($hojas) === 1 ? 'hoja' : 'hojas' }}</span>
                <span class="csp-chip">Stock desde: <b>{{ $sede ?: 'todas las sedes' }}</b></span>
            </div>
        </div>
        <div class="csp-actions">
            <a href="{{ route('cashea.stock.index') }}" class="btn secondary">Volver</a>
            <a href="{{ route('cashea.stock.descargar', $token) }}" class="btn" style="font-weight:700;">
                Descargar Excel
            </a>
        </div>
    </div>
    <p class="csp-hint" style="margin:8px 0 0;">El Excel descargado conserva la misma estructura; solo cambian las celdas de <b>Stock</b>. En los productos sin match, pulsa <b>«+ Asignar producto»</b> para elegir cuál de inventario usar.</p>

    <div class="csp-kpis">
        @foreach($estados as $key => $e)
            <button type="button" class="csp-kpi" data-filtro="{{ $key }}" style="--c:{{ $e['c'] }}; --bg:{{ $e['bg'] }};">
                <small>{{ $e['label'] }}</small>
                <strong data-total="{{ $key }}">{{ number_format($totales[$key] ?? 0) }}</strong>
                <span>{{ $e['sub'] }}</span>
            </button>
        @endforeach
    </div>

    <div class="csp-tools">
        <input type="search" id="csp-buscar" placeholder="Buscar por SKU, título o código local…" autocomplete="off">
        @if($hojasLista->count() > 1)
            <select id="csp-hoja">
                <option value="">Todas las hojas</option>
                @foreach($hojasLista as $h)
                    <option value="{{ $h }}">{{ $h }}</option>
                @endforeach
            </select>
        @endif
        <label class="csp-check"><input type="checkbox" id="csp-parciales"> Solo matches dudosos (parcial / nombre)</label>
        <span class="csp-count" id="csp-count"></span>
    </div>

    <div class="csp-wrap">
        <table class="csp-table">
            <thead>
                <tr>
                    <th>Hoja</th>
                    <th>SKU Cashea</th>
                    <th>Título</th>
                    <th>Match en inventario</th>
                    <th class="num">Stock</th>
                    <th>Estado</th>
                </tr>
            </thead>
            <tbody id="csp-body">
                @foreach($filas as $f)
                    @include('cashea._stock_fila', ['f' => $f])
                @endforeach
            </tbody>
        </table>
        <div class="csp-empty" id="csp-empty">Ningún producto coincide con el filtro.</div>
    </div>

    <div class="csp-foot">
        <span class="csp-hint">Los productos que sigan «Sin match» conservan su stock actual en el Excel.</span>
        <a href="{{ route('cashea.stock.descargar', $token) }}" class="btn" style="font-weight:700;">Descargar Excel</a>
    </div>
</div>
<div class="csp-toast" id="csp-toast"></div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const urlProductos = @json(route('cashea.stock.productos', $token));
    const urlAsignar = @json(route('cashea.stock.asignar', $token));
    const csrf = @json(csrf_token());

    const cuerpo = document.getElementById('csp-body');
    const buscar = document.getElementById('csp-buscar');
    const hoja = document.getElementById('csp-hoja');
    const parciales = document.getElementById('csp-parciales');
    const kpis = Array.from(document.querySelectorAll('.csp-kpi'));
    const contador = document.getElementById('csp-count');
    const vacio = document.getElementById('csp-empty');
    const toast = document.getElementById('csp-toast');
    let estado = '';
    let timer = null;

    function filas() { return Array.from(cuerpo.querySelectorAll('.csp-row')); }

    function aplicar() {
        const q = (buscar.value || '').trim().toLowerCase();
        const h = hoja ? hoja.value : '';
        const soloDudosos = parciales.checked;
        const todas = filas();
        let visibles = 0;

        todas.forEach(function (tr) {
            const ok =
                (!estado || tr.dataset.estado === estado) &&
                (!h || tr.dataset.hoja === h) &&
                (!soloDudosos || tr.dataset.dudoso === '1') &&
                (!q || tr.dataset.q.indexOf(q) !== -1);
            tr.classList.toggle('is-hidden', !ok);
            if (ok) visibles++;
        });

        contador.textContent = visibles + ' de ' + todas.length + ' productos';
        vacio.style.display = visibles === 0 ? 'block' : 'none';
    }

    function avisar(msg) {
        toast.textContent = msg;
        toast.style.display = 'block';
        setTimeout(function () { toast.style.display = 'none'; }, 4000);
    }

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function cerrarPickers(salvo) {
        cuerpo.querySelectorAll('.csp-picker').forEach(function (p) {
            if (p !== salvo) p.hidden = true;
        });
    }

    function asignar(tr, productoId) {
        tr.classList.add('is-busy');
        fetch(urlAsignar, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({ idx: parseInt(tr.dataset.idx, 10), producto_id: productoId })
        }).then(function (r) {
            return r.json().then(function (j) { return { ok: r.ok, j: j }; });
        }).then(function (res) {
            if (!res.ok) throw new Error(res.j.message || 'No se pudo asignar.');
            const tmp = document.createElement('tbody');
            tmp.innerHTML = res.j.html.trim();
            tr.replaceWith(tmp.firstElementChild);
            Object.keys(res.j.totales).forEach(function (k) {
                const el = document.querySelector('[data-total="' + k + '"]');
                if (el) el.textContent = Number(res.j.totales[k]).toLocaleString('es-VE');
            });
            aplicar();
        }).catch(function (e) {
            tr.classList.remove('is-busy');
            avisar(e.message);
        });
    }

    function buscarProductos(tr, picker) {
        const q = picker.querySelector('.csp-picker-q').value.trim();
        const res = picker.querySelector('.csp-picker-res');
        if (q.length < 2) { res.style.display = 'none'; return; }
        res.style.display = 'block';
        res.innerHTML = '<div class="csp-opt-msg">Buscando…</div>';
        fetch(urlProductos + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (lista) {
                if (!lista.length) {
                    res.innerHTML = '<div class="csp-opt-msg">Sin resultados para «' + esc(q) + '».</div>';
                    return;
                }
                res.innerHTML = lista.map(function (p) {
                    return '<div class="csp-opt" data-id="' + p.id + '">' +
                        '<div><b>' + esc(p.codigo) + '</b><small>' + esc(p.nombre) + '</small></div>' +
                        '<span class="st' + (p.stock === 0 ? ' cero' : '') + '">' + p.stock + ' uds</span></div>';
                }).join('');
            })
            .catch(function () { res.innerHTML = '<div class="csp-opt-msg">Error al buscar.</div>'; });
    }

    cuerpo.addEventListener('click', function (ev) {
        const tr = ev.target.closest('.csp-row');
        if (!tr) return;

        const opt = ev.target.closest('.csp-opt');
        if (opt) { asignar(tr, parseInt(opt.dataset.id, 10)); return; }

        const btn = ev.target.closest('[data-accion]');
        if (!btn) return;

        if (btn.dataset.accion === 'deshacer') {
            asignar(tr, null);
            return;
        }
        if (btn.dataset.accion === 'asignar') {
            const picker = tr.querySelector('.csp-picker');
            cerrarPickers(picker);
            picker.hidden = !picker.hidden;
            if (!picker.hidden) {
                const input = picker.querySelector('.csp-picker-q');
                // sugerir el SKU de Cashea como primera búsqueda
                if (!input.value) {
                    const sku = tr.querySelector('.csp-sku');
                    input.value = sku ? sku.textContent.trim() : '';
                }
                input.focus();
                input.select();
                buscarProductos(tr, picker);
            }
        }
    });

    cuerpo.addEventListener('input', function (ev) {
        if (!ev.target.classList.contains('csp-picker-q')) return;
        const tr = ev.target.closest('.csp-row');
        const picker = ev.target.closest('.csp-picker');
        clearTimeout(timer);
        timer = setTimeout(function () { buscarProductos(tr, picker); }, 250);
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') cerrarPickers(null);
    });

    kpis.forEach(function (btn) {
        btn.addEventListener('click', function () {
            const f = btn.dataset.filtro;
            estado = estado === f ? '' : f;
            kpis.forEach(function (b) { b.classList.toggle('is-on', b.dataset.filtro === estado); });
            aplicar();
        });
    });

    buscar.addEventListener('input', aplicar);
    if (hoja) hoja.addEventListener('change', aplicar);
    parciales.addEventListener('change', aplicar);
    aplicar();
});
</script>
@endpush
