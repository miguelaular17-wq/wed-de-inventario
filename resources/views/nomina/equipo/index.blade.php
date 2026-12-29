@extends('layouts.app')

@section('title', 'Nómina del equipo')

@section('content')
@php
    $quincena = fn ($periodo) => $periodo->fecha_inicio && $periodo->fecha_fin
        ? $periodo->fecha_inicio->format('d/m/Y').' al '.$periodo->fecha_fin->format('d/m/Y')
        : $periodo->etiqueta;
    $estadoTxt = fn ($estado) => match ($estado) {
        'CALCULADO' => 'Calculado',
        'APROBADO' => 'Aprobado',
        'PAGADO' => 'Pagado',
        'CERRADO' => 'Cerrado',
        default => $estado ?: 'Sin estado',
    };
    $estadoTag = fn ($estado) => match ($estado) {
        'PAGADO', 'CERRADO' => 'ok',
        'CALCULADO' => 'warn',
        'APROBADO' => 'manual',
        default => 'no',
    };
    $ultimaVisible = $periodos->first(fn ($periodo) => $periodo->equipo_count && $periodo->nominaVisibleParaEquipo());
    $pendientes = $periodos->filter(function ($periodo) {
        $nominaPendiente = $periodo->equipo_count && ! $periodo->nominaVisibleParaEquipo();

        return $nominaPendiente || ! $periodo->comisionesVisiblesParaEquipo();
    })->count();
@endphp
<div class="panel nomina-page equipo-nomina">
    <div class="panel-header-flex">
        <div>
            <h1 style="margin:0;">Nómina del equipo</h1>
            <p class="muted" style="margin:4px 0 0;">
                Ves tu nómina y la de tu personal cuando RRHH las marca como pagadas.
                La nómina y las comisiones se habilitan por separado.
            </p>
        </div>
    </div>

    @if(! $tieneFicha)
        <div class="equipo-aviso">
            Esta cuenta no está en ninguna ficha. En el empleado, elige su <strong>usuario del sistema</strong> y marca que es supervisor.
        </div>
    @elseif(! $esSupervisor)
        <div class="equipo-aviso">
            Tu ficha está ligada, pero no está marcada como supervisor. Mientras tanto ves solo tu nómina.
            Para ver el equipo de la sede, márcala en Información laboral.
        </div>
    @elseif($equipoCount === 0)
        <div class="equipo-aviso">No hay personal a cargo en tu sede u organigrama. Igual puedes consultar tu propia nómina.</div>
    @else
        <p class="equipo-ficha">{{ $ficha->nombre() }} · {{ $equipoCount }} persona(s) a cargo</p>
    @endif

    <div class="nomina-kpis">
        <div class="nomina-kpi"><span>Quincenas</span><strong>{{ $periodos->count() }}</strong></div>
        <div class="nomina-kpi"><span>Con algo pendiente</span><strong>{{ $pendientes }}</strong></div>
        <div class="nomina-kpi">
            <span>Última nómina visible</span>
            <strong>{{ $ultimaVisible ? '$'.number_format($ultimaVisible->equipo_total ?? 0, 2) : '—' }}</strong>
            @if($ultimaVisible)<div class="muted" style="font-size:.75rem;">{{ $quincena($ultimaVisible) }}</div>@endif
        </div>
    </div>

    <div class="table-wrap equipo-tabla">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Quincena</th>
                    <th>Estado</th>
                    <th>Personas</th>
                    <th>Nómina</th>
                    <th>Comisiones</th>
                </tr>
            </thead>
            <tbody>
                @forelse($periodos as $periodo)
                    @php
                        $nominaLista = $periodo->equipo_count && $periodo->nominaVisibleParaEquipo();
                        $comisionesListas = $periodo->comisionesVisiblesParaEquipo();
                    @endphp
                    <tr>
                        <td class="equipo-fecha">
                            <strong>{{ $quincena($periodo) }}</strong>
                            @if($ultimaVisible && $ultimaVisible->id === $periodo->id)
                                <div class="muted" style="font-size:.75rem;">Última pagada</div>
                            @endif
                        </td>
                        <td><span class="tag {{ $estadoTag($periodo->estado) }}">{{ $estadoTxt($periodo->estado) }}</span></td>
                        <td>{{ $periodo->equipo_count ?: '—' }}</td>
                        <td>
                            <div class="equipo-celda">
                                @if($nominaLista)
                                    <strong>${{ number_format($periodo->equipo_total ?? 0, 2) }}</strong>
                                    <a class="btn secondary" href="{{ route('nomina.equipo.show', $periodo) }}">Ver nómina</a>
                                @else
                                    @if(! $periodo->equipo_count)
                                        <span class="muted equipo-vacio">Sin registros</span>
                                    @endif
                                    <button type="button" class="btn secondary" disabled title="{{ $periodo->nominaVisibleParaEquipo() ? 'Sin registros en esta quincena' : 'Nómina pendiente de pago' }}">Ver nómina</button>
                                @endif
                            </div>
                        </td>
                        <td>
                            <div class="equipo-celda">
                                @if($comisionesListas)
                                    <a class="btn" href="{{ route('nomina.equipo.comisiones', $periodo) }}">Ver comisiones</a>
                                @else
                                    <button type="button" class="btn" disabled title="Comisiones pendientes de pago">Ver comisiones</button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="muted">Todavía no hay quincenas calculadas.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection

@push('head')
<style>
    .equipo-aviso {
        margin-top: 16px;
        padding: 12px 14px;
        border-radius: 10px;
        background: #fff7ed;
        border: 1px solid #fed7aa;
        color: #9a3412;
        font-size: .9rem;
    }
    .equipo-ficha { margin: 16px 0 0; color: #334155; font-weight: 600; }
    .equipo-tabla { margin-top: 4px; }
    .equipo-nomina .data-table { width: 100%; }
    .equipo-nomina .data-table th,
    .equipo-nomina .data-table td { vertical-align: middle; }
    .equipo-fecha { white-space: nowrap; }
    .equipo-fecha strong { font-variant-numeric: tabular-nums; }
    .equipo-celda { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .equipo-celda .btn { white-space: nowrap; padding: 8px 12px; }
    .equipo-nomina .btn:disabled,
    .equipo-nomina .btn:disabled:hover {
        background: #e2e8f0;
        color: #94a3b8;
        cursor: not-allowed;
        transform: none;
        box-shadow: none;
    }
    .equipo-nomina .tag { text-transform: none; letter-spacing: 0; white-space: nowrap; }
    .equipo-vacio { font-size: .86rem; }
</style>
@endpush
