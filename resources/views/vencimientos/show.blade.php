@extends('layouts.app')

@section('title', 'Lotes · '.$producto->nombre)

@section('content')
@php
    $nombreSede = config('inventario.display.'.$sede, $sede);
    $lotesGuardados = collect($lotesGuardados ?? []);
    $yaGuardado = $lotesGuardados->isNotEmpty();
    $enLotes = (int) $lotesGuardados->sum('cantidad');
    $disponible = max(0, (int) $existencia - $enLotes);
    $pct = $existencia > 0 ? min(100, (int) round(($enLotes / $existencia) * 100)) : 0;
    $hoy = now()->startOfDay();
    $limitePorVencer = now()->startOfDay()->addDays($diasPorVencer ?? 30);
    $lotesIniciales = $lotesGuardados->map(fn ($l) => [
        'numero' => (int) $l->numero,
        'cantidad' => (int) $l->cantidad,
        'fecha' => optional($l->fecha_vencimiento)->format('Y-m-d'),
        'notas' => (string) ($l->notas ?? ''),
    ])->values();
    $lotesVencidos = $lotesGuardados->filter(fn ($l) => $l->fecha_vencimiento && $l->fecha_vencimiento->lt($hoy));
    $lotesPorVencer = $lotesGuardados->filter(fn ($l) => $l->fecha_vencimiento && ! $l->fecha_vencimiento->lt($hoy) && $l->fecha_vencimiento->lte($limitePorVencer));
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
            <h3 style="margin-top:0;">Vencimientos</h3>

            <div style="margin:0 0 14px;padding:12px 14px;border-radius:10px;border:1px solid #bfdbfe;background:#eff6ff;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;">
                <div>
                    <div style="font-size:.72rem;font-weight:700;text-transform:uppercase;color:#64748b;letter-spacing:.03em;">Existencia</div>
                    <div style="font-size:1.35rem;font-weight:800;color:#1e40af;" id="stock-total">{{ number_format($existencia, 0) }}</div>
                </div>
                <div>
                    <div style="font-size:.72rem;font-weight:700;text-transform:uppercase;color:#64748b;letter-spacing:.03em;">En lotes</div>
                    <div style="font-size:1.35rem;font-weight:800;color:#0f766e;" id="stock-usado">{{ number_format($enLotes, 0) }}</div>
                </div>
                <div>
                    <div style="font-size:.72rem;font-weight:700;text-transform:uppercase;color:#64748b;letter-spacing:.03em;">Disponible</div>
                    <div style="font-size:1.35rem;font-weight:800;color:{{ $disponible === 0 ? '#b45309' : '#334155' }};" id="stock-restante">{{ number_format($disponible, 0) }}</div>
                </div>
                <div style="grid-column:1 / -1;">
                    <div style="height:10px;background:#dbeafe;border-radius:999px;overflow:hidden;">
                        <div id="stock-barra" style="height:100%;width:{{ $pct }}%;background:{{ $disponible === 0 ? '#f59e0b' : '#2563eb' }};border-radius:999px;transition:width .2s ease;"></div>
                    </div>
                    <div id="stock-msg" style="margin-top:6px;font-size:.8rem;font-weight:600;color:#475569;">
                        @if($yaGuardado && $disponible === 0)
                            Stock completo asignado a lotes.
                        @elseif($yaGuardado)
                            Quedan {{ number_format($disponible, 0) }} und. sin asignar (los lotes guardados no se editan).
                        @else
                            Quedan {{ number_format($existencia, 0) }} und. por asignar a lotes.
                        @endif
                    </div>
                </div>
            </div>

            @if($yaGuardado)
                @if($lotesVencidos->isNotEmpty() || $lotesPorVencer->isNotEmpty())
                    <div style="margin-bottom:12px;display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px;">
                        @if($lotesVencidos->isNotEmpty())
                            <div style="padding:10px 12px;border-radius:8px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:.88rem;">
                                <strong>⚠ {{ $lotesVencidos->count() }} lote(s) vencido(s)</strong>
                                <div style="margin-top:2px;font-size:.8rem;">Debes indicar el estado del producto.</div>
                            </div>
                        @endif
                        @if($lotesPorVencer->isNotEmpty())
                            <div style="padding:10px 12px;border-radius:8px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:.88rem;">
                                <strong>⏰ {{ $lotesPorVencer->count() }} lote(s) por vencer</strong>
                                <div style="margin-top:2px;font-size:.8rem;">Dentro de los próximos {{ $diasPorVencer ?? 30 }} días.</div>
                            </div>
                        @endif
                    </div>
                @endif

                <div style="margin-bottom:12px;padding:10px 14px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0;color:#475569;font-size:.88rem;">
                    Lotes guardados · <strong>no se pueden editar</strong> (cantidad, fecha ni notas).
                </div>

                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th style="width:90px;">Nº lote</th>
                                <th style="width:110px;">Cantidad</th>
                                <th style="width:160px;">Fecha</th>
                                <th>Notas / Estado del producto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($lotesGuardados as $l)
                                @php
                                    $vencido = $l->fecha_vencimiento && $l->fecha_vencimiento->lt($hoy);
                                    $porVencer = $l->fecha_vencimiento && ! $vencido && $l->fecha_vencimiento->lte($limitePorVencer);
                                @endphp
                                <tr>
                                    <td><strong>Lote {{ $l->numero }}</strong></td>
                                    <td>{{ number_format((int) $l->cantidad, 0) }} und.</td>
                                    <td>
                                        @if($l->fecha_vencimiento)
                                            <span style="{{ $vencido ? 'color:#b91c1c;font-weight:700;' : ($porVencer ? 'color:#b45309;font-weight:700;' : '') }}">
                                                {{ $l->fecha_vencimiento->format('d/m/Y') }}
                                            </span>
                                            @if($vencido)
                                                <div style="margin-top:2px;font-size:.75rem;font-weight:700;color:#b91c1c;">⚠ Está vencido</div>
                                            @elseif($porVencer)
                                                <div style="margin-top:2px;font-size:.75rem;font-weight:700;color:#b45309;">⏰ Por vencer</div>
                                            @endif
                                        @else
                                            <span class="muted">—</span>
                                        @endif
                                    </td>
                                    <td>{{ $l->notas ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap;">
                    <a class="btn secondary" href="{{ route('vencimientos.index') }}">Volver al listado</a>
                    <a class="btn secondary" href="{{ route('vencimientos.reporte.pdf') }}">PDF vencidos / por vencer</a>
                </div>
            @else
                <div id="alerta-stock" style="display:none;margin-bottom:12px;padding:10px 14px;border-radius:8px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;font-weight:600;"></div>
                <p class="muted" style="margin:0 0 12px;font-size:.88rem;">
                    Si la fecha ya pasó, la nota de <strong>estado del producto</strong> es obligatoria.
                </p>

                <form method="POST" action="{{ route('vencimientos.store', $producto->id) }}" id="form-lotes">
                    @csrf
                    <div class="table-wrap">
                        <table class="data-table" id="tabla-lotes">
                            <thead>
                                <tr>
                                    <th style="width:90px;">Nº lote</th>
                                    <th style="width:130px;">Cantidad</th>
                                    <th style="width:200px;">Fecha de vencimiento</th>
                                    <th>Notas / Estado</th>
                                    <th style="width:70px;"></th>
                                </tr>
                            </thead>
                            <tbody id="lotes-body"></tbody>
                        </table>
                    </div>

                    <div style="margin-top:12px;">
                        <button type="button" class="btn secondary" id="btn-agregar-lote">+ Agregar lote</button>
                    </div>

                    <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap;">
                        <button type="submit" class="btn primary" id="btn-guardar">Guardar vencimientos</button>
                        <a class="btn secondary" href="{{ route('vencimientos.index') }}">Volver al listado</a>
                    </div>
                </form>
            @endif
        </div>
    @endunless
</div>

@unless($yaGuardado)
<script>
(function () {
    const existencia = {{ (int) $existencia }};
    const iniciales = @json($lotesIniciales);
    const body = document.getElementById('lotes-body');
    const form = document.getElementById('form-lotes');
    const alerta = document.getElementById('alerta-stock');
    const btnGuardar = document.getElementById('btn-guardar');
    const stockUsado = document.getElementById('stock-usado');
    const stockRestante = document.getElementById('stock-restante');
    const stockBarra = document.getElementById('stock-barra');
    const stockMsg = document.getElementById('stock-msg');
    const diasPorVencer = {{ (int) ($diasPorVencer ?? 30) }};
    const hoy = new Date();
    hoy.setHours(0, 0, 0, 0);
    const limite = new Date(hoy);
    limite.setDate(limite.getDate() + diasPorVencer);

    if (!body || !form) return;

    let rows = (iniciales && iniciales.length)
        ? iniciales.map(l => ({
            cantidad: String(l.cantidad ?? ''),
            fecha: l.fecha || '',
            notas: l.notas || '',
        }))
        : [{ cantidad: '', fecha: '', notas: '' }];

    function esc(s) {
        return String(s ?? '').replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
    }

    function parseFecha(v) {
        if (!v) return null;
        const p = String(v).split('-');
        if (p.length !== 3) return null;
        const d = new Date(+p[0], +p[1] - 1, +p[2]);
        d.setHours(0, 0, 0, 0);
        return d;
    }

    function sumaCantidades() {
        return rows.reduce((acc, r) => acc + (parseInt(r.cantidad, 10) || 0), 0);
    }

    function syncAlerta() {
        const suma = sumaCantidades();
        const resto = existencia - suma;
        const pct = existencia > 0 ? Math.min(100, Math.round((suma / existencia) * 100)) : 0;

        if (stockUsado) stockUsado.textContent = String(suma);
        if (stockRestante) {
            stockRestante.textContent = String(resto);
            stockRestante.style.color = resto < 0 ? '#b91c1c' : (resto === 0 ? '#b45309' : '#334155');
        }
        if (stockBarra) {
            stockBarra.style.width = pct + '%';
            stockBarra.style.background = resto < 0 ? '#dc2626' : (resto === 0 ? '#f59e0b' : '#2563eb');
        }
        if (stockMsg) {
            if (resto < 0) stockMsg.textContent = 'Te pasaste por ' + Math.abs(resto) + ' und. Baja la cantidad de los lotes.';
            else if (resto === 0) stockMsg.textContent = 'Stock completo asignado a lotes.';
            else stockMsg.textContent = 'Quedan ' + resto + ' und. por asignar a lotes.';
            stockMsg.style.color = resto < 0 ? '#b91c1c' : '#475569';
        }

        if (!alerta) return;
        if (suma > existencia) {
            alerta.style.display = '';
            alerta.textContent = 'No puedes registrar más stock del que tiene ( ' + suma + ' und. vs existencia ' + existencia + ' ).';
            if (btnGuardar) btnGuardar.disabled = true;
        } else {
            alerta.style.display = 'none';
            alerta.textContent = '';
            if (btnGuardar) btnGuardar.disabled = false;
        }
    }

    function render() {
        body.innerHTML = rows.map((r, i) => {
            const num = i + 1;
            const fechaObj = parseFecha(r.fecha);
            const vencido = fechaObj && fechaObj < hoy;
            const porVencer = fechaObj && !vencido && fechaObj <= limite;
            const notaReq = vencido ? 'required minlength="3"' : '';
            const notaPh = vencido ? 'Estado del producto (obligatorio)' : 'Opcional';
            const notaBorder = vencido ? '#fca5a5' : '#cbd5e1';
            let fechaMsg = '';
            if (!r.fecha) fechaMsg = '<div style="margin-top:4px;font-size:.75rem;font-weight:700;color:#b91c1c;">Fecha obligatoria</div>';
            else if (vencido) fechaMsg = '<div style="margin-top:4px;font-size:.75rem;font-weight:700;color:#b91c1c;">⚠ Está vencido — indica el estado</div>';
            else if (porVencer) fechaMsg = '<div style="margin-top:4px;font-size:.75rem;font-weight:700;color:#b45309;">⏰ Por vencer</div>';
            return `<tr data-idx="${i}">
                <td>
                    <strong>Lote ${num}</strong>
                    <input type="hidden" name="lotes[${i}][numero]" value="${num}">
                </td>
                <td>
                    <input type="number" class="lote-cant" name="lotes[${i}][cantidad]" min="1" max="${existencia}" required
                           value="${esc(r.cantidad)}" placeholder="Ej. 1"
                           style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;">
                </td>
                <td>
                    <input type="date" class="lote-fecha" name="lotes[${i}][fecha_vencimiento]" value="${esc(r.fecha)}" required
                           style="width:100%;padding:8px 10px;border:1px solid ${!r.fecha || vencido ? '#fca5a5' : (porVencer ? '#fcd34d' : '#cbd5e1')};border-radius:6px;background:${vencido ? '#fef2f2' : '#fff'};">
                    ${fechaMsg}
                </td>
                <td>
                    <input type="text" class="lote-notas" name="lotes[${i}][notas]" maxlength="500" value="${esc(r.notas)}"
                           placeholder="${notaPh}" ${notaReq}
                           style="width:100%;padding:8px 10px;border:1px solid ${notaBorder};border-radius:6px;">
                </td>
                <td style="text-align:center;">
                    <button type="button" class="btn secondary lote-quitar" title="Quitar lote" style="padding:4px 8px;font-size:.75rem;">✕</button>
                </td>
            </tr>`;
        }).join('');
        syncAlerta();
    }

    function leerFila(tr) {
        const idx = +tr.dataset.idx;
        if (!rows[idx]) return;
        rows[idx].cantidad = tr.querySelector('.lote-cant')?.value || '';
        rows[idx].fecha = tr.querySelector('.lote-fecha')?.value || '';
        rows[idx].notas = tr.querySelector('.lote-notas')?.value || '';
    }

    body.addEventListener('input', function (e) {
        const tr = e.target.closest('tr[data-idx]');
        if (!tr) return;
        leerFila(tr);
        if (e.target.classList.contains('lote-cant') || e.target.classList.contains('lote-notas')) {
            syncAlerta();
            return;
        }
        if (e.target.classList.contains('lote-fecha')) {
            render();
            const again = body.querySelector(`tr[data-idx="${tr.dataset.idx}"] .lote-fecha`);
            if (again) again.focus();
        }
    });

    body.addEventListener('change', function (e) {
        if (!e.target.classList.contains('lote-fecha')) return;
        const tr = e.target.closest('tr[data-idx]');
        if (!tr) return;
        leerFila(tr);
        const fechaObj = parseFecha(e.target.value);
        if (fechaObj && fechaObj < hoy) {
            alert('La fecha ya pasó: este lote está vencido. Debes indicar el estado del producto en Notas.');
        }
        render();
    });

    body.addEventListener('click', function (e) {
        const btn = e.target.closest('.lote-quitar');
        if (!btn) return;
        const tr = btn.closest('tr[data-idx]');
        if (!tr) return;
        const idx = +tr.dataset.idx;
        rows.splice(idx, 1);
        if (!rows.length) rows = [{ cantidad: '', fecha: '', notas: '' }];
        render();
    });

    document.getElementById('btn-agregar-lote')?.addEventListener('click', function () {
        rows.push({ cantidad: '', fecha: '', notas: '' });
        render();
    });

    form.addEventListener('submit', function (e) {
        body.querySelectorAll('tr[data-idx]').forEach(leerFila);
        const suma = sumaCantidades();
        if (suma < 1) {
            e.preventDefault();
            alert('Agrega al menos un lote con cantidad.');
            return;
        }
        if (suma > existencia) {
            e.preventDefault();
            alert('No puedes registrar más stock del que tiene (existencia ' + existencia + ').');
            return;
        }
        const sinFecha = rows.filter(r => (parseInt(r.cantidad, 10) || 0) > 0 && !r.fecha);
        if (sinFecha.length > 0) {
            e.preventDefault();
            alert('No se puede guardar ningún lote sin fecha de vencimiento.');
            render();
            return;
        }
        const sinEstado = rows.filter(r => {
            const f = parseFecha(r.fecha);
            return f && f < hoy && String(r.notas || '').trim().length < 3;
        });
        if (sinEstado.length > 0) {
            e.preventDefault();
            alert('Los lotes vencidos requieren una nota con el estado del producto.');
            render();
            return;
        }
        const vencidos = rows.filter(r => {
            const f = parseFecha(r.fecha);
            return f && f < hoy;
        }).length;
        if (vencidos > 0 && !confirm('Hay ' + vencidos + ' lote(s) con fecha vencida. ¿Guardar de todas formas?')) {
            e.preventDefault();
        }
    });

    render();
})();
</script>
@endunless
@endsection
