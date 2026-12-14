@extends('layouts.app')
@section('title', 'Garantías de la empresa')
@section('content')
<div style="padding: 20px; max-width: 1200px; margin: 0 auto;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
        <div>
            <a href="{{ route('contratos.lista') }}" style="color: #64748b; text-decoration: none; font-size: 0.85rem;">← Contratos</a>
            <h2 style="color: var(--blue); font-weight: 700; margin: 6px 0 0;">Garantías de la empresa</h2>
            <p style="color: #64748b; margin: 4px 0 0; font-size: 0.9rem;">Vehículos, inmuebles y otras garantías que pueden generar gastos y usarse en préstamos.</p>
        </div>
        <a href="{{ route('contratos.garantias.create') }}" style="padding: 8px 16px; background: #059669; color: white; border-radius: 6px; text-decoration: none; font-weight: 600;">+ Registrar garantía</a>
    </div>

    @if(session('success'))
        <div style="background: #d1e7dd; color: #0f5132; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px;">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div style="background: #fef2f2; color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px;">{{ session('error') }}</div>
    @endif

    <form method="GET" class="panel" style="padding: 14px; margin-bottom: 16px; display: flex; gap: 10px; flex-wrap: wrap; align-items: end;">
        <div style="flex: 1; min-width: 180px;">
            <label style="font-size: 0.8rem; color: #64748b;">Buscar</label>
            <input type="text" name="q" value="{{ $filtros['q'] ?? '' }}" placeholder="Nombre, placa, marca, contrato..." style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
        </div>
        <div style="min-width: 150px;">
            <label style="font-size: 0.8rem; color: #64748b;">Tipo</label>
            <select name="tipo" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; background: white;">
                <option value="">Todos</option>
                @foreach($tipos as $k => $label)
                    <option value="{{ $k }}" @selected(($filtros['tipo'] ?? '') === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div style="min-width: 150px;">
            <label style="font-size: 0.8rem; color: #64748b;">Estado</label>
            <select name="estado" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; background: white;">
                <option value="">Todos</option>
                @foreach($estados as $k => $label)
                    <option value="{{ $k }}" @selected(($filtros['estado'] ?? '') === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" style="padding: 8px 14px; background: #1e3a8a; color: white; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Filtrar</button>
    </form>

    @if(($pendientes ?? collect())->isNotEmpty())
        <div style="margin-bottom: 8px; display: flex; justify-content: space-between; align-items: baseline; gap: 10px; flex-wrap: wrap;">
            <h3 style="margin: 0; color: #b45309;">Pendientes de clasificar ({{ $pendientes->count() }})</h3>
            <span style="font-size: 0.85rem; color: #64748b;">Garantías que ya tienen los contratos — indica si es vehículo o inmueble</span>
        </div>
        <div class="panel" style="padding: 0; overflow: auto; margin-bottom: 24px; border: 1px solid #fde68a;">
            <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">
                <thead>
                    <tr style="background: #fffbeb; text-align: left;">
                        <th style="padding: 10px 12px;">Contrato</th>
                        <th style="padding: 10px 12px;">Cliente</th>
                        <th style="padding: 10px 12px;">Garantía en contrato</th>
                        <th style="padding: 10px 12px;">Sugerido</th>
                        <th style="padding: 10px 12px;"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($pendientes as $c)
                        <tr style="border-top: 1px solid #fef3c7;">
                            <td style="padding: 10px 12px;">
                                <a href="{{ route('contratos.show', $c->id) }}" style="color: var(--blue); font-weight: 600;">{{ $c->numero_contrato }}</a>
                            </td>
                            <td style="padding: 10px 12px;">{{ $c->cliente }}</td>
                            <td style="padding: 10px 12px;">
                                <div style="font-weight: 600;">{{ $c->garantia ?: '—' }}</div>
                                @if($c->garantia_aumento)
                                    <div style="font-size: 0.8rem; color: #854d0e;">+ {{ $c->garantia_aumento }}</div>
                                @endif
                            </td>
                            <td style="padding: 10px 12px;">
                                @php $sug = $c->_tipo_sugerido ?? 'otro'; @endphp
                                <span style="font-weight: 600; color: {{ $sug === 'vehiculo' ? '#2563eb' : ($sug === 'inmueble' ? '#059669' : '#64748b') }};">
                                    {{ $tipos[$sug] ?? $sug }}
                                </span>
                            </td>
                            <td style="padding: 10px 12px; text-align: right;">
                                <a href="{{ route('contratos.garantias.clasificar', $c->id) }}"
                                   style="padding: 6px 12px; background: #f59e0b; color: white; border-radius: 6px; text-decoration: none; font-weight: 600; font-size: 0.85rem;">
                                    Clasificar
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <h3 style="margin: 0 0 8px; color: var(--blue);">Catálogo clasificado</h3>
    <div class="panel" style="padding: 0; overflow: auto;">
        <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">
            <thead>
                <tr style="background: #f8fafc; text-align: left;">
                    <th style="padding: 10px 12px;">Garantía</th>
                    <th style="padding: 10px 12px;">Tipo</th>
                    <th style="padding: 10px 12px;">Estado</th>
                    <th style="padding: 10px 12px;">Gastos</th>
                    <th style="padding: 10px 12px;">Préstamo actual</th>
                    <th style="padding: 10px 12px;"></th>
                </tr>
            </thead>
            <tbody>
                @forelse($garantias as $g)
                    <tr style="border-top: 1px solid #e2e8f0;">
                        <td style="padding: 10px 12px;">
                            <div style="font-weight: 600;">{{ $g->nombre }}</div>
                            <div style="color: #64748b; font-size: 0.85rem;">{{ $g->resumen() }}</div>
                        </td>
                        <td style="padding: 10px 12px;">{{ $g->tipoLabel() }}</td>
                        <td style="padding: 10px 12px;">
                            @php
                                $color = match($g->estado) {
                                    'disponible' => '#059669',
                                    'en_uso' => '#2563eb',
                                    'entregada' => '#7c3aed',
                                    default => '#64748b',
                                };
                            @endphp
                            <span style="color: {{ $color }}; font-weight: 600;">{{ $g->estadoLabel() }}</span>
                        </td>
                        <td style="padding: 10px 12px;">{{ $g->genera_gastos ? 'Sí' : 'No' }}</td>
                        <td style="padding: 10px 12px;">
                            @if($g->contrato)
                                <a href="{{ route('contratos.show', $g->contrato_id) }}" style="color: var(--blue);">{{ $g->contrato->numero_contrato }}</a>
                            @else
                                —
                            @endif
                        </td>
                        <td style="padding: 10px 12px; text-align: right;">
                            <a href="{{ route('contratos.garantias.edit', $g->id) }}" style="color: #b45309; text-decoration: none; font-weight: 600;">Editar</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" style="padding: 40px; text-align: center; color: #94a3b8;">
                            Aún no hay garantías clasificadas. Usa la lista de pendientes arriba o
                            <a href="{{ route('contratos.garantias.create') }}">registra una nueva</a>.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div style="margin-top: 12px;">{{ $garantias->links() }}</div>
</div>
@endsection
