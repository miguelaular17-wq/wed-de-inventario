@extends('layouts.app')
@section('title', 'Estado de Resultados')

@section('content')
@php
    $cols = $reporte['columnas'];
    $tabInicial = $sede && in_array($sede, $cols, true) ? $sede : '_TOTAL';
    $fmtNum = fn ($n) => number_format((float) $n, 2, ',', '.');
    $fmt = fn ($n) => '$'.$fmtNum($n);
    $fmtPct = fn ($p) => $p === null ? '—' : number_format((float) $p, 2, ',', '.').'%';
    $clavesResaltadas = ['resultado_bruto', 'resultado_periodo', 'total_gastos_operacionales', 'total_ingresos', 'total_costo_ventas', 'ventas_netas', 'mercancia_disponible', 'total_costo_ventas'];
    $labelsTab = ['_TOTAL' => 'Grupo Palacio'];
    foreach ($cols as $c) {
        $labelsTab[$c] = $c;
    }
    $mesLabel = \Carbon\Carbon::parse($desde)->translatedFormat('F Y');
@endphp

<style>
    .er-page { max-width: 920px; margin: 0 auto 24px; }
    .er-head {
        display: flex; justify-content: space-between; align-items: flex-start;
        gap: 12px; flex-wrap: wrap; margin-bottom: 14px;
    }
    .er-head h1 { margin: 0 0 4px; color: #1a4273; font-size: 1.35rem; }
    .er-head p { margin: 0; color: #64748b; font-size: .9rem; }
    .er-actions { display: flex; gap: 8px; flex-wrap: wrap; }

    .er-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, .04);
        overflow: hidden;
    }
    .er-card-top {
        padding: 18px 20px 12px;
        background: linear-gradient(180deg, #f8fafc 0%, #fff 100%);
        border-bottom: 1px solid #eef2f7;
        text-align: center;
    }
    .er-card-top .er-kicker {
        font-size: .72rem; letter-spacing: .08em; text-transform: uppercase;
        color: #64748b; font-weight: 700; margin-bottom: 4px;
    }
    .er-card-top .er-title {
        font-size: 1.15rem; font-weight: 800; color: #1a4273; margin: 0;
    }
    .er-card-top .er-meta {
        margin-top: 4px; font-size: .86rem; color: #64748b;
    }
    .er-vista {
        display: inline-flex; align-items: center; gap: 8px;
        margin-top: 10px; padding: 6px 14px; border-radius: 999px;
        background: #ecfdf5; color: #0f766e; font-weight: 800; font-size: .95rem;
    }
    .er-vista.is-sede { background: #eff6ff; color: #1a4273; }

    .er-tabs-wrap {
        padding: 10px 12px 8px;
        border-bottom: 1px solid #eef2f7;
        background: #fff;
    }
    .er-tabs {
        display: flex; flex-wrap: wrap; gap: 4px; justify-content: center;
        overflow: visible;
    }
    .er-tab {
        flex: 0 0 auto;
        border: 1px solid #dbe3ee;
        background: #f8fafc;
        color: #334155;
        border-radius: 6px;
        padding: 4px 8px;
        font-size: 11px;
        font-weight: 700;
        cursor: pointer;
        line-height: 1.15;
        transition: background .15s, border-color .15s, color .15s;
    }
    .er-tab:hover { background: #eef2ff; border-color: #c7d2fe; }
    .er-tab.is-active {
        background: #1a4273; border-color: #1a4273; color: #fff;
        box-shadow: 0 1px 2px rgba(26, 66, 115, .25);
    }
    .er-tab-grupo.is-active {
        background: #0f766e; border-color: #0f766e;
        box-shadow: 0 1px 2px rgba(15, 118, 110, .25);
    }

    .er-toolbar {
        display: flex; justify-content: space-between; align-items: center;
        gap: 10px; flex-wrap: wrap;
        padding: 10px 16px;
        background: #f8fafc;
        border-bottom: 1px solid #eef2f7;
        min-height: 44px;
    }
    .er-inv-hint { font-size: .82rem; color: #64748b; }
    .er-toolbar .btn { font-size: .82rem; padding: 6px 12px; }

    .er-wrap { padding: 0; }
    .er-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
        background: #fff;
    }
    .er-table thead th {
        background: #1a4273;
        color: #fff;
        font-size: 11px;
        letter-spacing: .04em;
        text-transform: uppercase;
        font-weight: 700;
        padding: 10px 16px;
        border: 0;
        position: sticky; top: 0; z-index: 2;
    }
    .er-table td {
        padding: 8px 16px;
        border-bottom: 1px solid #eef2f7;
        vertical-align: middle;
    }
    .er-table tbody tr:hover td { background: #f8fafc; }
    .er-table .concepto {
        text-align: left;
        color: #0f172a;
        max-width: 420px;
    }
    .er-table .num {
        text-align: right;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
        font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
        font-size: 12.5px;
        min-width: 120px;
    }
    .er-table .pct {
        width: 88px;
        color: #64748b;
        font-size: 12px;
    }

    .er-table tr.sec td {
        background: #e8eef6 !important;
        color: #1a4273;
        font-weight: 800;
        font-size: 11px;
        letter-spacing: .06em;
        text-transform: uppercase;
        padding-top: 11px;
        padding-bottom: 11px;
        border-bottom: 1px solid #cbd5e1;
    }
    .er-table tr.line .concepto { padding-left: 28px; color: #334155; font-weight: 500; }
    .er-table tr.tot td {
        background: #f1f5f9 !important;
        font-weight: 700;
        border-top: 1px solid #cbd5e1;
        border-bottom: 1px solid #cbd5e1;
    }
    .er-table tr.tot .concepto { padding-left: 16px; color: #0f172a; }
    .er-table tr.bruto td {
        background: #fef9c3 !important;
        font-weight: 800;
        border-top: 2px solid #eab308;
        border-bottom: 2px solid #eab308;
    }
    .er-table tr.res td {
        background: #d1fae5 !important;
        font-weight: 800;
        border-top: 2px solid #10b981;
        border-bottom: 2px solid #10b981;
    }

    .er-monto-txt.is-zero,
    .er-pct-txt.is-empty { color: #94a3b8; }
    .er-monto-txt.is-neg { color: #b91c1c; }
    .er-monto-txt.is-pos { color: #0f172a; }

    .er-inv-input {
        width: 118px;
        padding: 5px 8px;
        border: 1px solid #f59e0b;
        border-radius: 6px;
        text-align: right;
        font-size: 12.5px;
        font-variant-numeric: tabular-nums;
        font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
        background: #fffbeb;
        color: #92400e;
    }
    .er-inv-input:focus {
        outline: none;
        border-color: #1a4273;
        background: #fff;
        color: #0f172a;
        box-shadow: 0 0 0 3px rgba(26, 66, 115, .12);
    }

    .er-note {
        margin: 0;
        padding: 12px 16px 16px;
        font-size: .8rem;
        color: #64748b;
        line-height: 1.45;
        border-top: 1px solid #eef2f7;
        background: #fafbfc;
    }

    @media (max-width: 640px) {
        .er-table .concepto { max-width: 180px; white-space: normal; }
        .er-table tr.line .concepto { padding-left: 16px; }
        .er-card-top { padding: 14px 14px 10px; }
        .er-table td, .er-table thead th { padding-left: 12px; padding-right: 12px; }
    }

    @media print {
        .no-print { display: none !important; }
        .er-page { max-width: none; }
        .er-card { border: 0; box-shadow: none; border-radius: 0; }
        .er-inv-input { border: 0; background: transparent; padding: 0; color: #000; }
        .er-table thead th { background: #1a4273 !important; color: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .er-table tr.sec td,
        .er-table tr.tot td,
        .er-table tr.bruto td,
        .er-table tr.res td { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>

<div class="er-page">
    <div class="er-head no-print">
        <div>
            <h1>Estado de Resultados</h1>
            <p>Una vista por sede. Grupo Palacio suma sedes + gastos sin sede.</p>
        </div>
        <div class="er-actions">
            <a class="btn secondary" href="{{ route('finanzas.flujo_caja') }}">← Flujo de caja</a>
            <a class="btn secondary" href="{{ route('finanzas.estado_resultados.export', request()->query()) }}">Exportar CSV</a>
            <button type="button" class="btn primary" onclick="window.print()">Imprimir</button>
        </div>
    </div>

    <form method="GET" action="{{ route('finanzas.estado_resultados') }}" class="filter-bar no-print" style="margin-bottom:14px;">
        <div class="field">
            <label>Mes</label>
            <input type="month" name="mes" value="{{ $mes }}" required>
        </div>
        <input type="hidden" name="sede" id="er-sede-input" value="{{ $sede }}">
        <div class="field" style="display:flex;align-items:flex-end;gap:8px;">
            <button class="btn primary" type="submit">Filtrar</button>
            <a class="btn" href="{{ route('finanzas.estado_resultados') }}">Limpiar</a>
        </div>
    </form>

    @if(session('status'))
        <div class="panel no-print" style="margin-bottom:12px;padding:10px 14px;background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;font-weight:600;">
            {{ session('status') }}
        </div>
    @endif

    <div class="er-card">
        <div class="er-card-top">
            <div class="er-kicker">Grupo Palacio</div>
            <h2 class="er-title">Estado del Resultado Intermedio</h2>
            <div class="er-meta">
                {{ ucfirst($mesLabel) }}
                · {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }} – {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }}
                · USD
            </div>
            <div id="er-vista" class="er-vista {{ $tabInicial === '_TOTAL' ? '' : 'is-sede' }}">
                <span id="er-vista-titulo">{{ $labelsTab[$tabInicial] ?? 'Grupo Palacio' }}</span>
            </div>
        </div>

        <div class="er-tabs-wrap no-print">
            <div class="er-tabs" role="tablist" aria-label="Sedes">
                <button type="button"
                        class="er-tab er-tab-grupo {{ $tabInicial === '_TOTAL' ? 'is-active' : '' }}"
                        data-tab="_TOTAL"
                        role="tab"
                        aria-selected="{{ $tabInicial === '_TOTAL' ? 'true' : 'false' }}">
                    Grupo Palacio
                </button>
                @foreach($cols as $c)
                    <button type="button"
                            class="er-tab {{ $tabInicial === $c ? 'is-active' : '' }}"
                            data-tab="{{ $c }}"
                            role="tab"
                            aria-selected="{{ $tabInicial === $c ? 'true' : 'false' }}">
                        {{ $c }}
                    </button>
                @endforeach
            </div>
        </div>

        <form method="POST" action="{{ route('finanzas.estado_resultados.inventarios') }}" id="er-form-inv">
            @csrf
            <input type="hidden" name="mes" value="{{ $mes }}">
            <input type="hidden" name="sede" id="er-inv-sede" value="{{ $tabInicial === '_TOTAL' ? '' : $tabInicial }}">

            <div class="er-toolbar no-print">
                <span class="er-inv-hint" id="er-inv-hint">
                    @if($tabInicial === '_TOTAL')
                        Selecciona una sede para editar inventarios.
                    @else
                        Inventarios editables de {{ $tabInicial }}.
                    @endif
                </span>
                <button type="submit" class="btn primary" id="er-inv-save" style="{{ $tabInicial === '_TOTAL' ? 'display:none;' : '' }}">
                    Guardar inventarios
                </button>
            </div>

            <div class="er-wrap">
                <table class="er-table" id="er-table">
                    <thead>
                        <tr>
                            <th class="concepto">Concepto</th>
                            <th class="num" id="er-th-monto">{{ $labelsTab[$tabInicial] ?? 'Grupo Palacio' }}</th>
                            <th class="num pct">%</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($reporte['bloques'] as $bloque)
                            @if(!empty($bloque['titulo']))
                                <tr class="sec"><td colspan="3">{{ $bloque['titulo'] }}</td></tr>
                            @endif
                            @foreach($bloque['lineas'] as $l)
                                @php
                                    $claveLinea = $l['clave'] ?? '';
                                    $esInvEditable = in_array($claveLinea, ['inventario_inicial', 'inventario_final'], true);
                                    $esTotal = !empty($l['es_total']) || in_array($claveLinea, $clavesResaltadas, true);
                                    $cls = 'line';
                                    if ($claveLinea === 'resultado_bruto') {
                                        $cls = 'bruto';
                                    } elseif ($claveLinea === 'resultado_periodo') {
                                        $cls = 'res';
                                    } elseif ($esTotal) {
                                        $cls = 'tot';
                                    }
                                    $montos = $l['montos'] ?? [];
                                    $pcts = $l['pcts'] ?? [];
                                    $valIni = (float) ($montos[$tabInicial] ?? 0);
                                    $pctIni = $pcts[$tabInicial] ?? null;
                                    $montoCls = abs($valIni) < 0.005 ? 'is-zero' : ($valIni < 0 ? 'is-neg' : 'is-pos');
                                    $pctCls = $pctIni === null ? 'is-empty' : '';
                                @endphp
                                <tr class="{{ $cls }}">
                                    <td class="concepto">{{ $l['concepto'] }}</td>
                                    <td class="num er-cell-monto"
                                        data-montos='@json($montos)'
                                        data-inv="{{ $esInvEditable ? '1' : '0' }}">
                                        @if($esInvEditable)
                                            <span class="er-inv-wrap" style="{{ $tabInicial === '_TOTAL' ? 'display:none;' : '' }}">
                                                @foreach($cols as $c)
                                                    <input type="number" step="0.01"
                                                           class="er-inv-input"
                                                           name="{{ $claveLinea }}[{{ $c }}]"
                                                           data-sede="{{ $c }}"
                                                           value="{{ number_format((float) ($montos[$c] ?? 0), 2, '.', '') }}"
                                                           style="{{ $tabInicial === $c ? '' : 'display:none;' }}">
                                                @endforeach
                                            </span>
                                            <span class="er-inv-total er-monto-txt {{ abs((float)($montos['_TOTAL'] ?? 0)) < 0.005 ? 'is-zero' : '' }}"
                                                  style="{{ $tabInicial === '_TOTAL' ? '' : 'display:none;' }}">
                                                {{ $fmt($montos['_TOTAL'] ?? 0) }}
                                            </span>
                                        @else
                                            <span class="er-monto-txt {{ $montoCls }}">{{ $fmt($valIni) }}</span>
                                        @endif
                                    </td>
                                    <td class="num pct er-cell-pct" data-pcts='@json($pcts)'>
                                        <span class="er-pct-txt {{ $pctCls }}">{{ $fmtPct($pctIni) }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </form>

        @if(!empty($reporte['nota']))
            <p class="er-note">{{ $reporte['nota'] }}</p>
        @endif
    </div>
</div>

<script>
(function () {
    const labels = @json($labelsTab);
    const fmt = (n) => {
        const v = Number(n || 0);
        return '$' + v.toLocaleString('es-VE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };
    const fmtPct = (p) => {
        if (p === null || p === undefined || p === '') return '—';
        return Number(p).toLocaleString('es-VE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '%';
    };
    const montoClass = (n) => {
        const v = Number(n || 0);
        if (Math.abs(v) < 0.005) return 'is-zero';
        return v < 0 ? 'is-neg' : 'is-pos';
    };

    let tab = @json($tabInicial);
    const sedeInput = document.getElementById('er-sede-input');
    const invSede = document.getElementById('er-inv-sede');
    const invHint = document.getElementById('er-inv-hint');
    const invSave = document.getElementById('er-inv-save');
    const thMonto = document.getElementById('er-th-monto');
    const vista = document.getElementById('er-vista');
    const vistaTitulo = document.getElementById('er-vista-titulo');

    function setMontoText(el, value) {
        el.textContent = fmt(value);
        el.classList.remove('is-zero', 'is-neg', 'is-pos');
        el.classList.add(montoClass(value));
    }

    function activar(tabKey) {
        tab = tabKey;
        const esGrupo = tabKey === '_TOTAL';
        const label = labels[tabKey] || tabKey;

        document.querySelectorAll('.er-tab').forEach((btn) => {
            const on = btn.getAttribute('data-tab') === tabKey;
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-selected', on ? 'true' : 'false');
        });

        thMonto.textContent = label;
        vistaTitulo.textContent = label;
        vista.classList.toggle('is-sede', !esGrupo);

        if (sedeInput) sedeInput.value = esGrupo ? '' : tabKey;
        if (invSede) invSede.value = esGrupo ? '' : tabKey;
        if (invSave) invSave.style.display = esGrupo ? 'none' : '';
        if (invHint) {
            invHint.textContent = esGrupo
                ? 'Selecciona una sede para editar inventarios.'
                : ('Inventarios editables de ' + tabKey + '.');
        }

        document.querySelectorAll('.er-cell-monto').forEach((td) => {
            const montos = JSON.parse(td.getAttribute('data-montos') || '{}');
            const esInv = td.getAttribute('data-inv') === '1';
            if (esInv) {
                const wrap = td.querySelector('.er-inv-wrap');
                const tot = td.querySelector('.er-inv-total');
                if (esGrupo) {
                    if (wrap) wrap.style.display = 'none';
                    if (tot) {
                        tot.style.display = '';
                        setMontoText(tot, montos._TOTAL || 0);
                    }
                } else {
                    if (tot) tot.style.display = 'none';
                    if (wrap) wrap.style.display = '';
                    td.querySelectorAll('.er-inv-input').forEach((inp) => {
                        inp.style.display = inp.getAttribute('data-sede') === tabKey ? '' : 'none';
                    });
                }
            } else {
                const span = td.querySelector('.er-monto-txt');
                if (span) setMontoText(span, montos[tabKey] ?? 0);
            }
        });

        document.querySelectorAll('.er-cell-pct').forEach((td) => {
            const pcts = JSON.parse(td.getAttribute('data-pcts') || '{}');
            const span = td.querySelector('.er-pct-txt');
            if (!span) return;
            const p = pcts[tabKey] ?? null;
            span.textContent = fmtPct(p);
            span.classList.toggle('is-empty', p === null || p === undefined || p === '');
        });

        try {
            const url = new URL(window.location.href);
            if (esGrupo) url.searchParams.delete('sede');
            else url.searchParams.set('sede', tabKey);
            window.history.replaceState({}, '', url);
        } catch (e) {}
    }

    document.querySelectorAll('.er-tab').forEach((btn) => {
        btn.addEventListener('click', () => activar(btn.getAttribute('data-tab')));
    });
})();
</script>
@endsection
