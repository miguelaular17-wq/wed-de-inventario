<?php

use App\Http\Controllers\AsistenteController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ImportController;
use App\Http\Controllers\Admin\MovimientoController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\SyncRemoteController;
use App\Http\Controllers\SyncDesktopController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\RequisicionController;
use App\Http\Controllers\SedeController;
use App\Http\Controllers\GerencialController;
use App\Http\Controllers\FinanzasController;
use App\Http\Controllers\CobranzaController;
use App\Http\Controllers\VentasController;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureSedeSelected;
use App\Http\Controllers\CompradorController;
use App\Http\Controllers\MetaQuincenaController;
use App\Http\Controllers\NfcAccesoController;
use App\Http\Controllers\Nfc\NfcRecompensaController;
use App\Http\Controllers\Nfc\NfcTarjetaController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PedidoSolicitadoController;
use App\Http\Controllers\ReportesController;
use App\Http\Controllers\ServicioTecnico\CelularesController;
use App\Http\Controllers\ServicioTecnico\DashboardController as ServicioDashboardController;
use App\Http\Controllers\ServicioTecnico\FacturaController;
use App\Http\Controllers\ServicioTecnico\OrdenController;
use App\Http\Controllers\ServicioTecnico\ReparacionController;
use App\Http\Controllers\ServicioTecnico\RepuestoController;
use App\Http\Controllers\Nomina\AbonoSueldoController;
use App\Http\Controllers\Nomina\AjusteController;
use App\Http\Controllers\Nomina\AttendanceController;
use App\Http\Controllers\Nomina\CargoController;
use App\Http\Controllers\Nomina\ComisionAjusteController;
use App\Http\Controllers\Nomina\ComisionController;
use App\Http\Controllers\Nomina\ComisionDiferencialController;
use App\Http\Controllers\Nomina\PeriodoAjusteController;
use App\Http\Controllers\Nomina\PeriodoDiferencialTasaController;
use App\Http\Controllers\Nomina\ComisionMarcaController;
use App\Http\Controllers\Nomina\ConfiguracionController;
use App\Http\Controllers\Nomina\DeduccionController;
use App\Http\Controllers\Nomina\DeudasPersonalController;
use App\Http\Controllers\Nomina\EmpleadoController;
use App\Http\Controllers\Nomina\DiasLibresController;
use App\Http\Controllers\Nomina\EquipoNominaController;
use App\Http\Controllers\Nomina\FaltanteCajaController;
use App\Http\Controllers\Nomina\EmpresaNominaController;
use App\Http\Controllers\Nomina\MercanciaController;
use App\Http\Controllers\Nomina\OrganizacionController;
use App\Http\Controllers\Nomina\PeriodoController;
use App\Http\Controllers\Nomina\PrestamoController;
use App\Http\Controllers\Nomina\ReporteTrabajadorController;
use App\Http\Controllers\Nomina\RetencionController;
use App\Http\Controllers\Nomina\SedeNominaController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (auth()->check()) {
        $user = auth()->user();
        if ($user->isGerente()) {
            return redirect()->route('admin.dashboard');
        }
        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }
        if ($user->isComprador() || $user->isMarketing()) {
            return redirect()->route('comprador.dashboard');
        }
        if ($user->isFinanzas() || $user->isAuditor() || $user->isAvances()) {
            return redirect()->route('finanzas.flujo_caja');
        }
        if ($user->isCobranza()) {
            return redirect()->route('cobranza.index');
        }
        if ($user->isContabilidad()) {
            return redirect()->route('finanzas.conciliaciones');
        }
        if ($user->isVendedor()) {
            return redirect()->route('vendedor.dashboard');
        }

        if ($user->isTesoreria()) {
            return redirect()->route('tesoreria.dashboard');
        }

        if ($user->isRrhh()) {
            return redirect()->route('nomina.empleados.index');
        }

        if ($user->isTecnico()) {
            return redirect()->route('servicio.celulares.hub');
        }

        if ($user->canAccess('nomina.faltante_caja') && ! $user->canAccess('operacion')) {
            return redirect()->route('nomina.faltante_caja.index');
        }

        return redirect()->route('ventas.index');
    }

    return redirect()->route('login');
});

Route::middleware('auth')->get('/asistente/mensajes', [AsistenteController::class, 'mensajes'])->name('asistente.mensajes');
Route::middleware('auth')->post('/asistente', [AsistenteController::class, 'consultar'])->name('asistente.consultar');

/** Acceso rápido ST: público, como Existencias (sin login). */
Route::get('/ir/servicio-tecnico', function () {
    return redirect()->route('servicio.celulares.hub');
})->name('goto.servicio');

/** Entrada del chip NFC: exige login; luego muestra la ficha del cliente. */
Route::middleware(['auth', 'permission:nfc'])->group(function () {
    Route::get('/nfc/{token}', [NfcAccesoController::class, 'show'])
        ->where('token', '[A-Za-z0-9]+')
        ->name('nfc.acceso');
    Route::put('/nfc/{token}', [NfcAccesoController::class, 'update'])
        ->where('token', '[A-Za-z0-9]+')
        ->name('nfc.acceso.update');
});

/** Módulo aparte: gestión de tarjetas NFC ↔ clientes. */
Route::middleware(['auth', 'permission:nfc'])
    ->prefix('tarjetas-nfc')
    ->name('nfc.')
    ->group(function () {
        Route::get('/', [NfcTarjetaController::class, 'index'])->name('index');
        Route::post('/', [NfcTarjetaController::class, 'store'])->name('store');

        Route::get('/recompensas', [NfcRecompensaController::class, 'index'])->name('recompensas.index');
        Route::post('/recompensas', [NfcRecompensaController::class, 'store'])->name('recompensas.store');
        Route::put('/recompensas/{recompensa}', [NfcRecompensaController::class, 'update'])->whereNumber('recompensa')->name('recompensas.update');
        Route::delete('/recompensas/{recompensa}', [NfcRecompensaController::class, 'destroy'])->whereNumber('recompensa')->name('recompensas.destroy');

        Route::get('/{tarjeta}', [NfcTarjetaController::class, 'show'])->whereNumber('tarjeta')->name('show');
        Route::put('/{tarjeta}', [NfcTarjetaController::class, 'update'])->whereNumber('tarjeta')->name('update');
        Route::post('/{tarjeta}/recargar', [NfcTarjetaController::class, 'recargar'])->whereNumber('tarjeta')->name('recargar');
        Route::post('/{tarjeta}/restar-saldo', [NfcTarjetaController::class, 'restarSaldo'])->whereNumber('tarjeta')->name('restar_saldo');
        Route::post('/{tarjeta}/puntos', [NfcTarjetaController::class, 'puntos'])->whereNumber('tarjeta')->name('puntos');
        Route::post('/{tarjeta}/restar-puntos', [NfcTarjetaController::class, 'restarPuntos'])->whereNumber('tarjeta')->name('restar_puntos');
        Route::post('/{tarjeta}/canjear', [NfcTarjetaController::class, 'canjear'])->whereNumber('tarjeta')->name('canjear');
        Route::post('/{tarjeta}/desactivar', [NfcTarjetaController::class, 'desactivar'])->whereNumber('tarjeta')->name('desactivar');
        Route::post('/{tarjeta}/reactivar', [NfcTarjetaController::class, 'reactivar'])->whereNumber('tarjeta')->name('reactivar');
    });

Route::prefix('servicio-tecnico/celulares')->name('servicio.celulares.')->group(function () {
    Route::get('/', [CelularesController::class, 'hub'])->name('hub');
    Route::get('/bitacora', [CelularesController::class, 'bitacora'])->name('bitacora');
    Route::get('/lookup-imei', [CelularesController::class, 'lookupImei'])->name('lookup_imei');
    Route::get('/{equipo}', [CelularesController::class, 'show'])->whereNumber('equipo')->name('show');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.store');

    Route::get('/pedidos/buscar', [PedidoSolicitadoController::class, 'search'])->name('pedidos.search');
    Route::get('/pedidos/categorias', [PedidoSolicitadoController::class, 'categorias'])->name('pedidos.categorias');
    Route::post('/pedidos', [PedidoSolicitadoController::class, 'store'])->name('pedidos.store');
});

/** Lector QR en tablet (kiosco): sin login; salida solo con PIN de admin. */
Route::prefix('lector-qr')->name('lector_qr.')->group(function () {
    Route::get('/', [\App\Http\Controllers\LectorQrController::class, 'index'])->name('index');
    Route::get('/producto', [\App\Http\Controllers\LectorQrController::class, 'lookup'])->name('lookup');
    Route::post('/desbloquear', [\App\Http\Controllers\LectorQrController::class, 'unlock'])->name('unlock');
});

Route::post('/logout', [AuthController::class, 'logout'])->name('logout')->middleware('auth');
Route::get('/logout', [AuthController::class, 'logout']);

Route::middleware('auth')->group(function () {
    // Renueva sesión + CSRF para evitar 419 mientras tienen la pestaña abierta.
    Route::get('/session/keep-alive', function () {
        return response()->json([
            'ok' => true,
            'csrf' => csrf_token(),
        ]);
    })->name('session.keep_alive');

    Route::get('/sede', [SedeController::class, 'select'])->name('sede.select');
    Route::post('/sede', [SedeController::class, 'store'])->name('sede.store');
    Route::post('/sede/cambiar', [SedeController::class, 'change'])->name('sede.change');
    Route::post('/tutorial/avanzar', [\App\Http\Controllers\TutorialController::class, 'advance'])->name('tutorial.advance');
    Route::post('/tutorial/completar', [\App\Http\Controllers\TutorialController::class, 'complete'])->name('tutorial.complete');
    Route::post('/tutorial/reiniciar', [\App\Http\Controllers\TutorialController::class, 'restart'])->name('tutorial.restart');
});

Route::middleware(['auth'])->prefix('gerencial')->group(function () {
    Route::get('/', [GerencialController::class, 'dashboard'])
        ->middleware('permission:gerencial')
        ->name('gerencial.dashboard');
    Route::get('/devoluciones', [GerencialController::class, 'devoluciones'])
        ->middleware('permission:gerencial.devoluciones')
        ->name('gerencial.devoluciones');
    Route::get('/valorizados', [GerencialController::class, 'valorizados'])
        ->middleware('permission:gerencial.valorizados')
        ->name('gerencial.valorizados');
    Route::get('/ajustes', [GerencialController::class, 'ajustes'])
        ->middleware('permission:gerencial.ajustes')
        ->name('gerencial.ajustes');
    Route::get('/ajustes/usuario', [GerencialController::class, 'ajustesUsuario'])
        ->middleware('permission:gerencial.ajustes')
        ->name('gerencial.ajustes.usuario');
    Route::get('/rentabilidad', [GerencialController::class, 'rentabilidad'])
        ->middleware('permission:gerencial.rentabilidad')
        ->name('gerencial.rentabilidad');
    Route::get('/clientes', [GerencialController::class, 'clientes'])
        ->middleware('permission:gerencial.clientes')
        ->name('gerencial.clientes');
    Route::get('/stock', [GerencialController::class, 'stock'])
        ->middleware('permission:gerencial.valorizados')
        ->name('gerencial.stock');
    Route::get('/compras', [GerencialController::class, 'compras'])
        ->middleware('permission:gerencial')
        ->name('gerencial.compras');
    Route::get('/compradores', [\App\Http\Controllers\EvaluacionCompradorController::class, 'index'])
        ->middleware('permission:gerencial')
        ->name('gerencial.compradores');
    Route::get('/compradores/exportar', [\App\Http\Controllers\EvaluacionCompradorController::class, 'export'])
        ->middleware('permission:gerencial')
        ->name('gerencial.compradores.export');
    Route::get('/cajas', [GerencialController::class, 'cajas'])
        ->middleware('permission:incentivos,gerencial')
        ->name('gerencial.cajas');
    Route::get('/cajas/detalle', [GerencialController::class, 'cajasDetalle'])
        ->middleware('permission:incentivos,gerencial')
        ->name('gerencial.cajas.detalle');
    Route::get('/traslados', [GerencialController::class, 'traslados'])
        ->middleware('permission:gerencial.valorizados')
        ->name('gerencial.traslados');
});

Route::middleware(['auth', EnsureAdmin::class])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/importar', [ImportController::class, 'create'])->name('import.create');
    Route::post('/importar', [ImportController::class, 'store'])->name('import.store');
    Route::get('/usuarios', [UserController::class, 'index'])->name('users.index');
    Route::get('/usuarios/export', [UserController::class, 'export'])->name('users.export');
    Route::post('/usuarios/import', [UserController::class, 'import'])->name('users.import');
    Route::post('/usuarios/{user}', [UserController::class, 'update'])->name('users.update');
    Route::delete('/usuarios/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    Route::post('/config/cashea', [UserController::class, 'updateCashea'])->name('config.cashea.update');
    Route::get('/accesos', [\App\Http\Controllers\Admin\AccesosController::class, 'index'])->name('accesos.index');
    Route::post('/accesos', [\App\Http\Controllers\Admin\AccesosController::class, 'guardar'])->name('accesos.guardar');
    Route::post('/clear-cache', [DashboardController::class, 'clearCache'])->name('clear-cache');
    Route::post('/clear-data', [DashboardController::class, 'clearData'])->name('clear-data');
    
    // Login logs
    Route::get('/inicios-sesion', [UserController::class, 'loginLogs'])->name('users.login-logs');

    // Movimientos
    Route::get('/movimientos', [MovimientoController::class, 'index'])->name('movimientos.index');
    Route::get('/movimientos/sync', [MovimientoController::class, 'sync'])->name('movimientos.sync');

    // Sync Logs
    Route::get('/sync-logs', [\App\Http\Controllers\Admin\SyncLogController::class, 'index'])->name('sync_logs.index');

    // Catalog Automator
    Route::get('/catalogo-auto', [\App\Http\Controllers\Admin\CatalogoAutoController::class, 'index'])->name('catalogo-auto.index');
    Route::post('/catalogo-auto/config', [\App\Http\Controllers\Admin\CatalogoAutoController::class, 'store'])->name('catalogo-auto.config');
    Route::post('/catalogo-auto/{id}/generar', [\App\Http\Controllers\Admin\CatalogoAutoController::class, 'generate'])->name('catalogo-auto.generate');
    Route::delete('/catalogo-auto/{id}', [\App\Http\Controllers\Admin\CatalogoAutoController::class, 'destroy'])->name('catalogo-auto.destroy');

    // Ajuste de facturas (solo rol admin)
    Route::get('/facturas', [\App\Http\Controllers\Admin\FacturaAjusteController::class, 'index'])->name('facturas.index');
    Route::get('/facturas/{factura}', [\App\Http\Controllers\Admin\FacturaAjusteController::class, 'edit'])->whereNumber('factura')->name('facturas.edit');
    Route::put('/facturas/{factura}', [\App\Http\Controllers\Admin\FacturaAjusteController::class, 'update'])->whereNumber('factura')->name('facturas.update');
    Route::post('/facturas/{factura}/liberar', [\App\Http\Controllers\Admin\FacturaAjusteController::class, 'liberar'])->whereNumber('factura')->name('facturas.liberar');

    // Publicar el .exe que instalan todas las sedes: solo admin.
    Route::post('/sincronizadores/version', [SyncDesktopController::class, 'publish'])->name('sync.publish');
});

