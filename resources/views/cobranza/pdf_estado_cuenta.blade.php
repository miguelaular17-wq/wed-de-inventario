<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Estado de cuenta</title>
    <style>
        @page { margin: 22px 24px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111827; margin: 0; }
        .cab { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .cab td { vertical-align: top; }
        .empresa { font-size: 11px; font-weight: bold; }
        .dir { font-size: 8px; margin-top: 2px; line-height: 1.35; }
        .titulo { text-align: right; font-size: 16px; font-weight: bold; letter-spacing: .04em; padding-top: 8px; }
        .cli { width: 100%; border-collapse: collapse; margin: 6px 0 10px; }
        .cli td { padding: 1px 0; font-size: 9px; }
        .cli .lbl { width: 78px; font-weight: bold; }
        table.lista { width: 100%; border-collapse: collapse; }
        table.lista th { background: #6b7280; color: #fff; font-size: 7.5px; text-transform: uppercase; padding: 5px 4px; text-align: left; }
        table.lista th.r, table.lista td.r { text-align: right; }
        table.lista td { padding: 3px 4px; vertical-align: top; }
        tr.pago td { background: #d1d5db; }
        .pie { width: 100%; border-collapse: collapse; margin-top: 14px; }
        .pie td { vertical-align: bottom; }
        .sede { font-size: 10px; font-weight: bold; }
        .totalbox { background: #6b7280; color: #fff; padding: 8px 12px; text-align: right; }
        .totalbox .k { font-size: 9px; font-weight: bold; }
        .totalbox .v { font-size: 14px; font-weight: bold; margin-top: 2px; }
        .nota { color: #64748b; font-size: 8px; margin-top: 8px; }
        .footer { position: fixed; bottom: -18px; left: 0; right: 0; font-size: 8px; color: #94a3b8; }
        .rel { margin: 0 0 8px; font-size: 8px; }
    </style>
</head>
<body>
@php
    $m = fn ($n) => $n === null || $n === '' ? '' : '$'.number_format((float) $n, 2, ',', '.');
    $empresa = $empresa ?? ['razon_social' => config('app.name'), 'rif' => '', 'direccion' => []];
    $movimientos = $movimientos ?? [];
    $resumen = $resumen ?? ['saldo_pendiente' => $totales['saldo'] ?? 0, 'descuento_divisas' => false];
    $porSede = $por_sede ?? [];
    $fmtCant = fn ($n) => $n === null || $n === '' ? '' : (fmod((float) $n, 1.0) < 0.001 ? (string) (int) $n : number_format((float) $n, 2, ',', '.'));
    $fechaCorta = function ($f) {
        $f = trim((string) $f);
        if ($f === '') {
            return '';
        }
        try {
            return \Carbon\Carbon::createFromFormat('d/m/Y', $f)->format('j/n/Y');
        } catch (\Throwable) {
            return $f;
        }
    };
    $etiquetaTotal = ! empty($resumen['descuento_divisas']) ? 'TOTAL A PAGAR DIVISAS -25%' : 'TOTAL A PAGAR';
    $modoDesc = ($descuento_vista ?? 'cantidad') === 'unitario' ? 'unitario' : 'cantidad';
    $pctDesc = $resumen['descuento_pct'] ?? null;
    $pctTxt = $pctDesc ? ' -'.rtrim(rtrim(number_format((float) $pctDesc, 2, '.', ''), '0'), '.').'%' : '';
    $etiquetaDesc = ($modoDesc === 'unitario' ? 'Desc. unit.' : 'Desc. cant.').$pctTxt;
@endphp

<div class="footer">{{ $empresa['razon_social'] }} · Estado de cuenta · {{ now()->format('d/m/Y H:i') }}</div>

<table class="cab">
    <tr>
        <td style="width:68%;">
            <div class="empresa">{{ $empresa['razon_social'] }}</div>
            @if(! empty($empresa['direccion']))
                <div class="dir">{{ implode(' ', $empresa['direccion']) }}</div>
            @endif
        </td>
        <td class="titulo">ESTADO DE CUENTA</td>
    </tr>
</table>

<table class="cli">
    <tr><td class="lbl">C.I O RIF</td><td>{{ $rif ?? $codigo_cliente }}</td></tr>
    <tr><td class="lbl">RAZON</td><td>{{ $cliente ?: '—' }}</td></tr>
    <tr><td class="lbl">DIRECCION</td><td>{{ ($direccion_cliente ?? '') !== '' ? $direccion_cliente : '—' }}</td></tr>
</table>

@if(! empty($intermedia_de))
    <div class="rel">Intermediario de: {{ implode(', ', $intermedia_de) }}</div>
@endif
@if(! empty($intermediado_por))
    <div class="rel">Facturas llevadas por: {{ implode(', ', $intermediado_por) }}</div>
@endif

<table class="lista">
    <thead>
        <tr>
            <th style="width:52px;">Fecha</th>
            <th style="width:58px;">Sede</th>
            <th style="width:28px;">Doc</th>
            <th style="width:52px;">N° Doc</th>
            <th>Descripción</th>
            <th class="r" style="width:32px;">Cant.</th>
            <th class="r" style="width:62px;">Precio regular</th>
            <th class="r" style="width:58px;">Total</th>
            <th class="r" style="width:62px;">{{ $etiquetaDesc }}</th>
            <th class="r" style="width:54px;">Pagado</th>
            <th class="r" style="width:62px;">Total factura</th>
            <th class="r" style="width:58px;">Saldo</th>
        </tr>
    </thead>
    <tbody>
        @forelse($movimientos as $mov)
            @php
                $esProd = ($mov['tipo'] ?? '') === 'producto';
                $esAbono = ($mov['tipo'] ?? '') === 'abono';
            @endphp
            <tr class="{{ $esAbono ? 'pago' : '' }}">
                <td>{{ $esProd ? '' : $fechaCorta($mov['fecha'] ?? '') }}</td>
                <td>{{ (! $esProd && ! $esAbono) ? ($mov['sede'] ?? '') : '' }}</td>
                <td>{{ $esProd ? '' : ($mov['doc'] ?? '') }}</td>
                <td style="font-weight:bold; color:#6b7280;">{{ (! $esProd && ! $esAbono) ? ($mov['numero'] ?? '') : '' }}</td>
                <td>{{ $mov['descripcion'] ?? '' }}</td>
                <td class="r">{{ $esProd ? $fmtCant($mov['cantidad'] ?? null) : '' }}</td>
                <td class="r">{{ $esProd && isset($mov['precio']) ? $m($mov['precio']) : '' }}</td>
                <td class="r">{{ $esProd && isset($mov['total']) ? $m($mov['total']) : '' }}</td>
                @php $descVista = $modoDesc === 'unitario' ? ($mov['desc_divisas_unitario'] ?? null) : ($mov['desc_divisas'] ?? null); @endphp
                <td class="r">{{ $esProd && $descVista !== null ? $m($descVista) : '' }}</td>
                <td class="r">{{ $esAbono ? $m($mov['pagado'] ?? null) : '' }}</td>
                <td class="r">{{ (! $esProd && ! $esAbono) ? $m($mov['total_factura'] ?? null) : '' }}</td>
                <td class="r">{{ $esProd ? '' : $m($mov['saldo_acumulado'] ?? null) }}</td>
            </tr>
        @empty
            <tr><td colspan="12" style="text-align:center; padding:16px; color:#94a3b8;">Sin saldo pendiente.</td></tr>
        @endforelse
    </tbody>
</table>

<table class="pie">
    <tr>
        <td>
            @foreach($porSede as $sede)
                <div class="sede">{{ $sede['sede'] }} {{ $m($sede['saldo'] ?? 0) }}</div>
            @endforeach
        </td>
        <td style="width:280px;">
            <div class="totalbox">
                <div class="k">{{ $etiquetaTotal }}</div>
                <div class="v">{{ $m($resumen['saldo_pendiente'] ?? 0) }}</div>
            </div>
        </td>
    </tr>
</table>

@if(($totales['saldo_intermediado'] ?? 0) > 0)
    <div class="nota">Incluye saldo propio {{ $m($totales['saldo_propio']) }} y como intermediario {{ $m($totales['saldo_intermediado']) }}.</div>
@endif

@if(! empty($detallado) && ! empty($lineas))
    <div style="margin-top:16px; font-weight:bold;">Anexo · detalle de artículos</div>
    <table class="lista">
        <thead>
            <tr>
                <th>Fecha</th>
                <th>Factura</th>
                <th>Artículo</th>
                <th class="r">Cant.</th>
                <th class="r">Precio</th>
                <th class="r">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($lineas as $l)
                @continue(($l['tipo'] ?? '') === 'abono')
                <tr>
                    <td>{{ $l['fecha'] ?? '' }}</td>
                    <td>{{ $l['factura_padre'] ?? $l['numero_documento'] ?? '' }}</td>
                    <td>{{ $l['descripcion'] ?? '' }}</td>
                    <td class="r">{{ isset($l['cantidad']) ? number_format((float) $l['cantidad'], 2, ',', '.') : '' }}</td>
                    <td class="r">{{ isset($l['precio']) ? $m($l['precio']) : '' }}</td>
                    <td class="r">{{ isset($l['total']) ? $m($l['total']) : '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
</body>
</html>
