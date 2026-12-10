@extends('layouts.app')
@section('title', 'Estado de Resultados')

@section('content')
@php
    $cols = $reporte['columnas'];
    $fmt = fn ($n) => '$'.number_format((float) $n, 2);
    $fmtPct = fn ($p) => $p === null ? '—' : number_format((float) $p, 2).'%';
    $colspan = 1 + (count($cols) * 2) + 2;
    $clavesResaltadas = ['resultado_bruto', 'resultado_periodo', 'total_gastos_operacionales', 'total_ingresos', 'total_costo_ventas'];
@endphp

<style>
    .er-center { text-align: center; }
    .er-panel-fit { display: inline-block; width: auto; max-width: 100%; text-align: left; vertical-align: top; }
    .er-wrap { overflow-x: auto; max-width: 100%; }
    .er-table { width: auto; border-collapse: collapse; font-size: 12px; background: #fff; }
    .er-table th, .er-table td { border: 1px solid #cbd5e1; padding: 5px 10px; }
    .er-table th { background: #1a4273; color: #fff; position: sticky; top: 0; z-index: 1; white-space: nowrap; }
    .er-table .concepto { text-align: left; white-space: nowrap; max-width: 320px; }
    .er-table .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .er-table .sec { background: #e2e8f0; font-weight: 800; color: #0f172a; text-transform: uppercase; font-size: 11px; }
    .er-table .tot td { background: #eff6ff; font-weight: 700; }
    .er-table .res td { background: #ecfdf5; font-weight: 800; }
    .er-table .bruto td { background: #fef9c3; font-weight: 800; }
    .er-table .muted-row td { color: #64748b; }
    .er-inv-input { width: 96px; padding: 2px 6px; border: 1px solid #94a3b8; border-radius: 4px; text-align: right; font-size: 12px; font-variant-numeric: tabular-nums; background: #fffbeb; }
    .er-inv-input:focus { outline: none; border-color: #1a4273; background: #fff; }
    .er-note { font-size: .85rem; color: #64748b; margin-top: 12px; }
    @media print {
        .no-print { display: none !important; }
        .er-inv-input { border: 0; background: transparent; padding: 0; }
        .er-table th { background: #1a4273 !important; color: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>

<div class="panel no-print" style="margin-bottom:16px;">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
        <div>
            <h1 style="margin:0 0 6px;color:#1a4273;">Estado de Resultados (mensual)</h1>
            <p class="muted" style="margin:0;font-size:.9rem;">
                Misma estructura del Excel: ingresos → costo de ventas → resultado bruto → gastos → financieros → diferencial → resultado del periodo.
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
        <label>Mes</label>
        <input type="month" name="mes" value="{{ $mes }}" required>
    </div>
    <div class="field">
        <label>Sede</label>
        <select name="sede">
            <option value="">Todas (consolidado)</option>
            @foreach($sedesFiltro as $s)
                @if($s !== 'ADMON')
                    <option value="{{ $s }}" @selected($sede === $s)>{{ $s }}</option>
                @endif
            @endforeach
        </select>
    </div>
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

<div class="er-center">
<div class="panel er-panel-fit" style="margin-bottom:12px;">
    <div style="text-align:center;margin-bottom:12px;">
        <div style="font-weight:800;color:#1a4273;font-size:1.1rem;">GRUPO PALACIO — ESTADO DEL RESULTADO INTERMEDIO</div>
        <div class="muted" style="font-size:.9rem;">
            Mes {{ \Carbon\Carbon::parse($desde)->translatedFormat('F Y') }}
            · Del {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }}
            al {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }}
            · Expresado en USD
            @if($sede) · Sede {{ $sede }} @endif
        </div>
    </div>

    <form method="POST" action="{{ route('finanzas.estado_resultados.inventarios') }}">
        @csrf
        <input type="hidden" name="mes" value="{{ $mes }}">
        @if($sede)<input type="hidden" name="sede" value="{{ $sede }}">@endif

        <div class="no-print" style="display:flex;justify-content:flex-end;margin-bottom:8px;">
            <button type="submit" class="btn primary" style="font-size:.82rem;padding:6px 12px;">Guardar inventarios</button>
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
                    @foreach($reporte['bloques'] as $bloque)
                        @if(!empty($bloque['titulo']))
                            <tr class="sec"><td colspan="{{ $colspan }}">{{ $bloque['titulo'] }}</td></tr>
                        @endif
                        @foreach($bloque['lineas'] as $l)
                            @php
                                $claveLinea = $l['clave'] ?? '';
                                $esInvEditable = in_array($claveLinea, ['inventario_inicial', 'inventario_final'], true);
                                $cls = '';
                                if ($claveLinea === 'resultado_bruto') {
                                    $cls = 'bruto';
                                } elseif ($claveLinea === 'resultado_periodo') {
                                    $cls = 'res';
                                } elseif (!empty($l['es_total']) || in_array($claveLinea, $clavesResaltadas, true)) {
                                    $cls = 'tot';
                                }
                            @endphp
                            <tr class="{{ $cls }}">
                                <td class="concepto">{{ $l['concepto'] }}</td>
                                @foreach($cols as $c)
                                    <td class="num">
                                        @if($esInvEditable)
                                            <input type="number" step="0.01" class="er-inv-input"
                                                   name="{{ $claveLinea }}[{{ $c }}]"
                                                   value="{{ number_format((float) ($l['montos'][$c] ?? 0), 2, '.', '') }}">
                                        @else
                                            {{ $fmt($l['montos'][$c] ?? 0) }}
                                        @endif
                                    </td>
                                    <td class="num">{{ $fmtPct($l['pcts'][$c] ?? null) }}</td>
                                @endforeach
                                <td class="num">{{ $fmt($l['montos']['_TOTAL'] ?? 0) }}</td>
                                <td class="num">{{ $fmtPct($l['pcts']['_TOTAL'] ?? null) }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
    </form>

    <p class="er-note">{{ $reporte['nota'] }}</p>
</div>
</div>
@endsection
