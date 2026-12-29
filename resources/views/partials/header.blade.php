@php
    $u = auth()->user();
    $u->loadMissing('extraPermissions');
    $nav = [];

    $link = function (string $label, string $url, bool $active, ?string $tour = null, bool $emphasis = false) {
        return compact('label', 'url', 'active', 'tour', 'emphasis') + ['type' => 'link', 'icon' => $label];
    };
    $drop = function (string $label, array $items) {
        $active = collect($items)->contains(function ($item) {
            if (($item['type'] ?? '') === 'group') {
                return collect($item['items'] ?? [])->contains(fn ($child) => ! empty($child['active']));
            }

            return ! empty($item['active']);
        });
        return ['type' => 'drop', 'label' => $label, 'active' => $active, 'items' => $items, 'icon' => $label];
    };
    // Varias opciones de un mismo módulo van en su grupo plegable; si es una sola, queda suelta.
    $agrupar = fn (string $label, array $items) => count($items) === 1 ? $items[0] : $drop($label, $items);
    $group = function (string $label, array $items) {
        $active = collect($items)->contains(fn ($item) => ! empty($item['active']));

        return ['type' => 'group', 'label' => $label, 'active' => $active, 'items' => $items, 'icon' => $label];
    };
    $comprasNavItems = function () use ($u, $link) {
        $items = [];
        $onDash = request()->routeIs('comprador.dashboard');
        $tab = (string) request()->query('tab', '');
        if ($tab === '') {
            $tab = $u->defaultComprasRouteParams()['tab'] ?? ($u->isMarketing() ? 'sobrestock' : 'productos');
        }
        $status = (string) request()->query('status', '');
        $dash = fn (string $t, array $extra = []) => route('comprador.dashboard', array_merge(['tab' => $t], $extra));

        if (! $u->isMarketing()) {
            if ($u->canAccessComprasTab('distribucion')) {
                $items[] = $link('Distribución', $dash('productos', ['status' => 'MalaDistribucion']), $onDash && $tab === 'productos' && $status !== 'Comprar');
            }
            if ($u->canAccessComprasTab('necesidad')) {
                $items[] = $link('Necesidad de Compra', $dash('productos', ['status' => 'Comprar']), $onDash && $tab === 'productos' && $status === 'Comprar');
            }
            if ($u->canAccessComprasTab('proveedores')) {
                $items[] = $link('General por Proveedor', $dash('proveedores'), $onDash && $tab === 'proveedores');
            }
            if ($u->canAccessComprasTab('sobrestock')) {
                $items[] = $link('Sobre Stock / Sin Rotación', $dash('sobrestock'), $onDash && $tab === 'sobrestock');
            }
            if ($u->canAccessComprasTab('qpedir')) {
                $items[] = $link('Q Pedir', $dash('qpedir'), $onDash && $tab === 'qpedir');
            }
            if ($u->canAccessComprasTab('existencias')) {
                $items[] = $link('Existencias Globales', route('comprador.existencias'), request()->routeIs('comprador.existencias'));
            }
            if ($u->canAccess('vendedor.jrz')) {
                $items[] = $link('Catálogo JRZ (stock y ventas)', route('vendedor.jrz', ['dias' => 30]), request()->routeIs('vendedor.jrz*'));
            }
        } elseif ($u->canAccessComprasTab('sobrestock')) {
            $items[] = $link('Sobre Stock / Sin Rotación', $dash('sobrestock'), $onDash && $tab === 'sobrestock');
        }
        if ($u->canAccessComprasTab('publicidad')) {
            $items[] = $link('Efectividad Publicidad', $dash('publicidad'), $onDash && $tab === 'publicidad');
        }
        if ($u->canAccess('insumos.reporte')) {
            $items[] = $link('Insumos por comprar', route('insumos.reporte'), request()->routeIs('insumos.reporte*'));
        }

        return $items;
    };

    $sedeItems = [];
    if ($u->hasAccessToSedeViews() && session('sede_local')) {
        $sedeItems[] = $link('Ventas', route('ventas.index'), request()->routeIs('ventas.index'), 'nav-ventas');
        $sedeItems[] = $link('Mayor Demanda', route('ventas.mayor_demanda'), request()->routeIs('ventas.mayor_demanda'));
        $sedeItems[] = $link('Inventario tienda', route('inventario.index'), request()->routeIs('inventario.*'), 'nav-inventario');
        if ($u->canAccess('operacion') && ! $u->isVendedor()) {
            $sedeItems[] = $link('Vencimientos', route('vencimientos.index'), request()->routeIs('vencimientos.*'), 'nav-vencimientos');
        }
        if ($u->canSeeCatalogoExistencias() && ! $u->isVendedor()) {
            $sedeItems[] = $link('Stock tienda', route('vendedor.dashboard'), request()->routeIs('vendedor.dashboard') && ! request()->routeIs('vendedor.jrz'));
            if ($u->canAccess('vendedor.jrz')) {
                $sedeItems[] = $link('Stock JRZ', route('vendedor.jrz'), request()->routeIs('vendedor.jrz'));
            }
        }
        if ($u->canSeeCatalogoPrecios() && ! $u->isVendedor()) {
            $sedeItems[] = $link('Sacar etiquetas', route('etiquetas.index'), request()->routeIs('etiquetas.*'));
        }
        $sedeItems[] = $link('Exportar', route('requisicion.form'), request()->routeIs('requisicion.*'), 'nav-export');
        if (! in_array($u->role, ['supervisor', 'telefonia'], true)) {
            $sedeItems[] = $link('Catálogo Visual', route('catalogo.index'), request()->routeIs('catalogo.*'), 'nav-catalogo', true);
        }
    }
    $isSedeStaff = in_array($u->role, ['supervisor', 'telefonia', 'sede'], true);

    $gerencialItems = [];
    if ($u->canAccess('gerencial')) {
        $gerencialItems[] = $link('Dashboard', route('gerencial.dashboard'), request()->routeIs('gerencial.dashboard'));
        $gerencialItems[] = $link('Metas de tienda', route('metas_tienda.index'), request()->routeIs('metas_tienda.*'));
        $gerencialItems[] = $link('Evaluación de compradores', route('gerencial.compradores'), request()->routeIs('gerencial.compradores*'));
    }
    if ($u->canAccess('gerencial.rentabilidad')) {
        $gerencialItems[] = $link('Rentabilidad', route('gerencial.rentabilidad'), request()->routeIs('gerencial.rentabilidad'));
    }
    if ($u->canAccess('gerencial.clientes')) {
        $gerencialItems[] = $link('Clientes', route('gerencial.clientes'), request()->routeIs('gerencial.clientes'));
    }
    if ($u->canAccess('gerencial.devoluciones')) {
        $gerencialItems[] = $link('Devoluciones', route('gerencial.devoluciones'), request()->routeIs('gerencial.devoluciones'));
    }
    if ($u->canAccess('gerencial.valorizados')) {
        $gerencialItems[] = $link('Inventario valorizado', route('gerencial.valorizados'), request()->routeIs('gerencial.valorizados'));
        $gerencialItems[] = $link('Stock por sede', route('gerencial.stock'), request()->routeIs('gerencial.stock'));
        $gerencialItems[] = $link('Traslados', route('gerencial.traslados'), request()->routeIs('gerencial.traslados'));
    }
    if ($u->canAccess('gerencial.ajustes')) {
        $gerencialItems[] = $link('Ajustes', route('gerencial.ajustes'), request()->routeIs('gerencial.ajustes'));
    }

    $incentivoItems = [];
    $verTodosIncentivos = $u->canAccess('incentivos');
    $modulosIncentivo = array_filter(
        config('incentivos.modulos', []),
        fn (array $m) => $verTodosIncentivos || (! empty($m['permiso']) && $u->canAccess($m['permiso']))
    );
    if ($modulosIncentivo) {
        $incPeriodo = session('incentivos.periodo', []);
        $incQuery = array_filter([
            'desde' => $incPeriodo['desde'] ?? null,
            'hasta' => $incPeriodo['hasta'] ?? null,
        ]);
        if ($verTodosIncentivos) {
            $incentivoItems[] = $link('Efectividad de caja', route('gerencial.cajas', $incQuery), request()->routeIs('gerencial.cajas'));
        }
        foreach ($modulosIncentivo as $codigo => $moduloIncentivo) {
            $incentivoItems[] = $link(
                $moduloIncentivo['titulo'],
                route('incentivos.show', array_merge(['modulo' => $codigo], $incQuery)),
                request()->routeIs('incentivos.show') && request()->route('modulo') === $codigo,
            );
        }
    }

    // El conteo solo se consulta dentro del módulo para no cargar el resto de páginas.
    $nCxpTransito = request()->routeIs('finanzas.cuentas_por_pagar*') && \App\Models\CuentaPorPagar::conAceptacion()
        && \Illuminate\Support\Facades\Schema::hasTable('cuentas_por_pagar_suite')
        ? \App\Models\CuentaPorPagarSuite::query()->enTransito()->count() : 0;
    $cxpSub = fn (string $label, string $ruta, string $icon) => ['icon' => $icon] + $link($label, route($ruta), request()->routeIs($ruta));

    $finanzasItems = [
        $link('Flujo de Caja', route('finanzas.flujo_caja'), request()->routeIs('finanzas.flujo_caja*')),
        $group('Cuentas por Pagar', [
            $cxpSub('Dashboard', 'finanzas.cuentas_por_pagar.dashboard', 'dashboard'),
            $cxpSub('CXP', 'finanzas.cuentas_por_pagar', 'facturas'),
            $cxpSub('Cuentas en tránsito'.($nCxpTransito ? ' ('.number_format($nCxpTransito).')' : ''), 'finanzas.cuentas_por_pagar.transito', 'horas extras'),
            $cxpSub('Reporte de vencimiento', 'finanzas.cuentas_por_pagar.reporte_vencimiento', 'calendario conciliaciones'),
            $cxpSub('Reporte de cuentas por pagar', 'finanzas.cuentas_por_pagar.reporte', 'reportes'),
        ]) + ['plegable' => true],
        $link('Pagos manuales nómina', route('finanzas.pagos_manual_nomina.index'), request()->routeIs('finanzas.pagos_manual_nomina*')),
        $link('My Delivery', route('finanzas.my_delivery'), request()->routeIs('finanzas.my_delivery')),
        $link('Gasto Directivos', route('finanzas.gasto_directivos'), request()->routeIs('finanzas.gasto_directivos*')),
        $link('Gastos Fijos', route('finanzas.gastos_fijos'), request()->routeIs('finanzas.gastos_fijos', 'finanzas.gastos_fijos.*')),
        $link('Configuración', route('finanzas.configuracion'), request()->routeIs('finanzas.configuracion*', 'finanzas.cuentas', 'finanzas.cuentas.*')),
    ];
    $estadoResultadosLink = $link('Estado de resultados', route('finanzas.estado_resultados'), request()->routeIs('finanzas.estado_resultados*'));
    $conciliacionItems = fn () => array_values(array_filter([
        $link('Conciliaciones', route('finanzas.conciliaciones'), request()->routeIs('finanzas.conciliaciones')),
        $link('Conciliación en divisas', route('finanzas.conciliacion_usd.index'), request()->routeIs('finanzas.conciliacion_usd.*')),
        $link('Lotes punto de venta', route('finanzas.conciliaciones.lotes'), request()->routeIs('finanzas.conciliaciones.lotes')),
        $link('Calendario conciliaciones', route('finanzas.calendario_conciliaciones'), request()->routeIs('finanzas.calendario_conciliaciones')),
        $u->canAccess('finanzas.ver') ? $estadoResultadosLink : null,
    ]));
    $tesoreriaLink = fn () => $link('Lotes de punto de venta', route('tesoreria.lote_pos.index'), request()->routeIs('tesoreria.lote_pos.*', 'tesoreria.dashboard', 'tesoreria.ingreso_banco.*', 'tesoreria.ingresos.*'));
    $tesoreriaDashLink = fn () => $link('Dashboard', route('tesoreria.dash'), request()->routeIs('tesoreria.dash', 'tesoreria.dash.pdf'));
    $tesoreriaCajaLink = fn () => $link('Caja principal', route('tesoreria.caja.index'), request()->routeIs('tesoreria.caja.*'));
    $ventasDiariasLink = fn () => $link('Cobros diarios', route('ventas_diarias.index'), request()->routeIs('ventas_diarias.*'));
    $cuadreCajaLink = fn () => $link('Arqueo de caja', route('cuadre_caja.index'), request()->routeIs('cuadre_caja.*'));
    $reportesSuiteLink = fn () => $link('Reportes de Suite', route('reportes_suite', 'facturas'), request()->routeIs('reportes_suite*'));
    $reportesMenu = $group('Reportes', [
        $link('Todos los reportes', route('reportes.index'), request()->routeIs('reportes.index')),
        $link('Existencias por sede', route('reportes.existencias_sede'), request()->routeIs('reportes.existencias_sede*')),
        $link('Ventas por proveedor', route('reportes.proveedor'), request()->routeIs('reportes.proveedor*')),
        $link('Análisis de categorías', route('analisis_categorias.index'), request()->routeIs('analisis_categorias.*')),
    ]) + ['plegable' => true];
    $stockJrzLink = null;
    $tesoreriaItems = [$tesoreriaDashLink(), $tesoreriaLink(), $tesoreriaCajaLink(), $ventasDiariasLink(), $cuadreCajaLink(), $reportesSuiteLink()];
    $cobranzaItems = [
        $link('Cobranza', route('cobranza.index'), request()->routeIs('cobranza.*') && ! request()->routeIs('cobranza.flujo.*', 'cobranza.archivero.*', 'cobranza.facturas_cerradas*')),
        $link('Flujo de caja', route('cobranza.flujo.index'), request()->routeIs('cobranza.flujo.*')),
        $link('Facturas cerradas', route('cobranza.facturas_cerradas'), request()->routeIs('cobranza.facturas_cerradas*')),
        $link('Contratos', route('contratos.index'), request()->routeIs('contratos.*')),
        $link('Patrimonial', route('patrimonial.dashboard'), request()->routeIs('patrimonial.*')),
        $link('Archivero', route('cobranza.archivero.index'), request()->routeIs('cobranza.archivero.*')),
    ];

    if ($u->role === 'admin') {
        if ($gerencialItems) {
            $nav[] = count($gerencialItems) === 1 ? $gerencialItems[0] : $drop('Gerencial', $gerencialItems);
        }
        if ($incentivoItems) {
            $nav[] = $drop('Indicadores de incentivo', $incentivoItems);
        }
        $nav[] = $link('Dashboard', route('admin.dashboard'), request()->routeIs('admin.dashboard'), 'admin-dashboard');
        $nav[] = $link('Mensajería', route('mensajeria.index'), request()->routeIs('mensajeria.*'));
        $nav[] = $link('Tarjetas NFC', route('nfc.index'), request()->routeIs('nfc.*'));
        $nav[] = $drop('Sistema', [
            $link('Sincronizadores', route('admin.sync.index'), request()->routeIs('admin.sync.*')),
            $link('Ficha de productos', route('admin.productos.index'), request()->routeIs('admin.productos.*')),
            $link('Cashea · Stock', route('cashea.stock.index'), request()->routeIs('cashea.stock.*')),
            $link('Stock JRZ', route('vendedor.jrz', ['dias' => 30]), request()->routeIs('vendedor.jrz')),
            $reportesMenu,
            $link('Movimientos', route('admin.movimientos.index'), request()->routeIs('admin.movimientos.*'), 'admin-movimientos'),
            $link('Sync Logs', route('admin.sync_logs.index'), request()->routeIs('admin.sync_logs.*')),
            $link('Ajuste de facturas', route('admin.facturas.index'), request()->routeIs('admin.facturas.*')),
            $link('Usuarios', route('admin.users.index'), request()->routeIs('admin.users.*')),
            $link('Accesos y funciones', route('admin.accesos.index'), request()->routeIs('admin.accesos.*')),
        ]);
        $comprasAdmin = $comprasNavItems();
        if ($comprasAdmin) {
            $nav[] = count($comprasAdmin) === 1 ? $comprasAdmin[0] : $drop('Compras', $comprasAdmin);
        }
        $nav[] = $drop('Finanzas', $finanzasItems);
        $nav[] = $drop('Contabilidad', $conciliacionItems());
        $nav[] = $drop('Tesorería', $tesoreriaItems);
        $nav[] = $drop('Cobranza', $cobranzaItems);
    }

    if ($u->isGerente()) {
        $nav[] = $link('Gerencial', route('admin.dashboard'), request()->routeIs('admin.dashboard'));
        $nav[] = $link('Mensajería', route('mensajeria.index'), request()->routeIs('mensajeria.*'));
        if ($gerencialItems) {
            $nav[] = count($gerencialItems) === 1 ? $gerencialItems[0] : $drop('Indicadores', $gerencialItems);
        }
        if ($incentivoItems) {
            $nav[] = $drop('Indicadores de incentivo', $incentivoItems);
        }
        $stockJrzLink = $link(
            'Stock JRZ',
            route('vendedor.jrz', ['dias' => 30]),
            request()->routeIs('vendedor.jrz')
        );
    } elseif ($u->role !== 'admin' && ($gerencialItems || $incentivoItems)) {
        if ($gerencialItems) {
            $nav[] = count($gerencialItems) === 1 ? $gerencialItems[0] : $drop('Gerencial', $gerencialItems);
        }
        if ($incentivoItems) {
            $nav[] = $drop('Indicadores de incentivo', $incentivoItems);
        }
    }

    if ($u->isVendedor()) {
        $esVendedorJrz = strtoupper(trim((string) $u->sede)) === 'JRZ';
        if ($esVendedorJrz && $u->canAccess('vendedor.jrz')) {
            $stockJrzLink = $link('Stock JRZ', route('vendedor.jrz'), request()->routeIs('vendedor.*'));
        } else {
            $nav[] = $link('Stock tienda', route('vendedor.dashboard'), request()->routeIs('vendedor.dashboard') && ! request()->routeIs('vendedor.jrz'));
            if ($u->canAccess('vendedor.jrz')) {
                $stockJrzLink = $link('Stock JRZ', route('vendedor.jrz'), request()->routeIs('vendedor.jrz'));
            }
        }
        $nav[] = $link('Sacar etiquetas', route('etiquetas.index'), request()->routeIs('etiquetas.*'));
    }

    if ($sedeItems) {
        if ($isSedeStaff) {
            foreach ($sedeItems as $item) {
                $nav[] = $item;
            }
        } else {
            $nav[] = $drop('Operación', $sedeItems);
        }
    }

    if ($u->canAccess('servicio') && $u->role !== 'admin') {
        $servicioItems = [
            $link('Celulares', route('servicio.celulares.hub'), request()->routeIs('servicio.celulares.*') && ! request()->routeIs('servicio.celulares.por_recibir')),
            $link('Dashboard', route('servicio.dashboard'), request()->routeIs('servicio.dashboard')),
            $link('Órdenes', route('servicio.ordenes.index'), request()->routeIs('servicio.ordenes.*') && ! request()->routeIs('servicio.ordenes.internas', 'servicio.ordenes.realizados', 'servicio.ordenes.reporte_marca', 'servicio.ordenes.garantias_reconocidas')),
            $link('Reparaciones internas', route('servicio.ordenes.internas'), request()->routeIs('servicio.ordenes.internas')),
            $link('Servicios realizados', route('servicio.ordenes.realizados'), request()->routeIs('servicio.ordenes.realizados')),
            $link('Reporte por marca', route('servicio.ordenes.reporte_marca'), request()->routeIs('servicio.ordenes.reporte_marca')),
            $link('Garantías reconocidas', route('servicio.ordenes.garantias_reconocidas'), request()->routeIs('servicio.ordenes.garantias_reconocidas')),
            $link('Por recibir', route('servicio.celulares.por_recibir'), request()->routeIs('servicio.celulares.por_recibir')),
        ];
        if ($u->canAccess('servicio.inventario')) {
            $servicioItems[] = $link('Repuestos', route('servicio.repuestos.index'), request()->routeIs('servicio.repuestos.*'));
        }
        // Garantías legacy ocultas del menú principal: usar orden tipada GARANTIA.
        $nav[] = count($servicioItems) === 1
            ? $servicioItems[0]
            : $drop('Servicio técnico', $servicioItems);
    }

    if ($u->isGerente()) {
        $comprasItems = $comprasNavItems();
        $nav[] = count($comprasItems) === 1
            ? $comprasItems[0]
            : $drop('Compras', $comprasItems);
        $nav[] = $drop('Finanzas', $finanzasItems);
        $nav[] = $drop('Contabilidad', $conciliacionItems());
        $nav[] = $drop('Tesorería', $tesoreriaItems);
        $nav[] = $drop('Cobranza', $cobranzaItems);
    } elseif ($u->role !== 'admin') {
        if ($u->canEnterCompras()) {
            $comprasItems = $comprasNavItems();
            if ($comprasItems) {
                $nav[] = count($comprasItems) === 1
                    ? $comprasItems[0]
                    : $drop($u->isMarketing() ? 'Marketing' : 'Compras', $comprasItems);
            }
        }
        if ($u->soloAvances()) {
            $nav[] = $link('Avances y cambios', route('finanzas.flujo_caja'), request()->routeIs('finanzas.flujo_caja*'));
        }
        if ($u->canAccess('finanzas.ver')) {
            $nav[] = $agrupar('Finanzas', $finanzasItems);
        }
        if ($u->canAccess('conciliaciones')) {
            $nav[] = $agrupar('Contabilidad', $conciliacionItems());
        } elseif ($u->canAccess('finanzas.ver') && ! $u->isAuditor()) {
            // Finanzas sin conciliaciones: el menú es su única entrada al estado de resultados.
            $nav[] = $estadoResultadosLink;
        }
        $tesoreriaUsuario = [];
        if ($u->canAccess('tesoreria')) {
            $tesoreriaUsuario[] = $tesoreriaDashLink();
            $tesoreriaUsuario[] = $tesoreriaLink();
            $tesoreriaUsuario[] = $tesoreriaCajaLink();
        }
        if ($u->canAccess('ventas.diarias') || $u->canAccess('tesoreria')) {
            $tesoreriaUsuario[] = $ventasDiariasLink();
        }
        if ($u->canAccess('cuadre_caja')) {
            $tesoreriaUsuario[] = $cuadreCajaLink();
        }
        if ($u->canAccess('tesoreria')) {
            $tesoreriaUsuario[] = $reportesSuiteLink();
        }
        if ($tesoreriaUsuario) {
            $nav[] = $agrupar('Tesorería', $tesoreriaUsuario);
        }
        $cobranzaUsuario = array_values(array_filter([
            $u->canAccess('cobranza') ? $cobranzaItems[0] : null,
            $u->canAccess('cobranza') ? $cobranzaItems[1] : null,
            $u->canAccess('cobranza') ? $cobranzaItems[2] : null,
            $u->canAccess('contratos') ? $cobranzaItems[3] : null,
            $u->canAccess('patrimonial') ? $cobranzaItems[4] : null,
            $u->canAccess('cobranza') ? $cobranzaItems[5] : null,
        ]));
        if ($cobranzaUsuario) {
            $nav[] = $agrupar('Cobranza', $cobranzaUsuario);
        }
        if ($u->canAccess('ventas.diarias') && ! $u->canAccess('gerencial')) {
            $nav[] = $link('Metas de tienda', route('metas_tienda.index'), request()->routeIs('metas_tienda.*'));
        }
    }

    if ($u->role !== 'admin' && $u->canAccess('nfc')) {
        $nav[] = $link('Tarjetas NFC', route('nfc.index'), request()->routeIs('nfc.*'));
    }

    if ($u->role !== 'admin' && ! $u->canAccess('nomina')) {
        $nominaUsuario = array_values(array_filter([
            $u->canAccess('nomina.equipo') ? $link('Nómina del equipo', route('nomina.equipo.index'), request()->routeIs('nomina.equipo.*')) : null,
            $u->canAccess('nomina.dias_libres') ? $link('Días libres', route('nomina.dias_libres.index'), request()->routeIs('nomina.dias_libres.*')) : null,
            $u->canAccess('nomina.deudas') ? $link('Deudas del Personal', route('nomina.deudas.index'), request()->routeIs('nomina.deudas.*')) : null,
        ]));
        if ($nominaUsuario) {
            $nav[] = $agrupar('RRHH', $nominaUsuario);
        }
    }

    if ($u->role !== 'admin' && app(\App\Services\MetaQuincenaService::class)->puedeVerMetas($u)) {
        $nav[] = $link('Metas', route('metas.index'), request()->routeIs('metas.*'));
    }

    if ($u->canAccess('nomina.periodos') || $u->canAccess('nomina.comisiones') || $u->canAccess('nomina') || $u->canAccess('nomina.faltante_caja')) {
        $nominaItems = [];
        if ($u->canAccess('nomina.periodos')) {
            $nominaItems[] = $link('Períodos', route('nomina.periodos.index'), request()->routeIs('nomina.periodos.*'));
        }
        if ($u->canAccess('nomina.comisiones')) {
            $nominaItems[] = $link('Comisiones', route('nomina.comisiones.index'), request()->routeIs('nomina.comisiones.*'));
            $nominaItems[] = $link('Retenciones', route('nomina.retenciones.index'), request()->routeIs('nomina.retenciones.*'));
            $nominaItems[] = $link('Reportes', route('nomina.reportes.index'), request()->routeIs('nomina.reportes.*'));
        }
        if ($u->canAccess('nomina.faltante_caja') && ! $u->canAccess('nomina')) {
            $nominaItems[] = $link('Faltante de caja', route('nomina.faltante_caja.index'), request()->routeIs('nomina.faltante_caja.*'));
        }
        if ($u->canAccess('nomina')) {
            $nominaItems = array_merge($nominaItems, [
                $group('Del día', [
                    $link('Comisiones de marca', route('nomina.comisiones_marca.index'), request()->routeIs('nomina.comisiones_marca.*')),
                    $link('Adelantos', route('nomina.adelantos.index'), request()->routeIs('nomina.adelantos.*')),
                    $link('Faltante de caja', route('nomina.faltante_caja.index'), request()->routeIs('nomina.faltante_caja.*')),
                    $link('Descuento mercancía', route('nomina.mercancia.index'), request()->routeIs('nomina.mercancia.*')),
                    $link('Deducciones y bonos', route('nomina.ajustes.index'), request()->routeIs('nomina.ajustes.index', 'nomina.ajustes.escritorio')),
                    $link('Horas extras', route('nomina.horas_extras.index'), request()->routeIs('nomina.horas_extras.index', 'nomina.horas_extras.masivas')),
                    $link('Inasistencias', route('nomina.inasistencias.index'), request()->routeIs('nomina.inasistencias.index', 'nomina.inasistencias.masivas')),
                ]),
                $group('Personal', [
                    $link('Días libres', route('nomina.dias_libres.index'), request()->routeIs('nomina.dias_libres.*')),
                    $link('Préstamos', route('nomina.prestamos.index'), request()->routeIs('nomina.prestamos.*')),
                    $link('Deudas del Personal', route('nomina.deudas.index'), request()->routeIs('nomina.deudas.*')),
                    $link('Empleados', route('nomina.empleados.index'), request()->routeIs('nomina.empleados.*')),
                    $link('Organigrama', route('nomina.organizacion'), request()->routeIs('nomina.organizacion')),
                ]),
                $group('Configuración', [
                    $link('Ajustes', route('nomina.configuracion.index'), request()->routeIs('nomina.configuracion.*')),
                    $link('Sedes y áreas', route('nomina.sedes.index'), request()->routeIs('nomina.sedes.*')),
                    $link('Cargos', route('nomina.cargos.index'), request()->routeIs('nomina.cargos.*')),
                    $link('Empresas', route('nomina.empresas.index'), request()->routeIs('nomina.empresas.*')),
                ]),
            ]);
        }
        if ($nominaItems) {
            // Evitar duplicados si tiene nómina completa (periodos/comisiones ya incluidos vía canAccess).
            $seen = [];
            $nominaItems = array_values(array_filter($nominaItems, function ($item) use (&$seen) {
                $key = $item['url'] ?? $item['label'];
                if (isset($seen[$key])) {
                    return false;
                }
                $seen[$key] = true;

                return true;
            }));
            $nav[] = count($nominaItems) === 1
                ? $nominaItems[0]
                : $drop('RRHH', $nominaItems);
        }
    }

    if ($u->canAccess('ventas_mayor')) {
        $mayorItems = [
            $link('Stock (JRZ y sedes)', route('ventas_mayor.stock'), request()->routeIs('ventas_mayor.stock')),
            $link('Nueva factura', route('ventas_mayor.create'), request()->routeIs('ventas_mayor.create')),
            $link('Facturas', route('ventas_mayor.facturas'), request()->routeIs('ventas_mayor.facturas', 'ventas_mayor.show')),
            $link('Clientes', route('ventas_mayor.clientes.index'), request()->routeIs('ventas_mayor.clientes.*')),
            $link('Hoja de ruta', route('ventas_mayor.visitas.index'), request()->routeIs('ventas_mayor.visitas.*')),
        ];
        if ($u->isGerente() || $u->isAdmin()) {
            $mayorItems[] = $link('Configuración', route('ventas_mayor.configuracion'), request()->routeIs('ventas_mayor.configuracion'));
        }
        $nav[] = $drop('Ventas al mayor', $mayorItems);
    }

    if ($u->role !== 'admin') {
        $sistemaItems = [];
        if ($u->canAccess('sincronizadores')) {
            $sistemaItems[] = $link('Sincronizadores', route('admin.sync.index'), request()->routeIs('admin.sync.*'));
        }
        if ($u->canAccess('productos.ocultar')) {
            $sistemaItems[] = $link('Ficha de productos', route('admin.productos.index'), request()->routeIs('admin.productos.*'));
        }
        if ($u->canAccess('cashea.stock')) {
            $sistemaItems[] = $link('Cashea · Stock', route('cashea.stock.index'), request()->routeIs('cashea.stock.*'));
        }
        if ($stockJrzLink) {
            $sistemaItems[] = $stockJrzLink;
        }
        if ($u->isGerente() || $u->puedeVerReportes()) {
            $sistemaItems[] = $reportesMenu;
        }
        if ($sistemaItems) {
            $nav[] = $drop('Sistema', $sistemaItems);
        }
    }

    // Insumos: disponible para todos los usuarios autenticados.
    $insumosItems = [
        $link('Mis pedidos', route('insumos.index'), request()->routeIs('insumos.index', 'insumos.show', 'insumos.create', 'insumos.edit')),
        $link('Nueva lista', route('insumos.create'), request()->routeIs('insumos.create')),
    ];
    if ($u->canAccess('insumos.despachar')) {
        $insumosItems[] = $link('Despachar (JRZ)', route('insumos.despacho'), request()->routeIs('insumos.despacho'));
    }
    if ($u->canAccess('insumos.reporte')) {
        $insumosItems[] = $link('Por comprar / No aplica', route('insumos.reporte'), request()->routeIs('insumos.reporte*'));
    }
    if ($u->canAccess('insumos.despachar')) {
        $insumosItems[] = $link('Catálogo insumos', route('insumos.catalogo'), request()->routeIs('insumos.catalogo*'));
    }
    $nav[] = $agrupar('Insumos', $insumosItems);

    $nav = app(\App\Services\AccesosService::class)->filtrarMenu($u, $nav);

    $seccion = fn (string $label) => ['type' => 'section', 'label' => $label];
    $tiendaLabels = ['Ventas', 'Mayor Demanda', 'Inventario tienda', 'Vencimientos', 'Stock tienda', 'Stock JRZ', 'Sacar etiquetas', 'Exportar', 'Catálogo Visual'];
    $mapaAdmin = [
        'Gerencial' => 'Dirección', 'Indicadores' => 'Dirección', 'Indicadores de incentivo' => 'Dirección', 'Dashboard' => 'Dirección', 'Mensajería' => 'Dirección', 'Tarjetas NFC' => 'Dirección',
        'Sistema' => 'Operación', 'Compras' => 'Operación', 'Operación' => 'Operación', 'Marketing' => 'Operación', 'Servicio técnico' => 'Operación',
        'Finanzas' => 'Finanzas', 'Contabilidad' => 'Finanzas', 'Tesorería' => 'Finanzas', 'Cobranza' => 'Finanzas', 'Estado de resultados' => 'Finanzas', 'Avances y cambios' => 'Finanzas',
        'RRHH' => 'Personal', 'Metas' => 'Personal', 'Metas de tienda' => 'Personal', 'Nómina del equipo' => 'Personal',
        'Ventas al mayor' => 'Otros', 'Insumos' => 'Otros',
    ];
    $ordenGrupos = [];
    $porGrupo = [];
    foreach ($nav as $item) {
        $label = (string) ($item['label'] ?? '');
        $grupo = '';
        if ($isSedeStaff && session('sede_local')) {
            $grupo = in_array($label, $tiendaLabels, true) ? 'Tienda' : 'Gestión';
        } elseif ($u->role === 'admin' || $u->isGerente()) {
            $grupo = $mapaAdmin[$label] ?? '';
        }
        if (! array_key_exists($grupo, $porGrupo)) {
            $ordenGrupos[] = $grupo;
            $porGrupo[$grupo] = [];
        }
        $porGrupo[$grupo][] = $item;
    }
    $conSecciones = [];
    foreach ($ordenGrupos as $grupo) {
        if ($grupo !== '') {
            $conSecciones[] = $seccion($grupo);
        }
        foreach ($porGrupo[$grupo] as $item) {
            $conSecciones[] = $item;
        }
    }
    $nav = $conSecciones;

    $roleLabel = \App\Models\User::etiquetaRol($u->role);
    $nameParts = preg_split('/\s+/', trim($u->name)) ?: [];
    $initials = strtoupper(mb_substr($nameParts[0] ?? 'U', 0, 1) . mb_substr($nameParts[1] ?? '', 0, 1));

    $unreadCount = $u->notifications()->unread()->count();
    $latestNotifications = $u->notifications()->with('sender')->latest()->take(5)->get();
