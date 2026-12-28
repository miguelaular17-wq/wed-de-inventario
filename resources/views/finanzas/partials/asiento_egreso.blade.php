{{-- Asiento del egreso: la primera fila es el haber (la plata que salió del banco) y debajo van los debe. $sufijo distingue el modal nuevo ('') del de editar ('_edit'). --}}
<div id="container_asiento{{ $sufijo }}" class="fa-asiento-modal" style="display: none;" onclick="if (event.target === this) faCerrarAsiento('{{ $sufijo }}')">
    <input type="hidden" name="asiento_activo" id="asiento_activo{{ $sufijo }}" value="0">
    <div class="fa-asiento-box" onclick="event.stopPropagation()">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; margin-bottom:10px;">
            <div>
                <h4 style="margin: 0; font-size: 1rem; color: #b45309;">Asiento contable</h4>
                <p style="margin: 4px 0 0; font-size: 0.78rem; color: #92400e;">La primera fila es el haber: el banco y la plata que salió. Abajo anota el debe, con su sede, tipo de gasto y monto.</p>
            </div>
            <button type="button" onclick="faCerrarAsiento('{{ $sufijo }}')" style="background:none; border:none; font-size:1.3rem; cursor:pointer; color:#92400e;">&times;</button>
        </div>

        <div style="overflow-x:auto;">
            <table class="fa-asiento-tabla">
                <thead>
                    <tr>
                        <th>Descripción</th>
                        <th>Tipo de gasto</th>
                        <th>Debe</th>
                        <th>Haber</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="fa-fila-haber">
                        <td>
                            <div class="fa-debe-cuenta-lbl" style="font-weight:700; color:#0f172a;">Banco</div>
                            <input type="hidden" class="fa-debe-cuenta" tabindex="-1">
                            <input type="hidden" class="fa-debe-detalle" tabindex="-1">
                        </td>
                        <td></td>
                        <td></td>
                        <td>
                            <div class="fa-debe-monto" title="Monto que salió del banco"></div>
                        </td>
                        <td></td>
                    </tr>
                </tbody>
                <tbody id="haberes_asiento{{ $sufijo }}"></tbody>
            </table>
        </div>

        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-top:10px; flex-wrap:wrap;">
            <div style="display:flex; gap:8px;">
                <button type="button" onclick="faAgregarHaber('{{ $sufijo }}')" style="padding: 6px 12px; background: #f59e0b; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 0.85rem;">+ Añadir debe</button>
                <button type="button" onclick="faPartesIguales('{{ $sufijo }}')" style="padding: 6px 10px; background: white; color: #b45309; border: 1px solid #fcd34d; border-radius: 4px; cursor: pointer; font-size: 0.8rem;">Partes iguales</button>
            </div>
            <div id="estado_asiento{{ $sufijo }}" style="font-weight: 700; font-size: 0.85rem;"></div>
        </div>
        <div style="display:flex; justify-content:flex-end; margin-top:12px;">
            <button type="button" onclick="faListoAsiento('{{ $sufijo }}')" style="padding: 8px 16px; background: #b45309; color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: 600;">Listo</button>
        </div>
    </div>
</div>
<style>
    .fa-asiento-modal {
        position: fixed;
        inset: 0;
        z-index: 1400;
        background: rgba(15, 23, 42, .45);
        align-items: center;
        justify-content: center;
        padding: 16px;
    }
    .fa-asiento-box {
        width: min(920px, 96vw);
        max-height: 90vh;
        overflow: auto;
        background: #fffbeb;
        border: 1px solid #fde68a;
        border-radius: 12px;
        padding: 16px 18px;
        box-shadow: 0 18px 40px rgba(15, 23, 42, .18);
    }
    .fa-asiento-tabla {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.84rem;
        background: #fff;
    }
    .fa-asiento-tabla th {
        text-align: left;
        padding: 7px 8px;
        color: #92400e;
        border-bottom: 1px solid #fde68a;
        font-size: 0.75rem;
        letter-spacing: .03em;
        text-transform: uppercase;
    }
    .fa-asiento-tabla td {
        padding: 6px 8px;
        border-bottom: 1px solid #fef3c7;
        vertical-align: top;
    }
    .fa-asiento-tabla input:not([type="checkbox"]),
    .fa-asiento-tabla select {
        width: 100%;
        min-width: 0;
        padding: 6px;
        border: 1px solid #e7d3a1;
        border-radius: 4px;
        font: inherit;
        background: #fff;
        box-sizing: border-box;
    }
    .fa-asiento-tabla input[type="checkbox"] {
        width: auto;
        margin: 0;
    }
    .fa-asiento-tabla .fa-haber-monto {
        text-align: right;
        width: 110px;
    }
    .fa-asiento-tabla .fa-debe-monto {
        text-align: right;
        font-weight: 700;
        color: #0f172a;
        padding: 6px 2px;
    }
    .fa-fila-haber td { background: #fff7ed; }
    .fa-haber-extra td { background: #fffdf6; padding-top: 0; }
</style>
