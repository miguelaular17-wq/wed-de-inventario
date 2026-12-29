<style>
    #cxpCond fieldset { border:1px solid #e2e8f0; border-radius:8px; margin:0 0 12px; padding:10px 14px 12px; }
    #cxpCond legend { font-weight:600; font-size:.92rem; padding:0 6px; }
    #cxpCond .opc { display:flex; gap:18px; }
    #cxpCond .opc label { display:flex; align-items:center; gap:6px; cursor:pointer; font-weight:500; margin:0; }
    #cxpCond .opc input { width:auto; margin:0; }
    #cxpCond .campos { display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:10px; margin-top:10px; }
    #cxpCond .campos[hidden] { display:none; }
    #cxpCond .campos label { display:block; font-size:.85rem; font-weight:500; }
    #cxpCond .campos input { display:block; width:100%; box-sizing:border-box; margin-top:4px; padding:7px 10px; border:1px solid #cbd5e1; border-radius:6px; }
    #cxpCond .btn-s { padding:8px 16px; background:#f1f5f9; color:#475569; border:1px solid #cbd5e1; border-radius:6px; cursor:pointer; }
</style>
<div id="cxpCond" class="modal-overlay" style="display:none; z-index:1220;">
    <div class="panel modal-box" role="dialog" aria-modal="true" aria-labelledby="cxpCondTitulo" style="width:95%; max-width:540px; position:relative; padding:18px 22px; border-radius:12px; max-height:95vh; overflow-y:auto;">
        <button type="button" class="modal-close" data-cerrar aria-label="Cerrar" style="position:absolute; right:15px; top:15px; background:none; border:none; font-size:20px; cursor:pointer;">&times;</button>
        <h3 id="cxpCondTitulo" style="margin:0 0 6px; font-size:1.15rem; color:#9a3412;"></h3>
        <p id="cxpCondInfo" style="margin:0 0 12px; color:#64748b; font-size:.9rem;"></p>
        <form method="POST" id="cxpCondForm">
            @csrf
            <fieldset>
                <legend>¿Tiene algún descuento?</legend>
                <div class="opc">
                    <label><input type="radio" name="tiene_descuento" value="1" required> Sí</label>
                    <label><input type="radio" name="tiene_descuento" value="0"> No</label>
                </div>
                <div class="campos" id="cxpCondDesc" hidden>
                    <label>Monto del descuento<input type="number" name="descuento" min="0.01" step="0.01" placeholder="0.00"></label>
                    <label>o porcentaje (%)<input type="number" id="cxpCondPct" min="0" max="99.99" step="any" placeholder="0"></label>
                    <label style="grid-column:1 / -1;">Motivo del descuento<input type="text" name="descuento_motivo" maxlength="255" placeholder="Ej. pronto pago"></label>
                </div>
            </fieldset>
            <fieldset>
                <legend>¿Hay una fecha para el pago?</legend>
                <div class="opc">
                    <label><input type="radio" name="tiene_fecha" value="1" required> Sí</label>
                    <label><input type="radio" name="tiene_fecha" value="0"> No</label>
                </div>
                <div class="campos" id="cxpCondFecha" hidden>
                    <label>Fecha de pago<input type="date" name="fecha_pago"></label>
                </div>
            </fieldset>
            <div style="display:flex; justify-content:space-between; padding:10px 14px; background:#fff7ed; border-radius:8px; color:#9a3412;">
                <span>Monto a pagar</span><strong id="cxpCondTotal"></strong>
            </div>
            <p id="cxpCondError" role="alert" style="color:#b91c1c; font-size:.85rem; margin:8px 0 0;" hidden>El descuento debe ser menor que el saldo.</p>
            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:16px; flex-wrap:wrap;">
                <button type="submit" form="cxpCondDevolver" id="cxpCondDevolverBtn" class="btn-s" style="margin-right:auto; color:#b91c1c;">Devolver a tránsito</button>
                <button type="button" class="btn-s" data-cerrar>Cancelar</button>
                <button type="submit" id="cxpCondOk" style="padding:8px 16px; background:#9a3412; color:#fff; border:none; border-radius:6px; cursor:pointer;"></button>
            </div>
        </form>
        <form method="POST" id="cxpCondDevolver" onsubmit="return confirm('¿Devolver esta factura a Cuentas en tránsito? Se quitarán el descuento y la fecha de pago.');">@csrf</form>
    </div>
</div>
@push('scripts')
<script>
(function () {
    const $ = id => document.getElementById(id);
    const modal = $('cxpCond'), form = $('cxpCondForm'), pct = $('cxpCondPct');
    const el = form.elements;
    let d = {};
    const r2 = v => Math.round(v * 100) / 100;
    const dinero = v => (d.sim || '$') + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const cerrar = () => modal.style.display = 'none';

    function grupo(id, on) {
        $(id).hidden = !on;
        $(id).querySelectorAll('input').forEach(i => { i.disabled = !on; i.required = on && i !== pct; });
    }
    function pintar() {
        const conD = el.tiene_descuento.value === '1';
        grupo('cxpCondDesc', conD);
        grupo('cxpCondFecha', el.tiene_fecha.value === '1');
        const desc = conD ? r2(Number(el.descuento.value) || 0) : 0;
        const malo = desc > 0 && r2(d.base - desc) <= 0.01;
        $('cxpCondTotal').textContent = dinero(Math.max(0, d.base - desc));
        $('cxpCondError').hidden = !malo;
        $('cxpCondOk').disabled = malo;
    }
    window.abrirCondicionesCxp = function (datos) {
        d = datos;
        form.reset();
        form.action = d.url;
        $('cxpCondTitulo').textContent = d.titulo;
        $('cxpCondInfo').textContent = d.info + ' · Saldo ' + dinero(d.base);
        $('cxpCondOk').textContent = d.boton;
        $('cxpCondDevolverBtn').style.display = d.devolver ? '' : 'none';
        $('cxpCondDevolver').action = d.devolver || '';
        if (d.editar) {
            el.tiene_descuento.value = d.descuento > 0 ? '1' : '0';
            el.tiene_fecha.value = d.fecha ? '1' : '0';
            el.descuento.value = d.descuento > 0 ? d.descuento : '';
            el.descuento_motivo.value = d.motivo || '';
            el.fecha_pago.value = d.fecha || '';
            pct.value = d.descuento > 0 && d.base > 0 ? r2(d.descuento / d.base * 100) : '';
        }
        pintar();
        modal.style.display = 'flex';
    };
    pct.addEventListener('input', () => el.descuento.value = pct.value === '' ? '' : r2(d.base * Number(pct.value) / 100).toFixed(2));
    el.descuento.addEventListener('input', () => pct.value = el.descuento.value === '' || !d.base ? '' : r2(Number(el.descuento.value) / d.base * 100));
    form.addEventListener('input', pintar);
    form.addEventListener('change', pintar);
    form.addEventListener('submit', () => $('cxpCondOk').disabled = true);
    modal.addEventListener('click', e => { if (e.target === modal || e.target.closest('[data-cerrar]')) cerrar(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') cerrar(); });
})();
</script>
@endpush
