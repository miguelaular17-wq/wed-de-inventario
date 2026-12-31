@extends('layouts.app')

@section('title', 'Pagos manuales nómina')

@section('content')
<div class="panel nomina-page">
    <div class="panel-header-flex">
        <div>
            <h1 style="margin:0;">Pagos manuales · sin empresa</h1>
            <p class="muted" style="margin:4px 0 0;">
                Nómina y comisiones enviadas desde el TXT. Ve pagando uno a uno; cada “Pagar” abre la factura con los datos listos.
            </p>
        </div>
        <div class="nomina-kpi" style="min-width:140px;">
            <span>Pendiente</span>
            <strong>${{ number_format($totalPendienteUsd, 2, ',', '.') }}</strong>
        </div>
    </div>

    <form method="GET" class="filter-bar" style="margin-top:16px;">
        <div class="field">
            <label>Estado</label>
            <select name="estado">
                <option value="PENDIENTE" @selected($estado === 'PENDIENTE')>Pendiente</option>
                <option value="PAGADO" @selected($estado === 'PAGADO')>Pagado</option>
                <option value="" @selected($estado === '')>Todos</option>
            </select>
        </div>
        <div class="field">
            <label>Tipo</label>
            <select name="tipo">
                <option value="">Todos</option>
                <option value="NOMINA" @selected($tipo === 'NOMINA')>Nómina</option>
                <option value="COMISION" @selected($tipo === 'COMISION')>Comisión</option>
            </select>
        </div>
        <div class="field">
            <label>Desde</label>
            <input type="date" name="desde" value="{{ $desde }}">
        </div>
        <div class="field">
            <label>Hasta</label>
            <input type="date" name="hasta" value="{{ $hasta }}">
        </div>
        <div class="field" style="display:flex;align-items:flex-end;gap:8px;">
            <button class="btn primary" type="submit">Filtrar</button>
            <a class="btn" href="{{ route('finanzas.pagos_manual_nomina.excel', request()->query()) }}">Excel</a>
        </div>
    </form>
    <p class="muted" style="margin:8px 0 0;font-size:.8rem;">Desde y hasta filtran la quincena. El Excel sale con el mismo filtro.</p>

    <div class="table-wrap" style="margin-top:16px;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Persona</th>
                    <th>Cédula</th>
                    <th>Tipo</th>
                    <th>Quincena</th>
                    <th>Fecha de pago</th>
                    <th>USD</th>
                    <th>Bs</th>
                    <th>Estado</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($items as $pago)
                    <tr>
                        <td>
                            <strong>{{ $pago->empleado?->nombre() ?? '—' }}</strong>
                        </td>
                        <td>{{ $pago->empleado?->cedula() ?: '—' }}</td>
                        <td>{{ $pago->etiquetaTipo() }}</td>
                        <td>{{ $pago->periodo?->etiqueta ?? '—' }}</td>
                        <td>{{ $pago->pagado_at?->format('d/m/Y') ?: '—' }}</td>
                        <td>${{ number_format($pago->monto_usd, 2, ',', '.') }}</td>
                        <td>Bs {{ number_format($pago->montoBs(), 2, ',', '.') }}</td>
                        <td>
                            {{ $pago->estado }}
                            @if($pago->pagadoPor)
                                <div class="muted" style="font-size:.72rem;">por {{ $pago->pagadoPor->name }}</div>
                            @elseif($pago->enviadoPor)
                                <div class="muted" style="font-size:.72rem;">por {{ $pago->enviadoPor->name }}</div>
                            @endif
                        </td>
                        <td>
                            @if($pago->isPendiente())
                                <a class="btn primary" href="{{ route('finanzas.pagos_manual_nomina.pagar', $pago) }}">Pagar</a>
                            @else
                                <form method="POST" action="{{ route('finanzas.pagos_manual_nomina.deshacer', $pago) }}{{ request()->getQueryString() ? '?'.request()->getQueryString() : '' }}" onsubmit="return confirm('¿Deshacer este pagado? Vuelve a pendiente. Si el dinero ya salió, el egreso de caja no se borra.');">
                                    @csrf
                                    <button class="btn" type="submit">Deshacer</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="muted">No hay pagos en este filtro.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div style="margin-top:16px;">{{ $items->links() }}</div>
</div>
@endsection
