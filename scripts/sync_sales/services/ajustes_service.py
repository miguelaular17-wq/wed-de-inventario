import json
from datetime import datetime, timedelta, date
from database.sqlserver import SQLServerConnection
from database.postgres import PostgresConnection
from config.config_manager import ConfigManager
from utils.logger import AppLogger
from utils.helpers import get_sql_query
from utils.product_matcher import buscar_producto_web
import psycopg2.extras


def _to_datetime(value):
    if value is None:
        return None
    if isinstance(value, datetime):
        return value
    if isinstance(value, date):
        return datetime.combine(value, datetime.min.time())
    return value


def _month_windows(start, end):
    current = _to_datetime(start)
    end = _to_datetime(end)
    while current < end:
        nxt = min(current + timedelta(days=31), end)
        yield current, nxt
        current = nxt


class AjustesService:
    TIPOS_PERMITIDOS = {"AJU", "CAR", "DES", "TRA"}

    UPSERT_SQL = """
        INSERT INTO inventario_v2.ajustes_inventario (
            sede, tipo_movimiento, numero_documento, fecha,
            producto_id, codigo_producto, nombre_producto, cantidad,
            costo_unitario, motivo, usuario, almacen_origen, almacen_destino
        ) VALUES (
            %s, %s, %s, %s,
            %s, %s, %s, %s,
            %s, %s, %s, %s, %s
        )
        ON CONFLICT (sede, tipo_movimiento, numero_documento, codigo_producto)
        DO UPDATE SET
            producto_id     = EXCLUDED.producto_id,
            nombre_producto = EXCLUDED.nombre_producto,
            cantidad        = EXCLUDED.cantidad,
            costo_unitario  = EXCLUDED.costo_unitario,
            motivo          = EXCLUDED.motivo,
            usuario         = EXCLUDED.usuario,
            almacen_origen  = EXCLUDED.almacen_origen,
            almacen_destino = EXCLUDED.almacen_destino;
    """

    @staticmethod
    def get_last_sync_date(wc, sede):
        try:
            wc.execute(
                "SELECT MAX(fecha) FROM inventario_v2.ajustes_inventario WHERE sede = %s;",
                (sede,),
            )
            row = wc.fetchone()
            return row[0] if row and row[0] else None
        except Exception:
            return None

    @staticmethod
    def _ensure_web(web_conn, logger):
        try:
            if web_conn is not None and getattr(web_conn, "closed", 0) == 0:
                cur = web_conn.cursor()
                cur.execute("SELECT 1")
                cur.close()
                return web_conn
        except Exception:
            logger.warning("[Ajustes] Conexión a Supabase caída. Reconectando...")
            try:
                web_conn.close()
            except Exception:
                pass
        return PostgresConnection.get_connection()

    _schema_ensured = False

    @classmethod
    def _ensure_traslados(cls, wc):
        """Solo ejecuta ALTER TABLE si falta alguna columna (evita bloqueos ACCESS EXCLUSIVE en cada ciclo)."""
        if cls._schema_ensured:
            return
        wc.execute(
            """
            SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = 'inventario_v2'
              AND table_name = 'ajustes_inventario'
              AND column_name IN ('almacen_origen', 'almacen_destino');
            """
        )
        row = wc.fetchone()
        if row and int(row[0] or 0) >= 2:
            cls._schema_ensured = True
            return
        wc.execute(
            """
            ALTER TABLE inventario_v2.ajustes_inventario
                ADD COLUMN IF NOT EXISTS almacen_origen VARCHAR(128);
            ALTER TABLE inventario_v2.ajustes_inventario
                ADD COLUMN IF NOT EXISTS almacen_destino VARCHAR(128);
            """
        )
        cls._schema_ensured = True

    @staticmethod
    def _build_prod_cache(wc):
        wc.execute("SELECT id, codigo FROM inventario_v2.productos;")
        prod_cache = {}
        for r in wc.fetchall():
            pid = r[0]
            if r[1]:
                full_code = str(r[1]).strip()
                prod_cache[full_code] = pid
                for part in full_code.split(" / "):
                    clean = part.strip()
                    if clean:
                        prod_cache[clean] = pid
        return prod_cache

    @staticmethod
    def execute(desde_fecha=None, ui_callback=None, exacto=False):
        logger = AppLogger.get_logger()
        config = ConfigManager()
        billing_conn = None
        web_conn = None

        try:
            sede = config.get("sede", "JRZ")
            ahora = datetime.now()
            horizonte = ahora - timedelta(days=30)  # solo 1 mes de historial

            logger.info("[Ajustes] Conectando a Supabase...")
            web_conn = PostgresConnection.get_connection()
            wc = web_conn.cursor()

            AjustesService._ensure_traslados(wc)
            web_conn.commit()

            # El signo del traslado (pérdida si bajó el almacén de origen) se calcula al leer Profit.
            # Un delta de 1 día dejaba el 1 de octubre en positivo y fuera documentos como el 14973.
            if exacto and desde_fecha is not None:
                start = _to_datetime(desde_fecha)
                modo = f"MANUAL desde {start.strftime('%Y-%m-%d')}"
            else:
                start = horizonte
                modo = "MES (30 días, reaplica el signo)"

            end = ahora + timedelta(days=1)
            windows = list(_month_windows(start, end))
            logger.info(f"[Ajustes] {modo}. {len(windows)} bloque(s) de ~31 días.")

            prod_cache = AjustesService._build_prod_cache(wc)

            logger.info("[Ajustes] Conectando a SQL Server...")
            billing_conn = SQLServerConnection.get_connection()
            cursor = billing_conn.cursor()
            query = get_sql_query("ajustes.sql")

            total_subidos = 0
            skipped = 0

            for i, (win_start, win_end) in enumerate(windows, 1):
                logger.info(
                    f"[Ajustes] Bloque {i}/{len(windows)}: "
                    f"{win_start.strftime('%Y-%m-%d')} → {win_end.strftime('%Y-%m-%d')} "
                    f"(consulta SQL, puede tardar unos minutos)..."
                )
                cursor.execute(query, (win_start, win_end))

                batch = []
                while True:
                    rows = cursor.fetchmany(2000)
                    if not rows:
                        break

                    web_conn = AjustesService._ensure_web(web_conn, logger)
                    wc = web_conn.cursor()

                    for row in rows:
                        tipo_mov = str(row[0]).strip().upper() if row[0] else ""
                        if tipo_mov not in AjustesService.TIPOS_PERMITIDOS:
                            skipped += 1
                            continue
                        num_doc = str(row[1]).strip() if row[1] else ""
                        fecha = row[2]
                        codigo = str(row[3]).strip() if row[3] else ""
                        nombre = str(row[4]).strip() if row[4] else ""
                        cantidad = int(row[5]) if row[5] is not None else 0
                        costo = float(row[6]) if row[6] is not None else 0.0
                        motivo = str(row[7]).strip() if row[7] else ""
                        usuario = str(row[8]).strip() if row[8] else ""
                        origen = str(row[9]).strip() if len(row) > 9 and row[9] else None
                        destino = str(row[10]).strip() if len(row) > 10 and row[10] else None

                        if not codigo:
                            skipped += 1
                            continue

                        producto_id = prod_cache.get(codigo)
                        if producto_id is None:
                            prod_row, _ = buscar_producto_web(wc, codigo, nombre)
                            if prod_row:
                                producto_id = prod_row[0]
                                prod_cache[codigo] = producto_id
                                web_conn.commit()

                        batch.append((
                            sede, tipo_mov, num_doc, fecha,
                            producto_id, codigo, nombre, cantidad,
                            costo, motivo, usuario, origen, destino,
                        ))

                    if len(batch) >= 500:
                        psycopg2.extras.execute_batch(wc, AjustesService.UPSERT_SQL, batch, page_size=500)
                        web_conn.commit()
                        total_subidos += len(batch)
                        logger.info(f"[Ajustes]   → {total_subidos} renglones subidos...")
                        batch = []

                if batch:
                    web_conn = AjustesService._ensure_web(web_conn, logger)
                    wc = web_conn.cursor()
                    psycopg2.extras.execute_batch(wc, AjustesService.UPSERT_SQL, batch, page_size=500)
                    web_conn.commit()
                    total_subidos += len(batch)
                    logger.info(f"[Ajustes]   → {total_subidos} renglones subidos (fin bloque {i}).")

            wc = web_conn.cursor()
            meta_json = json.dumps({"omitidos": skipped, "modo": modo})
            wc.execute(
                """
                INSERT INTO inventario_v2.sync_logs (sede, tipo, registros_procesados, metadata, created_at)
                VALUES (%s, 'AJUSTES', %s, %s, NOW())
                """,
                (sede, total_subidos, meta_json),
            )
            web_conn.commit()

            logger.info(f"[Ajustes] ✓ {total_subidos} renglones subidos, {skipped} omitidos.")
            return True

        except Exception as e:
            logger.error(f"[Ajustes] Error: {str(e)}")
            if web_conn:
                try:
                    web_conn.rollback()
                except Exception:
                    pass
            return False
        finally:
            if ui_callback:
                try:
                    ui_callback()
                except Exception:
                    pass
            if billing_conn:
                try:
                    billing_conn.close()
                except Exception:
                    pass
            if web_conn:
                try:
                    web_conn.close()
                except Exception:
                    pass
