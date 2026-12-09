import os
import json
from utils.constants import (
    CONFIG_PATH,
    DEFAULT_SEDE,
    DEFAULT_INTERVAL_SECONDS,
    DEFAULT_SQL_SERVER,
    DEFAULT_SQL_DATABASE,
    DEFAULT_UPDATE_URL,
    DEFAULT_SYNC_TOKEN,
    DEFAULT_WEB_DB,
)
from utils.logger import AppLogger


class ConfigManager:
    _instance = None

    def __new__(cls):
        if cls._instance is None:
            cls._instance = super(ConfigManager, cls).__new__(cls)
            cls._instance._config = cls._instance._load_config()
        return cls._instance

    def _default_config(self):
        return {
            "sede": DEFAULT_SEDE,
            "interval_seconds": DEFAULT_INTERVAL_SECONDS,
            "update_url": DEFAULT_UPDATE_URL,
            "sync_token": DEFAULT_SYNC_TOKEN,
            "sync_stock": True,
            "sync_categorias": False,
            "sync_precios": True,
            "sync_cobranzas": True,
            "sync_compras": True,
            "sync_stock_periodico": True,
            "sync_precios_periodico": False,
            "sync_cobranzas_periodico": False,
            "sync_compras_periodico": False,
            "interval_stock_horas": 1,
            "interval_precios_horas": 3,
            "interval_cobranzas_horas": 3,
            "interval_compras_horas": 3,
            "sync_ventas_detalle": True,
            "sync_ajustes": True,
            "sync_cuadres_caja": True,
            "interval_cuadres_horas": 3,
            "inicio_dia_ventas_detalle": True,
            "inicio_dia_ajustes": True,
            "interval_detalle": 10800,
            "billing_db": {
                "driver": "{SQL Server}",
                "server": DEFAULT_SQL_SERVER,
                "database": DEFAULT_SQL_DATABASE,
                "trusted_connection": True,
                "query": (
                    "SELECT h.fecha_emision, i.articulo, i.cantidad "
                    "FROM [dbo].[documentos_venta] h WITH (NOLOCK) "
                    "INNER JOIN [dbo].[documentos_venta_items] i WITH (NOLOCK) "
                    "ON h.tipo_documento = i.tipo_documento AND h.numero_documento = i.numero_documento "
                    "WHERE h.tipo_documento = 'FAC' AND h.fecha_emision > ? "
                    "ORDER BY h.fecha_emision ASC"
                ),
            },
            "web_db": dict(DEFAULT_WEB_DB),
        }

    def _load_config(self):
        defaults = self._default_config()
        if not os.path.exists(CONFIG_PATH):
            with open(CONFIG_PATH, "w", encoding="utf-8") as f:
                json.dump(defaults, f, indent=2)
            return defaults

        with open(CONFIG_PATH, "r", encoding="utf-8") as f:
            loaded = json.load(f)

        # Completar claves nuevas sin borrar lo que ya tiene la sede
        for key, value in defaults.items():
            if key not in loaded:
                loaded[key] = value
            elif isinstance(value, dict) and isinstance(loaded.get(key), dict):
                for sub, subval in value.items():
                    loaded[key].setdefault(sub, subval)

        if not loaded.get("update_url"):
            loaded["update_url"] = DEFAULT_UPDATE_URL
        if loaded.get("sync_token") in (None, "") and DEFAULT_SYNC_TOKEN:
            loaded["sync_token"] = DEFAULT_SYNC_TOKEN

        # Todas las sedes: existencias absolutas + periódico (configs viejos
        # dejaban TecnoHouse/Sambil/etc. sin sync_stock y la web quedaba en 0).
        if not loaded.get("sync_stock"):
            loaded["sync_stock"] = True
        if "sync_stock_periodico" not in loaded or loaded.get("sync_stock_periodico") is False:
            loaded["sync_stock_periodico"] = True
        try:
            horas_stock = int(loaded.get("interval_stock_horas") or 0)
        except (TypeError, ValueError):
            horas_stock = 0
        if horas_stock < 1 or horas_stock > 24:
            loaded["interval_stock_horas"] = 1
        # Ventas: mínimo 1 minuto si el config traía el default antiguo de 30 min.
        try:
            intervalo = int(loaded.get("interval_seconds") or 0)
        except (TypeError, ValueError):
            intervalo = 0
        if intervalo <= 0 or intervalo == 1800:
            loaded["interval_seconds"] = DEFAULT_INTERVAL_SECONDS

        web = loaded.setdefault("web_db", {})
        host = str(web.get("host") or "").strip().lower()
        port = int(web.get("port") or 0)
        # Host vacío o localhost:6543 manda a Postgres local y no es la nube.
        if not host or (host in ("localhost", "127.0.0.1", "::1") and port == 6543):
            web.clear()
            web.update(DEFAULT_WEB_DB)

        return loaded

    def save_config(self):
        with open(CONFIG_PATH, "w", encoding="utf-8") as f:
            json.dump(self._config, f, indent=2)

    def get(self, key, default=None):
        return self._config.get(key, default)

    def set(self, key, value):
        self._config[key] = value

    def get_all(self):
        return self._config

    def web_db_ready(self):
        web = self.get("web_db") or {}
        return bool(web.get("host") and web.get("user") and web.get("password") is not None)
