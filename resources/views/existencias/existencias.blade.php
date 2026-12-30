@extends('layouts.app')

@section('title', 'Existencias - Inventario Global')

@push('head')
<style>
/* ===== EDURAR EXISTENCIAS ===== */
.edurar-wrap {
    max-width: 100%;
    margin: 0 auto;
    padding: 0;
    font-family: 'Outfit', sans-serif;
}

/* Filters bar */
.edurar-filters {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 16px 20px;
    margin-bottom: 20px;
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: flex-end;
    box-shadow: 0 1px 6px rgba(0,0,0,.06);
}

.edurar-filter-group {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 160px;
    flex: 1;
}

.edurar-filter-group label {
    font-size: 0.75rem;
    font-weight: 600;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: .04em;
}

.edurar-filter-group input,
.edurar-filter-group select {
    padding: 8px 12px;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    font-size: 0.875rem;
    color: #1e293b;
    background: #f8fafc;
    transition: border .2s, box-shadow .2s;
    outline: none;
}

.edurar-filter-group input:focus,
.edurar-filter-group select:focus {
    border-color: #3b82f6;
    box-shadow: 0 0 0 3px rgba(59,130,246,.15);
    background: #fff;
}

.edurar-filter-group.search-group { flex: 2; min-width: 220px; }

