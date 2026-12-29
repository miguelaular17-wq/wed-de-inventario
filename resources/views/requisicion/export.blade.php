@extends('layouts.app')

@section('title', 'Exportar requisición')

@section('content')
<div class="page-header">
    <h1>Exportar reporte</h1>
    <p class="lead">Sede {{ $sede }} · Cada requisición baja en dos CSV: uno con punto y coma y otro con coma.</p>
</div>

@if(($pendientesRegistradas ?? 0) > 0 && ($tipoReporte ?? 'ventas') !== 'personalizada')
    <div class="panel" style="margin-bottom:16px;">
        <p style="margin:0;">
            Hay <strong>{{ $pendientesRegistradas }}</strong> requisiciones registradas desde la app.
            En la web solo falta descargar el CSV.
        </p>
        <p style="margin:8px 0 0;">
            <a href="{{ route('requisicion.form', ['tipo_reporte' => 'personalizada', 'sede_origen' => 'Todas']) }}">Ver las registradas</a>
        </p>
    </div>
@endif

<div class="stats-row" @if(($tipoReporte ?? '') === 'hechas') style="display:none" @endif>
    <div class="stat-chip"><strong>{{ $totalRequisicion }}</strong> en requisición</div>
    <div class="stat-chip"><strong id="filtered-count">{{ max(0, ($filteredCount ?? 0) - count(array_filter($excludeCodes ?? []))) }}</strong> incluidos</div>
    <div class="stat-chip"><strong id="excluded-count">{{ count(array_filter($excludeCodes ?? [])) }}</strong> excluidos</div>
</div>

<form id="tipo-form" method="GET" action="{{ route('requisicion.form') }}" class="filter-bar" style="margin-bottom:16px;" data-auto-filter data-auto-filter-delay="0" data-tour="export-type">
    <div class="field field-wide">
        <label for="tipo_reporte">Tipo de reporte</label>
        <select name="tipo_reporte" id="tipo_reporte">
            <option value="ventas" @selected(($tipoReporte ?? 'ventas') === 'ventas')>Requisición automática (ventas)</option>
            <option value="mayor_demanda" @selected(($tipoReporte ?? '') === 'mayor_demanda')>Requisición por mayor demanda</option>
            <option value="comparacion" @selected(($tipoReporte ?? '') === 'comparacion')>Requisición de la comparación</option>
            <option value="personalizada" @selected(($tipoReporte ?? '') === 'personalizada')>Requisición personalizada (manual)</option>
            <option value="hechas" @selected(($tipoReporte ?? '') === 'hechas')>Requisiciones ya hechas</option>
        </select>
    </div>
</form>

@if(($tipoReporte ?? 'ventas') === 'ventas')
    <p class="muted" style="margin:0 0 16px;">
        Genera dos CSV (punto y coma y coma) y <strong>aplica movimiento de stock</strong> al exportar. Clic en un producto para excluirlo del reporte.
    </p>
@elseif(($tipoReporte ?? '') === 'comparacion')
    <p class="muted" style="margin:0 0 16px;">
        Requisición completa de lo que salió al comparar con la sede origen.
        La cantidad no supera el excedente de esa sede, así que su propia venta queda cubierta.
        Al exportar se <strong>aplica el movimiento de stock</strong>. Clic en un producto para excluirlo.
    </p>
@elseif(($tipoReporte ?? 'ventas') === 'mayor_demanda')
    <p class="muted" style="margin:0 0 16px;">
        Genera CSV para los productos estrella (mayor venta local que en otras sedes) y <strong>aplica movimiento de stock</strong>. Clic en un producto para excluirlo.
    </p>
@elseif(($tipoReporte ?? '') === 'hechas')
    <p class="muted" style="margin:0 0 16px;">
        Estas requisiciones ya movieron el stock. Aquí solo se vuelven a descargar los dos CSV, sin aplicar el movimiento otra vez.
    </p>
