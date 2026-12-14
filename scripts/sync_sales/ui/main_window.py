import tkinter as tk
from tkinter import ttk, messagebox, scrolledtext
import sys
import os
import threading
from datetime import datetime, timedelta

from config.config_manager import ConfigManager
from config.sede_perfiles import cargar_perfil
from utils.logger import AppLogger
from utils.constants import APP_VERSION, APP_NAME, SEDES, SQL_SYNC_PASSWORD, SQL_SYNC_USER
from services.sync_service import SyncService
from services.periodicos import HORAS_POR_DEFECTO
from services.report_service import ReportService
from services.historico_service import HistoricoService
from services.autoheal_service import AutohealService
from services.price_service import PriceService
from services.codigos_compuestos_service import CodigosCompuestosService
from services.update_service import UpdateService
from database.sqlserver import SQLServerConnection
from database.postgres import PostgresConnection

# Paleta: carbón + teal (sin violeta)
C = {
    "bg": "#0c1220",
    "panel": "#141c2e",
    "panel2": "#1a2438",
    "border": "#2a3548",
    "accent": "#0d9488",
    "accent_hi": "#14b8a6",
    "accent_dim": "#0f766e",
    "success": "#34d399",
    "danger": "#f87171",
    "warning": "#fbbf24",
    "text": "#e8eef7",
    "text_dim": "#8b9bb4",
    "entry_bg": "#0f1726",
    "chip_on": "#0f3d3a",
    "chip_off": "#1a2438",
    "chip_on_b": "#14b8a6",
    "chip_off_b": "#2a3548",
}

BTN = {
    "primary": ("#0f766e", "#14b8a6", "#ffffff"),
    "success": ("#047857", "#059669", "#ffffff"),
    "warning": ("#b45309", "#d97706", "#ffffff"),
    "danger": ("#b91c1c", "#dc2626", "#ffffff"),
    "neutral": ("#243044", "#334155", "#e8eef7"),
    "ghost": ("#141c2e", "#1a2438", "#e8eef7"),
}


def _btn(parent, text, cmd, style="neutral", width=None):
    bg, hover, fg = BTN[style]
    kw = dict(
        text=text, command=cmd,
        bg=bg, fg=fg, activebackground=hover, activeforeground=fg,
        relief=tk.FLAT, cursor="hand2",
        font=("Segoe UI", 9, "bold"),
        padx=14, pady=7, bd=0,
        highlightthickness=1,
        highlightbackground=C["border"],
    )
    if width:
        kw["width"] = width
    btn = tk.Button(parent, **kw)
    btn.bind("<Enter>", lambda e, b=btn, h=hover: b.config(bg=h))
    btn.bind("<Leave>", lambda e, b=btn, g=bg: b.config(bg=g))
    return btn


class ModuleChip(tk.Frame):
    def __init__(self, parent, label, var, **kw):
        super().__init__(parent, **kw)
        self.var = var
        self.label_text = label
        self._paint()
        self.bind("<Button-1>", self._toggle)

    def _paint(self):
        for w in self.winfo_children():
            w.destroy()
        on = self.var.get()
        bg = C["chip_on"] if on else C["chip_off"]
        border = C["chip_on_b"] if on else C["chip_off_b"]
        self.config(bg=bg, highlightbackground=border, highlightthickness=1,
                    cursor="hand2", padx=12, pady=8)
        mark = "●" if on else "○"
        color = C["accent_hi"] if on else C["text_dim"]
        tk.Label(self, text=f"{mark}  {self.label_text}", bg=bg, fg=color,
                 font=("Segoe UI", 9, "bold" if on else "normal")).pack(anchor=tk.W)
        for child in self.winfo_children():
            child.bind("<Button-1>", self._toggle)

    def _toggle(self, _event=None):
        self.var.set(not self.var.get())
        self._paint()


