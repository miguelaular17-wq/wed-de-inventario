import os
import sys

if getattr(sys, 'frozen', False):
    BASE_DIR = os.path.dirname(sys.executable)
else:
    BASE_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

CONFIG_PATH = os.path.join(BASE_DIR, "config.json")
STATE_PATH = os.path.join(BASE_DIR, "state.json")
SEDES_DIR = os.path.join(BASE_DIR, "sedes")

APP_VERSION = "2.6.5"
APP_NAME = "JRZ-TECH Sync"

DEFAULT_UPDATE_URL = "https://wed-de-inventario.onrender.com"
DEFAULT_SYNC_TOKEN = "szcu58ewlmnjk6i03y4tpr79aghbd12q"

TIPO_DOC_FACTURA = 'FAC'
ALMACEN_PRINCIPAL = '01'
# Código de existencias.almacen en Profit por sede (default: almacén 01).
SEDE_ALMACENES = {
    "NUNES": "02",  # NUNES VIRTUDES (01 = NUNES SAMBIL)
}
CATEGORIA_SIN_CLASIFICAR = 'Sin categoría'
TIPO_MOVIMIENTO_AJUSTE = 'AJUSTE'
TIPO_MOVIMIENTO_VENTA = 'VENTA'
TIPO_MOVIMIENTO_APERTURA = 'APERTURA'

DEFAULT_SEDE = "JRZ"
# Ventas FAC → web: cada minuto por defecto (antes 30 min).
DEFAULT_INTERVAL_SECONDS = 60
DEFAULT_START_TIME = "08:00:00"
DEFAULT_SQL_SERVER = "localhost\\SQLEXPRESS"
DEFAULT_SQL_DATABASE = "suitedb_centro"
DEFAULT_MASTER_DATABASE = "suiteMasterDB"

# Login SQL de Profit en cualquier sede (no autenticación de Windows ni el sa del maestro).
SQL_SYNC_USER = "sincronizador_jrz"
SQL_SYNC_PASSWORD = "Sincronizador2026*"

SEDES = ["JRZ", "DORAL", "VIRTUDES", "ZAMORA", "CENTRO", "SAMBIL", "NUNES", "MOVISTAR", "TECNOHOUSE", "BOLIVAR"]

# Solo esta sede escribe stock de apertura + categoria/subcategoria del producto en la web.
SEDE_MAESTRA_CATALOGO = "DORAL"

# Código en suiteMasterDB.sucursales (a veces distinto del nombre de la app)
SEDE_CODIGOS_PROFIT = {
    "MOVISTAR": "MOV",
}


def codigo_profit_sede(sede: str) -> str:
    codigo = (sede or "").strip().upper()
    return SEDE_CODIGOS_PROFIT.get(codigo, codigo)


def codigo_almacen(sede: str) -> str:
    """Almacén de existencias a leer en el snapshot de esa sede."""
    codigo = (sede or "").strip().upper()
    return SEDE_ALMACENES.get(codigo, ALMACEN_PRINCIPAL)

DEFAULT_WEB_DB = {
    "host": 'aws-1-us-east-2.pooler.supabase.com',
    "port": 6543,
    "database": 'postgres',
    "user": 'postgres.hbhqbmzixgcvxkilwsau',
    "password": 'W@mqkdhf#snW@68',
}
