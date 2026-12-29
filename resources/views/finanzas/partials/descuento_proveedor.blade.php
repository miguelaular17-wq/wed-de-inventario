@php
    $dpInp = 'width:100%; box-sizing:border-box; padding:6px 8px; border:1px solid #a7f3d0; border-radius:6px; background:#fff; font-size:0.85rem; color:#0f172a;';
    $dpLbl = 'display:block; margin:0 0 3px; font-size:0.78rem; font-weight:600; color:#065f46;';
@endphp
<div id="dp_box{{ $sufijo }}" style="display:none; margin-top:8px; padding:10px 12px; background:#ecfdf5; border:1px solid #a7f3d0; border-radius:8px;">
    <input type="hidden" name="dp_form" value="1">
    <label style="display:flex; align-items:center; gap:8px; margin:0; cursor:pointer; font-weight:600; font-size:0.88rem; color:#065f46;">
        <input type="checkbox" id="dp_activo{{ $sufijo }}" name="dp_activo" value="1" onchange="dpSync('{{ $sufijo }}', true)" style="width:16px; height:16px; margin:0; accent-color:#059669;">
        Este pago tiene descuento
    </label>
    <div id="dp_campos{{ $sufijo }}" style="display:none; margin-top:10px;">
        <div style="margin-bottom:8px;">
            <label for="dp_motivo{{ $sufijo }}" style="{{ $dpLbl }}">¿Por qué se aplicó el descuento?</label>
            <input type="text" id="dp_motivo{{ $sufijo }}" name="dp_motivo" maxlength="255" placeholder="Ej. Pronto pago, mercancía dañada, volumen…" disabled style="{{ $dpInp }}">
        </div>
        <div style="display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:8px;">
            <div>
                <label for="dp_moneda{{ $sufijo }}" style="{{ $dpLbl }}">Moneda de la factura</label>
                <select id="dp_moneda{{ $sufijo }}" name="dp_moneda" onchange="dpResumen('{{ $sufijo }}')" disabled style="{{ $dpInp }}">
                    <option value="USD">Dólares ($)</option>
                    <option value="BS">Bolívares (Bs.)</option>
                </select>
            </div>
            <div>
                <label for="dp_total{{ $sufijo }}" id="dp_lbl_total{{ $sufijo }}" style="{{ $dpLbl }}">Total de la factura</label>
                <input type="text" inputmode="decimal" id="dp_total{{ $sufijo }}" name="dp_total" placeholder="0,00" oninput="dpCalcular('{{ $sufijo }}', 'total')" disabled style="{{ $dpInp }}">
            </div>
            <div>
                <label for="dp_descuento{{ $sufijo }}" style="{{ $dpLbl }}">Monto del descuento <span id="dp_pct{{ $sufijo }}" style="font-weight:500;"></span></label>
                <input type="text" inputmode="decimal" id="dp_descuento{{ $sufijo }}" name="dp_descuento" placeholder="0,00" oninput="dpCalcular('{{ $sufijo }}', 'descuento')" disabled style="{{ $dpInp }}">
            </div>
            <div>
                <label for="dp_restante{{ $sufijo }}" style="{{ $dpLbl }}">A pagar después del descuento</label>
                <input type="text" inputmode="decimal" id="dp_restante{{ $sufijo }}" placeholder="0,00" oninput="dpCalcular('{{ $sufijo }}', 'restante')" disabled style="{{ $dpInp }} font-weight:700; color:#065f46;">
            </div>
        </div>
        <div id="dp_resumen{{ $sufijo }}" style="display:none; margin-top:10px; padding:8px 10px; border-radius:6px; background:#fff; border:1px solid #a7f3d0; font-size:0.82rem; color:#065f46; line-height:1.6;"></div>
        <p id="dp_ayuda{{ $sufijo }}" style="margin:8px 0 0; font-size:0.74rem; color:#047857;"></p>
    </div>
</div>
