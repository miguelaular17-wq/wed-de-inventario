@extends('layouts.app')

@section('title', 'Flujo de caja · Cobranza')

@section('content')
@php
    $fmtUsd = fn ($v) => '$'.number_format((float) $v, 2);
    $fmtBs = fn ($v) => 'Bs. '.number_format((float) $v, 2);
    $filtrosOcultos = [
        'f_desde' => $filtros['desde'], 'f_hasta' => $filtros['hasta'], 'f_tipo' => $filtros['tipo'],
        'f_ambito' => $filtros['ambito'], 'f_cuenta' => $filtros['cuenta'], 'f_q' => $filtros['q'] ?? '',
    ];
    $netoUsd = $totales['ingresos_usd'] - $totales['egresos_usd'];
    $ingresos = $movimientos->where('tipo', 'ingreso');
    $egresos = $movimientos->where('tipo', 'egreso');
    $coloresAmbito = [
        'cobranza' => ['#eff6ff', '#1d4ed8'], 'contratos' => ['#f5f3ff', '#6d28d9'],
        'patrimonial' => ['#fff7ed', '#c2410c'], 'general' => ['#f1f5f9', '#475569'],
    ];
@endphp

<style>
    .dashboard-container { max-width: 1600px; margin: 0 auto; }
    .modern-table-container { background: #fff; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,.05); border: 1px solid #e2e8f0; overflow: hidden; }
    .modern-table { width: 100%; border-collapse: collapse; font-size: 13px; text-align: left; }
    .modern-table th { background: #f8fafc; color: #475569; font-weight: 600; padding: 8px 12px; border-bottom: 2px solid #e2e8f0; text-transform: uppercase; letter-spacing: .5px; font-size: 11px; }
    .modern-table td { padding: 6px 12px; border-bottom: 1px solid #f1f5f9; color: #334155; vertical-align: middle; }
    .modern-table tbody tr:hover { background: #f8fafc; }
    .header-main { background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%) !important; color: #fff !important; border-bottom: none !important; }
    .widget-card { background: #fff; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,.05); border: 1px solid #e2e8f0; margin-bottom: 24px; overflow: hidden; }
    .widget-header { background: #f8fafc; padding: 8px 12px; font-weight: 600; color: #475569; border-bottom: 1px solid #e2e8f0; font-size: 12px; text-transform: uppercase; letter-spacing: .5px; text-align: center; }
    .widget-row { display: flex; justify-content: space-between; align-items: center; padding: 6px 12px; border-bottom: 1px solid #f1f5f9; font-size: 13px; }
    .widget-row:last-child { border-bottom: none; }
    .widget-label { color: #64748b; font-weight: 500; }
    .widget-value { font-weight: 600; color: #334155; }
    .widget-block { text-align: center; padding: 14px; border-bottom: 1px solid #f1f5f9; }
    .widget-block-label { font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: #64748b; margin-bottom: 6px; font-weight: 600; }
    .widget-block-value { font-size: 20px; font-weight: 700; color: #0f172a; }
    .widget-block-sub { font-size: 12px; color: #64748b; margin-top: 2px; }
    .cf-resumen-strip { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 18px; }
    @media (max-width: 1100px) { .cf-resumen-strip { grid-template-columns: 1fr; } }
    .cf-resumen-strip .widget-card { margin-bottom: 0; }
    .cf-resumen-strip .widget-block { padding: 10px 12px; }
    .cf-resumen-strip .widget-block-value { font-size: 1.15rem; }
    .custom-left { width: 100%; min-width: 0; }
    .cf-btn { padding: 10px 18px; border: none; border-radius: 8px; cursor: pointer; font-weight: 500; display: inline-flex; align-items: center; gap: 8px; color: #fff; }
    .cf-btn-ingreso { background: #0f766e; box-shadow: 0 2px 4px rgba(15,118,110,.25); }
    .cf-btn-egreso { background: #1a4273; box-shadow: 0 2px 4px rgba(26,66,115,.25); }
    .cf-btn-asiento { background: #f59e0b; box-shadow: 0 2px 4px rgba(245,158,11,.25); }
    .cf-btn-gris { background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; }
    .cf-section-title { margin: 0 0 12px; display: flex; align-items: center; gap: 8px; font-size: 1.05rem; }
    .cf-badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .3px; }
    .cf-acc { border-radius: 4px; padding: 3px 7px; font-size: .8rem; cursor: pointer; }
    .cf-acc-editar { background: #fef9c3; color: #854d0e; border: 1px solid #fde68a; }
    .cf-acc-borrar { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }

    /* Modales */
    .cf-modal { display: none; position: fixed; inset: 0; background: rgba(15,23,42,.5); z-index: 1100; align-items: flex-start; justify-content: center; padding: 3vh 10px; overflow-y: auto; }
    .cf-modal.abierto { display: flex; }
    .cf-modal-box { background: #fff; width: 100%; max-width: 820px; border-radius: 12px; box-shadow: 0 10px 25px -5px rgba(0,0,0,.15); padding: 18px 22px; position: relative; }
    .cf-modal-box h3 { margin: 0 0 14px; font-size: 1.1rem; color: var(--blue); }
    .cf-modal .ts-wrapper { width: 100%; }
    .ts-dropdown { z-index: 1200 !important; }
    .cf-cerrar { position: absolute; right: 15px; top: 12px; background: none; border: none; font-size: 22px; cursor: pointer; color: #64748b; }
    .cf-row { display: flex; gap: 14px; margin-bottom: 10px; flex-wrap: wrap; }
    .cf-row > div { flex: 1; min-width: 150px; }
    .cf-row label, .cf-label { display: block; margin-bottom: 3px; font-weight: 500; font-size: .88rem; color: #334155; }
    .cf-row input, .cf-row select, .cf-row textarea, .cf-input { width: 100%; padding: 7px 8px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; font-size: .9rem; }
    .cf-paso { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; color: #64748b; margin: 14px 0 8px; padding-top: 10px; border-top: 1px solid #f1f5f9; }
    .cf-paso:first-of-type { border-top: none; padding-top: 0; margin-top: 0; }
    .cf-pills { display: flex; gap: 8px; flex-wrap: wrap; }
    .cf-pill { padding: 7px 14px; border-radius: 999px; border: 1.5px solid #cbd5e1; background: #fff; cursor: pointer; font-weight: 600; font-size: .85rem; color: #475569; }
    .cf-pill.activo { border-color: #1a4273; background: #1a4273; color: #fff; }
    .cf-lista { max-height: 230px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 8px; margin-top: 6px; }
    .cf-opcion { display: flex; justify-content: space-between; gap: 10px; padding: 8px 10px; border-bottom: 1px solid #f1f5f9; cursor: pointer; font-size: .85rem; }
    .cf-opcion:last-child { border-bottom: none; }
    .cf-opcion:hover { background: #f8fafc; }
    .cf-opcion.activo { background: #eff6ff; box-shadow: inset 3px 0 0 #1d4ed8; }
    .cf-opcion small { color: #64748b; display: block; }
    /* Sin barra horizontal; sí vertical si hay muchas filas */
    .cf-tabla-completa.table-wrap,
    .cf-tabla-completa {
        max-height: 65vh !important;
        overflow-x: hidden !important;
        overflow-y: auto !important;
        border: none;
    }
    .cf-tabla-completa .data-table { width: 100%; table-layout: fixed; font-size: 12px; }
    .cf-tabla-completa .data-table thead th { position: sticky; top: 0; z-index: 2; box-shadow: 0 1px 0 #e2e8f0; }
    .cf-tabla-completa .data-table th,
    .cf-tabla-completa .data-table td { padding: 6px 8px; word-wrap: break-word; overflow-wrap: anywhere; vertical-align: top; }
    .cf-tabla-completa .col-fecha { width: 78px; white-space: nowrap; }
    .cf-tabla-completa .col-cuenta { width: 16%; }
    .cf-tabla-completa .col-pago { width: 26%; }
    .cf-tabla-completa .col-concepto { width: 24%; }
    .cf-tabla-completa .col-monto { width: 12%; text-align: right; white-space: nowrap; }
    .cf-tabla-completa .col-acc { width: 96px; text-align: center; white-space: nowrap; }
    .cf-debe { font-weight: 700; color: #b91c1c; white-space: nowrap; }
    .cf-resumen { margin-top: 10px; padding: 10px 12px; border-radius: 8px; background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; font-size: .88rem; display: none; }
    .cf-vacio { padding: 12px; color: #64748b; font-size: .85rem; text-align: center; }
    .cf-box-cruce { margin-top: 12px; padding: 12px; border: 1px dashed #cbd5e1; border-radius: 10px; background: #fafafa; }
</style>

<div class="dashboard-container py-4">
    {{-- ENCABEZADO --}}
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
        <div>
            <h2 style="margin:0;font-size:1.5rem;color:var(--blue);font-weight:600;">Flujo de Caja · Cobranza</h2>
            <div class="muted" style="font-size:.85rem;margin-top:2px;">Cobranza, Contratos y Patrimonial. Lo que pasa por un banco real va a la conciliación bancaria.</div>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <form method="GET" style="display:flex;gap:8px;align-items:center;margin:0;">
                @foreach(['tipo', 'ambito', 'cuenta'] as $k)
                    @if($filtros[$k] !== '')<input type="hidden" name="{{ $k }}" value="{{ $filtros[$k] }}">@endif
                @endforeach
                <label style="font-weight:600;color:#4b5563;font-size:.9rem;">Desde:</label>
                <input type="date" name="desde" value="{{ $filtros['desde'] }}" style="padding:6px 10px;border:1px solid #ccc;border-radius:6px;" onchange="this.form.submit()">
                <label style="font-weight:600;color:#4b5563;font-size:.9rem;">Hasta:</label>
                <input type="date" name="hasta" value="{{ $filtros['hasta'] }}" style="padding:6px 10px;border:1px solid #ccc;border-radius:6px;" onchange="this.form.submit()">
                <a href="{{ route('cobranza.flujo.index') }}" class="cf-btn cf-btn-gris" style="text-decoration:none;padding:6px 12px;font-size:.85rem;" title="Ver solo el día de hoy">Hoy</a>
            </form>
            <button type="button" class="cf-btn cf-btn-ingreso" onclick="cfAbrir('ingreso')">
                <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 19V5m-7 7l7-7 7 7"/></svg>
                Nuevo Ingreso
            </button>
            <button type="button" class="cf-btn cf-btn-egreso" onclick="cfAbrir('egreso')">
                <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 5v14m7-7l-7 7-7-7"/></svg>
                Nuevo Egreso
            </button>
        </div>
    </div>

    @if(session('status'))
        <div style="margin-bottom:14px;padding:10px 14px;border-radius:8px;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
            <span>{{ session('status') }}</span>
            @if(session('recibo_id'))
                <a href="{{ route('cobranza.flujo.recibo', session('recibo_id')) }}" target="_blank" rel="noopener" id="cf-recibo-nuevo"
                   style="padding:6px 14px;border-radius:7px;background:#065f46;color:#fff;font-weight:700;text-decoration:none;white-space:nowrap;">🧾 Recibo de pago</a>
                <script>window.addEventListener('load', () => { try { window.open(document.getElementById('cf-recibo-nuevo').href, '_blank'); } catch (e) {} });</script>
            @endif
        </div>
    @endif
    @if($errors->any())
        <div style="margin-bottom:14px;padding:10px 14px;border-radius:8px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    {{-- FILTROS --}}
    <form method="GET" id="cf-filtros-form" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:18px;">
        <input type="hidden" name="desde" value="{{ $filtros['desde'] }}">
        <input type="hidden" name="hasta" value="{{ $filtros['hasta'] }}">
        <div style="flex:1;min-width:260px;">
            <label class="cf-label">Buscar</label>
            <input type="search" name="q" id="cf-filtro-q" value="{{ $filtros['q'] ?? '' }}" class="cf-input"
                   placeholder="Concepto, banco, referencia, tipo de pago, monto…"
                   autocomplete="off" style="min-width:260px;">
        </div>
        <div>
            <label class="cf-label">Apartado</label>
            <select name="ambito" class="cf-input" onchange="this.form.submit()">
                <option value="">Todos</option>
                @foreach($ambitos as $clave => $nombre)
                    <option value="{{ $clave }}" @selected($filtros['ambito'] === $clave)>{{ $nombre }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="cf-label">Cuenta</label>
            <select name="cuenta" class="cf-input" onchange="this.form.submit()" style="min-width:240px;">
                <option value="">Todas</option>
                @foreach($cuentas as $grupo => $lista)
                    <optgroup label="{{ $grupo }}">
                        @foreach($lista as $c)
                            @php $valorFiltro = $c['banco'].'|'.$c['titular']; @endphp
                            <option value="{{ $valorFiltro }}" @selected($filtros['cuenta'] === $valorFiltro)>{{ $c['banco'] }} - {{ $c['titular'] }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </div>
        <label style="font-weight:500;font-size:.88rem;display:flex;gap:6px;align-items:center;padding-bottom:8px;">
            <input type="checkbox" name="solo_cruces" value="1" @checked($filtros['solo_cruces']) onchange="this.form.submit()"> Solo cruces
        </label>
        <button type="submit" class="cf-btn cf-btn-gris" style="padding:8px 14px;">Filtrar</button>
        <span id="cf-filtro-contador" class="muted" style="font-size:.8rem;padding-bottom:8px;"></span>
        @php $filtrosReporte = array_filter($filtros, fn ($v) => $v !== '' && $v !== false); @endphp
        <a href="{{ route('cobranza.flujo.pdf', $filtrosReporte) }}" target="_blank" rel="noopener" class="cf-btn cf-btn-egreso"
           style="text-decoration:none;margin-left:auto;">📄 Reporte PDF</a>
        <a href="{{ route('cobranza.flujo.excel', $filtrosReporte) }}" class="cf-btn cf-btn-gris" style="text-decoration:none;">📊 Excel</a>
    </form>

    {{-- Resumen arriba a lo ancho para que ingresos/egresos usen toda la pantalla --}}
    <div class="cf-resumen-strip">
        <div class="widget-card">
            <div class="widget-header">Resumen del período</div>
            <div class="widget-block">
                <div class="widget-block-label">Ingresos</div>
                <div class="widget-block-value" style="color:#0f766e;">{{ $fmtUsd($totales['ingresos_usd']) }}</div>
                <div class="widget-block-sub">{{ $fmtBs($totales['ingresos_bs']) }}</div>
            </div>
            <div class="widget-block">
                <div class="widget-block-label">Egresos</div>
                <div class="widget-block-value" style="color:#b91c1c;">{{ $fmtUsd($totales['egresos_usd']) }}</div>
                <div class="widget-block-sub">{{ $fmtBs($totales['egresos_bs']) }}</div>
            </div>
            <div class="widget-block" style="border-bottom:none;">
                <div class="widget-block-label">Neto</div>
                <div class="widget-block-value" style="color:{{ $netoUsd < 0 ? '#b91c1c' : '#0f172a' }};">{{ $fmtUsd($netoUsd) }}</div>
            </div>
        </div>
        <div class="widget-card">
            <div class="widget-header">Por apartado (neto $)</div>
            @foreach($ambitos as $clave => $nombre)
                @php $pa = $totales['por_ambito'][$clave]; @endphp
                <div class="widget-row">
                    <span class="widget-label">{{ $nombre }}</span>
                    <span class="widget-value" title="+{{ $fmtUsd($pa['ingresos_usd']) }} / −{{ $fmtUsd($pa['egresos_usd']) }}">{{ $fmtUsd($pa['ingresos_usd'] - $pa['egresos_usd']) }}</span>
                </div>
            @endforeach
        </div>
        <div class="widget-card">
            <div class="widget-header">Otros datos</div>
            <div class="widget-row"><span class="widget-label">Cruces del período</span><span class="widget-value">{{ $totales['cruces'] }}</span></div>
            <div class="widget-row"><span class="widget-label">Movimientos</span><span class="widget-value">{{ $movimientos->count() }}</span></div>
            <div class="widget-row"><span class="widget-label">Tasa BCV hoy</span><span class="widget-value" style="color:#b45309;">Bs. {{ number_format((float) $tasaHoy, 2) }}</span></div>
        </div>
    </div>

    <div class="custom-left">
            @foreach([['ingreso', 'INGRESOS', $ingresos, '#0f766e', '#99f6e4', '#f0fdfa'], ['egreso', 'EGRESOS', $egresos, '#b91c1c', '#fecaca', '#fef2f2']] as [$tipoTabla, $tituloTabla, $lista, $color, $borde, $fondo])
                <h3 class="cf-section-title" style="color:{{ $color }};">
                    @if($tipoTabla === 'ingreso')
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 19V5m-7 7l7-7 7 7"/></svg>
                    @else
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 5v14m7-7l-7 7-7-7"/></svg>
                    @endif
                    {{ $tituloTabla }}
                </h3>
                <div class="panel cf-panel-movs" data-cf-tipo="{{ $tipoTabla }}" style="padding:0;overflow:visible;margin-bottom:28px;border:1.5px solid {{ $borde }};">
                    <div class="table-wrap cf-tabla-completa">
                        <table class="data-table">
                            <thead>
                                <tr style="background:{{ $fondo }};">
                                    <th class="col-fecha">Fecha</th>
                                    <th class="col-cuenta">Cuenta</th>
                                    <th class="col-pago">Qué se paga</th>
                                    <th class="col-concepto">Concepto</th>
                                    <th class="col-monto">Monto</th>
                                    <th class="col-acc">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($lista as $m)
                                    @php
                                        $pago = $pagos[$m->id] ?? null;
                                        [$bgA, $fgA] = $coloresAmbito[$m->ambito] ?? $coloresAmbito['general'];
                                        $otra = $m->esCruce() ? $movimientos->first(fn ($x) => $x->cruce_id === $m->cruce_id && $x->id !== $m->id) : null;
                                        $edicion = [
                                            'fecha' => $m->fecha->toDateString(), 'ambito' => $m->ambito,
                                            'cuenta' => $m->banco.'|'.$m->titular.'|'.$m->categoria_cuenta,
                                            'monto_usd' => (float) $m->monto_usd, 'tasa_cambio' => (float) $m->tasa_cambio, 'monto_bs' => (float) $m->monto_bs,
                                            'referencia' => $m->referencia, 'concepto' => $m->concepto, 'contraparte' => $m->contraparte,
                                            'observaciones' => $m->observaciones, 'conciliado' => $m->estaConciliado(), 'tipo_gasto' => $m->tipo_gasto, 'comprobantes' => $m->comprobantes ?? [],
                                            'modulo' => \App\Services\Cobranza\CobranzaFlujoService::VINCULOS_MODULO[$m->vinculo_tipo] ?? null,
                                            'pago' => $pago ? $pago['titulo'].' · '.$pago['detalle'] : null,
                                            'tipo' => $m->tipo, 'url' => route('cobranza.flujo.update', $m),
                                        ];
                                        $estadoBanco = \App\Models\CobranzaMovimiento::esBancoCruce($m->banco)
                                            ? 'Cruce'
                                            : (! $m->flujo_caja_id ? 'Sin banco' : ($m->estaConciliado() ? '✓ banco' : 'En tránsito'));
                                        $textoBusca = mb_strtolower(trim(implode(' ', array_filter([
                                            $m->banco, $m->titular, $m->concepto, $m->referencia, $m->contraparte,
                                            $m->tipo_gasto, $m->observaciones, $m->nombreAmbito(),
                                            $pago['titulo'] ?? null, $pago['detalle'] ?? null,
                                            (string) $m->monto_usd, (string) $m->monto_bs,
                                            number_format((float) $m->monto_usd, 2, '.', ''),
                                            number_format((float) $m->monto_usd, 2, ',', ''),
                                            number_format((float) $m->monto_bs, 2, '.', ''),
                                        ]))), 'UTF-8');
                                    @endphp
                                    <tr class="cf-fila-mov" data-cf-busca="{{ e($textoBusca) }}" data-monto-usd="{{ (float) $m->monto_usd }}" data-monto-bs="{{ (float) $m->monto_bs }}">
                                        <td class="col-fecha">{{ $m->fecha->format('d/m/Y') }}</td>
                                        <td class="col-cuenta">
                                            <strong style="color:{{ $color }};">{{ $m->banco }}</strong><br>
                                            <span class="muted" style="font-size:.78rem;">{{ $m->titular }}</span>
                                            <div class="muted" style="font-size:.72rem;margin-top:2px;">{{ $estadoBanco }}</div>
                                        </td>
                                        <td class="col-pago">
                                            <span class="cf-badge" style="background:{{ ($pago['apartado'] ?? '') === 'Cobranza y Contratos' ? '#ecfeff' : $bgA }};color:{{ ($pago['apartado'] ?? '') === 'Cobranza y Contratos' ? '#0e7490' : $fgA }};">{{ ($pago['apartado'] ?? '') === 'Cobranza y Contratos' ? 'Cobranza y Contratos' : $m->nombreAmbito() }}</span>
                                            @if($m->esCruce())<span class="cf-badge" style="background:#eef2ff;color:#4338ca;">Cruce</span>@endif
                                            @if($pago)
                                                <div style="font-weight:600;margin-top:3px;">{{ $pago['titulo'] }}</div>
                                                <div class="muted" style="font-size:.78rem;">{{ $pago['detalle'] }}</div>
                                            @elseif($otra)
                                                <div class="muted" style="font-size:.78rem;margin-top:3px;">{{ $m->esIngreso() ? 'Se fue en' : 'Vino de' }}: {{ $otra->concepto }}</div>
                                            @else
                                                <div class="muted" style="font-size:.78rem;margin-top:3px;">Sin asignar</div>
                                            @endif
                                        </td>
                                        <td class="col-concepto">
                                            {{ $m->concepto }}
                                            @if($m->referencia)<div class="muted" style="font-size:.78rem;">Ref: {{ $m->referencia }}</div>@endif
                                            @if($m->contraparte)<div class="muted" style="font-size:.78rem;">{{ $m->esIngreso() ? 'Paga' : 'Para' }}: {{ $m->contraparte }}</div>@endif
                                            @if(! $m->esIngreso() && $m->tipo_gasto)<div style="font-size:.72rem;color:#b45309;">{{ $m->tipo_gasto }}</div>@endif
                                            @foreach($m->comprobantes ?? [] as $i => $url)
                                                <a href="{{ $url }}" target="_blank" rel="noopener" style="font-size:.72rem;margin-right:6px;" title="Comprobante {{ $i + 1 }}">📎 Comprobante{{ count($m->comprobantes) > 1 ? ' '.($i + 1) : '' }}</a>
                                            @endforeach
                                            @if($otra && $pago)<div class="muted" style="font-size:.78rem;">Se fue en: {{ $otra->concepto }}</div>@endif
                                            @if(! empty($asientoDeMovimiento[$m->id]))
                                                <div style="font-size:.72rem;color:#b45309;">📒 Asiento contra {{ $asientoDeMovimiento[$m->id] }}</div>
                                            @endif
                                        </td>
                                        <td class="col-monto" style="color:{{ $color }};">
                                            <strong>{{ $fmtUsd($m->monto_usd) }}</strong>
                                            @if((float) $m->monto_bs > 0)<div style="font-size:.78rem;">{{ $fmtBs($m->monto_bs) }}</div>@endif
                                            @if((float) $m->tasa_cambio > 0)<div class="muted" style="font-size:.7rem;">tasa {{ number_format((float) $m->tasa_cambio, 2) }}</div>@endif
                                        </td>
                                        <td class="col-acc">
                                            @if($m->esIngreso())
                                                <a href="{{ route('cobranza.flujo.recibo', $m) }}" target="_blank" rel="noopener" class="cf-acc" title="Recibo de pago" style="text-decoration:none;">🧾</a>
                                            @endif
                                            <button type="button" class="cf-acc cf-acc-editar" title="Editar" onclick='cfEditar(@json($edicion))'>✏️</button>
                                            <form method="POST" action="{{ route('cobranza.flujo.destroy', $m) }}" style="display:inline;"
                                                  onsubmit="return confirm('{{ $m->grupo_id ? '¿Eliminar el pago completo (banco, contrato y propiedades)?' : ($m->esCruce() ? '¿Eliminar el cruce completo (ingreso y egreso)?' : '¿Eliminar este movimiento?') }}');">
                                                @csrf
                                                @method('DELETE')
                                                @foreach($filtrosOcultos as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                                                <button type="submit" class="cf-acc cf-acc-borrar" title="Eliminar">🗑️</button>
                                            </form>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" style="text-align:center;padding:26px;color:var(--muted);">No hay {{ strtolower($tituloTabla) }} en este período.</td></tr>
                                @endforelse
                            </tbody>
                            <tfoot>
                                <tr class="cf-total-mov" style="background:{{ $fondo }};border-top:2px solid {{ $borde }};font-weight:bold;">
                                    <td colspan="4" style="text-align:right;color:{{ $color }};">TOTAL {{ $tituloTabla }}</td>
                                    <td class="col-monto cf-total-valores" style="color:{{ $color }};"
                                        data-label-usd="TOTAL {{ $tituloTabla }}">
                                        <span class="cf-tot-usd">{{ $fmtUsd($lista->sum('monto_usd')) }}</span>
                                        <div class="cf-tot-bs" style="font-size:.78rem;font-weight:600;">{{ $fmtBs($lista->sum('monto_bs')) }}</div>
                                    </td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            @endforeach

            {{-- SALDOS POR CUENTA --}}
            @if($saldosCuentas)
                <div class="modern-table-container" style="margin-bottom:28px;">
                    <table class="modern-table">
                        <thead>
                            <tr><th colspan="7" class="header-main" style="font-size:13px;">SALDOS POR CUENTA DEL PERÍODO (FLUJO + ASIENTOS)</th></tr>
                            <tr>
                                <th>Cuenta</th>
                                <th style="text-align:right;">Entradas $</th>
                                <th style="text-align:right;">Salidas $</th>
                                <th style="text-align:right;">Saldo $</th>
                                <th style="text-align:right;">Entradas Bs</th>
                                <th style="text-align:right;">Salidas Bs</th>
                                <th style="text-align:right;">Saldo Bs</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($saldosCuentas as $s)
                                <tr>
                                    <td style="font-weight:500;color:#0f172a;">{{ $s['cuenta'] }}</td>
                                    <td style="text-align:right;">{{ $fmtUsd($s['entradas_usd']) }}</td>
                                    <td style="text-align:right;">{{ $fmtUsd($s['salidas_usd']) }}</td>
                                    <td style="text-align:right;font-weight:700;color:{{ $s['saldo_usd'] < 0 ? '#b91c1c' : '#0f172a' }};">{{ $fmtUsd($s['saldo_usd']) }}</td>
                                    <td style="text-align:right;">{{ $fmtBs($s['entradas_bs']) }}</td>
                                    <td style="text-align:right;">{{ $fmtBs($s['salidas_bs']) }}</td>
                                    <td style="text-align:right;font-weight:700;color:{{ $s['saldo_bs'] < 0 ? '#b91c1c' : '#0f172a' }};">{{ $fmtBs($s['saldo_bs']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            {{-- ASIENTOS CONTABLES --}}
            <h3 class="cf-section-title" style="color:#b45309;">
                <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h10"/></svg>
                ASIENTOS CONTABLES
            </h3>
            <div class="panel" style="padding:0;overflow:hidden;margin-bottom:28px;border:1.5px solid #fde68a;">
                <div class="table-wrap">
                    <table class="data-table" style="width:100%;" id="cf-tabla-asientos">
                        <thead>
                            <tr style="background:#fffbeb;">
                                <th style="width:90px;">Fecha</th><th>Asiento</th><th>Cuenta</th>
                                <th style="text-align:right;">Debe</th><th style="text-align:right;">Haber</th><th style="width:60px;"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($asientos as $a)
                                @php
                                    $textoAsiento = mb_strtolower(trim(implode(' ', array_filter(array_merge(
                                        [$a->descripcion, $ambitos[$a->ambito] ?? $a->ambito, optional($a->usuario)->name, optional($a->movimiento)->concepto],
                                        $a->lineas->flatMap(fn ($l) => [
                                            $l->cuenta, $l->detalle,
                                            (string) $l->debe_usd, (string) $l->haber_usd,
                                            (string) $l->debe_bs, (string) $l->haber_bs,
                                        ])->all()
                                    )))), 'UTF-8');
                                @endphp
                                @foreach($a->lineas as $i => $l)
                                    <tr class="cf-fila-asiento" data-asiento-id="{{ $a->id }}" data-cf-busca="{{ e($textoAsiento) }}">
                                        @if($i === 0)
                                            <td rowspan="{{ $a->lineas->count() }}">{{ $a->fecha->format('d/m/Y') }}</td>
                                            <td rowspan="{{ $a->lineas->count() }}">
                                                <strong>{{ $a->descripcion }}</strong>
                                                <div class="muted" style="font-size:.78rem;">{{ $ambitos[$a->ambito] ?? $a->ambito }}{{ $a->usuario ? ' · '.$a->usuario->name : '' }}</div>
                                                @if($a->movimiento_id && $a->movimiento)
                                                    <div style="font-size:.75rem;color:#0f766e;">Del {{ $a->movimiento->esIngreso() ? 'ingreso' : 'egreso' }}: {{ $a->movimiento->concepto }}</div>
                                                @endif
                                            </td>
                                        @endif
                                        <td style="{{ (float) $l->haber_usd > 0 || (float) $l->haber_bs > 0 ? 'padding-left:28px;' : '' }}">
                                            {{ $l->cuenta }}
                                            @if($l->detalle)<div class="muted" style="font-size:.78rem;">{{ $l->detalle }}</div>@endif
                                        </td>
                                        <td style="text-align:right;">
                                            @if((float) $l->debe_usd > 0){{ $fmtUsd($l->debe_usd) }}@endif
                                            @if((float) $l->debe_bs > 0)<div>{{ $fmtBs($l->debe_bs) }}</div>@endif
                                        </td>
                                        <td style="text-align:right;">
                                            @if((float) $l->haber_usd > 0){{ $fmtUsd($l->haber_usd) }}@endif
                                            @if((float) $l->haber_bs > 0)<div>{{ $fmtBs($l->haber_bs) }}</div>@endif
                                        </td>
                                        @if($i === 0)
                                            <td rowspan="{{ $a->lineas->count() }}" style="text-align:center;">
                                                <form method="POST" action="{{ route('cobranza.flujo.asientos.destroy', $a) }}" onsubmit="return confirm('¿Eliminar este asiento?');">
                                                    @csrf
                                                    @method('DELETE')
                                                    @foreach($filtrosOcultos as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                                                    <button type="submit" class="cf-acc cf-acc-borrar" title="Eliminar">🗑️</button>
                                                </form>
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            @empty
                                <tr><td colspan="6" style="text-align:center;padding:22px;color:var(--muted);">No hay asientos en este período.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
    </div>
</div>

{{-- MODAL NUEVO MOVIMIENTO --}}
<div id="cf-modal-nuevo" class="cf-modal">
    <div class="cf-modal-box">
        <button type="button" class="cf-cerrar" onclick="cfCerrar('cf-modal-nuevo')">&times;</button>
        <h3 id="cf-titulo">Nuevo Ingreso</h3>
        <form method="POST" action="{{ route('cobranza.flujo.store') }}" id="cf-form" enctype="multipart/form-data">
            @csrf
            @foreach($filtrosOcultos as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            <input type="hidden" name="tipo" id="cf-tipo" value="{{ old('tipo', 'ingreso') }}">
            <input type="hidden" name="ambito" id="cf-ambito" value="{{ old('ambito', 'cobranza') }}">
            <input type="hidden" name="vinculo" id="cf-vinculo" value="{{ old('vinculo') }}">
            <input type="hidden" name="factura_sede" id="cf-factura-sede" value="{{ old('factura_sede', $factura['sede'] ?? '') }}">
            <input type="hidden" name="factura_doc" id="cf-factura-doc" value="{{ old('factura_doc', $factura['doc'] ?? '') }}">

            <div class="cf-paso">1 · ¿A qué apartado pertenece?</div>
            <div class="cf-pills" id="cf-pills">
                @foreach($ambitos as $clave => $nombre)
                    <button type="button" class="cf-pill" data-ambito="{{ $clave }}">{{ $nombre }}</button>
                @endforeach
            </div>

            <div class="cf-paso" id="cf-paso-que">2 · ¿Qué se está pagando?</div>
            {{-- Cobranza: factura del cliente --}}
            <div class="cf-que" data-ambito="cobranza">
                <div data-solo="ingreso">
                    <div class="cf-pills" style="margin-bottom:10px;">
                        <button type="button" class="cf-pill activo" id="cf-cob-una" style="font-size:.8rem;padding:5px 12px;">Una factura</button>
                        <button type="button" class="cf-pill" id="cf-cob-varias" style="font-size:.8rem;padding:5px 12px;">Repartir el pago entre varias facturas</button>
                        <button type="button" class="cf-pill" id="cf-cob-mixto" style="font-size:.8rem;padding:5px 12px;">Cobranza y Contratos</button>
                    </div>
                    <div class="cf-cob-simple">
                    <input type="text" id="cf-buscar-factura" class="cf-input" placeholder="Buscar cliente, código o número de factura…" autocomplete="off">
                    <div class="cf-lista" id="cf-facturas"><div class="cf-vacio">Escribe para buscar las facturas con deuda.</div></div>
                    <div id="cf-cob-reparto" style="display:none;margin-top:10px;">
                        <table class="modern-table" style="border:1px solid #e2e8f0;border-radius:8px;">
                            <thead><tr><th>Factura</th><th>Cliente</th><th style="text-align:right;">Debe</th><th style="text-align:right;">Abonar USD</th><th></th></tr></thead>
                            <tbody id="cf-cob-filas"></tbody>
                        </table>
                        <div id="cf-cob-estado" style="margin-top:8px;font-weight:700;font-size:.88rem;"></div>
                        <div class="muted" style="font-size:.8rem;margin-top:4px;">Si pones menos de lo que debe, la factura queda con el resto pendiente.</div>
                    </div>
                    </div>
                </div>
                <div data-solo="egreso" class="cf-vacio" style="text-align:left;">Egreso de Cobranza: escribe abajo en qué se usó el dinero.</div>
            </div>
            {{-- Contratos: contrato y cuota --}}
            <div class="cf-que" data-ambito="contratos">
                <div data-solo="ingreso">
                    <div class="cf-pills" style="margin-bottom:10px;">
                        <button type="button" class="cf-pill activo" id="cf-ct-uno" style="font-size:.8rem;padding:5px 12px;">Un contrato</button>
                        <button type="button" class="cf-pill" id="cf-ct-varios" style="font-size:.8rem;padding:5px 12px;">Repartir el pago entre varios contratos</button>
                        <button type="button" class="cf-pill" id="cf-ct-mixto" style="font-size:.8rem;padding:5px 12px;">Cobranza y Contratos</button>
                    </div>
                    <div class="cf-ct-simple">
                    <input type="text" id="cf-buscar-contrato" class="cf-input" placeholder="Nombre, apellido o número (ej. salas o CT-000054)…" autocomplete="off">
                    <div class="cf-lista" id="cf-contratos"></div>
                    <div id="cf-cuotas-wrap" style="display:none;">
                        <div class="cf-label" style="margin-top:10px;">Cuotas que paga</div>
                        <div class="muted" id="cf-cuotas-ayuda" style="font-size:.8rem;margin-bottom:6px;">Marca una o varias cuotas. Si el pago es mayor, el resto se abona al capital. También puedes abonar al capital.</div>
                        <div class="cf-lista" id="cf-cuotas"></div>
                        <div id="cf-capital-extra" style="display:none;margin-top:10px;">
                            <label>Abono a capital</label>
                            <input type="number" id="cf-capital-monto" class="cf-input" step="0.01" min="0" placeholder="0.00" style="max-width:180px;">
                            <div class="muted" id="cf-capital-ayuda" style="font-size:.8rem;margin-top:4px;"></div>
                        </div>
                    </div>
                    <div id="cf-ct-reparto" style="display:none;margin-top:10px;">
                        <table class="modern-table" style="border:1px solid #e2e8f0;border-radius:8px;">
                            <thead><tr><th>Contrato</th><th>Cliente</th><th style="text-align:right;">Pendiente</th><th style="text-align:right;">Aplicar USD</th><th></th></tr></thead>
                            <tbody id="cf-ct-filas"></tbody>
                        </table>
                        <div id="cf-ct-estado" style="margin-top:8px;font-weight:700;font-size:.88rem;"></div>
                        <div class="muted" style="font-size:.8rem;margin-top:4px;">En cada contrato marca las cuotas que paga. Si aplicas más de lo que suman esas cuotas, el resto se abona al capital de ese contrato. Si pones menos, la última cuota queda parcial. «Completo» liquida el contrato entero.</div>
                    </div>
                    </div>
                </div>
                <div data-solo="egreso" class="cf-vacio" style="text-align:left;">Egreso de Contratos (por ejemplo, un préstamo entregado): escribe abajo el concepto.</div>
            </div>
            <div id="cf-mixto" data-solo="ingreso" style="display:none;margin-top:8px;">
                <div class="muted" style="font-size:.82rem;margin-bottom:8px;">El mismo pago puede bajar facturas de Cobranza y contratos a la vez. Pon cuánto va a cada uno. Si aplicas menos de lo que debe, en el contrato se abona parcial a la cuota más vieja y en Cobranza la factura queda con el resto.</div>
                <input type="text" id="cf-mix-buscar-factura" class="cf-input" placeholder="Buscar factura de Cobranza…" autocomplete="off">
                <div class="cf-lista" id="cf-mix-facturas"><div class="cf-vacio">Escribe para buscar facturas con deuda.</div></div>
                <input type="text" id="cf-mix-buscar-contrato" class="cf-input" placeholder="Buscar contrato…" autocomplete="off" style="margin-top:8px;">
                <div class="cf-lista" id="cf-mix-contratos"></div>
                <table class="modern-table" style="border:1px solid #e2e8f0;border-radius:8px;margin-top:10px;">
                    <thead><tr><th>Tipo</th><th>Qué se abona</th><th>Cliente</th><th style="text-align:right;">Debe</th><th style="text-align:right;">Aplicar USD</th><th></th></tr></thead>
                    <tbody id="cf-mix-filas"></tbody>
                </table>
                <div id="cf-mix-estado" style="margin-top:8px;font-weight:700;font-size:.88rem;"></div>
                <div class="muted" style="font-size:.8rem;margin-top:4px;">Puedes bajar el monto aplicado. «Completo» liquida el contrato entero. Lo aplicado tiene que sumar el monto del pago.</div>
            </div>
            <div id="cf-aplicaciones"></div>
            {{-- Patrimonial: propiedad y qué se paga --}}
            <div class="cf-que" data-ambito="patrimonial">
                <div class="cf-pills" style="margin-bottom:10px;">
                    <button type="button" class="cf-pill activo" id="cf-modo-una" style="font-size:.8rem;padding:5px 12px;">Una propiedad</button>
                    <button type="button" class="cf-pill" id="cf-modo-reparto" style="font-size:.8rem;padding:5px 12px;">Repartir entre varias propiedades</button>
                </div>
                <div id="cf-reparto" style="display:none;">
                    <table class="modern-table" style="border:1px solid #e2e8f0;border-radius:8px;">
                        <thead><tr><th>Propiedad</th><th id="cf-reparto-tipo-th">Tipo de gasto</th><th style="text-align:right;">Monto USD</th><th></th></tr></thead>
                        <tbody id="cf-reparto-filas"></tbody>
                    </table>
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-top:8px;flex-wrap:wrap;gap:8px;">
                        <div style="display:flex;gap:8px;">
                            <button type="button" class="cf-btn cf-btn-gris" style="padding:5px 12px;" onclick="cfRepartoFila()">+ Agregar propiedad</button>
                            <button type="button" class="cf-btn cf-btn-gris" style="padding:5px 12px;" onclick="cfRepartoIguales()">Partes iguales</button>
                        </div>
                        <div id="cf-reparto-estado" style="font-weight:700;font-size:.88rem;"></div>
                    </div>
                </div>
                <div class="cf-row" id="cf-una-propiedad">
                    <div>
                        <label>Propiedad</label>
                        <select id="cf-propiedad">
                            <option value="">Elige la propiedad…</option>
                            @foreach($propiedades as $p)
                                <option value="{{ $p['id'] }}">{{ $p['nombre'] }}{{ $p['codigo'] ? ' ('.$p['codigo'].')' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div id="cf-desc-contrato" data-solo="egreso" style="display:none;margin-top:12px;padding:12px 14px;border:1px solid #bfdbfe;border-radius:10px;background:#eff6ff;">
                    <label style="font-weight:600;cursor:pointer;">
                        <input type="checkbox" name="contrato_compensa" value="1" id="cf-contrato-compensa" @checked(old('contrato_compensa'))>
                        Parte de lo que se le debe abona un contrato
                    </label>
                    <div id="cf-desc-contrato-campos" style="display:none;margin-top:10px;">
                        <input type="text" id="cf-desc-buscar" class="cf-input" placeholder="Buscar el contrato: nombre o número…" autocomplete="off">
                        <div class="cf-lista" id="cf-desc-lista" style="margin-top:8px;"></div>
                        <input type="hidden" name="contrato_id" id="cf-desc-contrato-id" value="{{ old('contrato_id') }}">
                        <div class="cf-row" style="margin-top:8px;margin-bottom:0;">
                            <div>
                                <label>Abona al contrato USD</label>
                                <input type="number" name="contrato_monto" id="cf-desc-monto" class="cf-input" step="0.01" min="0" value="{{ old('contrato_monto') }}">
                            </div>
                            <div class="muted" id="cf-desc-ayuda" style="align-self:end;font-size:.82rem;padding-bottom:6px;"></div>
                        </div>
                        <div class="muted" style="font-size:.8rem;margin-top:6px;">El costo de cada propiedad es el de la reparación. Del banco sale solo lo que se le paga al trabajador.</div>
                    </div>
                </div>
                <div id="cf-prop-opciones" style="display:none;">
                    <div class="cf-label">¿Qué se paga de esta propiedad?</div>
                    <div class="cf-lista" id="cf-prop-lista"></div>
                    <div id="cf-reserva-nueva" style="display:none;margin-top:10px;padding:10px 12px;border:1px solid #fed7aa;border-radius:8px;background:#fff7ed;">
                        <div class="cf-row">
                            <div style="flex:2;"><label>Cliente</label><input type="text" name="reserva_cliente" id="cf-res-cliente" maxlength="256" value="{{ old('reserva_cliente') }}" disabled></div>
                            <div><label>Contacto</label><input type="text" name="reserva_contacto" id="cf-res-contacto" maxlength="256" value="{{ old('reserva_contacto') }}" disabled></div>
                        </div>
                        <div class="cf-row" style="margin-bottom:4px;">
                            <div><label>Desde (entrada)</label><input type="date" name="reserva_entrada" id="cf-res-entrada" value="{{ old('reserva_entrada') }}" disabled></div>
                            <div><label>Hasta (salida)</label><input type="date" name="reserva_salida" id="cf-res-salida" value="{{ old('reserva_salida') }}" disabled></div>
                            <div><label>Precio por noche $</label><input type="number" step="0.01" min="0" name="reserva_precio_noche" id="cf-res-precio" value="{{ old('reserva_precio_noche') }}" disabled></div>
                            <div><label>Comisión $</label><input type="number" step="0.01" min="0" name="reserva_comision" id="cf-res-comision" value="{{ old('reserva_comision') }}" placeholder="0.00" disabled></div>
                        </div>
                        <div id="cf-res-info" class="muted" style="font-size:.82rem;"></div>
                    </div>
                    <div class="cf-row" id="cf-prop-categoria-wrap" style="margin-top:8px;display:none;">
                        <div>
                            <label id="cf-prop-categoria-label">Tipo de ingreso</label>
                            <select name="pat_categoria" id="cf-prop-categoria"></select>
                        </div>
                    </div>
                </div>
            </div>
            <div class="cf-que" data-ambito="general">
                <div class="cf-vacio" data-solo="ingreso" style="text-align:left;">Movimiento general: no se aplica a una factura, cuota ni propiedad.</div>
                <div class="cf-vacio" data-solo="egreso" style="text-align:left;">Egreso general: aquí sales las <strong>comisiones pendientes</strong> de alquiler/reserva, o cualquier otro pago suelto.</div>
            </div>
            <div class="cf-resumen" id="cf-resumen"></div>

            <div id="cf-extra-pago" class="cf-row" style="margin-top:10px;display:none;">
                <div>
                    <label>Forma de pago</label>
                    <select name="forma_pago">
                        <option value="">Según la cuenta</option>
                        @foreach(\App\Models\CobranzaMovimiento::FORMAS_PAGO as $fp)
                            <option value="{{ $fp }}" @selected(old('forma_pago') === $fp)>{{ match ($fp) {
                                'DESCUENTO_DIVISAS' => 'DESCUENTO EN DIVISAS',
                                'DESCUENTO_NOMINA' => 'DESCUENTO DE NOMINA',
                                default => str_replace('_', ' ', $fp),
                            } }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div id="cf-comision-box" style="display:none;margin-top:10px;padding:12px 14px;border:1px solid #fde68a;border-radius:10px;background:#fffbeb;">
                <div style="font-weight:700;color:#92400e;margin-bottom:6px;">Comisión de la propiedad</div>
                <div class="muted" id="cf-comision-info" style="font-size:.85rem;margin-bottom:8px;"></div>
                <input type="hidden" name="comision_monto" id="cf-comision-monto" value="">
                <div class="cf-row" style="margin:0;gap:16px;align-items:center;">
                    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-weight:600;">
                        <input type="radio" name="comision_estado" id="cf-comision-pendiente" value="pendiente" checked>
                        Pendiente de pagar
                    </label>
                    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-weight:600;">
                        <input type="radio" name="comision_estado" id="cf-comision-pagada" value="pagada">
                        Ya pagada
                    </label>
                </div>
                <div class="muted" style="font-size:.78rem;margin-top:6px;">Si queda pendiente, luego la sales en un egreso (puedes juntar varias y pagar el total).</div>
            </div>

            <div id="cf-comisiones-egreso" style="display:none;margin-top:10px;padding:12px 14px;border:1px solid #bbf7d0;border-radius:10px;background:#f0fdf4;">
                <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:8px;">
                    <div style="font-weight:700;color:#166534;">Comisiones pendientes de salida</div>
                    <button type="button" class="btn secondary" style="padding:4px 10px;font-size:.78rem;" onclick="cfComisionesTodas(true)">Marcar todas</button>
                </div>
                <div id="cf-comisiones-lista" class="cf-lista" style="max-height:220px;overflow:auto;"></div>
                <div class="muted" id="cf-comisiones-total" style="margin-top:8px;font-size:.85rem;">Selecciona las que vas a pagar; el monto USD se completa solo.</div>
            </div>

            <div class="cf-paso">3 · Dinero</div>
            <div class="cf-row">
                <div><label>Fecha</label><input type="date" name="fecha" value="{{ old('fecha', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required></div>
                <div style="flex:2;">
                    <label id="cf-label-cuenta">Cuenta que recibe el dinero</label>
                    <select name="cuenta" id="cf-cuenta" required onchange="cfCuentaCambio()">
                        <option value="">-- Seleccione --</option>
                        @foreach($cuentas as $grupo => $lista)
                            <optgroup label="{{ $grupo }}">
                                @foreach($lista as $c)
                                    <option value="{{ $c['valor'] }}" @selected(old('cuenta') === $c['valor'])>{{ $c['banco'] }} - {{ $c['titular'] }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
                <div><label>Ref.</label><input type="text" name="referencia" maxlength="120" value="{{ old('referencia') }}" placeholder="# Referencia"></div>
            </div>
            <div id="cf-destino-pago" class="cf-row" style="display:none;">
                <div>
                    <label>Aplicar a</label>
                    <select name="destino_pago" id="cf-destino">
                        <option value="capital" @selected(old('destino_pago', 'capital') === 'capital')>Capital</option>
                        <option value="cuota" @selected(old('destino_pago') === 'cuota')>Cuota</option>
                        <option value="ambas" @selected(old('destino_pago') === 'ambas')>Ambas</option>
                    </select>
                </div>
                <div id="cf-destino-aviso" class="muted" style="align-self:end;font-size:.82rem;padding-bottom:6px;"></div>
            </div>
            <div class="cf-row" id="cf-montos-simples">
                <div><label id="cf-label-usd">Monto USD</label><input type="number" name="monto_usd" id="cf-usd" step="0.01" min="0" value="{{ old('monto_usd', $factura['saldo'] ?? '') }}"></div>
                <div id="cf-col-tasa"><label>Tasa de Cambio</label><input type="number" name="tasa_cambio" id="cf-tasa" step="0.0001" min="0" value="{{ old('tasa_cambio', $tasaHoy ?: '') }}"></div>
                <div id="cf-col-bs"><label>Monto BS</label><input type="number" name="monto_bs" id="cf-bs" step="0.01" min="0" value="{{ old('monto_bs') }}"></div>
            </div>
            <div id="cf-montos-ambas" style="display:none;">
                <div class="cf-row">
                    <div><label>Monto capital ($)</label><input type="number" id="cf-monto-capital" step="0.01" min="0" value="{{ old('monto_capital') }}" placeholder="0.00"></div>
                    <div><label>Monto cuota ($)</label><input type="number" id="cf-monto-cuota" step="0.01" min="0" value="{{ old('monto_cuota') }}" placeholder="0.00"></div>
                    <div><label>Total USD</label><input type="number" id="cf-usd-ambas" step="0.01" min="0" readonly tabindex="-1" style="background:#f8fafc;color:#475569;"></div>
                </div>
                <div class="cf-row" id="cf-ambas-tasa-bs">
                    <div><label>Tasa de Cambio</label><input type="number" id="cf-tasa-ambas" step="0.0001" min="0" value="{{ old('tasa_cambio', $tasaHoy ?: '') }}"></div>
                    <div><label>Monto BS</label><input type="number" id="cf-bs-ambas" step="0.01" min="0" readonly tabindex="-1" style="background:#f8fafc;color:#475569;"></div>
                </div>
            </div>
            <input type="hidden" name="abono_capital" id="cf-abono-capital" value="{{ old('abono_capital', '0') }}">

            <div class="cf-paso">4 · Detalle</div>
            <div class="cf-row">
                <div style="flex:2;"><label>Concepto</label><input type="text" name="concepto" id="cf-concepto" maxlength="255" required value="{{ old('concepto') }}"></div>
                <div><label id="cf-label-contraparte">Quién paga</label><input type="text" name="contraparte" id="cf-contraparte" maxlength="255" value="{{ old('contraparte') }}"></div>
            </div>
            <div class="cf-row" data-solo="egreso">
                <div>
                    <label>Tipo de gasto</label>
                    <select name="tipo_gasto" id="cf-tipo-gasto">
                        <option value="">-- Seleccione un tipo de gasto --</option>
                        @foreach($tiposGasto as $tg)<option value="{{ $tg }}" @selected(old('tipo_gasto') === $tg)>{{ $tg }}</option>@endforeach
                    </select>
                </div>
            </div>
            <div class="cf-row">
                <div><label>Observaciones</label><textarea name="observaciones" rows="2" maxlength="2000">{{ old('observaciones') }}</textarea></div>
            </div>
            <div class="cf-row">
                <div>
                    <label>📎 Comprobante de pago <span class="muted" style="font-weight:400;">(imagen o PDF, hasta 6)</span></label>
                    <input type="file" name="comprobantes[]" multiple accept="image/*,.pdf">
                </div>
            </div>

            <div class="cf-box-cruce" id="cf-bloque-cruce">
                <label style="font-weight:600;cursor:pointer;">
                    <input type="checkbox" name="cruce" value="1" id="cf-cruce" @checked(old('cruce'))>
                    Es un cruce: registrar también el egreso del mismo dinero
                </label>
                <div id="cf-campos-cruce" style="margin-top:10px;display:none;">
                    <div class="cf-row">
                        <div style="flex:2;"><label>¿En qué se fue el dinero?</label><input type="text" name="cruce_destino" id="cf-cruce-destino" maxlength="255" value="{{ old('cruce_destino') }}" placeholder="Ej.: Pago a proveedor X"></div>
                        <div>
                            <label>Apartado del egreso</label>
                            <select name="cruce_ambito">
                                <option value="">El mismo</option>
                                @foreach($ambitos as $clave => $nombre)<option value="{{ $clave }}" @selected(old('cruce_ambito') === $clave)>{{ $nombre }}</option>@endforeach
                            </select>
                        </div>
                    </div>
                    <div class="cf-row">
                        <div><label>A quién se le pagó</label><input type="text" name="cruce_beneficiario" maxlength="255" value="{{ old('cruce_beneficiario') }}"></div>
                        <div>
                            <label>Tipo de gasto del egreso</label>
                            <select name="cruce_tipo_gasto" id="cf-cruce-tipo-gasto">
                                <option value="">-- Seleccione un tipo de gasto --</option>
                                @foreach($tiposGasto as $tg)<option value="{{ $tg }}" @selected(old('cruce_tipo_gasto') === $tg)>{{ $tg }}</option>@endforeach
                            </select>
                        </div>
                    </div>
                    <div class="muted" style="font-size:.8rem;">El cruce va en <strong>Banco Cruce Cobranza</strong>: no pasa por el banco ni por la conciliación.</div>
                </div>
            </div>

            <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:16px;">
                <button type="button" class="cf-btn cf-btn-gris" onclick="cfCerrar('cf-modal-nuevo')">Cancelar</button>
                <button type="submit" class="cf-btn cf-btn-egreso" id="cf-guardar">Guardar</button>
            </div>
        </form>
    </div>
</div>

{{-- MODAL EDITAR --}}
<div id="cf-modal-editar" class="cf-modal">
    <div class="cf-modal-box" style="max-width:640px;">
        <button type="button" class="cf-cerrar" onclick="cfCerrar('cf-modal-editar')">&times;</button>
        <h3 id="cfe-titulo">Editar movimiento</h3>
        <form method="POST" id="cf-edit-form" enctype="multipart/form-data">
            @csrf
            @method('PUT')
            @foreach($filtrosOcultos as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            <div id="cfe-pago" class="cf-resumen" style="display:none;margin-top:0;margin-bottom:10px;"></div>
            <p id="cfe-aviso" class="muted" style="margin:0 0 10px;font-size:.82rem;display:none;"></p>
            <div class="cf-row">
                <div><label>Fecha</label><input type="date" name="fecha" id="cfe-fecha" required></div>
                <div>
                    <label>Apartado</label>
                    <select name="ambito" id="cfe-ambito">
                        @foreach($ambitos as $clave => $nombre)<option value="{{ $clave }}">{{ $nombre }}</option>@endforeach
                    </select>
                </div>
                <div><label>Ref.</label><input type="text" maxlength="120" name="referencia" id="cfe-referencia"></div>
            </div>
            <div class="cf-row">
                <div>
                    <label>Cuenta</label>
                    <select name="cuenta" id="cfe-cuenta" required onchange="cfCuentaCambioEdit()">
                        @foreach($cuentas as $grupo => $lista)
                            <optgroup label="{{ $grupo }}">
                                @foreach($lista as $c)<option value="{{ $c['valor'] }}">{{ $c['banco'] }} - {{ $c['titular'] }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="cf-row">
                <div><label>Monto USD</label><input type="number" step="0.01" min="0" name="monto_usd" id="cfe-usd"></div>
                <div id="cfe-col-tasa"><label>Tasa</label><input type="number" step="0.0001" min="0" name="tasa_cambio" id="cfe-tasa"></div>
                <div id="cfe-col-bs"><label>Monto BS</label><input type="number" step="0.01" min="0" name="monto_bs" id="cfe-bs"></div>
            </div>
            <div class="cf-row">
                <div style="flex:2;"><label>Concepto</label><input type="text" maxlength="255" name="concepto" id="cfe-concepto" required></div>
                <div><label>Contraparte</label><input type="text" maxlength="255" name="contraparte" id="cfe-contraparte"></div>
            </div>
            <div class="cf-row" id="cfe-tipo-gasto-wrap">
                <div>
                    <label>Tipo de gasto</label>
                    <select name="tipo_gasto" id="cfe-tipo-gasto">
                        <option value="">-- Seleccione un tipo de gasto --</option>
                        @foreach($tiposGasto as $tg)<option value="{{ $tg }}">{{ $tg }}</option>@endforeach
                    </select>
                </div>
            </div>
            <div class="cf-row"><div><label>Observaciones</label><textarea name="observaciones" id="cfe-observaciones" rows="2"></textarea></div></div>
            <div class="cf-row">
                <div>
                    <label>📎 Comprobantes</label>
                    <div id="cfe-comprobantes" style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:6px;"></div>
                    <input type="file" name="comprobantes[]" multiple accept="image/*,.pdf">
                </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:12px;">
                <button type="button" class="cf-btn cf-btn-gris" onclick="cfCerrar('cf-modal-editar')">Cancelar</button>
                <button type="submit" class="cf-btn cf-btn-egreso">Guardar cambios</button>
            </div>
        </form>
    </div>
</div>

{{-- MODAL ASIENTO --}}
<div id="cf-modal-asiento" class="cf-modal">
    <div class="cf-modal-box" style="max-width:780px;">
        <button type="button" class="cf-cerrar" onclick="cfCerrar('cf-modal-asiento')">&times;</button>
        <h3>Asiento contable</h3>
        <p class="muted" style="margin:-6px 0 12px;font-size:.84rem;">Una cuenta al debe y una o varias al haber, en dólares. Los haberes tienen que sumar lo mismo que el debe.</p>
        <form method="POST" action="{{ route('cobranza.flujo.asientos.store') }}" id="cf-asiento-form">
            @csrf
            @foreach($filtrosOcultos as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            <div class="cf-row">
                <div><label>Fecha</label><input type="date" name="fecha" value="{{ now()->toDateString() }}" required></div>
                <div>
                    <label>Apartado</label>
                    <select name="ambito">
                        @foreach($ambitos as $clave => $nombre)<option value="{{ $clave }}" @selected($clave === 'general')>{{ $nombre }}</option>@endforeach
                    </select>
                </div>
                <div style="flex:2;"><label>Descripción</label><input type="text" name="descripcion" maxlength="255" required placeholder="Ej.: Traspaso del cruce a Banesco"></div>
            </div>
            <datalist id="cf-cuentas-asiento">
                @foreach($cuentasAsiento as $c)<option value="{{ $c }}"></option>@endforeach
            </datalist>

            <div class="cf-paso" style="color:#0f766e;">Debe</div>
            <div class="cf-row" style="align-items:flex-end;">
                <div style="flex:3;"><label>Cuenta</label><input type="text" name="debe_cuenta" list="cf-cuentas-asiento" maxlength="255" required placeholder="Elige o escribe la cuenta"></div>
                <div style="flex:2;"><label>Detalle</label><input type="text" name="debe_detalle" maxlength="255"></div>
                <div style="flex:1;"><label>Monto $</label><input type="number" name="debe_monto" id="cf-debe-monto" step="0.01" min="0.01" required style="text-align:right;"></div>
                <div style="flex:0 0 34px;min-width:34px;"></div>
            </div>

            <div class="cf-paso" style="color:#b91c1c;">Haber</div>
            <div id="cf-haber-filas"></div>
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                <div style="display:flex;gap:8px;">
                    <button type="button" class="cf-btn cf-btn-gris" style="padding:5px 12px;" onclick="cfAgregarHaber()">+ Agregar haber</button>
                    <button type="button" class="cf-btn cf-btn-gris" style="padding:5px 12px;" onclick="cfHaberIguales()">Partes iguales</button>
                </div>
                <div id="cf-asiento-estado" style="font-weight:700;font-size:.9rem;"></div>
            </div>

            <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:16px;">
                <button type="button" class="cf-btn cf-btn-gris" onclick="cfCerrar('cf-modal-asiento')">Cancelar</button>
                <button type="submit" class="cf-btn cf-btn-asiento" id="cf-asiento-guardar" disabled>Registrar asiento</button>
            </div>
        </form>
    </div>
</div>
<link href="https://cdn.jsdelivr.net/npm/tom-select@2.2.2/dist/css/tom-select.default.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/tom-select@2.2.2/dist/js/tom-select.complete.min.js"></script>
<script>
(function () {
    const contratos = @json($contratos);
    const propiedades = @json($propiedades);
    const categorias = @json($categoriasPropiedad);
    const comisionesPendientes = @json($comisionesPendientes ?? []);
    const facturaInicial = @json($factura);
    const urlFacturas = @json(route('cobranza.flujo.facturas'));
    const bancoCruce = @json($bancoCruce);
    const fmt = n => '$' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const $ = id => document.getElementById(id);

    const estado = { tipo: $('cf-tipo').value || 'ingreso', ambito: $('cf-ambito').value || 'cobranza' };
    let cobVarias = false;
    let ctVarios = false;
    let mixto = false;
    let pagoUnico = [];
    const cobLineas = [];
    const ctLineas = [];

    const tsSettings = {
        create: false,
        sortField: { field: 'text', direction: 'asc' },
        placeholder: '-- Seleccione un tipo de gasto --',
        maxOptions: null,
        allowEmptyOption: true,
    };
    const tsTipoGasto = document.getElementById('cf-tipo-gasto')
        ? new TomSelect('#cf-tipo-gasto', tsSettings) : null;
    const tsCruceTipoGasto = document.getElementById('cf-cruce-tipo-gasto')
        ? new TomSelect('#cf-cruce-tipo-gasto', tsSettings) : null;
    const tsEditTipoGasto = document.getElementById('cfe-tipo-gasto')
        ? new TomSelect('#cfe-tipo-gasto', Object.assign({}, tsSettings)) : null;

    function setTipoGasto(ts, value) {
        if (!ts) return;
        ts.setValue(value ?? '', true);
    }
    function enableTipoGasto(ts, on) {
        if (!ts) return;
        if (on) ts.enable(); else ts.disable();
    }

    // ── Montos Bs ↔ divisas con la tasa ─────────────────────────────
    function esBancaInternacionalValor(valor) {
        const cat = String(valor || '').split('|')[2] || '';
        return cat.toUpperCase().includes('BANCA INTERNACIONAL');
    }
    function esEfectivoDivisaValor(valor) {
        const banco = String(valor || '').split('|')[0] || '';
        return banco.toUpperCase().trim() === 'EFECTIVO DIVISA';
    }
    function esSinTasaValor(valor) {
        return esBancaInternacionalValor(valor) || esEfectivoDivisaValor(valor);
    }
    function cfAplicarCamposDivisas(sinTasa, colTasa, colBs, tasa, bs) {
        if (colTasa) colTasa.style.display = sinTasa ? 'none' : '';
        if (colBs) colBs.style.display = sinTasa ? 'none' : '';
        if (sinTasa) {
            if (tasa) tasa.value = '';
            if (bs) bs.value = '';
        }
    }
    window.cfCuentaCambio = function () {
        const sinTasa = esSinTasaValor($('cf-cuenta').value);
        cfAplicarCamposDivisas(sinTasa, $('cf-col-tasa'), $('cf-col-bs'), $('cf-tasa'), $('cf-bs'));
        const ambasTasa = $('cf-ambas-tasa-bs');
        if (ambasTasa) ambasTasa.style.display = sinTasa ? 'none' : '';
        if (sinTasa) {
            $('cf-tasa-ambas').value = '';
            $('cf-bs-ambas').value = '';
        }
    };
    window.cfCuentaCambioEdit = function () {
        const sinTasa = esSinTasaValor($('cfe-cuenta').value);
        cfAplicarCamposDivisas(sinTasa, $('cfe-col-tasa'), $('cfe-col-bs'), $('cfe-tasa'), $('cfe-bs'));
    };
    function enlazarMontos(usd, tasa, bs) {
        let ultimo = null;
        const calcular = () => {
            if (esSinTasaValor(($('cf-cuenta') || {}).value) || esSinTasaValor(($('cfe-cuenta') || {}).value)) {
                return;
            }
            const t = parseFloat(tasa.value) || 0;
            if (t <= 0) return;
            if (ultimo === 'bs') { const b = parseFloat(bs.value) || 0; usd.value = b > 0 ? (b / t).toFixed(2) : ''; }
            else if (ultimo === 'usd') { const u = parseFloat(usd.value) || 0; bs.value = u > 0 ? (u * t).toFixed(2) : ''; }
        };
        usd.addEventListener('input', () => { ultimo = 'usd'; calcular(); });
        bs.addEventListener('input', () => { ultimo = 'bs'; calcular(); });
        tasa.addEventListener('input', calcular);
        return v => { usd.value = v; ultimo = 'usd'; calcular(); };
    }
    const ponerUsd = enlazarMontos($('cf-usd'), $('cf-tasa'), $('cf-bs'));
    enlazarMontos($('cfe-usd'), $('cfe-tasa'), $('cfe-bs'));
    cfCuentaCambio();

    // Destino del pago de cuota: capital / cuota / ambas (o abono directo a capital sin cuota)
    let contratoActual = null;
    function esAbonoCapitalDirecto() {
        return ($('cf-vinculo').value || '').startsWith('contrato:');
    }
    function syncDestinoPago() {
        const vinculoCuota = ($('cf-vinculo').value || '').startsWith('contrato_cuota:');
        const vinculoCapital = esAbonoCapitalDirecto();
        const on = !!contratoActual && estado.ambito === 'contratos' && (vinculoCuota || vinculoCapital);
        $('cf-destino-pago').style.display = on ? '' : 'none';
        if (!on) {
            $('cf-montos-ambas').style.display = 'none';
            $('cf-montos-simples').style.display = '';
            $('cf-usd').disabled = false;
            $('cf-tasa').disabled = false;
            $('cf-bs').disabled = false;
            $('cf-abono-capital').value = '0';
            $('cf-destino-aviso').textContent = '';
            return;
        }
        if (vinculoCapital) {
            $('cf-destino').value = 'capital';
            $('cf-destino').disabled = true;
            $('cf-montos-ambas').style.display = 'none';
            $('cf-montos-simples').style.display = '';
            $('cf-usd').disabled = false;
            $('cf-tasa').disabled = false;
            $('cf-bs').disabled = false;
            syncAbonoCapitalSimple();
            $('cf-destino-aviso').textContent = 'Abono directo al capital pendiente (sin cuota abierta).';
            return;
        }
        $('cf-destino').disabled = false;
        const modo = $('cf-destino').value || 'capital';
        const ambas = modo === 'ambas';
        $('cf-montos-ambas').style.display = ambas ? '' : 'none';
        $('cf-montos-simples').style.display = ambas ? 'none' : '';
        $('cf-usd').disabled = ambas;
        $('cf-tasa').disabled = ambas;
        $('cf-bs').disabled = ambas;
        if (ambas) {
            $('cf-tasa-ambas').value = $('cf-tasa').value || $('cf-tasa-ambas').value;
            syncMontosAmbas();
        } else {
            syncAbonoCapitalSimple();
        }
        const interes0 = Number(contratoActual?.interes || 0) === 0;
        $('cf-destino-aviso').textContent = interes0
            ? 'Este contrato tiene interés 0%: por defecto se aplica a capital.'
            : (modo === 'capital' ? 'Todo el monto reduce el capital del contrato.'
                : (modo === 'cuota' ? 'Todo el monto se aplica a la cuota (interés).'
                    : 'Indica cuánto va a capital y cuánto a la cuota.'));
    }
    function syncAbonoCapitalSimple() {
        const usd = parseFloat($('cf-usd').value) || 0;
        const modo = esAbonoCapitalDirecto() ? 'capital' : ($('cf-destino').value || 'capital');
        $('cf-abono-capital').value = (modo === 'capital' ? usd : 0).toFixed(2);
    }
    function syncMontosAmbas() {
        const cap = Math.max(0, parseFloat($('cf-monto-capital').value) || 0);
        const cuota = Math.max(0, parseFloat($('cf-monto-cuota').value) || 0);
        const total = Math.round((cap + cuota) * 100) / 100;
        const tasa = parseFloat($('cf-tasa-ambas').value) || 0;
        $('cf-usd-ambas').value = total > 0 ? total.toFixed(2) : '';
        $('cf-bs-ambas').value = total > 0 && tasa > 0 ? (total * tasa).toFixed(2) : '';
        $('cf-usd').value = total > 0 ? total.toFixed(2) : '';
        $('cf-tasa').value = $('cf-tasa-ambas').value || '';
        $('cf-bs').value = $('cf-bs-ambas').value || '';
        $('cf-abono-capital').value = cap.toFixed(2);
    }
    function activarDestinoCuota(contrato) {
        contratoActual = contrato;
        const interes0 = Number(contrato?.interes || 0) === 0;
        $('cf-destino').value = interes0 ? 'capital' : 'cuota';
        syncDestinoPago();
    }
    function desactivarDestinoCuota() {
        contratoActual = null;
        $('cf-destino').disabled = false;
        syncDestinoPago();
    }
    $('cf-destino').addEventListener('change', syncDestinoPago);
    $('cf-usd').addEventListener('input', () => { if (contratoActual) syncAbonoCapitalSimple(); });
    ['cf-monto-capital', 'cf-monto-cuota', 'cf-tasa-ambas'].forEach(id => {
        $(id).addEventListener('input', syncMontosAmbas);
    });

    // ── Lo que se paga ───────────────────────────────────────────────
    function resumen(html) {
        const r = $('cf-resumen');
        r.style.display = html ? 'block' : 'none';
        r.innerHTML = html ? '✓ Se registrará como: ' + html : '';
    }
    function limpiarSeleccion() {
        pagoUnico = [];
        if ($('cf-aplicaciones')) $('cf-aplicaciones').innerHTML = '';
        $('cf-vinculo').value = '';
        $('cf-factura-sede').value = '';
        $('cf-factura-doc').value = '';
        document.querySelectorAll('#cf-form .cf-opcion.activo').forEach(o => o.classList.remove('activo'));
        $('cf-extra-pago').style.display = 'none';
        if ($('cf-capital-extra')) $('cf-capital-extra').style.display = 'none';
        if ($('cf-capital-monto')) $('cf-capital-monto').value = '';
        contratoElegido = null;
        $('cf-prop-categoria-wrap').style.display = 'none';
        $('cf-prop-categoria').disabled = true;
        mostrarReservaNueva(false);
        desactivarDestinoCuota();
        cfOcultarComision();
        resumen('');
    }

    // Reserva temporal nueva: fechas, precio por noche y comisión, como en Patrimonial.
    const camposReserva = ['cf-res-cliente', 'cf-res-contacto', 'cf-res-entrada', 'cf-res-salida', 'cf-res-precio', 'cf-res-comision'];
    let propiedadReserva = null;
    function mostrarReservaNueva(on) {
        $('cf-reserva-nueva').style.display = on ? '' : 'none';
        camposReserva.forEach(id => { $(id).disabled = !on; });
        ['cf-res-cliente', 'cf-res-entrada', 'cf-res-salida'].forEach(id => { $(id).required = on; });
        if (!on) propiedadReserva = null;
    }
    function nochesReserva() {
        const e = $('cf-res-entrada').value, s = $('cf-res-salida').value;
        if (!e || !s) return 0;
        return Math.max(0, Math.round((new Date(s) - new Date(e)) / 86400000));
    }
    function pintarReservaNueva() {
        if (!propiedadReserva) return;
        const noches = nochesReserva();
        const precio = parseFloat($('cf-res-precio').value) || 0;
        const monto = parseFloat($('cf-usd').value) || 0;
        const total = noches * precio;
        const cliente = $('cf-res-cliente').value.trim();
        const fechas = $('cf-res-entrada').value && $('cf-res-salida').value
            ? `${$('cf-res-entrada').value.split('-').reverse().join('/')} al ${$('cf-res-salida').value.split('-').reverse().join('/')}` : '';
        let info = noches > 0 ? `${noches} noche(s)` : 'Elige desde y hasta';
        if (noches > 0 && precio > 0) {
            info += ` · total ${fmt(total)}`;
            if (monto > 0) info += monto < total - 0.009 ? ` · este ingreso abona ${fmt(monto)} y queda debiendo ${fmt(total - monto)}` : ' · este ingreso la paga completa';
        } else if (noches > 0 && monto > 0) {
            info += ` · sin precio por noche se toma ${fmt(monto / noches)} (el monto entre las noches)`;
        }
        $('cf-res-info').textContent = info;
        resumen(`<strong>nueva reserva temporal</strong> en <strong>${esc(propiedadReserva.nombre)}</strong>${cliente ? ' de <strong>' + esc(cliente) + '</strong>' : ''}${fechas ? ' del ' + esc(fechas) : ''}`);
        const comRes = parseFloat(($('cf-res-comision') || {}).value) || 0;
        if (($('cf-vinculo').value || '').startsWith('pat_reserva_nueva:')) {
            cfMostrarComision(comRes, `Nueva reserva · ${propiedadReserva.nombre}`);
        }
    }
    camposReserva.forEach(id => $(id).addEventListener('input', () => {
        if (id === 'cf-res-cliente' && propiedadReserva) {
            $('cf-contraparte').value = $('cf-res-cliente').value;
            $('cf-concepto').value = `Reserva ${propiedadReserva.nombre} · ${$('cf-res-cliente').value}`;
        }
        if ((id === 'cf-res-precio' || id === 'cf-res-entrada' || id === 'cf-res-salida') && !(parseFloat($('cf-usd').value) > 0)) {
            const total = nochesReserva() * (parseFloat($('cf-res-precio').value) || 0);
            if (total > 0) ponerUsd(total.toFixed(2));
        }
        pintarReservaNueva();
    }));
    $('cf-usd').addEventListener('input', pintarReservaNueva);
    function autollenar(concepto, contraparte, monto) {
        if (concepto) $('cf-concepto').value = concepto;
        if (contraparte) $('cf-contraparte').value = contraparte;
        if (monto && !(parseFloat($('cf-usd').value) > 0)) ponerUsd(Number(monto).toFixed(2));
    }

    // Cobranza: facturas con deuda
    function elegirFactura(f, el) {
        limpiarSeleccion();
        el?.classList.add('activo');
        $('cf-factura-sede').value = f.sede;
        $('cf-factura-doc').value = f.doc;
        resumen(`abono a <strong>${esc(f.numero)}</strong> de <strong>${esc(f.cliente)}</strong> (${esc(f.sede)}) · debe ${fmt(f.saldo)}`);
        autollenar('Abono ' + f.numero, f.cliente, f.saldo);
    }
    let temporizador = null;
    async function buscarFacturas() {
        const q = $('cf-buscar-factura').value.trim();
        const caja = $('cf-facturas');
        if (q.length < 2) { caja.innerHTML = '<div class="cf-vacio">Escribe al menos 2 letras del cliente o el número de factura.</div>'; return; }
        caja.innerHTML = '<div class="cf-vacio">Buscando…</div>';
        try {
            const r = await fetch(urlFacturas + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } });
            const d = await r.json();
            if (!d.facturas.length) { caja.innerHTML = '<div class="cf-vacio">No hay facturas con deuda que coincidan.</div>'; return; }
            caja.innerHTML = '';
            d.facturas.forEach(f => {
                const el = document.createElement('div');
                el.className = 'cf-opcion';
                el.innerHTML = `<div><strong>${esc(f.cliente)}</strong> <span class="muted">${esc(f.codigo)}</span>
                    <small>${esc(f.numero)} · ${esc(f.sede)}${f.emision ? ' · emitida ' + esc(f.emision) : ''} · factura ${fmt(f.monto)}</small></div>
                    <div class="cf-debe">debe ${fmt(f.saldo)}</div>`;
                el.addEventListener('click', () => (cobVarias || mixto) ? agregarFacturaReparto(f) : elegirFactura(f, el));
                caja.appendChild(el);
            });
        } catch (e) { caja.innerHTML = '<div class="cf-vacio">No se pudo buscar. Intenta de nuevo.</div>'; }
    }
    $('cf-buscar-factura').addEventListener('input', () => { clearTimeout(temporizador); temporizador = setTimeout(buscarFacturas, 300); });

    // Contratos: contrato → cuota (cada palabra del buscador debe aparecer en número o cliente)
    function normalizarBusqueda(t) {
        return String(t || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }
    function coincideContrato(c, q) {
        const tokens = normalizarBusqueda(q).trim().split(/\s+/).filter(Boolean);
        if (!tokens.length) return true;
        const hay = normalizarBusqueda((c.numero || '') + ' ' + (c.cliente || ''));
        return tokens.every(t => hay.includes(t));
    }
    function pintarContratos() {
        const q = $('cf-buscar-contrato').value.trim();
        const caja = $('cf-contratos');
        const lista = contratos.filter(c => coincideContrato(c, q)).slice(0, 60);
        if (!contratos.length) { caja.innerHTML = '<div class="cf-vacio">No hay contratos con capital o cuotas por cobrar.</div>'; return; }
        caja.innerHTML = lista.length ? '' : '<div class="cf-vacio">Ningún contrato coincide.</div>';
        lista.forEach(c => {
            const pendiente = Number(c.saldo_completo || c.capital || 0);
            const detalle = c.cuotas.length
                ? `${c.cuotas.length} cuota(s) abierta(s) · capital pendiente ${fmt(c.capital)} · completo ${fmt(pendiente)}`
                : `Sin cuotas abiertas · puedes abonar capital ${fmt(c.capital)}`;
            const el = document.createElement('div');
            el.className = 'cf-opcion';
            el.innerHTML = `<div><strong>${esc(c.numero)}</strong> · ${esc(c.cliente)}<small>${detalle}</small></div><div class="cf-debe">${fmt(pendiente)}</div>`;
            el.addEventListener('click', () => (ctVarios || mixto) ? agregarContratoReparto(c) : elegirContrato(c, el));
            caja.appendChild(el);
        });
    }
    function elegirAbonoCapital(c, caja) {
        if ($('cf-capital-monto')) $('cf-capital-monto').value = '';
        if ($('cf-capital-extra')) $('cf-capital-extra').style.display = 'none';
        caja.querySelectorAll('.cf-opcion').forEach(x => x.classList.remove('activo'));
        const o = caja.querySelector('[data-valor="' + CSS.escape(c.valor_capital) + '"]');
        if (o) o.classList.add('activo');
        $('cf-vinculo').value = c.valor_capital;
        $('cf-extra-pago').style.display = '';
        activarDestinoCuota(c);
        resumen(`abono a <strong>capital</strong> del contrato <strong>${esc(c.numero)}</strong> de <strong>${esc(c.cliente)}</strong> · pendiente ${fmt(c.capital)}`);
        autollenar(`Abono capital contrato ${c.numero}`, c.cliente, c.capital);
        syncDestinoPago();
    }
    let contratoElegido = null;
    function capitalMaximo(capital, interes, cuotasDebe) {
        const cap = Number(capital || 0);
        if (Number(interes || 0) === 0) return Math.max(0, Math.round((cap - Number(cuotasDebe || 0)) * 100) / 100);
        return cap;
    }
    function abonoCapitalEscrito() {
        return Math.max(0, Math.round((parseFloat($('cf-capital-monto')?.value) || 0) * 100) / 100);
    }
    function mostrarCapitalExtra(c, cuotasDebe) {
        const box = $('cf-capital-extra');
        if (!box) return;
        const max = capitalMaximo(c.capital, c.interes, cuotasDebe);
        if (!(Number(c.capital || 0) > 0.009) || max <= 0.009) {
            box.style.display = 'none';
            return;
        }
        box.style.display = '';
        $('cf-capital-monto').max = max.toFixed(2);
        $('cf-capital-ayuda').textContent = `Capital pendiente ${fmt(c.capital)}. Puedes abonar hasta ${fmt(max)} además de las cuotas.`;
    }
    function elegirContrato(c, el) {
        limpiarSeleccion();
        contratoElegido = c;
        document.querySelectorAll('#cf-contratos .cf-opcion').forEach(o => o.classList.remove('activo'));
        el.classList.add('activo');
        $('cf-cuotas-wrap').style.display = '';
        mostrarCapitalExtra(c, 0);
        const caja = $('cf-cuotas');
        caja.innerHTML = '';
        const label = document.querySelector('#cf-cuotas-wrap .cf-label');
        if (label) label.textContent = c.cuotas.length ? 'Marca las cuotas que paga' : 'Abono a capital';

        if ((c.saldo_completo || 0) > 0.009) {
            const o = document.createElement('div');
            o.className = 'cf-opcion';
            o.innerHTML = `<div><strong>Pagar contrato completo</strong> <span class="cf-badge" style="background:#dbeafe;color:#1d4ed8;">completo</span>
                <small>Liquida cuotas abiertas y capital: no hace falta ir cuota por cuota</small></div><div class="cf-debe">${fmt(c.saldo_completo)}</div>`;
            o.addEventListener('click', () => elegirContratoCompleto(c, caja, o));
            caja.appendChild(o);
        }

        if (c.capital > 0.009 && c.valor_capital) {
            const o = document.createElement('div');
            o.className = 'cf-opcion';
            o.dataset.valor = c.valor_capital;
            o.innerHTML = `<div><strong>Abono a capital</strong> <span class="cf-badge" style="background:#ecfdf5;color:#047857;">capital</span>
                <small>Reduce el capital pendiente del contrato</small></div><div class="cf-debe">${fmt(c.capital)}</div>`;
            o.addEventListener('click', () => elegirAbonoCapital(c, caja));
            caja.appendChild(o);
        }

        if (c.cuotas.length > 1) {
            const todas = document.createElement('div');
            todas.className = 'cf-opcion';
            todas.innerHTML = `<div><strong>Marcar todas las cuotas abiertas</strong><small>${c.cuotas.length} cuotas</small></div>`;
            todas.addEventListener('click', () => {
                caja.querySelectorAll('[data-cuota-id]').forEach(x => x.classList.add('activo'));
                aplicarCuotasMarcadas(c, caja);
            });
            caja.appendChild(todas);
        }

        c.cuotas.forEach(q => {
            const o = document.createElement('div');
            o.className = 'cf-opcion';
            o.dataset.valor = q.valor;
            o.dataset.cuotaId = String(idCuota(q));
            o.innerHTML = `<div><strong>Cuota #${q.numero}</strong> · vence ${esc(q.vence || '—')} <span class="cf-badge" style="background:${q.estatus === 'vencido' ? '#fee2e2;color:#b91c1c' : '#f1f5f9;color:#475569'};">${esc(q.estatus)}</span>
                <small>cuota ${fmt(q.monto)} · pagado ${fmt(q.pagado)} · toca para marcar</small></div><div class="cf-debe">debe ${fmt(q.debe)}</div>`;
            o.addEventListener('click', () => {
                o.classList.toggle('activo');
                aplicarCuotasMarcadas(c, caja);
            });
            caja.appendChild(o);
        });

        // Sin cuotas abiertas: deja listo el abono a capital.
        if (!c.cuotas.length && c.capital > 0.009) {
            elegirAbonoCapital(c, caja);
        }
    }
    function idCuota(q) {
        if (q && q.id) return Number(q.id);
        const partes = String(q?.valor || '').split(':');
        return Number(partes[1] || 0);
    }
    function cuotasMarcadasDe(caja) {
        return [...caja.querySelectorAll('[data-cuota-id].activo')].map(el => Number(el.dataset.cuotaId)).filter(Boolean);
    }
    function aplicarCuotasMarcadas(c, caja) {
        caja.querySelectorAll('.cf-opcion').forEach(x => {
            if (!x.dataset.cuotaId) x.classList.remove('activo');
        });
        const ids = cuotasMarcadasDe(caja);
        const elegidas = c.cuotas.filter(q => ids.includes(idCuota(q)));
        const totalCuotas = Math.round(elegidas.reduce((s, q) => s + Number(q.debe || 0), 0) * 100) / 100;
        mostrarCapitalExtra(c, totalCuotas);
        const maxCap = capitalMaximo(c.capital, c.interes, totalCuotas);
        let abono = Math.min(abonoCapitalEscrito(), maxCap);
        if ($('cf-capital-monto') && abonoCapitalEscrito() - abono > 0.009) $('cf-capital-monto').value = abono > 0 ? abono.toFixed(2) : '';
        $('cf-extra-pago').style.display = '';
        if (!elegidas.length) {
            if (abono > 0.009) {
                pagoUnico = [];
                $('cf-vinculo').value = c.valor_capital;
                desactivarDestinoCuota();
                resumen(`abono a <strong>capital</strong> del contrato <strong>${esc(c.numero)}</strong> de <strong>${esc(c.cliente)}</strong> · ${fmt(abono)}`);
                autollenar(`Abono capital contrato ${c.numero}`, c.cliente, abono);
                ponerUsd(abono.toFixed(2));
                syncDestinoPago();
                syncAplicaciones();
                return;
            }
            pagoUnico = [];
            $('cf-vinculo').value = '';
            desactivarDestinoCuota();
            resumen('');
            syncAplicaciones();
            return;
        }
        const usdActual = parseFloat($('cf-usd').value) || 0;
        if (usdActual > totalCuotas + abono + 0.009 && usdActual <= totalCuotas + maxCap + 0.01) {
            abono = Math.round((usdActual - totalCuotas) * 100) / 100;
            if ($('cf-capital-monto')) $('cf-capital-monto').value = abono.toFixed(2);
        }
        const total = Math.round((totalCuotas + abono) * 100) / 100;
        if (elegidas.length === 1 && abono <= 0.009) {
            const q = elegidas[0];
            pagoUnico = [];
            $('cf-vinculo').value = q.valor;
            $('cf-destino').disabled = false;
            activarDestinoCuota(c);
            resumen(`pago de la <strong>cuota #${q.numero}</strong> del contrato <strong>${esc(c.numero)}</strong> de <strong>${esc(c.cliente)}</strong> · debe ${fmt(q.debe)}. Si pagas más, el resto va a capital.`);
            autollenar(`Cuota #${q.numero} contrato ${c.numero}`, c.cliente, q.debe);
            syncDestinoPago();
            syncAplicaciones();
            return;
        }
        desactivarDestinoCuota();
        pagoUnico = [{
            tipo: 'contrato', contrato_id: c.id, modo: 'cuotas',
            cuota_ids: elegidas.map(idCuota), abono_capital: abono, monto_usd: total,
            saldo_cuotas: totalCuotas, capital: Number(c.capital || 0), interes: Number(c.interes || 0),
        }];
        syncAplicaciones();
        const nums = elegidas.map(q => '#' + q.numero).join(', ');
        const extra = abono > 0.009 ? ` y el resto ${fmt(abono)} a capital` : '';
        resumen(`pago de las cuotas <strong>${esc(nums)}</strong>${extra} del contrato <strong>${esc(c.numero)}</strong> de <strong>${esc(c.cliente)}</strong> · ${fmt(total)}`);
        autollenar(`Cuotas ${nums} contrato ${c.numero}` + (abono > 0.009 ? ' + capital' : ''), c.cliente, total);
        if (Math.abs((parseFloat($('cf-usd').value) || 0) - total) > 0.009) ponerUsd(total.toFixed(2));
    }
    function restoACapitalDesdeMonto() {
        const usd = parseFloat($('cf-usd').value) || 0;
        if (!ctVarios && !mixto && contratoElegido && ($('cf-vinculo').value || '').startsWith('contrato_cuota:')) {
            const marcada = document.querySelector('#cf-cuotas [data-cuota-id].activo');
            const debe = marcada ? Number((contratoElegido.cuotas || []).find(q => idCuota(q) === Number(marcada.dataset.cuotaId))?.debe || 0) : 0;
            if (usd > debe + 0.009) {
                if ($('cf-capital-monto')) $('cf-capital-monto').value = (Math.round((usd - debe) * 100) / 100).toFixed(2);
                aplicarCuotasMarcadas(contratoElegido, $('cf-cuotas'));
            }
            return;
        }
        if (!ctVarios && !mixto && pagoUnico.length === 1 && pagoUnico[0].modo === 'cuotas') {
            const linea = pagoUnico[0];
            const cuotas = Number(linea.saldo_cuotas || 0);
            const max = capitalMaximo(linea.capital, linea.interes, cuotas);
            const tope = Math.round((cuotas + max) * 100) / 100;
            const aplicable = Math.min(usd > 0 ? usd : cuotas, tope);
            const resto = Math.max(0, Math.round((aplicable - cuotas) * 100) / 100);
            linea.abono_capital = resto;
            linea.monto_usd = aplicable;
            if ($('cf-capital-monto')) $('cf-capital-monto').value = resto > 0.009 ? resto.toFixed(2) : '';
            syncAplicaciones();
            const nums = (linea.cuota_ids || []).length;
            if (usd > tope + 0.01) {
                resumen(`las cuotas marcadas suman <strong>${fmt(cuotas)}</strong> y el capital admite hasta <strong>${fmt(max)}</strong>. Este pago puede ser hasta <strong>${fmt(tope)}</strong>; sobran ${fmt(usd - tope)}.`);
            } else {
                resumen(`pago de ${nums} cuota(s)` + (resto > 0.009 ? ` y el resto <strong>${fmt(resto)}</strong> a capital` : '') + ` · ${fmt(aplicable)}`);
            }
            return;
        }
        const lineas = ctVarios || mixto ? ctLineas : [];
        if (!lineas.length) return;
        const cubierto = sumaLineas(mixto ? cobLineas.concat(ctLineas) : ctLineas);
        let resto = Math.round((usd - cubierto) * 100) / 100;
        if (resto <= 0.009) return;
        for (let i = 0; i < lineas.length && resto > 0.009; i++) {
            const linea = lineas[i];
            if (linea.modo !== 'cuotas' && linea.modo !== 'capital') continue;
            const cuotas = linea.modo === 'cuotas' ? saldoCuotasLinea(linea) : 0;
            const max = capitalMaxLinea(linea);
            const cabe = Math.min(resto, Math.max(0, max - Number(linea.abono_capital || 0)));
            if (cabe <= 0.009) continue;
            linea.abono_capital = Math.round((Number(linea.abono_capital || 0) + cabe) * 100) / 100;
            linea.modo = cuotas > 0.009 ? 'cuotas' : 'capital';
            linea.saldo = Math.round((cuotas + linea.abono_capital) * 100) / 100;
            linea.monto_usd = linea.saldo;
            resto = Math.round((resto - cabe) * 100) / 100;
        }
        if (mixto) pintarMixto(); else pintarCtReparto();
    }
    $('cf-capital-monto')?.addEventListener('input', () => {
        if (!contratoElegido || !$('cf-cuotas')) return;
        aplicarCuotasMarcadas(contratoElegido, $('cf-cuotas'));
    });
    function elegirContratoCompleto(c, caja, o) {
        if ($('cf-capital-monto')) $('cf-capital-monto').value = '';
        if ($('cf-capital-extra')) $('cf-capital-extra').style.display = 'none';
        caja.querySelectorAll('.cf-opcion').forEach(x => x.classList.remove('activo'));
        o.classList.add('activo');
        desactivarDestinoCuota();
        $('cf-vinculo').value = 'pago_reparto:0';
        $('cf-extra-pago').style.display = '';
        pagoUnico = [{ tipo: 'contrato', contrato_id: c.id, modo: 'completo', monto_usd: Number(c.saldo_completo || 0) }];
        syncAplicaciones();
        resumen(`pago <strong>completo</strong> del contrato <strong>${esc(c.numero)}</strong> de <strong>${esc(c.cliente)}</strong> · pendiente ${fmt(c.saldo_completo)}`);
        autollenar(`Pago completo contrato ${c.numero}`, c.cliente, c.saldo_completo);
        ponerUsd(Number(c.saldo_completo || 0).toFixed(2));
    }
    $('cf-buscar-contrato').addEventListener('input', pintarContratos);

    // Un mismo ingreso se puede repartir: $50 a una factura/contrato y $100 a otra.
    function syncAplicaciones() {
        const caja = $('cf-aplicaciones');
        const filas = mixto ? cobLineas.concat(ctLineas) : (cobVarias ? cobLineas : (ctVarios ? ctLineas : pagoUnico));
        caja.innerHTML = filas.map((f, i) => {
            const campos = f.tipo === 'factura'
                ? `<input type="hidden" name="aplicaciones[${i}][tipo]" value="factura">
                   <input type="hidden" name="aplicaciones[${i}][sede]" value="${esc(f.sede)}">
                   <input type="hidden" name="aplicaciones[${i}][doc]" value="${esc(f.doc)}">`
                : `<input type="hidden" name="aplicaciones[${i}][tipo]" value="contrato">
                   <input type="hidden" name="aplicaciones[${i}][contrato_id]" value="${f.contrato_id}">
                   <input type="hidden" name="aplicaciones[${i}][modo]" value="${esc(f.modo || 'abono')}">`
                   + ((f.cuota_ids || []).map((id, j) => `<input type="hidden" name="aplicaciones[${i}][cuota_ids][${j}]" value="${Number(id)}">`).join(''))
                   + (Number(f.abono_capital || 0) > 0.009 ? `<input type="hidden" name="aplicaciones[${i}][abono_capital]" value="${Number(f.abono_capital).toFixed(2)}">` : '');
            return campos + `<input type="hidden" name="aplicaciones[${i}][monto_usd]" value="${Number(f.monto_usd || 0).toFixed(2)}">`;
        }).join('');
        if (filas.length) $('cf-vinculo').value = 'pago_reparto:0';
    }
    function sumaLineas(lineas) {
        return Math.round(lineas.reduce((s, f) => s + (parseFloat(f.monto_usd) || 0), 0) * 100) / 100;
    }
    function estadoRepartoDeuda(idEstado, lineas, etiqueta) {
        const total = parseFloat($('cf-usd').value) || 0;
        const suma = sumaLineas(lineas);
        const cuadra = total > 0 && Math.abs(suma - total) < 0.01;
        const e = $(idEstado);
        if (!e) return;
        e.textContent = lineas.length
            ? `Aplicado ${fmt(suma)} de ${fmt(total)}` + (cuadra ? ' ✓' : (suma > total ? ' · sobra ' + fmt(suma - total) : ' · falta ' + fmt(total - suma)))
            : 'Elige ' + etiqueta + ' y pon cuánto va a cada uno.';
        e.style.color = cuadra ? '#059669' : '#64748b';
        if (lineas.length) {
            resumen(`<strong>pago repartido</strong>: ${lineas.map(f => esc(f.etiqueta) + ' ' + fmt(f.monto_usd)).join(' · ')}`);
        }
    }
    function pintarCobReparto() {
        const tb = $('cf-cob-filas');
        tb.innerHTML = cobLineas.map((f, i) => `<tr>
            <td>${esc(f.numero)}</td><td>${esc(f.cliente)}</td>
            <td style="text-align:right;">${fmt(f.saldo)}</td>
            <td style="text-align:right;"><input type="number" step="0.01" min="0" class="cf-input" style="width:110px;text-align:right;" value="${f.monto_usd}" data-i="${i}"></td>
            <td><button type="button" class="cf-acc cf-acc-borrar" data-quitar="${i}">×</button></td>
        </tr>`).join('');
        tb.querySelectorAll('input').forEach(inp => inp.addEventListener('input', () => {
            cobLineas[Number(inp.dataset.i)].monto_usd = parseFloat(inp.value) || 0;
            syncAplicaciones();
            estadoRepartoDeuda('cf-cob-estado', cobLineas, 'facturas');
        }));
        tb.querySelectorAll('[data-quitar]').forEach(btn => btn.addEventListener('click', () => {
            cobLineas.splice(Number(btn.dataset.quitar), 1);
            pintarCobReparto();
        }));
        syncAplicaciones();
        estadoRepartoDeuda('cf-cob-estado', cobLineas, 'facturas');
        if (mixto) pintarMixto();
    }
    function sugerirMonto(saldo, lineas) {
        const debe = Number(saldo || 0);
        const total = parseFloat($('cf-usd').value) || 0;
        if (!mixto || !(total > 0)) return debe;
        const resto = Math.round((total - sumaLineas(lineas)) * 100) / 100;
        return resto > 0.009 ? Math.min(debe, resto) : debe;
    }
    function agregarFacturaReparto(f) {
        if (cobLineas.some(x => x.sede === f.sede && x.doc === f.doc)) return;
        cobLineas.push({
            tipo: 'factura', sede: f.sede, doc: f.doc, numero: f.numero, cliente: f.cliente,
            saldo: f.saldo, monto_usd: sugerirMonto(f.saldo, cobLineas.concat(ctLineas)), etiqueta: f.numero,
        });
        if (!$('cf-contraparte').value) $('cf-contraparte').value = f.cliente;
        if (!$('cf-concepto').value) $('cf-concepto').value = 'Abono facturas';
        pintarCobReparto();
        const lineas = mixto ? cobLineas.concat(ctLineas) : cobLineas;
        if (!(parseFloat($('cf-usd').value) > 0)) ponerUsd(sumaLineas(lineas).toFixed(2));
    }
    function saldoCuotasLinea(linea) {
        const ids = linea.cuota_ids || [];
        return Math.round((linea.cuotas || []).filter(q => ids.includes(idCuota(q))).reduce((s, q) => s + Number(q.debe || 0), 0) * 100) / 100;
    }
    function capitalMaxLinea(f) {
        return capitalMaximo(f.capital, f.interes, (f.cuota_ids || []).length ? saldoCuotasLinea(f) : 0);
    }
    function htmlCuotasLinea(f, i) {
        const cuotas = (f.cuotas || []).length ? `<div style="margin-top:6px;">${f.cuotas.map(q => {
            const on = (f.cuota_ids || []).includes(idCuota(q));
            return `<label style="display:inline-flex;align-items:center;gap:4px;margin:2px 8px 2px 0;font-size:.78rem;cursor:pointer;">
                <input type="checkbox" data-ct="${i}" data-cuota="${idCuota(q)}" ${on ? 'checked' : ''} ${f.modo === 'completo' ? 'disabled' : ''}>
                #${q.numero} ${fmt(q.debe)}
            </label>`;
        }).join('')}</div>` : '';
        if (!(Number(f.capital || 0) > 0.009) || f.modo === 'completo') return cuotas;
        const max = capitalMaxLinea(f);
        return cuotas + `<label style="display:flex;align-items:center;gap:6px;margin-top:6px;font-size:.78rem;">
            Abono a capital
            <input type="number" step="0.01" min="0" max="${max.toFixed(2)}" class="cf-input" style="width:100px;text-align:right;" value="${Number(f.abono_capital || 0) > 0 ? Number(f.abono_capital).toFixed(2) : ''}" data-capital="${i}" placeholder="0.00" ${max <= 0.009 ? 'disabled' : ''}>
            <span class="muted">máx ${fmt(max)}</span>
        </label>`;
    }
    function aplicarCapitalLinea(linea, valor) {
        const max = capitalMaxLinea(linea);
        linea.abono_capital = Math.min(max, Math.max(0, Math.round((parseFloat(valor) || 0) * 100) / 100));
        const cuotas = saldoCuotasLinea(linea);
        if ((linea.cuota_ids || []).length) {
            linea.modo = 'cuotas';
            linea.saldo = Math.round((cuotas + linea.abono_capital) * 100) / 100;
        } else if (linea.abono_capital > 0.009) {
            linea.modo = 'capital';
            linea.saldo = linea.abono_capital;
        } else {
            linea.modo = 'abono';
            linea.saldo = Number(linea.saldo_completo || linea.saldo);
        }
        linea.monto_usd = linea.saldo;
    }
    function pintarCtReparto() {
        const tb = $('cf-ct-filas');
        tb.innerHTML = ctLineas.map((f, i) => `<tr>
            <td>${esc(f.numero)}${htmlCuotasLinea(f, i)}</td><td>${esc(f.cliente)}</td>
            <td style="text-align:right;">${fmt(f.saldo)}</td>
            <td style="text-align:right;">
                <input type="number" step="0.01" min="0" class="cf-input" style="width:110px;text-align:right;" value="${f.monto_usd}" data-i="${i}">
                <button type="button" class="cf-acc" data-completo="${i}" title="Pagar el contrato completo">Completo</button>
            </td>
            <td><button type="button" class="cf-acc cf-acc-borrar" data-quitar="${i}">×</button></td>
        </tr>`).join('');
        tb.querySelectorAll('input[data-i]').forEach(inp => inp.addEventListener('input', () => {
            const linea = ctLineas[Number(inp.dataset.i)];
            linea.monto_usd = parseFloat(inp.value) || 0;
            if (linea.modo === 'capital') {
                linea.abono_capital = linea.monto_usd;
                linea.saldo = linea.monto_usd;
            } else if (linea.modo === 'cuotas') {
                const cuotas = saldoCuotasLinea(linea);
                const resto = Math.max(0, Math.round((linea.monto_usd - cuotas) * 100) / 100);
                linea.abono_capital = Math.min(capitalMaxLinea(linea), resto);
                const cap = document.querySelector(`#cf-ct-filas input[data-capital="${inp.dataset.i}"]`);
                if (cap) cap.value = linea.abono_capital > 0.009 ? linea.abono_capital.toFixed(2) : '';
            } else if (linea.modo !== 'cuotas') {
                linea.modo = Math.abs(linea.monto_usd - linea.saldo) < 0.01 ? 'completo' : 'abono';
            }
            if (!mixto) ponerUsd(sumaLineas(ctLineas).toFixed(2));
            syncAplicaciones();
            estadoRepartoDeuda('cf-ct-estado', ctLineas, 'contratos');
        }));
        tb.querySelectorAll('input[data-cuota]').forEach(chk => chk.addEventListener('change', () => {
            const linea = ctLineas[Number(chk.dataset.ct)];
            const id = Number(chk.dataset.cuota);
            const ids = new Set(linea.cuota_ids || []);
            if (chk.checked) ids.add(id); else ids.delete(id);
            linea.cuota_ids = [...ids];
            aplicarCapitalLinea(linea, linea.abono_capital || 0);
            ponerUsd(sumaLineas(mixto ? cobLineas.concat(ctLineas) : ctLineas).toFixed(2));
            pintarCtReparto();
        }));
        tb.querySelectorAll('input[data-capital]').forEach(inp => inp.addEventListener('change', () => {
            const linea = ctLineas[Number(inp.dataset.capital)];
            aplicarCapitalLinea(linea, inp.value);
            ponerUsd(sumaLineas(mixto ? cobLineas.concat(ctLineas) : ctLineas).toFixed(2));
            pintarCtReparto();
        }));
        tb.querySelectorAll('[data-completo]').forEach(btn => btn.addEventListener('click', () => {
            const linea = ctLineas[Number(btn.dataset.completo)];
            linea.abono_capital = 0;
            linea.monto_usd = linea.saldo_completo;
            linea.saldo = linea.saldo_completo;
            linea.modo = 'completo';
            ponerUsd(sumaLineas(ctLineas).toFixed(2));
            pintarCtReparto();
        }));
        tb.querySelectorAll('[data-quitar]').forEach(btn => btn.addEventListener('click', () => {
            ctLineas.splice(Number(btn.dataset.quitar), 1);
            if (ctLineas.length) ponerUsd(sumaLineas(ctLineas).toFixed(2));
            pintarCtReparto();
        }));
        syncAplicaciones();
        estadoRepartoDeuda('cf-ct-estado', ctLineas, 'contratos');
        const conceptoActual = $('cf-concepto').value.trim();
        if (ctVarios && !mixto && ctLineas.length && (!conceptoActual || conceptoActual === 'Pago contratos' || /^Cuotas contratos?\b/.test(conceptoActual))) {
            $('cf-concepto').value = ctLineas.length === 1
                ? `Cuotas contrato ${ctLineas[0].numero}`
                : `Cuotas contratos ${ctLineas.map(f => f.numero).join(', ')}`;
        }
        $('cf-extra-pago').style.display = ctLineas.length ? '' : 'none';
        if (mixto) pintarMixto();
    }
    function agregarContratoReparto(c) {
        if (ctLineas.some(x => Number(x.contrato_id) === Number(c.id))) return;
        const cuotaIds = (c.cuotas || []).map(idCuota).filter(Boolean);
        const saldoCuotas = Math.round((c.cuotas || []).reduce((s, q) => s + Number(q.debe || 0), 0) * 100) / 100;
        const saldoCompleto = Number(c.saldo_completo || 0);
        const usaCuotas = cuotaIds.length > 0;
        const saldo = usaCuotas ? saldoCuotas : saldoCompleto;
        const monto = sugerirMonto(saldo, cobLineas.concat(ctLineas));
        ctLineas.push({
            tipo: 'contrato', contrato_id: c.id, numero: c.numero, cliente: c.cliente,
            cuotas: c.cuotas || [], cuota_ids: usaCuotas ? cuotaIds : [],
            capital: Number(c.capital || 0), interes: Number(c.interes || 0), abono_capital: 0,
            saldo, saldo_completo: saldoCompleto, monto_usd: monto,
            modo: usaCuotas ? 'cuotas' : (Math.abs(monto - saldoCompleto) < 0.01 ? 'completo' : 'abono'),
            etiqueta: c.numero,
        });
        if (!$('cf-contraparte').value) $('cf-contraparte').value = c.cliente;
        if (!$('cf-concepto').value) $('cf-concepto').value = 'Pago contratos';
        pintarCtReparto();
        const lineas = mixto ? cobLineas.concat(ctLineas) : ctLineas;
        if (mixto) {
            if (!(parseFloat($('cf-usd').value) > 0)) ponerUsd(sumaLineas(lineas).toFixed(2));
        } else {
            ponerUsd(sumaLineas(lineas).toFixed(2));
            estadoRepartoDeuda('cf-ct-estado', ctLineas, 'contratos');
        }
    }
    function pintarMixto() {
        const lineas = cobLineas.concat(ctLineas);
        const tb = $('cf-mix-filas');
        tb.innerHTML = lineas.map((f, i) => `<tr>
            <td>${f.tipo === 'factura' ? 'Cobranza' : 'Contrato'}</td>
            <td>${esc(f.numero)}${f.tipo === 'contrato' ? htmlCuotasLinea(f, ctLineas.indexOf(f)) : ''}</td>
            <td>${esc(f.cliente)}</td>
            <td style="text-align:right;">${fmt(f.saldo)}</td>
            <td style="text-align:right;">
                <input type="number" step="0.01" min="0" class="cf-input" style="width:110px;text-align:right;" value="${f.monto_usd}" data-mix="${i}">
                ${f.tipo === 'contrato' ? `<button type="button" class="cf-acc" data-mix-completo="${i}" title="Pagar el contrato completo">Completo</button>` : ''}
            </td>
            <td><button type="button" class="cf-acc cf-acc-borrar" data-mix-quitar="${i}">×</button></td>
        </tr>`).join('');
        tb.querySelectorAll('[data-mix]').forEach(inp => inp.addEventListener('input', () => {
            const f = lineas[Number(inp.dataset.mix)];
            f.monto_usd = parseFloat(inp.value) || 0;
            if (f.tipo === 'contrato' && f.modo === 'capital') {
                f.abono_capital = f.monto_usd;
                f.saldo = f.monto_usd;
            } else if (f.tipo === 'contrato' && f.modo === 'cuotas') {
                const cuotas = saldoCuotasLinea(f);
                f.abono_capital = Math.min(capitalMaxLinea(f), Math.max(0, Math.round((f.monto_usd - cuotas) * 100) / 100));
            } else if (f.tipo === 'contrato' && f.modo !== 'cuotas') f.modo = Math.abs(f.monto_usd - f.saldo) < 0.01 ? 'completo' : 'abono';
            syncAplicaciones();
            estadoRepartoDeuda('cf-mix-estado', cobLineas.concat(ctLineas), 'facturas o contratos');
        }));
        tb.querySelectorAll('input[data-cuota]').forEach(chk => chk.addEventListener('change', () => {
            const linea = ctLineas[Number(chk.dataset.ct)];
            if (!linea) return;
            const id = Number(chk.dataset.cuota);
            const ids = new Set(linea.cuota_ids || []);
            if (chk.checked) ids.add(id); else ids.delete(id);
            linea.cuota_ids = [...ids];
            aplicarCapitalLinea(linea, linea.abono_capital || 0);
            ponerUsd(sumaLineas(cobLineas.concat(ctLineas)).toFixed(2));
            pintarMixto();
        }));
        tb.querySelectorAll('input[data-capital]').forEach(inp => inp.addEventListener('change', () => {
            const linea = ctLineas[Number(inp.dataset.capital)];
            if (!linea) return;
            aplicarCapitalLinea(linea, inp.value);
            ponerUsd(sumaLineas(cobLineas.concat(ctLineas)).toFixed(2));
            pintarMixto();
        }));
        tb.querySelectorAll('[data-mix-completo]').forEach(btn => btn.addEventListener('click', () => {
            const f = lineas[Number(btn.dataset.mixCompleto)];
            if (!f || f.tipo !== 'contrato') return;
            f.monto_usd = f.saldo_completo || f.saldo;
            f.saldo = f.saldo_completo || f.saldo;
            f.modo = 'completo';
            pintarMixto();
            if (!(parseFloat($('cf-usd').value) > 0)) ponerUsd(sumaLineas(cobLineas.concat(ctLineas)).toFixed(2));
        }));
        tb.querySelectorAll('[data-mix-quitar]').forEach(btn => btn.addEventListener('click', () => {
            const f = lineas[Number(btn.dataset.mixQuitar)];
            if (f.tipo === 'factura') {
                const i = cobLineas.indexOf(f);
                if (i >= 0) cobLineas.splice(i, 1);
            } else {
                const i = ctLineas.indexOf(f);
                if (i >= 0) ctLineas.splice(i, 1);
            }
            pintarMixto();
        }));
        syncAplicaciones();
        estadoRepartoDeuda('cf-mix-estado', lineas, 'facturas o contratos');
        if (ctLineas.length) $('cf-extra-pago').style.display = '';
    }
    async function buscarFacturasMixto() {
        const q = $('cf-mix-buscar-factura').value.trim();
        const caja = $('cf-mix-facturas');
        if (q.length < 2) { caja.innerHTML = '<div class="cf-vacio">Escribe al menos 2 letras del cliente o el número de factura.</div>'; return; }
        caja.innerHTML = '<div class="cf-vacio">Buscando…</div>';
        try {
            const r = await fetch(urlFacturas + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } });
            const d = await r.json();
            if (!d.facturas.length) { caja.innerHTML = '<div class="cf-vacio">No hay facturas con deuda que coincidan.</div>'; return; }
            caja.innerHTML = '';
            d.facturas.forEach(f => {
                const el = document.createElement('div');
                el.className = 'cf-opcion';
                el.innerHTML = `<div><strong>${esc(f.cliente)}</strong> <span class="muted">${esc(f.codigo)}</span>
                    <small>${esc(f.numero)} · ${esc(f.sede)} · debe ${fmt(f.saldo)}</small></div>
                    <div class="cf-debe">debe ${fmt(f.saldo)}</div>`;
                el.addEventListener('click', () => agregarFacturaReparto(f));
                caja.appendChild(el);
            });
        } catch (e) { caja.innerHTML = '<div class="cf-vacio">No se pudo buscar. Intenta de nuevo.</div>'; }
    }
    function pintarContratosMixto() {
        const q = $('cf-mix-buscar-contrato').value.trim();
        const caja = $('cf-mix-contratos');
        const lista = contratos.filter(c => coincideContrato(c, q)).slice(0, 40);
        if (!contratos.length) { caja.innerHTML = '<div class="cf-vacio">No hay contratos con capital o cuotas por cobrar.</div>'; return; }
        caja.innerHTML = lista.length ? '' : '<div class="cf-vacio">Ningún contrato coincide.</div>';
        lista.forEach(c => {
            const pendiente = Number(c.saldo_completo || c.capital || 0);
            const el = document.createElement('div');
            el.className = 'cf-opcion';
            el.innerHTML = `<div><strong>${esc(c.numero)}</strong> · ${esc(c.cliente)}<small>completo ${fmt(pendiente)}</small></div><div class="cf-debe">${fmt(pendiente)}</div>`;
            el.addEventListener('click', () => agregarContratoReparto(c));
            caja.appendChild(el);
        });
    }
    function modoMixto(on) {
        mixto = on;
        cobVarias = false;
        ctVarios = false;
        pagoUnico = [];
        limpiarSeleccion();
        ['cf-cob-una', 'cf-ct-uno'].forEach(id => $(id)?.classList.toggle('activo', !on));
        ['cf-cob-varias', 'cf-ct-varios'].forEach(id => $(id)?.classList.remove('activo'));
        ['cf-cob-mixto', 'cf-ct-mixto'].forEach(id => $(id)?.classList.toggle('activo', on));
        $('cf-mixto').style.display = on && estado.tipo === 'ingreso' ? '' : 'none';
        document.querySelectorAll('.cf-cob-simple, .cf-ct-simple').forEach(b => { b.style.display = on ? 'none' : ''; });
        if (!on) {
            cobLineas.length = 0;
            ctLineas.length = 0;
            sincronizar();
        } else {
            pintarContratosMixto();
            pintarMixto();
        }
        syncAplicaciones();
    }
    function modoCobranzaVarias(on) {
        cobVarias = on;
        pagoUnico = [];
        limpiarSeleccion();
        $('cf-cob-una').classList.toggle('activo', !on);
        $('cf-cob-varias').classList.toggle('activo', on);
        $('cf-cob-reparto').style.display = on ? '' : 'none';
        if (!on) { cobLineas.length = 0; $('cf-cob-filas').innerHTML = ''; }
        else pintarCobReparto();
        syncAplicaciones();
    }
    function modoContratosVarios(on) {
        ctVarios = on;
        pagoUnico = [];
        limpiarSeleccion();
        $('cf-ct-uno').classList.toggle('activo', !on);
        $('cf-ct-varios').classList.toggle('activo', on);
        $('cf-ct-reparto').style.display = on ? '' : 'none';
        $('cf-cuotas-wrap').style.display = 'none';
        if (!on) { ctLineas.length = 0; $('cf-ct-filas').innerHTML = ''; }
        else {
            if (!ctLineas.length) {
                $('cf-usd').value = '';
                $('cf-bs').value = '';
                $('cf-concepto').value = '';
            }
            pintarContratos();
            pintarCtReparto();
        }
        syncAplicaciones();
    }
    $('cf-cob-una').addEventListener('click', () => { if (mixto) modoMixto(false); modoCobranzaVarias(false); });
    $('cf-cob-varias').addEventListener('click', () => { if (mixto) modoMixto(false); modoCobranzaVarias(true); });
    $('cf-cob-mixto').addEventListener('click', () => modoMixto(true));
    $('cf-ct-uno').addEventListener('click', () => { if (mixto) modoMixto(false); modoContratosVarios(false); });
    $('cf-ct-varios').addEventListener('click', () => { if (mixto) modoMixto(false); modoContratosVarios(true); });
    $('cf-ct-mixto').addEventListener('click', () => modoMixto(true));
    $('cf-mix-buscar-factura').addEventListener('input', () => { clearTimeout(temporizador); temporizador = setTimeout(buscarFacturasMixto, 300); });
    $('cf-mix-buscar-contrato').addEventListener('input', pintarContratosMixto);
    ['cf-usd', 'cf-bs', 'cf-tasa'].forEach(id => $(id).addEventListener('input', () => {
        if (cobVarias) estadoRepartoDeuda('cf-cob-estado', cobLineas, 'facturas');
        if (ctVarios) estadoRepartoDeuda('cf-ct-estado', ctLineas, 'contratos');
        if (mixto) estadoRepartoDeuda('cf-mix-estado', cobLineas.concat(ctLineas), 'facturas o contratos');
        if (id === 'cf-usd') restoACapitalDesdeMonto();
    }));

    // Patrimonial: propiedad → alquiler / reserva / otro ingreso o gasto
    function cfMostrarComision(monto, etiqueta) {
        const box = $('cf-comision-box');
        const m = Math.round((Number(monto) || 0) * 100) / 100;
        if (!box) return;
        if (m < 0.01) {
            cfOcultarComision();
            return;
        }
        box.style.display = '';
        $('cf-comision-monto').disabled = false;
        $('cf-comision-pendiente').disabled = false;
        $('cf-comision-pagada').disabled = false;
        $('cf-comision-monto').value = m.toFixed(2);
        $('cf-comision-info').innerHTML = `Se refleja en Patrimonial: <strong>${fmt(m)}</strong> · ${esc(etiqueta || '')}`;
        $('cf-comision-pendiente').checked = true;
    }
    function cfOcultarComision() {
        const box = $('cf-comision-box');
        if (!box) return;
        box.style.display = 'none';
        $('cf-comision-monto').value = '';
        $('cf-comision-monto').disabled = true;
        $('cf-comision-pendiente').disabled = true;
        $('cf-comision-pagada').disabled = true;
        $('cf-comision-pendiente').checked = true;
    }
    function cfPintarComisionesEgreso() {
        const caja = $('cf-comisiones-lista');
        const wrap = $('cf-comisiones-egreso');
        if (!caja || !wrap) return;
        // Solo en Egreso → apartado General se ven las comisiones por pagar.
        const ver = estado.tipo === 'egreso' && estado.ambito === 'general' && comisionesPendientes.length > 0;
        if (!ver) {
            wrap.style.display = 'none';
            caja.innerHTML = '';
            document.querySelectorAll('#cf-comisiones-lista input[type=checkbox]').forEach(cb => { cb.checked = false; });
            return;
        }
        wrap.style.display = '';
        caja.innerHTML = comisionesPendientes.map(c => `
            <label class="cf-opcion" style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;">
                <input type="checkbox" name="comisiones_pendientes[]" value="${c.id}" data-monto="${c.monto}" style="margin-top:3px;" onchange="cfComisionesSumar()">
                <span style="flex:1;">
                    <strong>${esc(c.descripcion)}</strong>
                    <small>${esc(c.propiedad)}${c.fecha ? ' · '+esc(c.fecha) : ''}</small>
                </span>
                <span class="cf-debe">${fmt(c.monto)}</span>
            </label>`).join('');
        cfComisionesSumar();
    }
    window.cfComisionesTodas = function (on) {
        document.querySelectorAll('#cf-comisiones-lista input[type=checkbox]').forEach(cb => { cb.checked = !!on; });
        cfComisionesSumar();
    };
    window.cfComisionesSumar = function () {
        let total = 0;
        document.querySelectorAll('#cf-comisiones-lista input[type=checkbox]:checked').forEach(cb => {
            total += parseFloat(cb.dataset.monto) || 0;
        });
        total = Math.round(total * 100) / 100;
        const info = $('cf-comisiones-total');
        if (info) {
            info.innerHTML = total > 0
                ? `Total seleccionado: <strong>${fmt(total)}</strong> — se completa el monto USD del egreso.`
                : 'Selecciona las que vas a pagar; el monto USD se completa solo.';
        }
        if (total > 0 && estado.tipo === 'egreso') {
            const usd = $('cf-usd');
            if (usd) {
                usd.value = total.toFixed(2);
                usd.dispatchEvent(new Event('input', { bubbles: true }));
            }
            if (!$('cf-concepto').value) {
                $('cf-concepto').value = 'Pago de comisiones pendientes';
            }
            if (!$('cf-tipo-gasto').value && typeof setTipoGasto === 'function') {
                // dejar que el usuario elija tipo de gasto
            }
        }
    };

    function pintarPropiedad() {
        limpiarSeleccion();
        cfOcultarComision();
        const p = propiedades.find(x => String(x.id) === $('cf-propiedad').value);
        $('cf-prop-opciones').style.display = p ? '' : 'none';
        if (!p) return;
        const caja = $('cf-prop-lista');
        caja.innerHTML = '';
        const agregar = (html, alElegir) => {
            const o = document.createElement('div');
            o.className = 'cf-opcion';
            o.innerHTML = html;
            o.addEventListener('click', () => { limpiarSeleccion(); o.classList.add('activo'); alElegir(); });
            caja.appendChild(o);
        };
        if (estado.tipo === 'ingreso') {
            p.alquileres.forEach(a => agregar(
                `<div><strong>Alquiler ${esc(a.periodo)}</strong> · ${esc(a.inquilino || '')}<small>vence ${esc(a.vence || '—')} · ${esc(a.estado)}${a.comision > 0 ? ' · comisión '+fmt(a.comision) : ''}</small></div><div class="cf-debe">debe ${fmt(a.debe)}</div>`,
                () => {
                    $('cf-vinculo').value = a.valor;
                    $('cf-extra-pago').style.display = '';
                    desactivarDestinoCuota();
                    resumen(`pago del <strong>alquiler ${esc(a.periodo)}</strong> de <strong>${esc(p.nombre)}</strong> (${esc(a.inquilino || '')}) · debe ${fmt(a.debe)}`);
                    autollenar(`Alquiler ${a.periodo} · ${p.nombre}`, a.inquilino, a.debe);
                    cfMostrarComision(a.comision || 0, `Alquiler ${a.periodo} · ${p.nombre}`);
                }));
            p.reservas.forEach(r => agregar(
                `<div><strong>Reserva</strong> · ${esc(r.cliente)}<small>${esc(r.fechas)}${r.comision > 0 ? ' · comisión '+fmt(r.comision) : ''}</small></div><div class="cf-debe">debe ${fmt(r.debe)}</div>`,
                () => {
                    $('cf-vinculo').value = r.valor;
                    $('cf-extra-pago').style.display = '';
                    desactivarDestinoCuota();
                    resumen(`pago de la <strong>reserva</strong> de <strong>${esc(r.cliente)}</strong> en <strong>${esc(p.nombre)}</strong> (${esc(r.fechas)}) · debe ${fmt(r.debe)}`);
                    autollenar(`Reserva ${p.nombre} · ${r.cliente}`, r.cliente, r.debe);
                    cfMostrarComision(r.comision || 0, `Reserva · ${r.cliente}`);
                }));
        }
        const grupo = estado.tipo === 'ingreso' ? 'ingreso' : 'gasto';
        if (estado.tipo === 'ingreso') {
            agregar(`<div><strong>Nueva reserva temporal</strong><small>Desde y hasta, precio por noche: se crea en Patrimonial y este ingreso queda como su pago</small></div>`, () => {
                $('cf-vinculo').value = 'pat_reserva_nueva:' + p.id;
                propiedadReserva = p;
                mostrarReservaNueva(true);
                $('cf-extra-pago').style.display = '';
                desactivarDestinoCuota();
                pintarReservaNueva();
                const comRes = parseFloat(($('cf-res-comision') || {}).value) || 0;
                cfMostrarComision(comRes, `Nueva reserva · ${p.nombre}`);
            });
        }
        agregar(`<div><strong>${grupo === 'ingreso' ? 'Otro ingreso' : 'Gasto'} de la propiedad</strong><small>${grupo === 'ingreso' ? 'Depósito u otro ingreso' : 'Mantenimiento, servicios, condominio…'}: va al balance de Patrimonial</small></div>`, () => {
            $('cf-vinculo').value = 'pat_propiedad:' + p.id;
            const sel = $('cf-prop-categoria');
            // Alquiler y reserva tienen su propia opción arriba.
            const lista = categorias[grupo].filter(c => !['Alquiler', 'Reserva temporal'].includes(c));
            sel.innerHTML = lista.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('');
            sel.disabled = false;
            $('cf-prop-categoria-label').textContent = grupo === 'ingreso' ? 'Tipo de ingreso' : 'Tipo de gasto';
            $('cf-prop-categoria-wrap').style.display = '';
            const pintar = () => resumen(`<strong>${grupo === 'ingreso' ? 'ingreso' : 'gasto'}</strong> de <strong>${esc(p.nombre)}</strong>: ${esc(sel.value)}`);
            sel.onchange = pintar;
            pintar();
        });
        if (estado.tipo === 'ingreso' && !p.alquileres.length && !p.reservas.length) {
            caja.insertAdjacentHTML('afterbegin', '<div class="cf-vacio">Esta propiedad no tiene alquileres ni reservas por cobrar.</div>');
        }
    }
    $('cf-propiedad').addEventListener('change', pintarPropiedad);

    // Reparto: un gasto (o ingreso) dividido entre varias propiedades.
    let repartiendo = false;
    let nReparto = 0;
    const opcionesPropiedad = propiedades.map(p => `<option value="${p.id}">${esc(p.nombre)}${p.codigo ? ' (' + esc(p.codigo) + ')' : ''}</option>`).join('');
    const opcionesCategoria = () => categorias[estado.tipo === 'ingreso' ? 'ingreso' : 'gasto'].map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('');
    window.cfRepartoFila = function (monto) {
        const i = nReparto++;
        const tr = document.createElement('tr');
        tr.innerHTML = `<td><select name="reparto[${i}][propiedad_id]" class="cf-input" required><option value="">Elige…</option>${opcionesPropiedad}</select></td>
            <td><select name="reparto[${i}][categoria]" class="cf-input cf-reparto-cat">${opcionesCategoria()}</select></td>
            <td style="text-align:right;"><input type="number" step="0.01" min="0" name="reparto[${i}][monto_usd]" class="cf-input cf-reparto-monto" style="width:120px;text-align:right;" value="${monto ?? ''}"></td>
            <td><button type="button" class="cf-acc cf-acc-borrar" onclick="this.closest('tr').remove(); cfRepartoEstado();">×</button></td>`;
        $('cf-reparto-filas').appendChild(tr);
        tr.querySelectorAll('select, input').forEach(el => el.addEventListener('input', cfRepartoEstado));
        tr.querySelectorAll('select').forEach(el => el.addEventListener('change', cfRepartoEstado));
        cfRepartoEstado();
    };
    window.cfRepartoIguales = function () {
        const montos = [...document.querySelectorAll('.cf-reparto-monto')];
        const total = costoReparacion() || parseFloat($('cf-usd').value) || 0;
        if (!montos.length || total <= 0) return;
        const parte = Math.floor(total / montos.length * 100) / 100;
        montos.forEach((el, i) => { el.value = (i === montos.length - 1 ? total - parte * (montos.length - 1) : parte).toFixed(2); });
        cfRepartoEstado();
    };
    function sumaReparto() {
        return [...document.querySelectorAll('.cf-reparto-monto')].reduce((s, el) => s + (parseFloat(el.value) || 0), 0);
    }
    window.cfRepartoEstado = function () {
        if (!repartiendo) return;
        const total = costoReparacion() || parseFloat($('cf-usd').value) || 0;
        const suma = sumaReparto();
        const cuadra = total > 0 && Math.abs(suma - total) < 0.01;
        const e = $('cf-reparto-estado');
        e.textContent = `Repartido ${fmt(suma)} de ${fmt(total)}` + (cuadra ? ' ✓' : (suma > total ? ' · sobra ' + fmt(suma - total) : ' · falta ' + fmt(total - suma)));
        e.style.color = cuadra ? '#059669' : '#dc2626';
        const filas = [...$('cf-reparto-filas').querySelectorAll('tr')].map(tr => {
            const sel = tr.querySelector('select');
            const nombre = sel.value ? sel.options[sel.selectedIndex].text : '¿propiedad?';
            return `${esc(nombre)} ${fmt(tr.querySelector('.cf-reparto-monto').value)}`;
        });
        resumen(`<strong>${estado.tipo === 'ingreso' ? 'ingreso' : 'gasto'} repartido</strong> entre ${filas.length} propiedad(es): ${filas.join(' · ')}`);
    };
    function modoReparto(on) {
        repartiendo = on;
        limpiarSeleccion();
        $('cf-modo-una').classList.toggle('activo', !on);
        $('cf-modo-reparto').classList.toggle('activo', on);
        $('cf-reparto').style.display = on ? '' : 'none';
        $('cf-una-propiedad').style.display = on ? 'none' : '';
        $('cf-prop-opciones').style.display = on || !$('cf-propiedad').value ? 'none' : '';
        $('cf-reparto-filas').querySelectorAll('select, input').forEach(el => { el.disabled = !on; });
        $('cf-reparto-tipo-th').textContent = estado.tipo === 'ingreso' ? 'Tipo de ingreso' : 'Tipo de gasto';
        document.querySelectorAll('.cf-reparto-cat').forEach(sel => {
            const previo = sel.value;
            sel.innerHTML = opcionesCategoria();
            if ([...sel.options].some(o => o.value === previo)) sel.value = previo;
        });
        if (on) {
            $('cf-vinculo').value = 'pat_reparto:0';
            if (!$('cf-reparto-filas').children.length) { cfRepartoFila(); cfRepartoFila(); }
            cfRepartoEstado();
        } else if ($('cf-propiedad').value) {
            pintarPropiedad();
        }
    }
    $('cf-modo-una').addEventListener('click', () => modoReparto(false));
    $('cf-modo-reparto').addEventListener('click', () => modoReparto(true));
    ['cf-usd', 'cf-bs', 'cf-tasa'].forEach(id => $(id).addEventListener('input', () => cfRepartoEstado()));

    let contratoDescuento = null;
    function descuentaContrato() {
        return estado.tipo === 'egreso' && estado.ambito === 'patrimonial' && $('cf-contrato-compensa') && $('cf-contrato-compensa').checked;
    }
    function costoReparacion() {
        if (!descuentaContrato()) return 0;
        if (repartiendo) return Math.round(sumaReparto() * 100) / 100;
        const banco = parseFloat($('cf-usd').value) || 0;
        const contrato = parseFloat($('cf-desc-monto').value) || 0;
        return Math.round((banco + contrato) * 100) / 100;
    }
    function pintarDescuentoContrato() {
        const caja = $('cf-desc-contrato');
        if (!caja) return;
        const visible = estado.tipo === 'egreso' && estado.ambito === 'patrimonial';
        caja.style.display = visible ? '' : 'none';
        const on = visible && $('cf-contrato-compensa').checked;
        $('cf-desc-contrato-campos').style.display = on ? '' : 'none';
        $('cf-desc-contrato-id').disabled = !on;
        $('cf-desc-monto').disabled = !on;
        $('cf-label-usd').textContent = on ? 'Sale del banco USD' : 'Monto USD';
        if (!on) {
            contratoDescuento = null;
            $('cf-desc-contrato-id').value = '';
            return;
        }
        pintarListaDescuento();
        actualizarAyudaDescuento();
        if (repartiendo) cfRepartoEstado();
    }
    function pintarListaDescuento() {
        const q = ($('cf-desc-buscar').value || '').trim();
        const caja = $('cf-desc-lista');
        const lista = contratos.filter(c => coincideContrato(c, q)).slice(0, 40);
        if (!contratos.length) { caja.innerHTML = '<div class="cf-vacio">No hay contratos con deuda.</div>'; return; }
        caja.innerHTML = lista.length ? '' : '<div class="cf-vacio">Ningún contrato coincide.</div>';
        lista.forEach(c => {
            const el = document.createElement('div');
            el.className = 'cf-opcion' + (contratoDescuento && contratoDescuento.id === c.id ? ' activo' : '');
            const pendiente = Number(c.saldo_completo || c.capital || 0);
            el.innerHTML = `<div><strong>${esc(c.numero)}</strong> · ${esc(c.cliente)}<small>pendiente ${fmt(pendiente)}</small></div><div class="cf-debe">${fmt(pendiente)}</div>`;
            el.addEventListener('click', () => {
                contratoDescuento = c;
                $('cf-desc-contrato-id').value = c.id;
                pintarListaDescuento();
                actualizarAyudaDescuento();
            });
            caja.appendChild(el);
        });
    }
    function actualizarAyudaDescuento() {
        const ayuda = $('cf-desc-ayuda');
        if (!ayuda || !descuentaContrato()) return;
        const alContrato = parseFloat($('cf-desc-monto').value) || 0;
        const alBanco = parseFloat($('cf-usd').value) || 0;
        const costo = repartiendo ? sumaReparto() : alBanco + alContrato;
        const quien = contratoDescuento ? contratoDescuento.numero + ' · ' + contratoDescuento.cliente : 'elige el contrato';
        ayuda.textContent = `Costo ${fmt(costo)} · contrato ${fmt(alContrato)} · banco ${fmt(alBanco)} · ${quien}`;
        if (repartiendo && costo > 0) {
            resumen(`<strong>gasto repartido</strong> entre las propiedades por ${fmt(costo)}: al contrato ${fmt(alContrato)}, sale del banco ${fmt(alBanco)}`);
        } else if (!repartiendo && costo > 0) {
            resumen(`<strong>gasto</strong> de la propiedad por ${fmt(costo)}: al contrato ${fmt(alContrato)}, sale del banco ${fmt(alBanco)}`);
        }
    }
    function ajustarBancoAlContrato() {
        if (!descuentaContrato() || !repartiendo) return;
        const costo = sumaReparto();
        const alContrato = parseFloat($('cf-desc-monto').value) || 0;
        if (costo > alContrato && alContrato > 0) ponerUsd((costo - alContrato).toFixed(2));
        actualizarAyudaDescuento();
        cfRepartoEstado();
    }
    $('cf-contrato-compensa').addEventListener('change', pintarDescuentoContrato);
    $('cf-desc-buscar').addEventListener('input', pintarListaDescuento);
    $('cf-desc-monto').addEventListener('input', () => { ajustarBancoAlContrato(); actualizarAyudaDescuento(); });
    $('cf-reparto-filas').addEventListener('input', () => { if (descuentaContrato()) ajustarBancoAlContrato(); });
    $('cf-form').addEventListener('submit', e => {
        if (contratoActual && ($('cf-vinculo').value || '').startsWith('contrato_cuota:')) {
            if (($('cf-destino').value || 'capital') === 'ambas') {
                syncMontosAmbas();
                const cap = parseFloat($('cf-monto-capital').value) || 0;
                const cuota = parseFloat($('cf-monto-cuota').value) || 0;
                if (cap + cuota <= 0) {
                    e.preventDefault();
                    alert('Indica el monto a capital y/o a cuota.');
                    return;
                }
            } else {
                syncAbonoCapitalSimple();
            }
        } else {
            $('cf-abono-capital').value = '0';
        }
        // Campos disabled no viajan en el POST.
        ['cf-usd', 'cf-tasa', 'cf-bs'].forEach(id => { $(id).disabled = false; });
        if (descuentaContrato()) {
            if (!$('cf-desc-contrato-id').value) {
                e.preventDefault();
                alert('Elige el contrato que se abona con parte de la reparación.');
                return;
            }
            const alContrato = parseFloat($('cf-desc-monto').value) || 0;
            const alBanco = parseFloat($('cf-usd').value) || 0;
            if (alContrato <= 0 || alBanco <= 0) {
                e.preventDefault();
                alert('Indica cuánto abona el contrato y cuánto sale del banco.');
                return;
            }
            if (repartiendo && Math.abs(sumaReparto() - (alBanco + alContrato)) >= 0.01) {
                e.preventDefault();
                alert('El reparto entre propiedades tiene que sumar lo del banco más lo del contrato.');
                return;
            }
            if (!repartiendo && !($('cf-vinculo').value || '').startsWith('pat_propiedad:')) {
                e.preventDefault();
                alert('Elige la propiedad de la reparación.');
                return;
            }
        } else if (repartiendo && estado.ambito === 'patrimonial') {
            const total = parseFloat($('cf-usd').value) || 0;
            if (Math.abs(sumaReparto() - total) >= 0.01) {
                e.preventDefault();
                alert('El reparto entre propiedades tiene que sumar el monto USD del movimiento.');
            }
            return;
        }
        if (mixto || (cobVarias && estado.ambito === 'cobranza') || (ctVarios && estado.ambito === 'contratos') || pagoUnico.length) {
            restoACapitalDesdeMonto();
            syncAplicaciones();
            const lineas = mixto ? cobLineas.concat(ctLineas) : (cobVarias ? cobLineas : (ctVarios ? ctLineas : pagoUnico));
            const total = parseFloat($('cf-usd').value) || 0;
            if (!lineas.length) {
                e.preventDefault();
                alert('Agrega al menos una factura o un contrato.');
                return;
            }
            if (mixto && (!cobLineas.length || !ctLineas.length)) {
                e.preventDefault();
                alert('En Cobranza y Contratos agrega al menos una factura y un contrato.');
                return;
            }
            if (Math.abs(sumaLineas(lineas) - total) >= 0.01) {
                e.preventDefault();
                const aplicado = sumaLineas(lineas);
                alert(aplicado + 0.009 < total
                    ? 'El pago es ' + fmt(total) + ' y a este contrato solo se pueden aplicar ' + fmt(aplicado) + '. Baja el monto o marca más cuotas.'
                    : 'Lo aplicado a cada factura o contrato tiene que sumar el monto USD del pago.');
            }
        }
    });

    // ── Tipo y apartado ──────────────────────────────────────────────
    function sincronizar() {
        const ingreso = estado.tipo === 'ingreso';
        $('cf-tipo').value = estado.tipo;
        $('cf-ambito').value = estado.ambito;
        $('cf-titulo').textContent = ingreso ? 'Nuevo Ingreso' : 'Nuevo Egreso';
        $('cf-guardar').className = 'cf-btn ' + (ingreso ? 'cf-btn-ingreso' : 'cf-btn-egreso');
        $('cf-label-cuenta').textContent = ingreso ? 'Cuenta que recibe el dinero' : 'Cuenta de donde sale el dinero';
        $('cf-label-contraparte').textContent = ingreso ? 'Quién paga' : 'A quién se le paga';
        document.querySelectorAll('#cf-pills .cf-pill').forEach(b => b.classList.toggle('activo', b.dataset.ambito === estado.ambito));
        document.querySelectorAll('#cf-form .cf-que').forEach(b => { b.style.display = b.dataset.ambito === estado.ambito ? '' : 'none'; });
        document.querySelectorAll('#cf-form [data-solo]').forEach(b => { b.style.display = b.dataset.solo === estado.tipo ? '' : 'none'; });
        document.querySelectorAll('.cf-cob-simple, .cf-ct-simple').forEach(b => { b.style.display = mixto && ingreso ? 'none' : ''; });
        if (mixto && ingreso) {
            $('cf-mixto').style.display = '';
        } else if ($('cf-mixto')) {
            $('cf-mixto').style.display = 'none';
        }
        $('cf-bloque-cruce').style.display = ingreso ? '' : 'none';
        if (!ingreso) $('cf-cruce').checked = false;
        $('cf-tipo-gasto').required = !ingreso;
        enableTipoGasto(tsTipoGasto, !ingreso);
        cfPintarComisionesEgreso();
        pintarDescuentoContrato();
        if (ingreso) setTipoGasto(tsTipoGasto, '');
        sincronizarCruce();
    }
    function sincronizarCruce() {
        const on = $('cf-cruce').checked;
        $('cf-campos-cruce').style.display = on ? '' : 'none';
        $('cf-cruce-destino').required = on;
        $('cf-cruce-tipo-gasto').required = on;
        enableTipoGasto(tsCruceTipoGasto, on);
        if (!on) setTipoGasto(tsCruceTipoGasto, '');
        const cuenta = $('cf-cuenta');
        if (on && !cuenta.value.toUpperCase().startsWith(bancoCruce + '|')) {
            const op = [...cuenta.options].find(o => o.value.toUpperCase().startsWith(bancoCruce + '|'));
            if (op) cuenta.value = op.value;
        }
    }
    $('cf-cruce').addEventListener('change', sincronizarCruce);

    document.querySelectorAll('#cf-pills .cf-pill').forEach(b => b.addEventListener('click', () => {
        estado.ambito = b.dataset.ambito;
        if (repartiendo) modoReparto(false);
        if (cobVarias) modoCobranzaVarias(false);
        if (ctVarios) modoContratosVarios(false);
        if (mixto) modoMixto(false);
        limpiarSeleccion();
        $('cf-propiedad').value = '';
        $('cf-prop-opciones').style.display = 'none';
        $('cf-cuotas-wrap').style.display = 'none';
        sincronizar();
    }));

    window.cfAbrir = function (tipo) {
        if (estado.tipo !== tipo) {
            estado.tipo = tipo;
            limpiarSeleccion();
            if (mixto) modoMixto(false);
            if (repartiendo) modoReparto(true);
            else if ($('cf-propiedad').value) pintarPropiedad();
        }
        sincronizar();
        $('cf-modal-nuevo').classList.add('abierto');
    };
    window.cfCerrar = id => $(id).classList.remove('abierto');
    document.querySelectorAll('.cf-modal').forEach(m => m.addEventListener('click', e => { if (e.target === m) m.classList.remove('abierto'); }));

    pintarContratos();
    cfOcultarComision();
    sincronizar();
    // Viene de «Abonar» en Cobranza, o el formulario volvió con errores.
    if (facturaInicial) {
        estado.tipo = 'ingreso'; estado.ambito = 'cobranza';
        sincronizar();
        elegirFactura(facturaInicial, null);
        $('cf-modal-nuevo').classList.add('abierto');
    } else if (@json($errors->any() && old('tipo') !== null)) {
        if ($('cf-factura-doc').value) resumen('abono a la factura elegida (' + esc($('cf-factura-doc').value) + ')');
        $('cf-modal-nuevo').classList.add('abierto');
    }

    // ── Editar ───────────────────────────────────────────────────────
    window.cfEditar = function (m) {
        $('cf-edit-form').action = m.url;
        const set = (id, v) => { $(id).value = v ?? ''; };
        set('cfe-fecha', m.fecha); set('cfe-ambito', m.ambito); set('cfe-cuenta', m.cuenta);
        set('cfe-usd', m.monto_usd || ''); set('cfe-tasa', m.tasa_cambio || ''); set('cfe-bs', m.monto_bs || '');
        set('cfe-referencia', m.referencia); set('cfe-concepto', m.concepto); set('cfe-contraparte', m.contraparte); set('cfe-observaciones', m.observaciones);
        if (typeof cfCuentaCambioEdit === 'function') cfCuentaCambioEdit();
        $('cfe-titulo').textContent = m.tipo === 'ingreso' ? 'Editar ingreso' : 'Editar egreso';
        const esEgreso = m.tipo !== 'ingreso';
        $('cfe-tipo-gasto-wrap').style.display = esEgreso ? '' : 'none';
        $('cfe-tipo-gasto').required = esEgreso;
        enableTipoGasto(tsEditTipoGasto, esEgreso);
        setTipoGasto(tsEditTipoGasto, esEgreso ? (m.tipo_gasto || '') : '');
        $('cfe-comprobantes').innerHTML = (m.comprobantes || []).map(url => `
            <label style="display:flex;align-items:center;gap:6px;padding:4px 8px;border:1px solid #e2e8f0;border-radius:8px;font-size:.8rem;">
                <a href="${esc(url)}" target="_blank" rel="noopener">${/\.pdf(\?|$)/i.test(url) ? '📄 PDF' : '🖼️ Imagen'}</a>
                <input type="checkbox" name="comprobantes_quitar[]" value="${esc(url)}"> Quitar
            </label>`).join('') || '<span class="muted" style="font-size:.8rem;">Sin comprobantes.</span>';
        const pago = $('cfe-pago');
        pago.style.display = m.pago ? 'block' : 'none';
        pago.innerHTML = m.pago ? 'Paga: <strong>' + esc(m.pago) + '</strong>' : '';
        const avisos = [];
        if (m.conciliado) avisos.push('Ya está conciliado con el banco: solo cambia concepto, apartado, contraparte y observaciones.');
        if (m.modulo) avisos.push(`Pago de ${m.modulo}: si cambias el monto o la fecha, también se actualiza allá.`);
        $('cfe-aviso').style.display = avisos.length ? '' : 'none';
        $('cfe-aviso').textContent = avisos.join(' ');
        const bloqueados = new Set();
        if (m.conciliado) ['cfe-fecha', 'cfe-cuenta', 'cfe-usd', 'cfe-tasa', 'cfe-bs', 'cfe-referencia'].forEach(id => bloqueados.add(id));
        if (m.modulo) bloqueados.add('cfe-ambito');
        ['cfe-fecha', 'cfe-ambito', 'cfe-cuenta', 'cfe-usd', 'cfe-tasa', 'cfe-bs', 'cfe-referencia'].forEach(id => {
            const el = $(id), b = bloqueados.has(id);
            el.readOnly = b;
            el.style.background = b ? '#f1f5f9' : '';
            if (el.tagName === 'SELECT') el.style.pointerEvents = b ? 'none' : '';
        });
        $('cf-modal-editar').classList.add('abierto');
    };

    // ── Asiento: un debe y uno o varios haberes en $ que suman lo mismo ─
    const haberes = $('cf-haber-filas');
    let n = 0;
    window.cfAgregarHaber = function () {
        const i = n++;
        const fila = document.createElement('div');
        fila.className = 'cf-row';
        fila.style.alignItems = 'flex-end';
        fila.innerHTML = `<div style="flex:3;"><label>Cuenta</label><input type="text" name="haber[${i}][cuenta]" list="cf-cuentas-asiento" maxlength="255" required placeholder="Elige o escribe la cuenta"></div>
            <div style="flex:2;"><label>Detalle</label><input type="text" name="haber[${i}][detalle]" maxlength="255"></div>
            <div style="flex:1;"><label>Monto $</label><input type="number" name="haber[${i}][monto]" class="cf-haber-monto" step="0.01" min="0.01" required style="text-align:right;"></div>
            <div style="flex:0 0 34px;min-width:34px;"><button type="button" class="cf-acc cf-acc-borrar" title="Quitar" style="padding:7px 10px;">×</button></div>`;
        fila.querySelector('button').addEventListener('click', () => {
            if (haberes.children.length > 1) { fila.remove(); cfTotalesAsiento(); }
        });
        fila.querySelector('.cf-haber-monto').addEventListener('input', cfTotalesAsiento);
        haberes.appendChild(fila);
        cfTotalesAsiento();
    };
    window.cfHaberIguales = function () {
        const montos = [...haberes.querySelectorAll('.cf-haber-monto')];
        const total = parseFloat($('cf-debe-monto').value) || 0;
        if (!montos.length || total <= 0) return;
        const parte = Math.floor(total / montos.length * 100) / 100;
        montos.forEach((el, i) => { el.value = (i === montos.length - 1 ? total - parte * (montos.length - 1) : parte).toFixed(2); });
        cfTotalesAsiento();
    };
    window.cfTotalesAsiento = function () {
        const debe = parseFloat($('cf-debe-monto').value) || 0;
        const haber = [...haberes.querySelectorAll('.cf-haber-monto')].reduce((s, el) => s + (parseFloat(el.value) || 0), 0);
        const cuadra = debe > 0 && Math.abs(debe - haber) < 0.01;
        const estadoAsiento = $('cf-asiento-estado');
        estadoAsiento.textContent = `Debe ${fmt(debe)} · Haber ${fmt(haber)}` + (cuadra ? ' ✓ Cuadra' : (haber > debe ? ' · sobra ' + fmt(haber - debe) : ' · falta ' + fmt(debe - haber)));
        estadoAsiento.style.color = cuadra ? '#059669' : '#dc2626';
        $('cf-asiento-guardar').disabled = !cuadra;
    };
    $('cf-debe-monto').addEventListener('input', cfTotalesAsiento);
    cfAgregarHaber();

    // Filtro en vivo: concepto, banco, referencia, tipo de pago, monto
    const fmtUsdLive = n => '$' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const fmtBsLive = n => 'Bs. ' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    function cfAplicarBusqueda() {
        const q = (($('cf-filtro-q')?.value) || '').trim().toLowerCase();
        let visibles = 0;
        let totalFilas = 0;

        document.querySelectorAll('.cf-panel-movs').forEach(panel => {
            let usd = 0, bs = 0, shown = 0;
            panel.querySelectorAll('tr.cf-fila-mov').forEach(tr => {
                totalFilas++;
                const hay = !q || (tr.dataset.cfBusca || '').includes(q);
                tr.style.display = hay ? '' : 'none';
                if (hay) {
                    shown++;
                    visibles++;
                    usd += parseFloat(tr.dataset.montoUsd || '0') || 0;
                    bs += parseFloat(tr.dataset.montoBs || '0') || 0;
                }
            });
            const totUsd = panel.querySelector('.cf-tot-usd');
            const totBs = panel.querySelector('.cf-tot-bs');
            if (totUsd) totUsd.textContent = fmtUsdLive(usd);
            if (totBs) totBs.textContent = fmtBsLive(bs);
        });

        const asientosVisibles = new Set();
        document.querySelectorAll('tr.cf-fila-asiento').forEach(tr => {
            totalFilas++;
            const hay = !q || (tr.dataset.cfBusca || '').includes(q);
            tr.style.display = hay ? '' : 'none';
            if (hay) {
                visibles++;
                if (tr.dataset.asientoId) asientosVisibles.add(tr.dataset.asientoId);
            }
        });
        // Si una línea del asiento coincide, mostrar todo el asiento
        if (q) {
            asientosVisibles.forEach(id => {
                document.querySelectorAll(`tr.cf-fila-asiento[data-asiento-id="${id}"]`).forEach(tr => {
                    if (tr.style.display === 'none') {
                        tr.style.display = '';
                        visibles++;
                    }
                });
            });
        }

        const cont = $('cf-filtro-contador');
        if (cont) {
            cont.textContent = q
                ? `${visibles} coincidencia${visibles === 1 ? '' : 's'}`
                : '';
        }
    }

    const inputQ = $('cf-filtro-q');
    if (inputQ) {
        inputQ.addEventListener('input', cfAplicarBusqueda);
        if (inputQ.value.trim()) cfAplicarBusqueda();
    }
})();
</script>
@endsection
