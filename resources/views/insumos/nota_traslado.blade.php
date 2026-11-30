<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Nota de traslado · Insumos #{{ $pedido->id }}</title>
    <style>
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 12px; color: #111; margin: 28px; }
        h1 { font-size: 18px; margin: 0 0 4px; color: #0f172a; }
        h2 { font-size: 13px; margin: 18px 0 8px; color: #1e293b; }
        .meta { color: #475569; margin-bottom: 14px; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border: 1px solid #94a3b8; padding: 6px 8px; text-align: left; }
        th { background: #e2e8f0; font-size: 11px; text-transform: uppercase; }
        .ok { background: #dcfce7; }
        .no { background: #fee2e2; }
        .firmas { margin-top: 40px; display: table; width: 100%; }
        .firma { display: table-cell; width: 50%; text-align: center; padding-top: 36px; }
        .linea { border-top: 1px solid #334155; width: 70%; margin: 0 auto 6px; }
        .pie { margin-top: 28px; font-size: 10px; color: #64748b; }
    </style>
</head>
<body>
    <h1>Nota de traslado · Productos de insumo</h1>
    <div class="meta">
        <strong>Pedido #{{ $pedido->id }}</strong><br>
        Solicitante: {{ $pedido->user?->name }}<br>
        Sede / área: {{ $pedido->sede ?: '—' }}<br>
        Enviado: {{ $pedido->enviado_at?->format('d/m/Y H:i') ?: '—' }}<br>
        Completado: {{ $pedido->completado_at?->format('d/m/Y H:i') ?: '—' }}
        @if($pedido->completadoPor) · por {{ $pedido->completadoPor->name }}@endif<br>
        @if($pedido->notas) Notas: {{ $pedido->notas }}@endif
    </div>

    <h2>Productos enviados</h2>
    <table>
        <thead>
            <tr><th style="width:8%;">#</th><th>Producto</th><th style="width:18%;">Cantidad</th><th style="width:16%;">Unidad</th></tr>
        </thead>
        <tbody>
        @forelse($enviados as $i => $item)
            <tr class="ok">
                <td>{{ $i + 1 }}</td>
                <td>{{ $item->nombre }}</td>
                <td>{{ rtrim(rtrim(number_format((float)$item->cantidad, 2, ',', '.'), '0'), ',') }}</td>
                <td>{{ $item->unidad ?: 'und' }}</td>
            </tr>
        @empty
            <tr><td colspan="4">Ningún producto marcado como enviado.</td></tr>
        @endforelse
        </tbody>
    </table>

    @if($noEnviados->isNotEmpty())
        <h2>Productos no enviados</h2>
        <table>
            <thead>
                <tr><th style="width:8%;">#</th><th>Producto</th><th style="width:18%;">Cantidad</th><th>Motivo / nota</th></tr>
            </thead>
            <tbody>
            @foreach($noEnviados as $i => $item)
                <tr class="no">
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $item->nombre }}</td>
                    <td>{{ rtrim(rtrim(number_format((float)$item->cantidad, 2, ',', '.'), '0'), ',') }} {{ $item->unidad ?: 'und' }}</td>
                    <td>{{ $item->nota ?: '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <div class="firmas">
        <div class="firma">
            <div class="linea"></div>
            Entrega · Ventas JRZ
        </div>
        <div class="firma">
            <div class="linea"></div>
            Recibe · {{ $pedido->user?->name }}
        </div>
    </div>

    <div class="pie">Generado {{ now()->format('d/m/Y H:i') }} · Nexo PD · Insumos</div>
</body>
</html>
