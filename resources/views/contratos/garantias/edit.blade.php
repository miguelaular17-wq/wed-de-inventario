@extends('layouts.app')
@section('title', 'Editar garantía')
@section('content')
<div style="padding: 20px; max-width: 760px; margin: 0 auto;">
    <a href="{{ route('contratos.garantias.index') }}" style="color: #64748b; text-decoration: none; font-size: 0.85rem;">← Garantías</a>
    <h2 style="color: var(--blue); font-weight: 700; margin: 10px 0 20px;">Editar garantía</h2>

    @if($errors->any())
        <div style="background: #fef2f2; border: 1px solid #fecaca; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; color: #dc2626;">
            <ul style="margin: 0; padding-left: 16px;">
                @foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('contratos.garantias.update', $garantia->id) }}" enctype="multipart/form-data" class="panel" style="padding: 22px;">
        @csrf
        @method('PUT')

        <div style="margin-bottom: 16px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Tipo de garantía *</label>
            <select name="tipo" id="tipoGarantia" required style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; background: white;">
                @foreach($tipos as $k => $label)
                    <option value="{{ $k }}" @selected(old('tipo', $garantia->tipo) === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <div style="margin-bottom: 12px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Estado</label>
            <select name="estado" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; background: white;">
                @foreach($estados as $k => $label)
                    <option value="{{ $k }}" @selected(old('estado', $garantia->estado) === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <div id="bloqueVehiculo" style="display:none;">
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Marca *</label>
                    <input type="text" name="marca" value="{{ old('marca', $garantia->marca) }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Modelo *</label>
                    <input type="text" name="modelo" value="{{ old('modelo', $garantia->modelo) }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Placa *</label>
                    <input type="text" name="placa" value="{{ old('placa', $garantia->placa) }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Año</label>
                    <input type="number" name="anio" value="{{ old('anio', $garantia->anio) }}" min="1950" max="2100" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
                <div>
                    <label style="display: block; font-weight: 500; margin-bottom: 4px;">Color</label>
                    <input type="text" name="color" value="{{ old('color', $garantia->color) }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
                </div>
            </div>
            <div style="margin-bottom: 12px;">
                <label style="display: block; font-weight: 500; margin-bottom: 4px;">Serial / VIN</label>
                <input type="text" name="serial" value="{{ old('serial', $garantia->serial) }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
            </div>
        </div>

        <div id="bloqueInmueble" style="display:none; margin-bottom: 12px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Propiedad *</label>
            <select name="propiedad_id" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; background: white;">
                <option value="">— Seleccionar propiedad —</option>
                @foreach($propiedades as $p)
                    <option value="{{ $p->id }}" @selected(old('propiedad_id', $garantia->propiedad_id) == $p->id)>
                        {{ $p->nombre }}@if($p->codigo) ({{ $p->codigo }})@endif
                    </option>
                @endforeach
            </select>
        </div>

        <div id="bloqueOtro" style="display:none; margin-bottom: 12px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Nombre</label>
            <input type="text" name="nombre" value="{{ old('nombre', $garantia->nombre) }}" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">
        </div>

        <div style="margin-bottom: 12px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Descripción</label>
            <textarea name="descripcion" rows="2" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">{{ old('descripcion', $garantia->descripcion) }}</textarea>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
            <div>
                <label style="display: block; font-weight: 500; margin-bottom: 4px;">Documento</label>
                <input type="file" name="documento" accept="image/*,.pdf" style="width: 100%; padding: 5px; border: 1px solid #ccc; border-radius: 6px; background: white;">
                @if($garantia->documento_url)
                    <a href="{{ $garantia->documento_url }}" target="_blank" style="font-size: 0.85rem; color: var(--blue);">Ver actual</a>
                @endif
            </div>
            <div style="display: flex; align-items: end; padding-bottom: 6px;">
                <label style="display: flex; gap: 8px; align-items: center; cursor: pointer;">
                    <input type="checkbox" name="genera_gastos" value="1" {{ old('genera_gastos', $garantia->genera_gastos) ? 'checked' : '' }}>
                    <span>Genera gastos para la empresa</span>
                </label>
            </div>
        </div>

        <div style="margin-bottom: 16px;">
            <label style="display: block; font-weight: 500; margin-bottom: 4px;">Notas</label>
            <textarea name="notas" rows="2" style="width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px;">{{ old('notas', $garantia->notas) }}</textarea>
        </div>

        <div style="display: flex; justify-content: flex-end; gap: 10px;">
            <a href="{{ route('contratos.garantias.index') }}" style="padding: 10px 16px; border-radius: 6px; text-decoration: none; color: #475569; border: 1px solid #cbd5e1;">Cancelar</a>
            <button type="submit" style="padding: 10px 18px; background: #f59e0b; color: white; border: none; border-radius: 6px; font-weight: 700; cursor: pointer;">Actualizar</button>
        </div>
    </form>
</div>
<script>
function syncTipoGarantia() {
    const tipo = document.getElementById('tipoGarantia').value;
    document.getElementById('bloqueVehiculo').style.display = tipo === 'vehiculo' ? 'block' : 'none';
    document.getElementById('bloqueInmueble').style.display = tipo === 'inmueble' ? 'block' : 'none';
    document.getElementById('bloqueOtro').style.display = 'block';
}
document.getElementById('tipoGarantia').addEventListener('change', syncTipoGarantia);
syncTipoGarantia();
</script>
@endsection
