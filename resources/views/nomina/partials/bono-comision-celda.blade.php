@php
    $monto = round((float) ($monto ?? 0), 2);
    $lineas = array_values($lineas ?? []);
    $puede = (bool) ($puede ?? false);
    $periodo = $periodo ?? null;
    $empleado = $empleado ?? null;
    $bonoMeta = round((float) ($bonoMeta ?? 0), 2);
@endphp
@if($puede && $periodo && $empleado)
    <span class="com-bono-celda"
          data-empleado-id="{{ $empleado->id }}"
          data-monto="{{ number_format($monto, 2, '.', '') }}"
          data-payload="{{ base64_encode(json_encode($lineas, JSON_UNESCAPED_UNICODE)) }}"
          data-url-opciones="{{ route('nomina.comisiones.bonos.opciones', [$periodo, $empleado]) }}"
          data-url-anular="{{ route('nomina.comisiones.bonos.anular', [$periodo, $empleado]) }}"
          data-url-agregar="{{ route('nomina.comisiones.bonos.agregar', [$periodo, $empleado]) }}">
        @if(abs($monto) < 0.009)
            <button type="button" class="com-bono-cero" title="Agregar bono">${{ number_format($monto, 2) }}</button>
        @else
            <button type="button" class="com-bono-link" title="Ver desglose y anular">${{ number_format($monto, 2) }}</button>
        @endif
    </span>
@else
    ${{ number_format($monto, 2) }}
@endif
@if($bonoMeta > 0)
    <div class="muted" data-bono-meta="1" style="font-size:.72rem;color:#0f766e;margin-top:2px;" title="Valor de productos meta × unidades vendidas">
        Meta ${{ number_format($bonoMeta, 2) }}
    </div>
@endif

