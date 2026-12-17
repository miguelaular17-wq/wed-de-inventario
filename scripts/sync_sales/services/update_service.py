import json
import os
import ssl
import subprocess
import sys
import tempfile
import urllib.error
import urllib.parse
import urllib.request

from config.config_manager import ConfigManager
from utils.constants import APP_VERSION, BASE_DIR, DEFAULT_SYNC_TOKEN, DEFAULT_UPDATE_URL
from utils.logger import AppLogger


class UpdateService:
    """Trae credenciales de la nube y actualiza el paquete onedir desde la web."""

    @staticmethod
    def _base_url():
        cfg = ConfigManager()
        return (cfg.get("update_url") or DEFAULT_UPDATE_URL).rstrip("/")

    @staticmethod
    def _token():
        cfg = ConfigManager()
        return (cfg.get("sync_token") or DEFAULT_SYNC_TOKEN or "").strip()

    @staticmethod
    def _url(path):
        token = UpdateService._token()
        if not token:
            raise RuntimeError("Falta sync_token en la configuración.")
        base = UpdateService._base_url()
        url = f"{base}{path}"
        if "token=" not in url:
            sep = "&" if "?" in url else "?"
            url = f"{url}{sep}token={urllib.parse.quote(token)}"
        return url, token

    @staticmethod
    def _get(path, timeout=30):
        url, token = UpdateService._url(path)
        req = urllib.request.Request(
            url,
            headers={
                "X-Sync-Token": token,
                "User-Agent": f"JRZ-TECH-Sync/{APP_VERSION}",
                "Accept": "application/json,application/octet-stream",
            },
        )
        ctx = ssl.create_default_context()
        with urllib.request.urlopen(req, timeout=timeout, context=ctx) as resp:
            return resp.read(), resp.headers

    @staticmethod
    def bootstrap():
        """Descarga web_db desde la web y la guarda en config.json."""
        logger = AppLogger.get_logger()
        try:
            raw, _ = UpdateService._get("/sync-desktop/bootstrap")
            data = json.loads(raw.decode("utf-8"))
        except Exception as e:
            if "404" in str(e) or "Not Found" in str(e):
                return None
            logger.warning(f"[Nube] No se pudo integrar la BDD desde la web: {e}")
            return None

        if not data.get("ok"):
            logger.warning("[Nube] Respuesta bootstrap inválida.")
            return None

        cfg = ConfigManager()
        web = data.get("web_db") or {}
        if web.get("host") and web.get("user"):
            actual = dict(cfg.get("web_db") or {})
            actual.update({
                "host": web.get("host"),
                "port": int(web.get("port") or 5432),
                "database": web.get("database") or "postgres",
                "user": web.get("user"),
                "password": web.get("password") or "",
            })
            cfg.set("web_db", actual)
            cfg.save_config()
            logger.info("[Nube] Credenciales de la base web integradas desde el servidor.")
        else:
            logger.warning("[Nube] El servidor no envió web_db completo.")

        return data

    @staticmethod
    def check_update():
        logger = AppLogger.get_logger()
        try:
            raw, _ = UpdateService._get("/sync-desktop/manifest")
            data = json.loads(raw.decode("utf-8"))
        except Exception as e:
            if "404" not in str(e) and "Not Found" not in str(e):
                logger.warning(f"[Update] No se pudo consultar versión: {e}")
            return {"available": False, "error": str(e), "current": APP_VERSION}

        remote = str(data.get("version") or "0.0.0").strip()
        return {
            "available": UpdateService._is_newer(remote, APP_VERSION),
            "version": remote,
            "notes": data.get("notes") or "",
            "download_url": data.get("download_url") or "",
            "size": data.get("size") or 0,
            "current": APP_VERSION,
        }

    @staticmethod
    def _is_newer(remote, local):
        def parts(v):
            out = []
            for p in str(v).split("."):
                try:
                    out.append(int(p))
                except ValueError:
                    out.append(0)
            while len(out) < 3:
                out.append(0)
            return tuple(out[:3])

        return parts(remote) > parts(local)

    @staticmethod
    def _es_zip(path: str) -> bool:
        try:
            with open(path, "rb") as f:
                return f.read(4) == b"PK\x03\x04"
        except OSError:
            return False

    @staticmethod
    def download_and_apply(progress_cb=None):
        logger = AppLogger.get_logger()
        if not getattr(sys, "frozen", False):
            raise RuntimeError("La actualización automática solo aplica al .exe instalado.")

        info = UpdateService.check_update()
        if not info.get("available"):
            raise RuntimeError("No hay una versión nueva publicada.")

        def report(msg):
            if progress_cb:
                try:
                    progress_cb(msg)
                except Exception:
                    pass

        report("Descargando paquete...")

        url, token = UpdateService._url("/sync-desktop/download")
        req = urllib.request.Request(
            url,
            headers={
                "X-Sync-Token": token,
                "User-Agent": f"JRZ-TECH-Sync/{APP_VERSION}",
            },
        )
        ctx = ssl.create_default_context()
        tmp_dir = tempfile.mkdtemp(prefix="jrz_sync_upd_")
        descarga = os.path.join(tmp_dir, "paquete_descarga.bin")
        last_pct = -1
        with urllib.request.urlopen(req, timeout=600, context=ctx) as resp, open(descarga, "wb") as out:
            total = int(resp.headers.get("Content-Length") or 0)
            done = 0
            while True:
                chunk = resp.read(256 * 1024)
                if not chunk:
                    break
                out.write(chunk)
                done += len(chunk)
                if total > 0:
                    pct = min(100, int(done * 100 / total))
                    # Solo cada 1%: evita saturar Tk con miles de after() y congelar la UI.
                    if pct != last_pct:
                        last_pct = pct
                        report(f"Descargando... {pct}%")

        if last_pct < 100:
            report("Descargando... 100%")

        if os.path.getsize(descarga) < 1_000_000:
            raise RuntimeError("El archivo descargado parece incompleto.")

        current = os.path.abspath(sys.executable)
        bat = os.path.join(BASE_DIR, "_aplicar_update.bat")
        es_zip = UpdateService._es_zip(descarga)

        if es_zip:
            zip_path = os.path.join(tmp_dir, "WinSyncService_Instalador.zip")
            os.replace(descarga, zip_path)
            ps1 = os.path.join(tmp_dir, "_aplicar_update.ps1")
            with open(ps1, "w", encoding="utf-8") as f:
                f.write(
                    "$ErrorActionPreference = 'Stop'\n"
                    f"$zip = {json.dumps(zip_path)}\n"
                    f"$dst = {json.dumps(BASE_DIR)}\n"
                    "$tmp = Join-Path $env:TEMP ('jrz_upd_' + [guid]::NewGuid().ToString())\n"
                    "New-Item -ItemType Directory -Path $tmp | Out-Null\n"
                    "Add-Type -AssemblyName System.IO.Compression.FileSystem\n"
                    "[System.IO.Compression.ZipFile]::ExtractToDirectory($zip, $tmp)\n"
                    "$raiz = $tmp\n"
                    "$kids = @(Get-ChildItem -LiteralPath $tmp)\n"
                    "if ($kids.Count -eq 1 -and $kids[0].PSIsContainer) { $raiz = $kids[0].FullName }\n"
                    "$keep = @('config.json','state.json','sync.log')\n"
                    "Get-ChildItem -LiteralPath $raiz -Force | ForEach-Object {\n"
                    "  if ($keep -contains $_.Name -or $_.Name -like 'sync.log*') { return }\n"
                    "  $target = Join-Path $dst $_.Name\n"
                    "  if ($_.PSIsContainer) {\n"
                    "    if (Test-Path -LiteralPath $target) {\n"
                    "      Remove-Item -LiteralPath $target -Recurse -Force -ErrorAction SilentlyContinue\n"
                    "    }\n"
                    "    Copy-Item -LiteralPath $_.FullName -Destination $target -Recurse -Force\n"
                    "  } else {\n"
                    "    Copy-Item -LiteralPath $_.FullName -Destination $target -Force\n"
                    "  }\n"
                    "}\n"
                    "Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue\n"
                )
            bat_body = (
                "@echo off\n"
                "setlocal\n"
                f'set "PS1={ps1}"\n'
                f'set "EXE={current}"\n'
                f'set "ZIP={zip_path}"\n'
                "set /a N=0\n"
                ":retry\n"
                "set /a N+=1\n"
                "timeout /t 2 /nobreak >nul\n"
                'powershell -NoProfile -ExecutionPolicy Bypass -File "%PS1%"\n'
                "if errorlevel 1 (\n"
                "  if %N% LSS 30 goto retry\n"
                "  exit /b 1\n"
                ")\n"
                'start "" "%EXE%"\n'
                'del /q "%ZIP%" >nul 2>&1\n'
                'del /q "%PS1%" >nul 2>&1\n'
                'del /q "%~f0" >nul 2>&1\n'
            )
        else:
            new_exe = os.path.join(tmp_dir, "WinSyncService_new.exe")
            os.replace(descarga, new_exe)
            bat_body = (
                "@echo off\n"
                "setlocal\n"
                f'set "SRC={new_exe}"\n'
                f'set "DST={current}"\n'
                "set /a N=0\n"
                ":retry\n"
                "set /a N+=1\n"
                "timeout /t 2 /nobreak >nul\n"
                'copy /y "%SRC%" "%DST%" >nul\n'
                "if errorlevel 1 (\n"
                "  if %N% LSS 30 goto retry\n"
                "  exit /b 1\n"
                ")\n"
                'start "" "%DST%"\n'
                'del /q "%SRC%" >nul 2>&1\n'
                'del /q "%~f0" >nul 2>&1\n'
            )

        with open(bat, "w", encoding="utf-8") as f:
            f.write(bat_body)

        report("Reiniciando con la nueva versión...")
        logger.info(f"[Update] Aplicando versión {info.get('version')}...")
        flags = 0
        if hasattr(subprocess, "DETACHED_PROCESS"):
            flags |= subprocess.DETACHED_PROCESS
        if hasattr(subprocess, "CREATE_NEW_PROCESS_GROUP"):
            flags |= subprocess.CREATE_NEW_PROCESS_GROUP
        subprocess.Popen(
            ["cmd", "/c", bat],
            cwd=BASE_DIR,
            close_fds=True,
            creationflags=flags,
            stdin=subprocess.DEVNULL,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        return True