@else
    <p class="muted" style="margin:0 0 16px;">
        Estas son las requisiciones registradas desde la app o desde Inventario.
        Al descargar se <strong>aplica el movimiento de stock</strong> (resta en origen, suma en {{ $sede }}).
        Cada sede origen baja en sus dos CSV: punto y coma y coma.
    </p>
@endif

@if(($tipoReporte ?? 'ventas') === 'hechas')
<div class="panel">
    @if(($lotesHechas ?? collect())->isEmpty())
        <p class="muted" style="margin:0;">Todavía no hay requisiciones exportadas en {{ $sede }}.</p>
    @else
        <table class="mini-table" style="width:100%; border-collapse:collapse;">
            <thead>
                <tr>
                    <th style="text-align:left; padding:8px;">Fecha</th>
                    <th style="text-align:left; padding:8px;">Desde</th>
                    <th style="text-align:left; padding:8px;">Tipo</th>
                    <th style="text-align:right; padding:8px;">Productos</th>
                    <th style="text-align:right; padding:8px;">Unidades</th>
                    <th style="padding:8px;"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lotesHechas as $lote)
                    <tr>
                        <td style="padding:8px;">{{ $lote['fecha'] }}</td>
                        <td style="padding:8px;">{{ $lote['origen_label'] }}</td>
                        <td style="padding:8px;">{{ $lote['source_label'] }}</td>
                        <td style="padding:8px; text-align:right;">{{ $lote['productos'] }}</td>
                        <td style="padding:8px; text-align:right;">{{ $lote['unidades'] }}</td>
                        <td style="padding:8px; text-align:right;">
                            <form method="POST" action="{{ route('requisicion.export_hecha') }}" class="export-hecha-form" style="margin:0;">
                                @csrf
                                <input type="hidden" name="origen" value="{{ $lote['origen'] }}">
                                <input type="hidden" name="minuto" value="{{ $lote['minuto'] }}">
                                <input type="hidden" name="source_type" value="{{ $lote['source_type'] }}">
                                <button type="submit" class="btn">Descargar 2 CSV</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
@else