// ── Control Remoto de Sincronizadores: admin y quien tenga el permiso «sincronizadores» ──
Route::middleware(['auth', 'permission:sincronizadores'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/sincronizadores', [SyncRemoteController::class, 'index'])->name('sync.index');
    Route::post('/sincronizadores/comando', [SyncRemoteController::class, 'sendCommand'])->name('sync.command');
    Route::get('/sincronizadores/status', [SyncRemoteController::class, 'status'])->name('sync.status');
    Route::get('/sincronizadores/codigos-compuestos', [SyncRemoteController::class, 'codigosCompuestos'])->name('sync.codigos_compuestos');
});

// ── Ocultar productos del catálogo (global, todas las sedes): permiso «productos.ocultar» ──
Route::middleware(['auth', 'permission:productos.ocultar'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/productos', [\App\Http\Controllers\Admin\ProductController::class, 'index'])->name('productos.index');
    Route::post('/productos/export-json', [\App\Http\Controllers\Admin\ProductController::class, 'exportJson'])->name('productos.export_json');
    Route::get('/productos/{id}', [\App\Http\Controllers\Admin\ProductController::class, 'show'])->whereNumber('id')->name('productos.show');
    Route::post('/productos/{id}', [\App\Http\Controllers\Admin\ProductController::class, 'update'])->whereNumber('id')->name('productos.update');
    Route::post('/productos/{id}/lotes', [\App\Http\Controllers\Admin\ProductController::class, 'guardarLotes'])->whereNumber('id')->name('productos.lotes');
    Route::post('/productos/{id}/restaurar-sync', [\App\Http\Controllers\Admin\ProductController::class, 'restaurarSync'])->whereNumber('id')->name('productos.restaurar_sync');
    Route::post('/productos/{id}/toggle-oculto', [\App\Http\Controllers\Admin\ProductController::class, 'toggleOculto'])->whereNumber('id')->name('productos.toggle_oculto');
    Route::post('/productos/{id}/toggle-activo', [\App\Http\Controllers\Admin\ProductController::class, 'toggleActivo'])->whereNumber('id')->name('productos.toggle_activo');
    Route::post('/productos/{id}/imagen', [\App\Http\Controllers\Admin\ProductController::class, 'subirImagen'])->whereNumber('id')->name('productos.imagen');
    Route::post('/productos/{id}/imagen/quitar', [\App\Http\Controllers\Admin\ProductController::class, 'quitarImagen'])->whereNumber('id')->name('productos.imagen_quitar');
});

// API del sincronizador de escritorio (token en header/query)
Route::prefix('sync-desktop')->name('sync_desktop.')->group(function () {
    Route::get('/bootstrap', [SyncDesktopController::class, 'bootstrap'])->name('bootstrap');
    Route::get('/manifest', [SyncDesktopController::class, 'manifest'])->name('manifest');
    Route::get('/download', [SyncDesktopController::class, 'download'])->name('download');
});


// Sede change views accessible by roles with sede access
Route::middleware(['auth', 'permission:operacion'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/sedes', [\App\Http\Controllers\Admin\SedeController::class, 'index'])->name('sedes.index');
    Route::post('/sedes/{sede}/usar', [\App\Http\Controllers\Admin\SedeController::class, 'use'])->name('sedes.use');
});

// Sede views restricted by role
Route::middleware(['auth', EnsureSedeSelected::class, 'permission:operacion'])->group(function () {
    Route::get('/ventas', [VentasController::class, 'index'])->name('ventas.index');
    Route::get('/ventas/sync', [VentasController::class, 'sync'])->name('ventas.sync');
    Route::get('/ventas/mayor-demanda', [VentasController::class, 'mayorDemanda'])->name('ventas.mayor_demanda');
    Route::get('/inventario', [InventarioController::class, 'index'])->name('inventario.index');
    Route::post('/inventario/requisicion-manual', [InventarioController::class, 'storeManual'])->name('inventario.manual.store');
    Route::post('/inventario/requisicion-manual/batch', [InventarioController::class, 'storeManualBatch'])->name('inventario.manual.store_batch');
    Route::delete('/inventario/requisicion-manual', [InventarioController::class, 'destroyManual'])->name('inventario.manual.destroy');
    Route::get('/inventario/metricas-manual', [InventarioController::class, 'metricasManual'])->name('inventario.manual.metricas');
    Route::get('/inventario/sync', [InventarioController::class, 'sync'])->name('inventario.sync');
    Route::get('/vencimientos', [\App\Http\Controllers\ProductoVencimientoController::class, 'index'])->name('vencimientos.index');
    Route::get('/vencimientos/reporte/pdf', [\App\Http\Controllers\ProductoVencimientoController::class, 'reportePdf'])->name('vencimientos.reporte.pdf');
    Route::get('/vencimientos/{id}', [\App\Http\Controllers\ProductoVencimientoController::class, 'show'])->whereNumber('id')->name('vencimientos.show');
    Route::post('/vencimientos/{id}', [\App\Http\Controllers\ProductoVencimientoController::class, 'store'])->whereNumber('id')->name('vencimientos.store');
    Route::post('/vencimientos/{id}/estado', [\App\Http\Controllers\ProductoVencimientoController::class, 'actualizarEstado'])->whereNumber('id')->name('vencimientos.estado');
    Route::get('/requisicion', [RequisicionController::class, 'form'])->name('requisicion.form');
    Route::post('/requisicion/exportar', [RequisicionController::class, 'export'])->name('requisicion.export');
    Route::post('/requisicion/exportar-hecha', [RequisicionController::class, 'exportHecha'])->name('requisicion.export_hecha');
});



// Comprador & Marketing specific routes
Route::middleware(['auth', 'permission:compras,compras.distribucion,compras.necesidad,compras.proveedores,compras.sobrestock,compras.qpedir,compras.existencias,compras.publicidad'])->prefix('compras')->group(function () {
    Route::get('/', [CompradorController::class, 'index'])->name('comprador.dashboard');
    Route::get('/exportar', [CompradorController::class, 'export'])->name('comprador.export');
    Route::get('/sobrestock/exportar', [CompradorController::class, 'exportSobrestock'])->name('comprador.sobrestock.export');
    Route::get('/quiebre-inventario/exportar', [CompradorController::class, 'exportInventoryBreak'])->name('comprador.quiebre.export');
    Route::post('/notificar', [CompradorController::class, 'notifyRedistribution'])->name('comprador.notify');
    Route::post('/publicidad/toggle', [CompradorController::class, 'togglePublicidad'])->name('comprador.publicidad.toggle');
    Route::post('/publicidad/varios', [CompradorController::class, 'publicitarVarios'])->name('comprador.publicidad.varios');
    
    // Histórico de ventas mensuales
    Route::get('/historico-ventas', [\App\Http\Controllers\CompradorVentasController::class, 'index'])->name('comprador.historico');
    Route::get('/historico-ventas/export', [\App\Http\Controllers\CompradorVentasController::class, 'export'])->name('comprador.historico.export');

    // Análisis de Sustitutos
    Route::get('/sustitutos', [\App\Http\Controllers\CompradorSustitutosController::class, 'index'])->name('comprador.sustitutos');

    // Toggle Exclusión de Compras
    Route::post('/productos/{id}/toggle-exclusion', [\App\Http\Controllers\CompradorController::class, 'toggleExclusion'])->name('comprador.productos.toggle_exclusion');

    // Pedidos solicitados (Q pedir)
    Route::post('/pedidos/comprado', [PedidoSolicitadoController::class, 'marcarComprado'])->name('comprador.pedidos.comprado');
    Route::post('/pedidos/fuera-mercado', [PedidoSolicitadoController::class, 'marcarFueraMercado'])->name('comprador.pedidos.fuera_mercado');
    // Route::post('/pedidos/tiene-existencia', ...) eliminado: la existencia se muestra en la tabla
    Route::get('/pedidos/reporte-excel', [PedidoSolicitadoController::class, 'reporteExcel'])->name('comprador.pedidos.excel');
    Route::post('/pedidos/reporte-pdf', [PedidoSolicitadoController::class, 'reportePdf'])->name('comprador.pedidos.pdf');
    Route::get('/pedidos/reporte-diario', [PedidoSolicitadoController::class, 'reporteDiarioPdf'])->name('comprador.pedidos.diario');

    // Existencias (antes edurar)
    Route::get('/existencias', [\App\Http\Controllers\ExistenciasController::class, 'index'])->name('comprador.existencias');
    Route::get('/existencias/subcategorias', [\App\Http\Controllers\ExistenciasController::class, 'getSubcategorias'])->name('comprador.existencias.subcategorias');
});

Route::middleware(['auth', 'permission:cashea.stock'])->prefix('cashea')->group(function () {
    Route::get('/stock', [\App\Http\Controllers\CasheaStockController::class, 'index'])->name('cashea.stock.index');
    Route::post('/stock/preview', [\App\Http\Controllers\CasheaStockController::class, 'preview'])->name('cashea.stock.preview');
    Route::get('/stock/{token}/productos', [\App\Http\Controllers\CasheaStockController::class, 'productos'])->name('cashea.stock.productos');
    Route::post('/stock/{token}/asignar', [\App\Http\Controllers\CasheaStockController::class, 'asignar'])->name('cashea.stock.asignar');
    Route::get('/stock/descargar/{token}', [\App\Http\Controllers\CasheaStockController::class, 'descargar'])->name('cashea.stock.descargar');
});

Route::middleware(['auth', \App\Http\Middleware\EnsureReportesAccess::class])->prefix('reportes')->name('reportes.')->group(function () {
    Route::get('/', [ReportesController::class, 'index'])->name('index');
    Route::get('/existencias-por-sede', [ReportesController::class, 'existenciasSede'])->name('existencias_sede');
    Route::get('/existencias-por-sede/excel', [ReportesController::class, 'existenciasSedeExcel'])->name('existencias_sede.excel');
    Route::get('/ventas-por-proveedor', [ReportesController::class, 'proveedor'])->name('proveedor');
    Route::get('/ventas-por-proveedor/excel', [ReportesController::class, 'proveedorExcel'])->name('proveedor.excel');
});

// Reportes de la facturadora (Suite) en Tesorería: facturas, pagos, descuentos, créditos y cuadre de caja.
Route::middleware(['auth', 'permission:tesoreria'])->prefix('tesoreria/reportes')->name('reportes_suite')->group(function () {
    Route::get('/{reporte}', [\App\Http\Controllers\ReportesSuiteController::class, 'show'])
        ->where('reporte', 'facturas|pagos|descuentos|creditos|cuadre')->name('');
    Route::get('/factura/{sede}/{numero}', [\App\Http\Controllers\ReportesSuiteController::class, 'detalleFactura'])->name('.factura');
});

Route::middleware(['auth', \App\Http\Middleware\EnsureReportesAccess::class.':inventario'])->prefix('analisis-categorias')->name('analisis_categorias.')->group(function () {
    Route::get('/', [App\Http\Controllers\AnalisisCategoriasController::class, 'index'])->name('index');
    Route::post('/toggle', [App\Http\Controllers\AnalisisCategoriasController::class, 'toggle'])->name('toggle');
});

Route::middleware(['auth', 'permission:compras.reporte_sede'])->get('/compras/pedidos/reporte-diario-sede', [PedidoSolicitadoController::class, 'reporteDiarioSedePdf'])
    ->name('comprador.pedidos.diario_sede');

// Metas de quincena (marketing marca; supervisores ven y asignan responsable)
Route::middleware(['auth'])->prefix('metas')->name('metas.')->group(function () {
    Route::get('/', [MetaQuincenaController::class, 'index'])->name('index');
    Route::get('/reporte-avances', [MetaQuincenaController::class, 'reporteAvances'])->name('reporte_avances');
    Route::post('/', [MetaQuincenaController::class, 'store'])
        ->middleware('permission:meta')
        ->name('store');
    Route::delete('/', [MetaQuincenaController::class, 'destroy'])
        ->middleware('permission:meta')
        ->name('destroy');
    Route::patch('/{meta}/responsable', [MetaQuincenaController::class, 'asignarResponsable'])->name('responsable');
    Route::patch('/{meta}/valor', [MetaQuincenaController::class, 'actualizarValor'])->name('valor');
    Route::get('/sedes-activas', [MetaQuincenaController::class, 'sedesMeta'])
        ->middleware('permission:meta')
        ->name('sedes');
    Route::get('/productos/{producto}/stock', [MetaQuincenaController::class, 'stockProducto'])
        ->middleware('permission:meta')
        ->whereNumber('producto')
        ->name('stock');
});

