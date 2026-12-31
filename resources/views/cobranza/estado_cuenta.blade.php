@extends('layouts.app')
@section('title', 'Estado de cuenta · '.($cliente ?: $codigo_cliente))
@section('content')
@php
    $m = fn ($n) => $n === null || $n === '' ? '—' : '$'.number_format((float) $n, 2, ',', '.');
    $empresa = $empresa ?? ['razon_social' => config('app.name'), 'rif' => '', 'direccion' => []];
    $movimientos = $movimientos ?? [];
    $estadoFacturas = $estado_facturas ?? [];
    $resumen = $resumen ?? ['total_facturado' => 0, 'total_abonado' => 0, 'saldo_pendiente' => 0];
    $periodoTexto = $periodo['texto'] ?? ($fecha_sync ?? '—');
    $totales = $totales ?? [];
@endphp
<style>
    .edo-page { max-width: 1180px; margin: 0 auto; padding: 20px; }
    .edo-acciones { display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end; margin-bottom:14px; }
    .edo-btn { padding:8px 14px; border-radius:8px; border:1px solid #cbd5e1; background:#fff; color:#334155; font-weight:600; cursor:pointer; text-decoration:none; font-size:.88rem; }
    .edo-btn.primario { background:#1e3a8a; color:#fff; border-color:#1e3a8a; }
    .edo-btn.ok { background:#166534; color:#fff; border-color:#166534; }
    .edo-card { background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:18px 20px; margin-bottom:14px; }
    .edo-empresa { text-align:center; border-bottom:2px solid #1e3a8a; padding-bottom:12px; margin-bottom:14px; }
    .edo-empresa h1 { margin:0; font-size:1.15rem; font-weight:800; color:#1e3a8a; }
    .edo-empresa .rif { color:#64748b; font-size:.85rem; margin-top:2px; }
    .edo-empresa .dir { color:#94a3b8; font-size:.75rem; margin-top:2px; }
    .edo-titulo { text-align:center; font-size:.95rem; font-weight:800; text-transform:uppercase; letter-spacing:.06em; margin-bottom:14px; }
    .edo-meta { display:grid; grid-template-columns:1fr 1fr; gap:8px 24px; font-size:.92rem; }
    .edo-meta .lbl { color:#64748b; }
    .edo-sec { margin:0 0 6px; font-size:.78rem; font-weight:800; color:#1e3a8a; text-transform:uppercase; letter-spacing:.04em; }
    .edo-tabla { width:100%; border-collapse:collapse; font-size:.84rem; background:#fff; }
    .edo-tabla th { background:#1e3a8a; color:#fff; padding:9px 10px; text-align:left; font-size:.72rem; text-transform:uppercase; }
    .edo-tabla th.r, .edo-tabla td.r { text-align:right; }
    .edo-tabla td { padding:8px 10px; border-bottom:1px solid #e5e7eb; vertical-align:top; }
    .edo-tabla tr.abono td { background:#f8fafc; }
    .edo-tabla tr.tot td { background:#f1f5f9; font-weight:800; border-top:2px solid #1e3a8a; }
    .edo-wrap { overflow-x:auto; border:1px solid #e2e8f0; border-radius:10px; margin-bottom:14px; }
    .edo-resumen { display:grid; grid-template-columns:repeat(3,1fr); gap:10px; margin-bottom:14px; }
    .edo-resumen .box { background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px; }
    .edo-resumen .k { font-size:.72rem; color:#64748b; text-transform:uppercase; font-weight:700; }
    .edo-resumen .v { font-size:1.2rem; font-weight:800; margin-top:4px; }
    .edo-rel { margin-top:10px; padding:8px 10px; background:#f5f3ff; border:1px solid #ddd6fe; border-radius:8px; color:#5b21b6; font-size:.82rem; font-weight:600; }
    .edo-nota { margin-top:10px; font-size:.78rem; color:#64748b; }
    .edo-concepto-texto { cursor:text; }
    .edo-concepto-texto input { width:100%; min-width:120px; padding:2px 4px; border:1px solid #93c5fd; border-radius:4px; font:inherit; }
    @media (max-width:720px) {
        .edo-meta, .edo-resumen { grid-template-columns:1fr; }
        .edo-meta > div:nth-child(even) { text-align:left !important; }
    }
    @media print {
        .edo-acciones { display:none !important; }
        .edo-page { padding:0; max-width:none; }
        .edo-card, .edo-wrap, .edo-resumen .box { border-color:#ccc; }
    }
</style>

<div class="edo-page">
    <div class="edo-acciones">
        <a href="{{ route('cobranza.index') }}" class="edo-btn">← Cobranza</a>
        @php $qDesc = (($descuento_vista ?? 'cantidad') === 'unitario') ? ['descuento' => 'unitario'] : []; @endphp
        <a href="{{ route('cobranza.estado_cuenta.cliente.pdf', $codigo_cliente) }}{{ $qDesc ? '?descuento=unitario' : '' }}" class="edo-btn primario">⬇ PDF</a>
        <a href="{{ route('cobranza.estado_cuenta.cliente.pdf', $codigo_cliente) }}?detalle=1{{ $qDesc ? '&descuento=unitario' : '' }}" class="edo-btn">⬇ PDF + detalle</a>
        <a href="{{ route('cobranza.estado_cuenta.cliente.excel', $codigo_cliente) }}{{ $qDesc ? '?descuento=unitario' : '' }}" class="edo-btn ok">⬇ Excel</a>
        <button type="button" class="edo-btn" onclick="window.print()">Imprimir</button>
    </div>

    @if(($ok ?? true) === false)
        <div class="edo-card" style="color:#b91c1c;">{{ $message ?? 'No se pudo armar el estado de cuenta.' }}</div>
    @else
        <div class="edo-card">
            <div style="display:flex; justify-content:space-between; gap:16px; align-items:flex-start;">
                <div>
                    <div style="font-weight:800;">{{ $empresa['razon_social'] ?? 'Empresa' }}</div>
                    @if(! empty($empresa['direccion']))
                        <div class="edo-nota" style="margin-top:2px;">{{ implode(' ', $empresa['direccion']) }}</div>
                    @endif
                </div>
                <div class="edo-titulo" style="margin:0;">Estado de cuenta</div>
            </div>
            <div class="edo-meta" style="margin-top:12px;">
                <div><span class="lbl">C.I O RIF</span> <strong>{{ $rif ?? $codigo_cliente }}</strong></div>
                <div><span class="lbl">RAZON</span> <strong>{{ $cliente ?: '—' }}</strong></div>
                <div><span class="lbl">DIRECCION</span> <strong>{{ ($direccion_cliente ?? '') !== '' ? $direccion_cliente : '—' }}</strong></div>
            </div>
            @if(! empty($intermedia_de))
                <div class="edo-rel">Intermediario de: {{ implode(', ', $intermedia_de) }}</div>
            @endif
            @if(! empty($intermediado_por))
                <div class="edo-rel">Facturas llevadas por: {{ implode(', ', $intermediado_por) }}</div>
            @endif
        </div>

        <div class="edo-wrap">
            @php
                $fmtCant = fn ($n) => $n === null || $n === '' ? '' : (fmod((float) $n, 1.0) < 0.001 ? (string) (int) $n : number_format((float) $n, 2, ',', '.'));
                $fechaCorta = function ($f) {
                    $f = trim((string) $f);
                    if ($f === '') return '';
                    try { return \Carbon\Carbon::createFromFormat('d/m/Y', $f)->format('j/n/Y'); } catch (\Throwable) { return $f; }
                };
                $porSede = $por_sede ?? [];
                $etiquetaTotal = ! empty($resumen['descuento_divisas']) ? 'TOTAL A PAGAR DIVISAS -25%' : 'TOTAL A PAGAR';
                $modoDesc = ($descuento_vista ?? 'cantidad') === 'unitario' ? 'unitario' : 'cantidad';
                $pctDesc = $resumen['descuento_pct'] ?? null;
                $pctTxt = $pctDesc ? ' -'.rtrim(rtrim(number_format((float) $pctDesc, 2, '.', ''), '0'), '.').'%' : '';
                $etiquetaDesc = ($modoDesc === 'unitario' ? 'Desc. unit.' : 'Desc. cant.').$pctTxt;
                $urlDesc = fn ($modo) => request()->fullUrlWithQuery(['descuento' => $modo]);
            @endphp
            <div class="edo-acciones" style="justify-content:flex-start; margin-bottom:8px;">
                <a href="{{ $urlDesc('cantidad') }}" class="edo-btn {{ $modoDesc === 'cantidad' ? 'primario' : '' }}">Por cantidad</a>
                <a href="{{ $urlDesc('unitario') }}" class="edo-btn {{ $modoDesc === 'unitario' ? 'primario' : '' }}">Por unitario</a>
            </div>
            <table class="edo-tabla">
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Sede</th>
                        <th>Doc</th>
                        <th>N° Doc</th>
                        <th>Descripción</th>
                        <th class="r">Cant.</th>
                        <th class="r">Precio regular</th>
                        <th class="r">Total</th>
                        <th class="r">{{ $etiquetaDesc }}</th>
                        <th class="r">Pagado</th>
                        <th class="r">Total factura</th>
                        <th class="r">Saldo</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($movimientos as $mov)
                        @php $esProd = ($mov['tipo'] ?? '') === 'producto'; $esAbono = ($mov['tipo'] ?? '') === 'abono'; @endphp
                        <tr @if($esAbono) style="background:#e5e7eb;" @endif>
                            <td style="white-space:nowrap;">{{ $esProd ? '' : $fechaCorta($mov['fecha'] ?? '') }}</td>
                            <td>{{ (! $esProd && ! $esAbono) ? ($mov['sede'] ?? '') : '' }}</td>
                            <td>{{ $esProd ? '' : ($mov['doc'] ?? '') }}</td>
                            <td style="font-weight:800; color:#6b7280;">{{ (! $esProd && ! $esAbono) ? ($mov['numero'] ?? '') : '' }}</td>
                            <td>
                                @if($esAbono)
                                    <span class="edo-concepto-texto" data-clave="{{ $mov['concepto_clave'] ?? '' }}" title="Doble clic para cambiar">{{ $mov['descripcion'] ?? '' }}</span>
                                @else
                                    {{ $mov['descripcion'] ?? '' }}
                                @endif
                            </td>
                            <td class="r">{{ $esProd ? $fmtCant($mov['cantidad'] ?? null) : '' }}</td>
                            <td class="r">{{ $esProd && isset($mov['precio']) ? $m($mov['precio']) : '' }}</td>
                            <td class="r">{{ $esProd && isset($mov['total']) ? $m($mov['total']) : '' }}</td>
                            @php $descVista = $modoDesc === 'unitario' ? ($mov['desc_divisas_unitario'] ?? null) : ($mov['desc_divisas'] ?? null); @endphp
                            <td class="r">{{ $esProd && $descVista !== null ? $m($descVista) : '' }}</td>
                            <td class="r">{{ $esAbono ? $m($mov['pagado'] ?? null) : '' }}</td>
                            <td class="r" style="font-weight:700;">{{ (! $esProd && ! $esAbono) ? $m($mov['total_factura'] ?? null) : '' }}</td>
                            <td class="r" style="font-weight:800;">{{ $esProd ? '' : $m($mov['saldo_acumulado'] ?? null) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="12" style="padding:20px;text-align:center;color:#94a3b8;">Sin saldo pendiente.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div style="display:flex; justify-content:space-between; gap:16px; align-items:flex-end; margin-top:8px;">
            <div>
                @foreach($porSede as $sede)
                    <div style="font-weight:800;">{{ $sede['sede'] }} {{ $m($sede['saldo'] ?? 0) }}</div>
                @endforeach
            </div>
            <div style="background:#6b7280; color:#fff; padding:10px 16px; min-width:240px; text-align:right;">
                <div style="font-size:.75rem; font-weight:800;">{{ $etiquetaTotal }}</div>
                <div style="font-size:1.25rem; font-weight:900; margin-top:2px;">{{ $m($resumen['saldo_pendiente'] ?? 0) }}</div>
            </div>
        </div>

        @if(($totales['saldo_intermediado'] ?? 0) > 0)
            <div class="edo-nota">Incluye propio {{ $m($totales['saldo_propio']) }} y como intermediario {{ $m($totales['saldo_intermediado']) }}.</div>
        @endif
    @endif
</div>
<script>
async function guardarConceptoEstadoCuenta(clave, concepto) {
    const res = await fetch(@json(route('cobranza.estado_cuenta.cliente.concepto', $codigo_cliente)), {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        },
        body: JSON.stringify({ clave, concepto }),
    });
    const data = await res.json();
    if (!res.ok || data.ok === false) {
        alert(data.message || 'No se pudo guardar el concepto.');
        return null;
    }
    return data.concepto;
}

document.querySelectorAll('.edo-concepto-texto').forEach((nodo) => {
    nodo.addEventListener('dblclick', () => {
        if (nodo.querySelector('input')) return;
        const actual = nodo.textContent;
        const input = document.createElement('input');
        input.type = 'text';
        input.maxLength = 180;
        input.value = actual;
        nodo.textContent = '';
        nodo.appendChild(input);
        input.focus();
        input.select();
        let cerrado = false;
        const cerrar = async (guardar) => {
            if (cerrado) return;
            cerrado = true;
            const concepto = input.value.trim();
            if (!guardar || concepto === '' || concepto === actual) {
                nodo.textContent = actual;
                return;
            }
            try {
                const guardado = await guardarConceptoEstadoCuenta(nodo.dataset.clave, concepto);
                nodo.textContent = guardado || actual;
            } catch (e) {
                nodo.textContent = actual;
                alert('No se pudo guardar el concepto.');
            }
        };
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                cerrar(true);
            }
            if (e.key === 'Escape') {
                e.preventDefault();
                cerrar(false);
            }
        });
        input.addEventListener('blur', () => cerrar(true));
    });
});
</script>
@endsection
