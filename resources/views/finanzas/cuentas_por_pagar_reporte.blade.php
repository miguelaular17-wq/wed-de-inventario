@extends('layouts.app')
@section('title', $titulo)

@php
    $S = \App\Services\Finanzas\CuentasPorPagarReporteService::class;
    $venc = $tipo === 'vencimiento';
    $ruta = $venc ? 'finanzas.cuentas_por_pagar.reporte_vencimiento' : 'finanzas.cuentas_por_pagar.reporte';
    $url = fn (array $x = []) => route($ruta, array_filter($x + $f, fn ($v) => $v !== ''));
    $celda = fn ($v, $t) => $t === 'm' ? $sim.number_format((float) $v, 2) : $v;
@endphp

@section('content')
<style>
    .cxr { display:flex; flex-direction:column; gap:16px; }
    .cxr h2 { margin:0 0 4px; font-size:1.05rem; color:#1a4273; }
    .cxr-f { display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end; margin-top:14px; }
    .cxr-f label { display:flex; flex-direction:column; gap:4px; font-size:.78rem; font-weight:700; color:#475569; margin:0; max-width:100%; }
    .cxr-f select, .cxr-f input { padding:7px 10px; border:1px solid #cbd5e1; border-radius:6px; background:#fff; font-size:.88rem; color:#0f172a; max-width:280px; }
    .cxr-b { padding:8px 14px; border-radius:6px; color:#fff; font-size:.85rem; font-weight:600; text-decoration:none; border:0; cursor:pointer; }
    .cxr-k { display:grid; grid-template-columns:repeat(auto-fit, minmax(140px, 1fr)); gap:10px; }
    .cxr-k > * { background:#fff; border:1px solid #e2e8f0; border-top:4px solid var(--c); border-radius:10px; padding:10px 12px; text-decoration:none; color:inherit; }
    .cxr-k a:hover { box-shadow:0 4px 12px rgba(15,23,42,.12); }
    .cxr-k a.on { outline:2px solid var(--c); }
    .cxr-k span { display:block; font-size:.72rem; font-weight:700; text-transform:uppercase; color:#64748b; }
    .cxr-k strong { display:block; font-size:1.2rem; color:var(--c); margin:4px 0 2px; }
    .cxr-k small, .cxr .nota { color:#64748b; font-size:.8rem; }
    .cxr-s { max-height:560px; overflow:auto; margin-top:10px; }
    .cxr table { width:100%; min-width:0; font-size:.83rem; }
    .cxr table th, .cxr table td { padding:8px 6px; white-space:normal; }
    .cxr th { position:sticky; top:0; z-index:1; background:#f1f5f9; }
    .cxr table td.n { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
    .cxr table th.n { text-align:right; }
    .cxr tfoot td { font-weight:700; background:#f8fafc; position:sticky; bottom:0; }
</style>
<div class="cxr">
    <div class="panel">
        <div style="display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; align-items:flex-start;">
            <div>
                <h1 style="margin:0 0 4px; color:#9a3412;">{{ $titulo }}</h1>
                <p class="nota" style="margin:0;">{{ $venc ? 'Saldos abiertos de CXP según la fecha de pago asignada.' : 'Cuentas de CXP: registradas en la web y facturas de JRZ aceptadas.' }}</p>
            </div>
            <div style="display:flex; gap:8px;">
                <a class="cxr-b" style="background:#15803d;" href="{{ $url(['formato' => 'excel']) }}">Descargar Excel</a>
                <a class="cxr-b" style="background:#b91c1c;" href="{{ $url(['formato' => 'pdf']) }}">Descargar PDF</a>
            </div>
        </div>
        <div class="cxr-f" id="cxrF" data-url="{{ route($ruta) }}">
            <label>Proveedor
                <select name="proveedor"><option value="">Todos</option>
                    @foreach($proveedores as $k => $v)<option value="{{ $k }}" @selected($f['proveedor'] === $k)>{{ $v }}</option>@endforeach
                </select>
            </label>
            <label>{{ $venc ? 'Vence desde' : 'Emitida desde' }}<input type="date" name="desde" value="{{ $f['desde'] }}"></label>
            <label>Hasta<input type="date" name="hasta" value="{{ $f['hasta'] }}"></label>
            @if($venc)
                <label>Tramo
                    <select name="tramo"><option value="">Todos</option>
                        @foreach($S::TRAMOS as $k => $t)<option value="{{ $k }}" @selected($f['tramo'] === $k)>{{ $t[0] }}</option>@endforeach
                    </select>
                </label>
            @else
                <label>Estado
                    <select name="estado">@foreach($S::ESTADOS as $k => $v)<option value="{{ $k }}" @selected($f['estado'] === $k)>{{ $v }}</option>@endforeach</select>
                </label>
                <label>Origen
                    <select name="origen">@foreach(['' => 'Todos', 'finanzas' => 'Finanzas', 'suite' => 'Suite JRZ'] as $k => $v)<option value="{{ $k }}" @selected($f['origen'] === $k)>{{ $v }}</option>@endforeach</select>
                </label>
            @endif
            @if(count($monedas) > 1)
                <label>Moneda<select name="moneda">@foreach($monedas as $m)<option @selected($f['moneda'] === $m)>{{ $m }}</option>@endforeach</select></label>
            @endif
            <button type="button" class="cxr-b" id="cxrAplicar" style="background:#1a4273;">Aplicar</button>
            <a class="cxr-b" style="background:#f1f5f9; color:#475569;" href="{{ route($ruta) }}">Limpiar</a>
        </div>
    </div>

    <div class="cxr-k">
        @foreach($kpis as $k)
            @php $on = $venc && $f['tramo'] === $k['tramo']; @endphp
            @if($venc)<a href="{{ $url(['tramo' => $on ? '' : $k['tramo']]) }}" class="{{ $on ? 'on' : '' }}" style="--c:{{ $k['color'] }}">@else<div style="--c:{{ $k['color'] }}">@endif
                <span>{{ $k['nombre'] }}</span>
                <strong>{{ $celda($k['monto'], 'm') }}</strong>
                <small>{{ $k['n'] }} {{ $k['n'] === 1 ? 'cuenta' : 'cuentas' }}</small>
            @if($venc)</a>@else</div>@endif
        @endforeach
    </div>

    @if($venc && end($kpis)['n'] > 0)
        <div class="nota">Para asignar la fecha de pago a una cuenta sin fecha, usa el botón <strong>Editar</strong> en <a href="{{ route('finanzas.cuentas_por_pagar') }}">CXP</a>.</div>
    @endif

    @foreach($tablas as $t)
        @php $acc = $puedeEditar && $t['pagar']; @endphp
        <div class="panel">
            <h2>{{ $t['titulo'] }}</h2>
            @if($t['nota'])<div class="nota">{{ $t['nota'] }}</div>@endif
            @if($t['filas'])
            <div class="cxr-s"><table class="data-table">
                <thead><tr>@foreach($t['cols'] as [$c, $tp])<th class="{{ $tp === 't' ? '' : 'n' }}">{{ $c }}</th>@endforeach @if($acc)<th></th>@endif</tr></thead>
                <tbody>
                    @foreach($t['filas'] as $i => $fila)
                        <tr>
                            @foreach($fila as $j => $v)
                                <td class="{{ $t['cols'][$j][1] === 't' ? '' : 'n' }}" @if(is_string($v) && str_starts_with($v, 'Vencida')) style="color:#b91c1c; font-weight:600;" @elseif(is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v)) style="white-space:nowrap;" @endif>{{ $celda($v, $t['cols'][$j][1]) }}</td>
                            @endforeach
                            @if($acc)<td>@if($t['pagar'][$i])<a href="{{ $t['pagar'][$i] }}" style="background:#1a4273;color:#fff;border-radius:4px;padding:3px 8px;font-size:.8rem;text-decoration:none;">Pagar</a>@endif</td>@endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr>@foreach($t['pie'] as $j => $v)<td class="{{ $t['cols'][$j][1] === 't' ? '' : 'n' }}">{{ $celda($v, $t['cols'][$j][1]) }}</td>@endforeach @if($acc)<td></td>@endif</tr></tfoot>
            </table></div>
            @else
                <p style="text-align:center; color:#64748b; padding:16px; margin:0;">No hay cuentas con este filtro.</p>
            @endif
        </div>
    @endforeach
</div>
@endsection

@push('scripts')
<script>
document.getElementById('cxrAplicar').onclick = function () {
    const f = document.getElementById('cxrF'), q = new URLSearchParams();
    f.querySelectorAll('[name]').forEach(e => { if (e.value) q.set(e.name, e.value); });
    location.href = f.dataset.url + '?' + q;
};
</script>
@endpush
