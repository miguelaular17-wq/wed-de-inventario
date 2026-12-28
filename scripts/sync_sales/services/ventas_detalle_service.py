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


def _txt(valor):
    texto = str(valor).strip() if valor is not None else ""
    return texto or None


def _num(valor, defecto=0.0):
    return float(valor) if valor is not None else defecto


def _campos_documento(row):
    """Columnas 25+ del query: identificación, fiscal, descuento y crédito de la factura."""
    def col(i):
        return row[i] if len(row) > i else None

    fiscal = _txt(col(27))
    if fiscal is not None:
        fiscal = fiscal.split(".")[0]
        if fiscal.strip("0") == "":
            fiscal = None
    return (
        _txt(col(25)), _txt(col(26)), fiscal,
        _txt(col(28)), _txt(col(29)), _txt(col(30)), _txt(col(31)),
        bool(col(32)), _num(col(33)), _num(col(34)),
        _num(col(35), None) if col(35) is not None else None,
        _txt(col(36)),
    )


class VentasDetalleService:
    UPSERT_SQL = """
        INSERT INTO inventario_v2.ventas_detalle (
            sede, tipo_documento, numero_documento, item_numero, fecha,
            producto_id, codigo_producto, nombre_producto, cantidad,
            precio_venta, precio_neto, costo_unitario, ganancia,
            cliente, vendedor, factura_origen, motivo_devolucion, cajera
        ) VALUES (
            %s, %s, %s, %s, %s,
            %s, %s, %s, %s,
            %s, %s, %s, %s,
            %s, %s, %s, %s, %s
        )
        ON CONFLICT (sede, tipo_documento, numero_documento, item_numero, fecha)
        DO UPDATE SET
            producto_id       = EXCLUDED.producto_id,
            nombre_producto   = EXCLUDED.nombre_producto,
            cantidad          = EXCLUDED.cantidad,
            precio_venta      = EXCLUDED.precio_venta,
            precio_neto       = EXCLUDED.precio_neto,
            costo_unitario    = EXCLUDED.costo_unitario,
            ganancia          = EXCLUDED.ganancia,
            cliente           = EXCLUDED.cliente,
            vendedor          = EXCLUDED.vendedor,
            factura_origen    = EXCLUDED.factura_origen,
            motivo_devolucion = EXCLUDED.motivo_devolucion,
            cajera            = EXCLUDED.cajera;
    """

    DOCUMENT_UPSERT_SQL = """
        INSERT INTO inventario_v2.ventas_documentos (
            sede, tipo_documento, numero_documento, fecha, estado,
            total_neto_bs, total_neto_usd, factor_cambio,
            total_descuento_bs, total_descuento_usd,
            total_impuesto_bs, total_impuesto_usd,
            estacion, cliente, vendedor, factura_origen, cajera,
            identificacion, codigo_cliente, numero_fiscal, usuario,
            motivo_descuento, observacion, autorizado_descuento,
            credito, total_credito_bs, total_credito_usd, saldo_credito_usd, autorizado_credito,
            created_at, updated_at
        ) VALUES (
            %s, %s, %s, %s, %s,
            %s, %s, %s, %s, %s,
            %s, %s, %s, %s, %s, %s, %s,
            %s, %s, %s, %s,
            %s, %s, %s,
            %s, %s, %s, %s, %s,
            NOW(), NOW()
        )
        ON CONFLICT (sede, tipo_documento, numero_documento)
        DO UPDATE SET
            fecha                 = EXCLUDED.fecha,
            estado                = EXCLUDED.estado,
            total_neto_bs         = EXCLUDED.total_neto_bs,
            total_neto_usd        = EXCLUDED.total_neto_usd,
            factor_cambio         = EXCLUDED.factor_cambio,
            total_descuento_bs    = EXCLUDED.total_descuento_bs,
            total_descuento_usd   = EXCLUDED.total_descuento_usd,
            total_impuesto_bs     = EXCLUDED.total_impuesto_bs,
            total_impuesto_usd    = EXCLUDED.total_impuesto_usd,
            estacion              = EXCLUDED.estacion,
            cliente               = EXCLUDED.cliente,
            vendedor              = EXCLUDED.vendedor,
            factura_origen        = EXCLUDED.factura_origen,
            cajera                = EXCLUDED.cajera,
            identificacion        = EXCLUDED.identificacion,
            codigo_cliente        = EXCLUDED.codigo_cliente,
            numero_fiscal         = EXCLUDED.numero_fiscal,
            usuario               = EXCLUDED.usuario,
            motivo_descuento      = EXCLUDED.motivo_descuento,
            observacion           = EXCLUDED.observacion,
            autorizado_descuento  = EXCLUDED.autorizado_descuento,
            credito               = EXCLUDED.credito,
            total_credito_bs      = EXCLUDED.total_credito_bs,
            total_credito_usd     = EXCLUDED.total_credito_usd,
            saldo_credito_usd     = EXCLUDED.saldo_credito_usd,
            autorizado_credito    = EXCLUDED.autorizado_credito,
            updated_at            = NOW();
    """

    PAGOS_INSERT_SQL = """
        INSERT INTO inventario_v2.ventas_pagos (
            sede, id_movimiento, fecha, origen, numero_documento, relacion_pago,
            codigo_caja, usuario, tipo_movimiento, codigo_metodo, forma_pago,
            codigo_cuenta, cuenta, en_dolares, monto_bs, monto_usd, tasa, referencia, estado,
            created_at, updated_at
        ) VALUES %s
        ON CONFLICT (sede, id_movimiento) DO UPDATE SET
            fecha = EXCLUDED.fecha, origen = EXCLUDED.origen, numero_documento = EXCLUDED.numero_documento,
            relacion_pago = EXCLUDED.relacion_pago, codigo_caja = EXCLUDED.codigo_caja, usuario = EXCLUDED.usuario,
            tipo_movimiento = EXCLUDED.tipo_movimiento, codigo_metodo = EXCLUDED.codigo_metodo,
            forma_pago = EXCLUDED.forma_pago, codigo_cuenta = EXCLUDED.codigo_cuenta, cuenta = EXCLUDED.cuenta,
            en_dolares = EXCLUDED.en_dolares, monto_bs = EXCLUDED.monto_bs, monto_usd = EXCLUDED.monto_usd,
            tasa = EXCLUDED.tasa, referencia = EXCLUDED.referencia, estado = EXCLUDED.estado, updated_at = NOW();
    """

    @staticmethod
    def get_last_sync_date(wc, sede):
        """Watermark real del encabezado; una tabla nueva fuerza la recarga del mes."""
        try:
            wc.execute(
                "SELECT MAX(fecha) FROM inventario_v2.ventas_documentos WHERE sede = %s;",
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
            logger.warning("[VentasDetalle] Conexión a Supabase caída. Reconectando...")
            try:
                web_conn.close()
            except Exception:
                pass
        return PostgresConnection.get_connection()

    _schema_ensured = False

    @classmethod
    def _ensure_cajera(cls, wc):
        """Solo ejecuta ALTER TABLE si falta alguna columna (evita bloqueos ACCESS EXCLUSIVE en cada ciclo)."""
        if cls._schema_ensured:
            return
        wc.execute(
            """
            SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = 'inventario_v2'
              AND (
                (table_name = 'ventas_detalle' AND column_name = 'cajera')
                OR (table_name = 'ventas_documentos' AND column_name = 'autorizado_credito')
                OR (table_name = 'ventas_documentos' AND column_name = 'nota_credito_estado')
              );
            """
        )
        row = wc.fetchone()
        if row and int(row[0] or 0) >= 3:
            cls._schema_ensured = True
            return
        wc.execute(
            """
            ALTER TABLE inventario_v2.ventas_detalle
                ADD COLUMN IF NOT EXISTS cajera VARCHAR(255);
            ALTER TABLE inventario_v2.ventas_documentos
                ADD COLUMN IF NOT EXISTS cajera VARCHAR(255),
                ADD COLUMN IF NOT EXISTS identificacion VARCHAR(32),
                ADD COLUMN IF NOT EXISTS codigo_cliente VARCHAR(32),
                ADD COLUMN IF NOT EXISTS numero_fiscal VARCHAR(32),
                ADD COLUMN IF NOT EXISTS usuario VARCHAR(32),
                ADD COLUMN IF NOT EXISTS motivo_descuento VARCHAR(255),
                ADD COLUMN IF NOT EXISTS observacion TEXT,
                ADD COLUMN IF NOT EXISTS autorizado_descuento VARCHAR(255),
                ADD COLUMN IF NOT EXISTS credito BOOLEAN NOT NULL DEFAULT FALSE,
                ADD COLUMN IF NOT EXISTS total_credito_bs NUMERIC(18,2) NOT NULL DEFAULT 0,
                ADD COLUMN IF NOT EXISTS total_credito_usd NUMERIC(18,2) NOT NULL DEFAULT 0,
                ADD COLUMN IF NOT EXISTS saldo_credito_usd NUMERIC(18,2),
                ADD COLUMN IF NOT EXISTS autorizado_credito VARCHAR(255),
                ADD COLUMN IF NOT EXISTS nota_credito_bs NUMERIC(18,2),
                ADD COLUMN IF NOT EXISTS nota_credito_usd NUMERIC(18,2),
                ADD COLUMN IF NOT EXISTS nota_credito_estado VARCHAR(24);
            CREATE TABLE IF NOT EXISTS inventario_v2.ventas_pagos (
                id BIGSERIAL PRIMARY KEY,
                sede VARCHAR(32) NOT NULL,
                id_movimiento BIGINT NOT NULL,
                fecha TIMESTAMP NULL,
                origen VARCHAR(16) NULL,
                numero_documento VARCHAR(32) NULL,
                relacion_pago SMALLINT NULL,
                codigo_caja VARCHAR(32) NULL,
                usuario VARCHAR(32) NULL,
                tipo_movimiento VARCHAR(16) NULL,
                codigo_metodo VARCHAR(32) NULL,
                forma_pago VARCHAR(128) NULL,
                codigo_cuenta VARCHAR(32) NULL,
                cuenta VARCHAR(128) NULL,
                en_dolares BOOLEAN NOT NULL DEFAULT FALSE,
                monto_bs NUMERIC(18,2) NOT NULL DEFAULT 0,
                monto_usd NUMERIC(18,2) NOT NULL DEFAULT 0,
                tasa NUMERIC(18,5) NOT NULL DEFAULT 0,
                referencia VARCHAR(64) NULL,
                estado VARCHAR(16) NULL,
                created_at TIMESTAMP NULL,
                updated_at TIMESTAMP NULL,
                CONSTRAINT ventas_pagos_sede_id_movimiento_unique UNIQUE (sede, id_movimiento)
            );
            CREATE INDEX IF NOT EXISTS ventas_pagos_sede_fecha_index ON inventario_v2.ventas_pagos (sede, fecha);
            CREATE INDEX IF NOT EXISTS ventas_pagos_sede_numero_documento_index ON inventario_v2.ventas_pagos (sede, numero_documento);
            """
        )

    @staticmethod
    def _refrescar_credito_devoluciones(billing_cursor, web_conn, sede):
        """Actualiza crédito y saldo de devoluciones ya subidas, aunque sean de más de un mes.

        La nota se toma después, a veces fuera de la ventana de ventas. Sin este
        refresco el documento viejo se queda con el crédito en cero y sin saldo.
        """
        billing_cursor.execute(get_sql_query("ventas_devoluciones_credito.sql"))
        filas = []
        for r in billing_cursor.fetchall():
            numero = _txt(r[0])
            if not numero:
                continue
            saldo = None if r[4] is None else float(r[4])
            filas.append((
                bool(r[1]),
                _num(r[2]),
                _num(r[3]),
                saldo,
                _txt(r[5]),
                _num(r[6]) if len(r) > 6 else 0,
                _num(r[7]) if len(r) > 7 else 0,
                _txt(r[8]) if len(r) > 8 else None,
                sede,
                numero,
            ))
        if not filas:
            return 0
        wc = web_conn.cursor()
        psycopg2.extras.execute_batch(
            wc,
            """
            UPDATE inventario_v2.ventas_documentos
            SET credito = %s,
                total_credito_bs = %s,
                total_credito_usd = %s,
                saldo_credito_usd = %s,
                autorizado_credito = %s,
                nota_credito_bs = %s,
                nota_credito_usd = %s,
                nota_credito_estado = %s,
                updated_at = NOW()
            WHERE sede = %s
              AND tipo_documento = 'DEV'
              AND numero_documento = %s
            """,
            filas,
            page_size=500,
        )
        web_conn.commit()
        return len(filas)

    @staticmethod
    def _subir_pagos(billing_cursor, web_conn, sede, win_start, win_end):
        """Cada cobro de caja (cajas_movimientos) con su documento: reemplaza la ventana en ventas_pagos."""
        billing_cursor.execute(get_sql_query("ventas_pagos.sql"), (win_start, win_end))
        filas = []
        for r in billing_cursor.fetchall():
            en_dolares = str(r[12] or "").strip().lower() == "en-us"
            monto_usd = float(r[14]) if r[14] is not None else 0.0
            filas.append((
                sede, int(r[0]), r[1], _txt(r[2]), _txt(r[3]),
                int(r[4]) if r[4] is not None else None,
                _txt(r[5]), _txt(r[6]), _txt(r[7]), _txt(r[8]), _txt(r[9]),
                _txt(r[10]), _txt(r[11]), en_dolares,
                monto_usd if en_dolares else (float(r[13]) if r[13] is not None else 0.0),
                monto_usd,
                float(r[15]) if r[15] is not None else 0.0,
                (_txt(r[16]) or "")[:64] or None,
                _txt(r[17]),
            ))

        wc = web_conn.cursor()
        wc.execute(
            "DELETE FROM inventario_v2.ventas_pagos WHERE sede = %s AND fecha >= %s AND fecha < %s;",
            (sede, win_start, win_end),
        )
        if filas:
            psycopg2.extras.execute_values(
                wc,
                VentasDetalleService.PAGOS_INSERT_SQL,
                filas,
                template="(%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, NOW(), NOW())",
                page_size=1000,
            )
        web_conn.commit()
        return len(filas)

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

            logger.info("[VentasDetalle] Conectando a Supabase para ver hasta dónde se subió...")
            web_conn = PostgresConnection.get_connection()
            wc = web_conn.cursor()

            if exacto and desde_fecha is not None:
                start = _to_datetime(desde_fecha)
                modo = f"MANUAL desde {start.strftime('%Y-%m-%d')}"
            else:
                watermark = desde_fecha if desde_fecha is not None else VentasDetalleService.get_last_sync_date(wc, sede)

                if watermark is None:
                    start = horizonte
                    modo = "PRIMERA CARGA (1 mes)"
                else:
                    start = _to_datetime(watermark) - timedelta(days=21)
                    if start < horizonte:
                        start = horizonte
                    modo = f"DELTA desde {start.strftime('%Y-%m-%d')}"

            end = ahora + timedelta(days=1)
            windows = list(_month_windows(start, end))
            logger.info(f"[VentasDetalle] {modo}. {len(windows)} bloque(s) de ~31 días.")

            VentasDetalleService._ensure_cajera(wc)
            web_conn.commit()

            prod_cache = VentasDetalleService._build_prod_cache(wc)

            logger.info("[VentasDetalle] Conectando a SQL Server...")
            billing_conn = SQLServerConnection.get_connection()
            cursor = billing_conn.cursor()
            query = get_sql_query("ventas_detalle.sql")

            total_subidos = 0
            skipped = 0

            for i, (win_start, win_end) in enumerate(windows, 1):
                logger.info(
                    f"[VentasDetalle] Bloque {i}/{len(windows)}: "
                    f"{win_start.strftime('%Y-%m-%d')} → {win_end.strftime('%Y-%m-%d')} "
                    f"(consulta SQL, puede tardar unos minutos)..."
                )
                cursor.execute(query, (win_start, win_end))

                batch = []
                documentos = {}
                while True:
                    rows = cursor.fetchmany(2000)
                    if not rows:
                        break

                    web_conn = VentasDetalleService._ensure_web(web_conn, logger)
                    wc = web_conn.cursor()

                    for row in rows:
                        tipo_doc = str(row[0]).strip() if row[0] else ""
                        num_doc = str(row[1]).strip() if row[1] else ""
                        fecha = row[2]
                        codigo = str(row[3]).strip() if row[3] else ""
                        nombre = str(row[4]).strip() if row[4] else ""
                        cantidad = float(row[5]) if row[5] is not None else 0.0
                        precio = float(row[6]) if row[6] is not None else 0.0
                        precio_neto = float(row[7]) if row[7] is not None else 0.0
                        costo = float(row[8]) if row[8] is not None else 0.0
                        ganancia = float(row[9]) if row[9] is not None else 0.0
                        cliente = str(row[10]).strip() if row[10] else ""
                        vendedor = str(row[11]).strip() if row[11] else ""
                        fac_origen = str(row[12]).strip() if row[12] else None
                        motivo_dev = str(row[13]).strip() if row[13] else None
                        estado = str(row[14]).strip().lower() if row[14] else ""
                        total_neto_bs = float(row[15]) if row[15] is not None else 0.0
                        total_neto_usd = float(row[16]) if row[16] is not None else 0.0
                        factor_cambio = float(row[17]) if row[17] is not None else None
                        descuento_bs = float(row[18]) if row[18] is not None else 0.0
                        descuento_usd = float(row[19]) if row[19] is not None else 0.0
                        impuesto_bs = float(row[20]) if row[20] is not None else 0.0
                        impuesto_usd = float(row[21]) if row[21] is not None else 0.0
                        estacion = str(row[22]).strip() if row[22] else None
                        item_numero = int(row[23]) if row[23] is not None else 0
                        cajera = str(row[24]).strip() if len(row) > 24 and row[24] else None
                        extra = _campos_documento(row)

                        documentos[(tipo_doc, num_doc)] = (
                            sede, tipo_doc, num_doc, fecha, estado,
                            total_neto_bs, total_neto_usd, factor_cambio,
                            descuento_bs, descuento_usd,
                            impuesto_bs, impuesto_usd,
                            estacion, cliente, vendedor, fac_origen, cajera,
                        ) + extra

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
                            sede, tipo_doc, num_doc, item_numero, fecha,
                            producto_id, codigo, nombre, cantidad,
                            precio, precio_neto, costo, ganancia,
                            cliente, vendedor, fac_origen, motivo_dev, cajera,
                        ))

                web_conn = VentasDetalleService._ensure_web(web_conn, logger)
                wc = web_conn.cursor()
                try:
                    # Reemplazar el bloque completo evita conservar documentos que
                    # cambiaron de guardado/registrado a anulado en SQL Server.
                    wc.execute(
                        """
                        DELETE FROM inventario_v2.ventas_detalle
                        WHERE sede = %s AND fecha >= %s AND fecha < %s;
                        """,
                        (sede, win_start.date(), win_end.date()),
                    )
                    wc.execute(
                        """
                        DELETE FROM inventario_v2.ventas_documentos
                        WHERE sede = %s AND fecha >= %s AND fecha < %s;
                        """,
                        (sede, win_start.date(), win_end.date()),
                    )
                    if documentos:
                        psycopg2.extras.execute_batch(
                            wc,
                            VentasDetalleService.DOCUMENT_UPSERT_SQL,
                            list(documentos.values()),
                            page_size=500,
                        )
                    if batch:
                        psycopg2.extras.execute_batch(
                            wc,
                            VentasDetalleService.UPSERT_SQL,
                            batch,
                            page_size=500,
                        )
                    web_conn.commit()
                    total_subidos += len(batch)
                    logger.info(
                        f"[VentasDetalle]   → {len(documentos)} documentos y "
                        f"{len(batch)} renglones reemplazados (fin bloque {i})."
                    )
                except Exception:
                    web_conn.rollback()
                    raise

                try:
                    pagos = VentasDetalleService._subir_pagos(cursor, web_conn, sede, win_start, win_end)
                    logger.info(f"[VentasDetalle]   → {pagos} pagos de caja reemplazados (bloque {i}).")
                except Exception as e:
                    # Los pagos alimentan reportes: si fallan, las ventas igual quedan subidas.
                    web_conn.rollback()
                    logger.warning(f"[VentasDetalle] No se pudieron subir los pagos del bloque {i}: {e}")

            try:
                web_conn = VentasDetalleService._ensure_web(web_conn, logger)
                actualizadas = VentasDetalleService._refrescar_credito_devoluciones(cursor, web_conn, sede)
                logger.info(f"[VentasDetalle] → {actualizadas} devoluciones con crédito y saldo actualizados.")
            except Exception as e:
                web_conn.rollback()
                logger.warning(f"[VentasDetalle] No se pudo actualizar el saldo de las notas de crédito: {e}")

            wc = web_conn.cursor()
            meta_json = json.dumps({"omitidos": skipped, "tipo": "FAC+DEV", "modo": modo})
            wc.execute(
                """
                INSERT INTO inventario_v2.sync_logs (sede, tipo, registros_procesados, metadata, created_at)
                VALUES (%s, 'VENTAS_DETALLE', %s, %s, NOW())
                """,
                (sede, total_subidos, meta_json),
            )
            web_conn.commit()

            logger.info(f"[VentasDetalle] ✓ {total_subidos} renglones subidos, {skipped} omitidos.")
            return True

        except Exception as e:
            logger.error(f"[VentasDetalle] Error: {str(e)}")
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