class SyncAppUI:
    def __init__(self, root):
        self.root = root
        self.root.title(f"{APP_NAME}  ·  v{APP_VERSION}")
        self.root.config(bg=C["bg"])
        self._fit_to_screen()

        self.config = ConfigManager()
        self.sync_service = SyncService()
        self.stop_event = threading.Event()
        self._update_info = None

        self._build_ui()
        self.load_values_into_ui()

        AppLogger.set_gui_console(self.console)
        AppLogger.get_logger().info(f"{APP_NAME} v{APP_VERSION} listo.")
        self._tailing_log = False
        self.root.after(400, self._bootstrap_cloud)
        self.root.after(900, self._check_background_on_open)
        self.root.after(1200, self._check_update_silent)

    def _fit_to_screen(self):
        self.root.update_idletasks()
        sw = self.root.winfo_screenwidth()
        sh = self.root.winfo_screenheight()
        w = min(920, max(560, sw - 24))
        h = min(880, max(420, sh - 80))
        x = max(0, (sw - w) // 2)
        y = max(0, (sh - h) // 10)
        self.root.geometry(f"{w}x{h}+{x}+{y}")
        self.root.minsize(540, 360)
        self.root.resizable(True, True)

    def _build_ui(self):
        self._build_header()
        self._build_status_bar()

        style = ttk.Style()
        style.configure("Sync.TNotebook", background=C["bg"], borderwidth=0, tabmargins=(12, 8, 12, 0))
        style.configure(
            "Sync.TNotebook.Tab",
            background=C["panel"], foreground=C["text_dim"],
            padding=(18, 8), font=("Segoe UI", 9, "bold"), borderwidth=0,
        )
        style.map(
            "Sync.TNotebook.Tab",
            background=[("selected", C["accent_dim"])],
            foreground=[("selected", "#ffffff")],
        )
        style.configure(
            "Sync.TCombobox",
            fieldbackground=C["entry_bg"], background=C["panel2"],
            foreground=C["text"], arrowcolor=C["accent_hi"],
            bordercolor=C["border"], lightcolor=C["panel2"], darkcolor=C["panel2"],
            padding=4,
        )
        style.map(
            "Sync.TCombobox",
            fieldbackground=[("readonly", C["entry_bg"])],
            foreground=[("readonly", C["text"])],
            selectbackground=[("readonly", C["entry_bg"])],
            selectforeground=[("readonly", C["text"])],
        )
        self.root.option_add("*TCombobox*Listbox.background", C["panel"])
        self.root.option_add("*TCombobox*Listbox.foreground", C["text"])
        self.root.option_add("*TCombobox*Listbox.selectBackground", C["accent_dim"])
        self.root.option_add("*TCombobox*Listbox.selectForeground", "#ffffff")

        self.notebook = ttk.Notebook(self.root, style="Sync.TNotebook")
        self.notebook.pack(fill=tk.BOTH, expand=True, padx=10, pady=(6, 10))

        principal = tk.Frame(self.notebook, bg=C["bg"])
        self.notebook.add(principal, text="Principal")
        bar = tk.Frame(principal, bg=C["bg"])
        bar.pack(fill=tk.X, padx=12, pady=(10, 8))
        self.btn_sync = _btn(bar, "Iniciar sincronización", self.toggle_sync, "success", width=26)
        self.btn_sync.pack(side=tk.LEFT, padx=(0, 8))
        self.btn_save = _btn(bar, "Guardar", self.save_config_manual, "primary")
        self.btn_save.pack(side=tk.LEFT)
        tk.Label(
            bar, text="La consola muestra cada paso",
            bg=C["bg"], fg=C["text_dim"], font=("Segoe UI", 8),
        ).pack(side=tk.RIGHT)
        self._build_console(principal)

        conexion = tk.Frame(self.notebook, bg=C["bg"])
        self.notebook.add(conexion, text="Conexión")
        body = self._scroll_host(conexion)
        self._build_connection(body)
        self._build_modules(body)

    def _build_header(self):
        hdr = tk.Frame(self.root, bg=C["panel"], height=64)
        hdr.pack(fill=tk.X)
        hdr.pack_propagate(False)
        tk.Frame(hdr, bg=C["accent"], width=5).pack(side=tk.LEFT, fill=tk.Y)

        left = tk.Frame(hdr, bg=C["panel"])
        left.pack(side=tk.LEFT, fill=tk.Y, padx=16)
        tk.Label(left, text=APP_NAME, bg=C["panel"], fg=C["text"],
                 font=("Segoe UI", 14, "bold")).pack(anchor=tk.W, pady=(10, 0))
        tk.Label(left, text="Inventario y ventas · sincronización con la nube",
                 bg=C["panel"], fg=C["text_dim"],
                 font=("Segoe UI", 8)).pack(anchor=tk.W)

        right = tk.Frame(hdr, bg=C["panel"])
        right.pack(side=tk.RIGHT, padx=14)
        self.lbl_version = tk.Label(
            right, text=f"v{APP_VERSION}", bg=C["panel2"], fg=C["accent_hi"],
            font=("Segoe UI", 9, "bold"), padx=10, pady=4,
            highlightthickness=1, highlightbackground=C["accent_dim"],
        )
        self.lbl_version.pack(side=tk.LEFT, padx=(0, 8))
        self.btn_update = _btn(right, "Buscar actualización", self.check_update_manual, "ghost")
        self.btn_update.pack(side=tk.LEFT)

    def _build_status_bar(self):
        bar = tk.Frame(self.root, bg=C["panel2"], height=40)
        bar.pack(fill=tk.X)
        bar.pack_propagate(False)

        inner = tk.Frame(bar, bg=C["panel2"])
        inner.pack(side=tk.LEFT, fill=tk.Y, padx=16)

        self._dot_sql = tk.Label(inner, text="●", bg=C["panel2"], fg=C["text_dim"], font=("Segoe UI", 10))
        self._dot_sql.pack(side=tk.LEFT)
        self.lbl_sql_status = tk.Label(inner, text=" Profit: —", bg=C["panel2"], fg=C["text_dim"], font=("Segoe UI", 8))
        self.lbl_sql_status.pack(side=tk.LEFT, padx=(0, 16))

        self._dot_pg = tk.Label(inner, text="●", bg=C["panel2"], fg=C["text_dim"], font=("Segoe UI", 10))
        self._dot_pg.pack(side=tk.LEFT)
        self.lbl_pg_status = tk.Label(inner, text=" Nube: —", bg=C["panel2"], fg=C["text_dim"], font=("Segoe UI", 8))
        self.lbl_pg_status.pack(side=tk.LEFT, padx=(0, 16))

        self._dot_sync = tk.Label(inner, text="●", bg=C["panel2"], fg=C["danger"], font=("Segoe UI", 10))
        self._dot_sync.pack(side=tk.LEFT)
        self.lbl_sync_status = tk.Label(inner, text=" Detenida", bg=C["panel2"], fg=C["danger"], font=("Segoe UI", 8, "bold"))
        self.lbl_sync_status.pack(side=tk.LEFT)

        style = ttk.Style()
        style.theme_use("clam")
        style.configure("Dark.Horizontal.TProgressbar",
                        troughcolor=C["border"], background=C["accent"],
                        bordercolor=C["border"], lightcolor=C["accent"], darkcolor=C["accent"])
        self.progress = ttk.Progressbar(bar, style="Dark.Horizontal.TProgressbar",
                                        orient=tk.HORIZONTAL, mode="indeterminate", length=110)
        self.progress.pack(side=tk.RIGHT, padx=12, pady=8)
        _btn(bar, "Probar conexiones", self.test_connections, "neutral").pack(side=tk.RIGHT, padx=(0, 4), pady=5)

    def _scroll_host(self, parent):
        canvas = tk.Canvas(parent, bg=C["bg"], highlightthickness=0, bd=0)
        scroll = ttk.Scrollbar(parent, orient=tk.VERTICAL, command=canvas.yview)
        inner = tk.Frame(canvas, bg=C["bg"])
        window = canvas.create_window((0, 0), window=inner, anchor="nw")

        def _fit(_event=None):
            if getattr(canvas, "_fitting", False):
                return
            canvas._fitting = True
            try:
                width = max(canvas.winfo_width(), 1)
                canvas.itemconfigure(window, width=width)
                req = max(inner.winfo_reqheight(), 1)
                height = max(req, canvas.winfo_height())
                canvas.itemconfigure(window, height=height)
                canvas.configure(scrollregion=(0, 0, width, req))
            finally:
                canvas._fitting = False

        inner.bind("<Configure>", _fit)
        canvas.bind("<Configure>", _fit)
        canvas.configure(yscrollcommand=scroll.set)
        canvas.pack(side=tk.LEFT, fill=tk.BOTH, expand=True)
        scroll.pack(side=tk.RIGHT, fill=tk.Y)

        def _wheel(event):
            canvas.yview_scroll(int(-1 * (event.delta / 120)), "units")

        def _bind(_event):
            canvas.bind_all("<MouseWheel>", _wheel)

        def _unbind(_event):
            canvas.unbind_all("<MouseWheel>")

        canvas.bind("<Enter>", _bind)
        canvas.bind("<Leave>", _unbind)
        inner.bind("<Enter>", _bind)

        padded = tk.Frame(inner, bg=C["bg"])
        padded.pack(fill=tk.BOTH, expand=True, padx=14, pady=(4, 12))
        return padded

    def _caption(self, parent, text):
        tk.Label(parent, text=text.upper(), bg=C["bg"], fg=C["text_dim"],
                 font=("Segoe UI", 7, "bold")).pack(anchor=tk.W, pady=(12, 4))

    def _card(self, parent):
        f = tk.Frame(parent, bg=C["panel"], highlightbackground=C["border"], highlightthickness=1)
        f.pack(fill=tk.X, pady=(0, 4))
        return f

    def _lbl(self, parent, text):
        return tk.Label(parent, text=text, bg=C["panel"], fg=C["text_dim"], font=("Segoe UI", 8))

    def _entry(self, parent, var, width=22, show=None):
        kw = dict(
            textvariable=var, width=width,
            bg=C["entry_bg"], fg=C["text"], insertbackground=C["text"],
            relief=tk.FLAT, font=("Segoe UI", 9),
            highlightthickness=1, highlightbackground=C["border"], highlightcolor=C["accent"],
        )
        if show:
            kw["show"] = show
        return tk.Entry(parent, **kw)

    def _chk(self, parent, text, var, cmd=None):
        kw = dict(
            text=text, variable=var,
            bg=C["panel"], fg=C["text"],
            activebackground=C["panel"], activeforeground=C["accent_hi"],
            selectcolor=C["bg"], font=("Segoe UI", 8), cursor="hand2",
        )
        if cmd:
            kw["command"] = cmd
        return tk.Checkbutton(parent, **kw)

    def _build_connection(self, body):
        self._caption(body, "Conexión de la sede")
        outer = self._card(body)
        pad = tk.Frame(outer, bg=C["panel"])
        pad.pack(fill=tk.X, padx=16, pady=14)

        left = tk.Frame(pad, bg=C["panel"])
        left.pack(side=tk.LEFT, fill=tk.BOTH, expand=True)
        left.grid_columnconfigure(1, weight=1)

        def label(row, text):
            tk.Label(
                left, text=text, bg=C["panel"], fg=C["text_dim"],
                font=("Segoe UI", 8), anchor="w", width=16,
            ).grid(row=row, column=0, sticky="w", pady=5)

        label(0, "Sede")
        self.sede_var = tk.StringVar()
        self.sede_combo = ttk.Combobox(
            left, textvariable=self.sede_var, width=18, state="readonly",
            values=SEDES, style="Sync.TCombobox",
        )
        self.sede_combo.grid(row=0, column=1, sticky="w", pady=5)
        self.sede_combo.bind("<<ComboboxSelected>>", self.on_sede_changed)

        label(1, "Servidor Profit")
        self.sql_server_var = tk.StringVar()
        self._entry(left, self.sql_server_var, 32).grid(row=1, column=1, sticky="ew", pady=5)

        label(2, "Base local")
        self.sql_database_var = tk.StringVar()
        self._entry(left, self.sql_database_var, 32).grid(row=2, column=1, sticky="ew", pady=5)

        self.sql_auth_var = tk.BooleanVar(value=True)
        self._chk(left, "Autenticación de Windows", self.sql_auth_var, self.toggle_sql_auth).grid(
            row=3, column=1, sticky="w", pady=4,
        )

        self._sql_cred_row = tk.Frame(left, bg=C["panel"])
        self._sql_cred_row.grid(row=4, column=1, sticky="ew", pady=4)
        self._lbl(self._sql_cred_row, "Usuario").pack(side=tk.LEFT, padx=(0, 6))
        self.sql_user_var = tk.StringVar()
        self.sql_user_entry = self._entry(self._sql_cred_row, self.sql_user_var, 16)
        self.sql_user_entry.pack(side=tk.LEFT, padx=(0, 12))
        self._lbl(self._sql_cred_row, "Contraseña").pack(side=tk.LEFT, padx=(0, 6))
        self.sql_password_var = tk.StringVar()
        self.sql_password_entry = self._entry(self._sql_cred_row, self.sql_password_var, 16, show="*")
        self.sql_password_entry.pack(side=tk.LEFT)

        self.startup_var = tk.BooleanVar()
        self._chk(
            left,
            "Iniciar al encender (aunque esté en login)",
            self.startup_var,
            self.on_startup_changed,
        ).grid(row=5, column=1, sticky="w", pady=(6, 0))
        tk.Label(
            left,
            text="Corre en segundo plano al arrancar el PC, sin necesidad de iniciar sesión.",
            bg=C["panel"],
            fg=C["text_dim"],
            font=("Segoe UI", 8),
            wraplength=420,
            justify=tk.LEFT,
        ).grid(row=6, column=1, sticky="w", pady=(0, 4))

        right = tk.Frame(pad, bg=C["panel2"], highlightbackground=C["border"], highlightthickness=1)
        right.pack(side=tk.RIGHT, padx=(18, 0), anchor=tk.N)
        box = tk.Frame(right, bg=C["panel2"])
        box.pack(padx=16, pady=12)
        tk.Label(box, text="NUBE", bg=C["panel2"], fg=C["accent_hi"],
                 font=("Segoe UI", 7, "bold")).pack(anchor=tk.W)
        self.lbl_cloud = tk.Label(
            box, text="Integrada\nautomáticamente",
            bg=C["panel2"], fg=C["text"], justify=tk.LEFT,
            font=("Segoe UI", 9),
        )
        self.lbl_cloud.pack(anchor=tk.W, pady=(4, 10))
        tk.Frame(box, bg=C["border"], height=1).pack(fill=tk.X, pady=(0, 8))
        tk.Label(box, text="INTERVALO", bg=C["panel2"], fg=C["text_dim"],
                 font=("Segoe UI", 7, "bold")).pack()
        self.interval_var = tk.IntVar()
        tk.Entry(
            box, textvariable=self.interval_var, width=4,
            bg=C["entry_bg"], fg=C["text"], insertbackground=C["text"],
            relief=tk.FLAT, font=("Segoe UI", 16, "bold"), justify=tk.CENTER,
            highlightthickness=1, highlightbackground=C["border"], highlightcolor=C["accent"],
        ).pack(pady=(4, 0))
        tk.Label(box, text="minutos", bg=C["panel2"], fg=C["text_dim"], font=("Segoe UI", 7)).pack()

    def _hours_entry(self, parent, var):
        return tk.Entry(
            parent, textvariable=var, width=4,
            bg=C["entry_bg"], fg=C["text"], insertbackground=C["text"],
            relief=tk.FLAT, font=("Segoe UI", 11, "bold"), justify=tk.CENTER,
            highlightthickness=1, highlightbackground=C["border"], highlightcolor=C["accent"],
        )

    def _module_shell(self, parent, title, hint):
        card = tk.Frame(parent, bg=C["panel"], highlightbackground=C["border"], highlightthickness=1)
        card.pack(fill=tk.BOTH, expand=True)
        head = tk.Frame(card, bg=C["panel2"])
        head.pack(fill=tk.X)
        tk.Label(head, text=title, bg=C["panel2"], fg=C["text"],
                 font=("Segoe UI", 10, "bold"), padx=14, pady=8).pack(side=tk.LEFT)
        tk.Label(head, text=hint, bg=C["panel2"], fg=C["text_dim"],
                 font=("Segoe UI", 8), padx=14).pack(side=tk.RIGHT)
        body = tk.Frame(card, bg=C["panel"])
        body.pack(fill=tk.BOTH, expand=True, padx=14, pady=12)
        return card, body

    def _show_module(self, name):
        for key, frame in self._mod_frames.items():
            if key == name:
                frame.pack(fill=tk.BOTH, expand=True)
            else:
                frame.pack_forget()
        for key, btn in self._mod_btns.items():
            on = key == name
            bg = C["accent_dim"] if on else C["panel"]
            fg = "#ffffff" if on else C["text_dim"]
            btn._idle = bg
            btn.config(bg=bg, fg=fg, activebackground=C["accent"] if on else C["panel2"], activeforeground=fg)

    def _module_button(self, parent, name):
        btn = tk.Button(
            parent, text=name, command=lambda n=name: self._show_module(n),
            bg=C["panel"], fg=C["text_dim"], activebackground=C["panel2"], activeforeground=C["text"],
            relief=tk.FLAT, cursor="hand2", font=("Segoe UI", 8, "bold"),
            padx=6, pady=7, bd=0,
            highlightthickness=1, highlightbackground=C["border"],
        )
        btn._idle = C["panel"]
        btn.bind("<Enter>", lambda e, b=btn: b.config(bg=C["accent"]))
        btn.bind("<Leave>", lambda e, b=btn: b.config(bg=b._idle))
        return btn

    def _build_modules(self, parent):
        self._module_vars = {}
        self._module_cards = {}
        self._timer2_vars = {}
        self._timer2_cards = {}
        self._mod_frames = {}
        self._mod_btns = {}
        ayer = (datetime.now() - timedelta(days=1)).strftime("%Y-%m-%d")

        self._caption(parent, "Módulos")
        bar = tk.Frame(parent, bg=C["panel"], highlightbackground=C["border"], highlightthickness=1)
        bar.pack(fill=tk.X, pady=(0, 8))
        host = tk.Frame(parent, bg=C["bg"])
        host.pack(fill=tk.BOTH, expand=True)

        nombres = ["Stock", "Precios", "Cobranzas", "Compras", "Ventas", "Ajustes", "Cuadres", "Herramientas"]
        for i, name in enumerate(nombres):
            btn = self._module_button(bar, name)
            btn.grid(row=0, column=i, padx=3, pady=4, sticky="ew")
            self._mod_btns[name] = btn
            page = tk.Frame(host, bg=C["bg"])
            self._mod_frames[name] = page
            bar.grid_columnconfigure(i, weight=1)

        simples = [
            ("Stock", "Existencias de la sede. Categorías: opción aparte (Doral ON por defecto).", "sync_stock", "interval_stock_horas"),
            ("Precios", "Lista de precios", "sync_precios", "interval_precios_horas"),
            ("Cobranzas", "Cuentas por cobrar", "sync_cobranzas", "interval_cobranzas_horas"),
            ("Compras", "Últimas compras y costo", "sync_compras", "interval_compras_horas"),
        ]
        self._interval_modulos_vars = {}
        for title, hint, key, horas_key in simples:
            var = tk.BooleanVar()
            self._module_vars[key] = var
            _card, body = self._module_shell(self._mod_frames[title], title, hint)
            chip = ModuleChip(body, label="Al abrir el día", var=var, bg=C["panel"])
            chip.pack(fill=tk.X, pady=(0, 4))
            self._module_cards[key] = chip

            per = tk.BooleanVar()
            self._timer2_vars[f"{key}_periodico"] = per
            chip_per = ModuleChip(body, label="Periódica", var=per, bg=C["panel"])
            chip_per.pack(fill=tk.X)
            self._timer2_cards[f"{key}_periodico"] = chip_per
            row = tk.Frame(body, bg=C["panel"]); row.pack(fill=tk.X, pady=(8, 0))
            self._lbl(row, "Cada").pack(side=tk.LEFT, padx=(0, 6))
            horas_var = tk.IntVar(value=HORAS_POR_DEFECTO)
            self._interval_modulos_vars[horas_key] = horas_var
            self._hours_entry(row, horas_var).pack(side=tk.LEFT, padx=(0, 4))
            self._lbl(row, "horas").pack(side=tk.LEFT)
            if key == "sync_stock":
                cat = tk.BooleanVar()
                self._module_vars["sync_categorias"] = cat
                chip_cat = ModuleChip(
                    body,
                    label="Actualizar categorías / subcategorías",
                    var=cat,
                    bg=C["panel"],
                )
                chip_cat.pack(fill=tk.X, pady=(10, 0))
                self._module_cards["sync_categorias"] = chip_cat
                self.btn_update_categorias = _btn(
                    body,
                    "Actualizar categorías ahora",
                    self.run_categorias,
                    "neutral",
                )
                self.btn_update_categorias.pack(anchor=tk.W, pady=(12, 0))
            if key == "sync_precios":
                self.btn_update_prices = _btn(body, "Actualizar precios ahora", self.run_prices, "neutral")
                self.btn_update_prices.pack(anchor=tk.W, pady=(12, 0))
                self.btn_codigos_compuestos = _btn(
                    body,
                    "Verificar códigos compuestos (Suite vs web)",
                    self.run_codigos_compuestos,
                    "warning",
                )
                self.btn_codigos_compuestos.pack(anchor=tk.W, pady=(8, 0))
                self.btn_separar_compuestos = _btn(
                    body,
                    "Separar conflictos en la web",
                    self.run_separar_compuestos,
                    "danger",
                )
                self.btn_separar_compuestos.pack(anchor=tk.W, pady=(8, 0))

        self.sync_stock_var = self._module_vars["sync_stock"]
        self.sync_precios_var = self._module_vars["sync_precios"]
        self.sync_cobranzas_var = self._module_vars["sync_cobranzas"]
        self.sync_compras_var = self._module_vars["sync_compras"]

        # Ventas
        _card, inner = self._module_shell(self._mod_frames["Ventas"], "Ventas", "Detalle de facturas")
        v_dia = tk.BooleanVar()
        v_per = tk.BooleanVar()
        self._module_vars["inicio_dia_ventas_detalle"] = v_dia
        self._timer2_vars["sync_ventas_detalle"] = v_per
        c1 = ModuleChip(inner, label="Al abrir el día", var=v_dia, bg=C["panel"])
        c1.pack(fill=tk.X, pady=(0, 4))
        c2 = ModuleChip(inner, label="Periódica", var=v_per, bg=C["panel"])
        c2.pack(fill=tk.X)
        self._module_cards["inicio_dia_ventas_detalle"] = c1
        self._timer2_cards["sync_ventas_detalle"] = c2
        row = tk.Frame(inner, bg=C["panel"]); row.pack(fill=tk.X, pady=(8, 0))
        self._lbl(row, "Cada").pack(side=tk.LEFT, padx=(0, 6))
        self.interval_ventas_var = tk.IntVar(value=3)
        self._hours_entry(row, self.interval_ventas_var).pack(side=tk.LEFT, padx=(0, 4))
        self._lbl(row, "horas").pack(side=tk.LEFT)
        row2 = tk.Frame(inner, bg=C["panel"]); row2.pack(fill=tk.X, pady=(8, 0))
        self._lbl(row2, "Desde").pack(side=tk.LEFT, padx=(0, 6))
        self.fecha_ventas_var = tk.StringVar(value=ayer)
        self._entry(row2, self.fecha_ventas_var, 12).pack(side=tk.LEFT, padx=(0, 8))
        self.btn_fecha_ventas = _btn(row2, "Actualizar", lambda: self.run_actualizar_fecha("ventas"), "primary")
        self.btn_fecha_ventas.pack(side=tk.LEFT)

        # Ajustes
        _card, inner = self._module_shell(self._mod_frames["Ajustes"], "Ajustes", "Traslados e inventario")
        a_dia = tk.BooleanVar()
        a_per = tk.BooleanVar()
        self._module_vars["inicio_dia_ajustes"] = a_dia
        self._timer2_vars["sync_ajustes"] = a_per
        c1 = ModuleChip(inner, label="Al abrir el día", var=a_dia, bg=C["panel"])
        c1.pack(fill=tk.X, pady=(0, 4))
        c2 = ModuleChip(inner, label="Periódica", var=a_per, bg=C["panel"])
        c2.pack(fill=tk.X)
        self._module_cards["inicio_dia_ajustes"] = c1
        self._timer2_cards["sync_ajustes"] = c2
        row = tk.Frame(inner, bg=C["panel"]); row.pack(fill=tk.X, pady=(8, 0))
        self._lbl(row, "Cada").pack(side=tk.LEFT, padx=(0, 6))
        self.interval_ajustes_var = tk.IntVar(value=3)
        self._hours_entry(row, self.interval_ajustes_var).pack(side=tk.LEFT, padx=(0, 4))
        self._lbl(row, "horas").pack(side=tk.LEFT)
        row2 = tk.Frame(inner, bg=C["panel"]); row2.pack(fill=tk.X, pady=(8, 0))
        self._lbl(row2, "Desde").pack(side=tk.LEFT, padx=(0, 6))
        self.fecha_ajustes_var = tk.StringVar(value=ayer)
        self._entry(row2, self.fecha_ajustes_var, 12).pack(side=tk.LEFT, padx=(0, 8))
        self.btn_fecha_ajustes = _btn(row2, "Actualizar", lambda: self.run_actualizar_fecha("ajustes"), "primary")
        self.btn_fecha_ajustes.pack(side=tk.LEFT)

        # Cuadres de caja
        _card, inner = self._module_shell(
            self._mod_frames["Cuadres"],
            "Cuadres",
            "Ingresos por caja; re-sube desde una fecha hasta hoy",
        )
        c_per = tk.BooleanVar()
        self._timer2_vars["sync_cuadres_caja"] = c_per
        c2 = ModuleChip(inner, label="Periódica (también al abrir el día)", var=c_per, bg=C["panel"])
        c2.pack(fill=tk.X)
        self._timer2_cards["sync_cuadres_caja"] = c2
        row = tk.Frame(inner, bg=C["panel"]); row.pack(fill=tk.X, pady=(8, 0))
        self._lbl(row, "Cada").pack(side=tk.LEFT, padx=(0, 6))
        self.interval_cuadres_var = tk.IntVar(value=HORAS_POR_DEFECTO)
        self._interval_modulos_vars["interval_cuadres_horas"] = self.interval_cuadres_var
        self._hours_entry(row, self.interval_cuadres_var).pack(side=tk.LEFT, padx=(0, 4))
        self._lbl(row, "horas").pack(side=tk.LEFT)
        row2 = tk.Frame(inner, bg=C["panel"]); row2.pack(fill=tk.X, pady=(8, 0))
        self._lbl(row2, "Desde").pack(side=tk.LEFT, padx=(0, 6))
        self.fecha_cuadres_var = tk.StringVar(value=ayer)
        self._entry(row2, self.fecha_cuadres_var, 12).pack(side=tk.LEFT, padx=(0, 8))
        self.btn_fecha_cuadres = _btn(row2, "Re-subir", lambda: self.run_actualizar_fecha("cuadres"), "primary")
        self.btn_fecha_cuadres.pack(side=tk.LEFT)

        self.inicio_dia_ventas_detalle_var = self._module_vars["inicio_dia_ventas_detalle"]
        self.inicio_dia_ajustes_var = self._module_vars["inicio_dia_ajustes"]
        self.sync_ventas_detalle_var = self._timer2_vars["sync_ventas_detalle"]
        self.sync_ajustes_var = self._timer2_vars["sync_ajustes"]
        self.sync_cuadres_caja_var = self._timer2_vars["sync_cuadres_caja"]
        self.interval_detalle_var = self.interval_ventas_var
        self.fecha_manual_var = self.fecha_ventas_var
        self.funcion_manual_var = tk.StringVar(value="Ventas detalladas")
        self.btn_fecha = self.btn_fecha_ventas

        # Herramientas
        _card, inner = self._module_shell(self._mod_frames["Herramientas"], "Herramientas", "No suben datos solas")
        row = tk.Frame(inner, bg=C["panel"]); row.pack(fill=tk.X)
        self.btn_report = _btn(row, "Reporte", self.run_report, "neutral")
        self.btn_report.pack(side=tk.LEFT, padx=(0, 6))
        self.btn_historico = _btn(row, "Histórico", self.run_historico, "neutral")
        self.btn_historico.pack(side=tk.LEFT, padx=(0, 6))
        self.btn_auto_heal = _btn(row, "Reparar códigos", self.run_auto_heal, "warning")
        self.btn_auto_heal.pack(side=tk.LEFT)
        self._show_module("Stock")

    def _build_console(self, body):
        outer = tk.Frame(body, bg=C["border"], highlightbackground=C["accent_dim"], highlightthickness=1)
        outer.pack(fill=tk.BOTH, expand=True, padx=12, pady=(0, 12))
        hdr = tk.Frame(outer, bg="#080d18", height=28)
        hdr.pack(fill=tk.X)
        hdr.pack_propagate(False)
        tk.Label(hdr, text="●", bg="#080d18", fg=C["accent_hi"],
                 font=("Segoe UI", 8)).pack(side=tk.LEFT, padx=(10, 0))
        tk.Label(hdr, text="Consola", bg="#080d18", fg=C["text_dim"],
                 font=("Segoe UI", 8)).pack(side=tk.LEFT, padx=(4, 0))
        self.console = scrolledtext.ScrolledText(
            outer, wrap=tk.WORD, font=("Consolas", 9),
            bg="#080d18", fg="#5eead4", insertbackground="#5eead4",
            selectbackground=C["accent_dim"], relief=tk.FLAT, padx=12, pady=10,
            undo=False, maxundo=0,
        )
        self.console.pack(fill=tk.BOTH, expand=True)

    # ── Config ────────────────────────────────────────────────────────────
    def load_values_into_ui(self):
        self.sede_var.set(self.config.get("sede", "JRZ"))
        billing = self.config.get("billing_db", {})
        self.sql_server_var.set(billing.get("server", ""))
        self.sql_database_var.set(billing.get("database", ""))
        self._aplicar_login_sql()
        self.interval_var.set(int(self.config.get("interval_seconds", 60) / 60))
        self.startup_var.set(self.is_startup_enabled())
        for key, var in self._module_vars.items():
            default = False if key == "sync_categorias" else True
            var.set(self.config.get(key, default))
            self._module_cards[key]._paint()
        for key, var in self._timer2_vars.items():
            # Stock/precios/etc. periódicos: ON por defecto (antes False).
            default_per = key.endswith("_periodico")
            var.set(self.config.get(key, default_per))
            self._timer2_cards[key]._paint()
        horas = max(1, int(self.config.get("interval_detalle", 10800) / 3600))
        self.interval_ventas_var.set(int(self.config.get("interval_ventas_horas", horas)))
        self.interval_ajustes_var.set(int(self.config.get("interval_ajustes_horas", horas)))
        for horas_key, var in self._interval_modulos_vars.items():
            var.set(int(self.config.get(horas_key) or HORAS_POR_DEFECTO))
        if self.config.web_db_ready():
            self.lbl_cloud.config(text="Integrada\n(lista)")
        self._aplicar_perfil_sede()

    def on_sede_changed(self, _event=None):
        self._aplicar_perfil_sede()

    def _aplicar_perfil_sede(self):
        sede = self.sede_var.get().strip().upper()
        perfil = cargar_perfil(sede)
        if not perfil:
            AppLogger.get_logger().warning(
                f"Sede {sede}: no hay JSON con su servidor y su base."
            )
            return

        billing = dict(perfil.get("billing_db") or {})
        self.sql_server_var.set(billing.get("server") or "")
        self.sql_database_var.set(billing.get("database") or "")
        self.sql_auth_var.set(bool(billing.get("trusted_connection", False)))
        self.sql_user_var.set(billing.get("user") or SQL_SYNC_USER)
        self.sql_password_var.set(billing.get("password") or SQL_SYNC_PASSWORD)
        self.toggle_sql_auth()

        segundos = int(perfil.get("interval_seconds") or 0)
        if segundos > 0:
            self.interval_var.set(max(1, segundos // 60))

        for key, var in self._module_vars.items():
            if key in perfil:
                var.set(bool(perfil[key]))
                card = self._module_cards.get(key)
                if card:
                    card._paint()
                # Persistir flags del perfil (p. ej. sync_stock en TecnoHouse).
                self.config.set(key, bool(perfil[key]))
        for key, var in self._timer2_vars.items():
            if key in perfil:
                var.set(bool(perfil[key]))
                card = self._timer2_cards.get(key)
                if card:
                    card._paint()
                self.config.set(key, bool(perfil[key]))

        if perfil.get("interval_detalle"):
            horas = max(1, int(perfil["interval_detalle"]) // 3600)
            self.interval_ventas_var.set(horas)
            self.interval_ajustes_var.set(horas)

        # Intervalos en horas de módulos periódicos (stock = 1 h por defecto en todas).
        for horas_key, var in self._interval_modulos_vars.items():
            if horas_key in perfil:
                horas_mod = max(1, int(perfil[horas_key]))
                var.set(horas_mod)
                self.config.set(horas_key, horas_mod)

        guardado = dict(self.config.get("billing_db") or {})
        for clave in ("driver", "server", "database", "trusted_connection", "query", "user", "password"):
            if clave in billing:
                guardado[clave] = billing[clave]
        self.config.set("billing_db", guardado)
        self.config.set("sede", sede)
        if segundos > 0:
            self.config.set("interval_seconds", segundos)
        if "sync_stock_periodico" in perfil:
            self.config.set("sync_stock_periodico", bool(perfil["sync_stock_periodico"]))
        self.config.save_config()
        AppLogger.get_logger().info(
            f"Sede {sede}: {guardado.get('server')} / {guardado.get('database')}"
        )

    def _aplicar_login_sql(self):
        """Todas las sedes entran con el mismo usuario de SQL Server."""
        self.sql_auth_var.set(False)
        self.sql_user_var.set(SQL_SYNC_USER)
        self.sql_password_var.set(SQL_SYNC_PASSWORD)
        self.toggle_sql_auth()

    def toggle_sql_auth(self):
        windows = bool(self.sql_auth_var.get())
        if windows:
            self._sql_cred_row.grid_remove()
        else:
            self._sql_cred_row.grid()
        state = tk.DISABLED if windows else tk.NORMAL
        self.sql_user_entry.config(state=state)
        self.sql_password_entry.config(state=state)

    def is_startup_enabled(self):
        try:
            from utils.startup_task import is_enabled
            if is_enabled():
                return True
        except Exception:
            pass
        # Compatibilidad: instalaciones viejas con HKCU\Run
        try:
            import winreg
            key = winreg.OpenKey(
                winreg.HKEY_CURRENT_USER,
                r"Software\Microsoft\Windows\CurrentVersion\Run",
                0,
                winreg.KEY_READ,
            )
            winreg.QueryValueEx(key, "JRZInventorySync")
            winreg.CloseKey(key)
            return True
        except Exception:
            return False

    def on_startup_changed(self):
        enable = self.startup_var.get()
        try:
            from utils.startup_task import set_enabled
            ok, msg = set_enabled(enable)
            if ok:
                AppLogger.get_logger().info(msg)
                messagebox.showinfo("Inicio automático", msg)
            else:
                AppLogger.get_logger().error(msg)
                messagebox.showerror("Inicio automático", msg)
                self.startup_var.set(not enable)
        except Exception as e:
            AppLogger.get_logger().error(f"Error inicio automático: {e}")
            messagebox.showerror("Inicio automático", str(e))
            self.startup_var.set(not enable)

    def save_ui_values_to_config(self):
        self.config.set("sede", self.sede_var.get())
        billing = self.config.get("billing_db")
        billing["server"] = self.sql_server_var.get().strip()
        billing["database"] = self.sql_database_var.get().strip()
        billing["trusted_connection"] = self.sql_auth_var.get()
        if not billing["trusted_connection"]:
            billing["user"] = self.sql_user_var.get().strip()
            billing["password"] = self.sql_password_var.get().strip()
        self.config.set("billing_db", billing)
        for key, var in self._module_vars.items():
            self.config.set(key, var.get())
        for key, var in self._timer2_vars.items():
            self.config.set(key, var.get())
        try:
            val = self.interval_var.get()
            if val > 0:
                self.config.set("interval_seconds", val * 60)
        except Exception:
            pass
        try:
            hv = int(self.interval_ventas_var.get())
            ha = int(self.interval_ajustes_var.get())
            if hv > 0:
                self.config.set("interval_ventas_horas", hv)
            if ha > 0:
                self.config.set("interval_ajustes_horas", ha)
            base = hv if hv > 0 else ha
            if base > 0:
                self.config.set("interval_detalle", base * 3600)
        except Exception:
            pass
        for horas_key, var in self._interval_modulos_vars.items():
            try:
                horas = int(var.get())
            except Exception:
                continue
            if horas > 0:
                self.config.set(horas_key, horas)
        self.config.save_config()
        return True

    def save_config_manual(self):
        if self.save_ui_values_to_config():
            messagebox.showinfo("Guardado", "Configuración guardada.")

    # ── Nube / update ─────────────────────────────────────────────────────
    def _bootstrap_cloud(self):
        def worker():
            self.root.after(0, lambda: self.lbl_cloud.config(text="Integrando…"))
            data = UpdateService.bootstrap()
            if data and self.config.web_db_ready():
                self.root.after(0, lambda: self.lbl_cloud.config(text="Integrada\ndesde la web"))
            elif self.config.web_db_ready():
                self.root.after(0, lambda: self.lbl_cloud.config(text="Integrada\n(local)"))
            else:
                self.root.after(0, lambda: self.lbl_cloud.config(text="Sin nube\n(revisa token)"))

        threading.Thread(target=worker, daemon=True).start()

    def _check_update_silent(self):
        def worker():
            info = UpdateService.check_update()
            self._update_info = info
            if info.get("available"):
                self.root.after(0, lambda: self.lbl_version.config(
                    text=f"v{APP_VERSION} → {info.get('version')}",
                    fg=C["warning"],
                ))
                self.root.after(0, lambda: self.btn_update.config(text="Hay actualización"))

        threading.Thread(target=worker, daemon=True).start()

    def check_update_manual(self):
        self.btn_update.config(state=tk.DISABLED)
        self.progress.start()

        def worker():
            info = UpdateService.check_update()
            self._update_info = info

            def done():
                self.progress.stop()
                self.btn_update.config(state=tk.NORMAL)
                error = str(info.get("error") or "")
                if error and not info.get("version"):
                    if "404" in error or "Not Found" in error:
                        messagebox.showinfo(
                            "Actualización",
                            f"No hay una versión publicada en la web.\nSigues en v{APP_VERSION}.",
                        )
                    elif "403" in error or "Forbidden" in error:
                        messagebox.showwarning(
                            "Actualización",
                            "La web rechazó el token de actualización (403).\n\n"
                            "La sincronización de datos puede seguir activa;\n"
                            "esto solo afecta buscar/instalar versiones nuevas.\n\n"
                            "En Render debe existir SYNC_DESKTOP_TOKEN igual al de la app.",
                        )
                    else:
                        messagebox.showwarning("Actualización", f"No se pudo consultar la web.\n{error}")
                    return
                if not info.get("available"):
                    messagebox.showinfo(
                        "Actualización",
                        f"Ya tienes la última versión (v{APP_VERSION}).\nServidor: v{info.get('version', '—')}",
                    )
                    return
                notes = info.get("notes") or "Sin notas."
                ok = messagebox.askyesno(
                    "Nueva versión",
                    f"Hay una versión nueva: v{info.get('version')}\n\n{notes}\n\n¿Descargar e instalar ahora?",
                )
                if ok:
                    self._apply_update()

            self.root.after(0, done)

        threading.Thread(target=worker, daemon=True).start()

    def _apply_update(self):
        self.progress.start()
        self.btn_update.config(state=tk.DISABLED)

        def worker():
            try:
                def on_progress(msg):
                    # Capturar msg en default arg (evita closure stale) y no saturar la UI.
                    self.root.after(0, lambda m=msg: AppLogger.get_logger().info(f"[Update] {m}"))

                UpdateService.download_and_apply(progress_cb=on_progress)

                def shutdown():
                    try:
                        self.progress.stop()
                    except Exception:
                        pass
                    try:
                        self.root.destroy()
                    except Exception:
                        pass
                    # Liberar el .exe para que el .bat pueda reemplazarlo.
                    os._exit(0)

                self.root.after(0, shutdown)
            except Exception as e:
                err = str(e)
                self.root.after(0, self.progress.stop)
                self.root.after(0, lambda: self.btn_update.config(state=tk.NORMAL))
                self.root.after(0, lambda: messagebox.showerror("Actualización", err))

        threading.Thread(target=worker, daemon=True).start()

    # ── Acciones ──────────────────────────────────────────────────────────
    def test_connections(self):
        self.save_ui_values_to_config()
        threading.Thread(target=self._test_connections_worker, daemon=True).start()

    def _test_connections_worker(self):
        self.progress.start()
        try:
            conn = SQLServerConnection.get_connection(); conn.close()
            self.root.after(0, lambda: [
                self._dot_sql.config(fg=C["success"]),
                self.lbl_sql_status.config(text=" Profit: OK", fg=C["success"]),
            ])
        except Exception:
            self.root.after(0, lambda: [
                self._dot_sql.config(fg=C["danger"]),
                self.lbl_sql_status.config(text=" Profit: ERROR", fg=C["danger"]),
            ])
        try:
            if not self.config.web_db_ready():
                UpdateService.bootstrap()
            conn = PostgresConnection.get_connection(retries=1); conn.close()
            self.root.after(0, lambda: [
                self._dot_pg.config(fg=C["success"]),
                self.lbl_pg_status.config(text=" Nube: OK", fg=C["success"]),
            ])
        except Exception:
            self.root.after(0, lambda: [
                self._dot_pg.config(fg=C["danger"]),
                self.lbl_pg_status.config(text=" Nube: ERROR", fg=C["danger"]),
            ])
        self.root.after(0, self.progress.stop)

    def _check_background_on_open(self):
        """Si ya hay un proceso en segundo plano, muestra el estado y sigue sync.log en vivo."""
        try:
            from utils.instance_lock import is_held_by_other
            if is_held_by_other() and not self.sync_service.is_syncing:
                self._dot_sync.config(fg=C["success"])
                self.lbl_sync_status.config(text=" Activa (fondo)", fg=C["success"])
                self._start_log_tail()
        except Exception:
            pass

    def auto_start_or_monitor(self):
        """Usado por --autostart-visible al iniciar sesión en Windows."""
        try:
            from utils.instance_lock import is_held_by_other
            if is_held_by_other():
                self._dot_sync.config(fg=C["success"])
                self.lbl_sync_status.config(text=" Activa (fondo)", fg=C["success"])
                self._start_log_tail()
                return
        except Exception:
            pass
        if not self.sync_service.is_syncing:
            self.toggle_sync()

    def _start_log_tail(self):
        """Muestra en tiempo real las últimas líneas de sync.log cuando corre el proceso de fondo."""
        if self._tailing_log:
            return
        self._tailing_log = True
        import os
        from utils.constants import BASE_DIR
        log_path = os.path.join(BASE_DIR, "sync.log")

        def _append(text: str):
            try:
                self.console.config(state=tk.NORMAL)
                self.console.insert(tk.END, text)
                self.console.see(tk.END)
            except Exception:
                pass

        def _worker():
            pos = 0
            try:
                if os.path.exists(log_path):
                    size = os.path.getsize(log_path)
                    pos = max(0, size - 4096)
                    with open(log_path, "r", encoding="utf-8", errors="replace") as f:
                        f.seek(pos)
                        chunk = f.read()
                        pos = f.tell()
                    if chunk:
                        self.root.after(0, _append, "--- Actividad en segundo plano (sync.log) ---\n" + chunk)
            except Exception:
                pass

            while self._tailing_log and not self.sync_service.is_syncing:
                time.sleep(2)
                try:
                    if not os.path.exists(log_path):
                        continue
                    size = os.path.getsize(log_path)
                    if size < pos:
                        pos = 0
                    if size > pos:
                        with open(log_path, "r", encoding="utf-8", errors="replace") as f:
                            f.seek(pos)
                            chunk = f.read()
                            pos = f.tell()
                        if chunk:
                            self.root.after(0, _append, chunk)
                except Exception:
                    pass

        threading.Thread(target=_worker, daemon=True).start()

    def toggle_sync(self):
        if self.sync_service.is_syncing:
            self.stop_event.set()
            try:
                from utils.instance_lock import release
                release()
            except Exception:
                pass
            self.btn_sync.config(text="Iniciar sincronización", bg=BTN["success"][0])
            self.btn_sync.bind("<Enter>", lambda e: self.btn_sync.config(bg=BTN["success"][1]))
            self.btn_sync.bind("<Leave>", lambda e: self.btn_sync.config(bg=BTN["success"][0]))
            self._dot_sync.config(fg=C["danger"])
            self.lbl_sync_status.config(text=" Detenida", fg=C["danger"])
        else:
            if not self.save_ui_values_to_config():
                return
            try:
                from utils.instance_lock import try_acquire, is_held_by_other
                if is_held_by_other() or not try_acquire():
                    messagebox.showinfo(
                        "Sincronizador",
                        "Ya está corriendo en segundo plano (arranque del PC).\n"
                        "No hace falta iniciarlo otra vez desde la ventana.",
                    )
                    self._dot_sync.config(fg=C["success"])
                    self.lbl_sync_status.config(text=" Activa (fondo)", fg=C["success"])
                    return
            except Exception:
                pass
            self.stop_event.clear()
            self.btn_sync.config(text="Detener sincronización", bg=BTN["danger"][0])
            self.btn_sync.bind("<Enter>", lambda e: self.btn_sync.config(bg=BTN["danger"][1]))
            self.btn_sync.bind("<Leave>", lambda e: self.btn_sync.config(bg=BTN["danger"][0]))
            self._dot_sync.config(fg=C["success"])
            self.lbl_sync_status.config(text=" Activa", fg=C["success"])
            threading.Thread(target=self.sync_service.start, args=(self.stop_event,), daemon=True).start()

    def _start_task(self, service_class, btn_widget):
        if not self.save_ui_values_to_config():
            return
        btn_widget.config(state=tk.DISABLED)
        self.progress.start()

        def worker():
            service_class.execute(
                ui_callback=lambda: self.root.after(0, self._stop_task, btn_widget)
            )

        threading.Thread(target=worker, daemon=True).start()

    def _stop_task(self, btn_widget):
        btn_widget.config(state=tk.NORMAL)
        self.progress.stop()

    def run_report(self):
        self._start_task(ReportService, self.btn_report)

    def run_historico(self):
        self._start_task(HistoricoService, self.btn_historico)

    def run_auto_heal(self):
        self._start_task(AutohealService, self.btn_auto_heal)

    def run_prices(self):
        self._start_task(PriceService, self.btn_update_prices)

    def run_categorias(self):
        """Fuerza el snapshot con categorías ON (sin tocar la preferencia guardada si falla)."""
        if not self.save_ui_values_to_config():
            return
        from services.snapshot_service import SnapshotService

        prev = bool(self.config.get("sync_categorias", False))
        self.config.set("sync_categorias", True)
        self.config.save_config()
        btn = self.btn_update_categorias
        btn.config(state=tk.DISABLED)
        self.progress.start()

        def worker():
            try:
                SnapshotService.execute()
            finally:
                self.config.set("sync_categorias", prev)
                self.config.save_config()
                self.root.after(0, self._stop_task, btn)

        threading.Thread(target=worker, daemon=True).start()

    def run_codigos_compuestos(self):
        self._start_task(CodigosCompuestosService, self.btn_codigos_compuestos)

    def run_separar_compuestos(self):
        if not messagebox.askyesno(
            "Separar códigos",
            "Esto parte en la web los compuestos cuyos tramos tienen "
            "precios reales distintos en Suite.\n\n"
            "¿Continuar?",
        ):
            return
        if not self.save_ui_values_to_config():
            return
        btn = self.btn_separar_compuestos
        btn.config(state=tk.DISABLED)
        self.progress.start()

        def worker():
            CodigosCompuestosService.execute(
                aplicar=True,
                ui_callback=lambda: self.root.after(0, self._stop_task, btn),
            )

        threading.Thread(target=worker, daemon=True).start()

    def run_actualizar_fecha(self, modulo="ventas"):
        if not self.save_ui_values_to_config():
            return
        from services.ventas_detalle_service import VentasDetalleService
        from services.ajustes_service import AjustesService
        from services.cuadres_caja_service import CuadresCajaService

        if modulo == "ajustes":
            texto = self.fecha_ajustes_var.get().strip()
            servicio = AjustesService
            boton = self.btn_fecha_ajustes
            nombre = "Ajustes e inventario"
        elif modulo == "cuadres":
            texto = self.fecha_cuadres_var.get().strip()
            servicio = CuadresCajaService
            boton = self.btn_fecha_cuadres
            nombre = "Cuadres de caja"
        else:
            texto = self.fecha_ventas_var.get().strip()
            servicio = VentasDetalleService
            boton = self.btn_fecha_ventas
            nombre = "Ventas detalladas"

        try:
            desde = datetime.strptime(texto, "%Y-%m-%d")
        except ValueError:
            messagebox.showerror("Fecha", "Usa el formato AAAA-MM-DD.")
            return
        if desde.date() > datetime.now().date():
            messagebox.showerror("Fecha", "La fecha no puede ser futura.")
            return

        boton.config(state=tk.DISABLED)
        self.progress.start()
        AppLogger.get_logger().info(
            f"[Manual] {nombre} desde {texto} · sede {self.sede_var.get()}."
        )

        def worker():
            servicio.execute(
                desde_fecha=desde,
                exacto=True,
                ui_callback=lambda: self.root.after(0, self._stop_task, boton),
            )

        threading.Thread(target=worker, daemon=True).start()