// Vendedor: stock general público; vista JRZ + ventas requiere permiso
Route::prefix('vendedor')->group(function () {
    Route::get('/', [\App\Http\Controllers\VendedorController::class, 'index'])->name('vendedor.dashboard');
});
Route::middleware(['auth', 'permission:vendedor.jrz'])->group(function () {
    Route::get('/vendedor/jrz', [\App\Http\Controllers\VendedorController::class, 'jrz'])->name('vendedor.jrz');
    Route::get('/vendedor/jrz/reporte-proveedor', [\App\Http\Controllers\VendedorController::class, 'reporteProveedor'])->name('vendedor.jrz.reporte_proveedor');
});

// Ventas al mayor: stock de todas las sedes; se factura solo del de JRZ.
Route::middleware(['auth', 'permission:ventas_mayor'])->prefix('ventas-mayor')->name('ventas_mayor.')->group(function () {
    Route::get('/', [\App\Http\Controllers\VentasMayorController::class, 'stock'])->name('stock');
    Route::get('/facturas', [\App\Http\Controllers\VentasMayorController::class, 'facturas'])->name('facturas');
    Route::get('/facturas/nueva', [\App\Http\Controllers\VentasMayorController::class, 'create'])->name('create');
    Route::post('/facturas', [\App\Http\Controllers\VentasMayorController::class, 'store'])->name('store');
    Route::get('/configuracion', [\App\Http\Controllers\VentasMayorController::class, 'configuracion'])->name('configuracion');
    Route::post('/configuracion', [\App\Http\Controllers\VentasMayorController::class, 'guardarConfiguracion'])->name('configuracion.guardar');
    Route::get('/productos/buscar', [\App\Http\Controllers\VentasMayorController::class, 'buscarProductos'])->name('productos.buscar');
    Route::get('/catalogo', [\App\Http\Controllers\VentasMayorController::class, 'catalogo'])->name('catalogo');
    Route::get('/catalogo/pdf', [\App\Http\Controllers\VentasMayorController::class, 'catalogoPdf'])->name('catalogo.pdf');
    Route::post('/catalogo/{producto}', [\App\Http\Controllers\VentasMayorController::class, 'guardarCatalogo'])->whereNumber('producto')->middleware('permission:ventas_mayor.catalogo')->name('catalogo.guardar');
    Route::post('/catalogo/{producto}/ocultar', [\App\Http\Controllers\VentasMayorController::class, 'toggleOcultoCatalogo'])->whereNumber('producto')->name('catalogo.ocultar');
    Route::get('/clientes', [\App\Http\Controllers\VentasMayorController::class, 'clientes'])->name('clientes.index');
    Route::post('/clientes', [\App\Http\Controllers\VentasMayorController::class, 'guardarCliente'])->name('clientes.store');
    Route::get('/clientes/buscar', [\App\Http\Controllers\VentasMayorController::class, 'buscarClientes'])->name('clientes.buscar');
    Route::get('/clientes/{cliente}', [\App\Http\Controllers\VentasMayorController::class, 'clienteShow'])->whereNumber('cliente')->name('clientes.show');
    Route::post('/clientes/{cliente}', [\App\Http\Controllers\VentasMayorController::class, 'actualizarCliente'])->whereNumber('cliente')->name('clientes.update');
    Route::get('/clientes/{cliente}/archivos', [\App\Http\Controllers\VentasMayorController::class, 'archivosCliente'])->whereNumber('cliente')->name('clientes.archivos');
    Route::post('/clientes/{cliente}/archivos', [\App\Http\Controllers\VentasMayorController::class, 'subirArchivosCliente'])->whereNumber('cliente')->name('clientes.archivos.store');
    Route::delete('/clientes/{cliente}/archivos/{archivo}', [\App\Http\Controllers\VentasMayorController::class, 'borrarArchivoCliente'])->whereNumber('cliente')->whereNumber('archivo')->name('clientes.archivos.destroy');
    Route::get('/facturas/{factura}', [\App\Http\Controllers\VentasMayorController::class, 'show'])->whereNumber('factura')->name('show');
    Route::get('/facturas/{factura}/pdf', [\App\Http\Controllers\VentasMayorController::class, 'pdf'])->whereNumber('factura')->name('pdf');
    Route::get('/facturas/{factura}/pagos/{pago}/pdf', [\App\Http\Controllers\VentasMayorController::class, 'pagoPdf'])->whereNumber('factura')->whereNumber('pago')->name('pagos.pdf');
    Route::post('/facturas/{factura}/comprobantes', [\App\Http\Controllers\VentasMayorController::class, 'subirComprobante'])->whereNumber('factura')->name('comprobantes.store');
    Route::delete('/facturas/{factura}/comprobantes/{pago}', [\App\Http\Controllers\VentasMayorController::class, 'borrarComprobante'])->whereNumber('factura')->whereNumber('pago')->name('comprobantes.destroy');
    Route::post('/facturas/{factura}/profit', [\App\Http\Controllers\VentasMayorController::class, 'marcarProfit'])->whereNumber('factura')->name('profit');
    Route::post('/facturas/{factura}/anular', [\App\Http\Controllers\VentasMayorController::class, 'anular'])->whereNumber('factura')->name('anular');

    Route::get('/hoja-de-ruta', [\App\Http\Controllers\VisitasMayorController::class, 'index'])->name('visitas.index');
    Route::get('/hoja-de-ruta/nueva', [\App\Http\Controllers\VisitasMayorController::class, 'create'])->name('visitas.create');
    Route::post('/hoja-de-ruta', [\App\Http\Controllers\VisitasMayorController::class, 'store'])->name('visitas.store');
    Route::get('/hoja-de-ruta/{visita}', [\App\Http\Controllers\VisitasMayorController::class, 'show'])->whereNumber('visita')->name('visitas.show');
    Route::post('/hoja-de-ruta/{visita}/cliente', [\App\Http\Controllers\VisitasMayorController::class, 'registrarCliente'])->whereNumber('visita')->name('visitas.cliente');
});
// Etiquetas de precio: públicas como el catálogo de existencias (las tiendas imprimen sin iniciar sesión).
Route::prefix('etiquetas')->name('etiquetas.')->group(function () {
    Route::get('/', [\App\Http\Controllers\EtiquetasController::class, 'index'])->name('index');
    Route::get('/buscar', [\App\Http\Controllers\EtiquetasController::class, 'buscar'])->middleware('throttle:240,1')->name('buscar');
    Route::post('/pdf', [\App\Http\Controllers\EtiquetasController::class, 'pdf'])->middleware('throttle:20,1')->name('pdf');
});

// Tesoreria routes
Route::middleware(['auth', 'permission:tesoreria'])->prefix('tesoreria')->name('tesoreria.')->group(function () {
    Route::get('/', [\App\Http\Controllers\TesoreriaController::class, 'dashboard'])->name('dashboard');
    Route::get('/dash', [\App\Http\Controllers\TesoreriaController::class, 'dash'])->name('dash');
    Route::get('/dash/diferencia', [\App\Http\Controllers\TesoreriaController::class, 'dashDiferencia'])->name('dash.diferencia');
    Route::get('/dash.pdf', [\App\Http\Controllers\TesoreriaController::class, 'dashPdf'])->name('dash.pdf');
    Route::get('/caja', [\App\Http\Controllers\TesoreriaCajaController::class, 'index'])->name('caja.index');
    Route::get('/caja/reporte/{moneda}', [\App\Http\Controllers\TesoreriaCajaController::class, 'reportePdf'])->whereIn('moneda', ['bs', 'divisas'])->name('caja.reporte_pdf');
    Route::post('/caja', [\App\Http\Controllers\TesoreriaCajaController::class, 'store'])->name('caja.store');
    Route::get('/caja/cierre/previa', [\App\Http\Controllers\TesoreriaCajaController::class, 'cierrePrevia'])->name('caja.cierre.previa');
    Route::post('/caja/cierre', [\App\Http\Controllers\TesoreriaCajaController::class, 'cerrarDia'])->name('caja.cierre.store');
    Route::post('/caja/cierre/reabrir', [\App\Http\Controllers\TesoreriaCajaController::class, 'reabrirDia'])->name('caja.cierre.reabrir');
    Route::post('/caja/movimientos/{movimiento}/validar-cobranza', [\App\Http\Controllers\TesoreriaCajaController::class, 'validarCobranza'])->whereNumber('movimiento')->name('caja.validar_cobranza');
    Route::delete('/caja/movimientos/{movimiento}', [\App\Http\Controllers\TesoreriaCajaController::class, 'destroy'])->whereNumber('movimiento')->name('caja.destroy');
    Route::post('/ingreso-banco', [\App\Http\Controllers\TesoreriaController::class, 'storeIngresoBanco'])->name('ingreso_banco.store');
    Route::get('/ingresos/sin-conciliar.xlsx', [\App\Http\Controllers\TesoreriaController::class, 'exportarSinConciliar'])->name('ingresos.sin_conciliar');
    Route::post('/ingresos/reconciliar', [\App\Http\Controllers\TesoreriaController::class, 'reconciliarPendientes'])->name('ingresos.reconciliar');
    Route::get('/lotes-pv', [\App\Http\Controllers\TesoreriaController::class, 'lotesPv'])->name('lote_pos.index');
    Route::post('/lote-punto-venta', [\App\Http\Controllers\TesoreriaController::class, 'storeLotePuntoVenta'])->name('lote_pos.store');
    Route::put('/lote-punto-venta/{id}', [\App\Http\Controllers\TesoreriaController::class, 'updateLotePuntoVenta'])->name('lote_pos.update');
    Route::delete('/lote-punto-venta/{id}', [\App\Http\Controllers\TesoreriaController::class, 'destroyLotePuntoVenta'])->name('lote_pos.destroy');
});

Route::middleware(['auth', 'permission:cuadre_caja'])->prefix('cuadre-caja')->name('cuadre_caja.')->group(function () {
    Route::get('/', [\App\Http\Controllers\CuadreCajaController::class, 'index'])->name('index');
    Route::get('/pdf', [\App\Http\Controllers\CuadreCajaController::class, 'pdf'])->name('pdf');
    Route::get('/codigo-reapertura', [\App\Http\Controllers\CuadreCajaController::class, 'codigoReapertura'])
        ->name('codigo_reapertura');
    Route::get('/{cuadre}', [\App\Http\Controllers\CuadreCajaController::class, 'show'])->whereNumber('cuadre')->name('show');
    Route::post('/{cuadre}', [\App\Http\Controllers\CuadreCajaController::class, 'conciliar'])
        ->whereNumber('cuadre')
        ->middleware('permission:cuadre_caja.conciliar')
        ->name('conciliar');
    Route::post('/{cuadre}/reabrir', [\App\Http\Controllers\CuadreCajaController::class, 'reabrir'])
        ->whereNumber('cuadre')
        ->middleware('permission:cuadre_caja.conciliar')
        ->name('reabrir');
});

Route::middleware(['auth', 'permission:ventas.diarias,tesoreria'])->prefix('ventas-diarias')->name('ventas_diarias.')->group(function () {
    Route::get('/', [\App\Http\Controllers\VentasDiariasController::class, 'index'])->name('index');
    Route::get('/nuevo', [\App\Http\Controllers\VentasDiariasController::class, 'create'])->name('create');
    Route::post('/', [\App\Http\Controllers\VentasDiariasController::class, 'store'])->name('store');
    Route::get('/{reporte}/pdf', [\App\Http\Controllers\VentasDiariasController::class, 'pdf'])->name('pdf');
    Route::get('/{reporte}', [\App\Http\Controllers\VentasDiariasController::class, 'show'])->name('show');
    Route::get('/{reporte}/editar', [\App\Http\Controllers\VentasDiariasController::class, 'edit'])->name('edit');
    Route::put('/{reporte}', [\App\Http\Controllers\VentasDiariasController::class, 'update'])->name('update');
});

Route::middleware(['auth'])->prefix('mensajeria')->name('mensajeria.')->group(function () {
    Route::get('/', [\App\Http\Controllers\MensajeriaController::class, 'index'])->name('index');
    Route::post('/configuracion', [\App\Http\Controllers\MensajeriaController::class, 'configuracion'])->name('configuracion');
    Route::post('/', [\App\Http\Controllers\MensajeriaController::class, 'enviar'])->name('enviar');
});

// Insumos: todos crean/ver listas; despacho/catálogo = gerente, call center JRZ o insumos.despachar.
Route::middleware(['auth'])->prefix('insumos')->name('insumos.')->group(function () {
    Route::get('/', [\App\Http\Controllers\InsumoPedidoController::class, 'index'])->name('index');
    Route::get('/crear', [\App\Http\Controllers\InsumoPedidoController::class, 'create'])->name('create');
    Route::post('/', [\App\Http\Controllers\InsumoPedidoController::class, 'store'])->name('store');
    Route::get('/despacho', [\App\Http\Controllers\InsumoPedidoController::class, 'despacho'])->name('despacho');
    Route::get('/reporte', [\App\Http\Controllers\InsumoPedidoController::class, 'reporte'])->name('reporte');
    Route::post('/reporte/motivo-lote', [\App\Http\Controllers\InsumoPedidoController::class, 'reporteMotivoLote'])->name('reporte.motivo_lote');
    Route::post('/reporte/{item}/motivo', [\App\Http\Controllers\InsumoPedidoController::class, 'reporteMotivo'])->whereNumber('item')->name('reporte.motivo');
    Route::get('/catalogo', [\App\Http\Controllers\InsumoPedidoController::class, 'catalogo'])->name('catalogo');
    Route::post('/catalogo', [\App\Http\Controllers\InsumoPedidoController::class, 'catalogoStore'])->name('catalogo.store');
    Route::post('/catalogo/{producto}/toggle', [\App\Http\Controllers\InsumoPedidoController::class, 'catalogoToggle'])->whereNumber('producto')->name('catalogo.toggle');
    Route::get('/{pedido}', [\App\Http\Controllers\InsumoPedidoController::class, 'show'])->whereNumber('pedido')->name('show');
    Route::get('/{pedido}/editar', [\App\Http\Controllers\InsumoPedidoController::class, 'edit'])->whereNumber('pedido')->name('edit');
    Route::post('/{pedido}', [\App\Http\Controllers\InsumoPedidoController::class, 'update'])->whereNumber('pedido')->name('update');
    Route::post('/{pedido}/enviar', [\App\Http\Controllers\InsumoPedidoController::class, 'enviar'])->whereNumber('pedido')->name('enviar');
    Route::post('/{pedido}/anular', [\App\Http\Controllers\InsumoPedidoController::class, 'anular'])->whereNumber('pedido')->name('anular');
    Route::post('/{pedido}/items/{item}/marcar', [\App\Http\Controllers\InsumoPedidoController::class, 'marcarItem'])->whereNumber(['pedido', 'item'])->name('marcar');
    Route::post('/{pedido}/completar', [\App\Http\Controllers\InsumoPedidoController::class, 'completar'])->whereNumber('pedido')->name('completar');
    Route::get('/{pedido}/nota', [\App\Http\Controllers\InsumoPedidoController::class, 'nota'])->whereNumber('pedido')->name('nota');
});

