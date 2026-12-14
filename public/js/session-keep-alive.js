/**
 * Evita 419 mientras trabajan: renueva sesión + CSRF y actualiza tokens en la página.
 */
(function () {
    var meta = document.querySelector('meta[name="csrf-token"]');
    var url = document.body?.dataset?.sessionKeepAlive;
    if (!meta || !url) {
        return;
    }

    var INTERVAL_MS = 4 * 60 * 1000; // 4 minutos
    var pinging = false;

    function applyToken(token) {
        if (!token) {
            return;
        }
        meta.setAttribute('content', token);
        document.querySelectorAll('input[name="_token"]').forEach(function (input) {
            input.value = token;
        });
    }

    function ping(force) {
        if (pinging) {
            return;
        }
        // En segundo plano solo renovamos si force (evita saturar; no deja morir la sesión).
        if (document.hidden && !force) {
            return;
        }
        pinging = true;
        fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
            .then(function (res) {
                if (res.status === 401 || res.status === 419) {
                    // Sesión ya inválida: no dejar la pestaña “viva” hasta el 419 al guardar.
                    window.location.href = '/login';
                    return null;
                }
                if (!res.ok) {
                    return null;
                }
                return res.json();
            })
            .then(function (data) {
                if (data && data.csrf) {
                    applyToken(data.csrf);
                }
            })
            .catch(function () {})
            .finally(function () {
                pinging = false;
            });
    }

    setInterval(function () {
        ping(false);
    }, INTERVAL_MS);
    // Renovar también en segundo plano (cada 8 min) para pestañas de cuadre/flujo abiertas.
    setInterval(function () {
        ping(true);
    }, INTERVAL_MS * 2);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            ping(true);
        }
    });
    // Primer refresh corto tras cargar (útil si la pestaña venía del bfcache).
    setTimeout(function () {
        ping(true);
    }, 15000);

    // Wake del host (Render): health check liviano, sin tocar sesión.
    setInterval(function () {
        fetch('/up', { credentials: 'omit', cache: 'no-store' }).catch(function () {});
    }, 10 * 60 * 1000);
})();
