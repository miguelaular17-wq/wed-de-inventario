@extends('layouts.app')

@section('title', 'Catálogo de insumos')

@section('content')
<div class="panel" style="max-width:800px;margin:0 auto;">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div>
            <h1 style="margin:0;">Catálogo de productos de insumo</h1>
            <p class="muted" style="margin:4px 0 0;">Lista maestra para armar los pedidos. Lo desactivado deja de salir al crear listas.</p>
        </div>
        <a class="btn" href="{{ route('insumos.despacho') }}">← Despacho</a>
    </div>

    @if(session('success'))<div class="alert success" style="margin-top:12px;">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert error" style="margin-top:12px;">{{ $errors->first() }}</div>@endif

    <form method="POST" action="{{ route('insumos.catalogo.store') }}" style="margin-top:16px;display:grid;grid-template-columns:2fr 1fr auto;gap:8px;align-items:end;">
        @csrf
        <div>
            <label style="font-size:.75rem;font-weight:700;color:#475569;">Nombre</label>
            <input name="nombre" required maxlength="200" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:7px;" placeholder="Cinta de embalaje">
        </div>
        <div>
            <label style="font-size:.75rem;font-weight:700;color:#475569;">Unidad</label>
            <input name="unidad" maxlength="40" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:7px;" placeholder="rollo / caja">
        </div>
        <button class="btn primary" type="submit">Agregar</button>
    </form>

    <table style="width:100%;border-collapse:collapse;margin-top:18px;font-size:.9rem;">
        <thead>
            <tr style="text-align:left;border-bottom:1px solid #e2e8f0;color:#64748b;font-size:.72rem;text-transform:uppercase;">
                <th style="padding:8px;">Producto</th>
                <th style="padding:8px;">Unidad</th>
                <th style="padding:8px;">Estado</th>
                <th style="padding:8px;"></th>
            </tr>
        </thead>
        <tbody>
        @forelse($productos as $p)
            <tr style="border-bottom:1px solid #f1f5f9;{{ $p->activo ? '' : 'opacity:.55;' }}">
                <td style="padding:10px 8px;"><strong>{{ $p->nombre }}</strong></td>
                <td style="padding:10px 8px;">{{ $p->unidad ?: '—' }}</td>
                <td style="padding:10px 8px;">{{ $p->activo ? 'Activo' : 'Desactivado' }}@if(\App\Models\InsumoPedidoItem::estaBloqueado($bloqueados, $p->nombre, $p->id)) <span style="color:#b91c1c;font-weight:600;">· Bloqueado (No aplica)</span>@endif</td>
                <td style="padding:10px 8px;text-align:right;">
                    <form method="POST" action="{{ route('insumos.catalogo.toggle', $p) }}">@csrf
                        <button class="btn" type="submit">{{ $p->activo ? 'Desactivar' : 'Activar' }}</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="4" style="padding:20px;text-align:center;color:#94a3b8;">Catálogo vacío. Agrega el primer producto.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