@endphp

<button type="button" class="app-sidebar-backdrop" data-nav-backdrop aria-label="Cerrar menú"></button>
<aside class="app-sidebar" data-app-nav>
    <div class="app-brand">
        <a href="{{ url('/') }}" class="app-brand-link">
            <img src="{{ asset('logo.png') }}" alt="" class="app-logo" width="32" height="32">
            <strong>Nexo <span class="app-brand-pd">PD</span></strong>
        </a>
        @if(session('sede_local') && ($u->hasAccessToSedeViews() || $u->isTecnico()))
            <span class="badge app-sede-badge" data-tour="sede-badge">{{ session('sede_local') }}</span>
        @endif
        @if($u->isGerente())
            <span class="badge app-role-gerente">Gerente</span>
        @elseif($u->role === 'admin')
            <span class="badge">Admin</span>
            <span class="badge app-clock" id="server-clock" title="Hora del servidor (Caracas)">
                {{ \Carbon\Carbon::now()->format('d/m/Y h:i:s A') }}
            </span>
            <script>
                document.addEventListener("DOMContentLoaded", function() {
                    let serverTime = new Date("{{ \Carbon\Carbon::now()->format('Y/m/d H:i:s') }}");
                    const clock = document.getElementById('server-clock');
                    if (!clock) return;
                    setInterval(() => {
                        serverTime.setSeconds(serverTime.getSeconds() + 1);
                        const d = String(serverTime.getDate()).padStart(2, '0');
                        const m = String(serverTime.getMonth() + 1).padStart(2, '0');
                        const y = serverTime.getFullYear();
                        let hr = serverTime.getHours();
                        const min = String(serverTime.getMinutes()).padStart(2, '0');
                        const sec = String(serverTime.getSeconds()).padStart(2, '0');
                        const ampm = hr >= 12 ? 'PM' : 'AM';
                        hr = hr % 12 || 12;
                        clock.innerText = `${d}/${m}/${y} ${String(hr).padStart(2, '0')}:${min}:${sec} ${ampm}`;
                    }, 1000);
                });
            </script>
        @endif
        <button type="button" class="sidebar-collapse-toggle" data-sidebar-collapse aria-expanded="true" aria-label="Ocultar textos del menú" title="Mostrar solo iconos">
            <span class="sidebar-collapse-arrow" aria-hidden="true">‹</span>
        </button>
    </div>

    <nav class="app-nav" data-tour="nav-main">
        @foreach($nav as $item)
            @if(($item['type'] ?? '') === 'section')
                <div class="nav-section">{{ $item['label'] }}</div>
            @elseif($item['type'] === 'link')
                <a
                    href="{{ $item['url'] }}"
                    class="nav-link {{ $item['active'] ? 'active' : '' }} {{ !empty($item['emphasis']) ? 'nav-link-emphasis' : '' }}"
                    title="{{ $item['label'] }}"
                    @if(!empty($item['tour'])) data-tour="{{ $item['tour'] }}" @endif
                >
                    @include('partials.nav-icon', ['icon' => $item['icon'] ?? $item['label'], 'label' => $item['label']])
                    <span>{{ $item['label'] }}</span>
                </a>
            @else
                <div class="nav-drop {{ $item['active'] ? 'is-current' : '' }}" data-nav-drop>
                    <button type="button" class="nav-link nav-drop-btn {{ $item['active'] ? 'active' : '' }}" aria-expanded="{{ $item['active'] ? 'true' : 'false' }}" title="{{ $item['label'] }}">
                        @include('partials.nav-icon', ['icon' => $item['icon'] ?? $item['label'], 'label' => $item['label']])
                        <span>{{ $item['label'] }}</span>
                        <svg class="nav-chevron" viewBox="0 0 20 20" aria-hidden="true"><path d="M5.5 7.5 10 12l4.5-4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                    <div class="nav-drop-menu">
                        @foreach($item['items'] as $sub)
                            @if(!empty($sub['plegable']))
                                <details class="nav-subdrop {{ !empty($sub['active']) ? 'is-current' : '' }}" {{ !empty($sub['active']) ? 'open' : '' }}>
                                    <summary>
                                        @include('partials.nav-icon', ['icon' => $sub['icon'] ?? $sub['label'], 'label' => $sub['label']])
                                        <span>{{ $sub['label'] }}</span>
                                        <svg class="nav-chevron" viewBox="0 0 20 20" aria-hidden="true"><path d="M5.5 7.5 10 12l4.5-4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    </summary>
                                    <div class="nav-subdrop-menu">
                                        @foreach($sub['items'] as $child)
                                            <a href="{{ $child['url'] }}" class="{{ !empty($child['active']) ? 'active' : '' }}" @if(!empty($child['active'])) aria-current="page" @endif>
                                                @include('partials.nav-icon', ['icon' => $child['icon'] ?? $child['label'], 'label' => $child['label']])
                                                <span>{{ $child['label'] }}</span>
                                            </a>
                                        @endforeach
                                    </div>
                                </details>
                            @elseif(($sub['type'] ?? '') === 'group')
                                <div class="nav-subgroup {{ !empty($sub['active']) ? 'is-current' : '' }}">
                                    <div class="nav-subgroup-label">{{ $sub['label'] }}</div>
                                    @foreach($sub['items'] as $child)
                                        <a href="{{ $child['url'] }}" class="{{ !empty($child['active']) ? 'active' : '' }}">
                                            @include('partials.nav-icon', ['icon' => $child['icon'] ?? $child['label'], 'label' => $child['label']])
                                            <span>{{ $child['label'] }}</span>
                                        </a>
                                    @endforeach
                                </div>
                            @else
                            <a
                                href="{{ $sub['url'] }}"
                                class="{{ $sub['active'] ? 'active' : '' }}"
                                @if(!empty($sub['tour'])) data-tour="{{ $sub['tour'] }}" @endif
                            >
                                @include('partials.nav-icon', ['icon' => $sub['icon'] ?? $sub['label'], 'label' => $sub['label']])
                                <span>{{ $sub['label'] }}</span>
                            </a>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endif
        @endforeach
    </nav>
