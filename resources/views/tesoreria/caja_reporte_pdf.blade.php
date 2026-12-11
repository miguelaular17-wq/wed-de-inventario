<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Caja Principal Tesorería · {{ $esBs ? 'Bolívares' : 'Divisas' }}</title>
<style>
    @page { margin: 22px 24px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1e293b; margin: 0; }
    .hdr { border-bottom: 2px solid #0f172a; padding-bottom: 8px; margin-bottom: 12px; }
    .hdr-table { width: 100%; border-collapse: collapse; }
    .hdr-title { font-size: 15px; font-weight: bold; color: #0f172a; margin: 0; }
    .hdr-sub { font-size: 10px; color: #475569; margin: 2px 0 0; }
    .hdr-meta { text-align: right; font-size: 9px; color: #475569; }
    .summary { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 12px; }
    .summary td { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 4px; padding: 7px 9px; vertical-align: top; }
    .sum-lbl { font-size: 8px; text-transform: uppercase; color: #64748b; font-weight: bold; letter-spacing: .4px; }
    .sum-val { font-size: 12px; font-weight: bold; margin-top: 3px; color: #0f172a; }
    .pos { color: #15803d; }
    .neg { color: #b91c1c; }
    table.movs { width: 100%; border-collapse: collapse; font-size: 9.2px; }
    table.movs th { background: #0f172a; color: #fff; padding: 6px 6px; text-align: left; font-size: 8.2px; text-transform: uppercase; letter-spacing: .3px; }
    table.movs td { padding: 5px 6px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    table.movs tr:nth-child(even) td { background: #f8fafc; }
    .num, table.movs th.num, table.movs td.num { text-align: right; white-space: nowrap; }
    .center, table.movs th.center, table.movs td.center { text-align: center; white-space: nowrap; }
    .badge-in { color: #15803d; font-weight: bold; }
    .badge-out { color: #b91c1c; font-weight: bold; }
    .muted { color: #64748b; font-size: 8.2px; }
    .tfoot td { background: #e2e8f0 !important; font-weight: bold; border-top: 2px solid #0f172a; }
    .empty { text-align: center; padding: 18px; color: #64748b; }
    .desglose { margin-top: 3px; padding: 4px 6px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 3px; }
    .desglose-title { font-size: 7.5px; font-weight: bold; color: #047857; text-transform: uppercase; margin-bottom: 2px; }
    .desglose table { width: 100%; border-collapse: collapse; font-size: 7.8px; }
    .desglose td { padding: 1px 3px; border: 0; background: transparent !important; }
    .desglose .sede { font-weight: bold; color: #0f766e; }
    .desglose .caja { padding-left: 10px; color: #334155; }
</style>
</head>
<body>
@php
    $fmt = function (string $moneda, ?float $v): string {
        if ($v === null) return '—';
        $n = number_format($v, 2, ',', '.');
        if ($moneda === 'BS') return 'Bs. '.$n;
        return $moneda === 'EUR' ? '€'.$n : '$'.$n;
    };
    $desdeFmt = \Carbon\Carbon::parse($desde)->format('d/m/Y');
    $hastaFmt = \Carbon\Carbon::parse($hasta)->format('d/m/Y');
@endphp

@php
    $logoIzq = is_file(public_path('images/logo_izq.png')) ? 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('images/logo_izq.png'))) : null;
    $logoDer = is_file(public_path('images/logo_der.png')) ? 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('images/logo_der.png'))) : null;
@endphp

<div class="hdr">
    <table class="hdr-table">
        <tr>
            @if($logoIzq)
                <td style="width:170px; vertical-align:middle; text-align:left;">
                    <img src="{{ $logoIzq }}" alt="Logos Izquierda" style="height:46px; width:auto;">
                </td>
            @endif
            <td style="vertical-align:middle; text-align:center;">
                <p class="hdr-title">Caja Principal Tesorería — {{ $esBs ? 'Bolívares (Bs)' : 'Divisas (USD / EUR)' }}</p>
                <p class="hdr-sub">Movimientos cronológicos de ingresos y egresos · Período: {{ $desdeFmt }}{{ $desde !== $hasta ? ' al '.$hastaFmt : '' }}</p>
                <p class="hdr-sub" style="font-size:8.5px;">Generado: {{ $generadoEn }} · Total movimientos: {{ count($filas) }}</p>
            </td>
            @if($logoDer)
                <td style="width:170px; vertical-align:middle; text-align:right;">
                    <img src="{{ $logoDer }}" alt="Logos Derecha" style="height:46px; width:auto;">
                </td>
            @endif
        </tr>
    </table>
</div>

@if($esBs)
    <table class="summary">
        <tr>
            <td>
                <div class="sum-lbl">Saldo inicial</div>
                <div class="sum-val">{{ $fmt('BS', $saldoInicial['BS']) }}</div>
            </td>
            <td>
                <div class="sum-lbl">Total ingresos</div>
                <div class="sum-val pos">+{{ $fmt('BS', $totales['BS']['ingresos']) }}</div>
            </td>
            <td>
                <div class="sum-lbl">Total egresos</div>
                <div class="sum-val neg">−{{ $fmt('BS', $totales['BS']['egresos']) }}</div>
            </td>
            <td>
                <div class="sum-lbl">Saldo final</div>
                <div class="sum-val">{{ $fmt('BS', $saldoFinal['BS']) }}</div>
            </td>
        </tr>
    </table>
@else
    <table class="summary">
        <tr>
            <td>
                <div class="sum-lbl">Saldo inicial</div>
                <div class="sum-val">{{ $fmt('USD', $saldoInicial['USD']) }} · {{ $fmt('EUR', $saldoInicial['EUR']) }}</div>
            </td>
            <td>
                <div class="sum-lbl">Total ingresos</div>
                <div class="sum-val pos">+{{ $fmt('USD', $totales['USD']['ingresos']) }} · +{{ $fmt('EUR', $totales['EUR']['ingresos']) }}</div>
            </td>
            <td>
                <div class="sum-lbl">Total egresos</div>
                <div class="sum-val neg">−{{ $fmt('USD', $totales['USD']['egresos']) }} · −{{ $fmt('EUR', $totales['EUR']['egresos']) }}</div>
            </td>
            <td>
                <div class="sum-lbl">Saldo final</div>
                <div class="sum-val">{{ $fmt('USD', $saldoFinal['USD']) }} · {{ $fmt('EUR', $saldoFinal['EUR']) }}</div>
            </td>
        </tr>
    </table>
@endif

<table class="movs">
    <thead>
        <tr>
            <th style="width:62px;">Fecha</th>
            <th style="width:52px;">Tipo</th>
            @unless($esBs)
                <th style="width:42px;" class="center">Mon.</th>
            @endunless
            <th style="width:110px;">Tipo de gasto / Beneficiario</th>
            <th>Concepto</th>
            <th style="width:85px;">Referencia</th>
            <th style="width:88px;" class="num">Ingreso</th>
            <th style="width:88px;" class="num">Egreso</th>
            <th style="width:94px;" class="num">Saldo</th>
        </tr>
    </thead>
    <tbody>
        @forelse($filas as $f)
            @php
                $m = $f['mov'];
                $mon = $f['moneda'];
                $sedeTxt = $m->sede ? ($etiquetas[$m->sede] ?? $m->sede) : null;
            @endphp
            <tr>
                <td style="white-space:nowrap;">{{ $m->fecha?->format('d/m/Y') }}</td>
                <td>
                    @if($m->esIngreso())
                        <span class="badge-in">Ingreso</span>
                    @else
                        <span class="badge-out">Egreso</span>
                    @endif
                </td>
                @unless($esBs)
                    <td class="center">{{ $mon }}</td>
                @endunless
                <td>
                    @if($m->tipo_gasto)<div><strong>{{ $m->tipo_gasto }}</strong></div>@endif
                    @if($m->beneficiario)<div>{{ $m->beneficiario }}</div>@endif
                    @if($sedeTxt)<div class="muted">{{ $sedeTxt }}</div>@endif
                    @if($m->placa_vehiculo)<div class="muted">Placa: {{ $m->placa_vehiculo }}</div>@endif
                    @if(!$m->tipo_gasto && !$m->beneficiario && !$sedeTxt && !$m->placa_vehiculo)
                        <span class="muted">—</span>
                    @endif
                </td>
                <td>
                    {{ $m->concepto }}
                    @if($m->esDeCuadre() && $m->detalles && $m->detalles->isNotEmpty())
                        @php $porSedePdf = $m->detalles->groupBy(fn ($d) => $d->sede ?: 'SIN SEDE'); @endphp
                        <div class="desglose">
                            <div class="desglose-title">Desglose · arqueado el {{ $m->fecha?->format('d/m/Y') }} (se indica el día de cada caja)</div>
                            <table>
                                @foreach($porSedePdf as $sedeNombre => $items)
                                    <tr>
                                        <td class="sede">{{ $etiquetas[$sedeNombre] ?? $sedeNombre }}</td>
                                        <td class="num pos" style="font-weight:bold;">{{ $fmt($mon, round($items->sum('monto'), 2)) }}</td>
                                    </tr>
                                    @foreach($items as $d)
                                        @php
                                            $cajaTxt = $d->cuadre?->descripcion_caja ?: ($d->codigo_caja ?: 'Caja');
                                            $cajeraTxt = $d->cuadre?->usuario_nombre;
                                            $diaCaja = $d->cuadre?->fecha_cierre?->format('d/m/Y');
                                        @endphp
                                        <tr>
                                            <td class="caja">
                                                {{ $cajaTxt }}
                                                @if($cajeraTxt)
                                                    · {{ $cajeraTxt }}
                                                @endif
                                                @if($diaCaja)
                                                    · <strong>del {{ $diaCaja }}</strong>
                                                @endif
                                            </td>
                                            <td class="num pos">{{ $fmt($mon, (float) $d->monto) }}</td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            </table>
                        </div>
                    @endif
                </td>
                <td>{{ $m->referencia ?: '—' }}</td>
                <td class="num {{ $f['ingreso'] !== null ? 'pos' : 'muted' }}">{{ $fmt($mon, $f['ingreso']) }}</td>
                <td class="num {{ $f['egreso'] !== null ? 'neg' : 'muted' }}">{{ $fmt($mon, $f['egreso']) }}</td>
                <td class="num"><strong>{{ $fmt($mon, $f['saldo_linea']) }}</strong></td>
            </tr>
        @empty
            <tr>
                <td colspan="{{ $esBs ? 8 : 9 }}" class="empty">No hay movimientos registrados en este período.</td>
            </tr>
        @endforelse
    </tbody>
    @if(count($filas) > 0)
        <tfoot>
            @if($esBs)
                <tr class="tfoot">
                    <td colspan="5">Totales del período (Bs)</td>
                    <td class="num pos">{{ $fmt('BS', $totales['BS']['ingresos']) }}</td>
                    <td class="num neg">{{ $fmt('BS', $totales['BS']['egresos']) }}</td>
                    <td class="num">{{ $fmt('BS', $saldoFinal['BS']) }}</td>
                </tr>
            @else
                <tr class="tfoot">
                    <td colspan="6">Totales del período (USD)</td>
                    <td class="num pos">{{ $fmt('USD', $totales['USD']['ingresos']) }}</td>
                    <td class="num neg">{{ $fmt('USD', $totales['USD']['egresos']) }}</td>
                    <td class="num">{{ $fmt('USD', $saldoFinal['USD']) }}</td>
                </tr>
                @if($saldoInicial['EUR'] != 0 || $totales['EUR']['ingresos'] != 0 || $totales['EUR']['egresos'] != 0 || $saldoFinal['EUR'] != 0)
                    <tr class="tfoot">
                        <td colspan="6">Totales del período (EUR)</td>
                        <td class="num pos">{{ $fmt('EUR', $totales['EUR']['ingresos']) }}</td>
                        <td class="num neg">{{ $fmt('EUR', $totales['EUR']['egresos']) }}</td>
                        <td class="num">{{ $fmt('EUR', $saldoFinal['EUR']) }}</td>
                    </tr>
                @endif
            @endif
        </tfoot>
    @endif
</table>
</body>
</html>
