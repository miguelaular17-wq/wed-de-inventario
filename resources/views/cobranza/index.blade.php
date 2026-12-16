@extends('layouts.app')

@section('title', 'Dashboard de Cobranza')

@section('content')
<div class="dashboard-container py-4" style="padding: 20px; max-width: 1400px; margin: 0 auto;">
    <div class="cob-head">
        <h2 class="cob-titulo">Dashboard Global de Cobranza</h2>
        
        <div class="cob-acciones">
            <a href="{{ route('cobranza.facturas_cerradas') }}" class="cob-btn cob-btn--gris">
                Facturas cerradas
            </a>
            <a href="{{ route('cobranza.pdf', ['mostrar_clientes' => $mostrar_clientes ?? 'todos']) }}" target="_blank" class="cob-btn cob-btn--rojo">
                📄 Descargar PDF
            </a>
            <a href="{{ route('cobranza.pdf_deudores_unicos', array_filter(['mostrar_clientes' => $mostrar_clientes ?? 'todos', 'filtro_sede' => $filtro_sede ?? null, 'buscar_cliente' => $buscar_cliente ?? null, 'fecha_desde' => $fecha_desde ?? null, 'fecha_hasta' => $fecha_hasta ?? null, 'filtro_estatus' => $filtro_estatus ?? null])) }}" target="_blank" class="cob-btn cob-btn--azul">
                👥 Deudores únicos
            </a>
            <form action="{{ route('cobranza.guardar_resumen') }}" method="POST">
                @csrf
                <button type="submit" class="cob-btn cob-btn--verde">
                    💾 Guardar Resumen
                </button>
            </form>
        </div>
    </div>

    @if(session('success'))
        <div style="background: #d1e7dd; color: #0f5132; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px;">
            {{ session('success') }}
        </div>
    @endif

    @if(session('error'))
        <div style="background: #f8d7da; color: #842029; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px;">
            {{ session('error') }}
        </div>
    @endif

    @if(session('info'))
        <div style="background: #fff3cd; color: #664d03; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px;">
            ⚠️ {{ session('info') }}
        </div>
    @endif

    @if(!empty($alertas_hoy) && $alertas_hoy->isNotEmpty())
        <div class="cob-alerta-banner" role="alert">
            <h3>🔔 Alertas de pago para hoy / vencidas ({{ $alertas_hoy->count() }})</h3>
            <ul>
                @foreach($alertas_hoy as $alerta)
                    <li>
                        <strong>{{ $alerta->nombre_cliente ?: ($alerta->codigo_cliente ?: 'Cliente') }}</strong>
                        · factura {{ $alerta->id_documento }}
                        · programada {{ $alerta->fecha_alerta?->format('d/m/Y') }}
                        @if($alerta->saldo_usd !== null)
                            · saldo $ {{ number_format((float) $alerta->saldo_usd, 2, ',', '.') }}
                        @endif
                        @if($alerta->sede)
                            · {{ $alerta->sede }}
                        @endif
                        <a href="{{ route('cobranza.index', ['buscar_cliente' => $alerta->codigo_cliente ?: $alerta->nombre_cliente]) }}" style="margin-left: 6px; color: #9a3412; font-weight: 700;">Ver</a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <style>
        .indicadores-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            background: white;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 0.95rem;
        }
        .indicadores-table th {
            background-color: #f8fafc;
            color: #475569;
            padding: 12px 16px;
            font-weight: 600;
            text-align: center;
            border-bottom: 2px solid #e2e8f0;
            text-transform: uppercase;
            font-size: 0.85rem;
            letter-spacing: 0.05em;
        }
        .indicadores-table td {
            padding: 12px 16px;
            border-bottom: 1px solid #f1f5f9;
            color: #334155;
            transition: background-color 0.2s ease;
        }
        .indicadores-table tbody tr:hover td {
            background-color: #f8fafc;
        }

        /* Modern Row Status Colors */
        .row-critico td { background-color: #fef2f2 !important; color: #b91c1c !important; font-weight: 600; cursor: pointer; }
        .row-moroso td { background-color: #fefce8 !important; color: #a16207 !important; font-weight: 600; cursor: pointer; }
        .row-reciente td { background-color: #f0fdf4 !important; color: #15803d !important; font-weight: 600; cursor: pointer; }
        .row-apartado td { background-color: #ffffff !important; color: #64748b !important; font-weight: 500; }
        .row-ventas-al-mayor td { background-color: #eff6ff !important; color: #1d4ed8 !important; font-weight: 600; cursor: pointer; }
        .row-total td { background-color: #f1f5f9 !important; font-weight: 700; color: #0f172a !important; }

        /* Sub-rows for breakdown */
        .row-breakdown td { font-size: 0.82rem !important; font-weight: 500 !important; padding: 6px 16px !important; }
        .row-breakdown-critico td { background-color: #fff5f5 !important; color: #dc2626 !important; }
        .row-breakdown-moroso td { background-color: #fffbeb !important; color: #b45309 !important; }
        .row-breakdown-reciente td { background-color: #f0fdf4 !important; color: #166534 !important; }
        .row-breakdown-apartado td { background-color: #fafafa !important; color: #6b7280 !important; }
        .row-breakdown-ventas-al-mayor td { background-color: #f5f9ff !important; color: #1e40af !important; }

        /* Left border accent */
        .row-critico td:first-child { box-shadow: inset 4px 0 0 0 #ef4444; }
        .row-moroso td:first-child { box-shadow: inset 4px 0 0 0 #eab308; }
        .row-reciente td:first-child { box-shadow: inset 4px 0 0 0 #22c55e; }
        .row-ventas-al-mayor td:first-child { box-shadow: inset 4px 0 0 0 #3b82f6; }
        
        .client-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            background: white;
            font-size: 0.95rem;
        }
        .client-table th {
            background-color: #f8fafc;
            color: #475569;
            font-weight: 600;
            text-align: left;
            padding: 14px 16px;
            border-bottom: 2px solid #e2e8f0;
            text-transform: uppercase;
            font-size: 0.85rem;
            letter-spacing: 0.05em;
        }
        .client-table td {
            padding: 14px 16px;
            border-bottom: 1px solid #f1f5f9;
            color: #334155;
            transition: all 0.2s ease;
        }
        /* Organización: cabecera, acciones, indicadores y filtros */
        .cob-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px 16px; margin-bottom: 20px; }
        .cob-titulo { color: var(--blue); font-weight: 600; margin: 0; font-size: 1.5rem; }
        .cob-acciones { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .cob-acciones form { margin: 0; }
        .cob-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border: 0; border-radius: 8px; color: #fff; font-family: inherit; font-size: .85rem; font-weight: 600; line-height: 1.2; text-decoration: none; white-space: nowrap; cursor: pointer; }
        .cob-btn:hover { color: #fff; filter: brightness(.92); }
        .cob-btn--gris { background: #475569; }
        .cob-btn--rojo { background: #dc3545; }
        .cob-btn--azul { background: #1e3a8a; }
        .cob-btn--verde { background: #198754; }
        .cob-btn--primario { background: var(--blue); }
        .cob-btn--neutro { background: #6c757d; }
        .cob-indicadores { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 420px), 1fr)); gap: 20px; align-items: start; margin-bottom: 28px; }
        .cob-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden; box-shadow: 0 1px 3px rgba(15, 23, 42, .05); }
        .cob-card-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 14px 18px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; }
        .cob-card-head h4 { margin: 0; font-size: .95rem; font-weight: 700; color: #0f172a; letter-spacing: .01em; }
        .cob-card-date { font-size: .75rem; font-weight: 600; color: #475569; background: #e2e8f0; padding: 3px 9px; border-radius: 999px; white-space: nowrap; }
        .cob-bar-wrap { display: inline-flex; align-items: center; justify-content: flex-end; gap: 8px; width: 100%; }
        .cob-bar { width: 54px; height: 6px; background: #e2e8f0; border-radius: 999px; overflow: hidden; flex-shrink: 0; }
        .cob-bar > span { display: block; height: 100%; border-radius: 999px; background: #2563eb; }
        .indicadores-table td, .indicadores-table th { font-variant-numeric: tabular-nums; }
        .cob-detalle-head { display: flex; flex-direction: column; gap: 10px; margin-bottom: 14px; }
        .cob-filtros-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px 14px; box-shadow: 0 1px 3px rgba(15, 23, 42, .04); }
        .cob-filtros { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; }
        .cob-filtros label { font-weight: 600; color: #475569; font-size: .8rem; white-space: nowrap; }
        .cob-filtros input[type="text"],
        .cob-filtros input[type="date"],
        .cob-filtros select { padding: 6px 9px; border: 1px solid #cbd5e1; border-radius: 7px; outline: none; background: #fff; font-size: .83rem; color: #0f172a; }
        .cob-filtros input[type="text"]:focus,
        .cob-filtros input[type="date"]:focus,
        .cob-filtros select:focus { border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37,99,235,.1); }
        .cob-badge { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: .72rem; font-weight: 700; white-space: nowrap; letter-spacing: .02em; }
        .cob-badge--critico { background: #fee2e2; color: #b91c1c; }
        .cob-badge--moroso { background: #fef3c7; color: #a16207; }
        .cob-badge--reciente { background: #dcfce7; color: #15803d; }
        .cob-badge--mayor { background: #dbeafe; color: #1d4ed8; }
        .cob-badge--apartado { background: #f1f5f9; color: #475569; }
        .cob-row-actions { display: grid; grid-template-columns: repeat(3, minmax(72px, 1fr)); gap: 4px; min-width: 224px; }
        .cob-act { display: inline-flex; align-items: center; justify-content: center; gap: 3px; width: 100%; padding: 4px 6px; font-size: .71rem; font-weight: 600; border-radius: 6px; cursor: pointer; text-decoration: none; white-space: nowrap; border: 1px solid transparent; font-family: inherit; line-height: 1.25; box-sizing: border-box; }
        .cob-act:hover { filter: brightness(.95); }
        .cob-act--abonar { background: #f0fdf4; border-color: #86efac; color: #166534; }
        .cob-act--pagado { background: #f8fafc; border-color: #cbd5e1; color: #334155; }
        .cob-act--apartado { background: #f8fafc; border-color: #cbd5e1; color: #475569; }
        .cob-act--apartado.is-on { background: #e2e8f0; border-color: #64748b; color: #1e293b; }
        .cob-act--mayor { background: #eff6ff; border-color: #93c5fd; color: #1d4ed8; }
        .cob-act--mayor.is-on { background: #dbeafe; border-color: #2563eb; color: #1e40af; }
        .cob-act--llamadas { background: #eff6ff; border-color: #93c5fd; color: #1e40af; }
        .cob-act--edocuenta { background: #fef3c7; border-color: #fbbf24; color: #b45309; }
        .cob-act--alerta { background: #fff7ed; border-color: #fdba74; color: #c2410c; }
        .cob-act--alerta.is-on { background: #ffedd5; border-color: #f97316; color: #9a3412; font-weight: 700; }
        .cob-alerta-banner {
            background: linear-gradient(135deg, #fff7ed 0%, #ffedd5 100%);
            border: 1px solid #fdba74;
            border-left: 5px solid #ea580c;
            border-radius: 10px;
            padding: 14px 16px;
            margin-bottom: 18px;
            box-shadow: 0 4px 14px rgba(234, 88, 12, 0.08);
        }
        .cob-alerta-banner h3 {
            margin: 0 0 8px;
            font-size: 1rem;
            color: #9a3412;
        }
        .cob-alerta-banner ul {
            margin: 0;
            padding-left: 18px;
            color: #7c2d12;
            font-size: 0.9rem;
        }
        .cob-alerta-banner li { margin: 4px 0; }
        .cob-alerta-link {
            cursor: pointer;
            color: #c2410c;
            font-weight: 600;
            font-size: 0.75rem;
        }
        .cob-alerta-link.is-due { color: #b91c1c; }
        .client-table td { padding: 10px 12px; font-variant-numeric: tabular-nums; }
        .client-table th { padding: 10px 12px; font-size: .76rem; white-space: nowrap; }
        .client-table tbody tr:hover td {
            background-color: #f8fafc;
        }
    </style>

    <div class="cob-indicadores">
        <!-- TABLA 1: POR SEDE -->
        <div class="cob-card">
            <div class="cob-card-head">
                <h4>Indicadores por Sede</h4>
                <span class="cob-card-date">Al {{ date('d/m/Y') }}</span>
            </div>
            <table class="indicadores-table">
                <thead>
                    <tr>
                        <th style="text-align: left;">Sede</th>
                        <th>Clientes</th>
                        <th style="text-align: right;">Saldo ($)</th>
                        <th style="text-align: right;">% Global</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($porSede as $s)
                        @php
                            $porcentaje = $gran_total_saldo > 0 ? round(($s->total_saldo / $gran_total_saldo) * 100) : 0;
                        @endphp
                        <tr>
                            <td style="text-align: left; text-transform: uppercase; font-weight: 600;">{{ str_replace('INVERSIONES DORAL PARAGUANA', 'DORAL', $s->sede_nombre) }}</td>
                            <td style="text-align: center;">{{ $s->total_clientes }}</td>
                            <td style="text-align: right;">{{ number_format($s->total_saldo, 2, ',', '.') }}</td>
                            <td style="text-align: right;">
                                <span class="cob-bar-wrap">
                                    <span class="cob-bar"><span style="width: {{ min(100, $porcentaje) }}%;"></span></span>
                                    <span style="min-width: 34px; text-align: right;">{{ $porcentaje }}%</span>
                                </span>
                            </td>
                        </tr>
                    @endforeach
                    <tr class="row-total">
                        <td style="text-align: left;">Total general</td>
                        <td style="text-align: center;">{{ $gran_total_clientes }}</td>
                        <td style="text-align: right;">{{ number_format($gran_total_saldo, 2, ',', '.') }}</td>
                        <td style="text-align: right;">100%</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- TABLA 2: POR ESTATUS -->
        <div class="cob-card">
            <div class="cob-card-head">
                <h4>Indicadores por Estatus</h4>
                <span class="cob-card-date">Al {{ date('d/m/Y') }}</span>
            </div>
            <table class="indicadores-table">
                <thead>
                    <tr>
                        <th style="text-align: left;">Estatus</th>
                        <th>Clientes</th>
                        <th style="text-align: right;">Saldo ($)</th>
                        <th style="text-align: right;">% Global</th>
                    </tr>
                </thead>
                    <tbody>
                        @php
                            // Inicializar estatus para que aparezcan siempre, aunque esten en 0
                            $mapEstatus = [
                                'CRITICO' => ['clientes' => 0, 'saldo' => 0, 'regulares' => 0, 'personales' => 0, 'saldo_regulares' => 0, 'saldo_personales' => 0],
                                'MOROSO' => ['clientes' => 0, 'saldo' => 0, 'regulares' => 0, 'personales' => 0, 'saldo_regulares' => 0, 'saldo_personales' => 0],
                                'RECIENTE' => ['clientes' => 0, 'saldo' => 0, 'regulares' => 0, 'personales' => 0, 'saldo_regulares' => 0, 'saldo_personales' => 0],
                                'APARTADO' => ['clientes' => 0, 'saldo' => 0, 'regulares' => 0, 'personales' => 0, 'saldo_regulares' => 0, 'saldo_personales' => 0],
                                'VENTAS AL MAYOR' => ['clientes' => 0, 'saldo' => 0, 'regulares' => 0, 'personales' => 0, 'saldo_regulares' => 0, 'saldo_personales' => 0],
                            ];
                            foreach($porEstatus as $e) {
                                if (isset($mapEstatus[$e->estatus])) {
                                    $mapEstatus[$e->estatus]['clientes'] = $e->total_clientes;
                                    $mapEstatus[$e->estatus]['saldo'] = $e->total_saldo;
                                    $mapEstatus[$e->estatus]['regulares'] = $e->regulares ?? 0;
                                    $mapEstatus[$e->estatus]['personales'] = $e->personales ?? 0;
                                    $mapEstatus[$e->estatus]['saldo_regulares'] = $e->saldo_regulares ?? 0;
                                    $mapEstatus[$e->estatus]['saldo_personales'] = $e->saldo_personales ?? 0;
                                }
                            }
                        @endphp

                        @foreach($mapEstatus as $estatus => $datos)
                            @php
                                $porcentaje = $gran_total_saldo > 0 ? round(($datos['saldo'] / $gran_total_saldo) * 100) : 0;
                                $slugEstatus = str_replace(' ', '-', strtolower($estatus));
                                $class = 'row-' . $slugEstatus;
                                $hasBreakdown = in_array($estatus, ['CRITICO','MOROSO','RECIENTE','APARTADO','VENTAS AL MAYOR']);
                                $barColor = match($estatus) {
                                    'CRITICO' => '#ef4444',
                                    'MOROSO' => '#eab308',
                                    'RECIENTE' => '#22c55e',
                                    'VENTAS AL MAYOR' => '#3b82f6',
                                    default => '#94a3b8',
                                };
                            @endphp
                            <tr class="{{ $class }} estatus-toggle-row" data-estatus="{{ $estatus }}"
                                onclick="toggleBreakdown('{{ $estatus }}')"
                                title="Clic para ver desglose por tipo de cliente">
                                <td style="text-align: left; font-weight: bold;">
                                    {{ $estatus }}
                                    @if($hasBreakdown)
                                        <span id="arrow-{{ $estatus }}" style="margin-left:6px; font-size:0.75rem; opacity:0.7;">▶</span>
                                    @endif
                                </td>
                                <td style="text-align: center;">{{ $datos['clientes'] }}</td>
                                <td style="text-align: right;">{{ number_format($datos['saldo'], 2, ',', '.') }}</td>
                                <td style="text-align: right;">
                                    <span class="cob-bar-wrap">
                                        <span class="cob-bar"><span style="width: {{ min(100, $porcentaje) }}%; background: {{ $barColor }};"></span></span>
                                        <span style="min-width: 34px; text-align: right;">{{ $porcentaje }}%</span>
                                    </span>
                                </td>
                            </tr>
                            @if($hasBreakdown)
                            @php
                                $porcentajeRegulares = $gran_total_saldo > 0 ? round(($datos['saldo_regulares'] / $gran_total_saldo) * 100) : 0;
                                $porcentajePersonales = $gran_total_saldo > 0 ? round(($datos['saldo_personales'] / $gran_total_saldo) * 100) : 0;
                            @endphp
                            {{-- Breakdown sub-rows (hidden by default) --}}
                            <tr id="breakdown-{{ $estatus }}-regulares" class="row-breakdown row-breakdown-{{ $slugEstatus }}" style="display:none;">
                                <td style="text-align: left; padding-left: 32px;">↳ 👔 Regulares</td>
                                <td style="text-align: center;">{{ $datos['regulares'] }}</td>
                                <td style="text-align: right;">{{ number_format($datos['saldo_regulares'], 2, ',', '.') }}</td>
                                <td style="text-align: right;">{{ $porcentajeRegulares }}%</td>
                            </tr>
                            <tr id="breakdown-{{ $estatus }}-personales" class="row-breakdown row-breakdown-{{ strtolower($estatus) }}" style="display:none; border-bottom: 2px solid #e2e8f0;">
                                <td style="text-align: left; padding-left: 32px;">↳ 🏷️ Personal</td>
                                <td style="text-align: center;">{{ $datos['personales'] }}</td>
                                <td style="text-align: right;">{{ number_format($datos['saldo_personales'], 2, ',', '.') }}</td>
                                <td style="text-align: right;">{{ $porcentajePersonales }}%</td>
                            </tr>
                            @endif
                        @endforeach

                        <tr class="row-total">
                            <td style="text-align: left;">Total general</td>
                            <td style="text-align: center;">{{ $gran_total_clientes }}</td>
                            <td style="text-align: right;">{{ number_format($gran_total_saldo, 2, ',', '.') }}</td>
                            <td style="text-align: right;">100%</td>
                        </tr>
                    </tbody>
                </table>
        </div>
    </div>

    <!-- TABLA COMPARATIVA SEMANAL -->
    @if(!empty($fechas_semanal) && count($fechas_semanal) > 1)
        <div class="cob-card" style="margin-bottom: 32px;">
            <div class="cob-card-head">
                <h4>Comparativa Semanal de Efectividad</h4>
                <span class="cob-card-date">{{ count($fechas_semanal) }} cortes</span>
            </div>
            <div style="overflow-x: auto;">
                <table class="indicadores-table" style="text-align: center;">
                    <thead>
                        <tr>
                            <th style="text-align: left;">Estatus</th>
                            @foreach($fechas_semanal as $index => $fecha)
                                <th style="text-align: right; border-left: 1px solid #e2e8f0;">Lunes {{ $fecha }}</th>
                                @if($index > 0)
                                    <th style="text-align: right; background: #f1f5f9; color: #334155;">% Efect. {{ $fecha }}</th>
                                @endif
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($semanal_list as $row)
                            @php $class = 'row-' . strtolower($row['estatus']); @endphp
                            <tr class="{{ $class }}">
                                <td style="text-align: left; font-weight: 700;">{{ $row['estatus'] }}</td>
                                @foreach($row['lunes'] as $index => $data)
                                    <td style="text-align: right; border-left: 1px solid rgba(148,163,184,.2);">
                                        {{ $data['saldo'] > 0 ? number_format($data['saldo'], 2, ',', '.') : '—' }}
                                    </td>
                                    @if($index > 0)
                                        @php
                                            $efectBg = '#f1f5f9';
                                            $efectColor = '#475569';
                                            if ($data['efectividad'] !== '-') {
                                                $efectVal = floatval(str_replace('%', '', $data['efectividad']));
                                                if ($efectVal > 0) { $efectBg = '#fee2e2'; $efectColor = '#b91c1c'; }
                                                elseif ($efectVal < 0) { $efectBg = '#dcfce7'; $efectColor = '#15803d'; }
                                            }
                                        @endphp
                                        <td style="text-align: right;">
                                            <span style="display:inline-block; min-width:44px; text-align:center; padding:2px 7px; border-radius:999px; font-size:.78rem; font-weight:700; background:{{ $efectBg }}; color:{{ $efectColor }};">
                                                {{ $data['efectividad'] }}
                                            </span>
                                        </td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                        <tr class="row-total">
                            <td style="text-align: left;">Totales</td>
                            @foreach($fechas_semanal as $index => $fecha)
                                @php
                                    $colTotal = 0;
                                    foreach($semanal_list as $row) {
                                        $colTotal += $row['lunes'][$index]['saldo'];
                                    }
                                @endphp
                                <td style="text-align: right; border-left: 1px solid #e2e8f0;">
                                    {{ $colTotal > 0 ? number_format($colTotal, 2, ',', '.') : '—' }}
                                </td>
                                @if($index > 0)
                                    @php
                                        $prevTotal = 0;
                                        foreach($semanal_list as $row) {
                                            $prevTotal += $row['lunes'][$index-1]['saldo'];
                                        }
                                        $totalEfect = '-';
                                        if ($prevTotal > 0) {
                                            $totalEfect = round((($prevTotal - $colTotal) / $prevTotal) * 100, 0) . '%';
                                        }
                                    @endphp
                                    <td style="text-align: right; font-weight: 700;">{{ $totalEfect }}</td>
                                @endif
                            @endforeach
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <hr style="border: 0; border-top: 1px solid #e5e7eb; margin: 40px 0;">

    <!-- TABLA DETALLADA DE CLIENTES -->
    <div class="cob-detalle-head">
        <h3 style="color: var(--blue); font-weight: 600; margin: 0;">Detalle de Clientes</h3>
        
        <form method="GET" action="{{ route('cobranza.index') }}" class="cob-filtros-card cob-filtros">
            <input type="text" name="buscar_cliente" value="{{ $buscar_cliente ?? '' }}" placeholder="Buscar cliente..." style="flex: 1 1 160px; min-width: 140px;">
            
            <div style="display: flex; align-items: center; gap: 4px;">
                <label>Desde:</label>
                <input type="date" name="fecha_desde" value="{{ $fecha_desde ?? '' }}">
            </div>
            
            <div style="display: flex; align-items: center; gap: 4px;">
                <label>Hasta:</label>
                <input type="date" name="fecha_hasta" value="{{ $fecha_hasta ?? '' }}">
            </div>

            <div style="display: flex; align-items: center; gap: 4px;">
                <label>Sede:</label>
                <select name="filtro_sede" style="min-width: 115px;">
                    <option value="">Todas</option>
                    @foreach($sedes as $s)
                        <option value="{{ $s }}" {{ ($filtro_sede ?? '') === $s ? 'selected' : '' }}>{{ $s }}</option>
                    @endforeach
                </select>
            </div>

            <div style="display: flex; align-items: center; gap: 4px;">
                <label>Estatus:</label>
                <select name="filtro_estatus" style="min-width: 115px;">
                    <option value="">Todos</option>
                    <option value="CRITICO" {{ ($filtro_estatus ?? '') === 'CRITICO' ? 'selected' : '' }}>🔴 Crítico</option>
                    <option value="MOROSO" {{ ($filtro_estatus ?? '') === 'MOROSO' ? 'selected' : '' }}>🟡 Moroso</option>
                    <option value="RECIENTE" {{ ($filtro_estatus ?? '') === 'RECIENTE' ? 'selected' : '' }}>🟢 Reciente</option>
                    <option value="APARTADO" {{ ($filtro_estatus ?? '') === 'APARTADO' ? 'selected' : '' }}>⚪ Apartado</option>
                    <option value="VENTAS AL MAYOR" {{ ($filtro_estatus ?? '') === 'VENTAS AL MAYOR' ? 'selected' : '' }}>🔵 Ventas al Mayor</option>
                </select>
            </div>

            <div style="display: flex; align-items: center; gap: 4px;">
                <label>Tipo:</label>
                @if($puede_cambiar_tipo_cliente ?? true)
                    <select name="mostrar_clientes" style="min-width: 115px;">
                        <option value="todos" {{ ($mostrar_clientes ?? 'todos') === 'todos' ? 'selected' : '' }}>Todos</option>
                        <option value="regulares" {{ ($mostrar_clientes ?? 'todos') === 'regulares' ? 'selected' : '' }}>Solo Regulares</option>
                        <option value="personales" {{ ($mostrar_clientes ?? 'todos') === 'personales' ? 'selected' : '' }}>Solo Personales</option>
                    </select>
                @else
                    <input type="hidden" name="mostrar_clientes" value="{{ $mostrar_clientes }}">
                    <span style="padding: 6px 10px; border: 1px solid #cbd5e1; border-radius: 7px; background: #f8fafc; font-size: .83rem; font-weight: 600; color: #334155;">
                        {{ \App\Models\User::COBRANZA_CLIENTES_OPCIONES[$mostrar_clientes] ?? 'Todos' }}
                    </span>
                @endif
            </div>
            
            <button type="submit" class="cob-btn cob-btn--primario" style="padding: 7px 14px;">
                Buscar
            </button>

            @if(($filtro_sede ?? '') || ($buscar_cliente ?? '') || ($fecha_desde ?? '') || ($fecha_hasta ?? '') || ($filtro_estatus ?? '') || (($mostrar_clientes ?? 'todos') !== 'todos'))
                <a href="{{ route('cobranza.index') }}" class="cob-btn cob-btn--neutro" style="padding: 7px 12px;">Limpiar</a>
            @endif
        </form>
    </div>

    <div class="panel shadow-sm" style="background: white; border-radius: 10px; overflow: hidden; padding: 20px; border: 1px solid #e5e7eb;">
        <div class="table-wrap" style="max-height: 500px; overflow-y: auto;">
            <table class="client-table" id="clientesTable">
                <thead>
                    <tr>
                        <th style="padding-left: 12px;">CÓDIGO</th>
                        <th>CLIENTE</th>
                        <th>SEDE</th>
                        <th style="text-align: right;">MONTO NETO</th>
                        <th style="text-align: right;">SALDO USD</th>
                        <th style="text-align: center;">FECHA EMISIÓN</th>
                        <th style="text-align: center;">DÍAS PREST.</th>
                        <th style="text-align: center;">ESTATUS</th>
                        <th style="text-align: center;">ACCIONES</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($clientes_lista as $c)
                        @php
                            $dias = '-';
                            if ($c->fecha_emision) {
                                $dias = (int) round(\Carbon\Carbon::parse($c->fecha_emision)->diffInDays(now()));
                            }
                        @endphp
                        <tr class="client-row" data-codigo="{{ $c->codigo }}" data-cliente="{{ $c->cliente }}" data-personal="{{ $c->es_personal ? '1' : '0' }}" style="cursor: pointer;" title="Doble clic para marcar/desmarcar como personal">
                            <td style="padding-left: 12px;">{{ $c->codigo }}</td>
                            <td>
                                {{ $c->cliente }}
                                @if($c->es_personal)
                                    <span style="background: var(--blue); color: white; padding: 2px 6px; border-radius: 4px; font-size: 0.7rem; font-weight: bold; margin-left: 5px;">PERSONAL</span>
                                @endif
                                @if(!empty($c->telefono_celular))
                                    <div style="margin-top: 2px; font-size: 0.78rem; color: #1e40af; font-weight: 600;">{{ $c->telefono_celular }}</div>
                                @endif
                                <div style="margin-top: 4px; font-size: 0.75rem;">
                                    @php
                                        $claveNota = $c->numero_documento ?: $c->id_documento;
                                        $fechaAlertaPago = $c->fecha_alerta_pago ?? null;
                                        $fechaAlertaFmt = $fechaAlertaPago ? \Carbon\Carbon::parse($fechaAlertaPago)->format('d/m/Y') : null;
                                        $alertaVencida = $fechaAlertaPago && \Carbon\Carbon::parse($fechaAlertaPago)->lte(now()->startOfDay());
                                    @endphp
                                    <span style="cursor: pointer; {{ $c->nota_anclada ? 'color: #ea580c; font-weight: 600;' : 'color: #9ca3af;' }}" onclick='event.stopPropagation(); abrirModalNota(@json($claveNota), @json($c->nota_anclada ?? ""))'>
                                        📌 {{ $c->nota_anclada ? $c->nota_anclada : 'Añadir nota...' }}
                                    </span>
                                </div>
                                <div style="margin-top: 2px; font-size: 0.75rem;" data-alerta-doc="{{ $claveNota }}">
                                    <span class="cob-alerta-link {{ $alertaVencida ? 'is-due' : '' }}"
                                          title="Fecha en que se supone deben cancelar esta deuda"
                                          onclick='event.stopPropagation(); abrirModalAlertaPago(@json($claveNota), @json($c->codigo), @json($c->cliente), @json($c->sede ?? ""), @json((float) $c->saldo_usd), @json($fechaAlertaPago ? \Carbon\Carbon::parse($fechaAlertaPago)->toDateString() : ""))'>
                                        🔔 {{ $fechaAlertaFmt ? ('Pago: '.$fechaAlertaFmt) : 'Alerta de pago...' }}
                                    </span>
                                </div>
                                <div style="margin-top: 2px; font-size: 0.75rem;">
                                    <span style="cursor: pointer; {{ $c->nombre_intermediario ? 'color: #7c3aed; font-weight: 600;' : 'color: #9ca3af;' }}"
                                          title="Persona que lleva esta factura de otro cliente"
                                          onclick='event.stopPropagation(); abrirModalIntermediario(@json($claveNota), @json($c->codigo), @json($c->cliente), @json($c->codigo_intermediario ?? ""), @json($c->nombre_intermediario ?? ""))'>
                                        🤝 {{ $c->nombre_intermediario ? 'Intermediario: '.$c->nombre_intermediario : 'Intermediario...' }}
                                    </span>
                                </div>
                            </td>
                            <td>{{ $c->sede ?? '-' }}</td>
                            <td style="text-align: right; font-weight: 500; color: #4b5563;">$ {{ number_format($c->monto_neto, 2, ',', '.') }}</td>
                            <td style="text-align: right; font-weight: 600; color: #198754;">
                                $ {{ number_format($c->saldo_usd, 2, ',', '.') }}
                                @if(! empty($c->abonado_web))
                                    <div style="font-size: 0.72rem; font-weight: 500; color: #1d4ed8;">Abonado en web: $ {{ number_format($c->abonado_web, 2, ',', '.') }}</div>
                                @endif
                            </td>
                            <td style="text-align: center; color: #6b7280;">{{ $c->fecha_emision ? date('d/m/Y', strtotime($c->fecha_emision)) : '-' }}</td>
                            <td style="text-align: center; color: #4b5563; font-weight: 500;">{{ $dias }}</td>
                            <td style="text-align: center;">
                                @if($c->estatus === 'CRITICO')
                                    <span class="cob-badge cob-badge--critico">CRÍTICO</span>
                                @elseif($c->estatus === 'MOROSO')
                                    <span class="cob-badge cob-badge--moroso">MOROSO</span>
                                @elseif($c->estatus === 'RECIENTE')
                                    <span class="cob-badge cob-badge--reciente">RECIENTE</span>
                                @elseif($c->estatus === 'VENTAS AL MAYOR')
                                    <span class="cob-badge cob-badge--mayor">VENTAS AL MAYOR</span>
                                @else
                                    <span class="cob-badge cob-badge--apartado">APARTADO</span>
                                @endif
                            </td>
                            <td onclick="event.stopPropagation();">
                                <div class="cob-row-actions">
                                    @if($c->id_documento && $c->sede)
                                        <a class="cob-act cob-act--abonar" href="{{ route('cobranza.flujo.index', ['factura_sede' => $c->sede, 'factura_doc' => $c->id_documento]) }}" title="Registrar el pago en el flujo de caja de Cobranza">
                                            💵 Abonar
                                        </a>
                                    @endif
                                    <button type="button" class="cob-act cob-act--pagado" onclick='marcarPagado(@json($claveNota), this)'>
                                        Pagado
                                    </button>
                                    <button type="button" class="cob-act cob-act--edocuenta" onclick='abrirModalEstadoCuenta(@json($c->codigo), @json($c->cliente))'>
                                        📝 Edo. Cta
                                    </button>
                                    <button type="button" class="cob-act cob-act--apartado {{ !empty($c->es_apartado) ? 'is-on' : '' }}" onclick='marcarApartado(@json($claveNota), this)' title="{{ !empty($c->es_apartado) ? 'Quitar de apartado' : 'Marcar como apartado (sale en el indicador de arriba)' }}">
                                        {{ !empty($c->es_apartado) ? '✓ Apartado' : 'Apartado' }}
                                    </button>
                                    <button type="button" class="cob-act cob-act--mayor {{ !empty($c->es_ventas_mayor) ? 'is-on' : '' }}" onclick='marcarVentasMayor(@json($claveNota), this)' title="{{ !empty($c->es_ventas_mayor) ? 'Quitar de Ventas al Mayor' : 'Marcar como Ventas al Mayor (sale en el indicador de arriba)' }}">
                                        {{ !empty($c->es_ventas_mayor) ? '✓ Mayor' : 'Mayor' }}
                                    </button>
                                    <button type="button" class="cob-act cob-act--llamadas" onclick='abrirModalLlamadas(@json($c->codigo), @json($c->cliente), @json($c->telefono_celular ?? ""))'>
                                        📞 Llamadas
                                    </button>
                                    <button type="button" class="cob-act cob-act--alerta {{ $fechaAlertaFmt ? 'is-on' : '' }}"
                                            title="{{ $fechaAlertaFmt ? 'Cambiar alerta de pago ('.$fechaAlertaFmt.')' : 'Programar alerta de pago' }}"
                                            onclick='abrirModalAlertaPago(@json($claveNota), @json($c->codigo), @json($c->cliente), @json($c->sede ?? ""), @json((float) $c->saldo_usd), @json($fechaAlertaPago ? \Carbon\Carbon::parse($fechaAlertaPago)->toDateString() : ""))'>
                                        🔔 {{ $fechaAlertaFmt ?: 'Alerta' }}
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" style="padding: 30px; text-align: center; color: #6c757d;">
                                No hay clientes registrados para esta selección.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Nota Anclada -->
<div id="modal-nota" class="modal-overlay" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1200; align-items: center; justify-content: center;">
    <div class="panel modal-box" style="width: 95%; max-width: 400px; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 10px 25px -5px rgba(0,0,0,0.2); position: relative;">
        <div style="background-color: #ea580c; color: white; padding: 16px 20px; display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 1.1rem; font-weight: 600;">📌 Nota Anclada</h3>
            <button type="button" onclick="cerrarModalNota()" style="background: transparent; border: none; color: white; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>
        <div style="padding: 20px; background: #f8fafc;">
            <form id="formNota" onsubmit="guardarNotaAnclada(event)">
                <input type="hidden" id="nota_id_documento">
                <textarea id="nota_texto" rows="3" placeholder="Escribe aquí una nota para este caso..." style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; resize: vertical; margin-bottom: 15px; font-size: 0.9rem;"></textarea>
                <div style="display: flex; justify-content: flex-end; gap: 10px;">
                    <button type="button" onclick="cerrarModalNota()" style="padding: 8px 16px; background: #e2e8f0; color: #475569; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Cancelar</button>
                    <button type="submit" style="padding: 8px 16px; background: #ea580c; color: white; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Guardar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Alerta de pago -->
<div id="modal-alerta-pago" class="modal-overlay" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1200; align-items: center; justify-content: center;">
    <div class="panel modal-box" style="width: 95%; max-width: 420px; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 10px 25px -5px rgba(0,0,0,0.2); position: relative;">
        <div style="background-color: #ea580c; color: white; padding: 16px 20px; display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 1.1rem; font-weight: 600;">🔔 Alerta de pago</h3>
            <button type="button" onclick="cerrarModalAlertaPago()" style="background: transparent; border: none; color: white; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>
        <div style="padding: 20px; background: #f8fafc;">
            <p id="alerta_pago_cliente" style="margin: 0 0 12px; font-size: 0.92rem; color: #334155;"></p>
            <form id="formAlertaPago" onsubmit="guardarAlertaPago(event)">
                <input type="hidden" id="alerta_id_documento">
                <input type="hidden" id="alerta_codigo_cliente">
                <input type="hidden" id="alerta_nombre_cliente">
                <input type="hidden" id="alerta_sede">
                <input type="hidden" id="alerta_saldo_usd">
                <label for="alerta_fecha" style="display:block; font-size: 0.85rem; font-weight: 600; color: #475569; margin-bottom: 6px;">Fecha en que deben cancelar</label>
                <input type="date" id="alerta_fecha" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; margin-bottom: 10px; font-size: 0.95rem;">
                <p style="margin: 0 0 16px; font-size: 0.8rem; color: #64748b;">Ese día verás un aviso en Cobranza y una notificación en la campana.</p>
                <div style="display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                    <button type="button" onclick="quitarAlertaPago()" style="padding: 8px 14px; background: #fee2e2; color: #b91c1c; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Quitar alerta</button>
                    <div style="display: flex; gap: 10px; margin-left: auto;">
                        <button type="button" onclick="cerrarModalAlertaPago()" style="padding: 8px 16px; background: #e2e8f0; color: #475569; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Cancelar</button>
                        <button type="submit" style="padding: 8px 16px; background: #ea580c; color: white; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Guardar</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Intermediario -->
<div id="modal-intermediario" class="modal-overlay" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1200; align-items: center; justify-content: center;">
    <div class="panel modal-box" style="width: 95%; max-width: 440px; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 10px 25px -5px rgba(0,0,0,0.2); position: relative;">
        <div style="background-color: #7c3aed; color: white; padding: 16px 20px; display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 1.1rem; font-weight: 600;">🤝 Intermediario de la factura</h3>
            <button type="button" onclick="cerrarModalIntermediario()" style="background: transparent; border: none; color: white; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>
        <div style="padding: 20px; background: #f8fafc;">
            <form onsubmit="guardarIntermediario(event)">
                <input type="hidden" id="inter_id_documento">
                <input type="hidden" id="inter_codigo_cliente">
                <p id="inter_factura" style="margin: 0 0 12px; font-size: .85rem; color: #475569;"></p>
                <label style="display:block; font-size:.8rem; font-weight:600; color:#475569; margin-bottom:4px;">Intermediario (cédula · nombre)</label>
                <input type="text" id="inter_buscar" list="inter_clientes" placeholder="Escribe la cédula o el nombre..." autocomplete="off"
                       oninput="elegirIntermediario(this.value)"
                       style="width: 100%; padding: 9px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; margin-bottom: 10px;">
                <datalist id="inter_clientes">
                    @foreach($clientesConocidos ?? [] as $cc)
                        <option value="{{ $cc['codigo'] }} · {{ $cc['nombre'] }}"></option>
                    @endforeach
                </datalist>
                <div style="display:flex; gap:8px; margin-bottom: 12px;">
                    <input type="text" id="inter_codigo" placeholder="Cédula / código" style="flex: 0 0 38%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                    <input type="text" id="inter_nombre" placeholder="Nombre" style="flex: 1; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px;">
                </div>
                <p style="margin: 0 0 14px; font-size: .75rem; color: #64748b;">El estado de cuenta del intermediario traerá también esta factura, y el del cliente dirá quién la intermedia. Deja los campos vacíos y guarda para quitarlo.</p>
                <div style="display: flex; justify-content: flex-end; gap: 10px;">
                    <button type="button" onclick="cerrarModalIntermediario()" style="padding: 8px 16px; background: #e2e8f0; color: #475569; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Cancelar</button>
                    <button type="submit" style="padding: 8px 16px; background: #7c3aed; color: white; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Guardar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Llamadas -->
<div id="modal-llamadas" class="modal-overlay" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1200; align-items: center; justify-content: center;">
    <div class="panel modal-box" style="width: 95%; max-width: 640px; background: white; border-radius: 16px; overflow: hidden; box-shadow: 0 20px 60px -10px rgba(0,0,0,0.3); position: relative; max-height: 90vh; display: flex; flex-direction: column;">
        <div style="background: linear-gradient(135deg, #1e40af, #3b82f6); color: white; padding: 18px 22px; display: flex; justify-content: space-between; align-items: center;">
            <div>
                <div style="font-size:0.78rem; opacity:0.8; margin-bottom:2px;">📞 Historial de</div>
                <h3 id="modalLlamadasTitle" style="margin: 0; font-size: 1.1rem; font-weight: 700;">Llamadas</h3>
            </div>
            <button type="button" onclick="cerrarModalLlamadas()" style="background: rgba(255,255,255,0.2); border: none; color: white; font-size: 1.2rem; cursor: pointer; line-height: 1; width:32px; height:32px; border-radius:50%; display:flex; align-items:center; justify-content:center;">&times;</button>
        </div>
        
        <div style="padding: 18px 20px; background: #f0f4ff; border-bottom: 1px solid #dbeafe;">
            <h4 style="margin: 0 0 12px 0; font-size: 0.9rem; color: #1e3a8a; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em;">➕ Registrar Nueva Llamada</h4>
            <form id="formNuevaLlamada" onsubmit="guardarLlamada(event)">
                <input type="hidden" id="llamada_codigo_cliente">
                <div style="margin-bottom: 10px;">
                    <textarea id="llamada_descripcion" required rows="3" placeholder="Resumen de lo conversado en la llamada..." style="width: 100%; padding: 10px 12px; border: 1px solid #93c5fd; border-radius: 8px; box-sizing: border-box; resize: vertical; font-size: 0.9rem; outline: none; transition: border 0.2s;" onfocus="this.style.borderColor='#3b82f6'" onblur="this.style.borderColor='#93c5fd'"></textarea>
                </div>
                <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <input type="datetime-local" id="llamada_fecha" required style="padding: 8px 12px; border: 1px solid #93c5fd; border-radius: 8px; flex: 1; min-width: 160px; outline: none;">
                    <button type="submit" style="padding: 9px 20px; background: linear-gradient(135deg, #2563eb, #3b82f6); color: white; border: none; border-radius: 8px; font-weight: 700; cursor: pointer; font-size: 0.9rem; white-space: nowrap; box-shadow: 0 2px 8px rgba(37,99,235,0.3);">Guardar</button>
                </div>
            </form>
        </div>

        <div style="padding: 16px 20px; flex: 1; overflow-y: auto; background: #f8fafc;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                <h4 style="margin: 0; font-size: 0.85rem; color: #475569; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em;">📋 Historial</h4>
                <span id="llamadas-count" style="font-size: 0.78rem; color: #94a3b8;"></span>
            </div>
            <div id="historialLlamadasList" style="display: flex; flex-direction: column; gap: 10px;">
                <!-- Cargando... -->
            </div>
        </div>
    </div>
</div>

<!-- Modal Estado Cuenta -->
<div id="modal-estado-cuenta" class="modal-overlay" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1200; align-items: center; justify-content: center;">
    <div class="panel modal-box" style="width: 96%; max-width: 1180px; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 10px 25px -5px rgba(0,0,0,0.2); position: relative; max-height: 92vh; display: flex; flex-direction: column;">
        <div style="background-color: #d97706; color: white; padding: 16px 20px; display: flex; justify-content: space-between; align-items: center; gap: 12px;">
            <h3 id="modalEstadoCuentaTitle" style="margin: 0; font-size: 1.1rem; font-weight: 600;">Estado de Cuenta</h3>
            <div style="display:flex; gap:8px; align-items:center;">
                <button type="button" onclick="descargarEstadoCuentaPdf(false)" style="background: white; border: 0; color: #1e3a8a; padding: 6px 10px; border-radius: 6px; font-weight: 700; cursor: pointer;" title="Estado de cuenta comercial">⬇ PDF</button>
                <button type="button" onclick="descargarEstadoCuentaPdf(true)" style="background: #eff6ff; border: 1px solid #93c5fd; color: #1d4ed8; padding: 6px 10px; border-radius: 6px; font-weight: 700; cursor: pointer;" title="Con anexo de artículos">⬇ PDF + detalle</button>
                <button type="button" onclick="descargarEstadoCuentaExcel()" style="background: #166534; border: 0; color: white; padding: 6px 10px; border-radius: 6px; font-weight: 700; cursor: pointer;">⬇ Excel</button>
                <button type="button" onclick="imprimirEstadoCuenta()" style="background: rgba(255,255,255,.18); border: 0; color: white; padding: 6px 10px; border-radius: 6px; font-weight: 600; cursor: pointer;">Imprimir</button>
                <button type="button" onclick="cerrarModalEstadoCuenta()" style="background: transparent; border: none; color: white; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
            </div>
        </div>
        
        <div id="estadoCuentaPrint" style="padding: 20px; flex: 1; overflow-y: auto; background: #f8fafc;">
            <div id="estadoCuentaList" style="display: flex; flex-direction: column; gap: 10px;">
                <!-- Cargando... -->
            </div>
        </div>
    </div>
</div>

<!-- Modal Custom de Importación -->
<div id="import-modal" class="modal-overlay" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1100; align-items: center; justify-content: center;">
    <div class="panel modal-box" style="width: 95%; max-width: 500px; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 10px 25px -5px rgba(0,0,0,0.2); position: relative;">
        <!-- Header del Modal -->
        <div style="background-color: var(--blue); color: white; padding: 16px 20px; display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 1.2rem; font-weight: 600;">Importar Saldos (Excel)</h3>
            <button type="button" onclick="closeImportModal()" style="background: transparent; border: none; color: white; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>
        
        <!-- Cuerpo del Modal -->
        <form action="{{ route('cobranza.importar') }}" method="POST" enctype="multipart/form-data">
            @csrf
            <div style="padding: 20px;">
                <p style="margin-bottom: 15px; color: #4b5563; font-size: 0.95rem;">
                    Sube un archivo Excel con el formato de saldos de clientes.
                </p>
                <p class="small text-muted" style="font-size: 0.85rem; margin-bottom: 15px;">
                    El sistema buscará las columnas <strong>CÓDIGO</strong>, <strong>CLIENTE</strong>, <strong>SALDO $</strong> y <strong>MESES</strong> (o Antigüedad) para calcular automáticamente el estatus (Crítico, Moroso, Reciente).
                </p>
                
                <div style="margin-bottom: 20px;">
                    <label style="display: block; font-weight: 600; margin-bottom: 8px; color: var(--blue);">Sede de Destino</label>
                    <select name="sede_nombre" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 6px; outline: none; background: #fff;">
                        <option value="">Selecciona la sede...</option>
                        @foreach($sedes as $s)
                            <option value="{{ $s }}" {{ session('sede_local') === $s ? 'selected' : '' }}>{{ $s }}</option>
                        @endforeach
                    </select>
                </div>
                
                <div style="margin-bottom: 20px;">
                    <label style="display: block; font-weight: 600; margin-bottom: 8px; color: var(--blue);">Archivo Excel (.xlsx, .xls)</label>
                    <input type="file" name="excel_file" accept=".xlsx, .xls" required style="width: 100%; padding: 10px; border: 1px dashed #ccc; border-radius: 6px; cursor: pointer; background: #f8fafc;">
                </div>
                
                <div style="background: #fff3cd; color: #856404; padding: 12px; border-radius: 8px; font-size: 0.85rem; line-height: 1.4;">
                    <strong>¡Atención!</strong> Al subir un nuevo archivo, se reemplazarán los saldos actuales de la sede seleccionada.
                </div>
            </div>
            
            <!-- Footer del Modal -->
            <div style="padding: 15px 20px; background: #f8fafc; border-top: 1px solid #eee; display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" onclick="closeImportModal()" class="btn secondary" style="padding: 8px 16px; border-radius: 6px; cursor: pointer;">Cancelar</button>
                <button type="submit" class="btn primary" style="background-color: var(--blue); color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: 600;">Subir Archivo</button>
            </div>
        </form>
    </div>
</div>

@endsection

@push('scripts')
<script>
    function formatDateLocal(date) {
        const d = new Date(date);
        d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
        return d.toISOString().slice(0,16);
    }

    function abrirModalLlamadas(codigo, cliente, telefono) {
        document.getElementById('modal-llamadas').style.display = 'flex';
        document.getElementById('modalLlamadasTitle').innerText = 'Llamadas: ' + cliente + (telefono ? ' · ' + telefono : '');
        document.getElementById('llamada_codigo_cliente').value = codigo;
        document.getElementById('formNuevaLlamada').reset();
        document.getElementById('llamada_fecha').value = formatDateLocal(new Date());
        cargarLlamadas(codigo);
    }

    function cerrarModalLlamadas() {
        document.getElementById('modal-llamadas').style.display = 'none';
    }

    function abrirModalNota(id_documento, nota) {
        document.getElementById('nota_id_documento').value = id_documento;
        document.getElementById('nota_texto').value = nota;
        document.getElementById('modal-nota').style.display = 'flex';
        setTimeout(() => document.getElementById('nota_texto').focus(), 100);
    }

    function cerrarModalNota() {
        document.getElementById('modal-nota').style.display = 'none';
    }

    function abrirModalAlertaPago(idDocumento, codigo, cliente, sede, saldoUsd, fechaAlerta) {
        document.getElementById('alerta_id_documento').value = idDocumento;
        document.getElementById('alerta_codigo_cliente').value = codigo || '';
        document.getElementById('alerta_nombre_cliente').value = cliente || '';
        document.getElementById('alerta_sede').value = sede || '';
        document.getElementById('alerta_saldo_usd').value = saldoUsd != null ? saldoUsd : '';
        document.getElementById('alerta_fecha').value = fechaAlerta || '';
        document.getElementById('alerta_pago_cliente').textContent =
            (cliente || 'Cliente') + (codigo ? ' · ' + codigo : '') + (idDocumento ? ' · factura ' + idDocumento : '');
        document.getElementById('modal-alerta-pago').style.display = 'flex';
        setTimeout(() => document.getElementById('alerta_fecha').focus(), 100);
    }

    function cerrarModalAlertaPago() {
        document.getElementById('modal-alerta-pago').style.display = 'none';
    }

    async function enviarAlertaPago(fechaAlerta) {
        const payload = {
            id_documento: document.getElementById('alerta_id_documento').value,
            fecha_alerta: fechaAlerta || null,
            codigo_cliente: document.getElementById('alerta_codigo_cliente').value || null,
            nombre_cliente: document.getElementById('alerta_nombre_cliente').value || null,
            sede: document.getElementById('alerta_sede').value || null,
            saldo_usd: document.getElementById('alerta_saldo_usd').value || null,
        };
        const res = await fetch(`{{ route('cobranza.guardar_alerta_pago') }}`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            },
            body: JSON.stringify(payload)
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.success) {
            throw new Error(data.message || 'No se pudo guardar la alerta');
        }
        return data;
    }

    async function guardarAlertaPago(e) {
        e.preventDefault();
        const fecha = document.getElementById('alerta_fecha').value;
        if (!fecha) {
            alert('Elige la fecha en que deben cancelar la deuda.');
            return;
        }
        const btn = e.target.querySelector('button[type="submit"]');
        const originalText = btn.innerText;
        btn.innerText = 'Guardando...';
        btn.disabled = true;
        try {
            await enviarAlertaPago(fecha);
            window.location.reload();
        } catch (err) {
            alert(err.message || 'Error al guardar la alerta');
            btn.innerText = originalText;
            btn.disabled = false;
        }
    }

    async function quitarAlertaPago() {
        if (!confirm('¿Quitar la alerta de pago de esta factura?')) return;
        try {
            await enviarAlertaPago(null);
            window.location.reload();
        } catch (err) {
            alert(err.message || 'Error al quitar la alerta');
        }
    }

    async function guardarNotaAnclada(e) {
        e.preventDefault();
        const id_documento = document.getElementById('nota_id_documento').value;
        const nota = document.getElementById('nota_texto').value;

        try {
            const btn = e.target.querySelector('button[type="submit"]');
            const originalText = btn.innerText;
            btn.innerText = 'Guardando...';
            btn.disabled = true;

            const res = await fetch(`{{ route('cobranza.guardar_nota') }}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                },
                body: JSON.stringify({ id_documento, nota })
            });

            if (res.ok) {
                window.location.reload();
            } else {
                alert('Error al guardar la nota');
                btn.innerText = originalText;
                btn.disabled = false;
            }
        } catch (error) {
            console.error('Error:', error);
            alert('Ocurrió un error al guardar');
        }
    }

    function abrirModalIntermediario(idDocumento, codigoCliente, cliente, codigo, nombre) {
        document.getElementById('inter_id_documento').value = idDocumento;
        document.getElementById('inter_codigo_cliente').value = codigoCliente;
        document.getElementById('inter_factura').textContent = 'Factura ' + idDocumento + ' de ' + cliente;
        document.getElementById('inter_buscar').value = '';
        document.getElementById('inter_codigo').value = codigo || '';
        document.getElementById('inter_nombre').value = nombre || '';
        document.getElementById('modal-intermediario').style.display = 'flex';
        setTimeout(() => document.getElementById('inter_buscar').focus(), 100);
    }

    function cerrarModalIntermediario() {
        document.getElementById('modal-intermediario').style.display = 'none';
    }

    function elegirIntermediario(valor) {
        const partes = String(valor || '').split(' · ');
        if (partes.length >= 2) {
            document.getElementById('inter_codigo').value = partes[0].trim();
            document.getElementById('inter_nombre').value = partes.slice(1).join(' · ').trim();
        }
    }

    async function guardarIntermediario(e) {
        e.preventDefault();
        const btn = e.target.querySelector('button[type="submit"]');
        btn.disabled = true;
        try {
            const res = await fetch(`{{ route('cobranza.guardar_intermediario') }}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                },
                body: JSON.stringify({
                    id_documento: document.getElementById('inter_id_documento').value,
                    codigo_cliente: document.getElementById('inter_codigo_cliente').value,
                    codigo_intermediario: document.getElementById('inter_codigo').value,
                    nombre_intermediario: document.getElementById('inter_nombre').value,
                })
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok && data.success) {
                window.location.reload();
                return;
            }
            alert(data.message || 'No se pudo guardar el intermediario.');
        } catch (err) {
            alert('Error de conexión');
        }
        btn.disabled = false;
    }

    async function cargarLlamadas(codigo) {
        const list = document.getElementById('historialLlamadasList');
        const countEl = document.getElementById('llamadas-count');
        list.innerHTML = '<div style="text-align:center; padding:20px; color:#64748b;"><div style="font-size:1.5rem;margin-bottom:6px;">⏳</div>Cargando...</div>';
        
        try {
            const res = await fetch(`/cobranza/${encodeURIComponent(codigo)}/llamadas`);
            const data = await res.json();
            
            if (data.length === 0) {
                if (countEl) countEl.textContent = '0 registros';
                list.innerHTML = '<div style="text-align:center; padding:30px; color:#94a3b8; border: 2px dashed #e2e8f0; border-radius:12px;"><div style="font-size:2rem;margin-bottom:8px;">📵</div><div style="font-weight:600;">Sin llamadas registradas</div><div style="font-size:0.82rem;margin-top:4px;">Registra la primera llamada arriba</div></div>';
                return;
            }

            if (countEl) countEl.textContent = data.length + ' registro' + (data.length !== 1 ? 's' : '');
            
            let html = '';
            data.forEach(ll => {
                const fecha = new Date(ll.fecha_llamada + 'Z').toLocaleString('es-VE', { year:'numeric', month:'2-digit', day:'2-digit', hour:'2-digit', minute:'2-digit' });
                const userName = ll.user ? ll.user.name : 'Desconocido';
                const initials = userName.split(' ').map(n=>n[0]).join('').substring(0,2).toUpperCase();
                html += `
                <div style="background:white; padding:14px 16px; border-radius:10px; border:1px solid #e2e8f0; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:10px;">
                        <div style="display:flex; align-items:center; gap:10px;">
                            <div style="width:34px; height:34px; border-radius:50%; background: linear-gradient(135deg,#3b82f6,#2563eb); color:white; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:0.78rem; flex-shrink:0;">${initials}</div>
                            <div>
                                <div style="font-weight:700; font-size:0.88rem; color:#1e293b;">${userName}</div>
                                <div style="font-size:0.75rem; color:#94a3b8;">📅 ${fecha}</div>
                            </div>
                        </div>
                        <button onclick="eliminarLlamada(${ll.id}, this)" title="Eliminar llamada" style="background: #fef2f2; border: 1px solid #fca5a5; color: #dc2626; border-radius:6px; cursor:pointer; font-size:0.75rem; padding:3px 8px; white-space:nowrap;">🗑 Borrar</button>
                    </div>
                    <div style="font-size:0.9rem; color:#334155; white-space:pre-wrap; line-height:1.5; background:#f8fafc; padding:10px 12px; border-radius:8px; border-left: 3px solid #3b82f6;">${ll.descripcion}</div>
                </div>`;
            });
            list.innerHTML = html;
        } catch (e) {
            list.innerHTML = '<div style="color:red; padding:10px; text-align:center;">⚠️ Error al cargar historial.</div>';
        }
    }

    async function guardarLlamada(e) {
        e.preventDefault();
        const codigo = document.getElementById('llamada_codigo_cliente').value;
        const btn = e.target.querySelector('button[type="submit"]');
        btn.disabled = true;
        btn.innerText = '⏳ Guardando...';

        try {
            const res = await fetch(`/cobranza/${encodeURIComponent(codigo)}/llamadas`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({
                    descripcion: document.getElementById('llamada_descripcion').value,
                    fecha_llamada: document.getElementById('llamada_fecha').value
                })
            });
            const data = await res.json();
            if (data.success) {
                document.getElementById('llamada_descripcion').value = '';
                cargarLlamadas(codigo);
            } else {
                alert('Error al guardar');
            }
        } catch (err) {
            alert('Error de conexión');
        }
        btn.disabled = false;
        btn.innerText = 'Guardar';
    }

    async function eliminarLlamada(id, btn) {
        if (!confirm('¿Eliminar esta llamada del historial?')) return;
        const originalText = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '⏳';
        try {
            const res = await fetch(`/cobranza/llamadas/${id}`, {
                method: 'DELETE',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json'
                }
            });
            const data = await res.json();
            if (data.success) {
                const codigo = document.getElementById('llamada_codigo_cliente').value;
                cargarLlamadas(codigo);
            } else {
                alert('Error al eliminar');
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
        } catch (err) {
            alert('Error de conexión');
            btn.disabled = false;
            btn.innerHTML = originalText;
        }
    }

    let estadoCuentaCodigo = null;

    function descargarEstadoCuentaPdf(detallado) {
        if (!estadoCuentaCodigo) return;
        const q = detallado ? '?detalle=1' : '';
        window.location.href = `/cobranza/cliente/${encodeURIComponent(estadoCuentaCodigo)}/estado-cuenta/pdf${q}`;
    }

    function descargarEstadoCuentaExcel() {
        if (!estadoCuentaCodigo) return;
        window.location.href = `/cobranza/cliente/${encodeURIComponent(estadoCuentaCodigo)}/estado-cuenta/excel`;
    }

    async function abrirModalEstadoCuenta(codigoCliente, cliente) {
        estadoCuentaCodigo = codigoCliente;
        document.getElementById('modal-estado-cuenta').style.display = 'flex';
        document.getElementById('modalEstadoCuentaTitle').innerText = 'Estado de cuenta';
        const list = document.getElementById('estadoCuentaList');
        list.innerHTML = '<div style="text-align:center; padding:20px; color:#64748b;">Cargando estado de cuenta...</div>';

        if (!codigoCliente) {
            list.innerHTML = '<div style="text-align:center; padding:20px; color:#64748b;">No hay código de cliente para armar el estado de cuenta.</div>';
            return;
        }

        const money = (n) => n == null || n === '' ? '—' : '$' + Number(n).toLocaleString('es-VE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const esc = (s) => String(s || '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

        try {
            const res = await fetch(`/cobranza/cliente/${encodeURIComponent(codigoCliente)}/estado-cuenta`, {
                headers: { 'Accept': 'application/json' }
            });
            const data = await res.json();
            if (!res.ok || data.ok === false) {
                list.innerHTML = `<div style="text-align:center; padding:20px; color:#b91c1c;">${esc(data.message || 'No se pudo armar el estado de cuenta.')}</div>`;
                return;
            }

            const movimientos = data.movimientos || [];
            const estadoFac = data.estado_facturas || [];
            const resumen = data.resumen || {};
            const totales = data.totales || {};
            const empresa = data.empresa || {};
            const periodo = (data.periodo && data.periodo.texto) ? data.periodo.texto : (data.fecha_sync || '—');

            if (!movimientos.length && !estadoFac.length) {
                list.innerHTML = '<div style="text-align:center; padding:20px; color:#64748b;">No hay renglones sincronizados para este cliente.<br><small>El sincronizador de la tienda tiene que tener el módulo de cobranzas activo.</small></div>';
                return;
            }

            const fmtCant = (n) => {
                if (n == null || n === '') return '—';
                const v = Number(n);
                if (!Number.isFinite(v)) return '—';
                return Math.abs(v % 1) < 0.001 ? String(Math.round(v)) : v.toLocaleString('es-VE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            };
            const fmtNetoDesc = (mov) => {
                if (mov.descuento == null || Number(mov.descuento) < 0.01) return '';
                return mov.total_factura != null ? money(mov.total_factura) : '';
            };
            let movHtml = '';
            movimientos.forEach((mov) => {
                const esAbono = mov.tipo === 'abono';
                const esProd = mov.tipo === 'producto';
                const docBadge = esAbono
                    ? `<span style="display:inline-block;padding:1px 7px;border-radius:4px;font-size:.72rem;font-weight:800;color:#15803d;background:#dcfce7;">PAG</span>`
                    : (esProd ? '' : `<span style="display:inline-block;padding:1px 7px;border-radius:4px;font-size:.72rem;font-weight:800;color:#b45309;background:#ffedd5;">${esc(mov.doc || 'FAC')}</span>`);
                const totalLinea = esProd && mov.total != null ? money(mov.total) : '—';
                movHtml += `
                    <tr style="${esAbono || esProd ? 'background:#f8fafc;' : ''}">
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb; white-space:nowrap;${esProd ? 'color:#94a3b8;font-size:.8rem;' : ''}">${esProd ? '' : esc(mov.fecha || '')}</td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb;">${docBadge}</td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb; font-weight:700; font-variant-numeric:tabular-nums;">${esProd ? '' : esc(mov.numero || '')}</td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb;${esProd ? 'padding-left:18px;color:#475569;' : ''}">
                            ${esc(mov.descripcion || '')}
                            ${!esProd && mov.sede ? `<span style="color:#94a3b8;"> · ${esc(mov.sede)}</span>` : ''}
                        </td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap; color:${esProd ? '#334155' : '#94a3b8'};">${esProd ? fmtCant(mov.cantidad) : '—'}</td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap; color:${esProd ? '#334155' : '#94a3b8'};">${esProd && mov.precio != null ? money(mov.precio) : '—'}</td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap; color:#64748b; font-weight:700;">${totalLinea}</td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap; color:#b45309; font-weight:700;">${esProd || esAbono ? '—' : (mov.total != null ? money(mov.total) : (mov.total_factura != null ? money(mov.total_factura) : '—'))}</td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap; color:#7c3aed; font-weight:700;">${esProd || esAbono ? '' : fmtNetoDesc(mov)}</td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap; color:#15803d; font-weight:700;">${mov.pagado != null ? money(mov.pagado) : '—'}</td>
                        <td style="padding:8px 8px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap; color:#b91c1c; font-weight:800;">${esProd ? '' : money(mov.saldo_acumulado)}</td>
                    </tr>`;
            });

            let facHtml = '';
            estadoFac.forEach((f) => {
                facHtml += `
                    <tr>
                        <td style="padding:8px 10px; border-bottom:1px solid #e5e7eb;">
                            <strong>${esc(f.factura || '')}</strong>
                            ${f.sede ? `<span style="color:#94a3b8;"> · ${esc(f.sede)}</span>` : ''}
                        </td>
                        <td style="padding:8px 10px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap;">${money(f.total)}</td>
                        <td style="padding:8px 10px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap; color:#15803d;">${money(f.abonado)}</td>
                        <td style="padding:8px 10px; border-bottom:1px solid #e5e7eb; text-align:right; white-space:nowrap; color:#b91c1c; font-weight:800;">${money(f.pendiente)}</td>
                    </tr>`;
            });

            list.innerHTML = `
                <div style="background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:18px 20px; margin-bottom:14px;">
                    <div style="text-align:center; border-bottom:2px solid #1e3a8a; padding-bottom:12px; margin-bottom:14px;">
                        <div style="font-size:1.15rem; font-weight:800; color:#1e3a8a; letter-spacing:.02em;">${esc(empresa.razon_social || 'Empresa')}</div>
                        ${empresa.rif ? `<div style="color:#64748b; font-size:.85rem; margin-top:2px;">RIF ${esc(empresa.rif)}</div>` : ''}
                        ${(empresa.direccion || []).length ? `<div style="color:#94a3b8; font-size:.75rem; margin-top:2px;">${(empresa.direccion || []).map(esc).join(' · ')}</div>` : ''}
                    </div>
                    <div style="text-align:center; font-size:.95rem; font-weight:800; text-transform:uppercase; letter-spacing:.06em; color:#0f172a; margin-bottom:14px;">Estado de cuenta</div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px 24px; font-size:.92rem;">
                        <div><span style="color:#64748b;">Cliente:</span> <strong>${esc(data.cliente || cliente)}</strong></div>
                        <div style="text-align:right;"><span style="color:#64748b;">Período:</span> <strong>${esc(periodo)}</strong></div>
                        <div><span style="color:#64748b;">RIF / CI:</span> <strong>${esc(data.rif || data.codigo_cliente || codigoCliente)}</strong></div>
                        <div style="text-align:right;"><span style="color:#64748b;">Código:</span> <strong>${esc(data.codigo_cliente || codigoCliente)}</strong></div>
                    </div>
                    ${(data.intermedia_de || []).length ? `<div style="margin-top:10px; padding:8px 10px; background:#f5f3ff; border:1px solid #ddd6fe; border-radius:8px; color:#5b21b6; font-size:.82rem; font-weight:600;">Intermediario de: ${(data.intermedia_de || []).map(esc).join(', ')}</div>` : ''}
                    ${(data.intermediado_por || []).length ? `<div style="margin-top:8px; padding:8px 10px; background:#f5f3ff; border:1px solid #ddd6fe; border-radius:8px; color:#5b21b6; font-size:.82rem; font-weight:600;">Facturas llevadas por: ${(data.intermediado_por || []).map(esc).join(', ')}</div>` : ''}
                </div>

                <div style="margin:0 0 6px; font-size:.78rem; font-weight:800; color:#1e3a8a; text-transform:uppercase; letter-spacing:.04em;">Detalle de facturas y abonos</div>
                <div style="overflow-x:auto; background:#fff; border:1px solid #e2e8f0; border-radius:10px; margin-bottom:14px;">
                    <table style="width:100%; border-collapse:collapse; font-size:.84rem;">
                        <thead>
                            <tr style="background:#1e3a8a; color:#fff;">
                                <th style="padding:9px 8px; text-align:left;">Fecha</th>
                                <th style="padding:9px 8px; text-align:left;">Doc.</th>
                                <th style="padding:9px 8px; text-align:left;">N.º documento</th>
                                <th style="padding:9px 8px; text-align:left;">Descripción</th>
                                <th style="padding:9px 8px; text-align:right;">Cant.</th>
                                <th style="padding:9px 8px; text-align:right;">Precio regular</th>
                                <th style="padding:9px 8px; text-align:right;">Total</th>
                                <th style="padding:9px 8px; text-align:right;">Total factura</th>
                                <th style="padding:9px 8px; text-align:right;">Descuento</th>
                                <th style="padding:9px 8px; text-align:right;">Pagado</th>
                                <th style="padding:9px 8px; text-align:right;">Saldo acumulado</th>
                            </tr>
                        </thead>
                        <tbody>${movHtml || `<tr><td colspan="11" style="padding:16px; text-align:center; color:#94a3b8;">Sin movimientos</td></tr>`}</tbody>
                    </table>
                </div>

                <div style="margin:0 0 6px; font-size:.78rem; font-weight:800; color:#1e3a8a; text-transform:uppercase; letter-spacing:.04em;">Resumen de cuenta</div>
                <div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:10px; margin-bottom:14px;">
                    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px;">
                        <div style="font-size:.72rem; color:#64748b; text-transform:uppercase; font-weight:700;">Total facturado</div>
                        <div style="font-size:1.2rem; font-weight:800; color:#b45309; margin-top:4px;">${money(resumen.total_facturado)}</div>
                    </div>
                    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px;">
                        <div style="font-size:.72rem; color:#64748b; text-transform:uppercase; font-weight:700;">Total abonado</div>
                        <div style="font-size:1.2rem; font-weight:800; color:#15803d; margin-top:4px;">${money(resumen.total_abonado)}</div>
                    </div>
                    <div style="background:#fff; border:1px solid #fecaca; border-radius:10px; padding:12px 14px;">
                        <div style="font-size:.72rem; color:#64748b; text-transform:uppercase; font-weight:700;">Saldo pendiente por cobrar</div>
                        <div style="font-size:1.35rem; font-weight:900; color:#b91c1c; margin-top:4px;">${money(resumen.saldo_pendiente)}</div>
                    </div>
                </div>

                <div style="margin:0 0 6px; font-size:.78rem; font-weight:800; color:#1e3a8a; text-transform:uppercase; letter-spacing:.04em;">Estado de las facturas</div>
                <div style="overflow-x:auto; background:#fff; border:1px solid #e2e8f0; border-radius:10px;">
                    <table style="width:100%; border-collapse:collapse; font-size:.84rem;">
                        <thead>
                            <tr style="background:#1e3a8a; color:#fff;">
                                <th style="padding:9px 10px; text-align:left;">Factura</th>
                                <th style="padding:9px 10px; text-align:right;">Total</th>
                                <th style="padding:9px 10px; text-align:right;">Abonado</th>
                                <th style="padding:9px 10px; text-align:right;">Pendiente</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${facHtml || `<tr><td colspan="4" style="padding:16px; text-align:center; color:#94a3b8;">Sin facturas</td></tr>`}
                            ${estadoFac.length ? `
                            <tr style="background:#f1f5f9; font-weight:800;">
                                <td style="padding:9px 10px; border-top:2px solid #1e3a8a;">Total</td>
                                <td style="padding:9px 10px; border-top:2px solid #1e3a8a; text-align:right;">${money(resumen.total_facturado)}</td>
                                <td style="padding:9px 10px; border-top:2px solid #1e3a8a; text-align:right; color:#15803d;">${money(resumen.total_abonado)}</td>
                                <td style="padding:9px 10px; border-top:2px solid #1e3a8a; text-align:right; color:#b91c1c;">${money(resumen.saldo_pendiente)}</td>
                            </tr>` : ''}
                        </tbody>
                    </table>
                </div>
                ${totales.tasa_bcv > 1 ? `<div style="margin-top:10px; font-size:.78rem; color:#64748b;">Referencia BCV ${Number(totales.tasa_bcv).toLocaleString('es-VE', { maximumFractionDigits: 4 })} · Saldo aproximado Bs ${Number(totales.saldo_bs).toLocaleString('es-VE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</div>` : ''}
                ${Number(totales.saldo_intermediado || 0) > 0 ? `<div style="margin-top:6px; font-size:.78rem; color:#64748b;">Incluye propio ${money(totales.saldo_propio)} y como intermediario ${money(totales.saldo_intermediado)}.</div>` : ''}
            `;
        } catch (e) {
            console.error(e);
            list.innerHTML = '<div style="color:red; padding:10px;">Error al cargar el estado de cuenta.</div>';
        }
    }

    function imprimirEstadoCuenta() {
        const nodo = document.getElementById('estadoCuentaPrint');
        if (!nodo) return;
        const w = window.open('', 'edo-cuenta');
        if (!w) return;
        w.document.write('<!doctype html><html><head><title>Estado de cuenta</title><style>body{font-family:Arial,sans-serif;padding:18px;color:#111} table{width:100%;border-collapse:collapse;font-size:11px} th,td{border-bottom:1px solid #e5e7eb;padding:6px 8px;text-align:left} th{background:#1e3a8a;color:#fff}</style></head><body>' + nodo.innerHTML + '</body></html>');
        w.document.close();
        w.focus();
        w.print();
    }

    function cerrarModalEstadoCuenta() {
        document.getElementById('modal-estado-cuenta').style.display = 'none';
    }

    function openImportModal() {
        const modal = document.getElementById('import-modal');
        modal.style.display = 'flex';
        // Evitar scroll en el body
        document.body.style.overflow = 'hidden';
    }

    function closeImportModal() {
        const modal = document.getElementById('import-modal');
        modal.style.display = 'none';
        // Restaurar scroll
        document.body.style.overflow = '';
    }

    // Cerrar si hace clic fuera de la caja blanca
    document.getElementById('import-modal').addEventListener('click', function(e) {
        if (e.target === this) {
            closeImportModal();
        }
    });

    document.querySelectorAll('.client-row').forEach(row => {
        row.addEventListener('dblclick', function() {
            const codigo = this.dataset.codigo;
            const cliente = this.dataset.cliente;
            const isPersonal = this.dataset.personal === '1';
            
            const accion = isPersonal ? 'DESMARCAR' : 'MARCAR';
            
            if (confirm(`¿Deseas ${accion} al cliente ${cliente} (${codigo}) como PERSONAL para identificarlo en el reporte?`)) {
                fetch('{{ route('cobranza.marcar_personal') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({ codigo: codigo, cliente: cliente })
                })
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        alert(data.message);
                        window.location.reload();
                    } else {
                        alert('Error al procesar la solicitud.');
                    }
                })
                .catch(err => {
                    console.error(err);
                    alert('Error en la petición.');
                });
            }
        });
    });

    async function marcarPagado(idDocumento, btn) {
        if (!confirm('¿Estás seguro de querer marcar este documento como pagado manualmente? Esto lo ocultará de las estadísticas y listados de cobranza.')) {
            return;
        }

        const originalText = btn.innerText;
        btn.disabled = true;
        btn.innerText = '...';

        try {
            const response = await fetch("{{ route('cobranza.marcar_pagado') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ id_documento: idDocumento })
            });

            const res = await response.json();
            if (res.success) {
                // Remove row and reload to update totals
                btn.closest('tr').remove();
                window.location.reload();
            } else {
                alert(res.message || 'Error al marcar como pagado');
                btn.disabled = false;
                btn.innerText = originalText;
            }
        } catch (err) {
            console.error(err);
            alert('Error de conexión');
            btn.disabled = false;
            btn.innerText = originalText;
        }
    }

    async function marcarApartado(idDocumento, btn) {
        const ya = (btn.innerText || '').includes('✓');
        if (!confirm(ya
            ? '¿Quitar esta deuda de APARTADO? Volverá a contarse en Crítico / Moroso / Reciente.'
            : '¿Marcar esta deuda como APARTADO? Aparecerá en el indicador APARTADO de arriba.')) {
            return;
        }
        const originalText = btn.innerText;
        btn.disabled = true;
        btn.innerText = '...';
        try {
            const response = await fetch("{{ route('cobranza.marcar_apartado') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ id_documento: idDocumento })
            });
            const res = await response.json();
            if (res.success) {
                window.location.reload();
            } else {
                alert(res.message || 'Error al marcar como apartado');
                btn.disabled = false;
                btn.innerText = originalText;
            }
        } catch (err) {
            console.error(err);
            alert('Error de conexión');
            btn.disabled = false;
            btn.innerText = originalText;
        }
    }

    async function marcarVentasMayor(idDocumento, btn) {
        const ya = (btn.innerText || '').includes('✓');
        if (!confirm(ya
            ? '¿Quitar esta deuda de VENTAS AL MAYOR? Volverá a contarse en Crítico / Moroso / Reciente.'
            : '¿Marcar esta deuda como VENTAS AL MAYOR? Aparecerá en el indicador VENTAS AL MAYOR de arriba.')) {
            return;
        }
        const originalText = btn.innerText;
        btn.disabled = true;
        btn.innerText = '...';
        try {
            const response = await fetch("{{ route('cobranza.marcar_ventas_mayor') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ id_documento: idDocumento })
            });
            const res = await response.json();
            if (res.success) {
                window.location.reload();
            } else {
                alert(res.message || 'Error al marcar como ventas al mayor');
                btn.disabled = false;
                btn.innerText = originalText;
            }
        } catch (err) {
            console.error(err);
            alert('Error de conexión');
            btn.disabled = false;
            btn.innerText = originalText;
        }
    }
    function toggleBreakdown(estatus) {
        const rowReg = document.getElementById('breakdown-' + estatus + '-regulares');
        const rowPer = document.getElementById('breakdown-' + estatus + '-personales');
        const arrow  = document.getElementById('arrow-' + estatus);
        if (!rowReg) return;
        const isOpen = rowReg.style.display !== 'none';
        rowReg.style.display = isOpen ? 'none' : '';
        rowPer.style.display = isOpen ? 'none' : '';
        if (arrow) arrow.textContent = isOpen ? '▶' : '▼';
    }
</script>
@endpush
