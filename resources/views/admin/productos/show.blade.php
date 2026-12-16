@extends('layouts.app')

@section('title', 'Ficha producto')

@push('head')
<style>
    .fp-grid { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 16px; align-items: start; }
    .fp-main, .fp-side { min-width: 0; }
    .fp-side { display: flex; flex-direction: column; gap: 16px; margin-top: 16px; position: sticky; top: 12px; }
    @media (max-width: 980px) { .fp-grid { grid-template-columns: 1fr; } .fp-side { position: static; } }

    .fp-card-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; }
    .fp-card-head h3 { margin: 0; }
    .fp-pills { display: flex; gap: 6px; }
    .fp-pill { padding: 3px 10px; border-radius: 999px; font-size: .72rem; font-weight: 800; letter-spacing: .03em; text-transform: uppercase; }
    .fp-pill.on { background: #dcfce7; color: #166534; }
    .fp-pill.off { background: #fee2e2; color: #991b1b; }

    .fp-prices { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 14px; }
    .fp-price { background: #f0f9ff; border: 1px solid #e0f2fe; border-radius: 10px; padding: 10px 12px; }
    .fp-price small { display: block; font-size: .68rem; text-transform: uppercase; letter-spacing: .04em; font-weight: 700; color: #475569; }
    .fp-price strong { display: block; font-size: 1.45rem; line-height: 1.25; color: #0c4a6e; }
    .fp-sub { font-size: .72rem; color: #64748b; }

    .fp-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 0; margin: 0; border-top: 1px solid #eef2f7; }
    .fp-field { padding: 10px 4px; border-bottom: 1px solid #eef2f7; margin: 0; }
    .fp-field.fp-wide { grid-column: 1 / -1; }
    .fp-field dt { font-size: .68rem; text-transform: uppercase; letter-spacing: .04em; font-weight: 700; color: #64748b; margin: 0 0 3px; }
    .fp-field dd { margin: 0; color: #0f172a; font-size: .95rem; line-height: 1.4; }
    .fp-field dd.vacio { color: #cbd5e1; }
    .fp-url { word-break: break-all; font-family: ui-monospace, monospace; font-size: .8rem !important; }

    .fp-pill-btn { border: 0; cursor: pointer; font-family: inherit; transition: filter .15s; }
    .fp-pill-btn:hover { filter: brightness(.93); }
    .fp-pills form { margin: 0; }
    .fp-foto { padding: 12px; text-align: center; }
    .fp-foto-box { min-height: 160px; display: flex; align-items: center; justify-content: center; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; }
    .fp-foto-box a { display: block; line-height: 0; }
    .fp-foto img { max-width: 100%; max-height: 280px; object-fit: contain; }
    .fp-foto-vacia { display: flex; align-items: center; justify-content: center; min-height: 160px; width: 100%; color: #94a3b8; font-size: .85rem; font-weight: 600; }
    .fp-foto-acciones { display: flex; gap: 8px; justify-content: center; margin-top: 10px; flex-wrap: wrap; }
    .fp-foto-acciones form { margin: 0; }
    .fp-total { font-size: 1.4rem; font-weight: 800; color: #0f172a; }
    .fp-total small { font-size: .68rem; font-weight: 700; text-transform: uppercase; color: #94a3b8; }
    .fp-hint { margin: 0 0 8px; font-size: .78rem; }
    .fp-sedes { list-style: none; margin: 0; padding: 0; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; }
    .fp-sedes li { border-bottom: 1px solid #eef2f7; }
    .fp-sedes li:last-child { border-bottom: 0; }
    .fp-sedes li a { display: flex; justify-content: space-between; align-items: center; padding: 9px 12px; text-decoration: none; color: #1e3a8a; font-weight: 600; }
    .fp-sedes li a:hover { background: #f8fafc; }
    .fp-sedes li.is-activa { background: #eff6ff; box-shadow: inset 3px 0 0 #2563eb; }
    .fp-sedes li b { font-size: 1.05rem; color: #0f172a; font-variant-numeric: tabular-nums; }
    .fp-sedes li b.cero { color: #dc2626; }
</style>
@endpush

@section('content')
@php
    $camposEditados = $efectivo['campos_editados'] ?? [];
    $sync = $efectivo['sync'] ?? [];
    $badge = fn (string $campo) => in_array($campo, $camposEditados, true)
        ? '<span style="margin-left:6px;padding:2px 6px;border-radius:4px;background:#0f766e;color:#fff;font-size:.65rem;font-weight:700;">EDITADO</span>'
        : '<span style="margin-left:6px;padding:2px 6px;border-radius:4px;background:#e2e8f0;color:#475569;font-size:.65rem;font-weight:600;">SYNC</span>';
@endphp
<div class="panel nomina-page">
    <div class="panel-header-flex" style="flex-wrap:wrap;gap:12px;">
        <div>
            <p class="muted" style="margin:0 0 4px;">
                <a href="{{ route('admin.productos.index', ['sede' => $sede]) }}">← Catálogo</a>
            </p>
            <h1 style="margin:0;">{{ $efectivo['nombre'] ?: 'Producto' }}</h1>
            <p class="muted" style="margin:4px 0 0;font-family:ui-monospace,monospace;">
                {{ \App\Support\Sku::principal($producto->codigo) }}
                @if($efectivo['editado'])
                    <span style="margin-left:8px;padding:2px 8px;border-radius:999px;background:#ecfdf5;color:#047857;font-size:.75rem;font-weight:700;">Tiene edición manual</span>
                @else
                    <span style="margin-left:8px;padding:2px 8px;border-radius:999px;background:#f1f5f9;color:#64748b;font-size:.75rem;font-weight:600;">Solo sincronizador</span>
                @endif
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-start;">
            @if(!$editando)
                <a class="btn primary" href="{{ route('admin.productos.show', ['id' => $producto->id, 'sede' => $sede, 'editar' => 1]) }}">Editar</a>
            @else
                <a class="btn secondary" href="{{ route('admin.productos.show', ['id' => $producto->id, 'sede' => $sede]) }}">Cancelar</a>
            @endif
            @if($efectivo['editado'])
                <form method="POST" action="{{ route('admin.productos.restaurar_sync', $producto->id) }}" onsubmit="return confirm('¿Borrar la edición manual y volver a mostrar solo lo del sincronizador?')">
                    @csrf
                    <input type="hidden" name="sede" value="{{ $sede }}">
                    <button class="btn secondary" type="submit">Restaurar sync</button>
                </form>
            @endif
        </div>
    </div>

    <p class="muted" style="margin-top:12px;font-size:.82rem;">
        Lo editado se guarda aparte: se muestra primero la edición y, si no hay, el dato del sincronizador.
    </p>

    @if(session('success'))
        <div style="margin-top:12px;padding:10px 14px;border-radius:8px;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div style="margin-top:12px;padding:10px 14px;border-radius:8px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;">{{ session('error') }}</div>
    @endif
    @if($errors->any())
        <div style="margin-top:12px;padding:10px 14px;border-radius:8px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    <div class="fp-grid">
    <div class="fp-main">
    @if($editando)
        <form method="POST" action="{{ route('admin.productos.update', $producto->id) }}" class="nomina-card" style="margin-top:16px;">
            @csrf
            <input type="hidden" name="sede" value="{{ $sede }}">
            <h3 style="margin-top:0;">Editar ficha</h3>
            <p class="muted" style="margin-top:0;">Deja vacío un campo para volver a usar el valor del sincronizador.</p>

            <div class="filter-bar" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">
                <div class="field" style="grid-column:1/-1;">
                    <label>Nombre / descripción</label>
                    <input type="text" name="nombre" value="{{ old('nombre', $efectivo['nombre']) }}">
                    <div class="muted" style="font-size:.75rem;margin-top:4px;">Sync: {{ $sync['nombre'] ?: '—' }}</div>
                </div>
                <div class="field">
                    <label>Categoría</label>
                    <input type="text" name="categoria" value="{{ old('categoria', $efectivo['categoria']) }}">
                    <div class="muted" style="font-size:.75rem;margin-top:4px;">Sync: {{ $sync['categoria'] ?: '—' }}</div>
                </div>
                <div class="field">
                    <label>Subcategoría</label>
                    <input type="text" name="subcategoria" value="{{ old('subcategoria', $efectivo['subcategoria']) }}">
                    <div class="muted" style="font-size:.75rem;margin-top:4px;">Sync: {{ $sync['subcategoria'] ?: '—' }}</div>
                </div>
                <div class="field">
                    <label>Proveedor</label>
                    <input type="text" name="proveedor" value="{{ old('proveedor', $efectivo['proveedor']) }}">
                    <div class="muted" style="font-size:.75rem;margin-top:4px;">Sync: {{ $sync['proveedor'] ?: '—' }}</div>
                </div>
                <div class="field">
                    <label>Precio unidad</label>
                    <input type="number" step="0.01" min="0" name="precio_unidad" value="{{ old('precio_unidad', $efectivo['precio_unidad']) }}">
                    <div class="muted" style="font-size:.75rem;margin-top:4px;">Sync: {{ number_format((float) ($sync['precio_unidad'] ?? 0), 2) }}</div>
                </div>
                <div class="field">
                    <label>Precio mayor</label>
                    <input type="number" step="0.01" min="0" name="precio_mayor" value="{{ old('precio_mayor', $efectivo['precio_mayor']) }}">
                    <div class="muted" style="font-size:.75rem;margin-top:4px;">Sync: {{ number_format((float) ($sync['precio_mayor'] ?? 0), 2) }}</div>
                </div>
                <div class="field">
                    <label>Unidad de manejo (mín. compra al mayor)</label>
                    <input type="number" step="1" min="1" name="lote_inicial" value="{{ old('lote_inicial', $efectivo['lote_inicial']) }}" placeholder="Ej. 12">
                    <div class="muted" style="font-size:.75rem;margin-top:4px;">Cantidad mínima al comprar en catálogo / factura al mayor. Vacío = sin mínimo.</div>
                </div>
                <div class="field" style="grid-column:1/-1;">
                    <label>URL imagen</label>
                    <input type="text" name="url_imagen" value="{{ old('url_imagen', $efectivo['url_imagen']) }}">
                    <div class="muted" style="font-size:.75rem;margin-top:4px;">Sync: {{ $sync['url_imagen'] ?: '—' }}</div>
                </div>
                <div class="field" style="grid-column:1/-1;">
                    <label>Descripción ampliada (solo edición)</label>
                    <textarea name="descripcion_ampliada" rows="4" style="width:100%;">{{ old('descripcion_ampliada', $efectivo['descripcion_ampliada']) }}</textarea>
                </div>
            </div>

            <div style="margin-top:16px;display:flex;gap:8px;">
                <button class="btn primary" type="submit">Guardar edición</button>
                <a class="btn secondary" href="{{ route('admin.productos.show', ['id' => $producto->id, 'sede' => $sede]) }}">Cancelar</a>
            </div>
        </form>
    @else
        <div class="nomina-card fp-card" style="margin-top:16px;">
            <div class="fp-card-head">
                <h3>Datos que se muestran</h3>
                <div class="fp-pills">
                    <form method="POST" action="{{ route('admin.productos.toggle_oculto', $producto->id) }}"
                          onsubmit="return confirm('{{ $producto->oculto ? '¿Volver a mostrar este producto en catálogos y vistas?' : '¿Ocultar este producto en todas las sedes, catálogos y vistas?' }}')">
                        @csrf
                        <button type="submit" class="fp-pill fp-pill-btn {{ $producto->oculto ? 'off' : 'on' }}"
                                title="{{ $producto->oculto ? 'Clic para volver a mostrarlo' : 'Clic para ocultarlo' }}">
                            {{ $producto->oculto ? 'Oculto' : 'Visible' }} ⇄
                        </button>
                    </form>
                    <form method="POST" action="{{ route('admin.productos.toggle_activo', $producto->id) }}"
                          onsubmit="return confirm('{{ $producto->activo ? '¿Desactivar este producto? Dejará de aparecer en catálogos y stock.' : '¿Activar este producto?' }}')">
                        @csrf
                        <input type="hidden" name="sede" value="{{ $sede }}">
                        <button type="submit" class="fp-pill fp-pill-btn {{ $producto->activo ? 'on' : 'off' }}"
                                title="{{ $producto->activo ? 'Clic para desactivarlo' : 'Clic para activarlo' }}">
                            {{ $producto->activo ? 'Activo' : 'Inactivo' }} ⇄
                        </button>
                    </form>
                </div>
            </div>

            <div class="fp-prices">
                <div class="fp-price">
                    <small>Precio unidad {!! $badge('precio_unidad') !!}</small>
                    <strong>${{ number_format((float) ($efectivo['precio_unidad'] ?? 0), 2) }}</strong>
                </div>
                <div class="fp-price">
                    <small>Precio mayor {!! $badge('precio_mayor') !!}</small>
                    <strong>${{ number_format((float) ($efectivo['precio_mayor'] ?? 0), 2) }}</strong>
                </div>
                <div class="fp-price">
                    <small>Unidad de manejo {!! $badge('lote_inicial') !!}</small>
                    <strong>{{ $efectivo['lote_inicial'] ? ((int) $efectivo['lote_inicial']).' und.' : '—' }}</strong>
                    @if($efectivo['lote_inicial'])<span class="fp-sub">mín. de compra al mayor</span>@endif
                </div>
            </div>

            <dl class="fp-fields">
                <div class="fp-field fp-wide">
                    <dt>Nombre {!! $badge('nombre') !!}</dt>
                    <dd>{{ $efectivo['nombre'] ?: '—' }}</dd>
                </div>
                <div class="fp-field">
                    <dt>Categoría {!! $badge('categoria') !!}</dt>
                    <dd class="{{ $efectivo['categoria'] ? '' : 'vacio' }}">{{ $efectivo['categoria'] ?: '—' }}</dd>
                </div>
                <div class="fp-field">
                    <dt>Subcategoría {!! $badge('subcategoria') !!}</dt>
                    <dd class="{{ $efectivo['subcategoria'] ? '' : 'vacio' }}">{{ $efectivo['subcategoria'] ?: '—' }}</dd>
                </div>
                <div class="fp-field">
                    <dt>Proveedor {!! $badge('proveedor') !!}</dt>
                    <dd class="{{ $efectivo['proveedor'] ? '' : 'vacio' }}">{{ $efectivo['proveedor'] ?: '—' }}</dd>
                </div>
                <div class="fp-field fp-wide">
                    <dt>URL imagen {!! $badge('url_imagen') !!}</dt>
                    <dd class="fp-url {{ $efectivo['url_imagen'] ? '' : 'vacio' }}">{{ $efectivo['url_imagen'] ?: '—' }}</dd>
                </div>
                <div class="fp-field fp-wide">
                    <dt>Descripción ampliada {!! $badge('descripcion_ampliada') !!}</dt>
                    <dd class="{{ $efectivo['descripcion_ampliada'] ? '' : 'vacio' }}">{{ $efectivo['descripcion_ampliada'] ?: '—' }}</dd>
                </div>
            </dl>
        </div>

        @if($efectivo['editado'])
            <div class="nomina-card" style="margin-top:16px;">
                <h3 style="margin-top:0;">Comparación sync vs edición</h3>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Campo</th>
                            <th>Sincronizador</th>
                            <th>Edición (prioridad)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($camposEditados as $campo)
                            <tr>
                                <td>{{ str_replace('_', ' ', $campo) }}</td>
                                <td class="muted">
                                    @if(in_array($campo, ['precio_unidad', 'precio_mayor'], true))
                                        ${{ number_format((float) ($sync[$campo] ?? 0), 2) }}
                                    @elseif($campo === 'lote_inicial')
                                        —
                                    @else
                                        {{ $sync[$campo] ?? '—' }}
                                    @endif
                                </td>
                                <td>
                                    <strong>
                                        @if(in_array($campo, ['precio_unidad', 'precio_mayor'], true))
                                            ${{ number_format((float) ($efectivo[$campo] ?? 0), 2) }}
                                        @elseif($campo === 'lote_inicial')
                                            {{ (int) ($efectivo[$campo] ?? 0) }} und.
                                        @else
                                            {{ $efectivo[$campo] ?: '—' }}
                                        @endif
                                    </strong>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
    </div>{{-- /fp-main --}}

    <aside class="fp-side">
        @php
            $imgEditada = in_array('url_imagen', $camposEditados, true);
            $imgUrl = (string) ($efectivo['url_imagen'] ?? '');
        @endphp
        <div class="nomina-card fp-card fp-foto">
            <div class="fp-foto-box">
                @if($imgUrl !== '')
                    <a href="{{ $imgUrl }}" target="_blank" rel="noopener" title="Abrir imagen completa">
                        <img src="{{ $imgUrl }}" alt="{{ $efectivo['nombre'] }}" loading="lazy"
                             onerror="this.style.display='none';this.parentElement.nextElementSibling.style.display='flex'">
                    </a>
                    <div class="fp-foto-vacia" style="display:none;">No se pudo cargar la imagen</div>
                @else
                    <div class="fp-foto-vacia">Sin imagen</div>
                @endif
            </div>
            <div class="fp-foto-acciones">
                <form method="POST" action="{{ route('admin.productos.imagen', $producto->id) }}" enctype="multipart/form-data" id="form-imagen">
                    @csrf
                    <input type="hidden" name="sede" value="{{ $sede }}">
                    <input type="file" name="imagen" id="input-imagen" accept="image/jpeg,image/png,image/webp" hidden
                           onchange="if(this.files.length){document.getElementById('btn-imagen').textContent='Subiendo…';document.getElementById('btn-imagen').disabled=true;this.form.submit();}">
                    <button type="button" class="btn secondary" id="btn-imagen" onclick="document.getElementById('input-imagen').click()">
                        {{ $imgUrl !== '' ? 'Cambiar imagen' : 'Subir imagen' }}
                    </button>
                </form>
                @if($imgEditada)
                    <form method="POST" action="{{ route('admin.productos.imagen_quitar', $producto->id) }}"
                          onsubmit="return confirm('¿Quitar la imagen editada y volver a la del sincronizador?')">
                        @csrf
                        <input type="hidden" name="sede" value="{{ $sede }}">
                        <button type="submit" class="btn secondary" style="color:#b45309;">Quitar</button>
                    </form>
                @endif
            </div>
            <p class="muted fp-hint" style="margin:8px 0 0;text-align:center;">
                JPG, PNG o WEBP · máx. 8 MB
                @if($imgEditada) · <b>imagen editada</b> @endif
            </p>
        </div>

        <div class="nomina-card fp-card">
            <div class="fp-card-head">
                <h3>Stock por sede</h3>
                <span class="fp-total" title="Existencia total">{{ number_format((float) $stocks->sum('existencia'), 0) }} <small>total</small></span>
            </div>
            <p class="muted fp-hint">Haz clic en una sede para trabajar sus lotes / vencimientos.</p>
            <ul class="fp-sedes">
                @forelse($stocks as $fila)
                    @php $activa = strtoupper($fila->sede) === strtoupper($sede); $ex = (float) $fila->existencia; @endphp
                    <li class="{{ $activa ? 'is-activa' : '' }}">
                        <a href="{{ route('admin.productos.show', ['id' => $producto->id, 'sede' => $fila->sede]) }}">
                            <span>{{ config('inventario.display.'.$fila->sede, $fila->sede) }}</span>
                            <b class="{{ $ex <= 0 ? 'cero' : '' }}">{{ number_format($ex, 0) }}</b>
                        </a>
                    </li>
                @empty
                    <li class="muted" style="padding:10px 12px;">Sin stock registrado.</li>
                @endforelse
            </ul>
        </div>
    </aside>
    </div>{{-- /fp-grid --}}

    @if($lotesDisponibles ?? false)
        @php
            $fechasPorNumero = collect($lotesGuardados ?? [])->keyBy('numero');
            $preview = collect($lotesPrevistos ?? []);
            if ($preview->isEmpty() && $fechasPorNumero->isNotEmpty()) {
                $preview = $fechasPorNumero->map(fn ($l) => ['numero' => $l->numero, 'cantidad' => $l->cantidad])->values();
            }
        @endphp
        <div class="nomina-card" style="margin-top:16px;" id="lotes-vencimiento">
            <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start;">
                <div>
                    <h3 style="margin-top:0;">Lotes y fecha de vencimiento</h3>
                    <p class="muted" style="margin-top:0;">
                        Sede: <strong>{{ config('inventario.display.'.$sede, $sede) }}</strong>
                        · Existencia: <strong id="lote-existencia">{{ number_format($existenciaSede ?? 0, 0) }}</strong>
                    </p>
                </div>
                @if(session('sede_local'))
                    <a class="btn secondary" href="{{ route('vencimientos.show', $producto->id) }}">Abrir módulo de supervisores</a>
                @endif
            </div>
            <p style="font-size:.9rem;color:#334155;">
                Primero indica cuántas unidades maneja un lote. Si el lote es de 5 y hay 15, salen 3 lotes.
                Si hay 14, quedan 2 lotes de 5 y uno de 4 (las unidades que “faltan” se entienden vendidas).
            </p>

            <form method="POST" action="{{ route('admin.productos.lotes', $producto->id) }}" id="form-lotes">
                @csrf
                <input type="hidden" name="sede" value="{{ $sede }}">
                <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin-bottom:14px;">
                    <div>
                        <label style="display:block;font-size:.85rem;font-weight:600;margin-bottom:4px;">Cantidad por lote</label>
                        <input type="number" name="cantidad_por_lote" id="cantidad-por-lote" min="1" max="100000"
                               value="{{ old('cantidad_por_lote', $cantidadPorLote ?: '') }}"
                               required placeholder="Ej. 5"
                               style="width:140px;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;">
                    </div>
                    <button type="button" class="btn secondary" id="btn-preview-lotes">Calcular lotes</button>
                    <button type="submit" class="btn primary">Guardar vencimientos</button>
                </div>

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
                                    $num = (int) ($lote['numero'] ?? $lote->numero ?? 0);
                                    $cant = (int) ($lote['cantidad'] ?? $lote->cantidad ?? 0);
                                    $guardado = $fechasPorNumero->get($num);
                                    $esSobrante = ($cantidadPorLote ?? 0) > 0 && $cant < (int) $cantidadPorLote;
                                @endphp
                                <tr>
                                    <td>
                                        <strong>Lote {{ $num }}</strong>
                                        @if($esSobrante)
                                            <div class="muted" style="font-size:.75rem;">Parcial (sobrante)</div>
                                        @endif
                                        <input type="hidden" name="lotes[{{ $num }}][numero]" value="{{ $num }}">
                                    </td>
                                    <td>{{ $cant }} und.</td>
                                    <td>
                                        <input type="date" name="lotes[{{ $num }}][fecha_vencimiento]" required
                                               value="{{ old('lotes.'.$num.'.fecha_vencimiento', optional($guardado?->fecha_vencimiento)->format('Y-m-d')) }}"
                                               style="padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;">
                                    </td>
                                    <td>
                                        <input type="text" name="lotes[{{ $num }}][notas]" maxlength="500"
                                               value="{{ old('lotes.'.$num.'.notas', $guardado?->notas) }}"
                                               placeholder="Opcional"
                                               style="width:100%;padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;">
                                    </td>
                                </tr>
                            @empty
                                <tr id="lotes-vacio">
                                    <td colspan="4" class="muted">Indica la cantidad por lote y pulsa «Calcular lotes».</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </form>
        </div>

        @php
            $fechasPreviasJs = collect($lotesGuardados ?? [])->mapWithKeys(function ($l) {
                return [
                    (string) $l->numero => [
                        'fecha' => optional($l->fecha_vencimiento)->format('Y-m-d'),
                        'notas' => $l->notas,
                    ],
                ];
            });
        @endphp
        <script>
        (function () {
            const existencia = {{ (int) ($existenciaSede ?? 0) }};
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

            function render() {
                const tam = document.getElementById('cantidad-por-lote').value;
                const lotes = calcular(existencia, tam);
                const body = document.getElementById('lotes-body');
                if (!lotes.length) {
                    body.innerHTML = '<tr><td colspan="4" class="muted">Indica la cantidad por lote y pulsa «Calcular lotes».</td></tr>';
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
                        <td><input type="date" name="lotes[${l.numero}][fecha_vencimiento]" value="${prev.fecha || ''}" style="padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;"></td>
                        <td><input type="text" name="lotes[${l.numero}][notas]" maxlength="500" value="${(prev.notas || '').replace(/"/g, '&quot;')}" placeholder="Opcional" style="width:100%;padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;"></td>
                    </tr>`;
                }).join('');
            }

            document.getElementById('btn-preview-lotes')?.addEventListener('click', render);
            document.getElementById('cantidad-por-lote')?.addEventListener('change', render);
        })();
        </script>
    @else
        <div class="nomina-card" style="margin-top:16px;">
            <h3 style="margin-top:0;">Lotes y fecha de vencimiento</h3>
            <p class="muted">Falta crear las tablas. Ejecuta <code>php artisan migrate</code>.</p>
        </div>
    @endif
</div>
@endsection
