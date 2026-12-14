@extends('layouts.app')
@section('title', 'Conclusión del préstamo')
@section('content')
<div style="padding: 20px; max-width: 820px; margin: 0 auto;">
    <a href="{{ route('contratos.show', $contrato->id) }}" style="color: #64748b; text-decoration: none; font-size: 0.85rem;">← Volver al contrato</a>
    <h2 style="color: var(--blue); font-weight: 700; margin: 10px 0 8px;">Conclusión del préstamo</h2>
    <p style="color: #64748b; margin-bottom: 20px;">El préstamo está pagado. Confirma la entrega de la garantía y genera el reporte con logo Grupo Jenu.</p>

    @if($errors->any())
        <div style="background: #fef2f2; border: 1px solid #fecaca; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; color: #dc2626;">
            <ul style="margin: 0; padding-left: 16px;">
                @foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach
            </ul>
        </div>
    @endif

    <div class="panel" style="padding: 20px; margin-bottom: 16px;">
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px 20px;">
            <div><div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 600;">Contrato</div><div style="font-weight: 700;">{{ $contrato->numero_contrato }}</div></div>
            <div><div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 600;">Cliente</div><div style="font-weight: 700;">{{ $contrato->cliente }}</div></div>
            <div><div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 600;">Capital</div><div>${{ number_format($resumen['capital_inicial'], 2) }}</div></div>
            <div><div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 600;">Total pagado</div><div style="font-weight: 700; color: #059669;">${{ number_format($resumen['total_pagado'], 2) }}</div></div>
            <div><div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 600;">Cuotas</div><div>{{ $resumen['cuotas_pagadas'] }} / {{ $resumen['total_cuotas'] }}</div></div>
            <div><div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 600;">Inicio</div><div>{{ optional($resumen['fecha_inicio'])->format('d/m/Y') ?? '—' }}</div></div>
            <div style="grid-column: 1 / -1;">
                <div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 600;">Garantía</div>
                <div style="font-weight: 600;">
                    @if($contrato->garantiaRegistro)
                        {{ $contrato->garantiaRegistro->resumen() }}
                        <span style="color: #64748b; font-weight: 500;">· {{ $contrato->garantiaRegistro->tipoLabel() }}</span>
                    @else
                        {{ $contrato->garantia ?: 'Sin garantía registrada' }}
                    @endif
                </div>
            </div>
        </div>
    </div>

    <form method="POST" action="{{ route('contratos.conclusion.store', $contrato->id) }}" class="panel" style="padding: 20px;">
        @csrf
        <h3 style="margin: 0 0 14px; color: var(--blue);">¿Se entrega la garantía al cliente?</h3>
        <div style="display: grid; gap: 10px; margin-bottom: 16px;">
            <label style="display: flex; gap: 10px; align-items: flex-start; padding: 12px; border: 1px solid #bbf7d0; border-radius: 8px; background: #f0fdf4; cursor: pointer;">
                <input type="radio" name="garantia_entregada" value="1" {{ old('garantia_entregada', '1') === '1' ? 'checked' : '' }} style="margin-top: 3px;">
                <span>
                    <strong>Sí, se entrega</strong>
                    <div style="font-size: 0.85rem; color: #166534;">La garantía se marca como entregada y no queda disponible para otro préstamo.</div>
                </span>
            </label>
            <label style="display: flex; gap: 10px; align-items: flex-start; padding: 12px; border: 1px solid #fde68a; border-radius: 8px; background: #fffbeb; cursor: pointer;">
                <input type="radio" name="garantia_entregada" value="0" {{ old('garantia_entregada') === '0' ? 'checked' : '' }} style="margin-top: 3px;">
                <span>
                    <strong>No, se retiene</strong>
                    <div style="font-size: 0.85rem; color: #92400e;">La garantía queda disponible para usarla en otro préstamo.</div>
                </span>
            </label>
        </div>

        <label style="display: block; font-weight: 500; margin-bottom: 4px; font-size: 0.9rem;">Notas de conclusión</label>
        <textarea name="conclusion_notas" rows="3" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; margin-bottom: 16px;">{{ old('conclusion_notas') }}</textarea>

        <div style="display: flex; gap: 10px; justify-content: flex-end;">
            <a href="{{ route('contratos.show', $contrato->id) }}" style="padding: 10px 16px; border-radius: 6px; text-decoration: none; color: #475569; border: 1px solid #cbd5e1;">Cancelar</a>
            <button type="submit" style="padding: 10px 18px; background: #059669; color: white; border: none; border-radius: 6px; font-weight: 700; cursor: pointer;">Concluir y generar reporte</button>
        </div>
    </form>
</div>
@endsection
