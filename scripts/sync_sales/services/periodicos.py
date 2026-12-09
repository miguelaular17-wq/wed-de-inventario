"""Plan de módulos que se repiten cada N horas mientras el sincronizador está encendido."""

# (clave, interruptor en config, horas en config, etiqueta, módulo, clase)
PERIODICOS = (
    ("stock", "sync_stock_periodico", "interval_stock_horas", "Stock / Inventario",
     "services.snapshot_service", "SnapshotService"),
    ("precios", "sync_precios_periodico", "interval_precios_horas", "Precios",
     "services.price_service", "PriceService"),
    ("cobranzas", "sync_cobranzas_periodico", "interval_cobranzas_horas", "Cobranzas",
     "services.cobranzas_service", "CobranzasService"),
    ("compras", "sync_compras_periodico", "interval_compras_horas", "Compras",
     "services.compras_service", "ComprasService"),
    ("ventas", "sync_ventas_detalle", "interval_ventas_horas", "Ventas Detalladas",
     "services.ventas_detalle_service", "VentasDetalleService"),
    ("ajustes", "sync_ajustes", "interval_ajustes_horas", "Ajustes",
     "services.ajustes_service", "AjustesService"),
    ("cuadres", "sync_cuadres_caja", "interval_cuadres_horas", "Cuadres de caja",
     "services.cuadres_caja_service", "CuadresCajaService"),
)

# Stock / precios / cobranzas / etc. cuando el módulo periódico está activo.
HORAS_POR_DEFECTO = 1


def horas_de(config, horas_key):
    fallback = max(1, int((config.get("interval_detalle", HORAS_POR_DEFECTO * 3600) or 0) / 3600))
    try:
        horas = int(config.get(horas_key, fallback) or fallback)
    except (TypeError, ValueError):
        horas = fallback
    return horas if horas >= 1 else fallback


def modulos_vencidos(config, ultimos, now_ts):
    """Devuelve [(clave, etiqueta, modulo, clase, horas)] de los módulos que ya toca correr."""
    from utils.helpers import es_sede_maestra_catalogo

    sede = (config.get("sede") or "").strip().upper()
    vencidos = []
    for clave, flag, horas_key, etiqueta, modulo, clase in PERIODICOS:
        if not config.get(flag, False):
            continue
        # Stock periódico: Doral (maestro), o cualquier sede con sync_stock activo (p. ej. JRZ/Nunes).
        if clave == "stock":
            if not (es_sede_maestra_catalogo(sede) or bool(config.get("sync_stock", False))):
                continue
        horas = horas_de(config, horas_key)
        ultimo = ultimos.get(clave)
        if ultimo is not None and (now_ts - ultimo) < horas * 3600:
            continue
        vencidos.append((clave, etiqueta, modulo, clase, horas))
    return vencidos