$permisosIncentivo = array_merge(['incentivos'], array_values(array_filter(array_column(config('incentivos.modulos', []), 'permiso'))));
Route::middleware(['auth', 'permission:'.implode(',', $permisosIncentivo)])->prefix('incentivos')->name('incentivos.')->group(function () {
    Route::get('/{modulo}/cruce/buscar', [\App\Http\Controllers\IncentivoController::class, 'buscarCruce'])
        ->whereIn('modulo', array_keys(config('incentivos.modulos')))
        ->name('cruce.buscar');
    Route::post('/{modulo}/cruce', [\App\Http\Controllers\IncentivoController::class, 'guardarCruce'])
        ->whereIn('modulo', array_keys(config('incentivos.modulos')))
        ->name('cruce.guardar');
    Route::get('/{modulo}', [\App\Http\Controllers\IncentivoController::class, 'show'])
        ->whereIn('modulo', array_keys(config('incentivos.modulos')))
        ->name('show');
});

Route::middleware(['auth', 'permission:gerencial,ventas.diarias'])->prefix('metas-tienda')->name('metas_tienda.')->group(function () {
    Route::get('/', [\App\Http\Controllers\MetasTiendaController::class, 'index'])->name('index');
    Route::put('/', [\App\Http\Controllers\MetasTiendaController::class, 'update'])->name('update');
});

Route::middleware(['auth', 'permission:nomina,nomina.periodos'])->prefix('nomina')->name('nomina.')->group(function () {
    Route::get('/periodos', [PeriodoController::class, 'index'])->name('periodos.index');
    Route::post('/periodos', [PeriodoController::class, 'store'])->name('periodos.store');
    Route::get('/periodos/{periodo}', [PeriodoController::class, 'show'])->name('periodos.show');
    Route::get('/periodos/{periodo}/empleados', [PeriodoController::class, 'buscarEmpleados'])->name('periodos.empleados');
    Route::post('/periodos/{periodo}/movimientos', [PeriodoController::class, 'registrarMovimiento'])->name('periodos.movimientos.store');
    Route::post('/periodos/{periodo}/movimientos/aplicar', [PeriodoController::class, 'aplicarMovimientos'])->name('periodos.movimientos.aplicar');
    Route::get('/periodos/{periodo}/calcular', [PeriodoController::class, 'calcularForm'])->name('periodos.calcular.form');
    Route::post('/periodos/{periodo}/calcular', [PeriodoController::class, 'calcular'])->name('periodos.calcular');
    Route::post('/periodos/{periodo}/revertir', [PeriodoController::class, 'revertir'])->name('periodos.revertir');
    Route::post('/periodos/{periodo}/recalcular', [PeriodoController::class, 'recalcular'])->name('periodos.recalcular');
    Route::post('/periodos/{periodo}/aprobar', [PeriodoController::class, 'aprobar'])->name('periodos.aprobar');
    Route::post('/periodos/{periodo}/pagar', [PeriodoController::class, 'pagar'])->name('periodos.pagar');
    Route::post('/periodos/{periodo}/cerrar', [PeriodoController::class, 'cerrar'])->name('periodos.cerrar');
    Route::get('/periodos/{periodo}/txt-modal', [PeriodoController::class, 'modalTxt'])->name('periodos.txt_modal');
    Route::post('/periodos/{periodo}/enviar-finanzas', [PeriodoController::class, 'enviarFinanzas'])->name('periodos.enviar_finanzas');
    Route::get('/periodos/{periodo}/banco/{empresa}', [PeriodoController::class, 'exportarBanco'])->name('periodos.banco');
    Route::post('/periodos/{periodo}/banco', [PeriodoController::class, 'exportarBancoTodo'])->name('periodos.banco_todo');
    Route::get('/periodos/{periodo}/relacion', [PeriodoController::class, 'relacion'])->name('periodos.relacion');
    Route::get('/periodos/{periodo}/reporte-sedes.pdf', [PeriodoController::class, 'reporteSedesPdf'])->name('periodos.reporte_sedes');
    Route::get('/periodos/{periodo}/reporte-gastos-personal.pdf', [PeriodoController::class, 'reporteGastosPersonalPdf'])->name('periodos.reporte_gastos_personal');
    Route::get('/periodos/{periodo}/diferenciales-tasa', [PeriodoDiferencialTasaController::class, 'index'])->name('periodos.diferenciales_tasa.index');
    Route::get('/periodos/{periodo}/diferenciales-tasa/nuevo', [PeriodoDiferencialTasaController::class, 'create'])->name('periodos.diferenciales_tasa.create');
    Route::post('/periodos/{periodo}/diferenciales-tasa', [PeriodoDiferencialTasaController::class, 'store'])->name('periodos.diferenciales_tasa.store');
    Route::get('/periodos/{periodo}/diferenciales-tasa/{diferencial}', [PeriodoDiferencialTasaController::class, 'show'])->name('periodos.diferenciales_tasa.show');
    Route::delete('/periodos/{periodo}/diferenciales-tasa/{diferencial}', [PeriodoDiferencialTasaController::class, 'destroy'])->name('periodos.diferenciales_tasa.destroy');
    Route::get('/periodos/{periodo}/diferenciales-tasa/{diferencial}/reporte', [PeriodoDiferencialTasaController::class, 'reporte'])->name('periodos.diferenciales_tasa.reporte');
    Route::get('/periodos/{periodo}/diferenciales-tasa/{diferencial}/banco/{empresa}', [PeriodoDiferencialTasaController::class, 'banco'])->name('periodos.diferenciales_tasa.banco');

    Route::get('/periodos/{periodo}/ajustes-pago', [PeriodoAjusteController::class, 'index'])->name('periodos.ajustes.index');
    Route::get('/periodos/{periodo}/ajustes-pago/nuevo', [PeriodoAjusteController::class, 'create'])->name('periodos.ajustes.create');
    Route::post('/periodos/{periodo}/ajustes-pago', [PeriodoAjusteController::class, 'store'])->name('periodos.ajustes.store');
    Route::get('/periodos/{periodo}/ajustes-pago/{ajuste}', [PeriodoAjusteController::class, 'show'])->whereNumber('ajuste')->name('periodos.ajustes.show');
    Route::delete('/periodos/{periodo}/ajustes-pago/{ajuste}', [PeriodoAjusteController::class, 'destroy'])->whereNumber('ajuste')->name('periodos.ajustes.destroy');
    Route::get('/periodos/{periodo}/ajustes-pago/{ajuste}/reporte', [PeriodoAjusteController::class, 'reporte'])->whereNumber('ajuste')->name('periodos.ajustes.reporte');
    Route::get('/periodos/{periodo}/ajustes-pago/{ajuste}/banco/{empresa}', [PeriodoAjusteController::class, 'banco'])->whereNumber('ajuste')->name('periodos.ajustes.banco');
});

Route::middleware(['auth', 'permission:nomina,nomina.comisiones'])->prefix('nomina')->name('nomina.')->group(function () {
    Route::get('/comisiones', [ComisionController::class, 'index'])->name('comisiones.index');
    Route::get('/comisiones/{periodo}', [ComisionController::class, 'show'])->name('comisiones.show');
    Route::get('/comisiones/{periodo}/relacion', [ComisionController::class, 'relacion'])->name('comisiones.relacion');
    Route::get('/comisiones/{periodo}/reporte-sedes.pdf', [ComisionController::class, 'reporteSedesPdf'])->name('comisiones.reporte_sedes');
    Route::post('/comisiones/{periodo}/recalcular', [ComisionController::class, 'recalcular'])->name('comisiones.recalcular');
    Route::get('/comisiones/{periodo}/empleados', [ComisionController::class, 'buscarEmpleados'])->name('comisiones.empleados');
    Route::post('/comisiones/{periodo}/ajustes', [ComisionController::class, 'registrarAjuste'])->name('comisiones.ajustes.store');
    Route::post('/comisiones/{periodo}/bonos/aplicar', [ComisionController::class, 'aplicarBonos'])->name('comisiones.bonos.aplicar');
    Route::post('/comisiones/{periodo}/bonos/{ajuste}', [ComisionController::class, 'quitarBono'])->name('comisiones.bonos.quitar');
    Route::post('/comisiones/{periodo}/empleados/{empleado}/bono', [ComisionController::class, 'guardarBonoRapido'])->name('comisiones.bono_rapido');
    Route::get('/comisiones/{periodo}/empleados/{empleado}/bonos', [ComisionController::class, 'opcionesBono'])->name('comisiones.bonos.opciones');
    Route::post('/comisiones/{periodo}/empleados/{empleado}/bonos/agregar', [ComisionController::class, 'agregarBono'])->name('comisiones.bonos.agregar');
    Route::post('/comisiones/{periodo}/empleados/{empleado}/bonos/anular', [ComisionController::class, 'anularBono'])->name('comisiones.bonos.anular');
    Route::get('/comisiones/{periodo}/empleados/{empleado}/deducciones', [ComisionController::class, 'opcionesDeduccion'])->name('comisiones.deducciones.opciones');
    Route::post('/comisiones/{periodo}/empleados/{empleado}/deducciones/anular', [ComisionController::class, 'anularDeduccion'])->name('comisiones.deducciones.anular');
    Route::post('/comisiones/{periodo}/empleados/{empleado}/deducciones/aplicar', [ComisionController::class, 'aplicarDeduccion'])->name('comisiones.deducciones.aplicar');
    Route::post('/comisiones/{periodo}/empleados/{empleado}/descuento', [ComisionController::class, 'guardarDescuentoRapido'])->name('comisiones.descuento_rapido');
    Route::post('/comisiones/{periodo}/empleados/{empleado}/exento-retencion', [ComisionController::class, 'toggleExentoRetencion'])->name('comisiones.exento_retencion');
    Route::post('/comisiones/{periodo}/empleados/{empleado}/egresos-st', [ComisionController::class, 'registrarEgresoSt'])->name('comisiones.egresos_st.store');
    Route::post('/comisiones/{periodo}/empleados/{empleado}/egresos-st/aplicar', [ComisionController::class, 'aplicarEgresosSt'])->name('comisiones.egresos_st.aplicar');
    Route::delete('/comisiones/{periodo}/egresos-st/{ajuste}', [ComisionController::class, 'quitarEgresoSt'])->name('comisiones.egresos_st.destroy');
    Route::get('/comisiones/{periodo}/txt-modal', [ComisionController::class, 'modalTxt'])->name('comisiones.txt_modal');
    Route::post('/comisiones/{periodo}/enviar-finanzas', [ComisionController::class, 'enviarFinanzas'])->name('comisiones.enviar_finanzas');
    Route::get('/comisiones/{periodo}/banco/{empresa}', [ComisionController::class, 'exportarBanco'])->name('comisiones.banco');
    Route::post('/comisiones/{periodo}/banco', [ComisionController::class, 'exportarBancoTodo'])->name('comisiones.banco_todo');
    Route::get('/comisiones/{periodo}/diferenciales', [ComisionDiferencialController::class, 'index'])->name('comisiones.diferenciales.index');
    Route::get('/comisiones/{periodo}/diferenciales/nuevo', [ComisionDiferencialController::class, 'create'])->name('comisiones.diferenciales.create');
    Route::post('/comisiones/{periodo}/diferenciales', [ComisionDiferencialController::class, 'store'])->name('comisiones.diferenciales.store');
    Route::get('/comisiones/{periodo}/diferenciales/{diferencial}', [ComisionDiferencialController::class, 'show'])->name('comisiones.diferenciales.show');
    Route::delete('/comisiones/{periodo}/diferenciales/{diferencial}', [ComisionDiferencialController::class, 'destroy'])->name('comisiones.diferenciales.destroy');
    Route::get('/comisiones/{periodo}/diferenciales/{diferencial}/reporte', [ComisionDiferencialController::class, 'reporte'])->name('comisiones.diferenciales.reporte');
    Route::get('/comisiones/{periodo}/diferenciales/{diferencial}/banco/{empresa}', [ComisionDiferencialController::class, 'banco'])->name('comisiones.diferenciales.banco');

    Route::get('/retenciones', [RetencionController::class, 'index'])->name('retenciones.index');

    Route::get('/reportes', [ReporteTrabajadorController::class, 'index'])->name('reportes.index');
    Route::get('/reportes/trabajador.pdf', [ReporteTrabajadorController::class, 'pdf'])->name('reportes.trabajador_pdf');
});

