import os
import sys
import threading
import time


def _start_headless_watchdog(logger, max_idle_seconds: int = 900) -> None:
    """
    Si el proceso headless se congela (p.ej. una consulta SQL sin timeout) y deja de
    escribir en sync.log por >15 min, fuerza salida limpia para liberar el mutex y
    dejar que JRZInventorySyncWatch levante una instancia nueva.
    """
    from utils.constants import BASE_DIR
    log_path = os.path.join(BASE_DIR, "sync.log")
    started_at = time.time()

    def _watch():
        while True:
            time.sleep(60)
            try:
                mtime = os.path.getmtime(log_path) if os.path.exists(log_path) else started_at
                idle = time.time() - max(mtime, started_at)
                if idle > max_idle_seconds:
                    logger.error(
                        f"[Watchdog] Sin actividad en sync.log por {int(idle)}s (> {max_idle_seconds}s). "
                        "Reiniciando proceso headless para liberar el candado..."
                    )
                    os._exit(1)
            except Exception:
                pass

    threading.Thread(target=_watch, daemon=True).start()


def run_headless() -> int:
    """Sincroniza sin ventana: sirve al arrancar el PC aunque nadie haya iniciado sesión."""
    from utils.instance_lock import try_acquire
    from utils.logger import AppLogger
    from services.sync_service import SyncService

    logger = AppLogger.get_logger()
    if not try_acquire():
        logger.info("[Headless] Ya hay un sincronizador activo. No se inicia otro.")
        return 0

    logger.info("[Headless] Iniciando sincronización en segundo plano (sin login de Windows)...")
    _start_headless_watchdog(logger, max_idle_seconds=900)
    stop_event = threading.Event()
    service = SyncService()

    def _watch_stop():
        # Permite cerrar con consola; en servicio SYSTEM el proceso vive hasta reboot/kill.
        while not stop_event.is_set():
            time.sleep(2)

    try:
        service.start(stop_event)
    except Exception as e:
        logger.error(f"[Headless] Error fatal: {e}")
        return 1
    return 0


def run_gui() -> int:
    import tkinter as tk
    import pystray
    from PIL import Image, ImageDraw
    from ui.main_window import SyncAppUI

    def create_image():
        image = Image.new("RGB", (64, 64), color=(30, 58, 138))
        draw = ImageDraw.Draw(image)
        draw.ellipse((16, 16, 48, 48), fill=(255, 255, 255))
        return image

    root = tk.Tk()
    app = SyncAppUI(root)
    tray_icon = None

    def quit_app(icon, item):
        icon.stop()
        if app.sync_service.is_syncing:
            app.stop_event.set()
        root.destroy()
        sys.exit(0)

    def show_window(icon, item):
        icon.stop()
        root.after(0, root.deiconify)

    def hide_to_tray():
        root.withdraw()
        menu = (
            pystray.MenuItem("Mostrar Sincronizador", show_window, default=True),
            pystray.MenuItem("Salir", quit_app),
        )
        nonlocal tray_icon
        tray_icon = pystray.Icon("JRZSync", create_image(), "Sincronizador JRZ-TECH", menu)
        threading.Thread(target=tray_icon.run, daemon=True).start()

    root.protocol("WM_DELETE_WINDOW", hide_to_tray)

    # Arranque automático al iniciar sesión de Windows: abre la ventana visible
    # y arranca la sincronización (o se conecta al log en vivo si el fondo ya corre).
    if "--autostart-visible" in sys.argv or "--autostart" in sys.argv:
        root.deiconify()
        root.after(1200, app.auto_start_or_monitor)

    root.mainloop()
    return 0


def main():
    if "--headless" in sys.argv:
        raise SystemExit(run_headless())
    raise SystemExit(run_gui())


if __name__ == "__main__":
    main()
