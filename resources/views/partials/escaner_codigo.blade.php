{{-- Botón y visor para leer un código de barras con la cámara. Al leerlo, llena el buscador y busca. --}}
@once
<style>
    .btn-escanear-codigo {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        flex: 0 0 auto;
        padding: 10px 12px;
        border: 1.5px solid #1d4ed8;
        border-radius: 10px;
        background: #eff6ff;
        color: #1d4ed8;
        font-weight: 700;
        font-size: 0.88rem;
        cursor: pointer;
        white-space: nowrap;
    }
    .filter-scan {
        display: flex;
        gap: 8px;
        align-items: stretch;
    }
    .filter-scan .filter-input { flex: 1; min-width: 0; }
    .escaner-codigo-modal {
        position: fixed;
        inset: 0;
        z-index: 1200;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 16px;
        background: rgba(15, 23, 42, 0.72);
    }
    .escaner-codigo-modal.is-open { display: flex; }
    .escaner-codigo-caja {
        width: min(420px, 100%);
        background: #fff;
        border-radius: 14px;
        padding: 14px;
        box-shadow: 0 20px 40px rgba(15, 23, 42, 0.28);
    }
    .escaner-codigo-caja h2 {
        margin: 0 0 8px;
        font-size: 1rem;
        color: #1e293b;
    }
    .escaner-codigo-caja p {
        margin: 0 0 10px;
        color: #64748b;
        font-size: 0.85rem;
    }
    #escaner-codigo-visor {
        width: 100%;
        min-height: 240px;
        overflow: hidden;
        border-radius: 10px;
        background: #0f172a;
    }
    #escaner-codigo-visor video { width: 100%; border-radius: 10px; }
    .escaner-codigo-cerrar {
        width: 100%;
        margin-top: 10px;
        padding: 10px;
        border: none;
        border-radius: 8px;
        background: #e2e8f0;
        color: #1e293b;
        font-weight: 700;
        cursor: pointer;
    }
</style>

<div id="escaner-codigo-modal" class="escaner-codigo-modal" hidden>
    <div class="escaner-codigo-caja" role="dialog" aria-modal="true" aria-labelledby="escaner-codigo-titulo">
        <h2 id="escaner-codigo-titulo">Escanear código</h2>
        <p id="escaner-codigo-msg">Apunta la cámara al código de barras.</p>
        <div id="escaner-codigo-visor"></div>
        <button type="button" class="escaner-codigo-cerrar" id="escaner-codigo-cerrar">Cerrar</button>
    </div>
</div>

<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
(function () {
    const modal = document.getElementById('escaner-codigo-modal');
    const msg = document.getElementById('escaner-codigo-msg');
    const cerrar = document.getElementById('escaner-codigo-cerrar');
    let lector = null;
    let inputActivo = null;
    let cerrado = true;

    function formatos() {
        const F = window.Html5QrcodeSupportedFormats;
        if (!F) return undefined;
        return [F.QR_CODE, F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.CODE_93, F.ITF, F.CODABAR];
    }

    async function detener() {
        cerrado = true;
        if (lector) {
            try { await lector.stop(); } catch (e) {}
            try { lector.clear(); } catch (e) {}
            lector = null;
        }
        modal.classList.remove('is-open');
        modal.hidden = true;
    }

    function aplicar(codigo) {
        const valor = String(codigo || '').trim();
        if (!inputActivo || !valor) return;
        inputActivo.value = valor;
        const form = inputActivo.form;
        detener();
        if (form) form.requestSubmit ? form.requestSubmit() : form.submit();
    }

    async function abrir(input) {
        inputActivo = input;
        if (!window.isSecureContext) {
            alert('La cámara solo abre en una conexión segura (https).');
            return;
        }
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            alert('Este navegador no puede usar la cámara. Escribe el código.');
            return;
        }
        if (!window.Html5Qrcode) {
            alert('No se pudo cargar el lector. Revisa la conexión e inténtalo de nuevo.');
            return;
        }
        modal.hidden = false;
        modal.classList.add('is-open');
        msg.textContent = 'Apunta la cámara al código de barras.';
        cerrado = false;
        lector = new Html5Qrcode('escaner-codigo-visor', { formatsToSupport: formatos(), verbose: false });
        try {
            await lector.start(
                { facingMode: 'environment' },
                { fps: 10, qrbox: { width: 260, height: 140 } },
                function (texto) { if (!cerrado) aplicar(texto); },
                function () {}
            );
        } catch (e) {
            msg.textContent = 'No se pudo abrir la cámara. Permite el acceso e inténtalo otra vez.';
        }
    }

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.btn-escanear-codigo');
        if (!btn) return;
        const input = document.getElementById(btn.getAttribute('data-scan-input'));
        if (input) abrir(input);
    });
    cerrar.addEventListener('click', detener);
    modal.addEventListener('click', function (e) { if (e.target === modal) detener(); });
})();
</script>
@endonce

<button type="button" class="btn-escanear-codigo" data-scan-input="{{ $scanInput }}" title="Escanear código de barras con la cámara">
    Cámara
</button>