Route::middleware(['auth', 'permission:nomina'])->prefix('nomina')->name('nomina.')->group(function () {
    Route::get('/comisiones-marca', [ComisionMarcaController::class, 'index'])->name('comisiones_marca.index');
    Route::get('/comisiones-marca/reporte', [ComisionMarcaController::class, 'reporte'])->name('comisiones_marca.reporte');
    Route::get('/comisiones-marca/tasa', [ComisionMarcaController::class, 'tasa'])->name('comisiones_marca.tasa');
    Route::post('/comisiones-marca', [ComisionMarcaController::class, 'store'])->name('comisiones_marca.store');
    Route::delete('/comisiones-marca/{comision}', [ComisionMarcaController::class, 'destroy'])->name('comisiones_marca.destroy');

    Route::get('/', [EmpleadoController::class, 'index'])->name('index');

    Route::get('/empleados', [EmpleadoController::class, 'index'])->name('empleados.index');
    Route::get('/empleados/reporte.xlsx', [EmpleadoController::class, 'reporte'])->name('empleados.reporte');
    Route::get('/empleados/vendedores-parecidos', [EmpleadoController::class, 'vendedoresParecidos'])->name('empleados.vendedores_parecidos');
    Route::get('/empleados/create', [EmpleadoController::class, 'create'])->name('empleados.create');
    Route::post('/empleados', [EmpleadoController::class, 'store'])->name('empleados.store');
    Route::get('/empleados/{empleado}', [EmpleadoController::class, 'show'])->name('empleados.show');
    Route::get('/empleados/{empleado}/edit', [EmpleadoController::class, 'edit'])->name('empleados.edit');
    Route::put('/empleados/{empleado}', [EmpleadoController::class, 'update'])->name('empleados.update');
    Route::delete('/empleados/{empleado}', [EmpleadoController::class, 'destroy'])->name('empleados.destroy');

    Route::get('/prestamos', [PrestamoController::class, 'index'])->name('prestamos.index');
    Route::post('/prestamos', [PrestamoController::class, 'storeEscritorio'])->name('prestamos.escritorio');
    Route::get('/prestamos/txt', [PrestamoController::class, 'exportarTxt'])->name('prestamos.txt');
    Route::get('/prestamos/excel', [PrestamoController::class, 'exportarExcel'])->name('prestamos.excel');
    Route::post('/prestamos/programar', [PrestamoController::class, 'programar'])->name('prestamos.programar');
    Route::post('/prestamos/empleado/{empleado}/cobrar', [PrestamoController::class, 'cobrar'])->name('prestamos.cobrar');
    Route::post('/empleados/{empleado}/prestamos', [PrestamoController::class, 'store'])->name('prestamos.store');
    Route::post('/prestamos/{prestamo}/pagos', [PrestamoController::class, 'abonar'])->name('prestamos.abonar');
    Route::post('/prestamos/{prestamo}/cancelar', [PrestamoController::class, 'cancelar'])->name('prestamos.cancelar');
    Route::get('/adelantos', [AbonoSueldoController::class, 'index'])->name('adelantos.index');
    Route::post('/adelantos', [AbonoSueldoController::class, 'storeEscritorio'])->name('adelantos.store');
    Route::get('/adelantos/txt', [AbonoSueldoController::class, 'exportarTxt'])->name('adelantos.txt');
    Route::post('/adelantos/marcar-pagado', [AbonoSueldoController::class, 'marcarPagadoSinEmpresa'])->name('adelantos.marcar_pagado');
    Route::get('/adelantos/excel', [AbonoSueldoController::class, 'exportarExcel'])->name('adelantos.excel');
    Route::post('/empleados/{empleado}/abonos-sueldo', [AbonoSueldoController::class, 'store'])->name('abonos_sueldo.store');
    Route::post('/abonos-sueldo/{abono}/cancelar', [AbonoSueldoController::class, 'cancelar'])->name('abonos_sueldo.cancelar');
    Route::post('/empleados/{empleado}/deducciones', [DeduccionController::class, 'store'])->name('deducciones.store');
    Route::post('/deducciones/{deduccion}/cancelar', [DeduccionController::class, 'cancelar'])->name('deducciones.cancelar');
    Route::get('/ajustes', [AjusteController::class, 'index'])->name('ajustes.index');
    Route::get('/ajustes/excel', [AjusteController::class, 'exportarExcel'])->name('ajustes.excel');
    Route::post('/ajustes', [AjusteController::class, 'storeEscritorio'])->name('ajustes.escritorio');
    Route::post('/empleados/{empleado}/ajustes', [AjusteController::class, 'store'])->name('ajustes.store');
    Route::post('/ajustes/{ajuste}/cancelar', [AjusteController::class, 'cancelar'])->name('ajustes.cancelar');
    Route::get('/mercancia', [MercanciaController::class, 'index'])->name('mercancia.index');
    Route::get('/mercancia/excel', [MercanciaController::class, 'exportarExcel'])->name('mercancia.excel');
    Route::post('/mercancia', [MercanciaController::class, 'storeEscritorio'])->name('mercancia.escritorio');
    Route::post('/empleados/{empleado}/mercancia', [MercanciaController::class, 'store'])->name('mercancia.store');
    Route::post('/mercancia/{descuento}/cancelar', [MercanciaController::class, 'cancelar'])->name('mercancia.cancelar');
    Route::post('/empleados/{empleado}/comision-abonos', [ComisionAjusteController::class, 'storeAbono'])->name('comision_abonos.store');
    Route::post('/empleados/{empleado}/comision-descuentos', [ComisionAjusteController::class, 'storeDescuento'])->name('comision_descuentos.store');
    Route::post('/empleados/{empleado}/inasistencias', [AttendanceController::class, 'storeInasistencia'])->name('inasistencias.store');
    Route::post('/empleados/{empleado}/inasistencias/hoy', [AttendanceController::class, 'marcarFaltoHoy'])->name('inasistencias.hoy');
    Route::post('/inasistencias/{inasistencia}/cancelar', [AttendanceController::class, 'cancelarInasistencia'])->name('inasistencias.cancelar');
    Route::get('/inasistencias', [AttendanceController::class, 'indexInasistencias'])->name('inasistencias.index');
    Route::get('/inasistencias/excel', [AttendanceController::class, 'exportarExcelInasistencias'])->name('inasistencias.excel');
    Route::post('/inasistencias', [AttendanceController::class, 'storeInasistenciasMasivas'])->name('inasistencias.masivas');
    Route::get('/horas-extras', [AttendanceController::class, 'indexHorasExtras'])->name('horas_extras.index');
    Route::get('/horas-extras/excel', [AttendanceController::class, 'exportarExcelHorasExtras'])->name('horas_extras.excel');
    Route::post('/horas-extras', [AttendanceController::class, 'storeHorasExtrasMasivas'])->name('horas_extras.masivas');
    Route::post('/empleados/{empleado}/horas-extras', [AttendanceController::class, 'storeHorasExtras'])->name('horas_extras.store');
    Route::post('/horas-extras/{horaExtra}/cancelar', [AttendanceController::class, 'cancelarHorasExtras'])->name('horas_extras.cancelar');

    Route::get('/organizacion', [OrganizacionController::class, 'index'])->name('organizacion');

    Route::get('/sedes', [SedeNominaController::class, 'index'])->name('sedes.index');
    Route::post('/sedes', [SedeNominaController::class, 'store'])->name('sedes.store');
    Route::put('/sedes/{sede}', [SedeNominaController::class, 'update'])->name('sedes.update');

    Route::get('/cargos', [CargoController::class, 'index'])->name('cargos.index');
    Route::post('/cargos', [CargoController::class, 'store'])->name('cargos.store');
    Route::put('/cargos/{cargo}', [CargoController::class, 'update'])->name('cargos.update');

    Route::get('/empresas', [EmpresaNominaController::class, 'index'])->name('empresas.index');
    Route::post('/empresas', [EmpresaNominaController::class, 'store'])->name('empresas.store');
    Route::put('/empresas/{empresa}', [EmpresaNominaController::class, 'update'])->name('empresas.update');

    Route::get('/configuracion', [ConfiguracionController::class, 'index'])->name('configuracion.index');
    Route::put('/configuracion', [ConfiguracionController::class, 'update'])->name('configuracion.update');
});

Route::middleware(['auth', 'permission:nomina,nomina.faltante_caja'])->prefix('nomina')->name('nomina.')->group(function () {
    Route::get('/faltante-caja', [FaltanteCajaController::class, 'index'])->name('faltante_caja.index');
    Route::get('/faltante-caja/excel', [FaltanteCajaController::class, 'exportarExcel'])->name('faltante_caja.excel');
    Route::get('/faltante-caja/por-cobrar', [FaltanteCajaController::class, 'porCobrar'])->name('faltante_caja.por_cobrar');
    Route::get('/faltante-caja/historial/{empleado?}', [FaltanteCajaController::class, 'historial'])->name('faltante_caja.historial');
    Route::post('/faltante-caja', [FaltanteCajaController::class, 'store'])->name('faltante_caja.store');
    Route::post('/faltante-caja/cuenta', [FaltanteCajaController::class, 'descontarCuenta'])->name('faltante_caja.cuenta');
    Route::post('/faltante-caja/{descuento}/decidir', [FaltanteCajaController::class, 'decidir'])->name('faltante_caja.decidir');
    Route::post('/faltante-caja/{descuento}/cancelar', [FaltanteCajaController::class, 'cancelar'])->name('faltante_caja.cancelar');
});

Route::middleware(['auth', 'permission:nomina.equipo'])->prefix('nomina/equipo')->name('nomina.equipo.')->group(function () {
    Route::get('/', [EquipoNominaController::class, 'index'])->name('index');
    Route::get('/{periodo}/comisiones', [EquipoNominaController::class, 'comisiones'])->name('comisiones');
    Route::get('/{periodo}', [EquipoNominaController::class, 'show'])->name('show');
});

Route::middleware(['auth', 'permission:nomina,nomina.deudas'])->prefix('nomina')->name('nomina.')->group(function () {
    Route::get('/deudas', [DeudasPersonalController::class, 'index'])->name('deudas.index');
    Route::get('/deudas/{empleado}', [DeudasPersonalController::class, 'show'])->name('deudas.show');
});

Route::middleware(['auth', 'permission:nomina,nomina.dias_libres'])->prefix('nomina/dias-libres')->name('nomina.dias_libres.')->group(function () {
    Route::get('/', [DiasLibresController::class, 'index'])->name('index');
    Route::get('/reporte.pdf', [DiasLibresController::class, 'pdf'])->name('pdf');
    Route::post('/toggle', [DiasLibresController::class, 'toggle'])->name('toggle');
    Route::post('/sync', [DiasLibresController::class, 'sync'])->name('sync');
    Route::post('/aprobar', [DiasLibresController::class, 'aprobar'])->name('aprobar');
});

// Notifications routes for all authenticated users
// Catálogo público (sin usuario): ver y descargar PDF
Route::get('/catalogo', [\App\Http\Controllers\CatalogoController::class, 'index'])->name('catalogo.index');
Route::get('/catalogo/cliente/{token}', [\App\Http\Controllers\CatalogoController::class, 'cliente'])
    ->where('token', '[A-Za-z0-9_-]{16,80}')
    ->name('catalogo.cliente');
Route::get('/catalogo/pdf', [\App\Http\Controllers\CatalogoController::class, 'exportPdf'])->name('catalogo.pdf');

