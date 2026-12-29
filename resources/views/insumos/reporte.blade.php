@extends('layouts.app')

@section('title', 'Insumos · Por comprar / No aplica')

@push('head')
<style>
    .ir { max-width: 1200px; margin: 0 auto; }
    .ir-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; margin: 16px 0; }
    .ir-kpi { display: block; text-decoration: none; background: #fff; border: 1px solid #e2e8f0; border-left: 4px solid var(--c); border-radius: 12px; padding: 12px 14px; color: inherit; }
    .ir-kpi.on { background: var(--bg); box-shadow: 0 0 0 2px var(--c) inset; }
    .ir-kpi small { display: block; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; font-weight: 700; color: #64748b; }
    .ir-kpi strong { font-size: 1.7rem; color: var(--c); line-height: 1.2; }
    .ir-filtros { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; padding: 10px 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; }
    .ir-filtros label { display: block; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; font-weight: 700; color: #64748b; margin-bottom: 3px; }
    .ir-filtros input, .ir-filtros select { padding: 7px 9px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; font-size: .86rem; }
    .ir-wrap { margin-top: 14px; border: 1px solid #e2e8f0; border-radius: 12px; overflow: auto; max-height: 70vh; background: #fff; }
    .ir-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .88rem; }
    .ir-table th { position: sticky; top: 0; background: #f1f5f9; color: #475569; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; padding: 10px 12px; text-align: left; border-bottom: 1px solid #e2e8f0; white-space: nowrap; }
    .ir-table td { padding: 9px 12px; border-bottom: 1px solid #eef2f7; vertical-align: middle; }
    .ir-table tbody tr:hover td { background: #f8fafc; }
    .ir-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .ir-pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: .68rem; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; white-space: nowrap; }
    .ir-pill.por_comprar { background: #fef3c7; color: #92400e; }
    .ir-pill.no_aplica { background: #e2e8f0; color: #475569; }
    .ir-cambiar { margin: 0; display: inline-flex; gap: 6px; align-items: center; }
    .ir-cambiar select { padding: 5px 8px; border: 1px solid #cbd5e1; border-radius: 7px; font-size: .8rem; background: #fff; }
    .ir-sub { display: block; font-size: .74rem; color: #94a3b8; }
</style>
@endpush

@section('content')
@php
    $motivoActual = $filtros['motivo'] ?? '';
    $qs = fn (array $extra = []) => array_filter(array_merge(request()->only(['q', 'sede', 'desde', 'hasta', 'agrupar']), $extra), fn ($v) => $v !== null && $v !== '');
@endphp
<div class="panel ir">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
        <div>
            <h1 style="margin:0;">Insumos · Por comprar / No aplica</h1>
            <p class="muted" style="margin:4px 0 0;">Productos que no se enviaron en despacho. Filtra y cambia el motivo si hace falta. Los marcados «No aplica» quedan bloqueados y nadie puede volver a pedirlos.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a class="btn" href="{{ route('insumos.reporte', $qs(['motivo' => $motivoActual, 'export' => 'csv'])) }}">Descargar CSV</a>
            @if(auth()->user()->canAccess('insumos.despachar'))
                <a class="btn" href="{{ route('insumos.despacho') }}">Despachar</a>
            @endif
        </div>
    </div>

    @if(session('success'))<div class="alert success" style="margin-top:12px;">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert error" style="margin-top:12px;">{{ session('error') }}</div>@endif

    <div class="ir-kpis">
        <a class="ir-kpi {{ $motivoActual === '' ? 'on' : '' }}" style="--c:#2563eb;--bg:#eff6ff;" href="{{ route('insumos.reporte', $qs()) }}">
            <small>Todos</small><strong>{{ $resumen['total'] }}</strong>
        </a>
        <a class="ir-kpi {{ $motivoActual === 'por_comprar' ? 'on' : '' }}" style="--c:#d97706;--bg:#fffbeb;" href="{{ route('insumos.reporte', $qs(['motivo' => 'por_comprar'])) }}">
            <small>Por comprar</small><strong>{{ $resumen['por_comprar'] }}</strong>
        </a>
        <a class="ir-kpi {{ $motivoActual === 'no_aplica' ? 'on' : '' }}" style="--c:#64748b;--bg:#f1f5f9;" href="{{ route('insumos.reporte', $qs(['motivo' => 'no_aplica'])) }}">
            <small>No aplica</small><strong>{{ $resumen['no_aplica'] }}</strong>
        </a>
    </div>

    <form method="GET" class="ir-filtros">
        <div>
            <label>Motivo</label>
            <select name="motivo">
                <option value="">Todos</option>
                @foreach(\App\Models\InsumoPedidoItem::MOTIVOS_NO_ENVIADO as $k => $lab)
                    <option value="{{ $k }}" @selected($motivoActual === $k)>{{ $lab }}</option>
                @endforeach
            </select>
        </div>
        <div style="flex:1 1 200px;">
            <label>Producto</label>
            <input type="search" name="q" value="{{ $filtros['q'] ?? '' }}" placeholder="Buscar por nombre…" style="width:100%;box-sizing:border-box;">
        </div>
        <div>
            <label>Sede</label>
            <select name="sede">
                <option value="">Todas</option>
                @foreach($sedes as $s)
                    <option value="{{ $s }}" @selected(mb_strtoupper($filtros['sede'] ?? '') === mb_strtoupper($s))>{{ config('inventario.display.'.mb_strtoupper($s), $s) }}</option>
                @endforeach
            </select>
        </div>
        <div><label>Desde</label><input type="date" name="desde" value="{{ $filtros['desde'] ?? '' }}"></div>
        <div><label>Hasta</label><input type="date" name="hasta" value="{{ $filtros['hasta'] ?? '' }}"></div>
        <label style="display:inline-flex;align-items:center;gap:6px;text-transform:none;letter-spacing:0;font-size:.84rem;color:#475569;margin-bottom:8px;">
            <input type="checkbox" name="agrupar" value="1" @checked($agrupar)> Agrupar por producto
        </label>
        <button class="btn primary" type="submit">Filtrar</button>
        <a class="btn" href="{{ route('insumos.reporte') }}">Limpiar</a>
    </form>

    <div class="ir-wrap">
        @if($agrupar)
            <table class="ir-table">
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th class="num">Cantidad total</th>
                        <th class="num">Veces</th>
                        <th>Sedes</th>
                        <th>Última vez</th>
                        <th>Motivo</th>
                        <th>Cambiar todo a</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($agrupados as $g)
                    <tr>
                        <td><strong>{{ $g->nombre }}</strong></td>
                        <td class="num">{{ rtrim(rtrim(number_format($g->cantidad, 2, ',', '.'), '0'), ',') }} {{ $g->unidad }}</td>
                        <td class="num">{{ $g->veces }}</td>
                        <td>{{ implode(', ', $g->sedes) ?: '—' }}</td>
                        <td>{{ $g->ultima?->format('d/m/Y') }}</td>
                        <td><span class="ir-pill {{ $g->nota }}">{{ \App\Models\InsumoPedidoItem::etiquetaMotivoNo($g->nota) }}</span></td>
                        <td>
                            <form method="POST" action="{{ route('insumos.reporte.motivo_lote') }}" class="ir-cambiar"
                                  onsubmit="return confirm('¿Cambiar {{ $g->veces }} línea(s) de «{{ addslashes($g->nombre) }}»?')">
                                @csrf
                                @foreach($g->ids as $id)<input type="hidden" name="ids[]" value="{{ $id }}">@endforeach
                                <input type="hidden" name="motivo" value="{{ $g->nota === 'por_comprar' ? 'no_aplica' : 'por_comprar' }}">
                                <button class="btn" type="submit">→ {{ $g->nota === 'por_comprar' ? 'No aplica' : 'Por comprar' }}</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" style="padding:28px;text-align:center;color:#94a3b8;">No hay productos con ese filtro.</td></tr>
                @endforelse
                </tbody>
            </table>
        @else
            <table class="ir-table">
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th class="num">Cantidad</th>
                        <th>Pedido</th>
                        <th>Sede</th>
                        <th>Solicitante</th>
                        <th>Fecha</th>
                        <th>Motivo</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($items as $i)
                    <tr>
                        <td><strong>{{ $i->nombre }}</strong></td>
                        <td class="num">{{ rtrim(rtrim(number_format((float) $i->cantidad, 2, ',', '.'), '0'), ',') }} {{ $i->unidad }}</td>
                        <td><a href="{{ route('insumos.show', $i->pedido_id) }}">#{{ $i->pedido_id }}</a></td>
                        <td>{{ $i->pedido?->sede ?: '—' }}</td>
                        <td>{{ $i->pedido?->user?->name ?: '—' }}</td>
                        <td>
                            {{ $i->marcado_at?->format('d/m/Y') }}
                            @if($i->marcadoPor)<span class="ir-sub">{{ $i->marcadoPor->name }}</span>@endif
                        </td>
                        <td>
                            <form method="POST" action="{{ route('insumos.reporte.motivo', $i) }}" class="ir-cambiar">
                                @csrf
                                <select name="motivo" onchange="this.form.submit()" title="Cambiar motivo">
                                    @foreach(\App\Models\InsumoPedidoItem::MOTIVOS_NO_ENVIADO as $k => $lab)
                                        <option value="{{ $k }}" @selected($i->nota === $k)>{{ $lab }}</option>
                                    @endforeach
                                </select>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" style="padding:28px;text-align:center;color:#94a3b8;">No hay productos con ese filtro.</td></tr>
                @endforelse
                </tbody>
            </table>
        @endif
    </div>
</div>
@endsection
