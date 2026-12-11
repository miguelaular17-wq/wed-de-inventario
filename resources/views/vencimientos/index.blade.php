@extends('layouts.app')

@section('title', 'Vencimientos por lotes')

@section('content')
@php
    $nombreSede = config('inventario.display.'.$sede, $sede);
    $alerta = $alerta ?? ['vencidos' => 0, 'por_vencer' => 0, 'sin_estado' => 0];
    $diasPorVencer = $diasPorVencer ?? 30;
@endphp
<div class="panel nomina-page">
    <div class="panel-header-flex" style="flex-wrap:wrap;gap:12px;align-items:flex-start;justify-content:space-between;">
        <div>
            <h1 style="margin:0;">Vencimientos por lotes</h1>
            <p class="muted" style="margin:6px 0 0;">
                Sede: <strong>{{ $nombreSede }}</strong>.
                Define lotes, cantidad y fecha de vencimiento. Si está vencido, indica el estado del producto.
            </p>
        </div>
        @if($tablasListas)
            <a class="btn primary" href="{{ route('vencimientos.reporte.pdf') }}">PDF vencidos / por vencer</a>
        @endif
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

    @if($tablasListas && (($alerta['vencidos'] ?? 0) > 0 || ($alerta['por_vencer'] ?? 0) > 0))
        <div style="margin-top:16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;">
            <a href="{{ route('vencimientos.index', ['filtro' => 'vencidos']) }}" style="text-decoration:none;padding:12px 14px;border-radius:10px;border:1px solid #fecaca;background:#fef2f2;color:#991b1b;">
                <div style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;">⚠ Lotes vencidos</div>
                <div style="font-size:1.5rem;font-weight:800;margin-top:2px;">{{ number_format($alerta['vencidos'], 0) }}</div>
                @if(($alerta['sin_estado'] ?? 0) > 0)
                    <div style="font-size:.78rem;margin-top:4px;">{{ $alerta['sin_estado'] }} sin estado del producto</div>
                @endif
            </a>
            <a href="{{ route('vencimientos.index', ['filtro' => 'por_vencer']) }}" style="text-decoration:none;padding:12px 14px;border-radius:10px;border:1px solid #fde68a;background:#fffbeb;color:#92400e;">
                <div style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;">⏰ Por vencer ({{ $diasPorVencer }} días)</div>
                <div style="font-size:1.5rem;font-weight:800;margin-top:2px;">{{ number_format($alerta['por_vencer'], 0) }}</div>
                <div style="font-size:.78rem;margin-top:4px;">Revisar y sacar del stock a tiempo</div>
            </a>
        </div>
    @endif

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
                <select name="filtro" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;min-width:200px;">
                    <option value="todos" @selected($filtro === 'todos')>Todos con stock</option>
                    <option value="vencidos" @selected($filtro === 'vencidos')>Con lotes vencidos</option>
                    <option value="por_vencer" @selected($filtro === 'por_vencer')>Por vencer ({{ $diasPorVencer }} días)</option>
                    <option value="sin_config" @selected($filtro === 'sin_config')>Sin lotes</option>
                    <option value="con_lotes" @selected($filtro === 'con_lotes')>Con lotes definidos</option>
                    <option value="sin_fecha" @selected($filtro === 'sin_fecha')>Lotes sin vencimiento</option>
                </select>
            </div>
            <button class="btn primary" type="submit">Buscar</button>
            @if($q !== '' || $filtro !== 'todos' || ($categoria ?? '') !== '')
                <a class="btn secondary" href="{{ route('vencimientos.index') }}">Limpiar</a>
            @endif
        </form>
    </div>

    <div class="nomina-card" style="margin-top:16px;padding:0;overflow:hidden;">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th>Código</th>
                        <th style="text-align:right;">Existencia</th>
                        <th>Lotes</th>
                        <th>Vencimientos</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($productos as $p)
                        @php
                            $res = $resumenLotes->get($p->id);
                            $tieneLotes = $res && ($res['total'] ?? 0) > 0;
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
                                @if($tieneLotes)
                                    {{ $res['total'] }} lote(s)
                                @else
                                    <span class="muted">Sin definir</span>
                                @endif
                            </td>
                            <td>
                                @if($res)
                                    @if(($res['vencidos'] ?? 0) > 0)
                                        <div style="font-weight:700;color:#b91c1c;">⚠ {{ $res['vencidos'] }} vencido(s)</div>
                                    @endif
                                    @if(($res['por_vencer'] ?? 0) > 0)
                                        <div style="font-weight:700;color:#b45309;">⏰ {{ $res['por_vencer'] }} por vencer</div>
                                    @endif
                                    @if(($res['vencidos'] ?? 0) === 0 && ($res['por_vencer'] ?? 0) === 0)
                                        {{ $res['con_fecha'] }}/{{ $res['total'] }} con fecha
                                    @endif
                                    @if($res['proxima'])
                                        <div class="muted" style="font-size:.75rem;">Próx. {{ $res['proxima']->format('d/m/Y') }}</div>
                                    @endif
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                            <td style="white-space:nowrap;">
                                <a class="btn primary" style="padding:6px 12px;font-size:.85rem;" href="{{ route('vencimientos.show', $p->id) }}">
                                    {{ $tieneLotes ? 'Ver lotes' : 'Definir lotes' }}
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
