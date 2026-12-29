@php
    $filas = old('items');
    if (! is_array($filas) || $filas === []) {
        $filas = isset($pedido)
            ? $pedido->items->map(fn ($i) => [
                'producto_id' => $i->producto_id,
                'nombre' => $i->nombre,
                'cantidad' => (float) $i->cantidad,
                'unidad' => $i->unidad,
            ])->all()
            : [['producto_id' => '', 'nombre' => '', 'cantidad' => 1, 'unidad' => '']];
    }
    $catalogoJs = $productos->map(fn ($p) => [
        'id' => $p->id,
        'nombre' => $p->nombre,
        'unidad' => $p->unidad,
    ])->values();
@endphp
<style>
    .ins-table { width:100%; border-collapse:collapse; font-size:.88rem; }
    .ins-table th { text-align:left; font-size:.72rem; text-transform:uppercase; color:#64748b; padding:6px 8px; border-bottom:1px solid #e2e8f0; }
    .ins-table td { padding:6px 8px; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
    .ins-table input, .ins-table select { width:100%; padding:7px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:.85rem; background:#fff; }
    .ins-btn { padding:6px 10px; border-radius:6px; border:1px solid #cbd5e1; background:#f8fafc; cursor:pointer; font-weight:700; font-size:.8rem; }
    .ins-btn.peligro { color:#b91c1c; border-color:#fecaca; background:#fef2f2; }
    .ins-table input.ins-bloq { border-color:#dc2626; background:#fef2f2; }
    .ins-error { color:#b91c1c; font-size:.78rem; font-weight:600; margin-top:4px; white-space:normal; }
    .ins-hint { font-size:.72rem; color:#94a3b8; margin-top:6px; }
</style>

<datalist id="insumoCatalogo">
    @foreach($productos as $prod)
        <option value="{{ $prod->nombre }}" data-id="{{ $prod->id }}" data-unidad="{{ $prod->unidad }}"></option>
    @endforeach
</datalist>

<table class="ins-table" id="insItems">
    <thead>
        <tr>
            <th style="width:48%;">Producto</th>
            <th style="width:16%;">Cantidad</th>
            <th style="width:16%;">Unidad</th>
            <th></th>
        </tr>
    </thead>
    <tbody>
    @foreach($filas as $i => $fila)
        <tr>
            <td>
                <input type="hidden" name="items[{{ $i }}][producto_id]" value="{{ $fila['producto_id'] ?? '' }}" data-ins-pid>
                <input type="text" name="items[{{ $i }}][nombre]" list="insumoCatalogo" value="{{ $fila['nombre'] ?? '' }}"
                       required maxlength="200" placeholder="Elige de la lista o escribe…"
                       autocomplete="off" data-ins-nombre oninput="insNombreInput(this)" onchange="insNombreInput(this)">
            </td>
            <td><input type="number" name="items[{{ $i }}][cantidad]" value="{{ $fila['cantidad'] ?? 1 }}" min="0.01" step="0.01" required></td>
            <td><input type="text" name="items[{{ $i }}][unidad]" value="{{ $fila['unidad'] ?? '' }}" maxlength="40" placeholder="und / caja" data-ins-unidad></td>
            <td><button type="button" class="ins-btn peligro" onclick="this.closest('tr').remove()">Quitar</button></td>
        </tr>
    @endforeach
    </tbody>
</table>
<p class="ins-hint">Puedes elegir un producto del desplegable o escribir otro nombre que no esté en la lista.</p>
<button type="button" class="ins-btn" style="margin-top:10px;" onclick="insAgregarFila()">+ Agregar producto</button>

<script>
window.insumoCatalogoData = @json($catalogoJs);

window.insumoBloqueados = new Set(@json($bloqueados ?? []));

function insClave(s) {
    return (s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ').trim();
}

function insRevisarBloqueo(input) {
    const malo = window.insumoBloqueados.has(insClave(input.value));
    const msg = malo ? '«' + input.value.trim() + '» está marcado como «No aplica» y no se puede pedir.' : '';
    input.setCustomValidity(msg);
    input.classList.toggle('ins-bloq', malo);
    let aviso = input.parentNode.querySelector('.ins-error');
    if (malo && !aviso) {
        aviso = document.createElement('div');
        aviso.className = 'ins-error';
        aviso.setAttribute('role', 'alert');
        input.after(aviso);
    }
    if (aviso) { if (malo) aviso.textContent = msg; else aviso.remove(); }
}

document.querySelectorAll('[data-ins-nombre]').forEach(insRevisarBloqueo);

function insNombreInput(input) {
    insRevisarBloqueo(input);
    const tr = input.closest('tr');
    const nombre = (input.value || '').trim().toLowerCase();
    const hit = (window.insumoCatalogoData || []).find(p => (p.nombre || '').toLowerCase() === nombre);
    const pid = tr.querySelector('[data-ins-pid]');
    const unidad = tr.querySelector('[data-ins-unidad]');
    if (hit) {
        if (pid) pid.value = hit.id;
        if (unidad && !unidad.value) unidad.value = hit.unidad || '';
        if (unidad && hit.unidad) unidad.value = hit.unidad;
    } else if (pid) {
        pid.value = '';
    }
}

function insAgregarFila() {
    const tbody = document.querySelector('#insItems tbody');
    // Índice único aunque se hayan quitado filas.
    const i = window.insSiguiente = Math.max(window.insSiguiente || 0, {{ max(array_map('intval', array_keys($filas))) }}) + 1;
    const tr = document.createElement('tr');
    tr.innerHTML = `
        <td>
            <input type="hidden" name="items[${i}][producto_id]" value="" data-ins-pid>
            <input type="text" name="items[${i}][nombre]" list="insumoCatalogo" required maxlength="200"
                   placeholder="Elige de la lista o escribe…" autocomplete="off"
                   data-ins-nombre oninput="insNombreInput(this)" onchange="insNombreInput(this)">
        </td>
        <td><input type="number" name="items[${i}][cantidad]" value="1" min="0.01" step="0.01" required></td>
        <td><input type="text" name="items[${i}][unidad]" maxlength="40" placeholder="und / caja" data-ins-unidad></td>
        <td><button type="button" class="ins-btn peligro" onclick="this.closest('tr').remove()">Quitar</button></td>`;
    tbody.appendChild(tr);
}
</script>
