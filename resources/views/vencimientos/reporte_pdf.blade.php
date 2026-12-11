<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Lotes vencidos y por vencer · {{ $nombreSede }}</title>
<style>
    @page { margin: 20px 22px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1e293b; margin: 0; }
    .hdr { border-bottom: 2px solid #0f172a; padding-bottom: 8px; margin-bottom: 12px; }
    .hdr-table { width: 100%; border-collapse: collapse; }
    .hdr-title { font-size: 14px; font-weight: bold; color: #0f172a; margin: 0; }
    .hdr-sub { font-size: 9.5px; color: #475569; margin: 2px 0 0; }
    .summary { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 12px; }
    .summary td { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 4px; padding: 7px 9px; vertical-align: top; }
    .sum-lbl { font-size: 8px; text-transform: uppercase; color: #64748b; font-weight: bold; letter-spacing: .4px; }
    .sum-val { font-size: 13px; font-weight: bold; margin-top: 3px; }
    .vencido { color: #b91c1c; }
    .alerta { color: #b45309; }
    .ok { color: #0f766e; }
    h2 { font-size: 12px; margin: 14px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #cbd5e1; }
    h2.vencido { color: #b91c1c; border-color: #fecaca; }
    h2.alerta { color: #b45309; border-color: #fde68a; }
    table.list { width: 100%; border-collapse: collapse; font-size: 9px; margin-bottom: 8px; }
    table.list th { background: #0f172a; color: #fff; padding: 5px 6px; text-align: left; font-size: 8px; text-transform: uppercase; }
    table.list td { padding: 4px 6px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    table.list tr:nth-child(even) td { background: #f8fafc; }
    .num { text-align: right; white-space: nowrap; }
    .muted { color: #64748b; font-size: 8px; }
    .empty { text-align: center; padding: 14px; color: #64748b; }
    .badge-v { color: #b91c1c; font-weight: bold; }
    .badge-a { color: #b45309; font-weight: bold; }
</style>
</head>
<body>
@php
    $logoPalacio = is_file(public_path('logo.png'))
        ? 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('logo.png')))
        : null;
@endphp

<div class="hdr">
    <table class="hdr-table">
        <tr>
            <td style="width:120px; vertical-align:middle; text-align:left;">
                @if($logoPalacio)
                    <img src="{{ $logoPalacio }}" alt="El Palacio" style="height:52px; width:auto;">
                @endif
            </td>
            <td style="vertical-align:middle; text-align:center;">
                <p class="hdr-title">Reporte de lotes vencidos y por vencer</p>
                <p class="hdr-sub">Sede {{ $nombreSede }} · Por vencer: próximos {{ $diasPorVencer }} días</p>
                <p class="hdr-sub" style="font-size:8px;">Generado: {{ $generadoEn }}</p>
            </td>
            <td style="width:120px;"></td>
        </tr>
    </table>
</div>

<table class="summary">
    <tr>
        <td>
            <div class="sum-lbl">Lotes vencidos</div>
            <div class="sum-val vencido">{{ $vencidos->count() }}</div>
        </td>
        <td>
            <div class="sum-lbl">Lotes por vencer ({{ $diasPorVencer }} días)</div>
            <div class="sum-val alerta">{{ $porVencer->count() }}</div>
        </td>
        <td>
            <div class="sum-lbl">Unidades vencidas</div>
            <div class="sum-val vencido">{{ number_format((int) $vencidos->sum('cantidad'), 0) }}</div>
        </td>
        <td>
            <div class="sum-lbl">Unidades por vencer</div>
            <div class="sum-val alerta">{{ number_format((int) $porVencer->sum('cantidad'), 0) }}</div>
        </td>
    </tr>
</table>

<h2 class="vencido">Lotes vencidos</h2>
<table class="list">
    <thead>
        <tr>
            <th style="width:55px;">Vence</th>
            <th>Producto</th>
            <th style="width:95px;">Código</th>
            <th style="width:45px;" class="num">Lote</th>
            <th style="width:55px;" class="num">Cant.</th>
            <th>Estado del producto</th>
        </tr>
    </thead>
    <tbody>
        @forelse($vencidos as $l)
            <tr>
                <td><span class="badge-v">{{ $l->fecha_vencimiento?->format('d/m/Y') }}</span></td>
                <td>
                    {{ $l->producto?->nombre ?? '—' }}
                    @if($l->producto?->categoria)
                        <div class="muted">{{ $l->producto->categoria }}</div>
                    @endif
                </td>
                <td style="font-family: DejaVu Sans Mono, monospace; font-size: 8px;">{{ \App\Support\Sku::principal($l->producto?->codigo) }}</td>
                <td class="num">{{ $l->numero }}</td>
                <td class="num">{{ number_format((int) $l->cantidad, 0) }}</td>
                <td>{{ $l->notas ?: '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">No hay lotes vencidos con stock en esta sede.</td></tr>
        @endforelse
    </tbody>
</table>

<h2 class="alerta">Lotes por vencer (próximos {{ $diasPorVencer }} días)</h2>
<table class="list">
    <thead>
        <tr>
            <th style="width:55px;">Vence</th>
            <th>Producto</th>
            <th style="width:95px;">Código</th>
            <th style="width:45px;" class="num">Lote</th>
            <th style="width:55px;" class="num">Cant.</th>
            <th>Notas</th>
        </tr>
    </thead>
    <tbody>
        @forelse($porVencer as $l)
            <tr>
                <td><span class="badge-a">{{ $l->fecha_vencimiento?->format('d/m/Y') }}</span></td>
                <td>
                    {{ $l->producto?->nombre ?? '—' }}
                    @if($l->producto?->categoria)
                        <div class="muted">{{ $l->producto->categoria }}</div>
                    @endif
                </td>
                <td style="font-family: DejaVu Sans Mono, monospace; font-size: 8px;">{{ \App\Support\Sku::principal($l->producto?->codigo) }}</td>
                <td class="num">{{ $l->numero }}</td>
                <td class="num">{{ number_format((int) $l->cantidad, 0) }}</td>
                <td>{{ $l->notas ?: '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">No hay lotes por vencer en los próximos {{ $diasPorVencer }} días.</td></tr>
        @endforelse
    </tbody>
</table>
</body>
</html>