<form id="filters-form" method="GET" action="{{ route('requisicion.form') }}" class="export-filters-form" data-auto-filter data-auto-filter-delay="400" data-auto-filter-preserve="exclude_codes" data-tour="export-filters">
    <input type="hidden" name="tipo_reporte" value="{{ $tipoReporte ?? 'ventas' }}">
    @if(($tipoReporte ?? '') === 'comparacion')
        <input type="hidden" name="q" value="{{ $compararQ ?? '' }}">
    @endif

    <div class="filter-bar filter-row-main @if(($tipoReporte ?? 'ventas') === 'personalizada') filter-row-standalone @endif">
        <div class="field">
            <label for="sede_origen">Sede origen</label>
            <select name="sede_origen" id="sede_origen" required>
                @if(($tipoReporte ?? '') !== 'comparacion')
                <option value="Todas" @selected($selectedSedeOrigen === 'Todas')>Todas las sedes</option>
                @endif
                @foreach ($sedesOrigen as $origen)
                    <option value="{{ config('inventario.display.'.$origen, $origen) }}" @selected($selectedSedeOrigen === config('inventario.display.'.$origen, $origen))>
                        {{ config('inventario.display.'.$origen, $origen) }}
                    </option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="categoria">Categoría</label>
            <select name="categoria" id="categoria">
                <option value="Todas" @selected($selectedCategoria === 'Todas')>Todas</option>
                @foreach ($categories as $cat)
                    <option value="{{ $cat }}" @selected($selectedCategoria === $cat)>{{ $cat }}</option>
                @endforeach
            </select>
        </div>
        <div class="field" id="subcategoria-wrap">
            <label for="subcategoria">Subcategoría</label>
            <select name="subcategoria" id="subcategoria" @if($selectedCategoria === 'Todas' && !($excluirCategorias ?? false)) disabled @endif>
                <option value="Todas" @selected($selectedSubcategoria === 'Todas')>Todas</option>
                @foreach ($subcategories as $sub)
                    <option value="{{ $sub }}" @selected($selectedSubcategoria === $sub)>{{ $sub }}</option>
                @endforeach
            </select>
        </div>
    </div>

    @if(! in_array($tipoReporte ?? 'ventas', ['personalizada', 'comparacion'], true))
    <div class="filter-options-row">
        <label class="option-toggle">
            <input type="checkbox" name="incluir_parcial" value="1" @checked(request()->boolean('incluir_parcial'))>
            <span class="option-toggle-text">
                <strong>Incluir parciales</strong>
                <span>Agrega requisiciones con stock insuficiente en origen</span>
            </span>
        </label>
    </div>

    <div id="exclude-categories-wrap" class="exclude-panel" @if($selectedCategoria !== 'Todas') style="display:none" @endif>
        <div class="exclude-panel-header {{ ($excluirCategorias ?? false) ? '' : 'is-off' }}" id="exclude-panel-header">
            <label class="toggle-switch" title="Activar exclusión por categoría">
                <input type="checkbox" id="chk_excluir_categorias" name="excluir_categorias" value="1"
                    @checked($excluirCategorias ?? false)>
                <span class="toggle-slider"></span>
            </label>
            <div class="exclude-panel-title">
                <strong>Excluir categorías</strong>
                <span>Marca las categorías que no deben salir en el reporte</span>
            </div>
            <span class="exclude-count-badge {{ count($excludeCategories) ? 'has-items' : '' }}" id="exclude-cat-count">
                @if(count($excludeCategories))
                    {{ count($excludeCategories) }} excluida{{ count($excludeCategories) > 1 ? 's' : '' }}
                @else
                    Ninguna
                @endif
            </span>
        </div>
        <div id="exclude-categories-panel" class="category-chip-grid {{ ($excluirCategorias ?? false) ? 'is-open' : '' }}">
            @foreach ($categories as $cat)
                <label class="category-chip">
                    <input type="checkbox"
                        class="exclude-cat-checkbox"
                        name="exclude_categories[]"
                        value="{{ $cat }}"
                        @checked(in_array($cat, $excludeCategories, true))
                        @disabled(!($excluirCategorias ?? false))>
                    <span class="chip-face">{{ $cat }}</span>
                </label>
            @endforeach
        </div>
    </div>
    @endif
</form>

@if($previewRows->isNotEmpty())
<div class="panel">
    @if(($tipoReporte ?? 'ventas') !== 'personalizada')
        <p class="muted" style="margin:0 0 12px;">Productos incluidos — clic para excluir</p>
    @else
        <p class="muted" style="margin:0 0 12px;">Requisiciones manuales incluidas en el reporte — clic para excluir una</p>
    @endif
    <div class="product-grid" id="preview-list">
        @foreach ($previewRows as $row)
            @php
                $isPersonalizada = ($tipoReporte ?? 'ventas') === 'personalizada';
                $isExcluded = $isPersonalizada
                    ? in_array((int) ($row['id'] ?? 0), $excludeManualIds ?? [], true)
                    : in_array($row['codigo'], $excludeCodes ?? [], true);
            @endphp
            <article class="product-card {{ $isExcluded ? 'excluded-item' : '' }} {{ $isPersonalizada ? 'manual-preview' : '' }}"
                @if($isPersonalizada)
                data-manual-id="{{ (int) ($row['id'] ?? 0) }}"
                @else
                data-code="{{ $row['codigo'] }}"
                @endif
                style="{{ $isExcluded ? 'opacity:.5;border-color:#fca5a5;background:#fef2f2;' : '' }}">
                <div class="code">{{ \App\Support\Sku::principal($row['codigo']) }}</div>
                <div class="name">{{ $row['producto'] }}</div>
                <div class="stock-pills">
                    <span class="stock-pill">Origen <strong>{{ $row['opc'] }}</strong></span>
                    <span class="stock-pill">Cant. <strong>{{ $row['cantidad'] }}</strong></span>
                    @if($isPersonalizada && ($row['categoria'] ?? '—') !== '—')
                        <span class="stock-pill">{{ $row['categoria'] }}</span>
                    @endif
                    @if($isPersonalizada && !empty($row['usuario']))
                        <span class="stock-pill">{{ $row['usuario'] }}</span>
                    @endif
                </div>
                @if($isExcluded)
                    <span class="tag warn">Excluido</span>
                @elseif($isPersonalizada)
                    <span class="tag manual">Manual</span>
                @endif
            </article>
        @endforeach
    </div>
