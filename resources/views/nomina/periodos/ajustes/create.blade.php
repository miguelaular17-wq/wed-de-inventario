@extends('layouts.app')

@section('title', 'Ajuste de nómina · período')

@section('content')
@php
    $filas = $valores['filas'] ?? [];
    $defaultPagado = $valores['default_pagado'] ?? 'si';
    $hayPrevia = $vistaPrevia !== null;
    $opcionesTipo = [
        'SALARIO' => 'Ajuste de salario',
        'INASISTENCIA' => 'Inasistencia de más',
        'BONIFICACION' => 'Bonificación faltante',
        'DEDUCCION' => 'Deducción faltante',
    ];
@endphp
<div class="panel nomina-page">
    <div class="panel-header-flex">
        <div>
            <a href="{{ route('nomina.periodos.ajustes.index', $periodo) }}" class="muted" style="font-size:.82rem;">← Ajustes {{ $periodo->etiqueta }}</a>
            <h1 style="margin:4px 0 0;">Ajuste de nómina</h1>
            <p class="muted" style="margin:4px 0 0;">
                Corrige salario, una inasistencia de más, o un bono/deducción que faltó. Quincena en <strong>{{ $periodo->estado }}</strong>.
            </p>
        </div>
        <a class="btn secondary" href="{{ route('nomina.periodos.show', $periodo) }}">Volver al período</a>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-top:16px;">
        <div class="nomina-card" style="margin:0;border-color:#93c5fd;background:#eff6ff;">
            <h3 style="margin:0 0 6px;color:#1e3a8a;">Ajuste de salario</h3>
            <p class="muted" style="margin:0;font-size:.86rem;line-height:1.45;">
                Ves el <strong>viejo</strong> de la quincena, pones el <strong>nuevo</strong>, paga la diferencia y
                <strong>actualiza la ficha</strong> (mensual ×2 o quincenal).
            </p>
        </div>
        <div class="nomina-card" style="margin:0;border-color:#bbf7d0;background:#f0fdf4;">
            <h3 style="margin:0 0 6px;color:#166534;">Inasistencia de más</h3>
            <p class="muted" style="margin:0;font-size:.86rem;line-height:1.45;">
                Te dice cuántas <strong>cargaste</strong> en la quincena; indícas cuántas vas a <strong>devolver</strong> y calcula el monto.
            </p>
        </div>
        <div class="nomina-card" style="margin:0;border-color:#fcd34d;background:#fffbeb;">
            <h3 style="margin:0 0 6px;color:#92400e;">Bono / deducción faltante</h3>
            <p class="muted" style="margin:0;font-size:.86rem;line-height:1.45;">
                Bonificación que no se cargó, o deducción que faltaba registrar.
            </p>
        </div>
        <div class="nomina-card" style="margin:0;border-color:#e2e8f0;background:#f8fafc;">
            <h3 style="margin:0 0 6px;color:#334155;">¿Se le pagó?</h3>
            <p class="muted" style="margin:0;font-size:.86rem;line-height:1.45;">
                <strong>No se le pagó</strong> → el TXT paga el crédito.
                <strong>Ya se le pagó</strong> → solo se registra; no vuelve a salir en el banco.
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
                    <input type="text" name="motivo" value="{{ $valores['motivo'] }}" minlength="3" maxlength="255" required placeholder="Ej.: salario mal calculado / inasistencia del 12 / bono meta">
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
                Las <strong>deducciones</strong> se registran en la nómina y no generan línea en el TXT.
                Salario, inasistencia de más y bonos en «No se le pagó» sí salen en el archivo del banco.
            </p>
        </div>

        @if($hayPrevia)
            @php
                $totalPagar = (float) $vistaPrevia->sum('a_pagar');
                $tasa = (float) $valores['tasa_bcv'];
                $creditos = $vistaPrevia->filter(fn ($f) => ($f['tipo'] ?? '') !== 'DEDUCCION')->count();
                $deducciones = $vistaPrevia->where('tipo', 'DEDUCCION')->count();
            @endphp
            <div class="nomina-card" style="margin-top:16px;border-color:#93c5fd;">
                <h3>Vista previa</h3>
                <div class="nomina-kpis">
                    <div class="nomina-kpi"><span>Personas</span><strong>{{ $vistaPrevia->count() }}</strong></div>
                    <div class="nomina-kpi"><span>Créditos</span><strong>{{ $creditos }}</strong></div>
                    <div class="nomina-kpi"><span>Deducciones</span><strong>{{ $deducciones }}</strong></div>
                    <div class="nomina-kpi"><span>A pagar USD</span><strong>${{ number_format($totalPagar, 2) }}</strong></div>
                    <div class="nomina-kpi"><span>A pagar Bs</span><strong>Bs {{ number_format($totalPagar * $tasa, 2) }}</strong></div>
                </div>
                @include('nomina.periodos.ajustes._tabla', ['filas' => $vistaPrevia, 'tasa' => $tasa])
            </div>
        @endif

        <div class="nomina-card" style="margin-top:16px;">
            <h3>Personas</h3>
            <p class="muted">
                Marca a quienes entran. En <strong>salario</strong> ves el viejo y pones el nuevo; en <strong>inasistencia de más</strong> ves cuántas cargaste y cuántas vas a devolver.
                @if($periodoPagado)
                    Por defecto se asume <strong>Ya se le pagó</strong>. Cambia a “No se le pagó” para complementar por TXT.
                @else
                    Por defecto se asume <strong>No se le pagó</strong>. Si alguien ya cobró ese monto por fuera, márcalo como pagado.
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
                            <th>Tipo de ajuste</th>
                            <th>Monto / salario</th>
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
                                $salarioQuincena = round((float) $reg->salario_base, 2);
                                $salarioNuevo = $fila['salario_nuevo'] ?? null;
                                $ficha = round((float) ($reg->empleado->salario_base ?? 0), 2);
                                $tipoSalario = (string) ($reg->empleado->tipo_salario ?? '');
                                $ina = $inasistencias->get($id) ?? ['cantidad' => 0.0, 'monto' => 0.0, 'valor_dia' => 0.0];
                                $inaCantidad = (float) $ina['cantidad'];
                                $inaMonto = (float) $ina['monto'];
                                $inaValor = (float) $ina['valor_dia'];
                                $diasDevolver = $fila['inasistencias_devolver'] ?? null;
                                $modoEspecial = in_array($tipo, ['SALARIO', 'INASISTENCIA'], true);
                                $buscar = mb_strtolower(trim(implode(' ', array_filter([
                                    $reg->empleado->nombre(),
                                    $reg->empleado->cedula(),
                                    $reg->empleado->nombreSede(),
                                    $reg->empleado->nombreCargo(),
                                ]))));
                            @endphp
                            <tr data-empleado-buscar="{{ $buscar }}" data-ajuste-fila
                                data-salario-viejo="{{ number_format($salarioQuincena, 2, '.', '') }}"
                                data-tipo-salario="{{ $tipoSalario }}"
                                data-ina-cargadas="{{ number_format($inaCantidad, 2, '.', '') }}"
                                data-ina-valor="{{ number_format($inaValor, 2, '.', '') }}">
                                <td><input type="checkbox" name="empleados[]" value="{{ $id }}" data-ajuste-check @checked($marcado)></td>
                                <td>
                                    {{ $reg->empleado->nombre() }}
                                    <div class="muted" style="font-size:.72rem;">{{ $reg->empleado->cedula() ?: 'Sin cédula' }} · {{ $reg->empleado->nombreSede() }}</div>
                                </td>
                                <td style="text-align:right;">
                                    <strong>${{ number_format((float) $reg->total_pagar, 2) }}</strong>
                                    <div class="muted" style="font-size:.72rem;">Salario quincena ${{ number_format($salarioQuincena, 2) }}</div>
                                    @if($inaCantidad > 0)
                                        <div class="muted" style="font-size:.72rem;">Inasist. {{ rtrim(rtrim(number_format($inaCantidad, 2), '0'), '.') }} · ${{ number_format($inaMonto, 2) }}</div>
                                    @endif
                                </td>
                                <td>
                                    <select name="tipo[{{ $id }}]" data-ajuste-tipo style="padding:4px 6px;border:1px solid #cbd5e1;border-radius:6px;max-width:190px;">
                                        @foreach($opcionesTipo as $valor => $etiqueta)
                                            <option value="{{ $valor }}" @selected($tipo === $valor)>{{ $etiqueta }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td>
                                    <div data-monto-normal @style(['display:none' => $modoEspecial])>
                                        <input type="number" step="0.01" min="0" name="monto[{{ $id }}]" data-monto-input
                                               value="{{ ! $modoEspecial && $monto !== '' ? number_format((float) $monto, 2, '.', '') : '' }}"
                                               placeholder="0.00" style="width:100px;padding:4px 6px;border:1px solid #cbd5e1;border-radius:6px;">
                                    </div>
                                    <div data-monto-salario @style(['display:none' => $tipo !== 'SALARIO'])>
                                        <div class="muted" style="font-size:.72rem;margin-bottom:2px;">
                                            Viejo (quincena): <strong>${{ number_format($salarioQuincena, 2) }}</strong>
                                            @if($ficha > 0)
                                                · Ficha ${{ number_format($ficha, 2) }}{{ $tipoSalario ? ' '.$tipoSalario : '' }}
                                            @endif
                                        </div>
                                        <label class="muted" style="font-size:.72rem;display:block;">Nuevo salario quincena</label>
                                        <input type="number" step="0.01" min="0" name="salario_nuevo[{{ $id }}]" data-salario-nuevo
                                               value="{{ $salarioNuevo !== null ? number_format((float) $salarioNuevo, 2, '.', '') : '' }}"
                                               placeholder="{{ number_format($salarioQuincena, 2, '.', '') }}"
                                               style="width:110px;padding:4px 6px;border:1px solid #cbd5e1;border-radius:6px;">
                                        <div class="muted" style="font-size:.72rem;margin-top:2px;" data-salario-diff>
                                            Diferencia: $0.00
                                        </div>
                                        <div class="muted" style="font-size:.72rem;margin-top:2px;" data-salario-ficha>
                                            @if($tipoSalario === 'MENSUAL')
                                                Ficha quedará: ${{ number_format($ficha, 2) }} MENSUAL
                                            @elseif($tipoSalario !== '')
                                                Ficha quedará: ${{ number_format($ficha, 2) }} {{ $tipoSalario }}
                                            @endif
                                        </div>
                                    </div>
                                    <div data-monto-inasistencia @style(['display:none' => $tipo !== 'INASISTENCIA'])>
                                        @if($inaCantidad > 0)
                                            <div class="muted" style="font-size:.72rem;margin-bottom:2px;">
                                                Cargadas: <strong>{{ rtrim(rtrim(number_format($inaCantidad, 2), '0'), '.') }}</strong>
                                                · descontaron ${{ number_format($inaMonto, 2) }}
                                                · día ${{ number_format($inaValor, 2) }}
                                            </div>
                                            <label class="muted" style="font-size:.72rem;display:block;">Días a devolver (de más)</label>
                                            <input type="number" step="0.5" min="0" max="{{ number_format($inaCantidad, 2, '.', '') }}"
                                                   name="inasistencias_devolver[{{ $id }}]" data-ina-devolver
                                                   value="{{ $diasDevolver !== null ? number_format((float) $diasDevolver, 2, '.', '') : '' }}"
                                                   placeholder="0" style="width:90px;padding:4px 6px;border:1px solid #cbd5e1;border-radius:6px;">
                                            <div class="muted" style="font-size:.72rem;margin-top:2px;" data-ina-diff>
                                                A devolver: $0.00
                                            </div>
                                        @else
                                            <div class="muted" style="font-size:.78rem;color:#991b1b;">Sin inasistencias en esta quincena.</div>
                                        @endif
                                    </div>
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

    function fmt(n) {
        return (Math.round(n * 100) / 100).toFixed(2);
    }

    function fmtDias(n) {
        const t = fmt(n).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1');
        return t + ' día' + (Math.abs(n - 1) < 0.001 ? '' : 's');
    }

    function actualizarFila(fila) {
        const tipo = fila.querySelector('[data-ajuste-tipo]');
        const valor = tipo ? tipo.value : '';
        const normal = fila.querySelector('[data-monto-normal]');
        const salario = fila.querySelector('[data-monto-salario]');
        const ina = fila.querySelector('[data-monto-inasistencia]');
        const esSalario = valor === 'SALARIO';
        const esIna = valor === 'INASISTENCIA';
        if (normal) normal.style.display = (esSalario || esIna) ? 'none' : '';
        if (salario) salario.style.display = esSalario ? '' : 'none';
        if (ina) ina.style.display = esIna ? '' : 'none';

        if (esSalario) {
            const viejo = parseFloat(fila.getAttribute('data-salario-viejo') || '0') || 0;
            const tipoSal = (fila.getAttribute('data-tipo-salario') || '').toUpperCase();
            const inputNuevo = fila.querySelector('[data-salario-nuevo]');
            const diffEl = fila.querySelector('[data-salario-diff]');
            const fichaEl = fila.querySelector('[data-salario-ficha]');
            const nuevo = parseFloat(inputNuevo && inputNuevo.value !== '' ? inputNuevo.value : String(viejo)) || 0;
            const diff = Math.round((nuevo - viejo) * 100) / 100;
            if (diffEl) {
                if (diff > 0) {
                    diffEl.textContent = 'A pagar (diferencia): $' + fmt(diff);
                    diffEl.style.color = '#166534';
                } else if (diff < 0) {
                    diffEl.textContent = 'A descontar: $' + fmt(Math.abs(diff));
                    diffEl.style.color = '#991b1b';
                } else {
                    diffEl.textContent = 'Diferencia: $0.00';
                    diffEl.style.color = '';
                }
            }
            if (fichaEl && tipoSal && tipoSal !== 'SOLO_COMISION') {
                const fichaNueva = tipoSal === 'MENSUAL'
                    ? Math.round(nuevo * 2 * 100) / 100
                    : Math.round(nuevo * 100) / 100;
                fichaEl.textContent = 'Ficha quedará: $' + fmt(fichaNueva) + ' ' + tipoSal;
                fichaEl.style.color = '#1e3a8a';
            }
        }

        if (esIna) {
            const cargadas = parseFloat(fila.getAttribute('data-ina-cargadas') || '0') || 0;
            const valorDia = parseFloat(fila.getAttribute('data-ina-valor') || '0') || 0;
            const inputDev = fila.querySelector('[data-ina-devolver]');
            const diffEl = fila.querySelector('[data-ina-diff]');
            let dias = parseFloat(inputDev && inputDev.value !== '' ? inputDev.value : '0') || 0;
            if (dias > cargadas) dias = cargadas;
            if (dias < 0) dias = 0;
            const monto = Math.round(dias * valorDia * 100) / 100;
            const quedan = Math.round((cargadas - dias) * 100) / 100;
            if (diffEl) {
                if (dias > 0) {
                    diffEl.textContent = 'Devuelves ' + fmtDias(dias) + ' → $' + fmt(monto)
                        + (cargadas > 0 ? ' · quedan ' + fmtDias(quedan) : '');
                    diffEl.style.color = '#166534';
                } else {
                    diffEl.textContent = 'A devolver: $0.00';
                    diffEl.style.color = '';
                }
            }
        }
    }

    document.querySelectorAll('[data-ajuste-fila]').forEach(function (fila) {
        const tipo = fila.querySelector('[data-ajuste-tipo]');
        const nuevo = fila.querySelector('[data-salario-nuevo]');
        const inaDev = fila.querySelector('[data-ina-devolver]');
        if (tipo) tipo.addEventListener('change', function () { actualizarFila(fila); });
        if (nuevo) nuevo.addEventListener('input', function () { actualizarFila(fila); });
        if (inaDev) inaDev.addEventListener('input', function () { actualizarFila(fila); });
        actualizarFila(fila);
    });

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
