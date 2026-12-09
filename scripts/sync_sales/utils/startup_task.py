"""
Arranque sin sesión de usuario: tarea programada al encender el PC (cuenta SYSTEM).

Así el sync corre aunque Windows se quede en la pantalla de login.
"""

from __future__ import annotations

import os
import subprocess
import sys
import winreg

TASK_NAME = "JRZInventorySync"
WATCH_NAME = "JRZInventorySyncWatch"
RUN_VALUE = "JRZInventorySync"


def _creation_flags() -> int:
    # CREATE_NO_WINDOW
    return 0x08000000 if os.name == "nt" else 0


def headless_command() -> str:
    if getattr(sys, "frozen", False):
        return f'"{sys.executable}" --headless'
    py = sys.executable
    if py.lower().endswith("python.exe"):
        pyw = py[:-10] + "pythonw.exe"
        if os.path.exists(pyw):
            py = pyw
    import utils.constants as c
    script = os.path.join(c.BASE_DIR, "main.py")
    if not os.path.exists(script):
        script = os.path.abspath(sys.argv[0])
    return f'"{py}" "{script}" --headless'


def gui_command() -> str:
    if getattr(sys, "frozen", False):
        return f'"{sys.executable}" --autostart-visible'
    py = sys.executable
    if py.lower().endswith("python.exe"):
        pyw = py[:-10] + "pythonw.exe"
        if os.path.exists(pyw):
            py = pyw
    import utils.constants as c
    script = os.path.join(c.BASE_DIR, "main.py")
    if not os.path.exists(script):
        script = os.path.abspath(sys.argv[0])
    return f'"{py}" "{script}" --autostart-visible'


def _run(args: list[str]) -> subprocess.CompletedProcess:
    return subprocess.run(
        args,
        capture_output=True,
        text=True,
        creationflags=_creation_flags(),
        shell=False,
    )


def _run_elevated_schtasks_batch(commands: list[str]) -> bool:
    """Pide UAC una vez y ejecuta schtasks elevados."""
    import tempfile

    bat = os.path.join(tempfile.gettempdir(), "jrz_sync_startup_task.bat")
    lines = ["@echo off"] + commands + ["exit /b %ERRORLEVEL%"]
    with open(bat, "w", encoding="utf-8") as f:
        f.write("\r\n".join(lines) + "\r\n")

    # ShellExecute "runas" — Wait via PowerShell
    ps = (
        f"$p = Start-Process -FilePath '{bat}' -Verb RunAs -Wait -PassThru; "
        f"exit $p.ExitCode"
    )
    r = subprocess.run(
        ["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-Command", ps],
        capture_output=True,
        text=True,
        creationflags=_creation_flags(),
    )
    try:
        os.remove(bat)
    except OSError:
        pass
    return r.returncode == 0


def task_exists(name: str = TASK_NAME) -> bool:
    r = _run(["schtasks", "/Query", "/TN", name])
    return r.returncode == 0


def is_enabled() -> bool:
    return task_exists(TASK_NAME)


def _set_run_key() -> None:
    """Abre la ventana visible al iniciar sesión de usuario en Windows."""
    try:
        key = winreg.OpenKey(
            winreg.HKEY_CURRENT_USER,
            r"Software\Microsoft\Windows\CurrentVersion\Run",
            0,
            winreg.KEY_WRITE,
        )
        winreg.SetValueEx(key, RUN_VALUE, 0, winreg.REG_SZ, gui_command())
        winreg.CloseKey(key)
    except OSError:
        pass


def _remove_run_key() -> None:
    try:
        key = winreg.OpenKey(
            winreg.HKEY_CURRENT_USER,
            r"Software\Microsoft\Windows\CurrentVersion\Run",
            0,
            winreg.KEY_WRITE,
        )
        try:
            winreg.DeleteValue(key, RUN_VALUE)
        except FileNotFoundError:
            pass
        winreg.CloseKey(key)
    except OSError:
        pass


def _create_args(name: str, schedule: list[str]) -> list[str]:
    return [
        "schtasks",
        "/Create",
        "/TN",
        name,
        "/TR",
        headless_command(),
        *schedule,
        "/RU",
        "SYSTEM",
        "/RL",
        "HIGHEST",
        "/F",
    ]


def set_enabled(enable: bool) -> tuple[bool, str]:
    """
    Activa/desactiva arranque al encender (sin login).
    Devuelve (ok, mensaje).
    """
    if enable:
        create_boot = _create_args(TASK_NAME, ["/SC", "ONSTART"])
        # Si el proceso murió o el PC se quedó en login, reintenta cada 15 min.
        create_watch = _create_args(WATCH_NAME, ["/SC", "MINUTE", "/MO", "15"])

        r1 = _run(create_boot)
        r2 = _run(create_watch)
        if r1.returncode == 0 and r2.returncode == 0:
            _set_run_key()
            return True, "Arranque activado (segundo plano al encender + ventana al iniciar sesión)."

        # Sin admin → UAC (una sola vez)
        tr = headless_command()
        ok = _run_elevated_schtasks_batch(
            [
                f'schtasks /Create /TN "{TASK_NAME}" /TR {tr} /SC ONSTART /RU SYSTEM /RL HIGHEST /F',
                f'schtasks /Create /TN "{WATCH_NAME}" /TR {tr} /SC MINUTE /MO 15 /RU SYSTEM /RL HIGHEST /F',
            ]
        )
        if ok and is_enabled():
            _set_run_key()
            return True, "Arranque activado (segundo plano al encender + ventana al iniciar sesión)."

        detail = (r1.stderr or r1.stdout or "").strip() or "Se necesita permiso de administrador."
        return False, f"No se pudo crear la tarea de arranque: {detail}"

    # Desactivar
    deleted = True
    for name in (TASK_NAME, WATCH_NAME):
        r = _run(["schtasks", "/Delete", "/TN", name, "/F"])
        if r.returncode != 0 and task_exists(name):
            ok = _run_elevated_schtasks_batch([f'schtasks /Delete /TN "{name}" /F'])
            if not ok:
                deleted = False
    _remove_run_key()
    if deleted or not is_enabled():
        return True, "Arranque automático desactivado."
    return False, "No se pudo quitar la tarea de arranque (prueba como administrador)."
