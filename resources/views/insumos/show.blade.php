@extends('layouts.app')

@section('title', 'Pedido insumos #'.$pedido->id)

@section('content')
@php
    $colorItem = fn ($e) => match ($e) {
        'enviado' => '#dcfce7',
        'no_enviado' => '#fee2e2',
        default => '#fff',
    };
    $bordeItem = fn ($e) => match ($e) {
        'enviado' => '#86efac',
        'no_enviado' => '#fca5a5',
        default => '#e2e8f0',
    };
@endphp
<div class="panel" style="max-width:960px;margin:0 auto;">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start;">
        <div>
            <h1 style="margin:0;">Pedido #{{ $pedido->id }}</h1>
            <p class="muted" style="margin:4px 0 0;">
                {{ $pedido->user?->name }} · {{ $pedido->sede ?: 'Sin sede' }} ·
                {{ $pedido->created_at?->format('d/m/Y H:i') }}
            </p>
            <span style="display:inline-block;margin-top:8px;padding:4px 10px;border-radius:999px;font-size:.78rem;font-weight:700;color:#fff;background:{{ \App\Models\InsumoPedido::colorEstado($pedido->estado) }};">
                {{ \App\Models\InsumoPedido::etiquetaEstado($pedido->estado) }}
            </span>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a class="btn" href="{{ route('insumos.index') }}">← Listado</a>
            @if($pedido->esEditable() && (int)$pedido->user_id === (int)auth()->id())
                <a class="btn" href="{{ route('insumos.edit', $pedido) }}">Editar</a>
                <form method="POST" action="{{ route('insumos.enviar', $pedido) }}">@csrf
                    <button class="btn primary" type="submit">Enviar a JRZ</button>
                </form>
            @endif
            @if($pedido->puedeImprimirNota())
                <a class="btn primary" href="{{ route('insumos.nota', $pedido) }}" target="_blank">Imprimir nota de traslado</a>
            @endif
        </div>
    </div>

    @if(session('success'))<div class="alert success" style="margin-top:12px;">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert error" style="margin-top:12px;">{{ session('error') }}</div>@endif

    @if($pedido->notas)
        <p style="margin-top:14px;padding:10px 12px;background:#f8fafc;border-radius:8px;border:1px solid #e2e8f0;"><strong>Notas:</strong> {{ $pedido->notas }}</p>
    @endif

    <div style="margin-top:16px;">
        @foreach($pedido->items as $item)
            <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center;padding:12px 14px;margin-bottom:8px;border-radius:10px;border:1px solid {{ $bordeItem($item->estado_envio) }};background:{{ $colorItem($item->estado_envio) }};">
                <div>
                    <strong>{{ $item->nombre }}</strong>
                    <div class="muted" style="font-size:.85rem;">
                        {{ rtrim(rtrim(number_format((float)$item->cantidad, 2, ',', '.'), '0'), ',') }}
                        {{ $item->unidad ?: 'und' }}
                        · {{ \App\Models\InsumoPedidoItem::etiquetaEstado($item->estado_envio) }}
                        @if($item->estado_envio === 'no_enviado' && $item->nota)
                            · {{ \App\Models\InsumoPedidoItem::etiquetaMotivoNo($item->nota) }}
                        @endif
                        @if($item->marcadoPor) · {{ $item->marcadoPor->name }}@endif
                    </div>
                </div>
                @if($despacha && $pedido->esDespachable())
                    <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                        <form method="POST" action="{{ route('insumos.marcar', [$pedido, $item]) }}">
                            @csrf
                            <input type="hidden" name="estado_envio" value="enviado">
                            <button type="submit" title="Enviado" style="background:#16a34a;color:#fff;border:none;border-radius:8px;padding:8px 14px;font-weight:800;cursor:pointer;">✓ Enviado</button>
                        </form>
                        <button type="button" class="insumo-btn-no" title="No enviado"
                                data-url="{{ route('insumos.marcar', [$pedido, $item]) }}"
                                data-nombre="{{ $item->nombre }}"
                                style="background:#dc2626;color:#fff;border:none;border-radius:8px;padding:8px 14px;font-weight:800;cursor:pointer;">✗ No</button>
                        @if($item->estado_envio !== 'pendiente')
                            <form method="POST" action="{{ route('insumos.marcar', [$pedido, $item]) }}">
                                @csrf
                                <input type="hidden" name="estado_envio" value="pendiente">
                                <button type="submit" class="btn" style="font-size:.75rem;">Deshacer</button>
                            </form>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>

    @if($despacha && $pedido->esDespachable())
    <div id="insumo-no-modal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:80;align-items:center;justify-content:center;padding:16px;">
        <div style="background:#fff;border-radius:14px;width:min(420px,100%);box-shadow:0 12px 40px rgba(15,23,42,.2);overflow:hidden;">
            <div style="padding:16px 18px;background:#fef2f2;border-bottom:1px solid #fecaca;">
                <h3 style="margin:0 0 4px;color:#991b1b;">¿Por qué no se envía?</h3>
                <p class="muted" id="insumo-no-nombre" style="margin:0;font-size:.85rem;"></p>
            </div>
            <form method="POST" id="insumo-no-form" style="padding:16px 18px;display:flex;flex-direction:column;gap:10px;">
                @csrf
                <input type="hidden" name="estado_envio" value="no_enviado">
                @foreach(\App\Models\InsumoPedidoItem::MOTIVOS_NO_ENVIADO as $valor => $etiqueta)
                    <label style="display:flex;align-items:center;gap:10px;padding:12px 14px;border:1px solid #e2e8f0;border-radius:10px;cursor:pointer;font-weight:700;">
                        <input type="radio" name="nota" value="{{ $valor }}" required style="width:18px;height:18px;">
                        {{ $etiqueta }}
                    </label>
                @endforeach
                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:6px;">
                    <button type="button" class="btn" id="insumo-no-cancelar">Cancelar</button>
                    <button type="submit" class="btn" style="background:#dc2626;color:#fff;border-color:#dc2626;">Confirmar No</button>
                </div>
            </form>
        </div>
    </div>
    <script>
    (function () {
        const modal = document.getElementById('insumo-no-modal');
        const form = document.getElementById('insumo-no-form');
        const nombre = document.getElementById('insumo-no-nombre');
        const cancelar = document.getElementById('insumo-no-cancelar');
        const abrir = (btn) => {
            form.action = btn.dataset.url;
            nombre.textContent = btn.dataset.nombre || '';
            form.querySelectorAll('input[name=nota]').forEach(r => { r.checked = false; });
            modal.style.display = 'flex';
        };
        const cerrar = () => { modal.style.display = 'none'; };
        document.querySelectorAll('.insumo-btn-no').forEach(btn => btn.addEventListener('click', () => abrir(btn)));
        cancelar.addEventListener('click', cerrar);
        modal.addEventListener('click', (e) => { if (e.target === modal) cerrar(); });
    })();
    </script>
    @endif

    @if($despacha && $pedido->esDespachable())
        <form method="POST" action="{{ route('insumos.completar', $pedido) }}" style="margin-top:18px;"
              onsubmit="return confirm('¿Completar el pedido e imprimir la nota de traslado?');">
            @csrf
            <button class="btn primary" type="submit">Completar pedido y generar nota de traslado</button>
            <p class="muted" style="margin:6px 0 0;font-size:.8rem;">Debes marcar todos los productos en verde o rojo.</p>
        </form>
    @endif

    @if($pedido->esEditable() && (int)$pedido->user_id === (int)auth()->id())
        <form method="POST" action="{{ route('insumos.anular', $pedido) }}" style="margin-top:20px;"
              onsubmit="return confirm('¿Anular este pedido?');">
            @csrf
            <button class="btn" type="submit" style="color:#b91c1c;">Anular pedido</button>
        </form>
    @endif

    @if($pedido->completado_at)
        <p class="muted" style="margin-top:16px;font-size:.85rem;">
            Completado {{ $pedido->completado_at->format('d/m/Y H:i') }}
            @if($pedido->completadoPor) por {{ $pedido->completadoPor->name }}@endif
        </p>
    @endif
</div>
@endsection