.filter-btn {
    padding: 9px 20px;
    background: #3b82f6;
    color: #fff;
    border: none;
    border-radius: 8px;
    font-weight: 600;
    font-size: 0.875rem;
    cursor: pointer;
    align-self: flex-end;
    transition: background .2s;
}
.filter-btn:hover { background: #2563eb; }
.filter-btn.clear {
    background: #f1f5f9;
    color: #475569;
}
.filter-btn.clear:hover { background: #e2e8f0; }

/* Stats bar */
.edurar-stats {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 16px;
}
.edurar-stat-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 10px 18px;
    font-size: 0.85rem;
    color: #475569;
    font-weight: 500;
    box-shadow: 0 1px 4px rgba(0,0,0,.05);
}
.edurar-stat-card strong { color: #1e293b; font-size: 1.05rem; }

/* Table */
.edurar-table-wrap {
    overflow-x: auto;
    border-radius: 12px;
    box-shadow: 0 1px 8px rgba(0,0,0,.08);
    border: 1px solid #e2e8f0;
}

.edurar-table {
    width: 100%;
    min-width: 1040px;
    border-collapse: separate;
    border-spacing: 0;
    table-layout: fixed;
    font-size: 0.74rem;
    background: #fff;
}

.edurar-table thead th {
    background: #1e293b;
    color: #94a3b8;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: .04em;
    font-size: 0.72rem;
    padding: 8px 5px;
    text-align: center;
    border-bottom: 2px solid #334155;
    white-space: nowrap;
    position: sticky;
    top: 0;
    z-index: 5;
}

.edurar-table thead th:first-child,
.edurar-table thead th:nth-child(2) {
    text-align: left;
}
.edurar-table .col-code { width: 108px; }
.edurar-table .col-name { width: 20%; }
.edurar-table .col-cat { width: 12%; }
.edurar-table .col-global { width: 52px; }
.edurar-table .col-sede { width: 42px; }
.edurar-table .col-price { width: 58px; }
.edurar-table .col-sales { width: 52px; }

.edurar-table tbody tr {
    border-bottom: 1px solid #f1f5f9;
    transition: background .15s;
}

.edurar-table tbody tr:hover > td {
    background: #f8fafc;
}

.edurar-table tbody td {
    padding: 7px 5px;
    color: #334155;
    text-align: center;
    vertical-align: middle;
}

.edurar-table tbody td:first-child { text-align: left; }
.edurar-table tbody td:nth-child(2) { text-align: left; }

.td-code {
    font-family: monospace;
    font-size: 0.7rem;
    color: #64748b;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.td-name {
    font-weight: 600;
    color: #1e293b;
    max-width: none;
    line-height: 1.25;
    white-space: normal;
}

.edurar-table th.th-sede {
    white-space: normal;
    line-height: 1.15;
    font-size: 0.62rem;
    letter-spacing: 0;
    padding-left: 2px;
    padding-right: 2px;
}
.edurar-table td.td-sede { padding-left: 2px; padding-right: 2px; }

.stock-num {
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    font-size: 0.78rem;
}
.stock-num.high { color: #166534; }
.stock-num.mid { color: #a16207; }
.stock-num.low { color: #b91c1c; }
.stock-num.zero { color: #94a3b8; font-weight: 500; }

.td-cat {
    overflow-wrap: anywhere;
    line-height: 1.2;
}

.filtro-stock {
    display: flex;
    align-items: center;
    gap: 8px;
    align-self: flex-end;
    padding: 8px 12px;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    background: #f8fafc;
    color: #1e293b;
    font-size: 0.875rem;
    font-weight: 600;
    white-space: nowrap;
    cursor: pointer;
    min-height: 38px;
}
.filtro-stock input { width: 16px; height: 16px; accent-color: #3b82f6; }

.td-cat {
    font-size: 0.75rem;
    color: #64748b;
}

.badge-stock {
    display: inline-block;
    padding: 2px 6px;
    border-radius: 20px;
    font-weight: 700;
    font-size: 0.78rem;
}

.badge-stock.high  { background: #dcfce7; color: #166534; }
.badge-stock.mid   { background: #fef9c3; color: #713f12; }
.badge-stock.low   { background: #fee2e2; color: #991b1b; }
.badge-stock.zero  { background: #f1f5f9; color: #94a3b8; }

.td-price {
    font-weight: 600;
    color: #0f766e;
    white-space: nowrap;
}
.td-price-mayor { color: #2563eb; }

/* Toggle ventas button */
.btn-ventas-toggle {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border-radius: 6px;
    border: 1px solid #cbd5e1;
    background: #f8fafc;
    color: #475569;
    font-size: 0.75rem;
    font-weight: 600;
    cursor: pointer;
    transition: all .2s;
    white-space: nowrap;
}
.btn-ventas-toggle:hover {
    background: #e0f2fe;
    color: #0284c7;
    border-color: #7dd3fc;
}
.btn-ventas-toggle.active {
    background: #dbeafe;
    color: #1d4ed8;
    border-color: #93c5fd;
}
.btn-ventas-toggle svg { width: 13px; height: 13px; }

/* Ventas expansion row */
.ventas-expansion {
    display: none;
    background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 100%);
    border-top: 2px solid #bae6fd;
}
.ventas-expansion.open { display: table-row; }

.ventas-expansion td {
    padding: 14px 20px !important;
}

.ventas-grid {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    align-items: stretch;
}

.venta-sede-card {
    background: #fff;
    border: 1px solid #e0f2fe;
    border-radius: 10px;
    padding: 10px 16px;
    min-width: 110px;
    text-align: center;
    box-shadow: 0 1px 4px rgba(0,0,0,.05);
}

.venta-sede-card .sede-name {
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    color: #64748b;
    letter-spacing: .05em;
    margin-bottom: 4px;
}

.venta-sede-card .venta-15d-val {
    font-size: 1.25rem;
    font-weight: 800;
    color: #0284c7;
    line-height: 1;
}

.venta-sede-card .venta-label {
    font-size: 0.68rem;
    color: #94a3b8;
    margin-top: 2px;
}

.venta-sede-card.zero .venta-15d-val { color: #cbd5e1; }

/* No data row */
.no-data-row td {
    text-align: center;
    padding: 48px !important;
    color: #94a3b8;
    font-size: 0.9rem;
}

/* Pagination fix */
.pagination { margin-top: 24px; }
</style>
@endpush

@section('content')
<div class="edurar-wrap">

    {{-- Page header --}}
    <div style="margin-bottom: 20px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
        <div>
            <h1 style="font-size:1.5rem; font-weight:800; color:#1e293b; margin:0;">Existencias de Inventario</h1>
            <p style="font-size:0.85rem; color:#64748b; margin:4px 0 0;">Vista global de stock por sede</p>
        </div>
        <div>
            <a href="{{ route('comprador.dashboard') }}" style="display: inline-flex; align-items: center; justify-content: center; padding: 8px 16px; background: #f1f5f9; color: #475569; font-weight: 600; text-decoration: none; border-radius: 8px; border: 1px solid #e2e8f0; font-size: 0.9rem;">
                &larr; Volver a Compras
            </a>
        </div>
    </div>

    {{-- Filters --}}
    <form method="GET" action="{{ route('comprador.existencias') }}" id="edurar-form">
        <div class="edurar-filters">
            {{-- Search --}}
            <div class="edurar-filter-group search-group">
                <label>🔍 Buscar</label>
                <input type="text" name="q" value="{{ $filters['q'] }}" placeholder="Nombre o código del producto...">
            </div>

            {{-- Category --}}
            <div class="edurar-filter-group">
                <label>Categoría</label>
                <select name="categoria" id="sel-categoria">
                    <option value="Ninguno">— Todas —</option>
                    @foreach($categorias as $cat)
                        <option value="{{ $cat }}" {{ $filters['categoria'] === $cat ? 'selected' : '' }}>{{ $cat }}</option>
                    @endforeach
                </select>
            </div>

            {{-- Subcategory (dynamic) --}}
            <div class="edurar-filter-group" id="wrap-subcategoria" style="{{ $filters['categoria'] === 'Ninguno' ? 'display:none' : '' }}">
                <label>Subcategoría</label>
                <select name="subcategoria" id="sel-subcategoria">
                    <option value="Ninguno">— Todas —</option>
                    @foreach($subcategorias as $sub)
                        <option value="{{ $sub }}" {{ $filters['subcategoria'] === $sub ? 'selected' : '' }}>{{ $sub }}</option>
                    @endforeach
                </select>
            </div>

            {{-- Provider --}}
            <div class="edurar-filter-group">
                <label>Proveedor</label>
                <select name="proveedor">
                    <option value="Ninguno">— Todos —</option>
                    @foreach($proveedores as $prov)
                        <option value="{{ $prov }}" {{ $filters['proveedor'] === $prov ? 'selected' : '' }}>{{ $prov }}</option>
                    @endforeach
                </select>
            </div>

            <label class="filtro-stock">
                <input type="checkbox" name="con_stock" value="1" {{ $filters['con_stock'] ? 'checked' : '' }}>
                Solo con existencia
            </label>

            <button type="submit" class="filter-btn">Filtrar</button>
            @if($filters['q'] !== '' || $filters['categoria'] !== 'Ninguno' || $filters['subcategoria'] !== 'Ninguno' || $filters['proveedor'] !== 'Ninguno' || $filters['con_stock'])
                <a href="{{ route('comprador.existencias') }}" class="filter-btn clear">Limpiar</a>
            @endif
        </div>
    </form>

    {{-- Stats --}}
    <div class="edurar-stats">
        <div class="edurar-stat-card">
            Total mostrado: <strong>{{ $rows->total() }}</strong> productos
        </div>
        <div class="edurar-stat-card">
            Página <strong>{{ $rows->currentPage() }}</strong> de <strong>{{ $rows->lastPage() }}</strong>
        </div>
        @if($filters['categoria'] !== 'Ninguno')
            <div class="edurar-stat-card">
                Categoría: <strong>{{ $filters['categoria'] }}</strong>
            </div>
        @endif
        @if($filters['con_stock'])
            <div class="edurar-stat-card">
                Solo productos con existencia
            </div>
        @endif
    </div>

    {{-- Table --}}
    <div class="edurar-table-wrap">
        <table class="edurar-table">
            <thead>
                <tr>
                    <th class="th-code col-code">Código</th>
                    <th class="th-name col-name">Producto</th>
                    <th class="col-cat">Categoría</th>
                    <th class="col-global">Global</th>
                    @php
                        $sedeCorta = ['JRZ' => 'JRZ', 'DORAL' => 'DOR', 'VIRTUDES' => 'VIR', 'ZAMORA' => 'ZAM', 'CENTRO' => 'CEN', 'SAMBIL' => 'SAM', 'NUNES' => 'NUN', 'MOVISTAR' => 'MOV', 'TECNOHOUSE' => 'TEC', 'BOLIVAR' => 'BOL'];
                    @endphp
                    @foreach($sedes as $s)
                        <th class="th-sede col-sede" title="{{ config('inventario.display.' . $s, $s) }}">{{ $sedeCorta[$s] ?? $s }}</th>
                    @endforeach
                    <th class="col-price">Unidad</th>
                    <th class="col-price">Mayor</th>
                    <th class="col-sales" title="Ventas de los últimos 15 días">Ventas</th>
                </tr>
            </thead>
            <tbody>
                @forelse($rows as $row)
                    @php
                        $g = $row['global_stock'];
                        $badgeClass = $g === 0 ? 'zero' : ($g >= 10 ? 'high' : ($g >= 4 ? 'mid' : 'low'));
                    @endphp
                    <tr class="product-row" data-id="{{ $row['id'] }}">
                        <td class="td-code">{{ \App\Support\Sku::principal($row['codigo']) }}</td>
                        <td class="td-product">
                            <div class="td-name" title="{{ $row['nombre'] }}">{{ $row['nombre'] }}</div>
                            @if($row['proveedor'])
                                <div class="td-cat">{{ $row['proveedor'] }}</div>
                            @endif
                        </td>
                        <td class="td-cat">
                            <div>{{ $row['categoria'] }}</div>
                            @if($row['subcategoria'])
                                <div style="color:#94a3b8; font-size:0.72rem;">{{ $row['subcategoria'] }}</div>
                            @endif
                        </td>
                        <td>
                            <span class="stock-num {{ $badgeClass }}">{{ $g }}</span>
                        </td>
                        @foreach($sedes as $s)
                            @php
                                $sv = $row['stocks'][$s] ?? 0;
                                $sc = $sv === 0 ? 'zero' : ($sv >= 10 ? 'high' : ($sv >= 4 ? 'mid' : 'low'));
                            @endphp
                            <td class="td-sede"><span class="stock-num {{ $sc }}">{{ $sv }}</span></td>
                        @endforeach
                        <td class="td-price">${{ number_format($row['precio_unidad'], 2) }}</td>
                        <td class="td-price td-price-mayor">${{ number_format($row['precio_mayor'], 2) }}</td>
                        <td>
                            <button class="btn-ventas-toggle" onclick="toggleVentas({{ $row['id'] }}, this)" type="button">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18 9 11.25l4.306 4.306a11.95 11.95 0 0 1 5.814-5.518l2.74-1.22m0 0-5.94-2.281m5.94 2.28-2.28 5.941"/>
                                </svg>
                                15d
                            </button>
                        </td>
                    </tr>
                    {{-- Ventas 15d expansion row --}}
                    <tr class="ventas-expansion" id="ventas-{{ $row['id'] }}">
                        <td colspan="{{ 4 + count($sedes) + 3 }}">
                            <div style="font-size:0.8rem; font-weight:700; color:#0284c7; margin-bottom:10px; text-transform:uppercase; letter-spacing:.05em;">
                                📊 Ventas de los últimos 15 días por sede — {{ $row['nombre'] }}
                            </div>
                            <div class="ventas-grid">
                                @foreach($sedes as $s)
                                    @php $v = $row['ventas_15d'][$s] ?? 0; @endphp
                                    <div class="venta-sede-card {{ $v == 0 ? 'zero' : '' }}">
                                        <div class="sede-name">{{ config('inventario.display.' . $s, $s) }}</div>
                                        <div class="venta-15d-val">{{ number_format($v, 1) }}</div>
                                        <div class="venta-label">uds. en 15d</div>
                                    </div>
                                @endforeach
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr class="no-data-row">
                        <td colspan="{{ 4 + count($sedes) + 3 }}">
                            <div style="font-size:2rem; margin-bottom:8px;">📦</div>
                            No se encontraron productos con los filtros aplicados.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- Pagination --}}
    {{ $rows->withQueryString()->links() }}

</div>

<script>
function toggleVentas(id, btn) {
    const row = document.getElementById('ventas-' + id);
    const open = row.classList.contains('open');
    row.classList.toggle('open', !open);
    btn.classList.toggle('active', !open);
    btn.innerHTML = open
        ? `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:13px;height:13px"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18 9 11.25l4.306 4.306a11.95 11.95 0 0 1 5.814-5.518l2.74-1.22m0 0-5.94-2.281m5.94 2.28-2.28 5.941"/></svg> 15d`
        : `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:13px;height:13px"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14"/></svg> Ocultar`;
}

// Dynamic subcategories
const selCat = document.getElementById('sel-categoria');
const wrapSub = document.getElementById('wrap-subcategoria');
const selSub = document.getElementById('sel-subcategoria');
const currentSubcat = "{{ $filters['subcategoria'] }}";

selCat.addEventListener('change', function () {
    const cat = this.value;
    if (cat === 'Ninguno') {
        wrapSub.style.display = 'none';
        selSub.innerHTML = '<option value="Ninguno">— Todas —</option>';
        return;
    }
    fetch('{{ route("comprador.existencias.subcategorias") }}?categoria=' + encodeURIComponent(cat))
        .then(r => r.json())
        .then(subs => {
            wrapSub.style.display = subs.length > 0 ? '' : 'none';
            selSub.innerHTML = '<option value="Ninguno">— Todas —</option>';
            subs.forEach(s => {
                const opt = document.createElement('option');
                opt.value = s;
                opt.textContent = s;
                selSub.appendChild(opt);
            });
        });
});
</script>
@endsection
