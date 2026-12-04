<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Nota de traslado · Insumos #{{ $pedido->id }}</title>
    <style>
        @page { margin: 18px 20px 20px; }
        body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 10px; color: #0f172a; margin: 0; padding: 0; }
        table { border-collapse: collapse; }
        .header { width: 100%; margin-bottom: 8px; border-bottom: 2px solid #1e3a8a; padding-bottom: 6px; }
        .header td { vertical-align: middle; }
        .logo img { height: 42px; width: auto; }
        .titles { padding-left: 10px; }
        .eyebrow { font-size: 8px; text-transform: uppercase; color: #64748b; letter-spacing: 0.06em; }
        h1 { font-size: 13px; color: #1e3a8a; margin: 1px 0 0; text-transform: uppercase; }
        .sub { font-size: 9px; color: #64748b; margin-top: 1px; }
        .badge { background: #1e3a8a; color: #fff; font-weight: 700; font-size: 11px; padding: 5px 9px; }
        .badge-sub { font-size: 8px; color: #64748b; margin-top: 3px; text-align: right; }

        .meta { width: 100%; margin: 8px 0 6px; }
        .meta td { width: 50%; vertical-align: top; padding: 0 8px 5px 0; }
        .lbl { font-size: 7.5px; text-transform: uppercase; letter-spacing: 0.05em; color: #64748b; }
        .val { font-size: 10px; font-weight: 700; color: #0f172a; }
        .val-m { font-size: 10px; color: #334155; }

        .notas { margin: 0 0 8px; padding: 5px 8px; background: #f8fafc; border-left: 3px solid #1e3a8a; }
        .notas .lbl { margin-bottom: 1px; }

        h2 { font-size: 10px; margin: 8px 0 4px; color: #1e3a8a; text-transform: uppercase; letter-spacing: 0.03em; }
        table.prod { width: 100%; }
        table.prod th {
            background: #dbeafe; color: #1e3a8a; font-size: 8px; text-transform: uppercase;
            padding: 4px 6px; border: 1px solid #bfdbfe; text-align: left;
        }
        table.prod td { padding: 4px 6px; border: 1px solid #e2e8f0; font-size: 10px; }
        table.prod tr.ok td { background: #f0fdf4; }
        table.prod tr.no td { background: #fef2f2; }
        .c { text-align: center; }
        .r { text-align: right; font-weight: 700; }
        table.prod tfoot td { background: #f1f5f9; font-weight: 700; border-top: 1px solid #94a3b8; }

        .firmas { width: 100%; margin-top: 28px; }
        .firmas td { width: 50%; text-align: center; vertical-align: top; padding: 0 16px; }
        .linea { border-top: 1.2px solid #334155; width: 75%; margin: 0 auto 5px; }
        .rol { font-size: 8px; text-transform: uppercase; color: #64748b; }
        .nombre { font-size: 10px; font-weight: 700; margin-top: 1px; }

        .pie { margin-top: 18px; padding-top: 5px; border-top: 1px solid #e2e8f0; font-size: 8px; color: #94a3b8; }
        .pie-izq { float: left; }
        .pie-der { float: right; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td style="width:52px;">
                @if(!empty($logoPath))
                    <img src="{{ $logoPath }}" alt="Logo" width="48" height="42" style="width:48px;height:42px;">
                @endif
            </td>
            <td class="titles">
                <div class="eyebrow">Nexo PD · Insumos</div>
                <h1>Nota de traslado</h1>
                <div class="sub">Productos de insumo</div>
            </td>
            <td style="width:120px;text-align:right;">
                <div class="badge">Pedido #{{ $pedido->id }}</div>
                <div class="badge-sub">{{ $pedido->completado_at?->format('d/m/Y H:i') ?: now()->format('d/m/Y H:i') }}</div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td>
                <div class="lbl">Solicitante</div>
                <div class="val">{{ $pedido->user?->name ?: '—' }}</div>
            </td>
            <td>
                <div class="lbl">Sede / área</div>
                <div class="val">{{ $pedido->sede ?: '—' }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div class="lbl">Enviado</div>
                <div class="val-m">{{ $pedido->enviado_at?->format('d/m/Y H:i') ?: '—' }}</div>
            </td>
            <td>
                <div class="lbl">Completado</div>
                <div class="val-m">
                    {{ $pedido->completado_at?->format('d/m/Y H:i') ?: '—' }}
                    @if($pedido->completadoPor) · {{ $pedido->completadoPor->name }}@endif
                </div>
            </td>
        </tr>
    </table>

    @if($pedido->notas)
        <div class="notas">
            <div class="lbl">Notas</div>
            <div>{{ $pedido->notas }}</div>
        </div>
    @endif

    <h2>Productos enviados</h2>
    <table class="prod">
        <thead>
            <tr>
                <th class="c" style="width:28px;">#</th>
                <th>Producto</th>
                <th class="r" style="width:70px;">Cantidad</th>
                <th class="c" style="width:55px;">Unidad</th>
            </tr>
        </thead>
        <tbody>
        @forelse($enviados as $i => $item)
            <tr class="ok">
                <td class="c">{{ $i + 1 }}</td>
                <td>{{ $item->nombre }}</td>
                <td class="r">{{ rtrim(rtrim(number_format((float) $item->cantidad, 2, ',', '.'), '0'), ',') }}</td>
                <td class="c">{{ $item->unidad ?: 'und' }}</td>
            </tr>
        @empty
            <tr><td colspan="4" class="c" style="color:#64748b;">Ningún producto marcado como enviado.</td></tr>
        @endforelse
        </tbody>
        @if($enviados->isNotEmpty())
            <tfoot>
                <tr>
                    <td colspan="2">Total ítems enviados</td>
                    <td class="r">{{ $enviados->count() }}</td>
                    <td></td>
                </tr>
            </tfoot>
        @endif
    </table>

    @if($noEnviados->isNotEmpty())
        <h2>Productos no enviados</h2>
        <table class="prod">
            <thead>
                <tr>
                    <th class="c" style="width:28px;">#</th>
                    <th>Producto</th>
                    <th class="r" style="width:90px;">Cantidad</th>
                    <th>Motivo / nota</th>
                </tr>
            </thead>
            <tbody>
            @foreach($noEnviados as $i => $item)
                <tr class="no">
                    <td class="c">{{ $i + 1 }}</td>
                    <td>{{ $item->nombre }}</td>
                    <td class="r">{{ rtrim(rtrim(number_format((float) $item->cantidad, 2, ',', '.'), '0'), ',') }} {{ $item->unidad ?: 'und' }}</td>
                    <td>{{ \App\Models\InsumoPedidoItem::etiquetaMotivoNo($item->nota) ?: ($item->nota ?: '—') }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <table class="firmas">
        <tr>
            <td>
                <div class="linea"></div>
                <div class="rol">Entrega</div>
                <div class="nombre">Ventas JRZ</div>
            </td>
            <td>
                <div class="linea"></div>
                <div class="rol">Recibe</div>
                <div class="nombre">{{ $pedido->user?->name ?: '—' }}</div>
            </td>
        </tr>
    </table>

    <div class="pie">
        <span class="pie-izq">Nexo PD · Insumos · Nota de traslado</span>
        <span class="pie-der">Generado {{ now()->format('d/m/Y H:i') }}</span>
    </div>
</body>
</html>