Route::middleware('auth')->group(function () {
    // Catálogo: acciones que sí requieren sesión
    Route::get('/catalogo/precios.xlsx', [\App\Http\Controllers\CatalogoController::class, 'exportarPrecios'])
        ->middleware('permission:catalogo.exportar_precios')
        ->name('catalogo.precios.export');
    Route::get('/catalogo/ir-clientes', [\App\Http\Controllers\CatalogoController::class, 'irClientes'])->name('catalogo.ir_clientes');
    Route::post('/catalogo/upload-image', [\App\Http\Controllers\CatalogoController::class, 'uploadImageByUrl'])->name('catalogo.upload_image');
    Route::delete('/catalogo/imagenes/{imagen}', [\App\Http\Controllers\CatalogoController::class, 'borrarImagen'])->whereNumber('imagen')->name('catalogo.imagen.destroy');

    Route::get('/notificaciones', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notificaciones/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::get('/notificaciones/{notification}/accion', [NotificationController::class, 'act'])->name('notifications.act');
    Route::post('/notificaciones/read-all', [NotificationController::class, 'readAll'])->name('notifications.read_all');
});

// User profile: change sede
Route::middleware('auth')->group(function () {
    Route::get('/perfil/sede', [\App\Http\Controllers\UserSedeController::class, 'edit'])->name('user.sede.edit');
    Route::post('/perfil/sede', [\App\Http\Controllers\UserSedeController::class, 'update'])->name('user.sede.update');
});

// Flujo de Caja: el rol «avances» entra solo a «Otros egresos (avances y cambios)»; el controlador limita la categoría.
Route::middleware('auth')->prefix('finanzas')->group(function () {
    Route::get('/flujo-caja', [FinanzasController::class, 'flujoCaja'])->middleware('permission:finanzas.ver,finanzas.avances')->name('finanzas.flujo_caja');
    Route::post('/flujo-caja/parse-desglose', [FinanzasController::class, 'parseArchivoDesglose'])->middleware('permission:finanzas.ver,finanzas.avances')->name('finanzas.parse_desglose');
    Route::get('/flujo-caja/api/bcv', [FinanzasController::class, 'fetchBcvApi'])->middleware('permission:finanzas.ver,finanzas.avances')->name('finanzas.api_bcv');
    Route::get('/flujo-caja/reporte', [FinanzasController::class, 'reporteFlujoCajaBusqueda'])->middleware('permission:finanzas.ver,finanzas.avances')->name('finanzas.flujo_caja.reporte');
    Route::post('/flujo-caja/egreso', [FinanzasController::class, 'storeEgreso'])->middleware('permission:finanzas.editar,finanzas.avances')->name('finanzas.store_egreso');
    Route::post('/flujo-caja/egreso/{id}', [FinanzasController::class, 'updateEgreso'])->middleware('permission:finanzas.editar,finanzas.avances')->name('finanzas.update_egreso');
    Route::post('/flujo-caja/ocr-receipt', [FinanzasController::class, 'ocrReceipt'])->middleware('permission:finanzas.editar,finanzas.avances')->name('finanzas.ocr_receipt');
    Route::delete('/flujo-caja/egreso/{id}', [FinanzasController::class, 'destroyEgreso'])->middleware('permission:finanzas.eliminar,finanzas.avances')->name('finanzas.destroy_egreso');
});

// Finanzas routes
Route::middleware(['auth', 'permission:finanzas.ver'])->prefix('finanzas')->group(function () {
    Route::get('/cuentas-por-pagar', [\App\Http\Controllers\CuentaPorPagarController::class, 'index'])->name('finanzas.cuentas_por_pagar');
    Route::get('/cuentas-por-pagar/dashboard', [\App\Http\Controllers\CuentaPorPagarController::class, 'dashboard'])->name('finanzas.cuentas_por_pagar.dashboard');
    Route::get('/cuentas-por-pagar/reporte-vencimiento', [\App\Http\Controllers\CuentaPorPagarController::class, 'reporteVencimiento'])->name('finanzas.cuentas_por_pagar.reporte_vencimiento');
    Route::get('/cuentas-por-pagar/reporte', [\App\Http\Controllers\CuentaPorPagarController::class, 'reporteGeneral'])->name('finanzas.cuentas_por_pagar.reporte');
    Route::get('/cuentas-por-pagar/transito', [\App\Http\Controllers\CuentaPorPagarController::class, 'transito'])->name('finanzas.cuentas_por_pagar.transito');
    Route::get('/cuentas-por-pagar/transito/{id}', [\App\Http\Controllers\CuentaPorPagarController::class, 'detalleTransito'])->whereNumber('id')->name('finanzas.cuentas_por_pagar.transito.detalle');
    Route::get('/my-delivery', [\App\Http\Controllers\MyDeliveryController::class, 'index'])->name('finanzas.my_delivery');
    Route::get('/gasto-directivos', [\App\Http\Controllers\GastoDirectivosController::class, 'index'])->name('finanzas.gasto_directivos');
    Route::get('/gasto-directivos/reporte', [\App\Http\Controllers\GastoDirectivosController::class, 'reporte'])->name('finanzas.gasto_directivos.reporte');
    Route::get('/estado-resultados', [\App\Http\Controllers\EstadoResultadosController::class, 'index'])->name('finanzas.estado_resultados');
    Route::post('/estado-resultados/inventarios', [\App\Http\Controllers\EstadoResultadosController::class, 'guardarInventarios'])->name('finanzas.estado_resultados.inventarios');
    Route::get('/estado-resultados/export', [\App\Http\Controllers\EstadoResultadosController::class, 'export'])->name('finanzas.estado_resultados.export');
    Route::get('/gastos-fijos', [FinanzasController::class, 'gastosFijos'])->name('finanzas.gastos_fijos');
    Route::get('/gastos-fijos/pendientes', [FinanzasController::class, 'getGastosFijosParaVincular'])->name('finanzas.gastos_fijos.pendientes');
    Route::get('/flujo-caja/cobranza-facturas', [FinanzasController::class, 'buscarFacturasCobranza'])->name('finanzas.cobranza_facturas');
    Route::get('/pagos-manual-nomina', [\App\Http\Controllers\Finanzas\PagoManualNominaController::class, 'index'])->name('finanzas.pagos_manual_nomina.index');
    Route::get('/pagos-manual-nomina/excel', [\App\Http\Controllers\Finanzas\PagoManualNominaController::class, 'excel'])->name('finanzas.pagos_manual_nomina.excel');
    Route::get('/pagos-manual-nomina/{pago}/pagar', [\App\Http\Controllers\Finanzas\PagoManualNominaController::class, 'pagar'])->whereNumber('pago')->name('finanzas.pagos_manual_nomina.pagar');
    Route::post('/pagos-manual-nomina/{pago}/deshacer', [\App\Http\Controllers\Finanzas\PagoManualNominaController::class, 'deshacer'])->whereNumber('pago')->name('finanzas.pagos_manual_nomina.deshacer');
    Route::get('/configuracion', [\App\Http\Controllers\FinanzasConfiguracionController::class, 'index'])->name('finanzas.configuracion');
    Route::get('/cuentas', [\App\Http\Controllers\FinanzasCuentasController::class, 'index'])->name('finanzas.cuentas');

    Route::middleware(['permission:finanzas.editar'])->group(function () {
        Route::post('/configuracion', [\App\Http\Controllers\FinanzasConfiguracionController::class, 'store'])->name('finanzas.configuracion.store');
        Route::post('/configuracion/{catalogo}/activo', [\App\Http\Controllers\FinanzasConfiguracionController::class, 'toggle'])->name('finanzas.configuracion.toggle');
        Route::post('/configuracion/{catalogo}/vehiculo', [\App\Http\Controllers\FinanzasConfiguracionController::class, 'vehiculo'])->name('finanzas.configuracion.vehiculo');
        Route::post('/configuracion/{catalogo}/reporte', [\App\Http\Controllers\FinanzasConfiguracionController::class, 'reporte'])->name('finanzas.configuracion.reporte');
        Route::post('/cuentas', [\App\Http\Controllers\FinanzasCuentasController::class, 'crear'])->name('finanzas.cuentas.crear');
        Route::post('/cuentas/grupos', [\App\Http\Controllers\FinanzasCuentasController::class, 'grupos'])->name('finanzas.cuentas.grupos');
        Route::post('/cuentas/{cuenta}', [\App\Http\Controllers\FinanzasCuentasController::class, 'guardar'])->whereNumber('cuenta')->name('finanzas.cuentas.guardar');
        Route::post('/cuentas/{cuenta}/quitar', [\App\Http\Controllers\FinanzasCuentasController::class, 'ocultar'])->whereNumber('cuenta')->name('finanzas.cuentas.quitar');
        Route::post('/cuentas-por-pagar', [\App\Http\Controllers\CuentaPorPagarController::class, 'store'])->name('finanzas.cuentas_por_pagar.store');
        Route::post('/cuentas-por-pagar/transito/{id}/aceptar', [\App\Http\Controllers\CuentaPorPagarController::class, 'aceptar'])->whereNumber('id')->name('finanzas.cuentas_por_pagar.aceptar');
        Route::post('/cuentas-por-pagar/{id}/condiciones', [\App\Http\Controllers\CuentaPorPagarController::class, 'condiciones'])->whereNumber('id')->name('finanzas.cuentas_por_pagar.condiciones');
        Route::post('/cuentas-por-pagar/{id}/devolver', [\App\Http\Controllers\CuentaPorPagarController::class, 'devolver'])->whereNumber('id')->name('finanzas.cuentas_por_pagar.devolver');
        Route::get('/cuentas-por-pagar/suite/{id}/pagar', [\App\Http\Controllers\CuentaPorPagarController::class, 'pagarSuite'])
            ->whereNumber('id')
            ->name('finanzas.cuentas_por_pagar.suite.pagar');
        Route::post('/flujo-caja/reset', [FinanzasController::class, 'resetDaily'])->name('finanzas.reset_daily');
        Route::post('/flujo-caja/egresos-bulk', [FinanzasController::class, 'storeEgresosBulk'])->name('finanzas.store_egresos_bulk');
        Route::post('/flujo-caja/ocr-saldos', [FinanzasController::class, 'ocrSaldos'])->name('finanzas.ocr_saldos');
        Route::post('/flujo-caja/cuenta/{id}', [FinanzasController::class, 'updateCuenta'])->name('finanzas.update_cuenta');
        Route::post('/flujo-caja/resumen/{id}', [FinanzasController::class, 'updateResumen'])->name('finanzas.update_resumen');
        Route::post('/flujo-caja/planificacion/{id}', [FinanzasController::class, 'updatePlanificacion'])->name('finanzas.update_planificacion');
        Route::post('/gastos-fijos/monto', [FinanzasController::class, 'updateGastoFijoMonto'])->name('finanzas.gastos_fijos.monto');
        Route::post('/gastos-fijos/pagado', [FinanzasController::class, 'marcarGastoFijoPagado'])->name('finanzas.gastos_fijos.pagado');
        Route::post('/gastos-fijos/fecha', [FinanzasController::class, 'updateGastoFijoFecha'])->name('finanzas.gastos_fijos.fecha');
        Route::post('/gastos-fijos/costo', [FinanzasController::class, 'updateGastoFijoCosto'])->name('finanzas.gastos_fijos.costo');
        Route::post('/gastos-fijos/campo', [FinanzasController::class, 'updateGastoFijoCampo'])->name('finanzas.gastos_fijos.campo');
        Route::post('/gastos-fijos/config', [FinanzasController::class, 'updateGastoFijoConfig'])->name('finanzas.gastos_fijos.config');
        Route::post('/gastos-fijos/agregar', [FinanzasController::class, 'agregarGastoFijo'])->name('finanzas.gastos_fijos.agregar');
        Route::post('/gastos-fijos/eliminar', [FinanzasController::class, 'eliminarGastoFijoFila'])->name('finanzas.gastos_fijos.eliminar');
    });

    Route::delete('/flujo-caja/compra-divisa/{id}', [FinanzasController::class, 'destroyCompraDivisa'])
        ->middleware('permission:finanzas.eliminar')
        ->name('finanzas.destroy_compra_divisa');
});

// Conciliaciones routes - solo admin y contabilidad
Route::middleware(['auth', 'permission:conciliaciones'])->prefix('finanzas')->group(function () {
    Route::get('/calendario-conciliaciones', [FinanzasController::class, 'calendarioConciliaciones'])->name('finanzas.calendario_conciliaciones');
    Route::get('/calendario-conciliaciones/pdf', [FinanzasController::class, 'calendarioConciliacionesPdf'])->name('finanzas.calendario_conciliaciones.pdf');
    Route::get('/calendario-conciliaciones/movimientos', [FinanzasController::class, 'calendarioConciliacionesMovimientos'])->name('finanzas.calendario_conciliaciones.movimientos');
    Route::get('/conciliaciones', [FinanzasController::class, 'conciliaciones'])->name('finanzas.conciliaciones');
    Route::get('/conciliaciones/guia-documentos.pdf', [FinanzasController::class, 'guiaDocumentosConciliacionPdf'])->name('finanzas.conciliaciones.guia_documentos');
    Route::get('/conciliaciones/lotes', [FinanzasController::class, 'lotesPuntoVenta'])->name('finanzas.conciliaciones.lotes');
    Route::post('/conciliaciones/lotes/manual', [FinanzasController::class, 'conciliarLoteManual'])->name('finanzas.conciliaciones.lotes.manual');
    Route::post('/conciliaciones/lotes/registrar-lote', [FinanzasController::class, 'registrarLoteDesdeLiq'])->name('finanzas.conciliaciones.lotes.registrar_lote');
    Route::post('/conciliaciones/lotes/diferir', [FinanzasController::class, 'diferirLote'])->name('finanzas.conciliaciones.lotes.diferir');
    Route::post('/conciliaciones/lotes/quitar-repetidos', [FinanzasController::class, 'quitarLotesRepetidos'])->name('finanzas.conciliaciones.lotes.quitar_repetidos');
    Route::post('/conciliaciones/upload', [FinanzasController::class, 'uploadConciliacion'])->name('finanzas.conciliaciones.upload');
    Route::get('/conciliacion-divisas', [\App\Http\Controllers\ConciliacionUsdController::class, 'index'])->name('finanzas.conciliacion_usd.index');
    Route::post('/conciliacion-divisas/subir', [\App\Http\Controllers\ConciliacionUsdController::class, 'subir'])->name('finanzas.conciliacion_usd.subir');
    Route::post('/conciliacion-divisas/importar', [\App\Http\Controllers\ConciliacionUsdController::class, 'importar'])->name('finanzas.conciliacion_usd.importar');
    Route::post('/conciliacion-divisas/conciliar', [\App\Http\Controllers\ConciliacionUsdController::class, 'conciliar'])->name('finanzas.conciliacion_usd.conciliar');
    Route::post('/conciliacion-divisas/pagos', [\App\Http\Controllers\ConciliacionUsdController::class, 'subirPagos'])->name('finanzas.conciliacion_usd.pagos');
    Route::post('/conciliacion-divisas/accion', [\App\Http\Controllers\ConciliacionUsdController::class, 'accion'])->name('finanzas.conciliacion_usd.accion');
    Route::post('/conciliaciones/divisas/preview', [\App\Http\Controllers\ConciliacionDivisasController::class, 'preview'])->name('finanzas.conciliaciones.divisas.preview');
    Route::post('/conciliaciones/divisas/aplicar', [\App\Http\Controllers\ConciliacionDivisasController::class, 'aplicar'])->name('finanzas.conciliaciones.divisas.aplicar');
    Route::post('/conciliaciones/pagos-moviles/preview', [\App\Http\Controllers\PagosMovilesCloudController::class, 'preview'])->name('finanzas.conciliaciones.pagos_moviles.preview');
    Route::post('/conciliaciones/pagos-moviles/aplicar', [\App\Http\Controllers\PagosMovilesCloudController::class, 'aplicar'])->name('finanzas.conciliaciones.pagos_moviles.aplicar');
    Route::post('/conciliaciones/pagos-manuales/preview', [\App\Http\Controllers\PagosManualesController::class, 'preview'])->name('finanzas.conciliaciones.pagos_manuales.preview');
    Route::post('/conciliaciones/pagos-manuales/aplicar', [\App\Http\Controllers\PagosManualesController::class, 'aplicar'])->name('finanzas.conciliaciones.pagos_manuales.aplicar');
    Route::post('/conciliaciones/cashea/preview', [\App\Http\Controllers\CasheaConciliacionController::class, 'preview'])->name('finanzas.conciliaciones.cashea.preview');
    Route::post('/conciliaciones/mercantil-lotes/preview', [\App\Http\Controllers\MercantilLotesController::class, 'preview'])->name('finanzas.conciliaciones.mercantil_lotes.preview');
    Route::post('/conciliaciones/mercantil-lotes/aplicar', [\App\Http\Controllers\MercantilLotesController::class, 'aplicar'])->name('finanzas.conciliaciones.mercantil_lotes.aplicar');
    Route::post('/conciliaciones/cashea/aplicar', [\App\Http\Controllers\CasheaConciliacionController::class, 'aplicar'])->name('finanzas.conciliaciones.cashea.aplicar');
    Route::get('/conciliaciones/importaciones/{importacion}', [FinanzasController::class, 'estadoImportacion'])->whereNumber('importacion')->name('finanzas.conciliaciones.importaciones.show');
    Route::post('/conciliaciones/medios-pago', [FinanzasController::class, 'uploadMediosPago'])->name('finanzas.conciliaciones.medios_pago');
    Route::post('/conciliaciones/process', [FinanzasController::class, 'processConciliacion'])->name('finanzas.conciliaciones.process');
    Route::post('/conciliaciones/add-missing', [App\Http\Controllers\FinanzasController::class, 'addMissingConciliacion'])->name('finanzas.conciliaciones.add_missing');
    Route::post('/conciliaciones/ignore', [App\Http\Controllers\FinanzasController::class, 'ignoreConciliacion'])->name('finanzas.conciliaciones.ignore');
    Route::post('/conciliaciones/manual', [App\Http\Controllers\FinanzasController::class, 'manualConciliacion'])->name('finanzas.conciliaciones.manual');
    Route::post('/conciliaciones/marcar-comision', [App\Http\Controllers\FinanzasController::class, 'marcarComisionBancaria'])->name('finanzas.conciliaciones.marcar_comision');
    Route::get('/conciliaciones/devolucion/egresos', [FinanzasController::class, 'egresosParaDevolucion'])->name('finanzas.conciliaciones.devolucion.egresos');
    Route::post('/conciliaciones/devolucion', [FinanzasController::class, 'marcarDevolucion'])->name('finanzas.conciliaciones.devolucion');
    Route::post('/conciliaciones/transito-conciliar', [App\Http\Controllers\FinanzasController::class, 'marcarTransitoConciliado'])->name('finanzas.conciliaciones.transito_conciliar');
    Route::get('/conciliaciones/transito/buscar', [App\Http\Controllers\TransitoConciliacionController::class, 'buscar'])->name('finanzas.conciliaciones.transito.buscar');
    Route::post('/conciliaciones/transito/justificar', [App\Http\Controllers\TransitoConciliacionController::class, 'justificar'])->name('finanzas.conciliaciones.transito.justificar');
    Route::post('/conciliaciones/transito/anular-duplicado', [App\Http\Controllers\TransitoConciliacionController::class, 'anularDuplicado'])->name('finanzas.conciliaciones.transito.anular_duplicado');
    Route::post('/conciliaciones/transito/mes-siguiente', [App\Http\Controllers\FinanzasController::class, 'diferirEgresoTransito'])->name('finanzas.conciliaciones.transito.diferir');
    Route::post('/conciliaciones/linea/justificar', [App\Http\Controllers\TransitoConciliacionController::class, 'justificarLinea'])->name('finanzas.conciliaciones.linea.justificar');
    Route::post('/conciliaciones/linea/deshacer-justificacion', [App\Http\Controllers\TransitoConciliacionController::class, 'deshacerJustificacion'])->name('finanzas.conciliaciones.linea.deshacer_justificacion');
    Route::post('/conciliaciones/transito/deshacer-justificacion', [App\Http\Controllers\TransitoConciliacionController::class, 'deshacerTransito'])->name('finanzas.conciliaciones.transito.deshacer_justificacion');
    Route::post('/conciliaciones/recalcular', App\Http\Controllers\ConciliacionRecalcularController::class)->name('finanzas.conciliaciones.recalcular');
    Route::post('/conciliaciones/clear', [App\Http\Controllers\FinanzasController::class, 'clearConciliacion'])->name('finanzas.conciliaciones.clear');
    Route::get('/conciliaciones/reporte', [App\Http\Controllers\FinanzasController::class, 'reporteConciliacion'])->name('finanzas.conciliaciones.reporte');
    Route::get('/conciliaciones/reporte-banco', [App\Http\Controllers\FinanzasController::class, 'reporteBancoPdf'])->name('finanzas.conciliaciones.reporte-banco');
    Route::post('/conciliaciones/periodos', [FinanzasController::class, 'marcarConciliacionPeriodo'])->name('finanzas.conciliaciones.periodos.store');
    Route::delete('/conciliaciones/periodos/{cierre}', [FinanzasController::class, 'quitarConciliacionPeriodo'])->name('finanzas.conciliaciones.periodos.destroy');
    Route::post('/conciliaciones/periodos/sin-movimientos', [FinanzasController::class, 'marcarSinMovimientos'])->name('finanzas.conciliaciones.periodos.sin_movimientos');
});

// Cobranza routes
Route::middleware(['auth', 'permission:cobranza'])->prefix('cobranza')->group(function () {
    Route::get('/', [CobranzaController::class, 'index'])->name('cobranza.index');
    Route::get('/pdf', [CobranzaController::class, 'descargarReportePdf'])->name('cobranza.pdf');
    Route::get('/pdf-deudores-unicos', [CobranzaController::class, 'descargarDeudoresUnicosPdf'])->name('cobranza.pdf_deudores_unicos');
    Route::post('/importar', [CobranzaController::class, 'importarExcel'])->name('cobranza.importar');
    Route::post('/limpiar', [CobranzaController::class, 'limpiarClientes'])->name('cobranza.limpiar');
    Route::post('/guardar-resumen', [CobranzaController::class, 'guardarResumen'])->name('cobranza.guardar_resumen');
    Route::post('/marcar-personal', [CobranzaController::class, 'marcarPersonal'])->name('cobranza.marcar_personal');
    Route::post('/marcar-pagado-manualmente', [CobranzaController::class, 'marcarPagadoManualmente'])->name('cobranza.marcar_pagado');
    Route::post('/marcar-apartado', [CobranzaController::class, 'marcarApartado'])->name('cobranza.marcar_apartado');
    Route::post('/marcar-ventas-mayor', [CobranzaController::class, 'marcarVentasMayor'])->name('cobranza.marcar_ventas_mayor');
    Route::post('/guardar-nota', [CobranzaController::class, 'guardarNota'])->name('cobranza.guardar_nota');
    Route::post('/guardar-alerta-pago', [CobranzaController::class, 'guardarAlertaPago'])->name('cobranza.guardar_alerta_pago');
    Route::post('/guardar-intermediario', [CobranzaController::class, 'guardarIntermediario'])->name('cobranza.guardar_intermediario');
    Route::get('/facturas-cerradas', [\App\Http\Controllers\Cobranza\FacturasCerradasController::class, 'index'])->name('cobranza.facturas_cerradas');
    Route::delete('/facturas-cerradas/{id}', [\App\Http\Controllers\Cobranza\FacturasCerradasController::class, 'reabrir'])->whereNumber('id')->name('cobranza.facturas_cerradas.reabrir');
    Route::get('/flujo-caja', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'index'])->name('cobranza.flujo.index');
    Route::post('/flujo-caja', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'store'])->name('cobranza.flujo.store');
    Route::put('/flujo-caja/{movimiento}', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'update'])->whereNumber('movimiento')->name('cobranza.flujo.update');
    Route::delete('/flujo-caja/{movimiento}', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'destroy'])->whereNumber('movimiento')->name('cobranza.flujo.destroy');
    Route::get('/flujo-caja/facturas', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'buscarFacturas'])->name('cobranza.flujo.facturas');
    Route::get('/flujo-caja/excel', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'excel'])->name('cobranza.flujo.excel');
    Route::get('/flujo-caja/pdf', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'pdf'])->name('cobranza.flujo.pdf');
    Route::prefix('archivero')->name('cobranza.archivero.')->controller(\App\Http\Controllers\Cobranza\ArchiveroController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/subir', 'subir')->name('subir');
        Route::post('/carpeta', 'crearCarpeta')->name('carpeta');
        Route::get('/archivo/{archivo}', 'ver')->whereNumber('archivo')->name('ver');
        Route::delete('/archivo/{archivo}', 'borrar')->whereNumber('archivo')->name('borrar');
    });
    Route::get('/flujo-caja/{movimiento}/recibo', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'recibo'])->whereNumber('movimiento')->name('cobranza.flujo.recibo');
    Route::post('/flujo-caja/asientos', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'storeAsiento'])->name('cobranza.flujo.asientos.store');
    Route::delete('/flujo-caja/asientos/{asiento}', [\App\Http\Controllers\Cobranza\FlujoCajaCobranzaController::class, 'destroyAsiento'])->whereNumber('asiento')->name('cobranza.flujo.asientos.destroy');
    Route::get('/cliente/{codigo_cliente}/estado-cuenta', [CobranzaController::class, 'estadoCuentaCliente'])->name('cobranza.estado_cuenta.cliente');
    Route::get('/cliente/{codigo_cliente}/estado-cuenta/pdf', [CobranzaController::class, 'estadoCuentaClientePdf'])->name('cobranza.estado_cuenta.cliente.pdf');
    Route::get('/cliente/{codigo_cliente}/estado-cuenta/excel', [CobranzaController::class, 'estadoCuentaClienteExcel'])->name('cobranza.estado_cuenta.cliente.excel');
    Route::post('/cliente/{codigo_cliente}/estado-cuenta/concepto', [CobranzaController::class, 'guardarConceptoEstadoCuenta'])->name('cobranza.estado_cuenta.cliente.concepto');
    Route::get('/{codigo_cliente}/llamadas', [CobranzaController::class, 'obtenerLlamadas'])->name('cobranza.llamadas.get');
    Route::post('/{codigo_cliente}/llamadas', [CobranzaController::class, 'guardarLlamada'])->name('cobranza.llamadas.store');
    Route::delete('/llamadas/{id}', [CobranzaController::class, 'eliminarLlamada'])->name('cobranza.llamadas.destroy');
    Route::get('/{numero_documento}/estado-cuenta', [CobranzaController::class, 'estadoCuenta'])->name('cobranza.estado_cuenta.get');
});
Route::get('/finanzas/reporte-consolidado', [App\Http\Controllers\FinanzasController::class, 'reporteConsolidado'])->name('finanzas.reporte_consolidado');

