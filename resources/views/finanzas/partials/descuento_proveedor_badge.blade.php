@if($dpFila = \App\Support\DescuentoProveedor::de($mov))
    <div style="margin-top:4px; padding:3px 8px; background:#ecfdf5; border-left:3px solid #10b981; border-radius:4px; color:#065f46; font-size:0.74rem; line-height:1.35;"
         title="Total de la factura: {{ \App\Support\DescuentoProveedor::formato($dpFila, 'total_factura') }}">
        <strong>Descuento {{ \App\Support\DescuentoProveedor::formato($dpFila, 'descuento') }}</strong>
        · A pagar {{ \App\Support\DescuentoProveedor::formato($dpFila, 'restante') }}
        de {{ \App\Support\DescuentoProveedor::formato($dpFila, 'total_factura') }}
        @if(($dpFila['pendiente'] ?? 0) > 0.01)
            <div style="color:#c2410c; font-weight:600;">Quedó pendiente {{ \App\Support\DescuentoProveedor::formato($dpFila, 'pendiente') }}</div>
        @endif
        <div style="color:#047857;">{{ $dpFila['motivo'] ?? '' }}</div>
    </div>
@endif