@once
    @push('head')
    <style>
        .com-bono-cero, .com-bono-link {
            background: none; border: 0; padding: 0; margin: 0;
            color: #1d4ed8; font: inherit; font-weight: 700; cursor: pointer;
            text-decoration: underline; text-decoration-style: dotted; text-underline-offset: 3px;
        }
        .com-bono-backdrop {
            display: none; position: fixed; inset: 0; z-index: 430;
            background: rgba(15, 23, 42, .45); align-items: center; justify-content: center; padding: 16px;
        }
        .com-bono-backdrop.is-open { display: flex; }
        .com-bono-modal {
            background: #fff; border-radius: 12px; width: min(520px, 100%); max-height: 85vh;
            overflow: auto; padding: 18px 20px; box-shadow: 0 20px 40px rgba(15,23,42,.2);
        }
        .com-bono-modal h3 { margin: 0 0 12px; font-size: 1.05rem; }
        .com-bono-modal table { width: 100%; border-collapse: collapse; font-size: .9rem; }
        .com-bono-modal td { padding: 8px 0; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        .com-bono-modal .monto { text-align: right; font-weight: 700; white-space: nowrap; padding-left: 12px; }
        .com-bono-modal .tipo { font-size: .72rem; color: #64748b; text-transform: uppercase; letter-spacing: .03em; }
        .com-bono-modal .acciones { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 12px; }
        .com-bono-panel {
            display: none; margin-top: 14px; padding-top: 12px; border-top: 1px dashed #cbd5e1;
        }
        .com-bono-panel.is-on { display: block; }
        .com-bono-panel label { display: block; font-size: .75rem; font-weight: 700; color: #64748b; margin: 8px 0 4px; }
        .com-bono-panel input {
            width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-weight: 600;
        }
        .com-bono-anular {
            border: 0; background: #fee2e2; color: #b91c1c; border-radius: 6px;
            padding: 4px 8px; font-size: .72rem; font-weight: 700; cursor: pointer;
        }
        .com-bono-fijo { font-size: .72rem; color: #0f766e; margin-top: 4px; }
    </style>
    @endpush
    @push('scripts')
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        if (document.getElementById('com-bono-modal')) return;
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
            || document.querySelector('input[name="_token"]')?.value
            || '';

        const wrap = document.createElement('div');
        wrap.id = 'com-bono-modal';
        wrap.className = 'com-bono-backdrop';
        wrap.innerHTML = `
            <div class="com-bono-modal" role="dialog" aria-modal="true">
                <h3>Bonos de la quincena</h3>
                <div class="com-bono-body"></div>
                <div class="acciones">
                    <button type="button" class="btn secondary" data-cerrar>Cerrar</button>
                    <button type="button" class="btn" data-agregar>Agregar bono</button>
                </div>
                <div class="com-bono-panel" data-panel>
                    <label>Monto del bono nuevo</label>
                    <input type="number" step="0.01" min="0.01" data-monto placeholder="Ej. 15.00">
                    <label>Motivo</label>
                    <input type="text" data-motivo maxlength="500" placeholder="Motivo del bono">
                    <div class="acciones">
                        <button type="button" class="btn primary" data-guardar>Guardar bono</button>
                    </div>
                </div>
            </div>`;
        document.body.appendChild(wrap);

        const body = wrap.querySelector('.com-bono-body');
        const panel = wrap.querySelector('[data-panel]');
        let celdaActiva = null;

        function fmt(n) {
            return '$' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        function cerrar() {
            wrap.classList.remove('is-open');
            panel.classList.remove('is-on');
            celdaActiva = null;
        }
        function leerPayload(el) {
            try {
                const raw = el.getAttribute('data-payload') || '';
                if (!raw) return [];
                const bytes = Uint8Array.from(atob(raw), function (c) { return c.charCodeAt(0); });
                const parsed = JSON.parse(new TextDecoder('utf-8').decode(bytes));
                return Array.isArray(parsed) ? parsed : [];
            } catch (e) { return []; }
        }
        function pintarLineas(lineas) {
            if (!lineas.length) {
                body.innerHTML = '<p class="muted">Sin bonos en esta quincena. Puedes agregar uno.</p>';
                return;
            }
            body.innerHTML = '<table>' + lineas.map(function (l) {
                const comentario = String(l.comentario || 'Sin comentario').replace(/</g, '&lt;');
                const tipo = String(l.tipo || 'Bono').replace(/</g, '&lt;');
                const anular = l.id && l.origen
                    ? '<button type="button" class="com-bono-anular" data-origen="' + l.origen + '" data-id="' + l.id + '">Anular</button>'
                    : '<div class="com-bono-fijo">No se anula desde aquí</div>';
                return '<tr><td><div class="tipo">' + tipo + '</div>' + comentario + '<div style="margin-top:6px;">' + anular + '</div></td><td class="monto">' + fmt(l.monto) + '</td></tr>';
            }).join('') + '</table>';
        }
        function actualizarKpis(data) {
            document.querySelectorAll('.nomina-kpi').forEach(function (kpi) {
                const label = (kpi.querySelector('span')?.textContent || '').toLowerCase();
                const strong = kpi.querySelector('strong');
                if (!strong) return;
                const actual = parseFloat(String(strong.textContent || '').replace(/[^0-9.-]/g, '')) || 0;
                if (label.includes('bonos')) strong.textContent = fmt(actual + (data.delta_abonos || 0));
                if (label.includes('retención') || label.includes('retencion')) strong.textContent = fmt(actual + (data.delta_retencion || 0));
                if (label.includes('a pagar')) strong.textContent = fmt(actual + (data.delta_pagar || 0));
            });
        }
        function pintarMeta(celda, meta) {
            const padre = celda.parentElement;
            if (!padre) return;
            let hint = padre.querySelector('[data-bono-meta]');
            const montoMeta = Number(meta || 0);
            if (montoMeta > 0.009) {
                if (!hint) {
                    hint = document.createElement('div');
                    hint.className = 'muted';
                    hint.setAttribute('data-bono-meta', '1');
                    hint.style.cssText = 'font-size:.72rem;color:#0f766e;margin-top:2px;';
                    padre.appendChild(hint);
                }
                hint.textContent = 'Meta ' + fmt(montoMeta);
            } else if (hint) {
                hint.remove();
            }
        }
        function refrescarCelda(data) {
            if (!celdaActiva) return;
            const fila = celdaActiva.closest('tr');
            celdaActiva.setAttribute('data-monto', Number(data.abonos || 0).toFixed(2));
            celdaActiva.setAttribute('data-payload', btoa(unescape(encodeURIComponent(JSON.stringify(data.lineas || [])))));
            const monto = Number(data.abonos || 0);
            if (Math.abs(monto) < 0.009) {
                celdaActiva.innerHTML = '<button type="button" class="com-bono-cero" title="Agregar bono">' + fmt(0) + '</button>';
            } else {
                celdaActiva.innerHTML = '<button type="button" class="com-bono-link" title="Ver desglose y anular">' + fmt(monto) + '</button>';
            }
            pintarMeta(celdaActiva, data.bono_meta);
            if (fila) {
                if (data.retencion != null) {
                    const celda = fila.querySelector('[data-col="retencion"]');
                    if (celda) {
                        const hint = celda.querySelector('.muted');
                        celda.textContent = '';
                        celda.appendChild(document.createTextNode(fmt(data.retencion)));
                        if (hint) celda.appendChild(hint);
                    }
                }
                if (data.total_pagar != null) {
                    const celda = fila.querySelector('[data-col="pagar"]');
                    if (celda) {
                        const fuerte = celda.querySelector('strong');
                        if (fuerte) fuerte.textContent = fmt(data.total_pagar);
                        else celda.textContent = fmt(data.total_pagar);
                    }
                }
            }
            actualizarKpis(data);
        }
        function postJson(url, payload) {
            const bodyData = new FormData();
            Object.keys(payload || {}).forEach(function (k) {
                if (payload[k] != null && payload[k] !== '') bodyData.append(k, payload[k]);
            });
            if (csrf) bodyData.append('_token', csrf);
            return fetch(url, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: bodyData,
                credentials: 'same-origin',
            }).then(function (res) {
                return res.json().then(function (data) { return { ok: res.ok, data: data }; });
            });
        }
        function cargarLineas() {
            if (!celdaActiva) return Promise.resolve();
            return fetch(celdaActiva.getAttribute('data-url-opciones'), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.lineas) pintarLineas(data.lineas);
                })
                .catch(function () {});
        }
        function abrirModal(celda, conAlta) {
            celdaActiva = celda;
            pintarLineas(leerPayload(celda));
            wrap.classList.add('is-open');
            panel.classList.toggle('is-on', !!conAlta);
            wrap.querySelector('[data-monto]').value = '';
            wrap.querySelector('[data-motivo]').value = '';
            cargarLineas();
            if (conAlta) wrap.querySelector('[data-monto]').focus();
        }

        wrap.addEventListener('click', function (e) {
            if (e.target === wrap) cerrar();
        });
        wrap.querySelector('[data-cerrar]').addEventListener('click', cerrar);
        wrap.querySelector('[data-agregar]').addEventListener('click', function () {
            panel.classList.add('is-on');
            wrap.querySelector('[data-monto]').focus();
        });
        wrap.querySelector('[data-guardar]').addEventListener('click', function () {
            if (!celdaActiva) return;
            const monto = wrap.querySelector('[data-monto]').value;
            const motivo = wrap.querySelector('[data-motivo]').value;
            if (Number(monto || 0) < 0.01) { alert('Indica el monto del bono.'); return; }
            if (!String(motivo || '').trim()) { alert('Indica el motivo del bono.'); return; }
            const btn = wrap.querySelector('[data-guardar]');
            btn.disabled = true;
            postJson(celdaActiva.getAttribute('data-url-agregar'), { monto: monto, motivo: motivo })
                .then(function (result) {
                    if (!result.ok || !result.data?.ok) throw new Error(result.data?.message || 'No se pudo guardar el bono.');
                    pintarLineas(result.data.lineas || []);
                    refrescarCelda(result.data);
                    panel.classList.remove('is-on');
                    wrap.querySelector('[data-monto]').value = '';
                    wrap.querySelector('[data-motivo]').value = '';
                })
                .catch(function (err) { alert(err.message || 'No se pudo guardar el bono.'); })
                .finally(function () { btn.disabled = false; });
        });
        body.addEventListener('click', function (e) {
            const btn = e.target.closest('.com-bono-anular');
            if (!btn || !celdaActiva) return;
            if (!confirm('¿Anular este bono? Se actualiza solo esta persona.')) return;
            btn.disabled = true;
            postJson(celdaActiva.getAttribute('data-url-anular'), {
                origen: btn.getAttribute('data-origen'),
                id: btn.getAttribute('data-id'),
            })
                .then(function (result) {
                    if (!result.ok || !result.data?.ok) throw new Error(result.data?.message || 'No se pudo anular.');
                    pintarLineas(result.data.lineas || []);
                    refrescarCelda(result.data);
                })
                .catch(function (err) { alert(err.message || 'No se pudo anular.'); })
                .finally(function () { btn.disabled = false; });
        });
        document.addEventListener('click', function (e) {
            const link = e.target.closest('.com-bono-link');
            if (link) {
                const celda = link.closest('.com-bono-celda');
                if (!celda) return;
                abrirModal(celda, false);
                return;
            }
            const cero = e.target.closest('.com-bono-cero');
            if (!cero) return;
            const celda = cero.closest('.com-bono-celda');
            if (!celda) return;
            abrirModal(celda, true);
        });
    });
    </script>
    @endpush
@endonce
