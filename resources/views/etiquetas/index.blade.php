@extends('layouts.app')

@section('title', 'Etiquetas de precio')

@section('content')
<div class="etq-page">
    <div class="page-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
        <div>
            <h1 style="margin:0;">🏷️ Etiquetas de precio</h1>
            <p class="lead" style="margin:4px 0 0;">Escanea o busca los productos, arma la lista y genera las fichas para imprimir.</p>
        </div>
        <a href="{{ route('vendedor.dashboard') }}" class="btn secondary" style="padding:10px 14px; border-radius:8px; text-decoration:none;">← Volver al catálogo</a>
    </div>

    @if(session('error'))
        <div class="etq-alert">{{ session('error') }}</div>
    @endif

    <div class="etq-grid">
        {{-- Buscar / escanear --}}
        <section class="etq-panel">
            <h2 class="etq-title">1. Escanear o buscar</h2>
            <div class="etq-search">
                <span>🔍</span>
                <input type="search" id="etq-q" placeholder="Escanea el código de barras o escribe nombre / código…" autocomplete="off" autofocus>
            </div>
            <p class="etq-hint">Con el lector: apunta y dispara, el producto se agrega solo. Escribiendo: elige de la lista.</p>
            <div id="etq-flash" class="etq-flash" style="display:none;"></div>
            <div id="etq-resultados" class="etq-resultados">
                <div class="etq-empty">Los resultados aparecerán aquí.</div>
            </div>
        </section>

        {{-- Lista --}}
        <section class="etq-panel">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px;">
                <h2 class="etq-title" style="margin:0;">2. Lista a imprimir <span id="etq-count" class="etq-badge">0</span></h2>
                <button type="button" class="btn secondary etq-btn-sm" onclick="etqVaciar()">Vaciar lista</button>
            </div>

            <div class="etq-lista-wrap">
                <table class="data-table etq-lista">
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th style="text-align:right;" title="Texto de la primera caja (1 PZA) y su precio">1er precio</th>
                            <th style="text-align:right;" title="Piezas desde las que aplica el precio al mayor y su precio">Mayor</th>
                            <th style="width:80px; text-align:center;">Copias</th>
                            <th style="width:56px;"></th>
                        </tr>
                    </thead>
                    <tbody id="etq-lista-body"></tbody>
                </table>
            </div>

            <form method="POST" action="{{ route('etiquetas.pdf') }}" target="_blank" id="etq-form" class="etq-opciones">
                @csrf
                <div id="etq-form-items"></div>
                <div class="etq-tipos">
                    <span class="etq-tipos-label">Tipo de etiqueta</span>
                    <div class="etq-tipos-opciones">
                        @foreach($tipos as $clave => $label)
                            <label class="etq-tipo">
                                <input type="radio" name="tipo" value="{{ $clave }}" @checked($loop->first)>
                                <span>{{ $label }}<small data-medida="{{ $clave }}"></small></span>
                            </label>
                        @endforeach
                    </div>
                </div>
                <div class="etq-tipos">
                    <span class="etq-tipos-label">Temporada</span>
                    <div class="etq-tipos-opciones">
                        @foreach($temas as $clave => $label)
                            <label class="etq-tipo">
                                <input type="radio" name="tema" value="{{ $clave }}" @checked($loop->first)>
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>
                <input type="hidden" name="ancho_mm" id="etq-ancho-mm">
                <input type="hidden" name="alto_mm" id="etq-alto-mm">
                <details class="etq-config" id="etq-config">
                    <summary>⚙️ Configuración de medidas</summary>
                    <p class="etq-hint" style="margin:6px 0 10px;">Ajusta el ancho y el alto (en cm) de cada etiqueta según el papel o la mica que uses. Se guarda en este equipo.</p>
                    <table class="etq-config-tabla">
                        <thead><tr><th>Etiqueta</th><th>Ancho (cm)</th><th>Alto (cm)</th><th>Por hoja</th><th></th></tr></thead>
                        <tbody>
                            @foreach($tipos as $clave => $label)
                                <tr data-tipo="{{ $clave }}">
                                    <td>{{ $label }}</td>
                                    <td><input type="number" step="0.1" min="{{ $medidaMin['ancho'] / 10 }}" max="{{ $medidaMax['ancho'] / 10 }}" data-dim="ancho"></td>
                                    <td><input type="number" step="0.1" min="{{ $medidaMin['alto'] / 10 }}" max="{{ $medidaMax['alto'] / 10 }}" data-dim="alto"></td>
                                    <td data-por-hoja></td>
                                    <td><button type="button" class="btn secondary etq-btn-sm" data-reset="{{ $clave }}">Restablecer</button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </details>
                <label id="etq-recargo-wrap" style="display:none;">
                    Precio regular = promo en divisa +
                    <span style="display:flex; align-items:center; gap:6px;">
                        <input type="number" name="recargo_regular" id="etq-recargo" value="{{ $recargoRegular }}" min="0" max="100" step="0.5" style="width:80px;">
                        <span style="font-weight:500; text-transform:none;">%</span>
                    </span>
                </label>
                <div id="etq-mvpc-promo-wrap" class="etq-hint" style="display:none;">
                    Precio regular = precio unidad · Promo en divisa = regular − {{ \App\Services\EtiquetasPrecioService::DESCUENTO_PROMO_MOVISTAR_PC }}% (↑)
                </div>
                <label id="etq-cant-mayor-wrap">
                    Precio mayor desde
                    <span style="display:flex; align-items:center; gap:6px;">
                        <input type="number" name="cantidad_mayor" id="etq-cant-mayor" value="3" min="2" max="999" style="width:80px;">
                        <span style="font-weight:500; text-transform:none;">piezas</span>
                    </span>
                </label>
                <div class="etq-total">
                    <strong id="etq-total-etiquetas">0</strong> etiquetas · <span id="etq-total-hojas">0</span> hoja(s) carta
                    <div id="etq-tipo-nota" class="etq-hint" style="margin:4px 0 0;"></div>
                </div>
                <button type="submit" class="btn primary etq-generar" id="etq-generar" disabled>🖨️ Generar PDF para imprimir</button>
            </form>

            <h3 class="etq-subtitle">Vista previa</h3>
            <div id="etq-preview" class="etq-preview-wrap">
                <div class="etq-empty">Agrega un producto para ver cómo queda la ficha.</div>
            </div>
        </section>
    </div>
</div>
@endsection