</aside>

<header class="app-topbar">
    <div class="app-topbar-inner">
        <button type="button" class="nav-toggle" data-nav-toggle aria-expanded="false" aria-label="Abrir menú">
            <span></span><span></span><span></span>
        </button>
        <div class="app-header-actions">
            @if($u->isComprador())
                @if(session('sede_local'))
                    <form method="POST" action="{{ route('sede.change') }}" class="app-inline-form">
                        @csrf
                        <button type="submit" class="btn secondary app-sede-btn">{{ session('sede_local') }} · Cambiar</button>
                    </form>
                @else
                    <a href="{{ route('sede.select') }}" class="btn secondary app-sede-btn">Seleccionar sede</a>
                @endif
            @elseif($u->isGerente())
                @if(session('sede_local'))
                    <form method="POST" action="{{ route('sede.change') }}" class="app-inline-form">
                        @csrf
                        <button type="submit" class="btn secondary app-sede-btn">{{ session('sede_local') }} · Cambiar</button>
                    </form>
                @else
                    <a href="{{ route('sede.select') }}" class="btn secondary app-sede-btn">Seleccionar sede</a>
                @endif
            @elseif($u->isTecnico() && session('sede_local'))
                <span class="btn secondary app-sede-btn app-sede-locked">{{ session('sede_local') }}</span>
            @elseif($u->hasAccessToSedeViews() && session('sede_local'))
                @if($u->sedeIsLocked())
                    <span class="btn secondary app-sede-btn app-sede-locked">{{ session('sede_local') }}</span>
                @else
                    <form method="POST" action="{{ route('sede.change') }}" class="app-inline-form">
                        @csrf
                        <button type="submit" class="btn secondary app-sede-btn">Cambiar sede</button>
                    </form>
                @endif
            @endif

            <div class="notification-dropdown-container nav-drop" data-nav-drop>
                <a href="{{ route('notifications.index') }}" class="notification-bell nav-icon-btn" title="Notificaciones">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                    @if($unreadCount > 0)
                        <span class="nav-badge-count">{{ $unreadCount > 9 ? '9+' : $unreadCount }}</span>
                    @endif
                </a>
                <div class="notification-dropdown nav-drop-menu nav-drop-menu-right nav-drop-wide">
                    <div class="nav-drop-head">
                        <strong>Notificaciones</strong>
                        <a href="{{ route('notifications.index') }}">Ver todas</a>
                    </div>
                    <div class="nav-notify-list">
                        @forelse($latestNotifications as $notification)
                            <div class="nav-notify-item {{ $notification->read_at ? '' : 'is-unread' }}">
                                <div class="nav-notify-meta">
                                    <strong>{{ $notification->sender ? $notification->sender->name : 'Sistema' }}</strong>
                                    <span>{{ $notification->created_at->diffForHumans() }}</span>
                                </div>
                                <p>{{ $notification->message }}</p>
                                @if($notification->estaPagada())
                                    <span class="muted" style="display:inline-block; margin-top:6px; font-size:0.72rem;">✓ Pagado</span>
                                @elseif($notification->tieneAccion())
                                    <a href="{{ route('notifications.act', $notification) }}" class="btn" style="display:inline-block; margin-top:6px; padding:4px 10px; font-size:0.72rem;">{{ $notification->action_label }}</a>
                                @endif
                            </div>
                        @empty
                            <div class="nav-notify-empty">No hay notificaciones</div>
                        @endforelse
                    </div>
                </div>
            </div>

            <div class="nav-drop nav-drop-user" data-nav-drop>
                <button type="button" class="nav-user-btn" aria-expanded="false" title="{{ $u->name }}">
                    <span class="nav-user-avatar">{{ $initials }}</span>
                    <span class="nav-user-copy">
                        <span class="nav-user-name">{{ $u->name }}</span>
                        <span class="nav-user-role">{{ $roleLabel }}</span>
                    </span>
                    <svg class="nav-chevron" viewBox="0 0 20 20" aria-hidden="true"><path d="M5.5 7.5 10 12l4.5-4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
                <div class="nav-drop-menu nav-drop-menu-right">
                    <div class="nav-user-meta">
                        <strong>{{ $u->name }}</strong>
                        <span>{{ $roleLabel }}</span>
                    </div>
                    @if(config('inventario.tutorial_enabled'))
                        <form method="POST" action="{{ route('tutorial.restart') }}">
                            @csrf
                            <button type="submit" class="nav-menu-btn">Tutorial</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="nav-logout-btn">Salir</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</header>
