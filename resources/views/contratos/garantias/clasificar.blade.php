@extends('layouts.app')
@section('title', 'Clasificar garantía')
@section('content')
<div style="padding: 20px; max-width: 760px; margin: 0 auto;">
    <a href="{{ route('contratos.garantias.index') }}" style="color: #64748b; text-decoration: none; font-size: 0.85rem;">← Garantías</a>
    <h2 style="color: var(--blue); font-weight: 700; margin: 10px 0 6px;">Clasificar garantía del contrato</h2>
    <p style="color: #64748b; margin-bottom: 16px;">
        Contrato <strong>{{ $contrato->numero_contrato }}</strong> · {{ $contrato->cliente }}
    </p>

    <div class="panel" style="padding: 14px; margin-bottom: 16px; background: #f8fafc;">
        <div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 600;">Texto actual en el contrato</div>
        <div style="font-weight: 700; margin-top: 4px;">{{ $textoGarantia }}</div>
        @if($contrato->garantia_aumento)
            <div style="margin-top: 4px; font-size: 0.9rem; color: #854d0e;">+ {{ $contrato->garantia_aumento }}</div>
        @endif
    </div>

    @if($errors->any())
        <div style="background: #fef2f2; border: 1px solid #fecaca; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; color: #dc2626;">
            <ul style="margin: 0; padding-left: 16px;">
                @foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('contratos.garantias.clasificar.store', $contrato->id) }}" enctype="multipart/form-data" class="panel" style="padding: 22px;">
        @csrf

        <div style="margin-bottom: 16px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">¿Qué tipo es? *</label>
            <select name="tipo" id="tipoGarantia" required style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; background: white;">
                @foreach($tipos as $k => $label)
                    <option value="{{ $k }}" @selected(old('tipo', $tipoSugerido) === $k)>{{ $label }}</option>
                @endforeach
            </select>
            <div style="font-size: 0.8rem; color: #64748b; margin-top: 4px;">Sugerido según el texto: <strong>{{ $tipos[$tipoSugerido] ?? $tipoSugerido }}</strong></div>
        </div>

        <div id="bloqueVehiculo" style="display:none;">
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Marca *</label>
                    <input type="text" name="marca" value="{{ old('marca') }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Modelo *</label>
                    <input type="text" name="modelo" value="{{ old('modelo') }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Placa *</label>
                    <input type="text" name="placa" value="{{ old('placa') }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Año</label>
                    <input type="number" name="anio" value="{{ old('anio') }}" min="1950" max="2100" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Color</label>
                    <input type="text" name="color" value="{{ old('color') }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
            </div>
            <div style="margin-bottom: 12px;">
                <label style="display: block; font-weight: 500; margin-bottom: 4px;">Serial / VIN</label>
                <input type="text" name="serial" value="{{ old('serial') }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
            </div>
        </div>

        <div id="bloqueInmueble" style="display:none; margin-bottom: 12px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Propiedad de la lista *</label>
            <select name="propiedad_id" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; background: white;">
                <option value="">— Seleccionar propiedad —</option>
                @foreach($propiedades as $p)
                    <option value="{{ $p->id }}" @selected(old('propiedad_id') == $p->id)>
                        {{ $p->nombre }}@if($p->codigo) ({{ $p->codigo }})@endif @if($p->direccion) — {{ $p->direccion }}@endif
                    </option>
                @endforeach
            </select>
        </div>

        <div style="margin-bottom: 12px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Nombre</label>
            <input type="text" name="nombre" value="{{ old('nombre', $textoGarantia) }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
        </div>

        <div style="margin-bottom: 12px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Descripción</label>
            <textarea name="descripcion" rows="2" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">{{ old('descripcion') }}</textarea>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
            <div>
                <label style="display: block; font-weight: 500; margin-bottom: 4px;">Documento (opcional)</label>
                <input type="file" name="documento" accept="image/*,.pdf" style="width: 100%; padding: 5px; border: 1px solid #ccc; border-radius: 6px; background: white;">
                @if($contrato->garantia_documento)
                    <div style="font-size: 0.8rem; margin-top: 4px;">Ya hay documento en el contrato; se reutilizará si no subes otro.</div>
                @endif
            </div>
            <div style="display: flex; align-items: end; padding-bottom: 6px;">
                <label style="display: flex; gap: 8px; align-items: center; cursor: pointer;">
                    <input type="checkbox" name="genera_gastos" value="1" {{ old('genera_gastos') ? 'checked' : '' }}>
                    <span>Genera gastos para la empresa</span>
                </label>
            </div>
        </div>

        <div style="margin-bottom: 16px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Notas</label>
            <textarea name="notas" rows="2" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">{{ old('notas') }}</textarea>
        </div>

        <div style="display: flex; justify-content: flex-end; gap: 10px;">
            <a href="{{ route('contratos.garantias.index') }}" style="padding: 10px 16px; border-radius: 6px; text-decoration: none; color: #475569; border: 1px solid #cbd5e1;">Cancelar</a>
            <button type="submit" style="padding: 10px 18px; background: #059669; color: white; border: none; border-radius: 6px; font-weight: 700; cursor: pointer;">Guardar clasificación</button>
        </div>
    </form>
</div>
<script>
function syncTipoGarantia() {
    const tipo = document.getElementById('tipoGarantia').value;
    document.getElementById('bloqueVehiculo').style.display = tipo === 'vehiculo' ? 'block' : 'none';
    document.getElementById('bloqueInmueble').style.display = tipo === 'inmueble' ? 'block' : 'none';
}
document.getElementById('tipoGarantia').addEventListener('change', syncTipoGarantia);
syncTipoGarantia();
</script>
@endsection
