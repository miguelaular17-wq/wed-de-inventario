@extends('layouts.app')

@section('title', 'Vencimientos por lotes')

@section('content')
@php
    $nombreSede = config('inventario.display.'.$sede, $sede);
@endphp
<div class="panel nomina-page">
    <div class="panel-header-flex" style="flex-wrap:wrap;gap:12px;align-items:flex-start;">
        <div>
            <h1 style="margin:0;">Vencimientos por lotes</h1>
            <p class="muted" style="margin:6px 0 0;">
                Sede: <strong>{{ $nombreSede }}</strong>.
                Indica cuántas unidades maneja un lote y ponle fecha de vencimiento a cada uno.
            </p>
        </div>
    </div>

    @if(session('success'))
        <div style="margin-top:12px;padding:10px 14px;border-radius:8px;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div style="margin-top:12px;padding:10px 14px;border-radius:8px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;">{{ session('error') }}</div>
    @endif

    @unless($tablasListas)
        <div style="margin-top:16px;padding:14px;border-radius:8px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;">
            Falta migrar las tablas. Un administrador debe ejecutar <code>php artisan migrate</code>.
        </div>
    @endunless

    <div class="nomina-card" style="margin-top:16px;padding:14px;">
        <form method="GET" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
            <div style="flex:1;min-width:220px;">
                <label style="display:block;font-size:.8rem;font-weight:600;margin-bottom:4px;">Buscar producto</label>
                <input type="search" name="q" value="{{ $q }}" placeholder="Código o nombre…"
                       style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;">
            </div>
            <div>
                <label style="display:block;font-size:.8rem;font-weight:600;margin-bottom:4px;">Categoría</label>
                <select name="categoria" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;min-width:220px;max-width:280px;">
                    <option value="">Todas</option>
                    @foreach($categorias as $cat)
                        <option value="{{ $cat }}" @selected($categoria === $cat)>{{ $cat }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label style="display:block;font-size:.8rem;font-weight:600;margin-bottom:4px;">Estado</label>
                <select name="filtro" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;min-width:180px;">
                    <option value="todos" @selected($filtro === 'todos')>Todos con stock</option>
                    <option value="sin_config" @selected($filtro === 'sin_config')>Sin tamaño de lote</option>
                    <option value="con_lotes" @selected($filtro === 'con_lotes')>Con lotes definidos</option>
                    <option value="sin_fecha" @selected($filtro === 'sin_fecha')>Lotes sin vencimiento</option>
                </select>
            </div>
            <button class="btn primary" type="submit">Buscar</button>
            @if($q !== '' || $filtro !== 'todos' || ($categoria ?? '') !== '')
                <a class="btn secondary" href="{{ route('vencimientos.index') }}">Limpiar</a>
            @endif
        </form>
        <p class="muted" style="margin:10px 0 0;font-size:.85rem;">
            Ejemplo: si el lote es de 5 y hay 14 unidades → 2 lotes de 5 + 1 parcial de 4 (lo que “falta” se entiende vendido).
        </p>
    </div>

    <div class="nomina-card" style="margin-top:16px;padding:0;overflow:hidden;">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th>Código</th>
                        <th style="text-align:right;">Existencia</th>
                        <th>Lote</th>
                        <th>Vencimientos</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($productos as $p)
                        @php
                            $res = $resumenLotes->get($p->id);
                            $tam = (int) ($p->cantidad_por_lote ?? 0);
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $p->nombre }}</strong>
                                @if($p->categoria)
                                    <div class="muted" style="font-size:.75rem;">{{ $p->categoria }}</div>
                                @endif
                            </td>
                            <td style="font-family:ui-monospace,monospace;font-size:.85rem;">{{ \App\Support\Sku::principal($p->codigo) }}</td>
                            <td style="text-align:right;font-weight:700;">{{ number_format((float) $p->existencia, 0) }}</td>
                            <td>
                                @if($tam > 0)
                                    {{ $tam }} und. / lote
                                @else
                                    <span class="muted">Sin definir</span>
                                @endif
                            </td>
                            <td>
                                @if($res)
                                    {{ $res['con_fecha'] }}/{{ $res['total'] }} con fecha
                                    @if($res['proxima'])
                                        <div class="muted" style="font-size:.75rem;">Próx. {{ $res['proxima']->format('d/m/Y') }}</div>
                                    @endif
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                            <td style="white-space:nowrap;">
                                <a class="btn primary" style="padding:6px 12px;font-size:.85rem;" href="{{ route('vencimientos.show', $p->id) }}">
                                    {{ $tam > 0 ? 'Editar lotes' : 'Definir lotes' }}
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="muted" style="text-align:center;padding:28px;">
                                No hay productos con stock en {{ $nombreSede }}{{ $q !== '' ? ' que coincidan con la búsqueda' : '' }}.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div style="margin-top:16px;">{{ $productos->links() }}</div>
</div>
@endsection
