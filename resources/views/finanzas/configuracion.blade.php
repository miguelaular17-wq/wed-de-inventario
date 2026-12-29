@extends('layouts.app')

@section('title', 'Finanzas · Configuración')

@section('content')
@php
    $puedeEditar = auth()->user()?->canAccess('finanzas.editar');
    $campo = 'width:100%; padding:7px 10px; border:1px solid #cbd5e1; border-radius:6px; background:white;';
    $paneles = [
        \App\Models\FinanzasCatalogo::TIPO_GASTO => ['Tipos de gasto', '#1a4273', 'Se suman a los ' . count($tiposSistema) . ' tipos del sistema en Flujo de Caja (egresos e ingresos) y en Cuentas por pagar.'],
        \App\Models\FinanzasCatalogo::BENEFICIARIO => ['Beneficiarios', '#0f766e', 'Aparecen en el selector de beneficiario de los egresos, junto a los proveedores del inventario.'],
        \App\Models\FinanzasCatalogo::VEHICULO => ['Vehículos', '#b45309', 'Aparecen en la lista «Placa del vehículo» de los egresos de Flujo de Caja y de Tesorería.'],
    ];
@endphp
<div style="max-width: 1200px; margin: 0 auto;">
    <h1 style="margin: 0 0 4px;">Configuración de Finanzas</h1>
    <p class="muted" style="margin: 0 0 14px;">Agrega opciones a los formularios sin tocar el sistema. Lo desactivado deja de aparecer en los formularios, pero los movimientos que ya lo usan no cambian.</p>

    <div style="display:flex; gap:6px; border-bottom:1px solid #e2e8f0; margin:0 0 18px;">
        <a href="{{ route('finanzas.configuracion') }}" style="padding:9px 16px; border-radius:8px 8px 0 0; font-weight:700; font-size:.88rem; text-decoration:none; border:1px solid #e2e8f0; border-bottom-color:white; margin-bottom:-1px; background:white; color:#1d4ed8;">Tipos de gasto, beneficiarios y vehículos</a>
        <a href="{{ route('finanzas.cuentas') }}" style="padding:9px 16px; border-radius:8px 8px 0 0; font-weight:700; font-size:.88rem; text-decoration:none; border:1px solid transparent; margin-bottom:-1px; color:#475569;">Cuentas bancarias</a>
    </div>

    @if($errors->any())<div class="alert error" style="margin-bottom:12px;">{{ $errors->first() }}</div>@endif

    @if(! $listo)
        <div class="panel" style="padding:16px; color:#9a3412;">Falta crear la tabla de configuración: ejecuta las migraciones (<code>php artisan migrate</code>).</div>
    @else
    @if($sinMigrar)
        <div class="panel" style="padding:12px 14px; margin-bottom:14px; background:#fff7ed; border:1px solid #fdba74; color:#9a3412; font-size:.86rem;">
            Los tipos de gasto y cuentas del sistema todavía no están en esta lista (siguen saliendo en los formularios igual).
            Para poder verlos y desactivarlos aquí, ejecuta una vez: <code>php artisan db:seed --class=FinanzasCatalogoSeeder</code>
        </div>
    @endif
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 16px; align-items: start;">
        @foreach($paneles as $tipo => [$titulo, $color, $ayuda])
            @php $lista = $items->get($tipo, collect()); @endphp
            <div class="panel" id="panel-{{ $tipo }}" style="padding: 16px; border-top: 4px solid {{ $color }};">
                <h3 style="margin: 0 0 4px; color: {{ $color }};">{{ $titulo }}</h3>
                <p class="muted" style="margin: 0 0 12px; font-size: .82rem;">{{ $ayuda }}</p>

                @if($puedeEditar)
                <form method="POST" action="{{ route('finanzas.configuracion.store') }}" style="display:grid; gap:8px; margin-bottom: 14px;">
                    @csrf
                    <input type="hidden" name="tipo" value="{{ $tipo }}">
                    @if($tipo === \App\Models\FinanzasCatalogo::TIPO_GASTO)
                        <div style="display:grid; grid-template-columns: 90px 1fr; gap:8px;">
                            <input type="text" name="codigo" inputmode="numeric" placeholder="Código" value="{{ old('tipo') === $tipo ? old('codigo') : '' }}" style="{{ $campo }}">
                            <input type="text" name="nombre" required maxlength="200" placeholder="Ej. GASTOS DE VIGILANCIA" value="{{ old('tipo') === $tipo ? old('nombre') : '' }}" style="{{ $campo }}">
                        </div>
                        <small class="muted">Queda como «102 - GASTOS DE VIGILANCIA». El último código del sistema es {{ \Illuminate\Support\Str::before(last($tiposSistema), ' ') }}.</small>
                    @elseif($tipo === \App\Models\FinanzasCatalogo::BENEFICIARIO)
                        <input type="text" name="nombre" required maxlength="200" placeholder="Nombre o razón social" value="{{ old('tipo') === $tipo ? old('nombre') : '' }}" style="{{ $campo }}">
                    @elseif($tipo === \App\Models\FinanzasCatalogo::VEHICULO)
                        <input type="text" name="nombre" required maxlength="40" aria-label="Placa" placeholder="Placa (ej. AB123CD)" value="{{ old('tipo') === $tipo ? old('nombre') : '' }}" style="{{ $campo }}">
                        <input type="text" name="descripcion" maxlength="120" aria-label="Descripción del vehículo" placeholder="Descripción opcional (ej. Toyota Hilux blanca)" value="{{ old('tipo') === $tipo ? old('descripcion') : '' }}" style="{{ $campo }}">
                    @else
                        <input type="text" name="banco" required list="bancosSistema" maxlength="120" placeholder="Banco (ej. Banesco, BNC, Binance)" value="{{ old('tipo') === $tipo ? old('banco') : '' }}" style="{{ $campo }}">
                        <datalist id="bancosSistema">@foreach($bancos as $b)<option value="{{ $b }}">@endforeach</datalist>
                        <input type="text" name="nombre" required maxlength="200" placeholder="Empresa / titular (ej. Tecno House)" value="{{ old('tipo') === $tipo ? old('nombre') : '' }}" style="{{ $campo }}">
                        <label style="font-size:.78rem; color:#475569; font-weight:600;">Grupo en «Banco y Titular» (egresos)</label>
                        <select name="categoria" required style="{{ $campo }}"
                                onchange="const s = this.form.querySelector('[name=reporte_categoria]'); const m = @js($seccionPorGrupo); s.value = m[this.value] ?? '';">
                            @foreach($categorias as $cat)
                                <option value="{{ $cat }}" @selected(old('categoria') === $cat)>{{ $cat }}</option>
                            @endforeach
                        </select>
                        <label style="font-size:.78rem; color:#475569; font-weight:600;">Mostrar en Flujo de Caja (Disponibilidad) y en el reporte</label>
                        <div style="display:grid; grid-template-columns: 1fr 52px; gap:8px;">
                            <select name="reporte_categoria" style="{{ $campo }}">
                                <option value="">No mostrar</option>
                                @foreach($secciones as $sec => $etiqueta)
                                    <option value="{{ $sec }}" @selected(old('reporte_categoria', $seccionPorGrupo[old('categoria', $categorias[0])] ?? '') === $sec)>{{ $etiqueta }}</option>
                                @endforeach
                            </select>
                            <input type="color" name="color_tc" value="{{ old('color_tc', '#f4b183') }}" title="Color de la columna TC en Disponibilidad" style="width:100%; height:36px; padding:2px; border:1px solid #cbd5e1; border-radius:6px;">
                        </div>
                    @endif
                    <button type="submit" class="btn primary" style="justify-self:start; padding:7px 16px;">Agregar</button>
                </form>
                @endif

                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px;">
                    <span style="font-size:.78rem; font-weight:700; text-transform:uppercase; color:#64748b;">En la lista ({{ $lista->where('activo', true)->count() }} activos{{ $lista->where('activo', false)->count() ? ' · ' . $lista->where('activo', false)->count() . ' desactivados' : '' }})</span>
                    @if($lista->count() > 8)
                        <input type="search" placeholder="Buscar…" oninput="const q = this.value.toLowerCase(); this.closest('.panel').querySelectorAll('[data-item]').forEach(el => el.style.display = el.dataset.item.includes(q) ? '' : 'none');"
                               style="width:150px; padding:4px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:.8rem;">
                    @endif
                </div>
                <div style="max-height: 420px; overflow-y: auto;">
                @forelse($lista as $item)
                    <div data-item="{{ mb_strtolower($item->banco . ' ' . $item->nombre . ' ' . $item->categoria) }}" style="display:flex; justify-content:space-between; align-items:center; gap:8px; padding:6px 0; border-top:1px solid #eef2f7; {{ $item->activo ? '' : 'opacity:.5;' }}">
                        <div style="font-size:.86rem;">
                            @if($tipo === \App\Models\FinanzasCatalogo::CUENTA)
                                <strong>{{ $item->banco }}</strong> · {{ $item->nombre }}
                                <div class="muted" style="font-size:.72rem;">{{ $item->categoria }}</div>
                                @if($item->reporte_categoria)
                                    <div style="font-size:.72rem; color:#0f766e; font-weight:600;">📊 {{ $secciones[$item->reporte_categoria] ?? $item->reporte_categoria }}</div>
                                @endif
                                @if($puedeEditar && $item->activo && $item->origen === 'manual')
                                    <form method="POST" action="{{ route('finanzas.configuracion.reporte', $item) }}" style="display:flex; gap:4px; margin-top:4px;">
                                        @csrf
                                        <select name="reporte_categoria" style="font-size:.74rem; padding:2px 4px; border:1px solid #cbd5e1; border-radius:4px; max-width:210px;">
                                            <option value="">No sale en Flujo de Caja ni en el reporte</option>
                                            @foreach($secciones as $sec => $etiqueta)
                                                <option value="{{ $sec }}" @selected($item->reporte_categoria === $sec)>{{ $etiqueta }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" style="font-size:.72rem; padding:2px 6px; border:1px solid #cbd5e1; border-radius:4px; background:#f8fafc; cursor:pointer;">Guardar</button>
                                    </form>
                                @endif
                            @elseif($tipo === \App\Models\FinanzasCatalogo::VEHICULO)
                                <strong>{{ $item->nombre }}</strong>@if($item->categoria) · {{ $item->categoria }}@endif
                            @else
                                {{ $item->nombre }}
                            @endif
                            @if($item->origen !== 'manual')<span class="muted" style="font-size:.7rem;"> · {{ $item->origen === 'sistema' ? 'del sistema' : 'ya usado en egresos' }}</span>@endif
                            @unless($item->activo)<span style="font-size:.72rem; color:#b91c1c; font-weight:700;"> · desactivado</span>@endunless
                            @if($tipo === \App\Models\FinanzasCatalogo::VEHICULO && $puedeEditar)
                                <details style="margin-top:2px;">
                                    <summary style="cursor:pointer; font-size:.74rem; color:#1d4ed8;">Editar</summary>
                                    <form method="POST" action="{{ route('finanzas.configuracion.vehiculo', $item) }}" style="display:grid; gap:4px; margin-top:4px;">
                                        @csrf
                                        <input type="text" name="nombre" required maxlength="40" aria-label="Editar placa" value="{{ $item->nombre }}" style="{{ $campo }} padding:4px 8px;">
                                        <input type="text" name="descripcion" maxlength="120" aria-label="Editar descripción" placeholder="Descripción" value="{{ $item->categoria }}" style="{{ $campo }} padding:4px 8px;">
                                        <button type="submit" style="justify-self:start; font-size:.74rem; padding:3px 10px; border:1px solid #cbd5e1; border-radius:4px; background:#f8fafc; cursor:pointer;">Guardar</button>
                                    </form>
                                </details>
                            @endif
                        </div>
                        @if($puedeEditar)
                            <form method="POST" action="{{ route('finanzas.configuracion.toggle', $item) }}">
                                @csrf
                                <button type="submit" style="font-size:.75rem; padding:3px 8px; border-radius:4px; cursor:pointer; border:1px solid {{ $item->activo ? '#fecaca' : '#bbf7d0' }}; background:{{ $item->activo ? '#fee2e2' : '#dcfce7' }}; color:{{ $item->activo ? '#b91c1c' : '#166534' }};">
                                    {{ $item->activo ? 'Desactivar' : 'Activar' }}
                                </button>
                            </form>
                        @endif
                    </div>
                @empty
                    <div class="muted" style="font-size:.82rem;">Todavía no hay nada agregado.</div>
                @endforelse
                </div>

                @if($tipo === \App\Models\FinanzasCatalogo::TIPO_GASTO)
                    <details style="margin-top:10px;">
                        <summary style="cursor:pointer; font-size:.8rem; color:#475569;">Ver los {{ count($tiposSistema) }} tipos del sistema</summary>
                        <div style="max-height:220px; overflow:auto; font-size:.78rem; color:#475569; margin-top:6px;">
                            @foreach($tiposSistema as $t)<div>{{ $t }}</div>@endforeach
                        </div>
                    </details>
                @endif
            </div>
        @endforeach
        <a href="{{ route('finanzas.cuentas') }}" class="panel" style="padding: 16px; border-top: 4px solid #7c3aed; text-decoration:none; color:inherit; display:block;">
            <h3 style="margin: 0 0 4px; color: #7c3aed;">Empresas y cuentas →</h3>
            <p class="muted" style="margin: 0 0 10px; font-size: .82rem;">
                Ahora tienen su propio módulo, <strong>Cuentas bancarias</strong>: una fila por cuenta, con sus grupos en «Banco y Titular»,
                su sección en Disponibilidad y el reporte, el número de cuenta, el color y el orden, todo editable.
            </p>
            <span class="btn primary" style="padding:7px 16px;">Abrir Cuentas bancarias</span>
        </a>
    </div>
    @endif
</div>
@endsection
