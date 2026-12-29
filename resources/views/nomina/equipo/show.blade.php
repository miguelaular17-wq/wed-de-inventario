@extends('layouts.app')

@section('title', 'Equipo · '.$periodo->etiqueta)

@section('content')
@php
    $totalOtros = (float) $registros->sum('total_otros_ingresos');
    $totalDeducciones = (float) $registros->sum('total_deducciones');
    $totalPagar = (float) $registros->sum('total_pagar');
@endphp
<div class="panel nomina-page">
    <div class="panel-header-flex">
        <div>
            <a href="{{ route('nomina.equipo.index') }}" class="muted" style="font-size:.82rem;">← Nómina del equipo</a>
            <h1 style="margin:4px 0 0;">Quincena {{ $periodo->fecha_inicio?->format('d/m/Y') }} al {{ $periodo->fecha_fin?->format('d/m/Y') }}</h1>
            <p class="muted" style="margin:4px 0 0;">Tú y personal a tu cargo · Estado: <strong>{{ $periodo->estado }}</strong></p>
        </div>
        <div>
            @if($periodo->comisionesVisiblesParaEquipo())
                <a class="btn primary" href="{{ route('nomina.equipo.comisiones', $periodo) }}">Ver comisiones</a>
            @else
                <span class="muted" style="font-size:.82rem;">Comisiones pendientes de pago</span>
            @endif
        </div>
    </div>

    <div class="nomina-kpis">
        <div class="nomina-kpi"><span>Personas</span><strong>{{ $registros->count() }}</strong></div>
        <div class="nomina-kpi"><span>Horas extras</span><strong>${{ number_format($totalOtros, 2) }}</strong></div>
        <div class="nomina-kpi warn"><span>Deducciones</span><strong>${{ number_format($totalDeducciones, 2) }}</strong></div>
        <div class="nomina-kpi"><span>Nómina a pagar</span><strong>${{ number_format($totalPagar, 2) }}</strong></div>
    </div>

    <div class="table-wrap" style="margin-top:16px;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Empleado</th>
                    <th>Horas extras</th>
                    <th>IAS</th>
                    <th>Adelantos</th>
                    <th>Bonificaciones</th>
                    <th>Deducciones</th>
                    <th>Préstamos</th>
                    <th>Total deducciones</th>
                    <th>Nómina a pagar</th>
                </tr>
            </thead>
            <tbody>
                @forelse($registros as $registro)
                    @php
                        $desglose = $registro->desglose();
                        $lineasDesc = $registro->lineasDescuentoTotal();
                    @endphp
                    <tr>
                        <td>
                            <strong>{{ $registro->empleado?->nombre() ?? '—' }}</strong>
                            <div class="muted" style="font-size:.75rem;">{{ $registro->empleado?->nombreSede() }} · {{ $registro->empleado?->nombreCargo() }}</div>
                        </td>
                        <td>${{ number_format($desglose['horas_extras'] ?? 0, 2) }}</td>
                        <td>
                            @include('nomina.partials.descuento-comentarios', [
                                'monto' => $desglose['inasistencias'] ?? 0,
                                'lineas' => collect($lineasDesc)->where('grupo', 'inasistencia')->values()->all(),
                                'titulo' => 'Inasistencias',
                            ])
                        </td>
                        <td>
                            @include('nomina.partials.descuento-comentarios', [
                                'monto' => $desglose['abonos_sueldo'] ?? 0,
                                'lineas' => collect($lineasDesc)->where('grupo', 'adelanto')->values()->all(),
                                'titulo' => 'Adelantos',
                            ])
                        </td>
                        <td>${{ number_format($registro->montoBonificaciones(), 2) }}</td>
                        <td>
                            @include('nomina.partials.descuento-comentarios', [
                                'monto' => $registro->montoDeduccionesAjuste(),
                                'lineas' => collect($lineasDesc)->whereIn('grupo', ['deduccion', 'mercancia', 'faltante_caja'])->values()->all(),
                                'titulo' => 'Deducciones',
                            ])
                        </td>
                        <td>
                            @include('nomina.partials.descuento-comentarios', [
                                'monto' => $desglose['prestamos'] ?? 0,
                                'lineas' => collect($lineasDesc)->where('grupo', 'prestamo')->values()->all(),
                                'titulo' => 'Préstamos',
                            ])
                        </td>
                        <td>
                            @include('nomina.partials.descuento-comentarios', [
                                'monto' => $registro->total_deducciones,
                                'lineas' => $lineasDesc,
                                'titulo' => 'Total deducciones',
                            ])
                        </td>
                        <td><strong>${{ number_format($registro->total_pagar, 2) }}</strong></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="muted">Nadie de tu equipo aparece en esta quincena.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
