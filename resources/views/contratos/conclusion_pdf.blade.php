<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Conclusión {{ $contrato->numero_contrato }}</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 11px; color: #1e293b; }
        .header { width: 100%; border-bottom: 3px solid #1e3a8a; padding-bottom: 12px; margin-bottom: 18px; }
        .header td { vertical-align: middle; }
        .brand { font-size: 18px; font-weight: 800; color: #1e3a8a; letter-spacing: 0.5px; }
        .subtitle { color: #64748b; font-size: 12px; margin-top: 2px; }
        .badge {
            display: inline-block; background: #059669; color: #fff; padding: 4px 10px;
            border-radius: 4px; font-weight: 700; font-size: 10px; letter-spacing: 0.6px;
        }
        table.info { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        table.info td { border: 1px solid #e2e8f0; padding: 7px 10px; }
        .lbl { background: #f1f5f9; width: 160px; font-weight: bold; color: #475569; text-transform: uppercase; font-size: 9px; }
        .box { border: 1px solid #e2e8f0; border-radius: 6px; padding: 12px; margin-bottom: 14px; }
        .box h3 { color: #1e3a8a; font-size: 12px; margin-bottom: 8px; }
        .grid { width: 100%; border-collapse: collapse; }
        .grid td { width: 25%; padding: 8px; border: 1px solid #e2e8f0; text-align: center; }
        .grid .k { font-size: 9px; color: #64748b; text-transform: uppercase; }
        .grid .v { font-size: 14px; font-weight: 700; color: #0f172a; margin-top: 3px; }
        .ok { color: #059669; }
        .warn { color: #b45309; }
        .footer { margin-top: 28px; font-size: 9px; color: #94a3b8; text-align: center; }
        .firmas { width: 100%; margin-top: 40px; }
        .firmas td { width: 50%; text-align: center; padding-top: 40px; }
        .linea { border-top: 1px solid #94a3b8; width: 70%; margin: 0 auto 6px; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td style="width:110px;">
                @if($logo)
                    <img src="{{ $logo }}" alt="Grupo Jenu" style="width:95px; height:auto;">
                @endif
            </td>
            <td style="text-align:center;">
                <div class="brand">GRUPO JENU</div>
                <div class="subtitle">Reporte de conclusión del préstamo</div>
            </td>
            <td style="width:130px; text-align:right;">
                <span class="badge">PAGADO / CONCLUIDO</span>
                <div style="margin-top:6px; color:#64748b;">{{ optional($contrato->concluido_at)->format('d/m/Y H:i') }}</div>
            </td>
        </tr>
    </table>

    <table class="info">
        <tr>
            <td class="lbl">Contrato</td>
            <td>{{ $contrato->numero_contrato }}</td>
            <td class="lbl">Cliente</td>
            <td>{{ $contrato->cliente }}</td>
        </tr>
        <tr>
            <td class="lbl">Sede</td>
            <td>{{ $contrato->sede ?: '—' }}</td>
            <td class="lbl">Asesor</td>
            <td>{{ $contrato->responsable?->name ?? '—' }}</td>
        </tr>
        <tr>
            <td class="lbl">Fecha inicio</td>
            <td>{{ optional($resumen['fecha_inicio'])->format('d/m/Y') ?? '—' }}</td>
            <td class="lbl">Último pago</td>
            <td>
                @php $fu = $resumen['fecha_ultimo_pago']; @endphp
                {{ $fu ? \Illuminate\Support\Carbon::parse($fu)->format('d/m/Y') : '—' }}
            </td>
        </tr>
        <tr>
            <td class="lbl">Frecuencia</td>
            <td>{{ $contrato->frecuencia }}</td>
            <td class="lbl">Interés</td>
            <td>{{ number_format((float)$contrato->interes_porcentaje * 100, 2) }}%</td>
        </tr>
    </table>

    <table class="grid" style="margin-bottom:16px;">
        <tr>
            <td>
                <div class="k">Capital</div>
                <div class="v">${{ number_format($resumen['capital_inicial'], 2) }}</div>
            </td>
            <td>
                <div class="k">Pagado en cuotas</div>
                <div class="v">${{ number_format($resumen['pagado_cuotas'], 2) }}</div>
            </td>
            <td>
                <div class="k">Abono capital</div>
                <div class="v">${{ number_format($resumen['abono_capital'], 2) }}</div>
            </td>
            <td>
                <div class="k">Total pagado</div>
                <div class="v ok">${{ number_format($resumen['total_pagado'], 2) }}</div>
            </td>
        </tr>
        <tr>
            <td colspan="2">
                <div class="k">Cuotas pagadas</div>
                <div class="v">{{ $resumen['cuotas_pagadas'] }} / {{ $resumen['total_cuotas'] }}</div>
            </td>
            <td colspan="2">
                <div class="k">Saldo pendiente</div>
                <div class="v ok">${{ number_format($resumen['saldo_pendiente'], 2) }}</div>
            </td>
        </tr>
    </table>

    <div class="box">
        <h3>Garantía</h3>
        <table class="info" style="margin:0;">
            <tr>
                <td class="lbl">Descripción</td>
                <td>
                    @if($contrato->garantiaRegistro)
                        {{ $contrato->garantiaRegistro->resumen() }}
                        ({{ $contrato->garantiaRegistro->tipoLabel() }})
                    @else
                        {{ $contrato->garantia ?: '—' }}
                    @endif
                </td>
            </tr>
            @if($contrato->garantiaRegistro && $contrato->garantiaRegistro->tipo === 'vehiculo')
                <tr>
                    <td class="lbl">Vehículo</td>
                    <td>
                        {{ $contrato->garantiaRegistro->marca }} {{ $contrato->garantiaRegistro->modelo }}
                        · Placa {{ $contrato->garantiaRegistro->placa }}
                        @if($contrato->garantiaRegistro->anio) · {{ $contrato->garantiaRegistro->anio }} @endif
                    </td>
                </tr>
            @endif
            @if($contrato->garantiaRegistro && $contrato->garantiaRegistro->tipo === 'inmueble' && $contrato->garantiaRegistro->propiedad)
                <tr>
                    <td class="lbl">Propiedad</td>
                    <td>
                        {{ $contrato->garantiaRegistro->propiedad->nombre }}
                        @if($contrato->garantiaRegistro->propiedad->codigo)
                            ({{ $contrato->garantiaRegistro->propiedad->codigo }})
                        @endif
                        @if($contrato->garantiaRegistro->propiedad->direccion)
                            — {{ $contrato->garantiaRegistro->propiedad->direccion }}
                        @endif
                    </td>
                </tr>
            @endif
            <tr>
                <td class="lbl">Entrega</td>
                <td>
                    @if($contrato->garantia_entregada === true)
                        <span class="ok"><strong>SÍ — Entregada al cliente</strong></span>
                    @elseif($contrato->garantia_entregada === false)
                        <span class="warn"><strong>NO — Retenida</strong> (disponible para otro préstamo)</span>
                    @else
                        —
                    @endif
                </td>
            </tr>
        </table>
    </div>

    @if($contrato->conclusion_notas)
        <div class="box">
            <h3>Notas</h3>
            <div>{{ $contrato->conclusion_notas }}</div>
        </div>
    @endif

    <table class="firmas">
        <tr>
            <td>
                <div class="linea"></div>
                Cliente / Receptor
            </td>
            <td>
                <div class="linea"></div>
                Grupo Jenu
                <div style="font-size:9px; color:#64748b; margin-top:4px;">
                    {{ $contrato->concluidoPor?->name ?? '—' }}
                </div>
            </td>
        </tr>
    </table>

    <div class="footer">
        Documento generado el {{ now()->format('d/m/Y H:i') }} · Grupo Jenu · Conclusión de préstamo {{ $contrato->numero_contrato }}
    </div>
</body>
</html>
