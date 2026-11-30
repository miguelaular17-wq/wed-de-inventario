@extends('layouts.app')

@section('title', 'Ajuste de nómina '.$periodo->etiqueta)

@section('content')
@php
    $tasa = (float) $ajuste->tasa_bcv;
    $aPagar = (float) $lineas->sum('a_pagar');
@endphp
<div class="panel nomina-page">
    <div class="panel-header-flex">
        <div>
            <a href="{{ route('nomina.periodos.ajustes.index', $periodo) }}" class="muted" style="font-size:.82rem;">← Ajustes {{ $periodo->etiqueta }}</a>
            <h1 style="margin:4px 0 0;">Ajuste de nómina</h1>
            <p class="muted" style="margin:4px 0 0;">
                {{ $ajuste->motivo }} · Pago el {{ $ajuste->fecha_pago?->format('d/m/Y') }} · Tasa BCV {{ number_format($tasa, 2) }}
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;">
            <a class="btn primary" href="{{ route('nomina.periodos.ajustes.reporte', [$periodo, $ajuste]) }}">PDF</a>
            <a class="btn" href="{{ route('nomina.periodos.ajustes.reporte', [$periodo, $ajuste, 'formato' => 'xlsx']) }}">Excel</a>
            @if($periodo->estado !== 'CERRADO')
                <form method="POST" action="{{ route('nomina.periodos.ajustes.destroy', [$periodo, $ajuste]) }}" onsubmit="return confirm('¿Eliminar este ajuste? Los TXT ya descargados no se anulan en el banco.');">
                    @csrf
                    @method('DELETE')
                    <button class="btn secondary" type="submit">Eliminar</button>
                </form>
            @endif
        </div>
    </div>

    @if(session('status'))<div class="alert success" style="margin-top:12px;">{{ session('status') }}</div>@endif

    <div class="nomina-kpis">
        <div class="nomina-kpi"><span>Personas</span><strong>{{ $lineas->count() }}</strong></div>
        <div class="nomina-kpi"><span>Créditos</span><strong>{{ $lineas->filter(fn ($l) => $l->tipo !== 'DEDUCCION')->count() }}</strong></div>
        <div class="nomina-kpi"><span>Deducciones</span><strong>{{ $lineas->where('tipo', 'DEDUCCION')->count() }}</strong></div>
        <div class="nomina-kpi warn"><span>No se les pagó</span><strong>{{ $lineas->where('no_pagado', true)->count() }}</strong></div>
        <div class="nomina-kpi"><span>A pagar USD</span><strong>${{ number_format($aPagar, 2) }}</strong></div>
        <div class="nomina-kpi"><span>A pagar Bs</span><strong>Bs {{ number_format($aPagar * $tasa, 2) }}</strong></div>
    </div>

    <h3 style="margin:20px 0 0;">Detalle</h3>
    @include('nomina.periodos.ajustes._tabla', ['filas' => $lineas, 'tasa' => $tasa])

    <h3 style="margin:24px 0 0;">TXT del banco</h3>
    <p class="muted" style="margin:4px 0 8px;">Solo créditos (salario, inasistencia de más o bono) marcados como «No se le pagó».</p>
    <table class="data-table">
        <thead><tr><th>Empresa</th><th>Empleados</th><th>USD</th><th>Bs</th><th></th></tr></thead>
        <tbody>
            @forelse($bancoPorEmpresa as $fila)
                @if($fila->empresa)
                    <tr>
                        <td><strong>{{ $fila->empresa->codigo }}</strong><div class="muted" style="font-size:.78rem;">{{ $fila->empresa->nombre }}</div></td>
                        <td>{{ $fila->empleados }}</td>
                        <td>${{ number_format($fila->usd, 2) }}</td>
                        <td>Bs {{ number_format($fila->usd * $tasa, 2) }}</td>
                        <td style="text-align:right;">
                            <a class="btn primary" href="{{ route('nomina.periodos.ajustes.banco', [$periodo, $ajuste, $fila->empresa]) }}">Descargar TXT</a>
                        </td>
                    </tr>
                @else
                    <tr><td colspan="5"><strong>Sin empresa</strong> · {{ $fila->empleados }} · ${{ number_format($fila->usd, 2) }}</td></tr>
                @endif
            @empty
                <tr><td colspan="5" class="muted">Nadie tiene monto pendiente de pago en el TXT.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