</div>
@elseif($previewRows->isEmpty())
<div class="panel empty-state">
    @if(($tipoReporte ?? 'ventas') === 'personalizada' && ($totalRequisicion ?? 0) > 0)
        <p>Hay <strong>{{ $totalRequisicion }}</strong> requisiciones registradas, pero ninguna coincide con los filtros actuales{{ $selectedSedeOrigen !== 'Todas' ? ' (sede origen: '.$selectedSedeOrigen.')' : '' }}.</p>
        <p class="muted" style="margin-top:8px;">Prueba seleccionar <strong>Todas las sedes</strong> en el filtro de origen.</p>
    @else
        <p>No hay resultados para estos filtros.</p>
    @endif
</div>
@endif

<form method="POST" action="{{ route('requisicion.export') }}" id="export-form">
    @csrf
    <input type="hidden" name="tipo_reporte" value="{{ $tipoReporte ?? 'ventas' }}">
    <input type="hidden" name="sede_origen" value="{{ $selectedSedeOrigen }}">
    <input type="hidden" name="categoria" value="{{ $selectedCategoria }}">
    <input type="hidden" name="subcategoria" value="{{ $selectedSubcategoria }}">
    <input type="hidden" name="incluir_parcial" value="{{ request()->boolean('incluir_parcial') ? 1 : 0 }}">
    @if(($tipoReporte ?? '') === 'comparacion')
        <input type="hidden" name="q" value="{{ $compararQ ?? '' }}">
    @endif
    <input type="hidden" name="excluir_categorias" id="export-excluir-categorias" value="{{ ($excluirCategorias ?? false) ? 1 : 0 }}">
    @foreach ($excludeCategories as $excludedCategory)
        <input type="hidden" name="exclude_categories[]" value="{{ $excludedCategory }}">
    @endforeach
    <div id="exclude-codes-inputs"></div>
    <div class="export-actions" data-tour="export-actions">
        <button type="submit" class="btn btn-lg">
            @if(($tipoReporte ?? 'ventas') === 'personalizada')
                Exportar 2 CSV y aplicar movimiento
            @else
                Exportar 2 CSV y aplicar movimiento
            @endif
        </button>
        <button type="button" id="clear-exclusions" class="btn secondary">Limpiar exclusiones</button>
    </div>
