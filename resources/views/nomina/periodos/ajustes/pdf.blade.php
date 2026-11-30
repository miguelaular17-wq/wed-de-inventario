<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Ajuste nómina {{ $periodo->etiqueta }}</title>
    <style>
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 11px; color: #111; }
        h1 { font-size: 16px; margin: 0 0 4px; }
        .meta { color: #475569; margin-bottom: 12px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #94a3b8; padding: 5px 6px; text-align: left; }
        th { background: #e2e8f0; font-size: 10px; text-transform: uppercase; }
        .num { text-align: right; }
    </style>
</head>
<body>
    @if($logoPath)<img src="{{ $logoPath }}" alt="" style="height:36px;margin-bottom:8px;">@endif
    <h1>Ajuste de nómina · {{ $periodo->etiqueta }}</h1>
    <div class="meta">
        {{ $ajuste->motivo }} · Pago {{ $ajuste->fecha_pago?->format('d/m/Y') }} · Tasa BCV {{ number_format($tasa, 4, ',', '.') }}
        · {{ $ajuste->creador?->name }}
    </div>
    <table>
        <thead>
            <tr>
                <th>Cédula</th><th>Empleado</th><th>Empresa</th><th>Tipo</th><th>Situación</th>
                <th class="num">Monto USD</th><th class="num">A pagar USD</th><th class="num">A pagar Bs</th><th>Detalle</th>
            </tr>
        </thead>
        <tbody>
            @foreach($filas as $f)
                <tr>
                    <td>{{ $f['cedula'] }}</td>
                    <td>{{ $f['nombre'] }}</td>
                    <td>{{ $f['empresa'] }}</td>
                    <td>{{ $f['tipo'] }}</td>
                    <td>{{ $f['situacion'] }}</td>
                    <td class="num">{{ number_format($f['monto'], 2) }}</td>
                    <td class="num">{{ number_format($f['a_pagar'], 2) }}</td>
                    <td class="num">{{ number_format($f['a_pagar_bs'], 2) }}</td>
                    <td>{{ $f['detalle'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
