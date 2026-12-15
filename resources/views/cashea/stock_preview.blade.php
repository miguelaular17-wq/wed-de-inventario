@extends('layouts.app')

@section('title', 'Cashea · Revisión de stock')

@section('content')
@php
    $filas = collect($filas);
    $porEstado = [
        'actualizar' => ['Se actualizará el stock', '#16a34a'],
        'igual' => ['Ya coincide', '#0369a1'],
        'sin_match' => ['Sin match en inventario', '#dc2626'],
    ];
@endphp
<div class="panel" style="max-width:1280px; margin:0 auto;">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap;">
        <div>
            <h1 style="margin:0;">Cashea · Revisión de stock</h1>
            <p class="muted" style="margin:6px 0 0;">
                {{ $nombre }}
                · {{ $totales['total'] }} productos en {{ count($hojas) }} hojas
                · stock desde {{ $sede ?: 'todas las sedes' }}
            </p>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="{{ route('cashea.stock.index') }}" class="btn secondary">Volver</a>
            <a href="{{ route('cashea.stock.descargar', $token) }}" class="btn" style="font-weight:700;">
                Descargar Excel (misma estructura, solo Stock)
            </a>
        </div>
    </div>

    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:12px; margin:18px 0;">
        @foreach($porEstado as $key => [$label, $color])
            <div class="panel" style="padding:14px; border-left:4px solid {{ $color }};">
                <div class="muted" style="font-size:.75rem; text-transform:uppercase; font-weight:700;">{{ $label }}</div>
                <div style="font-size:1.5rem; font-weight:800; color:{{ $color }};">{{ number_format($totales[$key] ?? 0) }}</div>
            </div>
        @endforeach
    </div>

    <div class="tc-modern" style="overflow:auto;">
        <table style="width:100%; border-collapse:collapse; font-size:.88rem;">
            <thead>
                <tr style="background:#f8fafc; text-align:left;">
                    <th style="padding:8px;">Hoja</th>
                    <th style="padding:8px;">SKU Cashea</th>
                    <th style="padding:8px;">Título</th>
                    <th style="padding:8px;">Match</th>
                    <th style="padding:8px; text-align:right;">Stock Cashea</th>
                    <th style="padding:8px; text-align:right;">Stock nuevo</th>
                    <th style="padding:8px;">Estado</th>
                </tr>
            </thead>
            <tbody>
                @foreach($filas as $f)
                    @php
                        $color = match($f['estado']) {
                            'actualizar' => '#166534',
                            'igual' => '#075985',
                            default => '#991b1b',
                        };
                        $bg = match($f['estado']) {
                            'actualizar' => '#f0fdf4',
                            'igual' => '#f0f9ff',
                            default => '#fef2f2',
                        };
                    @endphp
                    <tr style="background:{{ $bg }}; border-top:1px solid #e2e8f0;">
                        <td style="padding:8px; white-space:nowrap;">{{ $f['hoja'] }}</td>
                        <td style="padding:8px; font-family:ui-monospace,monospace;">{{ $f['sku'] ?: '—' }}</td>
                        <td style="padding:8px; max-width:320px;">{{ \Illuminate\Support\Str::limit($f['titulo'], 70) }}</td>
                        <td style="padding:8px;">
                            @if($f['codigo_local'])
                                <strong>{{ $f['codigo_local'] }}</strong>
                                <div class="muted" style="font-size:.75rem;">{{ \Illuminate\Support\Str::limit($f['nombre_local'], 50) }} · {{ $f['match'] }}</div>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td style="padding:8px; text-align:right;">{{ number_format($f['stock_cashea']) }}</td>
                        <td style="padding:8px; text-align:right; font-weight:700; color:{{ $color }};">
                            {{ number_format($f['stock_nuevo']) }}
                            @if($f['cambia'])
                                <div class="muted" style="font-size:.7rem; font-weight:600;">era {{ number_format($f['stock_cashea']) }}</div>
                            @endif
                        </td>
                        <td style="padding:8px; color:{{ $color }}; font-weight:700; text-transform:uppercase; font-size:.72rem;">
                            {{ $f['estado'] }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
