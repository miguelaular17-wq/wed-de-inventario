@extends('layouts.app')
@section('title', 'Estado de Resultados')

@section('content')
@php
    $cols = $reporte['columnas'];
    $fmt = fn ($n) => '$'.number_format((float) $n, 2);
    $fmtPct = fn ($p) => $p === null ? '—' : number_format((float) $p, 2).'%';
@endphp

<style>
    .er-wrap { overflow-x: auto; }
    .er-table { width: 100%; border-collapse: collapse; font-size: 12px; background: #fff; min-width: 900px; }
    .er-table th, .er-table td { border: 1px solid #cbd5e1; padding: 5px 8px; }
    .er-table th { background: #1a4273; color: #fff; position: sticky; top: 0; z-index: 1; }
    .er-table .concepto { text-align: left; white-space: nowrap; max-width: 280px; }
    .er-table .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .er-table .sec { background: #e2e8f0; font-weight: 800; color: #0f172a; text-transform: uppercase; font-size: 11px; }
    .er-table .tot td { background: #eff6ff; font-weight: 700; }
    .er-table .res td { background: #ecfdf5; font-weight: 800; }
    .er-table .muted-row td { color: #64748b; }
    .er-note { font-size: .85rem; color: #64748b; margin-top: 12px; }
    @media print {
        .no-print { display: none !important; }
        .er-table th { background: #1a4273 !important; color: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>

<div class="panel no-print" style="margin-bottom:16px;">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
        <div>
            <h1 style="margin:0 0 6px;color:#1a4273;">Estado de Resultados (intermedio)</h1>
            <p class="muted" style="margin:0;font-size:.9rem;">
                Ventas + gastos de flujo mapeados + nómina/comisiones. Sin costo de ventas.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a class="btn secondary" href="{{ route('finanzas.flujo_caja') }}">← Flujo de caja</a>
            <a class="btn secondary" href="{{ route('finanzas.estado_resultados.export', request()->query()) }}">Exportar CSV</a>
            <button type="button" class="btn primary" onclick="window.print()">Imprimir</button>
        </div>
    </div>
</div>

<form method="GET" action="{{ route('finanzas.estado_resultados') }}" class="filter-bar no-print" style="margin-bottom:16px;">
    <div class="field">
        <label>Desde</label>
        <input type="date" name="desde" value="{{ $desde }}" required>
    </div>
    <div class="field">
        <label>Hasta</label>
        <input type="date" name="hasta" value="{{ $hasta }}" required>
    </div>
    <div class="field">
        <label>Sede</label>
        <select name="sede">
            <option value="">Todas (consolidado)</option>
            @foreach($sedesFiltro as $s)
                <option value="{{ $s }}" @selected($sede === $s)>{{ $s }}</option>
            @endforeach
        </select>
    </div>
    <div class="field" style="display:flex;align-items:flex-end;gap:8px;">
        <button class="btn primary" type="submit">Filtrar</button>
        <a class="btn" href="{{ route('finanzas.estado_resultados') }}">Limpiar</a>
    </div>
</form>

<div class="panel" style="margin-bottom:12px;">
    <div style="text-align:center;margin-bottom:12px;">
        <div style="font-weight:800;color:#1a4273;font-size:1.1rem;">GRUPO PALACIO — ESTADO DEL RESULTADO INTERMEDIO</div>
        <div class="muted" style="font-size:.9rem;">
            Del {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }}
            al {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }}
            · Expresado en USD
            @if($sede) · Sede {{ $sede }} @endif
        </div>
    </div>

    <div class="er-wrap">
        <table class="er-table">
            <thead>
                <tr>
                    <th class="concepto">Concepto</th>
                    @foreach($cols as $c)
                        <th class="num">{{ $c }}</th>
                        <th class="num">%</th>
                    @endforeach
                    <th class="num">TOTAL</th>
                    <th class="num">%</th>
                </tr>
            </thead>
            <tbody>
                <tr class="sec"><td colspan="{{ 1 + (count($cols) * 2) + 2 }}">Ingresos operacionales</td></tr>
                @foreach($reporte['ingresos'] as $l)
                    <tr class="{{ $l['es_total'] ? 'tot' : '' }}">
                        <td class="concepto">{{ $l['concepto'] }}</td>
                        @foreach($cols as $c)
                            <td class="num">{{ $fmt($l['montos'][$c] ?? 0) }}</td>
                            <td class="num muted-row">{{ $fmtPct($l['pcts'][$c] ?? null) }}</td>
                        @endforeach
                        <td class="num">{{ $fmt($l['montos']['_TOTAL'] ?? 0) }}</td>
                        <td class="num">{{ $fmtPct($l['pcts']['_TOTAL'] ?? null) }}</td>
                    </tr>
                @endforeach

                <tr class="sec"><td colspan="{{ 1 + (count($cols) * 2) + 2 }}">Gastos de personal (módulo nómina)</td></tr>
                @foreach($reporte['personal'] as $l)
                    <tr class="{{ $l['es_total'] ? 'tot' : '' }}">
                        <td class="concepto">{{ $l['concepto'] }}</td>
                        @foreach($cols as $c)
                            <td class="num">{{ $fmt($l['montos'][$c] ?? 0) }}</td>
                            <td class="num">{{ $fmtPct($l['pcts'][$c] ?? null) }}</td>
                        @endforeach
                        <td class="num">{{ $fmt($l['montos']['_TOTAL'] ?? 0) }}</td>
                        <td class="num">{{ $fmtPct($l['pcts']['_TOTAL'] ?? null) }}</td>
                    </tr>
                @endforeach

                @foreach($reporte['secciones'] as $sec)
                    <tr class="sec"><td colspan="{{ 1 + (count($cols) * 2) + 2 }}">{{ $sec['titulo'] }}</td></tr>
                    @foreach($sec['lineas'] as $l)
                        <tr class="{{ $l['es_total'] ? 'tot' : '' }}">
                            <td class="concepto">{{ $l['concepto'] }}</td>
                            @foreach($cols as $c)
                                <td class="num">{{ $fmt($l['montos'][$c] ?? 0) }}</td>
                                <td class="num">{{ $fmtPct($l['pcts'][$c] ?? null) }}</td>
                            @endforeach
                            <td class="num">{{ $fmt($l['montos']['_TOTAL'] ?? 0) }}</td>
                            <td class="num">{{ $fmtPct($l['pcts']['_TOTAL'] ?? null) }}</td>
                        </tr>
                    @endforeach
                @endforeach

                @if(!empty($reporte['otros_flujo']))
                    <tr class="sec"><td colspan="{{ 1 + (count($cols) * 2) + 2 }}">Otros egresos sin mapear</td></tr>
                    @foreach($reporte['otros_flujo'] as $l)
                        <tr>
                            <td class="concepto">{{ $l['concepto'] }}</td>
                            @foreach($cols as $c)
                                <td class="num">{{ $fmt($l['montos'][$c] ?? 0) }}</td>
                                <td class="num">{{ $fmtPct($l['pcts'][$c] ?? null) }}</td>
                            @endforeach
                            <td class="num">{{ $fmt($l['montos']['_TOTAL'] ?? 0) }}</td>
                            <td class="num">{{ $fmtPct($l['pcts']['_TOTAL'] ?? null) }}</td>
                        </tr>
                    @endforeach
                @endif

                <tr class="sec"><td colspan="{{ 1 + (count($cols) * 2) + 2 }}">Resumen</td></tr>
                @foreach(['venta_neta' => '', 'gastos' => '', 'resultado' => 'res'] as $k => $cls)
                    @php $l = $reporte['totales'][$k]; @endphp
                    <tr class="{{ $cls === 'res' ? 'res' : 'tot' }}">
                        <td class="concepto">{{ $l['concepto'] }}</td>
                        @foreach($cols as $c)
                            <td class="num">{{ $fmt($l['montos'][$c] ?? 0) }}</td>
                            <td class="num">{{ $fmtPct($l['pcts'][$c] ?? null) }}</td>
                        @endforeach
                        <td class="num">{{ $fmt($l['montos']['_TOTAL'] ?? 0) }}</td>
                        <td class="num">{{ $fmtPct($l['pcts']['_TOTAL'] ?? null) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <p class="er-note">{{ $reporte['nota'] }}</p>
</div>
@endsection
