"""
Sube a la web los códigos alternos de Suite (tabla articulos_codigos).

En la facturadora un artículo puede tener varias barras (una por modelo/color).
La web guarda todos los códigos de un producto en `codigo` separados por " / ",
así que aquí se agregan los alternos que falten al producto del código principal.

- No crea productos: si el principal aún no está en la web se omite (el snapshot lo sube).
- Si un alterno ya pertenece a OTRO producto de la web no se mueve; solo se reporta.
- Se ignoran alias basura (*, WWW, VX12…) y nunca se pasa del largo de la columna.
"""
from __future__ import annotations

from collections import OrderedDict

from database.sqlserver import SQLServerConnection
from database.postgres import PostgresConnection
from services.codigos_compuestos_service import CodigosCompuestosService
from utils.logger import AppLogger
import psycopg2.extras

SEPARADOR = " / "
# Columna inventario_v2.productos.codigo es TEXT (antes varchar 255).
LARGO_MAX_CODIGO = 4000

SQL_ALTERNOS = """
    SELECT LTRIM(RTRIM(a.codigo)), LTRIM(RTRIM(c.codigo))
    FROM articulos_codigos c WITH (NOLOCK)
    INNER JOIN articulos a WITH (NOLOCK) ON a.id = c.articulo
    WHERE a.codigo IS NOT NULL
      AND c.codigo IS NOT NULL
      AND LTRIM(RTRIM(c.codigo)) <> ''
    ORDER BY a.codigo, c.fecha_creacion
"""