// Contratos / Seguimiento de cobranza routes
Route::middleware(['auth', 'permission:contratos'])->prefix('contratos')->group(function () {
    Route::get('/', [App\Http\Controllers\ContratoController::class, 'index'])->name('contratos.index');
    Route::get('/lista', [App\Http\Controllers\ContratoController::class, 'listar'])->name('contratos.lista');
    Route::get('/lista/pdf', [App\Http\Controllers\ContratoController::class, 'listaPdf'])->name('contratos.lista.pdf');
    Route::get('/calendario', [App\Http\Controllers\ContratoController::class, 'calendario'])->name('contratos.calendario');
    Route::prefix('estados-cuenta')->name('contratos.estados_cuenta.')->controller(App\Http\Controllers\ContratoEstadoCuentaController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{intermediario}', 'show')->whereNumber('intermediario')->name('show');
        Route::put('/{intermediario}', 'update')->whereNumber('intermediario')->name('update');
        Route::delete('/{intermediario}', 'destroy')->whereNumber('intermediario')->name('destroy');
        Route::get('/{intermediario}/pdf', 'pdf')->whereNumber('intermediario')->name('pdf');
        Route::post('/{intermediario}/contratos', 'asignar')->whereNumber('intermediario')->name('asignar');
        Route::delete('/{intermediario}/contratos/{contrato}', 'quitar')->whereNumber('intermediario')->whereNumber('contrato')->name('quitar');
    });
    Route::get('/crear', [App\Http\Controllers\ContratoController::class, 'create'])->name('contratos.create');
    Route::post('/', [App\Http\Controllers\ContratoController::class, 'store'])->name('contratos.store');
    Route::post('/importar', [App\Http\Controllers\ContratoController::class, 'importarExcel'])->name('contratos.importar');
    Route::post('/seguimiento', [App\Http\Controllers\ContratoController::class, 'agregarSeguimiento'])->name('contratos.seguimiento');

    Route::prefix('garantias')->name('contratos.garantias.')->controller(App\Http\Controllers\ContratoGarantiaController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/crear', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/clasificar/{contrato}', 'clasificar')->whereNumber('contrato')->name('clasificar');
        Route::post('/clasificar/{contrato}', 'clasificarStore')->whereNumber('contrato')->name('clasificar.store');
        Route::get('/{id}/editar', 'edit')->whereNumber('id')->name('edit');
        Route::put('/{id}', 'update')->whereNumber('id')->name('update');
    });

    Route::get('/{id}', [App\Http\Controllers\ContratoController::class, 'show'])->whereNumber('id')->name('contratos.show');
    Route::get('/{id}/editar', [App\Http\Controllers\ContratoController::class, 'edit'])->whereNumber('id')->name('contratos.edit');
    Route::post('/{id}', [App\Http\Controllers\ContratoController::class, 'update'])->whereNumber('id')->name('contratos.update');
    Route::get('/{id}/liquidar', [App\Http\Controllers\ContratoController::class, 'liquidar'])->whereNumber('id')->name('contratos.liquidar');
    Route::post('/{id}/liquidar', [App\Http\Controllers\ContratoController::class, 'liquidarStore'])->whereNumber('id')->name('contratos.liquidar.store');
    Route::get('/{id}/conclusion', [App\Http\Controllers\ContratoController::class, 'conclusion'])->whereNumber('id')->name('contratos.conclusion');
    Route::post('/{id}/conclusion', [App\Http\Controllers\ContratoController::class, 'conclusionStore'])->whereNumber('id')->name('contratos.conclusion.store');
    Route::get('/{id}/conclusion/pdf', [App\Http\Controllers\ContratoController::class, 'conclusionPdf'])->whereNumber('id')->name('contratos.conclusion.pdf');
    Route::post('/cuota/{id}/pagar', [App\Http\Controllers\ContratoController::class, 'registrarPago'])->name('contratos.pagar');
    Route::put('/cuota/{id}/pagar', [App\Http\Controllers\ContratoController::class, 'actualizarPagoCuota'])->name('contratos.actualizar_pago');
    Route::delete('/cuota/{id}', [App\Http\Controllers\ContratoController::class, 'eliminarCuota'])->name('contratos.eliminar_cuota');
    Route::post('/{id}/generar-cuota', [App\Http\Controllers\ContratoController::class, 'generarSiguienteCuota'])->whereNumber('id')->name('contratos.generarCuota');
    Route::post('/{id}/aumentar-capital', [App\Http\Controllers\ContratoController::class, 'aumentarCapital'])->whereNumber('id')->name('contratos.aumentarCapital');
    Route::post('/{id}/ajustar-cuota-fija', [App\Http\Controllers\ContratoController::class, 'ajustarCuotaFija'])->whereNumber('id')->name('contratos.ajustarCuotaFija');
    Route::get('/{id}/reporte', [App\Http\Controllers\ContratoController::class, 'reporte'])->whereNumber('id')->name('contratos.reporte');
});

