@extends('layouts.app')

@section('title', 'Catálogo de Productos')

@section('content')
<div class="page-header">
    <style>
        .pagination {
            display: flex !important;
            flex-direction: row !important;
            flex-wrap: wrap;
            justify-content: center;
            list-style: none !important;
            padding-left: 0;
            gap: 8px;
            margin-top: 20px;
        }
        .pagination .page-item {
            display: block !important;
            list-style: none !important;
            margin: 0 !important;
        }
        .pagination .page-link, .pagination span.page-link {
            display: block;
            padding: 8px 14px;
            color: var(--blue, #2563eb);
            background-color: #fff;
            border: 1px solid var(--border, #e2e8f0);
            border-radius: 6px;
            text-decoration: none;
            font-weight: 500;
            transition: all 0.2s;
            line-height: 1;
        }
        .pagination .page-item.active .page-link, .pagination .page-item.active span.page-link {
            z-index: 3;
            color: #fff;
            background-color: var(--blue, #2563eb);
            border-color: var(--blue, #2563eb);
        }
        .pagination .page-item.disabled .page-link, .pagination .page-item.disabled span.page-link {
            color: var(--muted, #64748b);
            pointer-events: none;
            background-color: #f8fafc;
            border-color: var(--border, #e2e8f0);
        }
        .pagination .page-item:not(.active):not(.disabled) .page-link:hover {
            background-color: #f1f5f9;
        }

        /* Export JSON button */
        .btn-export-json {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 20px;
            background: linear-gradient(135deg, #0f766e, #0d9488);
            color: #fff;
            font-weight: 700;
            font-size: 0.92rem;
            border: none;
            border-radius: 8px;
            text-decoration: none;
            cursor: pointer;
            transition: all 0.2s;
            box-shadow: 0 2px 8px rgba(13,148,136,0.3);
            letter-spacing: 0.2px;
        }
        .btn-export-json:hover {
            background: linear-gradient(135deg, #0d9488, #14b8a6);
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(13,148,136,0.4);
            color: #fff;
            text-decoration: none;
        }
        .btn-export-json:active { transform: translateY(0); }
        .btn-export-json svg { flex-shrink: 0; }
        .btn-export-json.loading { opacity: 0.7; pointer-events: none; }

        /* Toast */
        #export-toast {
            position: fixed;
            bottom: 28px;
            right: 28px;
            background: #0f172a;
            color: #fff;
            padding: 14px 22px;
            border-radius: 10px;
            font-size: 0.92rem;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 10px;
            z-index: 9999;
            box-shadow: 0 8px 24px rgba(0,0,0,0.25);
            opacity: 0;
            transform: translateY(10px);
            transition: opacity 0.3s, transform 0.3s;
            pointer-events: none;
        }
        #export-toast.show { opacity: 1; transform: translateY(0); }
    </style>

    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
        <div>
            <h1>Catálogo de Productos</h1>
            <p class="lead">Ficha y edición manual (no la pisa el sincronizador). Ocultar lo quita de todos los catálogos. La sede solo consulta stock e histórico.</p>
        </div>
        <a href="{{ route('admin.productos.export_json') }}"
           id="btn-export-json"
           class="btn-export-json"
           onclick="onExportClick(event)">
            <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/>
                <polyline points="7 10 12 15 17 10"/>
                <line x1="12" y1="15" x2="12" y2="3"/>
            </svg>
            Descargar JSON de Productos
        </a>
    </div>
</div>

<div id="export-modal" class="modal-backdrop" style="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.6); z-index: 9999; align-items: center; justify-content: center; backdrop-filter: blur(4px);">
    <div class="modal-content" style="background: #ffffff; padding: 24px; border-radius: 16px; border: 1px solid #e2e8f0; width: 100%; max-width: 500px; box-shadow: 0 20px 40px rgba(0,0,0,0.4);">
        <h3 style="margin-top: 0; margin-bottom: 16px; font-size: 1.2rem; color: #1e293b;">Opciones de Exportación JSON</h3>
        <p style="color: #64748b; font-size: 0.9rem; margin-bottom: 20px;">Selecciona las categorías y subcategorías que deseas incluir. Si no seleccionas ninguna, se exportarán todos los productos activos.</p>
        
        <form id="export-form" method="POST" action="{{ route('admin.productos.export_json') }}" onsubmit="onExportSubmit(event)">
            @csrf
            <div style="margin-bottom: 20px;">
                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; background: rgba(74, 222, 128, 0.1); border: 1px solid rgba(74, 222, 128, 0.2); padding: 12px; border-radius: 8px; font-weight: 500; font-size: 0.95rem; color: #4ade80;">
                    <input type="checkbox" name="con_existencia" value="1" style="accent-color: #4ade80; transform: scale(1.1);"> 
                    Exportar SÓLO productos con existencia (Stock > 0)
                </label>
            </div>

            <div style="margin-bottom: 16px;">
                <label style="display: block; margin-bottom: 8px; font-weight: 500; font-size: 0.9rem; color: #334155;">Categorías y Subcategorías</label>
                <div style="max-height: 250px; overflow-y: auto; padding-right: 8px;" class="custom-scroll">
                    @foreach($categoriasTree ?? [] as $cat => $subs)
                        <div style="margin-bottom: 8px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden;">
                            <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; cursor: pointer; border-bottom: {{ count($subs) > 0 ? '1px solid #e2e8f0' : 'none' }}; font-weight: 500; color: #334155;">
                                <input type="checkbox" name="categorias[]" value="{{ $cat }}" class="cat-checkbox" style="accent-color: var(--primary-color);" onchange="toggleSubs(this)"> 
                                {{ $cat }}
                            </label>
                            
                            @if(count($subs) > 0)
                            <div style="padding: 8px 12px 8px 32px; display: flex; flex-wrap: wrap; gap: 6px; background: #f1f5f9; color: #475569;">
                                @foreach($subs as $sub)
                                    <label style="display: inline-flex; align-items: center; gap: 4px; font-size: 0.8rem; cursor: pointer;">
                                        <input type="checkbox" name="subcategorias[]" value="{{ $sub }}" class="sub-checkbox" style="accent-color: var(--primary-color);"> 
                                        <span>{{ $sub }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 12px; margin-top: 24px;">
                <button type="button" class="btn secondary" onclick="closeExportModal()" style="padding: 8px 16px;">Cancelar</button>
                <button type="submit" id="btn-export-submit" class="btn primary" style="padding: 8px 16px; display: inline-flex; align-items: center; gap: 8px;">
                    <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/>
                        <polyline points="7 10 12 15 17 10"/>
                        <line x1="12" y1="15" x2="12" y2="3"/>
                    </svg>
                    Descargar
                </button>
            </div>
        </form>
    </div>
</div>

<div id="export-toast">
    <svg width="18" height="18" fill="none" stroke="#4ade80" stroke-width="2.5" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>
    Descargando productos...
</div>

<script>
function onExportClick(e) {
    e.preventDefault();
    document.getElementById('export-modal').style.display = 'flex';
}

function closeExportModal() {
    document.getElementById('export-modal').style.display = 'none';
}

function toggleSubs(checkbox) {
    // Encuentra todos los sub-checkboxes dentro del mismo contenedor principal
    const container = checkbox.closest('div');
    const subCheckboxes = container.querySelectorAll('.sub-checkbox');
    subCheckboxes.forEach(sub => {
        sub.checked = checkbox.checked;
    });
}

// Opcional: si desmarcas un sub, y todos los subs se desmarcan, desmarca el padre
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.sub-checkbox').forEach(sub => {
        sub.addEventListener('change', function() {
            const container = this.closest('div').parentElement;
            const parentCat = container.querySelector('.cat-checkbox');
            if (parentCat) {
                // Si se marca un sub, marcamos el padre automáticamente
                if (this.checked) {
                    parentCat.checked = true;
                }
            }
        });
    });
});

function onExportSubmit(e) {
    const btn = document.getElementById('btn-export-submit');
    const toast = document.getElementById('export-toast');
    
    // Cambiar estado del botón del modal
    const originalHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = `<svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="animation:spin 1s linear infinite"><path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/></svg> Generando...`;
    
    // Ocultar modal y mostrar toast
    setTimeout(() => {
        closeExportModal();
        toast.classList.add('show');
        
        // Restaurar estado después de un tiempo
        setTimeout(() => {
            toast.classList.remove('show');
            btn.disabled = false;
            btn.innerHTML = originalHtml;
        }, 2500);
    }, 100);
    
    // Dejar que el form se envíe de forma nativa para descargar el archivo
}

// Cerrar modal al hacer clic afuera
document.getElementById('export-modal').addEventListener('click', function(e) {
    if (e.target === this) closeExportModal();
});
</script>
<style>
@keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
.custom-scroll::-webkit-scrollbar { width: 6px; }
.custom-scroll::-webkit-scrollbar-track { background: rgba(255,255,255,0.02); border-radius: 4px; }
.custom-scroll::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 4px; }
.custom-scroll::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,0.2); }
</style>

<form method="GET" action="{{ route('admin.productos.index') }}" class="filter-bar">
    <input type="hidden" name="page" value="1">
    <div class="field field-wide">
        <label for="buscar">Buscar producto</label>
        <input type="search" id="buscar" name="buscar" value="{{ $buscar ?? '' }}" placeholder="Código o nombre..." autocomplete="off">
    </div>
    <div class="field">
        <label for="sede">Sede a consultar</label>
        <select id="sede" name="sede">
            <option value="TODAS" @selected($sedeSeleccionada === 'TODAS')>Todas las sedes (stock total)</option>
            @foreach($sedes as $s)
                <option value="{{ $s }}" @selected($sedeSeleccionada === $s)>{{ config('inventario.display.'.$s, $s) }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="oculto">Estado</label>
        <select id="oculto" name="oculto">
            <option value="" @selected(empty($filtroOculto))>Visibles</option>
            <option value="1" @selected($filtroOculto === '1')>Ocultos</option>
            <option value="todos" @selected($filtroOculto === 'todos')>Todos (visibles y ocultos)</option>
        </select>
    </div>
    <div class="field" style="display: flex; align-items: flex-end; gap: 8px;">
        <button type="submit" class="btn primary">Consultar</button>
        @if($buscar)
            <a href="{{ route('admin.productos.index', ['sede' => $sedeSeleccionada]) }}" class="btn secondary">Limpiar</a>
        @endif
    </div>
</form>

<section class="table-section-full">
    <div class="table-wrap table-wrap-full">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Código</th>
                    <th>Producto</th>
                    <th>Categoría</th>
                    <th>Proveedor</th>
                    <th style="text-align: center;">
                        @if($sedeSeleccionada === 'TODAS')
                            Stock total
                        @else
                            Stock en {{ config('inventario.display.'.$sedeSeleccionada, $sedeSeleccionada) }}
                        @endif
                    </th>
                    <th style="text-align: center; width: 160px;">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @php
                    // La ficha trabaja lotes por sede: con «Todas» se abre en la primera sede.
                    $sedeFicha = $sedeSeleccionada === 'TODAS' ? ($sedes[0] ?? '') : $sedeSeleccionada;
                @endphp
                @forelse($rows as $row)
                    <tr style="{{ !empty($row['oculto']) ? 'opacity: 0.6; background: #f8fafc;' : '' }}">
                        <td style="font-family: ui-monospace, monospace; font-size: .85rem;">
                            {{ \App\Support\Sku::principal($row['codigo'] ?? '') ?: '—' }}
                            @if(!empty($row['oculto']))
                                <span style="display:inline-block; margin-left:4px; padding:2px 4px; background:#64748b; color:white; font-size:0.65rem; border-radius:4px; font-weight:bold;">OCULTO</span>
                            @endif
                        </td>
                        <td style="font-weight: 500;">
                            <a href="{{ route('admin.productos.show', ['id' => $row['id'], 'sede' => $sedeFicha]) }}" style="color:inherit;text-decoration:none;">
                                {{ $row['producto'] ?? '—' }}
                            </a>
                            @if(!empty($row['editado']))
                                <span style="display:inline-block; margin-left:4px; padding:2px 4px; background:#0f766e; color:white; font-size:0.65rem; border-radius:4px; font-weight:bold;">EDITADO</span>
                            @endif
                        </td>
                        <td style="color: var(--muted); font-size: .9rem;">{{ $row['categoria'] ?? '—' }}</td>
                        <td style="color: var(--muted); font-size: .9rem;">{{ $row['proveedor'] ?? '—' }}</td>
                        <td style="text-align: center;">
                            @if(($row['stock'] ?? 0) > 0)
                                <button type="button" class="btn stock-btn" style="background: var(--blue); color: white; padding: 4px 12px; font-weight: bold; font-size: 1rem; border-radius: 6px;"
                                    data-sedes="{{ json_encode($row['stock_sedes'] ?? []) }}"
                                    onclick="openHistoryModal('{{ addslashes($row['producto']) }}', '{{ $sedeSeleccionada === 'TODAS' ? 'Todas las sedes' : $sedeSeleccionada }}', '{{ (int) $row['stock'] }}', '{{ !empty($row['ultima_compra']) ? \Carbon\Carbon::parse($row['ultima_compra'])->format('d/m/Y') : 'Sin registro' }}', '{{ !empty($row['ultima_venta']) ? \Carbon\Carbon::parse($row['ultima_venta'])->format('d/m/Y') : 'Sin registro' }}', this.dataset.sedes)">
                                    {{ $row['stock'] }}
                                </button>
                            @else
                                <span style="color: var(--muted); font-weight: bold;">0</span>
                            @endif
                        </td>
                        <td style="text-align: center; vertical-align: middle;">
                            <div style="display:inline-flex;gap:6px;flex-wrap:wrap;justify-content:center;">
                                <a class="btn secondary" href="{{ route('admin.productos.show', ['id' => $row['id'], 'sede' => $sedeFicha]) }}" style="padding:4px 10px; font-size:0.8rem; border-radius:6px;">Ficha</a>
                                <form method="POST" action="{{ route('admin.productos.toggle_oculto', $row['id']) }}" style="display:inline; margin:0;">
                                    @csrf
                                    @if(!empty($row['oculto']))
                                        <button type="submit" class="btn" style="padding:4px 10px; font-size:0.8rem; border-radius:6px; background-color: #10b981; color: white; border: 0; cursor: pointer;" title="Restaurar Producto">
                                            Restaurar
                                        </button>
                                    @else
                                        <button type="submit" class="btn" style="padding:4px 10px; font-size:0.8rem; border-radius:6px; background-color: #64748b; color: white; border: 0; cursor: pointer;" title="Ocultar Producto" onclick="return confirm('¿Ocultar este producto de todos los catálogos?')">
                                            Ocultar
                                        </button>
                                    @endif
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" style="text-align: center; padding: 32px; color: var(--muted);">No se encontraron productos.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    
    <div style="margin-top: 20px; display: flex; justify-content: center;">
        {{ $rows->links('pagination::bootstrap-4') }}
    </div>
</section>

<!-- Vanilla JS Modal Overlay -->
<div id="historyModalOverlay" style="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 9999; align-items: center; justify-content: center; backdrop-filter: blur(2px);">
    <div style="background: white; border-radius: 12px; width: 90%; max-width: 500px; box-shadow: 0 10px 25px rgba(0,0,0,0.2); overflow: hidden; font-family: 'Outfit', sans-serif;">
        <div style="display: flex; justify-content: space-between; align-items: center; padding: 16px 20px; border-bottom: 1px solid var(--border);">
            <h3 style="margin: 0; font-size: 1.2rem; font-weight: 600;">Histórico del Producto</h3>
            <button type="button" onclick="closeHistoryModal()" style="background: transparent; border: none; font-size: 1.5rem; line-height: 1; cursor: pointer; color: var(--muted);">&times;</button>
        </div>
        <div style="padding: 20px;">
            <h4 id="modalProductName" style="color: var(--blue); margin-top: 0; margin-bottom: 20px; font-size: 1.1rem; line-height: 1.4;"></h4>
            
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div style="background: #f8fafc; border: 1px solid var(--border); border-radius: 8px; padding: 16px; text-align: center;">
                    <span style="display: block; font-size: 0.85rem; color: var(--muted); margin-bottom: 4px; text-transform: uppercase; letter-spacing: 0.5px;">Sede</span>
                    <strong id="modalSedeName" style="font-size: 1.2rem; color: var(--text);"></strong>
                </div>
                <div style="background: #f8fafc; border: 1px solid var(--border); border-radius: 8px; padding: 16px; text-align: center;">
                    <span style="display: block; font-size: 0.85rem; color: var(--muted); margin-bottom: 4px; text-transform: uppercase; letter-spacing: 0.5px;">Stock Actual</span>
                    <strong id="modalStock" style="font-size: 1.3rem; color: var(--blue);"></strong>
                </div>
                <div style="border: 1px solid var(--border); border-radius: 8px; padding: 16px; text-align: center;">
                    <span style="display: block; font-size: 0.85rem; color: var(--muted); margin-bottom: 4px; text-transform: uppercase; letter-spacing: 0.5px;">Última Compra</span>
                    <strong id="modalUltimaCompra" style="font-size: 1rem; color: var(--text);"></strong>
                </div>
                <div style="border: 1px solid var(--border); border-radius: 8px; padding: 16px; text-align: center;">
                    <span style="display: block; font-size: 0.85rem; color: var(--muted); margin-bottom: 4px; text-transform: uppercase; letter-spacing: 0.5px;">Última Venta</span>
                    <strong id="modalUltimaVenta" style="font-size: 1rem; color: var(--text);"></strong>
                </div>
            </div>
            <div id="modalSedesWrap" style="display:none; margin-top:16px;">
                <span style="display: block; font-size: 0.85rem; color: var(--muted); margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.5px;">Stock por sede</span>
                <div id="modalSedesList" style="border:1px solid var(--border); border-radius:8px; overflow:hidden; max-height:220px; overflow-y:auto;"></div>
            </div>
        </div>
        <div style="padding: 16px 20px; border-top: 1px solid var(--border); text-align: right; background: #f8fafc;">
            <button type="button" class="btn primary" onclick="closeHistoryModal()" style="padding: 8px 24px;">Cerrar</button>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    const modal = document.getElementById('historyModalOverlay');

    function openHistoryModal(producto, sede, stock, compra, venta, sedesJson) {
        document.getElementById('modalProductName').textContent = producto;
        document.getElementById('modalSedeName').textContent = sede;
        document.getElementById('modalStock').textContent = stock;
        document.getElementById('modalUltimaCompra').textContent = compra;
        document.getElementById('modalUltimaVenta').textContent = venta;

        const wrap = document.getElementById('modalSedesWrap');
        const lista = document.getElementById('modalSedesList');
        let sedes = [];
        try { sedes = JSON.parse(sedesJson || '[]'); } catch (e) { sedes = []; }
        lista.innerHTML = '';
        sedes.forEach(function (s) {
            const fila = document.createElement('div');
            fila.style.cssText = 'display:flex;justify-content:space-between;padding:8px 12px;border-bottom:1px solid #eef2f7;font-size:.92rem;';
            const a = document.createElement('span'); a.textContent = s.sede;
            const b = document.createElement('strong'); b.textContent = s.stock;
            fila.append(a, b);
            lista.appendChild(fila);
        });
        wrap.style.display = sedes.length ? 'block' : 'none';

        modal.style.display = 'flex';
        // Add subtle fade in animation
        modal.animate([
            { opacity: 0 },
            { opacity: 1 }
        ], { duration: 150, fill: 'forwards' });
    }

    function closeHistoryModal() {
        const animation = modal.animate([
            { opacity: 1 },
            { opacity: 0 }
        ], { duration: 150, fill: 'forwards' });
        
        animation.onfinish = () => {
            modal.style.display = 'none';
        };
    }

    // Close modal when clicking outside
    modal.addEventListener('click', function(e) {
        if (e.target === modal) {
            closeHistoryModal();
        }
    });
</script>
@endpush