class CodigosAlternosService:
    """Resultado del último execute (lo lee CommandPoller)."""
    last_result = None

    @staticmethod
    def _partes(codigo) -> list[str]:
        return [p.strip() for p in str(codigo or "").split(SEPARADOR) if p.strip()]

    @staticmethod
    def planificar(alternos, web_rows, es_basura=None):
        """
        alternos: iterable de (codigo_principal, codigo_alterno) leídos de Suite.
        web_rows: iterable de (id, codigo) de inventario_v2.productos.

        Devuelve (updates, stats):
          updates: list[(nuevo_codigo, id, [alternos agregados])]
          stats: contadores y conflictos (alterno que ya es de otro producto).
        """
        es_basura = es_basura or CodigosCompuestosService.es_alias_basura

        codigo_de = {}
        dueno = {}
        for pid, codigo in web_rows:
            codigo_de[pid] = str(codigo or "").strip()
            for parte in CodigosAlternosService._partes(codigo):
                dueno.setdefault(parte.upper(), pid)

        por_principal = OrderedDict()
        for principal, alterno in alternos:
            principal = str(principal or "").strip()
            alterno = str(alterno or "").strip()
            if not principal or not alterno or alterno.upper() == principal.upper():
                continue
            por_principal.setdefault(principal, [])
            if alterno not in por_principal[principal]:
                por_principal[principal].append(alterno)

        agregados_por_pid = OrderedDict()
        stats = {
            "articulos_con_alternos": len(por_principal),
            "sin_producto_web": 0,
            "basura": 0,
            "ya_estaban": 0,
            "sin_espacio": 0,
            "conflictos": [],
        }

        for principal, lista in por_principal.items():
            pid = dueno.get(principal.upper())
            if pid is None:
                stats["sin_producto_web"] += 1
                continue

            for alterno in lista:
                if es_basura(alterno):
                    stats["basura"] += 1
                    continue
                otro = dueno.get(alterno.upper())
                if otro == pid:
                    stats["ya_estaban"] += 1
                    continue
                if otro is not None:
                    stats["conflictos"].append({
                        "alterno": alterno,
                        "principal": principal,
                        "producto_id": pid,
                        "ya_en_producto_id": otro,
                        "ya_en_codigo": codigo_de.get(otro, ""),
                    })
                    continue

                actual = codigo_de[pid]
                nuevo = f"{actual}{SEPARADOR}{alterno}" if actual else alterno
                if len(nuevo) > LARGO_MAX_CODIGO:
                    stats["sin_espacio"] += 1
                    continue

                codigo_de[pid] = nuevo
                dueno[alterno.upper()] = pid
                agregados_por_pid.setdefault(pid, []).append(alterno)

        updates = [(codigo_de[pid], pid, agregados) for pid, agregados in agregados_por_pid.items()]
        return updates, stats

    @staticmethod
    def sincronizar(billing_cursor, web_cursor, web_conn, logger):
        """Lee alternos de Suite y los agrega en la web. Devuelve (updates, stats)."""
        billing_cursor.execute(SQL_ALTERNOS)
        alternos = billing_cursor.fetchall()

        web_cursor.execute("SELECT id, COALESCE(codigo, '') FROM inventario_v2.productos")
        web_rows = web_cursor.fetchall()

        updates, stats = CodigosAlternosService.planificar(alternos, web_rows)

        if updates:
            psycopg2.extras.execute_batch(
                web_cursor,
                "UPDATE inventario_v2.productos SET codigo = %s, updated_at = NOW() WHERE id = %s",
                [(codigo, pid) for codigo, pid, _ in updates],
            )
            web_conn.commit()
            for codigo, pid, agregados in updates[:20]:
                logger.info(f"  [Alternos] id={pid} + {', '.join(agregados)} → '{codigo}'")

        for c in stats["conflictos"][:20]:
            logger.warning(
                f"  [Alternos] '{c['alterno']}' (de {c['principal']}) ya está en otro producto "
                f"id={c['ya_en_producto_id']} '{c['ya_en_codigo']}'; no se movió."
            )

        total = sum(len(a) for _, _, a in updates)
        logger.info(
            f"[Alternos] {total} códigos agregados en {len(updates)} productos; "
            f"ya estaban={stats['ya_estaban']}, en otro producto={len(stats['conflictos'])}, "
            f"principal no está en la web={stats['sin_producto_web']}, basura={stats['basura']}, "
            f"sin espacio={stats['sin_espacio']}"
        )
        return updates, stats

    @staticmethod
    def execute(ui_callback=None):
        logger = AppLogger.get_logger()
        billing_conn = None
        web_conn = None
        CodigosAlternosService.last_result = None

        try:
            logger.info("[Alternos] Subiendo códigos alternos de Suite a la web…")
            billing_conn = SQLServerConnection.get_connection()
            web_conn = PostgresConnection.get_connection()

            updates, stats = CodigosAlternosService.sincronizar(
                billing_conn.cursor(), web_conn.cursor(), web_conn, logger
            )

            total = sum(len(a) for _, _, a in updates)
            CodigosAlternosService.last_result = {
                "ok": True,
                "mensaje": (
                    f"{total} códigos alternos agregados en {len(updates)} productos; "
                    f"{len(stats['conflictos'])} ya estaban en otro producto"
                ),
                "detalles": {
                    "productos_actualizados": len(updates),
                    "codigos_agregados": total,
                    "ya_estaban": stats["ya_estaban"],
                    "principal_no_en_web": stats["sin_producto_web"],
                    "basura": stats["basura"],
                    "sin_espacio": stats["sin_espacio"],
                    "conflictos": stats["conflictos"][:200],
                    "items": [
                        {"id": pid, "codigo": codigo, "agregados": agregados}
                        for codigo, pid, agregados in updates[:200]
                    ],
                },
            }
            return True

        except Exception:
            import traceback
            err = traceback.format_exc()
            logger.error(f"[Alternos] Error: {err}")
            CodigosAlternosService.last_result = {
                "ok": False,
                "mensaje": err.splitlines()[-1] if err else "error",
                "detalles": None,
            }
            if web_conn:
                try:
                    web_conn.rollback()
                except Exception:
                    pass
            return False
        finally:
            if ui_callback:
                ui_callback()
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