@push('head')
<style>
main:has(.etq-page) { max-width: none; width: 100%; padding: 20px 28px 40px; }
.etq-alert { margin: 12px 0; padding: 12px 16px; border-radius: 10px; background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
.etq-grid { display: grid; grid-template-columns: minmax(320px, 1fr) minmax(420px, 1.25fr); gap: 20px; margin-top: 16px; align-items: start; }
.etq-panel { background: #fff; border: 1px solid var(--border); border-radius: 16px; box-shadow: var(--shadow); padding: 18px 20px; }
.etq-title { font-size: 1rem; margin: 0 0 12px; color: #0f172a; }
.etq-subtitle { font-size: 0.85rem; text-transform: uppercase; letter-spacing: .04em; color: #64748b; margin: 22px 0 10px; }
.etq-badge { display: inline-block; min-width: 24px; padding: 1px 8px; border-radius: 999px; background: #ede9fe; color: #6d28d9; font-size: .8rem; text-align: center; }
.etq-search { position: relative; }
.etq-search span { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #64748b; pointer-events: none; }
.etq-search input { width: 100%; padding: 14px 14px 14px 42px; border-radius: 10px; border: 2px solid #c4b5fd; font-size: 1.05rem; background: #fff; }
.etq-search input:focus { outline: none; border-color: #7c3aed; box-shadow: 0 0 0 4px rgba(124, 58, 237, .15); }
.etq-hint { font-size: .8rem; color: #64748b; margin: 8px 0 12px; }
.etq-flash { padding: 10px 12px; border-radius: 10px; font-size: .88rem; font-weight: 600; margin-bottom: 10px; }
.etq-flash.ok { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
.etq-flash.warn { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; }
.etq-resultados { display: flex; flex-direction: column; gap: 8px; max-height: 62vh; overflow-y: auto; }
.etq-res { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 10px 12px; border: 1px solid #e2e8f0; border-radius: 10px; }
.etq-res:hover { border-color: #c4b5fd; background: #faf5ff; }
.etq-res-name { font-weight: 650; color: #0f172a; font-size: .92rem; line-height: 1.3; }
.etq-res-meta { font-size: .76rem; color: #64748b; margin-top: 2px; }
.etq-res-meta code { color: #2563eb; background: #eff6ff; padding: 1px 6px; border-radius: 5px; }
.etq-btn-sm { padding: 6px 10px !important; font-size: .8rem !important; white-space: nowrap; }
.etq-empty { color: #94a3b8; font-size: .88rem; padding: 18px; text-align: center; border: 1px dashed #e2e8f0; border-radius: 10px; }
.etq-lista-wrap { max-height: 40vh; overflow-y: auto; margin-top: 12px; border: 1px solid #e2e8f0; border-radius: 10px; }
.etq-lista { width: 100%; font-size: .85rem; margin: 0; }
.etq-lista td { vertical-align: middle; }
.etq-lista input[type=number], .etq-lista input.etq-precio { width: 64px; padding: 6px; border-radius: 8px; border: 1px solid var(--border); text-align: center; }
.etq-quitar { border: none; background: none; color: #dc2626; font-size: 1rem; cursor: pointer; }
.etq-restablecer { color: #7c3aed; font-weight: 800; }
.etq-lista input.etq-precio { width: 90px; text-align: right; font-weight: 700; }
.etq-lista input.etq-precio.u { color: #16a34a; }
.etq-lista input.etq-precio.m { color: #7c3aed; }
.etq-pz-wrap { display: flex !important; flex-direction: row !important; align-items: center; justify-content: center; gap: 2px; width: 90px; box-sizing: border-box;
    margin: 0 0 4px auto; padding: 0 6px; border-radius: 8px; border: 1px solid var(--border); background: #fff; cursor: text; }
.etq-pz-wrap.editado { background: #fef9c3; border-color: #facc15; }
.etq-pz-wrap span { font-size: .72rem; font-weight: 700; color: #334155; white-space: nowrap; }
.etq-lista .etq-pz-wrap input.etq-piezas { width: 34px; padding: 4px 0; border: none; background: transparent; font-size: .72rem; font-weight: 700; text-align: right; color: #334155; -moz-appearance: textfield; }
.etq-pz-wrap input::-webkit-outer-spin-button, .etq-pz-wrap input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
.etq-pz-wrap input:focus { outline: none; }
.etq-lista input.etq-texto-u { display: block; width: 90px; margin: 0 0 4px auto; padding: 4px 6px; border-radius: 8px; border: 1px solid var(--border);
    font-size: .72rem; font-weight: 700; text-align: center; text-transform: uppercase; color: #334155; }
.etq-lista input.editado { background: #fef9c3; border-color: #facc15; }
.etq-igual { font-size: .68rem; color: #94a3b8; margin-top: 2px; }
.etq-row-new { animation: etqFlash 1.2s ease; }
@keyframes etqFlash { from { background: #ede9fe; } to { background: transparent; } }
.etq-opciones { display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-end; margin-top: 16px; }
.etq-opciones label { display: flex; flex-direction: column; gap: 4px; font-size: .75rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .03em; }
.etq-opciones select, .etq-opciones input { padding: 9px 10px; border-radius: 8px; border: 1.5px solid var(--border); font-size: .9rem; }
.etq-total { font-size: .88rem; color: #475569; padding-bottom: 10px; }
.etq-tipos { width: 100%; display: flex; flex-direction: column; gap: 6px; }
.etq-tipos-label { font-size: .75rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .03em; }
.etq-tipos-opciones { display: flex; gap: 8px; flex-wrap: wrap; }
.etq-opciones label.etq-tipo { flex-direction: row; align-items: center; gap: 8px; cursor: pointer; padding: 9px 12px; border: 1.5px solid #e2e8f0; border-radius: 10px;
    font-size: .85rem; font-weight: 600; color: #334155; text-transform: none; letter-spacing: 0; background: #fff; }
.etq-opciones label.etq-tipo:has(input:checked) { border-color: #7c3aed; background: #f5f3ff; color: #5b21b6; }
.etq-tipo input { margin: 0; padding: 0; }
.etq-tipo small { display: block; font-size: .72rem; font-weight: 500; color: #64748b; }
.etq-config { width: 100%; border: 1px solid #e2e8f0; border-radius: 10px; padding: 8px 12px; background: #f8fafc; }
.etq-config summary { cursor: pointer; font-weight: 700; color: #334155; font-size: .88rem; }
.etq-config-tabla { width: 100%; border-collapse: collapse; font-size: .85rem; }
.etq-config-tabla th { text-align: left; font-size: .7rem; text-transform: uppercase; letter-spacing: .03em; color: #64748b; padding: 4px 6px; }
.etq-config-tabla td { padding: 4px 6px; border-top: 1px solid #e2e8f0; }
.etq-config-tabla input { width: 80px; padding: 6px 8px; border-radius: 8px; border: 1.5px solid var(--border); font-size: .88rem; }
.etq-config-tabla td[data-por-hoja] { font-weight: 700; color: #6d28d9; }
.etq-specs-row td { background: #faf5ff; padding-top: 4px !important; }
.etq-specs { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 6px 8px; }
.etq-specs label { display: flex; flex-direction: column; gap: 2px; font-size: .68rem; font-weight: 700; color: #7c3aed; text-transform: uppercase; }
.etq-specs input { padding: 5px 7px; border-radius: 6px; border: 1px solid #ddd6fe; font-size: .8rem; font-weight: 500; color: #0f172a; text-transform: none; }

/* Vista previa: Precios de locura (header gráfico + blanco) */
.etq-lz { width: 320px; height: 224px; border-radius: 14px; padding: 8px 10px; box-sizing: border-box; display: flex; flex-direction: column; gap: 6px;
    background: #c026d3 url('{{ asset('img/etiquetas/fondo_base.png') }}') center / cover no-repeat; font-family: inherit; overflow: hidden; }
.etq-lz-header { width: calc(100% - 4px); max-width: 100%; height: auto; max-height: 54%; object-fit: contain; object-position: center top; flex: none; display: block; align-self: center; margin: 0 auto; }
.etq-lz-der { flex: 1; background: #fff; border-radius: 10px; padding: 6px 10px 5px; display: flex; flex-direction: column; color: #0f172a; min-height: 0; }
.etq-lz-pill { align-self: flex-start; background: #7c3aed; color: #fff; font-weight: 800; font-size: 9px; letter-spacing: .1em; padding: 2px 12px; border-radius: 999px; }
.etq-lz-precio { display: flex; align-items: flex-start; justify-content: center; gap: 4px; margin-top: 2px; }
.etq-lz-precio small { font-size: 9px; font-weight: 800; color: #64748b; margin-top: 6px; }
.etq-lz-precio strong { font-size: 34px; font-weight: 900; line-height: 1.05; }
.etq-lz-mayor { text-align: center; font-size: 9px; font-weight: 800; color: #7c3aed; margin-top: 2px; }
.etq-lz-nombre { border-bottom: 1px dashed #c4b5fd; margin-top: 2px; padding-bottom: 5px; font-weight: 800; font-size: 12px; text-transform: uppercase; line-height: 1.2;
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.etq-lz-cod { margin-top: auto; text-align: center; font-size: 7px; font-weight: 700; color: #94a3b8; }
.etq-lz-web { text-align: center; font-size: 7px; font-weight: 700; color: #7c3aed; }

/* Vista previa: PC */
.etq-pc { width: 270px; height: 315px; border-radius: 14px; padding: 9px; box-sizing: border-box; display: flex; flex-direction: column; gap: 7px;
    background: #c026d3 url('{{ asset('img/etiquetas/fondo_base.png') }}') center / cover no-repeat; font-family: inherit; }
.etq-pc-izq { display: flex; flex-direction: column; gap: 0; color: #fff; }
.etq-pc-caja { position: relative; background: #4c1d95; border-radius: 10px; padding: 8px 14px 14px; }
.etq-pc-caja img { position: absolute; right: 10px; top: 7px; width: 50px; height: 50px; }
.etq-pc-caja b { display: block; font-size: 21px; font-weight: 900; line-height: 1.1; text-align: center; }
.etq-pc-caja b + b { color: #facc15; font-size: 23px; margin-top: 2px; }
.etq-pc-pill { margin-top: -8px; align-self: center; display: inline-flex; align-items: center; gap: 8px; background: #db2777; border: 2px solid #fff; border-radius: 12px; padding: 3px 14px; }
.etq-pc-pill small { font-size: 9px; font-weight: 800; color: #fde68a; }
.etq-pc-pill strong { font-size: 24px; font-weight: 900; line-height: 1.1; color: #fff; }
.etq-pc-pie { display: none; }
.etq-pc-der { flex: 1; background: #fff; border-radius: 10px; padding: 8px 10px; display: flex; flex-direction: column; color: #0f172a; min-width: 0; }
.etq-pc-marca { font-size: 22px; font-weight: 900; letter-spacing: .06em; line-height: 1.1; }
.etq-pc-cod { font-size: 7.5px; font-weight: 700; color: #64748b; margin: 2px 0 6px; text-align: center; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.etq-pc-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 5px 8px; }
.etq-pc-spec { display: flex; align-items: center; gap: 5px; font-size: 9.5px; font-weight: 800; line-height: 1.15; min-width: 0; }
.etq-pc-spec i { flex-shrink: 0; width: 17px; height: 17px; border-radius: 50%; background: #db2777; color: #fff; font-style: normal; font-size: 10px; display: flex; align-items: center; justify-content: center; }
.etq-pc-web { margin-top: auto; text-align: center; font-size: 7.5px; font-weight: 700; color: #7c3aed; }
.etq-generar { padding: 11px 18px !important; font-weight: 700; margin-left: auto; }
.etq-generar:disabled { opacity: .5; cursor: not-allowed; }

/* Vista previa (misma ficha que el PDF) */
.etq-preview-wrap { display: flex; justify-content: center; padding: 16px; background: #f1f5f9; border-radius: 12px; }
.etq-card { width: 280px; height: 200px; border-radius: 14px; padding: 10px 12px; box-sizing: border-box; color: #fff;
    background: #c026d3 url('{{ asset('img/etiquetas/fondo_base.png') }}') center / cover no-repeat; display: flex; flex-direction: column; gap: 7px; font-family: inherit; }
.etq-card-top { display: flex; gap: 10px; align-items: stretch; height: 64px; }
.etq-card-logo { width: 64px; height: 64px; border-radius: 50%; background: #fff; padding: 2px; box-sizing: border-box; flex-shrink: 0; }
.etq-card-name { flex: 1; background: #fff; color: #0f172a; border-radius: 10px; padding: 6px 10px; display: flex; flex-direction: column; justify-content: center; overflow: hidden; }
.etq-card-name small { font-size: 8px; letter-spacing: .12em; color: #7c3aed; font-weight: 800; }
.etq-card-name b { font-size: 13px; line-height: 1.15; text-transform: uppercase; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
.etq-card-prices { display: flex; gap: 8px; flex: 1; min-height: 0; }
.etq-card-box { flex: 1; min-height: 0; background: #fff; color: #0f172a; border-radius: 10px; overflow: hidden; display: flex; flex-direction: column; }
.etq-card-box .h { background: #1e1b4b; color: #fff; text-align: center; font-weight: 800; font-size: 14px; line-height: 1.1; padding: 3px 0; letter-spacing: .03em; white-space: nowrap; }
.etq-card-box .h em { font-style: normal; color: #fde047; }
.etq-card-box.mayor { border: 3px solid #facc15; }
.etq-card-box.mayor .h { background: #facc15; color: #1e1b4b; }
.etq-card-box.mayor .h em { color: #9d174d; }
.etq-card-box .p { flex: 1; display: flex; align-items: center; justify-content: center; gap: 4px; }
.etq-card-box .p small { font-size: 10px; font-weight: 800; color: #64748b; align-self: flex-start; margin-top: 10px; }
.etq-card-box .p { min-height: 0; }
.etq-num { display: inline-block; line-height: 1; white-space: nowrap; }
sup.etq-dec { font-size: .5em; vertical-align: top; position: relative; top: .12em; margin-left: .05em; line-height: 1; }
.etq-card-box .p strong { font-size: 30px; font-weight: 900; letter-spacing: -.02em; }
.etq-card-box .ahorro { text-align: center; font-size: 9px; font-weight: 800; color: #be185d; padding-bottom: 3px; }
.etq-card-foot { display: flex; justify-content: space-between; font-size: 9px; opacity: .95; font-weight: 600; }

/* Vista previa: Tecno House (posiciones en % de la medida base, letras en cqw) */
.etq-th { position: relative; container-type: size; border-radius: 14px; overflow: hidden; font-family: inherit; color: #0b1f4d;
    background:
        linear-gradient(122deg, transparent 6%, rgba(34, 211, 238, .55) 8%, transparent 9.5%, transparent 15%, rgba(224, 242, 254, .7) 15.6%, transparent 16.4%,
            transparent 18%, rgba(37, 99, 235, .45) 21%, transparent 25%, transparent 74%, rgba(37, 99, 235, .45) 78%, transparent 82%,
            transparent 85%, rgba(34, 211, 238, .55) 87%, transparent 88.5%, transparent 92%, rgba(224, 242, 254, .6) 92.5%, transparent 93.3%),
        radial-gradient(ellipse at 50% 35%, #0b3080 0%, #041a4a 55%, #020b2a 100%); }
.etq-th > div, .etq-th > img { position: absolute; box-sizing: border-box; }
.etq-th .cab { background: #2e1065; border: 1px solid #38bdf8; border-radius: 6px; color: #fff; font-weight: 800; text-align: center; line-height: 1.05;
    display: flex; flex-direction: column; justify-content: center; white-space: nowrap; }
.etq-th .cab em { font-style: normal; color: #e879f9; }
.etq-th .blanco { background: #fff; border-radius: 7px; overflow: hidden; }
.etq-th .precio { display: flex; align-items: center; justify-content: center; font-weight: 900; white-space: nowrap; }
.etq-th .precio small { position: absolute; left: 5%; top: 6%; font-weight: 800; color: #64748b; }
.etq-th .marca { display: flex; align-items: center; justify-content: center; font-weight: 900; letter-spacing: .06em; }
.etq-th .marca img { max-width: 86%; max-height: 74%; object-fit: contain; }
.etq-th .filas { display: flex; flex-direction: column; justify-content: center; }
.etq-th .fila { display: flex; align-items: center; min-height: 0; }
.etq-th .fila img { flex: none; margin-left: -3.2cqw; }
.etq-th .fila span { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.etq-th .lema { left: 0; width: 100%; text-align: center; color: #fff; font-weight: 800; white-space: nowrap; }
.etq-th .lema em { font-style: normal; color: #22d3ee; }
.etq-th .nombre { display: flex; align-items: center; justify-content: center; text-align: center; font-weight: 800; text-transform: uppercase; line-height: 1.15; padding: 0 4%; }

/* Vista previa: Movistar · Cashea */
.etq-mv { position: relative; container-type: size; border-radius: 14px; overflow: hidden; font-family: inherit; color: #4a4a4a;
    background:
        linear-gradient(118deg, transparent 8%, rgba(0, 169, 224, .45) 14%, transparent 20%, transparent 48%, rgba(120, 210, 245, .35) 56%, transparent 64%, transparent 78%, rgba(0, 120, 190, .5) 88%, transparent 96%),
        linear-gradient(155deg, #005596 0%, #0077b6 42%, #00a9e0 100%); }
.etq-mv > div, .etq-mv > img { position: absolute; box-sizing: border-box; }
.etq-mv .card { background: #fff; border-radius: 18px; }
.etq-mv .disp { font-weight: 800; color: #4a4a4a; letter-spacing: .04em; white-space: nowrap; }
.etq-mv .prod { background: #e8e8e8; border-radius: 8px; display: flex; align-items: center; justify-content: center; text-align: center;
    font-weight: 800; text-transform: uppercase; line-height: 1.15; padding: 0 4%; overflow: hidden; }
.etq-mv .precio { background: #fff; border: 3px solid #00a9e0; border-radius: 10px; display: flex; align-items: center; justify-content: center;
    font-weight: 900; color: #374151; white-space: nowrap; }
.etq-mv .precio small { position: absolute; left: 6%; top: 10%; font-weight: 800; color: #6b7280; }
.etq-mv .oferta { background: linear-gradient(135deg, #0090c5, #00a9e0); border-radius: 999px; color: #fff; font-weight: 800;
    display: flex; align-items: center; justify-content: center; letter-spacing: .06em; box-shadow: 0 2px 6px rgba(0, 90, 140, .35); }
.etq-mv .pie { left: 0; width: 100%; text-align: center; color: #fff; font-weight: 600; white-space: nowrap; }

/* Vista previa: Movistar · PC / Laptop (plantilla EURONISSI) */
.etq-mvpc { position: relative; container-type: size; border-radius: 14px; overflow: hidden; font-family: inherit; color: #0b1f4d;
    background: url('{{ asset('img/etiquetas/movistar_pc_fondo.png') }}') center / 100% 100% no-repeat #005596; }
.etq-mvpc > div, .etq-mvpc > img { position: absolute; box-sizing: border-box; }
.etq-mvpc .blanco { background: #fff; border-radius: 7px; overflow: hidden; }
.etq-mvpc .precio { display: flex; align-items: center; justify-content: center; font-weight: 900; white-space: nowrap; color: #0b1f4d; padding-bottom: 8%; }
.etq-mvpc .precio small { position: absolute; left: 5%; top: 6%; font-weight: 800; color: #64748b; }
.etq-mvpc .marca { display: flex; align-items: center; justify-content: center; font-weight: 900; letter-spacing: .05em; }
.etq-mvpc .marca img { max-width: 86%; max-height: 74%; object-fit: contain; }
.etq-mvpc .filas { display: flex; flex-direction: column; justify-content: center; color: #0b1f4d; }
.etq-mvpc .fila { display: flex; align-items: center; min-height: 0; }
.etq-mvpc .fila img { flex: none; margin-left: -7.5cqw; }
.etq-mvpc .fila span { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

/* Temporada en la vista previa (mismos colores que el PDF) */
.etq-preview-wrap { position: relative; }
.etq-gorro { position: absolute; pointer-events: none; }
.etq-th::before { content: ''; position: absolute; inset: 0; background: var(--patron-th, none) center / 100% 100% no-repeat; }
[data-tema="halloween"] .etq-card, [data-tema="halloween"] .etq-lz, [data-tema="halloween"] .etq-pc {
    background: url('{{ asset('img/temporada/patron_halloween.png') }}') center / 100% 100% no-repeat, linear-gradient(135deg, #f97316 0%, #7e22ce 50%, #1c1917 100%); }
[data-tema="halloween"] .etq-th { --patron-th: url('{{ asset('img/temporada/patron_halloween_oscuro.png') }}'); }
[data-tema="halloween"] .etq-card-box .h { background: #1c1917; }
[data-tema="halloween"] .etq-card-box .h em { color: #fb923c; }
[data-tema="halloween"] .etq-card-box.mayor { border-color: #f97316; }
[data-tema="halloween"] .etq-card-box.mayor .h { background: #f97316; color: #1c1917; }
[data-tema="halloween"] .etq-card-box.mayor .h em { color: #581c87; }
[data-tema="halloween"] .etq-lz-loc { background: #1c1917; border-bottom-color: #f97316; }
[data-tema="halloween"] .etq-lz-cinta { background: #fb923c; color: #1c1917; }
[data-tema="halloween"] .etq-lz-pill { background: #ea580c; }
[data-tema="halloween"] .etq-pc-caja { background: #1c1917; }
[data-tema="halloween"] .etq-pc-pill, [data-tema="halloween"] .etq-pc-spec i { background: #ea580c; }
[data-tema="halloween"] .etq-th .cab { background: #1c1917; border-color: #f97316; }
[data-tema="halloween"] .etq-th .cab em { color: #fb923c; }
[data-tema="navidad"] .etq-card, [data-tema="navidad"] .etq-lz, [data-tema="navidad"] .etq-pc {
    background: url('{{ asset('img/temporada/patron_navidad.png') }}') center / 100% 100% no-repeat, linear-gradient(135deg, #dc2626 0%, #991b1b 50%, #15803d 100%); }
[data-tema="navidad"] .etq-th { --patron-th: url('{{ asset('img/temporada/patron_navidad_oscuro.png') }}'); }
[data-tema="navidad"] .etq-card-box .h { background: #14532d; }
[data-tema="navidad"] .etq-card-box .h em { color: #fde047; }
[data-tema="navidad"] .etq-card-box.mayor .h { background: #dc2626; color: #fff; }
[data-tema="navidad"] .etq-card-box.mayor .h em { color: #fde047; }
[data-tema="navidad"] .etq-lz-loc { background: #14532d; }
[data-tema="navidad"] .etq-lz-cinta { color: #b91c1c; }
[data-tema="navidad"] .etq-lz-pill { background: #b91c1c; }
[data-tema="navidad"] .etq-pc-caja { background: #14532d; }
[data-tema="navidad"] .etq-pc-pill, [data-tema="navidad"] .etq-pc-spec i { background: #b91c1c; }
[data-tema="navidad"] .etq-th .cab { background: #7f1d1d; border-color: #facc15; }
[data-tema="navidad"] .etq-th .cab em { color: #fde047; }

@media (max-width: 1000px) { .etq-grid { grid-template-columns: 1fr; } }
</style>
@endpush

@push('scripts')
<script>
(function () {
    const STORAGE_KEY = 'etiquetas_lista_v1';
    const BUSCAR_URL = @json(route('etiquetas.buscar'));
    const LOGO = @json(asset('logo.png'));
    const MEDIDAS_DEFECTO = @json($tamanos);
    const MEDIDA_MIN = @json($medidaMin);
    const MEDIDA_MAX = @json($medidaMax);
    const HOJA = @json($hojaUtil);
    const SEP = {{ (float) $separacion }};
    const MEDIDAS_KEY = 'etiquetas_medidas_v1';
    let medidas = JSON.parse(JSON.stringify(MEDIDAS_DEFECTO));
    try {
        const guardadas = JSON.parse(localStorage.getItem(MEDIDAS_KEY) || '{}') || {};
        Object.keys(medidas).forEach(t => { if (guardadas[t]) medidas[t] = Object.assign({}, medidas[t], guardadas[t]); });
    } catch (e) {}
    const medidaDe = t => medidas[t] || MEDIDAS_DEFECTO.clasica;
    const porHojaDe = t => {
        const m = medidaDe(t);
        return Math.max(1, Math.floor((HOJA.ancho + SEP) / (m.ancho + SEP))) * Math.max(1, Math.floor((HOJA.alto + SEP) / (m.alto + SEP)));
    };
    const cm = mm => (Math.round(mm) / 10).toLocaleString('es-VE', { maximumFractionDigits: 1 });
    const textoMedida = t => `${cm(medidaDe(t).ancho)} × ${cm(medidaDe(t).alto)} cm · ${porHojaDe(t)} por hoja`;

    function pintarConfig() {
        document.querySelectorAll('[data-medida]').forEach(el => { el.textContent = textoMedida(el.dataset.medida); });
        document.querySelectorAll('.etq-config-tabla tr[data-tipo]').forEach(tr => {
            const m = medidaDe(tr.dataset.tipo);
            tr.querySelector('[data-dim="ancho"]').value = m.ancho / 10;
            tr.querySelector('[data-dim="alto"]').value = m.alto / 10;
            tr.querySelector('[data-por-hoja]').textContent = porHojaDe(tr.dataset.tipo);
        });
    }

    function guardarMedidas() {
        localStorage.setItem(MEDIDAS_KEY, JSON.stringify(medidas));
        pintarConfig();
        render();
    }

    document.querySelectorAll('.etq-config-tabla input[data-dim]').forEach(inp => inp.addEventListener('change', () => {
        const tipo = inp.closest('tr').dataset.tipo;
        const dim = inp.dataset.dim;
        let mm = Math.round((parseFloat(String(inp.value).replace(',', '.')) || 0) * 10);
        mm = Math.max(MEDIDA_MIN[dim], Math.min(MEDIDA_MAX[dim], mm || MEDIDAS_DEFECTO[tipo][dim]));
        medidas[tipo] = Object.assign({}, medidaDe(tipo), { [dim]: mm });
        guardarMedidas();
    }));
    document.querySelectorAll('[data-reset]').forEach(btn => btn.addEventListener('click', () => {
        medidas[btn.dataset.reset] = Object.assign({}, MEDIDAS_DEFECTO[btn.dataset.reset]);
        guardarMedidas();
    }));

    // Tamaño de la vista previa en pantalla con la misma proporción que la etiqueta real.
    function tamanoPreview(tipo) {
        const m = medidaDe(tipo);
        const escala = Math.min(4, 380 / m.ancho, 360 / m.alto);
        return `width:${Math.round(m.ancho * escala)}px; height:${Math.round(m.alto * escala)}px;`;
    }
    const MAX = {{ (int) $maxEtiquetas }};
    const TIPO_KEY = 'etiquetas_tipo_v1';
    const WEB = @json(\App\Services\EtiquetasPrecioService::WEB);
    const SPECS = @json($specsPc);
    const TIPOS_CON_SPECS = @json($tiposConSpecs);
    const conSpecs = t => TIPOS_CON_SPECS.includes(t);
    const SPECS_POR_TIPO = {
        th_cel: ['marca', 'modelo', 'pantalla', 'ram', 'almacenamiento', 'procesador', 'camara', 'bateria', 'sistema'],
    };
    const specsDe = t => SPECS_POR_TIPO[t] || SPECS.filter(c => c !== 'camara' && c !== 'bateria');
    const LOGO_TH = @json(asset('img/tecno_house.png'));
    const ICONO_TH = nombre => @json(asset('img/etiquetas_th')) + '/' + nombre + '.png';
    const RECARGO_KEY = 'etiquetas_recargo_v1';
    const SPEC_LABEL = { marca: 'Marca', modelo: 'Modelo', procesador: 'Procesador', grafica: 'Tarjeta gráfica', pantalla: 'Pantalla', ram: 'RAM', almacenamiento: 'Almacenamiento', sistema: 'Sistema', camara: 'Cámara', bateria: 'Batería' };
    const SPEC_ICONO = { modelo: '◆', procesador: '⚙', grafica: '▦', pantalla: '▭', ram: '▤', almacenamiento: '◉', sistema: '⊞' };
    const LOGOS = @json(collect(\App\Services\EtiquetasPrecioService::LOGOS_MARCA)->filter(fn ($m) => is_file(public_path("img/marcas/{$m}.png")))->mapWithKeys(fn ($m) => [$m => asset("img/marcas/{$m}.png")]));
    function logoKey(p) {
        const s = p.specs || {};
        const marca = (s.marca || '').trim().toUpperCase();
        const texto = `${marca} ${s.modelo || ''} ${p.nombre}`.toUpperCase();
        let k = null;
        if (texto.includes('VICTUS')) k = 'victus';
        else if (/\bPOCO\b/.test(texto)) k = 'poco';
        else if (marca === 'REDMI') k = 'xiaomi';
        else if (marca === 'APPLE' || (marca === '' && /\b(APPLE|MACBOOK|IMAC)\b/.test(texto))) k = 'apple';
        else if (marca) k = marca.toLowerCase();
        if (!(k && LOGOS[k]) && esChromeOs(p)) k = 'chromeos';
        return k && LOGOS[k] ? k : null;
    }
    // Igual que EtiquetasPrecioService::logoSistema.
    function esChromeOs(p) {
        const sis = ((p.specs || {}).sistema || '').trim().toUpperCase();
        return /CHROME\s?OS/.test(sis) || (sis === '' && /\bCHROME(BOOK|BASE|BOX|BIT)\b/.test((p.nombre || '').toUpperCase()));
    }
    const osHtml = (p, conEtiqueta) => esChromeOs(p) && LOGOS.chromeos
        ? `${conEtiqueta ? '<b>OS:</b>' : ''}<img src="${LOGOS.chromeos}" alt="ChromeOS" style="height:1.5em; vertical-align:middle; margin-left:${conEtiqueta ? '.4em' : '0'};">`
        : null;
    const FECHA = @json(now()->format('d/m/Y'));

    let lista = [];
    try { lista = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]') || []; } catch (e) { lista = []; }
    const tipoGuardado = localStorage.getItem(TIPO_KEY);
    if (tipoGuardado) {
        const radio = document.querySelector(`input[name="tipo"][value="${tipoGuardado}"]`);
        if (radio) radio.checked = true;
    }
    const tipoActual = () => (document.querySelector('input[name="tipo"]:checked') || {}).value || 'clasica';

    const $q = document.getElementById('etq-q');
    const $res = document.getElementById('etq-resultados');
    const $flash = document.getElementById('etq-flash');
    const $body = document.getElementById('etq-lista-body');
    let debounce = null;
    let ultimoAgregado = null;

    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const skuPrincipal = c => { const s = String(c ?? '').trim(); return s.includes(' / ') ? (s.split(' / ').map(x => x.trim()).find(Boolean) || s) : s; };
    const ceilPrecio = v => { const n = Number(v); return n > 0 ? Math.ceil(Math.round(n * 100) / 100) : 0; };
    // Igual que EtiquetasPrecioService::formatoPrecio: decimales con punto y miles con coma (1,450.75).
    const fmt = v => { const n = Number(v); return n > 0 ? n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '—'; };
    // Igual que en el PDF: entero grande y ".00" chico arriba.
    const sup = txt => { const m = String(txt).match(/^(.*?)(\.\d{1,2})$/); return m ? `<span class="etq-num">${m[1]}<sup class="etq-dec">${m[2]}</sup></span>` : txt; };
    // Precio ajustado a mano en la lista (tal cual se escribió) o el del sistema redondeado hacia arriba.
    // Acepta "3.50", "3,50", "1,450.75" y "1.450,75": el último separador es el de los decimales.
    const aNumero = v => {
        let s = String(v ?? '').trim().replace(/\s/g, '');
        const coma = s.lastIndexOf(',');
        const punto = s.lastIndexOf('.');
        if (coma > punto) s = s.replace(/\./g, '').replace(',', '.');
        else if (coma !== -1) s = s.replace(/,/g, '');
        return s === '' ? NaN : Number(s);
    };
    const manual = v => { const n = aNumero(v); return isNaN(n) ? null : Math.max(0, Math.round(n * 100) / 100); };
    const enCampo = n => n > 0 ? n.toFixed(2) : '';
    const pu = p => manual(p.manual_unidad) ?? ceilPrecio(p.precio_unidad);
    const pm = p => manual(p.manual_mayor) ?? ceilPrecio(p.precio_mayor);
    const editado = p => manual(p.manual_unidad) !== null || manual(p.manual_mayor) !== null || !!p.piezas || !!p.texto_unidad;
    const TEXTO_UNIDAD = @json(\App\Services\EtiquetasPrecioService::TEXTO_UNIDAD);
    const TEXTO_UNIDAD_MAX = {{ \App\Services\EtiquetasPrecioService::TEXTO_UNIDAD_MAX }};
    // Igual que EtiquetasPrecioService::textoUnidad: "2" → "2 PZAS", "par" → "PAR".
    const textoUnidadDe = v => {
        const t = String(v ?? '').trim().replace(/\s+/g, ' ').toUpperCase();
        if (t === '') return TEXTO_UNIDAD;
        if (/^\d{1,3}$/.test(t)) return Number(t) === 1 ? TEXTO_UNIDAD : `${Number(t)} PZAS`;
        return t.slice(0, TEXTO_UNIDAD_MAX);
    };
    const textoUnidad = p => textoUnidadDe(p.texto_unidad);
    const textoPrecio = p => textoUnidad(p) === TEXTO_UNIDAD ? 'PRECIO' : 'COMPRA ' + textoUnidad(p);
    const cantGlobal = () => Math.max(2, parseInt(document.getElementById('etq-cant-mayor').value, 10) || 3);
    const cantDe = p => (p.piezas ? Math.max(2, Math.min(999, parseInt(p.piezas, 10) || 0)) : 0) || cantGlobal();
    const tieneMayor = p => {
        const u = pu(p);
        const m = pm(p);
        return m > 0 && (u <= 0 || m < u || manual(p.manual_mayor) !== null);
    };
    // Igual que EtiquetasPrecioService::ficha: mayor escrito a mano igual o mayor que 1 pza = precio del paquete.
    const esPaquete = p => tieneMayor(p) && pu(p) > 0 && pm(p) >= pu(p) && cantDe(p) > 1;
    const porPieza = p => esPaquete(p) ? Math.round(pm(p) / cantDe(p) * 100) / 100 : pm(p);
    const ahorroDe = p => tieneMayor(p) && pu(p) > 0 && porPieza(p) < pu(p) ? Math.round((1 - porPieza(p) / pu(p)) * 100) : 0;
    const textoMayor = p => `${cantDe(p)}${esPaquete(p) ? ' PZAS' : '+ PZAS'}`;
    const textoAhorro = p => {
        const a = ahorroDe(p);
        if (a <= 0) return '';
        return esPaquete(p) ? `¡AHORRAS ${a}%! ${fmt(porPieza(p))} C/U` : `¡AHORRAS ${a}% C/U!`;
    };

    function guardar() { localStorage.setItem(STORAGE_KEY, JSON.stringify(lista)); render(); }

    function flash(msg, tipo) {
        $flash.className = 'etq-flash ' + (tipo || 'ok');
        $flash.textContent = msg;
        $flash.style.display = 'block';
        clearTimeout(flash._t);
        flash._t = setTimeout(() => { $flash.style.display = 'none'; }, 3500);
    }

    function beep() {
        try {
            const ctx = new (window.AudioContext || window.webkitAudioContext)();
            const o = ctx.createOscillator();
            const g = ctx.createGain();
            o.frequency.value = 880; g.gain.value = 0.08;
            o.connect(g); g.connect(ctx.destination);
            o.start(); o.stop(ctx.currentTime + 0.09);
        } catch (e) {}
    }

    function agregar(p) {
        const existente = lista.find(x => x.id === p.id);
        if (existente) {
            existente.copias = Math.min(100, (existente.copias || 1) + 1);
            flash(`+1 copia: ${p.nombre} (${existente.copias})`);
        } else {
            lista.push({ id: p.id, codigo: p.codigo, nombre: p.nombre, precio_unidad: p.precio_unidad, precio_mayor: p.precio_mayor, specs: p.specs || null, copias: 1 });
            flash(`Agregado: ${p.nombre}`);
        }
        ultimoAgregado = p.id;
        beep();
        guardar();
    }

    async function buscar(q, desdeEnter) {
        if (q.length < 2 && !desdeEnter) return;
        try {
            const r = await fetch(BUSCAR_URL + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } });
            if (!r.ok) throw new Error(r.status);
            const data = await r.json();
            if (desdeEnter && data.exacto) {
                agregar(data.exacto);
                $q.value = '';
                $res.innerHTML = '<div class="etq-empty">Listo para el siguiente producto.</div>';
                return;
            }
            pintarResultados(data.resultados || [], q);
            if (desdeEnter && (data.resultados || []).length === 0) {
                flash(`No se encontró "${q}".`, 'warn');
                $q.select();
            }
        } catch (e) {
            flash('Error buscando el producto.', 'warn');
        }
    }

    function pintarResultados(items, q) {
        if (items.length === 0) {
            $res.innerHTML = `<div class="etq-empty">Sin resultados para "${esc(q)}".</div>`;
            return;
        }
        $res.innerHTML = items.map(p => `
            <div class="etq-res">
                <div>
                    <div class="etq-res-name">${esc(p.nombre)}</div>
                    <div class="etq-res-meta"><code>${esc(skuPrincipal(p.codigo))}</code> · 1 pza <b>REF ${fmt(pu(p))}</b>${tieneMayor(p) ? ` · mayor <b>REF ${fmt(pm(p))}</b>` : ''}</div>
                </div>
                <button type="button" class="btn primary etq-btn-sm" data-add="${p.id}">➕ Agregar</button>
            </div>`).join('');
        $res.querySelectorAll('[data-add]').forEach(btn => {
            const p = items.find(x => x.id === Number(btn.dataset.add));
            btn.addEventListener('click', () => { agregar(p); $q.focus(); });
        });
    }

    // Productos guardados antes de existir la ficha técnica: se piden al buscador por código.
    async function completarSpecs() {
        const faltan = lista.filter(p => !p.specs);
        for (const p of faltan) {
            try {
                const r = await fetch(BUSCAR_URL + '?q=' + encodeURIComponent(p.codigo.split('/')[0].trim()), { headers: { 'Accept': 'application/json' } });
                const data = await r.json();
                const hit = (data.resultados || []).find(x => x.id === p.id);
                p.specs = hit && hit.specs ? hit.specs : Object.fromEntries(SPECS.map(s => [s, '']));
            } catch (e) {
                p.specs = Object.fromEntries(SPECS.map(s => [s, '']));
            }
        }
        if (faltan.length) guardar();
    }

    function filaSpecs(p, i) {
        const s = p.specs || {};
        return `<tr class="etq-specs-row"><td colspan="5"><div class="etq-specs">${specsDe(tipoActual()).map(campo => `
            <label>${SPEC_LABEL[campo]}<input type="text" maxlength="40" value="${esc(s[campo] || '')}" data-spec="${i}" data-campo="${campo}"></label>`).join('')}
            <button type="button" class="btn secondary etq-btn-sm" data-releer="${i}" style="align-self:end;" title="Volver a leer la ficha técnica del nombre del producto">↻ Releer del nombre</button>
        </div></td></tr>`;
    }

    function render() {
        const tipo = tipoActual();
        const esPc = conSpecs(tipo);
        document.getElementById('etq-count').textContent = lista.length;
        document.getElementById('etq-cant-mayor-wrap').style.display = esPc ? 'none' : '';
        document.getElementById('etq-recargo-wrap').style.display = tipo === 'th_pc' || tipo === 'th_cel' ? '' : 'none';
        document.getElementById('etq-mvpc-promo-wrap').style.display = tipo === 'movistar_pc' ? '' : 'none';
        document.getElementById('etq-tipo-nota').textContent = 'Medida: ' + textoMedida(tipo);
        document.getElementById('etq-ancho-mm').value = medidaDe(tipo).ancho;
        document.getElementById('etq-alto-mm').value = medidaDe(tipo).alto;
        if (lista.length === 0) {
            $body.innerHTML = '<tr><td colspan="5"><div class="etq-empty" style="border:none;">La lista está vacía.</div></td></tr>';
        } else {
            $body.innerHTML = lista.map((p, i) => `
                <tr class="${p.id === ultimoAgregado ? 'etq-row-new' : ''}">
                    <td><div style="font-weight:600;">${esc(p.nombre)}</div><div style="font-size:.74rem; color:#64748b;">${esc(skuPrincipal(p.codigo))}</div></td>
                    <td style="text-align:right;">
                        <input type="text" class="etq-texto-u ${p.texto_unidad ? 'editado' : ''}" maxlength="${TEXTO_UNIDAD_MAX}" value="${esc(p.texto_unidad || '')}" placeholder="${TEXTO_UNIDAD}" data-texto="${i}"
                            title="Lo que dice la caja del primer precio (COMPRA 1 PZA). Escribe un número (2 → 2 PZAS) o un texto: PAR, DOCENA, CAJA…">
                        <input type="text" inputmode="decimal" class="etq-precio u ${manual(p.manual_unidad) !== null ? 'editado' : ''}" value="${enCampo(pu(p))}" data-precio="manual_unidad" data-i="${i}"
                            title="Precio del sistema: ${fmt(ceilPrecio(p.precio_unidad))}">
                    </td>
                    <td style="text-align:right;">
                        <label class="etq-pz-wrap ${p.piezas ? 'editado' : ''}" title="Piezas desde las que aplica el precio al mayor (vacío: ${cantGlobal()})">
                            <input type="number" class="etq-piezas" min="2" max="999" value="${p.piezas || ''}" placeholder="${cantGlobal()}" data-piezas="${i}"><span>+ PZAS</span>
                        </label>
                        <input type="text" inputmode="decimal" class="etq-precio m ${manual(p.manual_mayor) !== null ? 'editado' : ''}" value="${enCampo(pm(p))}" placeholder="—" data-precio="manual_mayor" data-i="${i}"
                            title="Precio del sistema: ${fmt(ceilPrecio(p.precio_mayor))}. Pon 0 para no mostrar precio al mayor.">
                        ${pm(p) > 0 && !tieneMayor(p) ? '<div class="etq-igual" title="Igual o mayor que 1 pza: la etiqueta lleva un solo precio. Escríbelo a mano si es el precio del paquete.">igual · un solo precio</div>' : ''}
                        ${esPaquete(p) ? `<div class="etq-igual" style="color:#7c3aed;" title="Es mayor que 1 pza: se toma como precio de las ${cantDe(p)} piezas juntas">paquete · ${fmt(porPieza(p))} c/u</div>` : ''}
                    </td>
                    <td style="text-align:center;"><input type="number" min="1" max="100" value="${p.copias}" data-copias="${i}"></td>
                    <td style="white-space:nowrap;">
                        ${editado(p) ? `<button type="button" class="etq-quitar etq-restablecer" title="Volver a los precios y piezas del sistema" data-restablecer="${i}">↺</button>` : ''}
                        <button type="button" class="etq-quitar" title="Quitar" data-quitar="${i}">✕</button>
                    </td>
                </tr>${esPc ? filaSpecs(p, i) : ''}`).join('');
            $body.querySelectorAll('[data-precio]').forEach(inp => inp.addEventListener('change', () => {
                const item = lista[Number(inp.dataset.i)];
                const sistema = ceilPrecio(inp.dataset.precio === 'manual_unidad' ? item.precio_unidad : item.precio_mayor);
                const v = manual(inp.value);
                item[inp.dataset.precio] = v === null || v === sistema ? null : v;
                ultimoAgregado = item.id;
                guardar();
            }));
            $body.querySelectorAll('[data-texto]').forEach(inp => inp.addEventListener('change', () => {
                const item = lista[Number(inp.dataset.texto)];
                const t = textoUnidadDe(inp.value);
                item.texto_unidad = t === TEXTO_UNIDAD ? null : t;
                ultimoAgregado = item.id;
                guardar();
            }));
            $body.querySelectorAll('[data-piezas]').forEach(inp => inp.addEventListener('change', () => {
                const item = lista[Number(inp.dataset.piezas)];
                const v = parseInt(inp.value, 10);
                item.piezas = v >= 2 ? Math.min(999, v) : null;
                ultimoAgregado = item.id;
                guardar();
            }));
            $body.querySelectorAll('[data-restablecer]').forEach(btn => btn.addEventListener('click', () => {
                const item = lista[Number(btn.dataset.restablecer)];
                item.manual_unidad = null;
                item.manual_mayor = null;
                item.piezas = null;
                item.texto_unidad = null;
                ultimoAgregado = item.id;
                guardar();
            }));
            $body.querySelectorAll('[data-releer]').forEach(btn => btn.addEventListener('click', () => {
                const item = lista[Number(btn.dataset.releer)];
                item.specs = null;
                ultimoAgregado = item.id;
                completarSpecs();
            }));
            $body.querySelectorAll('[data-spec]').forEach(inp => inp.addEventListener('input', () => {
                const item = lista[Number(inp.dataset.spec)];
                item.specs = item.specs || {};
                item.specs[inp.dataset.campo] = inp.value;
                ultimoAgregado = item.id;
                localStorage.setItem(STORAGE_KEY, JSON.stringify(lista));
                pintarFormItems();
                pintarPreview();
            }));
            $body.querySelectorAll('[data-copias]').forEach(inp => inp.addEventListener('change', () => {
                const v = Math.max(1, Math.min(100, parseInt(inp.value, 10) || 1));
                lista[Number(inp.dataset.copias)].copias = v;
                guardar();
            }));
            $body.querySelectorAll('[data-quitar]').forEach(btn => btn.addEventListener('click', () => {
                lista.splice(Number(btn.dataset.quitar), 1);
                guardar();
            }));
        }

        const total = Math.min(MAX, lista.reduce((s, p) => s + (p.copias || 1), 0));
        document.getElementById('etq-total-etiquetas').textContent = total;
        document.getElementById('etq-total-hojas').textContent = Math.ceil(total / porHojaDe(tipo));
        document.getElementById('etq-generar').disabled = lista.length === 0;

        pintarFormItems();
        pintarPreview();
    }

    function pintarFormItems() {
        const esPc = conSpecs(tipoActual());
        document.getElementById('etq-form-items').innerHTML = lista.map((p, i) =>
            `<input type="hidden" name="items[${i}][id]" value="${p.id}"><input type="hidden" name="items[${i}][copias]" value="${p.copias}">`
            + (manual(p.manual_unidad) !== null ? `<input type="hidden" name="items[${i}][precio_unidad]" value="${manual(p.manual_unidad)}">` : '')
            + (manual(p.manual_mayor) !== null ? `<input type="hidden" name="items[${i}][precio_mayor]" value="${manual(p.manual_mayor)}">` : '')
            + `<input type="hidden" name="items[${i}][cantidad_mayor]" value="${cantDe(p)}">`
            + (p.texto_unidad ? `<input type="hidden" name="items[${i}][texto_unidad]" value="${esc(p.texto_unidad)}">` : '')
            + (esPc && p.specs ? SPECS.map(c => `<input type="hidden" name="items[${i}][specs][${c}]" value="${esc(p.specs[c] || '')}">`).join('') : '')
        ).join('');
    }

    const HEADER_LOCURA = @json(asset('img/etiquetas/locura_header.png'));
    function previewLocura(p) {
        return `
            <div class="etq-lz" style="${tamanoPreview('locura')}">
                <img class="etq-lz-header" src="${HEADER_LOCURA}" alt="Precios de locura">
                <div class="etq-lz-der">
                    <div class="etq-lz-nombre">${esc(p.nombre)}</div>
                    <span class="etq-lz-pill">PRECIO</span>
                    <div class="etq-lz-precio"><small>REF</small><strong>${sup(fmt(pu(p)))}</strong></div>
                    ${tieneMayor(p) ? `<div class="etq-lz-mayor">${textoMayor(p)}: REF ${fmt(pm(p))}${esPaquete(p) ? '' : ' C/U'}</div>` : ''}
                    <div class="etq-lz-cod">Cód. ${esc(skuPrincipal(p.codigo))}</div>
                    <div class="etq-lz-web">${esc(WEB)} · ${FECHA}</div>
                </div>
            </div>`;
    }

    function previewPc(p) {
        const s = p.specs || {};
        const marca = (s.marca || '').trim() || (p.nombre.split(' ')[0] || '').toUpperCase();
        const entero = Math.round(pu(p));
        const lleno = c => (s[c] || '').trim() !== '';
        const izq = ['modelo', 'procesador', 'grafica', 'pantalla'].filter(lleno);
        const der3 = ['ram', 'almacenamiento', 'sistema'].filter(lleno);
        const spec = c => c ? `<div class="etq-pc-spec"><i>${SPEC_ICONO[c]}</i><span>${(c === 'sistema' && osHtml(p, false)) || esc(s[c])}</span></div>` : '<div></div>';
        let specs = '';
        for (let f = 0; f < Math.max(izq.length, der3.length); f++) specs += spec(izq[f]) + spec(der3[f]);
        const lk = logoKey(p);
        return `
            <div class="etq-pc" style="${tamanoPreview('pc')}">
                <div class="etq-pc-izq">
                    <div class="etq-pc-caja"><img src="${LOGO}" alt="" data-logo><b>PRECIO</b><b>REGULAR</b></div>
                    <div class="etq-pc-pill"><small>REF</small><strong>${entero > 0 ? '$' + entero.toLocaleString('en-US') : '—'}</strong></div>
                    <div class="etq-pc-pie">Precios en REF<br><span style="font-weight:500;">${FECHA}</span></div>
                </div>
                <div class="etq-pc-der">
                    ${lk ? `<img src="${LOGOS[lk]}" alt="${esc(marca)}" style="height:${['dell', 'apple', 'victus', 'hp', 'xiaomi', 'poco', 'msi'].includes(lk) ? 30 : 24}px; max-width:120px; object-fit:contain; align-self:center;">` : `<div class="etq-pc-marca" style="text-align:center;">${esc(marca)}</div>`}
                    <div class="etq-pc-cod">COD: ${esc(skuPrincipal(p.codigo))}</div>
                    <div class="etq-pc-grid">${specs || '<span style="font-size:10px; color:#94a3b8;">Completa la ficha técnica en la lista.</span>'}</div>
                    <div class="etq-pc-web">${esc(WEB)}</div>
                </div>
            </div>`;
    }

    // Tecno House: mismas posiciones (mm) que el PDF, en % de la medida base del tipo.
    function thCaja(base, l, t, w, h, clase, css, inner) {
        return `<div class="${clase}" style="left:${l / base.ancho * 100}%; top:${t / base.alto * 100}%; width:${w / base.ancho * 100}%; height:${h / base.alto * 100}%; ${css || ''}">${inner || ''}</div>`;
    }
    const thFs = (base, pt) => `${(pt * 0.3528 / base.ancho * 100).toFixed(2)}cqw`;
    const thLogo = (base, top, alto) => `<img src="${LOGO_TH}" alt="Tecno House" data-logo style="left:50%; transform:translateX(-50%); top:${top / base.alto * 100}%; height:${alto / base.alto * 100}%;">`;
    const thLema = (base, top, pt) => thCaja(base, 0, top, base.ancho, pt * 0.3528 * 1.3, 'lema', `font-size:${thFs(base, pt)};`, '¡Tecnología <em>a tu alcance!</em>');
    const recargo = () => Math.max(0, parseFloat(document.getElementById('etq-recargo').value) || 0);
    const dolar = n => n > 0 ? sup('$' + fmt(n)) : '—';

    function previewTh(p, tipo) {
        const base = MEDIDAS_DEFECTO[tipo];
        const s = p.specs || {};
        const esCel = tipo === 'th_cel';
        const v = c => (s[c] || '').trim();
        const marca = v('marca');
        const lk = logoKey(p);
        let modelo = v('modelo');
        if (lk && marca && lk === marca.toLowerCase() && modelo.toUpperCase().startsWith(marca.toUpperCase() + ' ')) modelo = modelo.slice(marca.length + 1);
        const ram = v('ram').replace(/\s+RAM$/i, '');
        const alm = v('almacenamiento');
        const memoria = [ram ? `<b>Ram:</b> ${esc(ram)}` : '', alm ? `<b>${esCel ? 'Almacenamiento' : 'Disco'}:</b> ${esc(alm)}` : ''].filter(Boolean).join('&nbsp;&nbsp; ');
        const fila = (icono, etiqueta, valor) => valor ? { icono, html: etiqueta ? `<b>${etiqueta}:</b> ${esc(valor)}` : valor } : null;
        const filaOs = icono => osHtml(p, true) ? { icono, html: osHtml(p, true) } : fila(icono, 'OS', v('sistema'));
        let filas = (esCel
            ? [fila('celular', 'Modelo', modelo), fila('pantalla', 'Pantalla', v('pantalla').replace(/^pantalla\s+/i, '')), memoria ? { icono: 'ram', html: memoria } : null,
               fila('chip', 'Procesador', v('procesador')), fila('camara', 'Cámara', v('camara')), fila('bateria', 'Batería', v('bateria')), filaOs('sistema')]
            : [fila('laptop', 'Modelo', modelo), fila('chip', 'Procesador', v('procesador')), fila('grafica', 'Gráfica', v('grafica')),
               fila('pantalla', 'Pantalla', v('pantalla').replace(/^pantalla\s+/i, '')), memoria ? { icono: 'ram', html: memoria } : null, filaOs(/windows/i.test(v('sistema')) ? 'windows' : 'sistema')]
        ).filter(Boolean).slice(0, 6);
        if (!filas.length) filas = [{ icono: esCel ? 'celular' : 'laptop', html: esc(p.nombre) }];
        const promo = pu(p);
        const regular = ceilPrecio(pu(p) * (1 + recargo() / 100));
        const filaH = Math.min(6.9, (38.7 - 4.4) / filas.length);
        const icoPct = Math.min(6.4, filaH - 0.3) / base.ancho * 100;
        const filasHtml = filas.map(f => `<div class="fila" style="height:${filaH / 38.7 * 100}%;"><img src="${ICONO_TH(f.icono)}" alt="" style="width:${icoPct}cqw; height:${icoPct}cqw;"><span style="padding-left:1.8cqw;">${f.html}</span></div>`).join('');
        const marcaHtml = lk ? `<img src="${LOGOS[lk]}" alt="${esc(marca)}">` : (marca ? `<span style="font-size:${thFs(base, 10)};">${esc(marca.toUpperCase())}</span>` : '');
        return `
            <div class="etq-th" style="${tamanoPreview(tipo)}">
                ${thLogo(base, 3.4, 8)}
                ${thCaja(base, 10.6, 13.7, 23.6, 7.9, 'cab', `font-size:${thFs(base, 9)};`, 'PROMO<em>EN DIVISA</em>')}
                ${thCaja(base, 8.8, 21.6, 26.9, 10, 'blanco precio', `font-size:${thFs(base, promo >= 1000 ? 18 : 22)};`, `<small style="font-size:${thFs(base, 4.6)};">REF</small>${dolar(promo)}`)}
                ${thCaja(base, 40.3, 16.7, 19.2, 6.7, 'cab', `font-size:${thFs(base, 7)};`, 'PRECIO<em>REGULAR</em>')}
                ${thCaja(base, 38.4, 23.4, 20.5, 7.9, 'blanco precio', `font-size:${thFs(base, regular >= 1000 ? 13 : 16)};`, `<small style="font-size:${thFs(base, 4.6)};">REF</small>${dolar(regular)}`)}
                ${marcaHtml ? thCaja(base, 64.4, 23.8, 19.8, 7, 'blanco marca', 'color:#0b1f4d;', marcaHtml) : ''}
                ${thCaja(base, 8.2, 35, 76, 38.7, 'blanco filas', `font-size:${thFs(base, filas.length > 5 ? 8 : 9)}; border-radius:10px; overflow:visible; padding:0 2.5cqw 0 0;`, filasHtml)}
                ${thLema(base, 74.9, 10.5)}
                ${thCaja(base, 0, 79.4, base.ancho, 2.4, 'lema', `font-size:${thFs(base, 4.6)}; color:#bae6fd;`, 'COD: ' + esc(skuPrincipal(p.codigo)))}
            </div>`;
    }

    function previewMovistar(p) {
        const base = MEDIDAS_DEFECTO.movistar;
        const nomPt = p.nombre.length <= 22 ? 11 : (p.nombre.length <= 40 ? 9 : 7.5);
        return `
            <div class="etq-mv" style="${tamanoPreview('movistar')}">
                <div style="left:22%; top:5%; width:56%; height:12%; display:flex; align-items:center; justify-content:center; color:#fff; font-weight:800; font-size:${thFs(base, 11)}; letter-spacing:.02em;">
                    <span style="display:inline-flex; align-items:center; gap:0.4em;"><span style="color:#7dd3fc; font-size:1.15em;">〰</span>movistar</span>
                </div>
                ${thCaja(base, 5, 14, 80, 40, 'card', '', '')}
                ${thCaja(base, 9, 16.5, 38, 5, 'disp', `font-size:${thFs(base, 7)};`, 'DISPONIBLE CON')}
                ${thCaja(base, 52, 16.2, 28, 5.5, '', `display:flex;align-items:center;gap:4px;font-size:${thFs(base, 9)};font-weight:800;`,
                    `<span style="background:#ffd600;color:#111;border-radius:6px;padding:0 6px;font-size:${thFs(base, 12)};">C</span><span>cashea</span>`)}
                ${thCaja(base, 8.5, 23.5, 73, 9.5, 'prod', `font-size:${thFs(base, nomPt)};`, esc(p.nombre))}
                ${thCaja(base, 16, 35.5, 58, 12.5, 'precio', `font-size:${thFs(base, 22)};`, `<small style="font-size:${thFs(base, 6.5)};">REF</small>${sup(fmt(pu(p)))}`)}
                ${thCaja(base, 62, 33.2, 18, 5.2, 'oferta', `font-size:${thFs(base, 7)};`, 'OFERTA')}
                ${thCaja(base, 0, 55.2, base.ancho, 3.2, 'pie', `font-size:${thFs(base, 4.2)};`, 'Movistar - Todos los derechos reservados.')}
            </div>`;
    }

    function previewMovistarPc(p) {
        const base = MEDIDAS_DEFECTO.movistar_pc;
        const s = p.specs || {};
        const v = c => (s[c] || '').trim();
        const marca = v('marca');
        const lk = logoKey(p);
        let modelo = v('modelo');
        if (lk && marca && lk === marca.toLowerCase() && modelo.toUpperCase().startsWith(marca.toUpperCase() + ' ')) modelo = modelo.slice(marca.length + 1);
        const ram = v('ram').replace(/\s+RAM$/i, '');
        const alm = v('almacenamiento');
        const memoria = [ram ? `<b>Ram:</b> ${esc(ram)}` : '', alm ? `<b>Disco:</b> ${esc(alm)}` : ''].filter(Boolean).join('&nbsp;&nbsp; ');
        const pantalla = v('pantalla').replace(/^pantalla\s+/i, '') || v('grafica');
        const fila = (icono, etiqueta, valor) => valor ? { icono, html: etiqueta ? `<b>${etiqueta}:</b> ${esc(valor)}` : valor } : null;
        const filaOs = () => osHtml(p, true) ? { icono: /windows/i.test(v('sistema')) ? 'windows' : 'sistema', html: osHtml(p, true) } : fila(/windows/i.test(v('sistema')) ? 'windows' : 'sistema', 'OS', v('sistema'));
        let filas = [
            fila('laptop', 'Modelo', modelo),
            fila('chip', 'Procesador', v('procesador')),
            fila('pantalla', 'Pantalla', pantalla),
            memoria ? { icono: 'ram', html: memoria } : null,
            filaOs(),
        ].filter(Boolean).slice(0, 6);
        if (!filas.length) filas = [{ icono: 'laptop', html: esc(p.nombre) }];
        const panH = 38.9;
        const filaH = Math.min(7.2, (panH - 3.5) / filas.length);
        const icoPct = Math.min(6.2, filaH - 0.4) / base.ancho * 100;
        const filasHtml = filas.map(f => `<div class="fila" style="height:${filaH / panH * 100}%;"><img src="${ICONO_TH(f.icono)}" alt="" style="width:${icoPct}cqw; height:${icoPct}cqw;"><span style="padding-left:1.6cqw;">${f.html}</span></div>`).join('');
        const regular = pu(p);
        const promo = ceilPrecio(pu(p) * 0.75);
        const marcaHtml = lk ? `<img src="${LOGOS[lk]}" alt="${esc(marca)}">` : (marca ? `<span style="font-size:${thFs(base, 9)};">${esc(marca.toUpperCase())}</span>` : '');
        return `
            <div class="etq-mvpc" style="${tamanoPreview('movistar_pc')}">
                ${thCaja(base, 7.17, 27.25, 31.46, 7.44, 'precio', `font-size:${thFs(base, promo >= 1000 ? 15 : 18)}; background:transparent;`, dolar(promo))}
                ${thCaja(base, 39.71, 27.88, 26.8, 6.1, 'precio', `font-size:${thFs(base, regular >= 1000 ? 12 : 14)}; background:transparent;`, dolar(regular))}
                ${marcaHtml ? thCaja(base, 68, 27.25, 17.8, 7.44, 'blanco marca', 'color:#0b1f4d;', marcaHtml) : ''}
                ${thCaja(base, 8.78, 36.75, 75.21, 38.9, 'blanco filas', `font-size:${thFs(base, filas.length > 5 ? 8 : 9)}; border-radius:12px; overflow:visible; padding:0 2cqw 0 1cqw;`, filasHtml)}
            </div>`;
    }

    function previewThClasica(p) {
        const base = MEDIDAS_DEFECTO.th_clasica;
        const cant = cantDe(p);
        const unidad = pu(p);
        const mayor = pm(p);
        const ahorro = textoAhorro(p);
        const nomPt = p.nombre.length <= 26 ? 10 : (p.nombre.length <= 52 ? 8.5 : 7);
        let precios;
        if (tieneMayor(p)) {
            const colW = (64 - 2.4) / 2;
            precios = [[3, esc(textoUnidad(p)), sup(fmt(unidad)), '#0b1f4d'], [3 + colW + 2.4, textoMayor(p), sup(fmt(mayor)), '#7e22ce']].map(([x, txt, valor, color], i) =>
                thCaja(base, x + 2.5, 22.2, colW - 5, 7.6, 'cab', `font-size:${thFs(base, 7.5)};`, `COMPRA<em>${txt}</em>`)
                + thCaja(base, x, 29.8, colW, 14.8, 'blanco precio', `font-size:${thFs(base, 18)}; color:${color};`, `<small style="font-size:${thFs(base, 4.6)};">REF</small>${valor}`
                    + (i === 1 && ahorro ? `<i style="position:absolute; bottom:6%; left:0; width:100%; text-align:center; font-style:normal; font-size:${thFs(base, 4.8)}; color:#c026d3; white-space:nowrap;">${ahorro}</i>` : ''))
            ).join('');
        } else {
            const conTexto = textoPrecio(p) !== 'PRECIO';
            precios = thCaja(base, conTexto ? 15 : 22, 22.8, conTexto ? 40 : 26, 6, 'cab', `font-size:${thFs(base, conTexto ? 7.5 : 9)}; letter-spacing:${conTexto ? '.02em' : '.12em'};`, esc(textoPrecio(p)))
                + thCaja(base, 13, 28.8, 44, 15.8, 'blanco precio', `font-size:${thFs(base, 26)};`, `<small style="font-size:${thFs(base, 4.6)};">REF</small>${sup(fmt(unidad))}`);
        }
        return `
            <div class="etq-th" style="${tamanoPreview('th_clasica')}">
                ${thLogo(base, 2.2, 5.4)}
                ${thCaja(base, 3, 8.8, 64, 11.6, 'blanco nombre', `font-size:${thFs(base, nomPt)};`, `<small style="position:absolute; left:3%; top:5%; font-size:${thFs(base, 4.4)}; color:#64748b; text-transform:none;">Cód. ${esc(skuPrincipal(p.codigo))}</small>${esc(p.nombre)}`)}
                ${precios}
                ${thLema(base, 45.8, 7)}
            </div>`;
    }

    const TEMA_KEY = 'etiquetas_tema_v1';
    const GORROS = {
        halloween: @json(asset('img/temporada/sombrero_bruja.png')),
        navidad: @json(asset('img/temporada/gorro_navidad.png')),
    };
    const GORRO_RATIO = 800 / 560;
    const temaActual = () => (document.querySelector('input[name="tema"]:checked') || {}).value || 'ninguno';

    // Gorro sobre el círculo del logo, con la misma regla que el PDF (ala al 30 % del círculo).
    function aplicarTema(cont) {
        const tema = temaActual();
        cont.dataset.tema = tema;
        const logo = cont.querySelector('[data-logo]');
        if (!GORROS[tema] || !logo) return;
        const poner = () => {
            const rc = cont.getBoundingClientRect();
            const rl = logo.getBoundingClientRect();
            const d = rl.height;
            const gw = d * 0.85;
            const g = document.createElement('img');
            g.src = GORROS[tema];
            g.alt = '';
            g.className = 'etq-gorro';
            g.style.cssText = `width:${gw}px; left:${rl.left - rc.left + (d - gw) / 2 + d * 0.06}px; top:${rl.top - rc.top + d * 0.30 - gw / GORRO_RATIO * 0.84}px;`;
            cont.appendChild(g);
        };
        if (logo.complete && logo.naturalHeight) poner(); else logo.addEventListener('load', poner, { once: true });
    }

    function pintarPreview() {
        pintarPreviewTipo();
        aplicarTema(document.getElementById('etq-preview'));
    }

    function pintarPreviewTipo() {
        const cont = document.getElementById('etq-preview');
        const p = lista.find(x => x.id === ultimoAgregado) || lista[lista.length - 1];
        if (!p) {
            cont.innerHTML = '<div class="etq-empty">Agrega un producto para ver cómo queda la ficha.</div>';
            return;
        }
        const tipo = tipoActual();
        if (tipo === 'locura') { cont.innerHTML = previewLocura(p); return; }
        if (tipo === 'pc') { cont.innerHTML = previewPc(p); return; }
        if (tipo === 'th_pc' || tipo === 'th_cel') { cont.innerHTML = previewTh(p, tipo); return; }
        if (tipo === 'th_clasica') { cont.innerHTML = previewThClasica(p); return; }
        if (tipo === 'movistar') { cont.innerHTML = previewMovistar(p); return; }
        if (tipo === 'movistar_pc') { cont.innerHTML = previewMovistarPc(p); return; }
        const cant = cantDe(p);
        const unidad = pu(p);
        const mayor = pm(p);
        const ahorro = textoAhorro(p);
        const precios = tieneMayor(p)
            ? `<div class="etq-card-box"><div class="h">COMPRA<br><em>${esc(textoUnidad(p))}</em></div><div class="p"><small>REF</small><strong>${sup(fmt(unidad))}</strong></div></div>
               <div class="etq-card-box mayor"><div class="h">COMPRA<br><em>${textoMayor(p)}</em></div><div class="p"><small>REF</small><strong>${sup(fmt(mayor))}</strong></div>${ahorro ? `<div class="ahorro">${ahorro}</div>` : ''}</div>`
            : `<div class="etq-card-box"><div class="h" style="letter-spacing:${textoPrecio(p) === 'PRECIO' ? '.12em' : '.03em'};">${esc(textoPrecio(p))}</div><div class="p"><small>REF</small><strong>${sup(fmt(unidad))}</strong></div></div>`;
        cont.innerHTML = `
            <div class="etq-card" style="${tamanoPreview('clasica')}">
                <div class="etq-card-top">
                    <img class="etq-card-logo" src="${LOGO}" alt="" data-logo>
                    <div class="etq-card-name"><small>PRODUCTO</small><b style="font-size:${p.nombre.length <= 26 ? 15 : (p.nombre.length <= 46 ? 13 : (p.nombre.length <= 75 ? 11 : 9.5))}px;">${esc(p.nombre)}</b></div>
                </div>
                <div class="etq-card-prices">${precios}</div>
                <div class="etq-card-foot"><span>Cód. ${esc(skuPrincipal(p.codigo))}</span><span>Precios en REF · {{ now()->format('d/m/Y') }}</span></div>
            </div>`;
    }

    window.etqVaciar = function () {
        if (lista.length && confirm('¿Vaciar toda la lista de etiquetas?')) {
            lista = [];
            ultimoAgregado = null;
            guardar();
        }
    };

    $q.addEventListener('keydown', e => {
        if (e.key === 'Enter') {
            e.preventDefault();
            clearTimeout(debounce);
            const q = $q.value.trim();
            if (q) buscar(q, true);
        }
    });
    $q.addEventListener('input', () => {
        clearTimeout(debounce);
        const q = $q.value.trim();
        debounce = setTimeout(() => buscar(q, false), 350);
    });
    document.getElementById('etq-cant-mayor').addEventListener('input', render);
    const temaGuardado = localStorage.getItem(TEMA_KEY);
    if (temaGuardado) {
        const radio = document.querySelector(`input[name="tema"][value="${temaGuardado}"]`);
        if (radio) radio.checked = true;
    }
    document.querySelectorAll('input[name="tema"]').forEach(r => r.addEventListener('change', () => {
        localStorage.setItem(TEMA_KEY, temaActual());
        pintarPreview();
    }));
    const $recargo = document.getElementById('etq-recargo');
    if (localStorage.getItem(RECARGO_KEY) !== null) $recargo.value = localStorage.getItem(RECARGO_KEY);
    $recargo.addEventListener('input', () => {
        localStorage.setItem(RECARGO_KEY, $recargo.value);
        pintarPreview();
    });
    document.querySelectorAll('input[name="tipo"]').forEach(r => r.addEventListener('change', () => {
        localStorage.setItem(TIPO_KEY, tipoActual());
        if (tipoActual() !== 'clasica' && tipoActual() !== 'th_clasica') completarSpecs();
        render();
    }));

    pintarConfig();
    render();
    if (tipoActual() !== 'clasica' && tipoActual() !== 'th_clasica') completarSpecs();
})();
</script>
@endpush
