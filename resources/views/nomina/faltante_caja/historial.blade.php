@extends('layouts.app')

@section('title', $empleado ? 'Historial faltante · '.$empleado->nombre() : 'Historial de faltante de caja')

@push('head')
<style>
.fc-hist-leyenda {
    margin-top: 10px;
    padding: 10px 12px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    font-size: .82rem;
    color: #475569;
    line-height: 1.45;
}
.fc-hist-leyenda strong { color: #0f172a; }
.fc-hist-kpis .nomina-kpi span { font-size: .72rem; }
.fc-hist-kpis .nomina-kpi .fc-kpi-hint {
    display: block;
    margin-top: 4px;
    font-size: .68rem;
    font-weight: 500;
    color: #64748b;
    line-height: 1.25;
}
.fc-sit {
    display: inline-block;
    max-width: 100%;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: .75rem;
    font-weight: 700;
    line-height: 1.3;
    white-space: normal;
}
.fc-sit--cuenta { background: #fef3c7; color: #92400e; }
.fc-sit--marcado { background: #ffedd5; color: #9a3412; }
.fc-sit--aplicado { background: #dbeafe; color: #1e40af; }
.fc-sit--sin-descuento { background: #e2e8f0; color: #334155; }
.fc-sit--ajuste { background: #fee2e2; color: #991b1b; }
.fc-sit--cancelado { background: #f1f5f9; color: #64748b; text-decoration: line-through; }
.fc-mov {
    display: inline-block;
    font-size: .78rem;
    font-weight: 700;
}
.fc-mov--entra { color: #15803d; }
.fc-mov--baja { color: #b91c1c; }
.fc-hist-nota {
    font-size: .86rem;
    color: #0f172a;
    max-width: 280px;
}
.fc-hist-nota .muted { font-size: .75rem; }
.fc-hist-quien {
    font-size: .82rem;
    color: #334155;
}
.fc-hist-quien .muted { font-size: .72rem; }
.fc-hist-table td { vertical-align: top; }
.fc-hist-table th:nth-child(3),
.fc-hist-table td:nth-child(3) { text-align: right; font-variant-numeric: tabular-nums; }
</style>
@endpush

@section('content')
@php $dinero = fn ($v) => '$'.number_format((float) $v, 2); @endphp
<div class="panel nomina-page">
    <div class="panel-header-flex">
        <div>
            <a href="{{ route('nomina.faltante_caja.index') }}" class="muted" style="font-size:.82rem;">← Faltante de caja</a>
            <h1 style="margin:4px 0 0;">Historial de faltante de caja</h1>
            <p class="muted" style="margin:4px 0 0;">
                Cuenta por persona: qué entró, qué bajó, qué sigue pendiente y qué ya se descontó.
            </p>
        </div>
    </div>

    <form method="GET" action="{{ route('nomina.faltante_caja.historial') }}" class="filter-bar" style="margin-top:16px;">
        <div class="field field-wide">
            <label>Buscar persona</label>
            <input type="text" name="q" value="{{ $q }}" placeholder="Nombre o cédula" autofocus>
        </div>
        <div class="field">
            <label>Desde</label>
            <input type="date" name="desde" value="{{ $desde }}">
        </div>
        <div class="field">
            <label>Hasta</label>
            <input type="date" name="hasta" value="{{ $hasta }}">
        </div>
        @if($empleado)
            <input type="hidden" name="empleado_id" value="{{ $empleado->id }}">
        @endif
        <div class="field" style="display:flex;align-items:flex-end;">
            <button class="btn primary" type="submit">Ver historial</button>
        </div>
    </form>

    @if($candidatos->isNotEmpty())
        <div class="nomina-card" style="margin-top:16px;">
            <h3 style="margin-top:0;">Elige a la persona</h3>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Empleado</th>
                        <th>Cédula</th>
                        <th>Sede</th>
                        <th>Cargo</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($candidatos as $candidato)
                        <tr>
                            <td><strong>{{ $candidato->nombre() }}</strong></td>
                            <td>{{ $candidato->cedula() ?: '—' }}</td>
                            <td>{{ $candidato->nombreSede() }}</td>
                            <td>{{ $candidato->nombreCargo() }}</td>
                            <td style="text-align:right;">
                                <a class="btn primary" href="{{ route('nomina.faltante_caja.historial', array_filter([
                                    'empleado' => $candidato->id,
                                    'desde' => $desde,
                                    'hasta' => $hasta,
                                ])) }}">Ver historial</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @elseif(! $empleado)
        <p class="muted" style="margin-top:20px;">Escribe un nombre o cédula para ver el historial de esa persona.</p>
    @else
        <div class="nomina-card" style="margin-top:16px;">
            <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start;">
                <div>
                    <h3 style="margin:0;">
                        <a href="{{ route('nomina.empleados.show', $empleado) }}">{{ $empleado->nombre() }}</a>
                    </h3>
                    <p class="muted" style="margin:4px 0 0;">
                        {{ $empleado->cedula() ?: 'Sin cédula' }} · {{ $empleado->nombreSede() }} · {{ $empleado->nombreCargo() }}
                    </p>
                </div>
                <a class="btn secondary" href="{{ route('nomina.faltante_caja.index', ['q' => $empleado->nombre()]) }}">Ir a su cuenta</a>
            </div>
            <div class="fc-hist-leyenda">
                <strong>Cómo leerlo:</strong>
                primero el faltante <em>entra a la cuenta</em>;
                después se decide si se descuenta (nómina/comisión) o no;
                cuando se aplica en la quincena, queda como <em>ya descontado</em>.
                Una <em>baja</em> solo reduce el saldo (no es un descuento de pago).
            </div>
        </div>

        <div class="nomina-kpis fc-hist-kpis" style="margin-top:16px;">
            <div class="nomina-kpi">
                <span>Movimientos</span>
                <strong>{{ $totales['movimientos'] }}</strong>
                <span class="fc-kpi-hint">Registros en el rango</span>
            </div>
            <div class="nomina-kpi">
                <span>Cargado a la cuenta</span>
                <strong>{{ $dinero($totales['sumado']) }}</strong>
                <span class="fc-kpi-hint">Faltantes que se sumaron</span>
            </div>
            <div class="nomina-kpi">
                <span>Bajado de la cuenta</span>
                <strong>{{ $dinero($totales['restado']) }}</strong>
                <span class="fc-kpi-hint">Ajustes / restas</span>
            </div>
            <div class="nomina-kpi">
                <span>En cuenta ahora</span>
                <strong>{{ $dinero($cuenta['cuenta'] ?? 0) }}</strong>
                <span class="fc-kpi-hint">Saldo vivo por decidir</span>
            </div>
            <div class="nomina-kpi">
                <span>Marcado a descontar</span>
                <strong>{{ $dinero($cuenta['a_descontar'] ?? 0) }}</strong>
                <span class="fc-kpi-hint">Ya decidido, aún no aplicado</span>
            </div>
            <div class="nomina-kpi">
                <span>Ya descontado</span>
                <strong>{{ $dinero($totales['aplicado']) }}</strong>
                <span class="fc-kpi-hint">Aplicado en quincena</span>
            </div>
        </div>

        <div class="table-wrap" style="margin-top:16px;">
            <table class="data-table fc-hist-table">
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Qué pasó</th>
                        <th>Monto</th>
                        <th>Situación</th>
                        <th>Nota</th>
                        <th>Quincena</th>
                        <th>Registró</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($lineas as $item)
                        @php
                            $esResta = $item->esResta();
                            $nota = $item->notaHistorial();
                        @endphp
                        <tr>
                            <td>{{ $item->fecha?->format('d/m/Y') }}</td>
                            <td>
                                <span class="fc-mov {{ $esResta ? 'fc-mov--baja' : 'fc-mov--entra' }}">
                                    {{ $item->etiquetaMovimiento() }}
                                </span>
                            </td>
                            <td style="{{ $esResta ? 'color:#b91c1c;font-weight:700;' : 'font-weight:700;' }}">
                                {{ $esResta ? '−' : '+' }}{{ $dinero(abs((float) $item->monto)) }}
                            </td>
                            <td>
                                <span class="fc-sit {{ $item->situacionClase() }}">{{ $item->etiquetaSituacion() }}</span>
                            </td>
                            <td class="fc-hist-nota">
                                @if($nota !== '')
                                    {{ $nota }}
                                @else
                                    <span class="muted">Sin nota</span>
                                @endif
                            </td>
                            <td>
                                @if($item->periodo)
                                    <div style="font-weight:600;font-size:.84rem;">#{{ $item->periodo->id }}</div>
                                    <div class="muted" style="font-size:.72rem;">{{ $item->periodo->etiqueta }}</div>
                                @elseif($item->estado === 'APLICADO')
                                    <span class="muted">Sin quincena</span>
                                @else
                                    <span class="muted">Aún no</span>
                                @endif
                            </td>
                            <td class="fc-hist-quien">
                                {{ $item->creador?->name ?: '—' }}
                                <div class="muted">{{ $item->created_at?->format('d/m/Y H:i') }}</div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="muted">
                                @if($desde || $hasta)
                                    No hay movimientos en ese rango de fechas.
                                @else
                                    Esta persona todavía no tiene faltantes de caja registrados.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
