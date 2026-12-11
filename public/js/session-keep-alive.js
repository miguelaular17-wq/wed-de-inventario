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

    function ping() {
        if (pinging || document.hidden) {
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

    setInterval(ping, INTERVAL_MS);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            ping();
        }
    });
    // Primer refresh corto tras cargar (útil si la pestaña venía del bfcache).
    setTimeout(ping, 15000);

    // Wake del host (Render): health check liviano, sin tocar sesión.
    setInterval(function () {
        fetch('/up', { credentials: 'omit', cache: 'no-store' }).catch(function () {});
    }, 10 * 60 * 1000);
})();
