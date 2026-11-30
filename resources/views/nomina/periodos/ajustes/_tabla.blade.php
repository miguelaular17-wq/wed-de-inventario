@php
    $tasa = $tasa ?? 0;
    $etiquetas = [
        'SALARIO' => 'Ajuste de salario',
        'INASISTENCIA' => 'Inasistencia de más',
        'BONIFICACION' => 'Bonificación',
        'DEDUCCION' => 'Deducción',
    ];
@endphp
<div class="table-wrap">
    <table class="data-table">
        <thead>
            <tr>
                <th>Empleado</th>
                <th>Tipo</th>
                <th>Situación</th>
                <th style="text-align:right;">Monto USD</th>
                <th style="text-align:right;">A pagar USD</th>
                <th style="text-align:right;">A pagar Bs</th>
                <th>Detalle</th>
            </tr>
        </thead>
        <tbody>
            @foreach($filas as $f)
                @php
                    $esArr = is_array($f);
                    $empleado = $esArr ? ($f['empleado'] ?? null) : $f->empleado;
                    $tipo = $esArr ? $f['tipo'] : $f->tipo;
                    $noPagado = $esArr ? $f['no_pagado'] : $f->no_pagado;
                    $monto = (float) ($esArr ? $f['monto'] : $f->monto);
                    $aPagar = (float) ($esArr ? $f['a_pagar'] : $f->a_pagar);
                    $detalle = $esArr ? ($f['detalle'] ?? '') : ($f->detalle ?? '');
                    $esCredito = $tipo !== 'DEDUCCION';
                    $etiqueta = $esArr
                        ? ($etiquetas[$tipo] ?? $tipo)
                        : (method_exists($f, 'etiquetaTipo') ? $f->etiquetaTipo() : ($etiquetas[$tipo] ?? $tipo));
                @endphp
                <tr>
                    <td>
                        {{ $empleado?->nombre() ?? '—' }}
                        <div class="muted" style="font-size:.72rem;">{{ $empleado?->cedula() ?: 'Sin cédula' }}</div>
                    </td>
                    <td>
                        <span style="font-size:.75rem;font-weight:700;padding:2px 8px;border-radius:999px;background:{{ $esCredito ? '#dcfce7' : '#fee2e2' }};color:{{ $esCredito ? '#166534' : '#991b1b' }};">
                            {{ $etiqueta }}
                        </span>
                    </td>
                    <td class="muted" style="font-size:.82rem;">{{ $noPagado ? 'No se le pagó' : 'Ya se le pagó' }}</td>
                    <td style="text-align:right;">${{ number_format($monto, 2) }}</td>
                    <td style="text-align:right;"><strong>${{ number_format($aPagar, 2) }}</strong></td>
                    <td style="text-align:right;">Bs {{ number_format($aPagar * $tasa, 2) }}</td>
                    <td class="muted" style="font-size:.8rem;">{{ $detalle ?: '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
