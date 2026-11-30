@extends('layouts.app')

@section('title', 'Insumos')

@section('content')
<div class="panel" style="max-width:1100px;margin:0 auto;">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
        <div>
            <h1 style="margin:0;">Productos de insumo</h1>
            <p class="muted" style="margin:4px 0 0;">Arma la lista de lo que necesitas; Ventas JRZ la valida y despacha.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            @if($despacha)
                <a class="btn" href="{{ route('insumos.despacho') }}">Despachar pedidos</a>
                <a class="btn" href="{{ route('insumos.catalogo') }}">Catálogo</a>
            @endif
            <a class="btn primary" href="{{ route('insumos.create') }}">+ Nueva lista</a>
        </div>
    </div>

    @if(session('success'))<div class="alert success" style="margin-top:12px;">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert error" style="margin-top:12px;">{{ session('error') }}</div>@endif

    <form method="GET" style="margin-top:16px;display:flex;gap:8px;flex-wrap:wrap;align-items:end;">
        <div>
            <label class="muted" style="font-size:.75rem;display:block;">Estado</label>
            <select name="estado" class="cb-in" style="padding:7px 10px;border:1px solid #cbd5e1;border-radius:7px;">
                <option value="">Todos</option>
                @foreach(['borrador','enviado','en_proceso','completado','anulado'] as $e)
                    <option value="{{ $e }}" @selected($filtroEstado === $e)>{{ \App\Models\InsumoPedido::etiquetaEstado($e) }}</option>
                @endforeach
            </select>
        </div>
        @if($despacha)
            <label class="muted" style="font-size:.85rem;"><input type="checkbox" name="mios" value="1" @checked(request('mios'))> Solo mis pedidos</label>
        @endif
        <button class="btn" type="submit">Filtrar</button>
    </form>

    <div style="margin-top:16px;overflow:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:.9rem;">
            <thead>
                <tr style="text-align:left;border-bottom:1px solid #e2e8f0;color:#64748b;font-size:.75rem;text-transform:uppercase;">
                    <th style="padding:8px;">#</th>
                    @if($despacha)<th style="padding:8px;">Solicitante</th>@endif
                    <th style="padding:8px;">Sede</th>
                    <th style="padding:8px;">Productos</th>
                    <th style="padding:8px;">Estado</th>
                    <th style="padding:8px;">Fecha</th>
                    <th style="padding:8px;"></th>
                </tr>
            </thead>
            <tbody>
            @forelse($pedidos as $p)
                <tr style="border-bottom:1px solid #f1f5f9;">
                    <td style="padding:10px 8px;"><strong>#{{ $p->id }}</strong></td>
                    @if($despacha)<td style="padding:10px 8px;">{{ $p->user?->name }}</td>@endif
                    <td style="padding:10px 8px;">{{ $p->sede ?: '—' }}</td>
                    <td style="padding:10px 8px;">{{ $p->items->count() }}</td>
                    <td style="padding:10px 8px;">
                        <span style="display:inline-block;padding:3px 8px;border-radius:999px;font-size:.75rem;font-weight:700;color:#fff;background:{{ \App\Models\InsumoPedido::colorEstado($p->estado) }};">
                            {{ \App\Models\InsumoPedido::etiquetaEstado($p->estado) }}
                        </span>
                    </td>
                    <td style="padding:10px 8px;white-space:nowrap;">{{ $p->created_at?->format('d/m/Y H:i') }}</td>
                    <td style="padding:10px 8px;text-align:right;white-space:nowrap;">
                        <a class="btn" href="{{ route('insumos.show', $p) }}">Ver</a>
                        @if($p->puedeImprimirNota())
                            <a class="btn primary" href="{{ route('insumos.nota', $p) }}" target="_blank">Nota</a>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" style="padding:24px;text-align:center;color:#94a3b8;">Aún no hay pedidos. Crea tu primera lista.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div style="margin-top:12px;">{{ $pedidos->links() }}</div>
</div>
@endsection
