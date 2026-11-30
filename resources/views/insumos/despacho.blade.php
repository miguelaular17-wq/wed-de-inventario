@extends('layouts.app')

@section('title', 'Despacho de insumos')

@section('content')
<div class="panel" style="max-width:1100px;margin:0 auto;">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div>
            <h1 style="margin:0;">Despacho · Ventas JRZ</h1>
            <p class="muted" style="margin:4px 0 0;">Valida cada pedido: verde = enviado, rojo = no enviado. Al completar, imprime la nota de traslado.</p>
        </div>
        <div style="display:flex;gap:8px;">
            <a class="btn" href="{{ route('insumos.catalogo') }}">Catálogo</a>
            <a class="btn" href="{{ route('insumos.index') }}">Todos los pedidos</a>
        </div>
    </div>

    @if(session('success'))<div class="alert success" style="margin-top:12px;">{{ session('success') }}</div>@endif

    <div style="margin-top:16px;display:grid;gap:12px;">
        @forelse($pedidos as $p)
            @php
                $pend = $p->items->where('estado_envio', 'pendiente')->count();
                $ok = $p->items->where('estado_envio', 'enviado')->count();
                $no = $p->items->where('estado_envio', 'no_enviado')->count();
            @endphp
            <a href="{{ route('insumos.show', $p) }}" style="display:block;text-decoration:none;color:inherit;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;">
                <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;">
                    <div>
                        <strong style="font-size:1.05rem;">#{{ $p->id }} · {{ $p->user?->name }}</strong>
                        <div class="muted" style="font-size:.85rem;">{{ $p->sede ?: 'Sin sede' }} · enviado {{ $p->enviado_at?->format('d/m/Y H:i') }}</div>
                    </div>
                    <div style="display:flex;gap:8px;align-items:center;font-size:.8rem;font-weight:700;">
                        <span style="background:#fef9c3;color:#854d0e;padding:3px 8px;border-radius:999px;">{{ $pend }} pend.</span>
                        <span style="background:#dcfce7;color:#166534;padding:3px 8px;border-radius:999px;">{{ $ok }} ok</span>
                        <span style="background:#fee2e2;color:#991b1b;padding:3px 8px;border-radius:999px;">{{ $no }} no</span>
                    </div>
                </div>
                <div class="muted" style="margin-top:8px;font-size:.82rem;">
                    {{ $p->items->take(6)->pluck('nombre')->join(', ') }}{{ $p->items->count() > 6 ? '…' : '' }}
                </div>
            </a>
        @empty
            <div style="padding:28px;text-align:center;color:#94a3b8;border:1px dashed #cbd5e1;border-radius:12px;">
                No hay pedidos pendientes de despacho.
            </div>
        @endforelse
    </div>

    <div style="margin-top:12px;">{{ $pedidos->links() }}</div>
</div>
@endsection
