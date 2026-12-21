<?php

return [
    /*
    | Sedes con interfaz Ventas + Inventario (sin JRZ local ni pestaña Compra).
    | JRZ sigue en BD como almacén origen de requisiciones.
    */
    'sedes_locales' => ['DORAL', 'VIRTUDES', 'ZAMORA', 'CENTRO', 'SAMBIL', 'NUNES', 'MOVISTAR', 'TECNOHOUSE', 'BOLIVAR'],

    // Destinos de gasto en Finanzas que no son tiendas (se suman a sedes_locales en los selectores).
    'sedes_finanzas_extra' => ['DEPÓSITO', 'ADMON', 'BELLA VISTA', 'JENUS', 'STORE GROUP'],

    'sedes_stock' => ['JRZ', 'DORAL', 'VIRTUDES', 'ZAMORA', 'CENTRO', 'SAMBIL', 'NUNES', 'MOVISTAR', 'TECNOHOUSE', 'BOLIVAR'],

    'sedes_gerencial' => ['DORAL', 'VIRTUDES', 'ZAMORA', 'CENTRO', 'SAMBIL', 'NUNES', 'JRZ', 'MOVISTAR', 'TECNOHOUSE', 'BOLIVAR'],

    /** Áreas de nómina cuyas ventas se muestran en el dashboard gerencial (por vendedor). */
    // Estaciones del sistema de facturación que no son cajas (patrón LIKE). Efectividad de caja no las cuenta.
    'estaciones_fuera_de_caja' => ['TESORER%'],
    // Áreas sin tienda que pueden recibir producto meta de quincena (cantidad a vender por sus empleados).
    'metas_areas' => ['CALL CENTER'],
    'areas_gerencial' => [
        ['codigo' => 'Call Center', 'nombre' => 'Call Center'],
        ['codigo' => 'Digital Manage', 'nombre' => 'Digital Manage'],
    ],

    'sede_central' => 'JRZ',

    'display' => [
        'JRZ' => 'JRZ',
        'DORAL' => 'DORAL',
        'VIRTUDES' => 'Virtude',
        'ZAMORA' => 'Zamora',
        'CENTRO' => 'Centro',
        'SAMBIL' => 'Sambil',
        'NUNES' => 'Nunes',
        'MOVISTAR' => 'Movistar',
        'TECNOHOUSE' => 'Tecno House',
        'BOLIVAR' => 'La Bolívar',
    ],

    /** Etiquetas de columnas en Excel multisede → clave sede */
    'excel_sede_labels' => [
        'JRZ' => 'JRZ',
        'DORAL' => 'DORAL',
        'VIRTUDES' => 'Virtude',
        'ZAMORA' => 'Zamora',
        'CENTRO' => 'Centro',
        'SAMBIL' => 'Sambil',
        'NUNES' => 'Nunes',
        'MOVISTAR' => 'Movistar',
        'TECNOHOUSE' => 'Tecno House',
        'BOLIVAR' => 'La Bolívar',
    ],

    'tiempo_venta_sede' => 15,
    'tiempo_venta_jrz' => 60,
    'tiempo_pronostico_default' => 15,
    'minimo_sugerido_ventas' => 3,
    'minimo_inv_solicitar' => 6,

    /** Descuento estándar de venta (catálogo, vendedor, respaldo sin precio_neto). */
    'descuento_venta_pct' => 25,

    'req_colores' => ['Todos', 'Verde', 'Amarillo', 'Rojo'],

    'tipos_movimiento' => ['REQUISICION', 'PEDIDO', 'SURTIDO', 'AJUSTE', 'IMPORT'],

    'acciones' => [
        'HACER REQUISICION',
        'TIENE EXISTENCIA',
        'NO TIENE EXISTENCIA',
        'SIN VENTA',
    ],

    /** Tutorial guiado para usuarios nuevos (desactivado) */
    'tutorial_enabled' => false,

    'per_page' => (int) env('PER_PAGE', 75),
    'sync_interval_ms' => (int) env('SYNC_INTERVAL_MS', 60000),
    'last_stock_update_cache_seconds' => (int) env('LAST_STOCK_UPDATE_CACHE_SECONDS', 30),
    'load_for_sede_cache_seconds' => (int) env('LOAD_FOR_SEDE_CACHE_SECONDS', 1800),
    // El listado por sede se reutiliza este tiempo aunque el stock siga cambiando.
    'load_for_sede_fresh_seconds' => (int) env('LOAD_FOR_SEDE_FRESH_SECONDS', 60),

    'catalogo_cliente_token' => env('CATALOGO_CLIENTE_TOKEN', ''),

    /** Sedes que no se ofrecen en el filtro del catálogo. */
    'catalogo_sedes_ocultas' => ['NUNES', 'MOVISTAR'],

    /**
     * Categorías visibles para el rol telefonía (Ventas / Inventario),
     * alineadas con el grupo de la web y de comisiones.
     */
    'categorias_telefonia' => [
        'TELEFONIA',
        'ACCESORIOS TECNOLOGICOS',
        'ACCESORIOS ELECTRONICOS',
        'ELECTRONICA',
        'AMAZFIT',
        'ARGOM',
        'BLACKVIEW',
        'FORROS',
        'INVICTA',
        'RELOJES INTELIGENTES',
    ],
];
