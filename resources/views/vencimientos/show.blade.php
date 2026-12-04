@extends('layouts.app')

@section('title', 'Lotes · '.$producto->nombre)

@section('content')
@php
    $nombreSede = config('inventario.display.'.$sede, $sede);
    $fechasPorNumero = collect($lotesGuardados ?? [])->keyBy('numero');
    $preview = collect($lotesPrevistos ?? []);
    if ($preview->isEmpty() && $fechasPorNumero->isNotEmpty()) {
        $preview = $fechasPorNumero->map(fn ($l) => ['numero' => $l->numero, 'cantidad' => $l->cantidad])->values();
    }
    $fechasPreviasJs = $fechasPorNumero->mapWithKeys(function ($l) {
        return [
            (string) $l->numero => [
                'fecha' => optional($l->fecha_vencimiento)->format('Y-m-d'),
                'notas' => $l->notas,
            ],
        ];
    });
@endphp
<div class="panel nomina-page">
    <div class="panel-header-flex" style="flex-wrap:wrap;gap:12px;">
        <div>
            <p class="muted" style="margin:0 0 4px;">
                <a href="{{ route('vencimientos.index') }}">← Vencimientos</a>
            </p>
            <h1 style="margin:0;">{{ $producto->nombre }}</h1>
            <p class="muted" style="margin:4px 0 0;font-family:ui-monospace,monospace;">
                {{ \App\Support\Sku::principal($producto->codigo) }}
                · Sede <strong>{{ $nombreSede }}</strong>
                · Existencia <strong>{{ number_format($existencia, 0) }}</strong>
            </p>
        </div>
    </div>

    @if(session('success'))
        <div style="margin-top:12px;padding:10px 14px;border-radius:8px;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div style="margin-top:12px;padding:10px 14px;border-radius:8px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    @unless($tablasListas)
        <div style="margin-top:16px;padding:14px;border-radius:8px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;">
            Falta migrar las tablas (<code>php artisan migrate</code>).
        </div>
    @else
        <div class="nomina-card" style="margin-top:16px;">
            <h3 style="margin-top:0;">1 · Tamaño del lote</h3>
            <p style="margin-top:0;color:#334155;font-size:.92rem;">
                ¿Cuántas unidades vienen / se manejan por lote?
                Con existencia {{ number_format($existencia, 0) }}:
                si pones <strong>5</strong> y hay 15 → 3 lotes; si hay 14 → 2 de 5 + 1 de 4 (parcial).
            </p>

            <form method="POST" action="{{ route('vencimientos.store', $producto->id) }}" id="form-lotes">
                @csrf
                <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin-bottom:18px;">
                    <div>
                        <label style="display:block;font-size:.85rem;font-weight:600;margin-bottom:4px;">Cantidad por lote</label>
                        <input type="number" name="cantidad_por_lote" id="cantidad-por-lote" min="1" max="100000" required
                               value="{{ old('cantidad_por_lote', $cantidadPorLote ?: '') }}" placeholder="Ej. 5"
                               style="width:160px;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:1rem;">
                    </div>
                    <button type="button" class="btn secondary" id="btn-preview-lotes">2 · Calcular lotes</button>
                </div>

                <h3 style="margin:0 0 10px;">3 · Fecha de vencimiento por lote</h3>
                <div class="table-wrap">
                    <table class="data-table" id="tabla-lotes">
                        <thead>
                            <tr>
                                <th>Lote</th>
                                <th>Cantidad</th>
                                <th>Fecha de vencimiento</th>
                                <th>Notas</th>
                            </tr>
                        </thead>
                        <tbody id="lotes-body">
                            @forelse($preview as $lote)
                                @php
                                    $num = (int) ($lote['numero'] ?? 0);
                                    $cant = (int) ($lote['cantidad'] ?? 0);
                                    $guardado = $fechasPorNumero->get($num);
                                    $esSobrante = ($cantidadPorLote ?? 0) > 0 && $cant < (int) $cantidadPorLote;
                                @endphp
                                <tr>
                                    <td>
                                        <strong>Lote {{ $num }}</strong>
                                        @if($esSobrante)<div class="muted" style="font-size:.75rem;">Parcial (sobrante)</div>@endif
                                        <input type="hidden" name="lotes[{{ $num }}][numero]" value="{{ $num }}">
                                    </td>
                                    <td>{{ $cant }} und.</td>
                                    <td>
                                        <input type="date" name="lotes[{{ $num }}][fecha_vencimiento]"
                                               value="{{ old('lotes.'.$num.'.fecha_vencimiento', optional($guardado?->fecha_vencimiento)->format('Y-m-d')) }}"
                                               style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;">
                                    </td>
                                    <td>
                                        <input type="text" name="lotes[{{ $num }}][notas]" maxlength="500"
                                               value="{{ old('lotes.'.$num.'.notas', $guardado?->notas) }}" placeholder="Opcional"
                                               style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;">
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="muted" style="text-align:center;padding:24px;">
                                        Escribe la cantidad por lote y pulsa «Calcular lotes».
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap;">
                    <button type="submit" class="btn primary">Guardar vencimientos</button>
                    <a class="btn secondary" href="{{ route('vencimientos.index') }}">Volver al listado</a>
                </div>
            </form>
        </div>
    @endunless
</div>

<script>
(function () {
    const existencia = {{ (int) $existencia }};
    const fechasPrevias = @json($fechasPreviasJs);

    function calcular(existencia, tam) {
        tam = parseInt(tam, 10) || 0;
        if (tam < 1 || existencia < 1) return [];
        const out = [];
        let n = 1;
        const completos = Math.floor(existencia / tam);
        const sobrante = existencia % tam;
        for (let i = 0; i < completos; i++) out.push({ numero: n++, cantidad: tam });
        if (sobrante > 0) out.push({ numero: n, cantidad: sobrante });
        return out;
    }

    function escAttr(s) {
        return String(s ?? '').replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
    }

    function render() {
        const tamEl = document.getElementById('cantidad-por-lote');
        const body = document.getElementById('lotes-body');
        if (!tamEl || !body) return;
        const tam = tamEl.value;
        const lotes = calcular(existencia, tam);
        if (!lotes.length) {
            body.innerHTML = '<tr><td colspan="4" class="muted" style="text-align:center;padding:24px;">Escribe la cantidad por lote y pulsa «Calcular lotes».</td></tr>';
            return;
        }
        body.innerHTML = lotes.map(l => {
            const prev = fechasPrevias[String(l.numero)] || {};
            const parcial = l.cantidad < parseInt(tam, 10);
            return `<tr>
                <td><strong>Lote ${l.numero}</strong>${parcial ? '<div class="muted" style="font-size:.75rem;">Parcial (sobrante)</div>' : ''}
                    <input type="hidden" name="lotes[${l.numero}][numero]" value="${l.numero}">
                </td>
                <td>${l.cantidad} und.</td>
                <td><input type="date" name="lotes[${l.numero}][fecha_vencimiento]" value="${escAttr(prev.fecha || '')}" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;"></td>
                <td><input type="text" name="lotes[${l.numero}][notas]" maxlength="500" value="${escAttr(prev.notas || '')}" placeholder="Opcional" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;"></td>
            </tr>`;
        }).join('');
    }

    document.getElementById('btn-preview-lotes')?.addEventListener('click', render);
    document.getElementById('cantidad-por-lote')?.addEventListener('change', render);
})();
</script>
@endsection
