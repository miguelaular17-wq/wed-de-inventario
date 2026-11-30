@extends('layouts.app')

@section('title', 'Ajustes de nómina '.$periodo->etiqueta)

@section('content')
<div class="panel nomina-page">
    <div class="panel-header-flex">
        <div>
            <a href="{{ route('nomina.periodos.show', $periodo) }}" class="muted" style="font-size:.82rem;">← Período {{ $periodo->etiqueta }}</a>
            <h1 style="margin:4px 0 0;">Ajustes de nómina</h1>
            <p class="muted" style="margin:4px 0 0;">Salario, inasistencia de más, bonificación o deducción faltante · con TXT si no se pagó.</p>
        </div>
        <a class="btn primary" href="{{ route('nomina.periodos.ajustes.create', $periodo) }}">+ Nuevo ajuste</a>
    </div>

    @if(session('status'))<div class="alert success" style="margin-top:12px;">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="alert error" style="margin-top:12px;">{{ $errors->first() }}</div>@endif

    <div class="table-wrap" style="margin-top:16px;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Motivo</th>
                    <th>Fecha pago</th>
                    <th>Tasa BCV</th>
                    <th>Líneas</th>
                    <th>A pagar USD</th>
                    <th>Creado</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($ajustes as $a)
                    <tr>
                        <td>{{ $a->id }}</td>
                        <td>{{ $a->motivo }}</td>
                        <td>{{ $a->fecha_pago?->format('d/m/Y') }}</td>
                        <td>{{ number_format((float) $a->tasa_bcv, 4, ',', '.') }}</td>
                        <td>{{ $a->lineas->count() }}</td>
                        <td>${{ number_format((float) $a->lineas->sum('a_pagar'), 2) }}</td>
                        <td class="muted" style="font-size:.8rem;">{{ $a->creador?->name }} · {{ $a->created_at?->format('d/m/Y H:i') }}</td>
                        <td style="text-align:right;"><a class="btn" href="{{ route('nomina.periodos.ajustes.show', [$periodo, $a]) }}">Ver</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="muted" style="text-align:center;padding:20px;">Aún no hay ajustes. Crea el primero.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
