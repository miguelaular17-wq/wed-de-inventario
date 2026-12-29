@php $celda = fn ($v, $t) => $t === 'm' ? $sim.number_format((float) $v, 2) : $v; @endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>{{ $titulo }}</title>
<style>
    @page { margin: 28px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #0f172a; }
    h1 { font-size: 16px; color: #9a3412; margin: 0 0 4px; }
    h2 { font-size: 11px; color: #1a4273; margin: 16px 0 6px; }
    p { color: #64748b; margin: 0 0 6px; }
    table { width: 100%; border-collapse: collapse; }
    th { background: #1a4273; color: #fff; text-align: left; padding: 5px 4px; }
    td { padding: 4px; border-bottom: 1px solid #e2e8f0; }
    .n { text-align: right; white-space: nowrap; }
    .tot td { font-weight: bold; background: #f1f5f9; }
    .k td { border: 1px solid #e2e8f0; text-align: center; padding: 6px; }
    .k b { display: block; font-size: 11px; }
</style></head><body>
<h1>{{ $titulo }}</h1>
<p>{{ $subtitulo }}</p>
<table class="k"><tr>@foreach($kpis as $k)<td style="border-top:3px solid {{ $k['color'] }};">{{ $k['nombre'] }}<b style="color:{{ $k['color'] }}">{{ $celda($k['monto'], 'm') }}</b>{{ $k['n'] }} {{ $k['n'] === 1 ? 'cuenta' : 'cuentas' }}</td>@endforeach</tr></table>
@foreach($tablas as $t)
    <h2>{{ $t['titulo'] }}</h2>
    @if($t['nota'])<p>{{ $t['nota'] }}</p>@endif
    @if($t['filas'])
    <table>
        <thead><tr>@foreach($t['cols'] as [$c, $tp])<th class="{{ $tp === 't' ? '' : 'n' }}">{{ $c }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach($t['filas'] as $fila)<tr>@foreach($fila as $j => $v)<td class="{{ $t['cols'][$j][1] === 't' ? '' : 'n' }}">{{ $celda($v, $t['cols'][$j][1]) }}</td>@endforeach</tr>@endforeach
            <tr class="tot">@foreach($t['pie'] as $j => $v)<td class="{{ $t['cols'][$j][1] === 't' ? '' : 'n' }}">{{ $celda($v, $t['cols'][$j][1]) }}</td>@endforeach</tr>
        </tbody>
    </table>
    @else<p>No hay cuentas con este filtro.</p>@endif
@endforeach
</body></html>