</form>
@endif
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const SUB_BY_CAT = @json($subByCat ?? []);
    const categorySelect = document.getElementById('categoria');
    const subcategorySelect = document.getElementById('subcategoria');
    const subcategoryWrap = document.getElementById('subcategoria-wrap');
    const excludeWrap = document.getElementById('exclude-categories-wrap');
    const excludePanel = document.getElementById('exclude-categories-panel');
    const excludeHeader = document.getElementById('exclude-panel-header');
    const excludeCatCount = document.getElementById('exclude-cat-count');
    const chipChecks = document.querySelectorAll('.exclude-cat-checkbox');
    const chkExcluir = document.getElementById('chk_excluir_categorias');
    const filtersForm = document.getElementById('filters-form');
    const exportForm = document.getElementById('export-form');
    const excludedInputs = document.getElementById('exclude-codes-inputs');
    const excludedCount = document.getElementById('excluded-count');
    const filteredCount = document.getElementById('filtered-count');
    const previewCards = document.querySelectorAll('#preview-list .product-card[data-code], #preview-list .product-card[data-manual-id]');
    const totalRows = previewCards.length;
    const esPersonalizada = @json(($tipoReporte ?? 'ventas') === 'personalizada');

    function updateExcludeCatCount() {
        if (!excludeCatCount) return;
        const n = document.querySelectorAll('.exclude-cat-checkbox:checked').length;
        excludeCatCount.textContent = n === 0 ? 'Ninguna' : n + ' excluida' + (n > 1 ? 's' : '');
        excludeCatCount.classList.toggle('has-items', n > 0);
    }

    function updateExcludeCategoriesUi() {
        const todas = categorySelect && categorySelect.value === 'Todas';
        if (excludeWrap) excludeWrap.style.display = todas ? '' : 'none';
        if (!todas) {
            if (chkExcluir) chkExcluir.checked = false;
            chipChecks.forEach(c => { c.checked = false; c.disabled = true; });
        }
        const excluirActivo = todas && chkExcluir && chkExcluir.checked;
        if (excludePanel) excludePanel.classList.toggle('is-open', excluirActivo);
        if (excludeHeader) excludeHeader.classList.toggle('is-off', !excluirActivo);
        if (subcategoryWrap) subcategoryWrap.style.display = excluirActivo ? 'none' : '';
        if (subcategorySelect) subcategorySelect.disabled = todas && !excluirActivo;
        chipChecks.forEach(c => { c.disabled = !excluirActivo; });
        updateExcludeCatCount();
    }

    function updateSubcategoryOptionsFromCategory() {
        if (!categorySelect || !subcategorySelect) return;
        subcategorySelect.innerHTML = '';
        const defaultOpt = document.createElement('option');
        defaultOpt.value = 'Todas';
        defaultOpt.textContent = 'Todas';
        subcategorySelect.appendChild(defaultOpt);
        const cat = categorySelect.value;
        if (cat && cat !== 'Todas' && SUB_BY_CAT[cat]) {
            SUB_BY_CAT[cat].forEach(function (s) {
                const o = document.createElement('option');
                o.value = s;
                o.textContent = s;
                subcategorySelect.appendChild(o);
            });
            subcategorySelect.disabled = false;
        } else {
            subcategorySelect.disabled = cat === 'Todas';
        }
        const prev = '{{ addslashes($selectedSubcategoria) }}';
        if (prev && prev !== 'Todas') {
            const opt = Array.from(subcategorySelect.options).find(o => o.value === prev);
            if (opt) opt.selected = true;
        }
        updateExcludeCategoriesUi();
    }

    if (categorySelect) {
        updateSubcategoryOptionsFromCategory();
        categorySelect.addEventListener('change', updateSubcategoryOptionsFromCategory);
    }
    if (chkExcluir) {
        chkExcluir.addEventListener('change', function () {
            if (!chkExcluir.checked) {
                chipChecks.forEach(c => { c.checked = false; });
            }
            updateExcludeCategoriesUi();
            const exportFlag = document.getElementById('export-excluir-categorias');
            if (exportFlag) exportFlag.value = chkExcluir.checked ? '1' : '0';
        });
    }
    chipChecks.forEach(function (chip) {
        chip.addEventListener('change', updateExcludeCatCount);
    });
    updateExcludeCategoriesUi();

    function excludeParamName() {
        return esPersonalizada ? 'exclude_manual_ids[]' : 'exclude_codes[]';
    }
    function excludeValue(card) {
        return esPersonalizada ? card.dataset.manualId : card.dataset.code;
    }

    function syncExcludedInputs() {
        if (!excludedInputs) return;
        excludedInputs.innerHTML = '';
        document.querySelectorAll('#preview-list .product-card.excluded-item').forEach(function (card) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = excludeParamName();
            input.value = excludeValue(card);
            excludedInputs.appendChild(input);
        });
        const excluded = document.querySelectorAll('#preview-list .product-card.excluded-item').length;
        if (excludedCount) excludedCount.textContent = excluded;
        if (filteredCount) filteredCount.textContent = totalRows - excluded;
    }

    function copyExcludedToFilters() {
        if (!filtersForm) return;
        const name = excludeParamName();
        filtersForm.querySelectorAll('input[name="' + name + '"]').forEach(e => e.remove());
        exportForm.querySelectorAll('input[name="' + name + '"]').forEach(function (c) {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = name;
            inp.value = c.value;
            filtersForm.appendChild(inp);
        });
    }

    previewCards.forEach(function (card) {
        card.style.cursor = 'pointer';
        card.title = 'Clic para excluir / incluir en el export';
        card.addEventListener('click', function () {
            card.classList.toggle('excluded-item');
            if (card.classList.contains('excluded-item')) {
                card.style.opacity = '.5';
                card.style.borderColor = '#fca5a5';
                card.style.background = '#fef2f2';
            } else {
                card.style.opacity = '';
                card.style.borderColor = '';
                card.style.background = '';
            }
            syncExcludedInputs();
            if (filtersForm) {
                copyExcludedToFilters();
                const url = new URL(window.location.href);
                const name = excludeParamName();
                url.searchParams.delete(name);
                document.querySelectorAll('#preview-list .product-card.excluded-item').forEach(function (c) {
                    url.searchParams.append(name, excludeValue(c));
                });
                history.replaceState(null, '', url.toString());
            }
        });
    });

    const clearBtn = document.getElementById('clear-exclusions');
    if (clearBtn) {
        clearBtn.addEventListener('click', function () {
            previewCards.forEach(function (card) {
                card.classList.remove('excluded-item');
                card.style.opacity = '';
                card.style.borderColor = '';
                card.style.background = '';
            });
            syncExcludedInputs();
            if (excludedCount) excludedCount.textContent = '0';
            if (filteredCount) filteredCount.textContent = totalRows;
            if (filtersForm) {
                copyExcludedToFilters();
                const url = new URL(window.location.href);
                url.searchParams.delete(excludeParamName());
                history.replaceState(null, '', url.toString());
            }
        });
    }

    syncExcludedInputs();

    function descargarCsvs(form, recargar) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();

            const btn = form.querySelector('button[type="submit"]');
            const etiqueta = btn ? btn.textContent : '';
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Descargando…';
            }

            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            })
            .then(function (response) {
                const contentType = response.headers.get('Content-Type') || '';
                if (!response.ok) {
                    if (contentType.indexOf('application/json') !== -1) {
                        return response.json().then(function (data) {
                            throw new Error(data.message || 'Error al exportar.');
                        });
                    }
                    return response.text().then(function (text) {
                        throw new Error(text || 'Error al exportar.');
                    });
                }
                if (contentType.indexOf('application/json') === -1) {
                    throw new Error('La exportación no devolvió los CSV.');
                }
                return response.json();
            })
            .then(function (data) {
                const files = data.files || [];
                if (!files.length) {
                    throw new Error('No hay documentos para descargar.');
                }
                files.forEach(function (file, index) {
                    setTimeout(function () {
                        const binary = atob(file.content || '');
                        const bytes = new Uint8Array(binary.length);
                        for (let i = 0; i < binary.length; i++) {
                            bytes[i] = binary.charCodeAt(i);
                        }
                        const blob = new Blob([bytes], { type: 'text/csv;charset=utf-8' });
                        const url = URL.createObjectURL(blob);
                        const a = document.createElement('a');
                        a.href = url;
                        a.download = file.filename || 'requisicion.csv';
                        document.body.appendChild(a);
                        a.click();
                        setTimeout(function () {
                            URL.revokeObjectURL(url);
                            a.remove();
                        }, 2500);
                    }, index * 350);
                });
                if (recargar) {
                    setTimeout(function () {
                        window.location.reload();
                    }, files.length * 350 + 900);
                } else if (btn) {
                    setTimeout(function () {
                        btn.disabled = false;
                        btn.textContent = etiqueta;
                    }, files.length * 350 + 400);
                }
            })
            .catch(function (err) {
                alert('Error al exportar: ' + err.message);
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = etiqueta;
                }
            });
        });
    }

    if (exportForm) {
        descargarCsvs(exportForm, true);
    }
    document.querySelectorAll('.export-hecha-form').forEach(function (form) {
        descargarCsvs(form, false);
    });
});
</script>
@endpush