Route::middleware(['auth', EnsureSedeSelected::class])
    ->prefix('servicio-tecnico')
    ->group(function () {
        Route::name('servicio.ordenes.')->group(function () {
            Route::get('/crear', [OrdenController::class, 'create'])->name('create');
            Route::post('/', [OrdenController::class, 'store'])->name('store');
            Route::get('/{orden}', [OrdenController::class, 'show'])->whereNumber('orden')->name('show');
            Route::get('/{orden}/editar', [OrdenController::class, 'edit'])->whereNumber('orden')->name('edit');
            Route::put('/{orden}', [OrdenController::class, 'update'])->whereNumber('orden')->name('update');
            Route::post('/{orden}/evidencias', [OrdenController::class, 'actualizarEvidencias'])->whereNumber('orden')->name('evidencias');
            Route::get('/{orden}/evidencia/{tipo}/{index?}', [OrdenController::class, 'servirEvidencia'])
                ->whereNumber('orden')
                ->where('tipo', 'img|video')
                ->whereNumber('index')
                ->name('evidencia');
            Route::get('/{orden}/pdf/recepcion', [OrdenController::class, 'pdfRecepcion'])->whereNumber('orden')->name('recepcion_pdf');
            Route::get('/{orden}/backup/{backup}/pdf', [OrdenController::class, 'pdfBackup'])->whereNumber(['orden', 'backup'])->name('backup_pdf');
        });
    });

Route::middleware(['auth', EnsureSedeSelected::class, 'permission:servicio'])
    ->prefix('servicio-tecnico')
    ->group(function () {
        Route::get('/dashboard', [ServicioDashboardController::class, 'index'])->name('servicio.dashboard');

        Route::prefix('celulares')->name('servicio.celulares.')->group(function () {
            Route::get('/por-recibir', [CelularesController::class, 'porRecibir'])->name('por_recibir');
        });

        Route::prefix('reparaciones')->name('servicio.reparaciones.')->group(function () {
            Route::get('/', [ReparacionController::class, 'index'])->name('index');
            Route::get('/crear', [ReparacionController::class, 'create'])->name('create');
            Route::post('/', [ReparacionController::class, 'store'])->name('store');
            Route::get('/{reparacion}', [ReparacionController::class, 'show'])->whereNumber('reparacion')->name('show');
            Route::get('/{reparacion}/editar', [ReparacionController::class, 'edit'])->whereNumber('reparacion')->name('edit');
            Route::put('/{reparacion}', [ReparacionController::class, 'update'])->whereNumber('reparacion')->name('update');
            Route::delete('/{reparacion}', [ReparacionController::class, 'destroy'])->whereNumber('reparacion')->name('destroy');
        });

        Route::prefix('facturas')->name('servicio.facturas.')->group(function () {
            Route::get('/', [FacturaController::class, 'index'])->name('index');
            Route::get('/crear', [FacturaController::class, 'create'])->name('create');
            Route::post('/', [FacturaController::class, 'store'])->name('store');
            Route::get('/{factura}', [FacturaController::class, 'show'])->whereNumber('factura')->name('show');
            Route::get('/{factura}/editar', [FacturaController::class, 'edit'])->whereNumber('factura')->name('edit');
            Route::put('/{factura}', [FacturaController::class, 'update'])->whereNumber('factura')->name('update');
            Route::delete('/{factura}', [FacturaController::class, 'destroy'])->whereNumber('factura')->name('destroy');
        });

        Route::middleware('permission:servicio.inventario')
            ->prefix('repuestos')
            ->name('servicio.repuestos.')
            ->group(function () {
                Route::get('/', [RepuestoController::class, 'index'])->name('index');
                Route::get('/crear', [RepuestoController::class, 'create'])->name('create');
                Route::post('/', [RepuestoController::class, 'store'])->name('store');
                Route::get('/importar', [RepuestoController::class, 'importForm'])->name('import');
                Route::post('/importar', [RepuestoController::class, 'importStore'])->name('import.store');
                Route::get('/plantilla.csv', [RepuestoController::class, 'plantillaCsv'])->name('plantilla');
                Route::get('/{repuesto}/editar', [RepuestoController::class, 'edit'])->name('edit');
                Route::put('/{repuesto}', [RepuestoController::class, 'update'])->name('update');
                Route::post('/{repuesto}/ajustar-stock', [RepuestoController::class, 'ajustarStock'])->name('ajustar_stock');
            });

        Route::name('servicio.ordenes.')->group(function () {
            Route::get('/', [OrdenController::class, 'index'])->name('index');
            Route::get('/reparaciones-internas', [OrdenController::class, 'internas'])->name('internas');
            Route::get('/servicios-realizados', [OrdenController::class, 'realizados'])->name('realizados');
            Route::get('/reporte-por-marca', [OrdenController::class, 'reportePorMarca'])->name('reporte_marca');
            Route::get('/garantias-reconocidas', [OrdenController::class, 'garantiasReconocidas'])->name('garantias_reconocidas');
            Route::get('/reparaciones-internas-resueltas', [OrdenController::class, 'internasResueltas'])->name('internas_resueltas');
            Route::get('/servicio-tecnico-resueltos', [OrdenController::class, 'stResueltos'])->name('st_resueltos');
            Route::get('/{orden}/pdf/conformidad', [OrdenController::class, 'pdfConformidad'])->whereNumber('orden')->name('conformidad_pdf');
            Route::post('/{orden}/conformidad', [OrdenController::class, 'guardarConformidad'])->whereNumber('orden')->name('conformidad');
            Route::post('/{orden}/tipo-gestion', [OrdenController::class, 'cambiarTipoGestion'])->whereNumber('orden')->name('tipo_gestion');
            Route::post('/{orden}/entregar', [OrdenController::class, 'entregar'])->whereNumber('orden')->name('entregar');
            Route::post('/{orden}/resultado-interna', [OrdenController::class, 'actualizarResultadoInterna'])->whereNumber('orden')->name('resultado_interna');
            Route::post('/{orden}/resultado-st', [OrdenController::class, 'actualizarResultadoSt'])->whereNumber('orden')->name('resultado_st');
            Route::post('/{orden}/estado', [OrdenController::class, 'cambiarEstado'])->whereNumber('orden')->name('cambiar_estado');
            Route::post('/{orden}/garantia/enviar', [OrdenController::class, 'enviarGarantiaExterna'])->whereNumber('orden')->name('garantia.enviar');
            Route::post('/{orden}/garantia/actualizacion', [OrdenController::class, 'actualizarGarantiaExterna'])->whereNumber('orden')->name('garantia.actualizacion');
            Route::post('/{orden}/garantia/estado', [OrdenController::class, 'gestionarEstadoGarantiaExterna'])->whereNumber('orden')->name('garantia.estado');
            Route::post('/{orden}/garantia/reconocimiento', [OrdenController::class, 'actualizarReconocimientoGarantia'])->whereNumber('orden')->name('garantia.reconocimiento');
            Route::post('/{orden}/garantia/en-proceso', [OrdenController::class, 'iniciarProcesoGarantiaExterna'])->whereNumber('orden')->name('garantia.en_proceso');
            Route::post('/{orden}/garantia/recibir', [OrdenController::class, 'recibirGarantiaExterna'])->whereNumber('orden')->name('garantia.recibir');
            Route::post('/{orden}/confirmar-recepcion', [OrdenController::class, 'confirmarRecepcion'])->whereNumber('orden')->name('confirmar_recepcion');
            Route::delete('/{orden}', [OrdenController::class, 'destroy'])->whereNumber('orden')->name('destroy');
        });
    });

Route::get('/ping', function () { return 'OK'; });

// Endpoint para disparar el scheduler desde Render/GitHub Actions
Route::get('/scheduler-run', function (\Illuminate\Http\Request $request) {
    $expectedToken = config('app.scheduler_token', env('SCHEDULER_TOKEN', 'token-seguro-123456'));
    if ($request->query('token') !== $expectedToken) {
        abort(403, 'Unauthorized');
    }
    
    // Run the scheduler
    \Illuminate\Support\Facades\Artisan::call('schedule:run');
    
    return response()->json([
        'status' => 'success',
        'time' => now()->toDateTimeString(),
        'output' => \Illuminate\Support\Facades\Artisan::output()
    ]);
});
Route::get('/pure', function () {
    $inicio = microtime(true);
    return response('Tiempo: ' . round((microtime(true) - $inicio) * 1000, 2) . ' ms');
});


// ─────────────────────────────────────────────────────────────────────────────
// GESTIÓN PATRIMONIAL Y ALQUILERES
// ─────────────────────────────────────────────────────────────────────────────
Route::middleware(['auth', 'permission:patrimonial'])->prefix('patrimonial')->name('patrimonial.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Patrimonial\DashboardPatrimonialController::class, 'index'])->name('dashboard');

    Route::resource('propiedades', \App\Http\Controllers\Patrimonial\PropiedadController::class)->parameters(['propiedades' => 'propiedad']);
    Route::delete('propiedades/{propiedad}/foto', [\App\Http\Controllers\Patrimonial\PropiedadController::class, 'deleteFoto'])->name('propiedades.delete_foto');
    Route::resource('reservas',    \App\Http\Controllers\Patrimonial\ReservaController::class)->parameters(['reservas' => 'reserva'])->except(['create', 'edit', 'show']);
    Route::resource('inventario',  \App\Http\Controllers\Patrimonial\InventarioItemController::class)->parameters(['inventario' => 'inventario'])->except(['create', 'edit', 'show']);
    Route::resource('llaves',      \App\Http\Controllers\Patrimonial\LlaveController::class)->parameters(['llaves' => 'llave'])->except(['create', 'edit', 'show']);
    Route::resource('documentos',  \App\Http\Controllers\Patrimonial\DocumentoController::class)->parameters(['documentos' => 'documento'])->except(['create', 'edit', 'show']);

    // Alquileres
    Route::get('/alquileres/calendario', [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'calendario'])->name('alquileres.calendario');
    Route::get('/alquileres',           [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'index'])->name('alquileres.index');
    Route::get('/alquileres/crear',     [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'create'])->name('alquileres.create');
    Route::post('/alquileres',          [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'store'])->name('alquileres.store');
    Route::get('/alquileres/{alquiler}/editar', [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'edit'])->name('alquileres.edit');
    Route::put('/alquileres/{alquiler}', [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'update'])->name('alquileres.update');
    Route::delete('/alquileres/{alquiler}', [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'destroy'])->name('alquileres.destroy');
    Route::post('/alquileres/{alquiler}/pago', [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'registrarPago'])->name('alquileres.pago');
    Route::put('/alquileres/pago/{pago}', [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'actualizarPago'])->name('alquileres.actualizar_pago');
    Route::get('/alquileres/{alquiler}', [\App\Http\Controllers\Patrimonial\AlquilerController::class, 'show'])->name('alquileres.show');

    // Transacciones
    Route::get('/transacciones',  [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'index'])->name('transacciones.index');
    Route::post('/transacciones', [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'store'])->name('transacciones.store');
    Route::delete('/transacciones/{transaccion}', [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'destroy'])->name('transacciones.destroy');
    Route::get('/reportes/mensual', [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'reporteMensual'])->name('reportes.mensual');
    Route::get('/reportes/mensual/pdf', [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'reporteMensualPdf'])->name('reportes.mensual.pdf');
    Route::get('/reportes/incremento-valor', [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'reporteIncrementoValor'])->name('reportes.incremento_valor');
    Route::get('/reportes/incremento-valor/pdf', [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'reporteIncrementoValorPdf'])->name('reportes.incremento_valor.pdf');
    Route::get('/reportes/inventario-valor', [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'inventarioValor'])->name('reportes.inventario_valor');
    Route::get('/reportes/inventario-valor/pdf', [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'inventarioValorPdf'])->name('reportes.inventario_valor.pdf');
    Route::get('/reportes/propiedad/{propiedad}/pdf', [\App\Http\Controllers\Patrimonial\TransaccionController::class, 'reportePropiedadPdf'])->name('reportes.propiedad.pdf');


    // Reservas extra
    Route::post('/reservas/bloquear', [\App\Http\Controllers\Patrimonial\ReservaController::class, 'bloquear'])->name('reservas.bloquear');
    Route::post('/reservas/{reserva}/comision', [\App\Http\Controllers\Patrimonial\ReservaController::class, 'actualizarComision'])->name('reservas.comision');
    Route::post('/reservas/{reserva}/pago', [\App\Http\Controllers\Patrimonial\ReservaController::class, 'registrarPago'])->name('reservas.pago');
});


