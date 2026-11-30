@extends('layouts.app')

@section('title', 'Nueva lista de insumos')

@section('content')
<div class="panel" style="max-width:960px;margin:0 auto;">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div>
            <h1 style="margin:0;">Nueva lista de insumos</h1>
            <p class="muted" style="margin:4px 0 0;">Indica los productos que necesitas. Ventas JRZ los verá para validar y enviar.</p>
        </div>
        <a class="btn" href="{{ route('insumos.index') }}">← Volver</a>
    </div>

    @if($errors->any())<div class="alert error" style="margin-top:12px;">{{ $errors->first() }}</div>@endif

    <form method="POST" action="{{ route('insumos.store') }}" style="margin-top:16px;">
        @csrf
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px;">
            <div>
                <label style="font-size:.8rem;font-weight:700;color:#475569;">Sede / área</label>
                <input name="sede" value="{{ old('sede', $sede) }}" maxlength="80"
                       style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:7px;">
            </div>
            <div>
                <label style="font-size:.8rem;font-weight:700;color:#475569;">Notas (opcional)</label>
                <input name="notas" value="{{ old('notas') }}" maxlength="2000"
                       style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:7px;" placeholder="Urgente, para depósito…">
            </div>
        </div>

        @include('insumos.form_items')

        <div style="margin-top:18px;display:flex;gap:8px;flex-wrap:wrap;">
            <button class="btn" type="submit" name="enviar" value="0">Guardar borrador</button>
            <button class="btn primary" type="submit" name="enviar" value="1">Enviar a Ventas JRZ</button>
        </div>
    </form>
</div>
@endsection
