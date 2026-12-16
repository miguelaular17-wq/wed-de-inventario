@php
    $estados = [
        'actualizar' => ['label' => 'Se actualizará', 'c' => '#16a34a', 'bg' => '#f0fdf4'],
        'igual' => ['label' => 'Ya coincide', 'c' => '#0369a1', 'bg' => '#f0f9ff'],
        'sin_match' => ['label' => 'Sin match', 'c' => '#dc2626', 'bg' => '#fef2f2'],
    ];
    $vias = [
        'sku' => ['SKU exacto', 'v-ok'],
        'sku_norm' => ['SKU normalizado', 'v-ok'],
        'sku_parcial' => ['SKU parcial', 'v-warn'],
        'nombre' => ['Por nombre', 'v-warn'],
        'manual' => ['Asignado a mano', 'v-manual'],
    ];
    $e = $estados[$f['estado']] ?? $estados['sin_match'];
    $via = $vias[$f['match'] ?? ''] ?? null;
    $dudoso = in_array($f['match'] ?? '', ['sku_parcial', 'nombre'], true);
    $delta = (int) $f['stock_nuevo'] - (int) $f['stock_cashea'];
    $skuTxt = (string) ($f['sku'] ?? '');
    $skuLineas = preg_split('/\s+/', trim($skuTxt), 2);
    $busqueda = mb_strtolower(trim(($f['sku'] ?? '').' '.($f['titulo'] ?? '').' '.($f['codigo_local'] ?? '').' '.($f['nombre_local'] ?? '')));
@endphp
<tr class="csp-row"
    style="--c:{{ $e['c'] }}; --bg:{{ $e['bg'] }};"
    data-idx="{{ $f['idx'] }}"
    data-estado="{{ $f['estado'] }}"
    data-hoja="{{ $f['hoja'] }}"
    data-dudoso="{{ $dudoso ? 1 : 0 }}"
    data-q="{{ $busqueda }}">
    <td><span class="csp-hoja">{{ $f['hoja'] }}</span></td>
    <td>
        @if($skuTxt !== '')
            <span class="csp-sku">{{ $skuLineas[0] }}</span>
            @if(! empty($skuLineas[1]))
                <span class="csp-sku-note">{{ $skuLineas[1] }}</span>
            @endif
        @else
            <span class="muted">—</span>
        @endif
    </td>
    <td class="csp-titulo" title="{{ $f['titulo'] }}">{{ \Illuminate\Support\Str::limit($f['titulo'], 80) }}</td>
    <td class="csp-match">
        @if($f['codigo_local'])
            <span class="csp-codigo">{{ $f['codigo_local'] }}</span>
            <span class="csp-local" title="{{ $f['nombre_local'] }}">{{ \Illuminate\Support\Str::limit($f['nombre_local'], 60) }}</span>
            @if($via)
                <span class="csp-via {{ $via[1] }}">{{ $via[0] }}</span>
            @endif
            <button type="button" class="csp-link" data-accion="asignar">Cambiar</button>
            @if(! empty($f['manual']))
                <button type="button" class="csp-link csp-link-warn" data-accion="deshacer">Deshacer</button>
            @endif
        @else
            <span class="csp-sin">Sin coincidencia</span>
            <button type="button" class="csp-asignar" data-accion="asignar">+ Asignar producto</button>
        @endif
        <div class="csp-picker" hidden>
            <input type="search" class="csp-picker-q" placeholder="Código o nombre del producto…" autocomplete="off">
            <div class="csp-picker-res"></div>
        </div>
    </td>
    <td class="num">
        @if($f['cambia'])
            <span class="csp-stock">
                <span class="csp-old">{{ number_format($f['stock_cashea']) }}</span>
                <span class="csp-arrow">→</span>
                <span class="csp-new">{{ number_format($f['stock_nuevo']) }}</span>
            </span>
            <span class="csp-delta {{ $delta >= 0 ? 'up' : 'down' }}">{{ $delta > 0 ? '+' : '' }}{{ number_format($delta) }}</span>
        @else
            <span class="csp-new" style="color:#475569;">{{ number_format($f['stock_nuevo']) }}</span>
        @endif
    </td>
    <td><span class="csp-badge">{{ $e['label'] }}</span></td>
</tr>
