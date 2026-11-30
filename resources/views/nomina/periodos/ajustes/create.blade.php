@extends('layouts.app')

@section('title', 'Ajuste de nómina · bonos / deducciones')

@section('content')
@php
    $filas = $valores['filas'] ?? [];
    $defaultPagado = $valores['default_pagado'] ?? 'si';
    $hayPrevia = $vistaPrevia !== null;
@endphp
<div class="panel nomina-page">
    <div class="panel-header-flex">
        <div>
            <a href="{{ route('nomina.periodos.ajustes.index', $periodo) }}" class="muted" style="font-size:.82rem;">← Ajustes {{ $periodo->etiqueta }}</a>
            <h1 style="margin:4px 0 0;">Ajuste / bonos y deducciones</h1>
            <p class="muted" style="margin:4px 0 0;">
                Elige personas, indica bono o deducción y marca si ya cobraron. Quincena en <strong>{{ $periodo->estado }}</strong>.
            </p>
        </div>
        <a class="btn secondary" href="{{ route('nomina.periodos.show', $periodo) }}">Volver al período</a>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-top:16px;">
        <div class="nomina-card" style="margin:0;border-color:#93c5fd;background:#eff6ff;">
            <h3 style="margin:0 0 6px;color:#1e3a8a;">No se le pagó</h3>
            <p class="muted" style="margin:0;font-size:.86rem;line-height:1.45;">
                El bono se registra en la quincena y el TXT paga el <strong>monto completo</strong>
                (complemento si ya está PAGADO, o primera vez).
            </p>
        </div>
        <div class="nomina-card" style="margin:0;border-color:#fcd34d;background:#fffbeb;">
            <h3 style="margin:0 0 6px;color:#92400e;">Ya se le pagó</h3>
            <p class="muted" style="margin:0;font-size:.86rem;line-height:1.45;">
                Se registra el bono o la deducción en la quincena, pero el TXT <strong>no vuelve a pagar</strong> ese monto.
            </p>
        </div>
    </div>

    @if($errors->any())
        <div class="alert error" style="margin-top:12px;">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ route('nomina.periodos.ajustes.store', $periodo) }}" id="form-ajuste-nomina">
        @csrf

        <div class="nomina-card" style="margin-top:16px;">
            <h3>Datos del pago</h3>
            <div class="nomina-form-grid">
                <div class="field field-wide">
                    <label>Motivo</label>
                    <input type="text" name="motivo" value="{{ $valores['motivo'] }}" minlength="3" maxlength="255" required placeholder="Ej.: bono por meta / deducción faltante / no se le pagó">
                </div>
                <div class="field">
                    <label>Fecha de pago (TXT)</label>
                    <input type="date" name="fecha_pago" value="{{ $valores['fecha_pago'] }}" required>
                </div>
                <div class="field">
                    <label>Tasa BCV</label>
                    <input type="number" step="0.0001" min="0" name="tasa_bcv" value="{{ number_format((float) $valores['tasa_bcv'], 4, '.', '') }}" required>
                </div>
            </div>
            <p class="muted" style="margin:10px 0 0;font-size:.82rem;">
                Las <strong>deducciones</strong> se registran en la nómina; no generan línea de pago en el TXT.
                Solo los <strong>bonos</strong> en «No se le pagó» salen en el archivo del banco.
            </p>
        </div>

        @if($hayPrevia)
            @php
                $totalPagar = (float) $vistaPrevia->sum('a_pagar');
                $tasa = (float) $valores['tasa_bcv'];
            @endphp
            <div class="nomina-card" style="margin-top:16px;border-color:#93c5fd;">
                <h3>Vista previa</h3>
                <div class="nomina-kpis">
                    <div class="nomina-kpi"><span>Personas</span><strong>{{ $vistaPrevia->count() }}</strong></div>
                    <div class="nomina-kpi"><span>Bonos</span><strong>{{ $vistaPrevia->where('tipo', 'BONIFICACION')->count() }}</strong></div>
                    <div class="nomina-kpi"><span>Deducciones</span><strong>{{ $vistaPrevia->where('tipo', 'DEDUCCION')->count() }}</strong></div>
                    <div class="nomina-kpi"><span>A pagar USD</span><strong>${{ number_format($totalPagar, 2) }}</strong></div>
                    <div class="nomina-kpi"><span>A pagar Bs</span><strong>Bs {{ number_format($totalPagar * $tasa, 2) }}</strong></div>
                </div>
                @include('nomina.periodos.ajustes._tabla', ['filas' => $vistaPrevia, 'tasa' => $tasa])
            </div>
        @endif

        <div class="nomina-card" style="margin-top:16px;">
            <h3>Personas</h3>
            <p class="muted">
                Marca a quienes entran e indica tipo y monto.
                @if($periodoPagado)
                    Por defecto se asume <strong>Ya se le pagó</strong>. Cambia a “No se le pagó” para complementar el bono por TXT.
                @else
                    Por defecto se asume <strong>No se le pagó</strong>. Si alguien ya cobró ese bono por fuera, márcalo como pagado.
                @endif
            </p>
            @include('nomina.partials.empleado-tabla-buscador', ['target' => 'tabla-ajuste-empleados'])
            <div class="table-wrap" style="margin-top:8px;">
                <table class="data-table" id="tabla-ajuste-empleados">
                    <thead>
                        <tr>
                            <th style="width:32px;"><input type="checkbox" id="ajuste-marcar-todos" title="Marcar los visibles"></th>
                            <th>Empleado</th>
                            <th style="text-align:right;">Nómina quincena</th>
                            <th>Tipo</th>
                            <th>Monto USD</th>
                            <th>Detalle (opcional)</th>
                            <th>¿Se le pagó?</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($registros as $reg)
                            @php
                                $id = (int) $reg->empleado_id;
                                $fila = $filas[$id] ?? null;
                                $marcado = $fila !== null;
                                $noPagado = $marcado ? (bool) $fila['no_pagado'] : ($defaultPagado === 'no');
                                $tipo = $fila['tipo'] ?? 'BONIFICACION';
                                $monto = $fila['monto'] ?? '';
                                $detalle = $fila['detalle'] ?? '';
                                $buscar = mb_strtolower(trim(implode(' ', array_filter([
                                    $reg->empleado->nombre(),
                                    $reg->empleado->cedula(),
                                    $reg->empleado->nombreSede(),
                                    $reg->empleado->nombreCargo(),
                                ]))));
                            @endphp
                            <tr data-empleado-buscar="{{ $buscar }}">
                                <td><input type="checkbox" name="empleados[]" value="{{ $id }}" data-ajuste-check @checked($marcado)></td>
                                <td>
                                    {{ $reg->empleado->nombre() }}
                                    <div class="muted" style="font-size:.72rem;">{{ $reg->empleado->cedula() ?: 'Sin cédula' }} · {{ $reg->empleado->nombreSede() }}</div>
                                </td>
                                <td style="text-align:right;"><strong>${{ number_format((float) $reg->total_pagar, 2) }}</strong></td>
                                <td>
                                    <select name="tipo[{{ $id }}]" style="padding:4px 6px;border:1px solid #cbd5e1;border-radius:6px;">
                                        <option value="BONIFICACION" @selected($tipo === 'BONIFICACION')>Bono</option>
                                        <option value="DEDUCCION" @selected($tipo === 'DEDUCCION')>Deducción</option>
                                    </select>
                                </td>
                                <td>
                                    <input type="number" step="0.01" min="0" name="monto[{{ $id }}]" value="{{ $monto !== '' ? number_format((float) $monto, 2, '.', '') : '' }}"
                                           placeholder="0.00" style="width:100px;padding:4px 6px;border:1px solid #cbd5e1;border-radius:6px;">
                                </td>
                                <td>
                                    <input type="text" name="detalle[{{ $id }}]" value="{{ $detalle }}" maxlength="255" placeholder="Opcional"
                                           style="width:140px;padding:4px 6px;border:1px solid #cbd5e1;border-radius:6px;">
                                </td>
                                <td>
                                    <select name="pagado[{{ $id }}]" style="padding:4px 6px;border:1px solid #cbd5e1;border-radius:6px;">
                                        <option value="si" @selected(! $noPagado)>Ya se le pagó</option>
                                        <option value="no" @selected($noPagado)>No se le pagó</option>
                                    </select>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="muted">No hay recibos calculados en esta quincena.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:16px;align-items:center;">
            <button class="btn" type="submit" name="accion" value="previsualizar">Calcular vista previa</button>
            <button class="btn primary" type="submit" name="accion" value="guardar">Guardar ajuste + TXT</button>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const todos = document.getElementById('ajuste-marcar-todos');
    if (todos) {
        todos.addEventListener('change', function () {
            document.querySelectorAll('#tabla-ajuste-empleados tr[data-empleado-buscar]').forEach(function (fila) {
                if (fila.style.display === 'none') return;
                const check = fila.querySelector('[data-ajuste-check]');
                if (check) check.checked = todos.checked;
            });
        });
    }
    const form = document.getElementById('form-ajuste-nomina');
    if (form) {
        form.addEventListener('submit', function (event) {
            if (!form.querySelector('[data-ajuste-check]:checked')) {
                event.preventDefault();
                alert('Marca al menos una persona.');
            }
        });
    }
});
</script>
@endpush
