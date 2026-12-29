<?php

return [
    /*
     * Bancos que Tesorería elige para un lote de punto de venta (los mismos del registro de lotes POS).
     */
    'bancos_punto_venta' => ['BANESCO', 'MERCANTIL', 'VENEZUELA', 'TESORO', 'BNC', 'BBVA', 'PROVINCIAL', 'BANCAMIGA', 'BANCARIBE'],

    /*
     * Titulares que Tesorería elige para un lote de punto de venta (los mismos del registro de lotes POS).
     */
    'titulares_punto_venta' => ['JRZ', 'DORAL', 'LNACEH', 'NUNES', 'EURONISSI', 'TECNO HOUSE', 'STORE GROUP'],

    /*
     * Orden OBLIGATORIO de bloques en el cuadre (todas las sedes):
     * EFECTIVO BS → EFECTIVO $ → TARJ. DÉBITO (puntos de venta) → TRANSFERENCIA BS → TRANSF. $ →
     * IPHONE → PREVENTA → CASHEA → FLEXPAY → KRECE → GIFT CARD → NOTA DE CRÉDITO →
     * EFECTIVO DEVOLUCION → RECARGO FACTURA.
     * Códigos de metodo_pago y, dentro de cada uno, cuentas. Lo que no esté aquí va al final de su método.
     */
    'orden_metodos' => ['01', '02', 'TDD', 'TDC', 'TRFBS', 'TRF', '10', '11', '12', 'CASHEA', '1212', '05', 'GIFTCARD', '03', 'NDC', 'NDC1', 'IGTF'],
    'orden_cuentas' => ['4459', 'VZLA01', '4025', 'BAN01', 'BAN02', 'BAN03', 'BAN05', 'BNC01', 'BNC02', 'TESOROPM', 'BINANCE', 'CITYB01', 'MPAN', '4671', '6915'],

    /*
     * Catálogo fijo del cuadre. El orden de las claves de DORAL es el orden obligatorio de pantalla.
     * clave «metodo|cuenta» => [forma de pago, cuenta, en dólares]. Una forma que no esté aquí solo sale
     * si la caja tiene algo declarado o contado en ella.
     * Las sedes sin lista heredan el catálogo de DORAL (mismo orden/filas) y además muestran
     * las cuentas propias que ya salieron en sus cierres (p. ej. Nunes: BANESCO NUNES, CHASE).
     */
    'formas_cuadre' => [
        'DORAL' => [
            '01|' => ['EFECTIVO BS', null, false],
            '02|' => ['EFECTIVO $', null, true],
            'TDD|4025' => ['TARJ. DÉBITO', 'BANESCO INV. DORAL (4025)', false],
            'TDD|BAN01' => ['TARJ. DÉBITO', 'BANESCO P.V. JRZ', false],
            'TDD|BAN02' => ['TARJ. DÉBITO', 'BANESCO P.V. DORAL', false],
            'TDD|BNC02' => ['TARJ. DÉBITO', 'BNC P.V. DORAL', false],
            'TRFBS|4025' => ['TRANSFERENCIA BS', 'BANESCO INV. DORAL (4025)', false],
            'TRFBS|BAN01' => ['TRANSFERENCIA BS', 'BANESCO P.V. JRZ', false],
            'TRFBS|BAN03' => ['TRANSFERENCIA BS', 'BANESCO P.V. LNACEH', false],
            'TRFBS|BAN05' => ['TRANSFERENCIA BS', 'BANESCO DORAL', false],
            'TRFBS|TESOROPM' => ['TRANSFERENCIA BS', 'TESORO (PAGO MÓVIL)', false],
            'TRFBS|BNC01' => ['TRANSFERENCIA BS', 'BANESCO LNACEH', false],
            'TRF|BINANCE' => ['TRANSF. $', 'BINANCE', true],
            'TRF|CITYB01' => ['TRANSF. $', 'CITY BANK', true],
            'TRF|MPAN' => ['TRANSF. $', 'MERCANTIL PANAMÁ', true],
            'TRF|4671' => ['TRANSF. $', 'CITIBANK INV. DORAL (4671)', true],
            'TRF|6915' => ['TRANSF. $', 'WELS FARGO INV. DORAL (6915)', true],
            '10|' => ['IPHONE', null, true],
            '11|' => ['PREVENTA', null, true],
            'CASHEA|' => ['CASHEA', null, true],
            '1212|' => ['FLEXPAY', null, true],
            '05|' => ['KRECE', null, true],
            'GIFTCARD|' => ['GIFT CARD', null, true],
            'NDC|' => ['NOTA DE CRÉDITO', null, false],
            'NDC1|' => ['EFECTIVO DEVOLUCION', null, false],
            'IGTF|' => ['RECARGO FACTURA', null, false],
        ],
    ],
    // TDC (tarjeta de crédito) se cobra en el mismo punto de venta que TDD: la cajera declara un solo total del P.V.
    'metodos_cuadre' => ['01', '02', 'TDD', 'TDC', 'TRFBS', 'TRF', '10', '11', 'CASHEA', '1212', '05', 'GIFTCARD', 'NDC', 'NDC1', 'IGTF'],

    /*
     * Como en la configuración de las formas de pago de Suite:
     * - «No tomar en cuenta para totalizar» (Nota de crédito): se ve, pero no suma al cuadre ni a la diferencia.
     * - «Procesar en negativo (diferencia)» (Efectivo devolución): el efectivo que se le devolvió al cliente; Suite
     *   no lo manda como cobro. Si el cierre ya trae ese monto, se usa tal cual (deja fuera la devolución que salió
     *   por nota de crédito aunque esa nota todavía no se haya cobrado). Si no, sale de las devoluciones de la cajera
     *   ese día menos lo que se pagó con nota de crédito. Se carga solo en lo contado: compensa el efectivo que falta.
     */
    'metodos_no_suman' => ['NDC'],
    'metodo_devolucion_efectivo' => 'NDC1',

    /*
     * Devoluciones puntuales que Suite dejó fuera del efectivo devuelto y que se reconocen en las formas
     * de pago con que se cobró la factura original. Se restan de lo declarado en Suite en esa forma de pago.
     * No se aplican si la nota de crédito de esa factura ya se usó o si Suite ya las incluyó.
     */
    'devoluciones_por_metodo' => [
        ['sede' => 'SAMBIL', 'fecha' => '2026-12-22', 'caja' => 'CJA01', 'devolucion' => '199'],
    ],

    /*
     * Cajas que no entran al arqueo ni al dashboard de Tesorería (por descripción).
     * Se compara en mayúsculas contra descripcion_caja / codigo_caja.
     */
    'cajas_ocultas' => ['CAJA RRHH'],

    /*
     * Cajas que se muestran en el arqueo y dashboard unificadas bajo DORAL
     * (sin importar de qué sede vinieron en Suite).
     */
    'cajas_unificadas_en_doral' => ['CAJA COBRANZA'],

    /*
     * Cajas cuyo efectivo contado (Bs y divisas) NO debe entrar ni afectar
     * los saldos de la Caja de Tesorería.
     */
    'cajas_sin_efectivo_tesoreria' => ['CAJA COBRANZA'],

    /*
     * Formas que Suite manda en el cierre pero no son dinero a cuadrar (p. ej. descuento promocional, nómina).
     * Se comparan contra el nombre (contiene) o el código de método (igual). No salen en el arqueo ni en el dashboard.
     */
    'formas_ocultas' => ['DESCUENTO DIVISAS', 'NOMINA', '03'],

    /*
     * Solo el dashboard de Tesorería: se ocultan y se renombran al mostrar (el arqueo sigue con los nombres de Suite).
     */
    'formas_ocultas_dashboard' => ['RECARGO FACTURA', 'IGTF'],
    'etiquetas_dashboard' => [
        'TARJ. DÉBITO' => 'PUNTO DE VENTA',
        'FLEXPAY' => 'FLEXPAY',
        'FLEXPLAY' => 'KRECE',
        'EFECTIVO DEVOLUCION' => 'DEVOLUCION',
        // Suite a veces tipéa CASHEA como CACHEA y lo manda con código 10 (IPHONE).
        'CACHEA' => 'CASHEA',
    ],

    /*
     * Cuentas que también son punto de venta aunque su nombre no diga «P.V.» (solo para tarjetas;
     * una transferencia a esa cuenta no es un lote del punto).
     */
    'cuentas_punto_venta' => ['BANESCO INV. DORAL (4025)'],

    /*
     * Semilla del código diario para reabrir cajas cerradas (gerente → tesorería).
     * Vacío = usa APP_KEY. Cambiar solo si hay que invalidar códigos ya conocidos.
     */
    'codigo_reapertura_semilla' => env('CUADRE_CODIGO_REAPERTURA', ''),

    /*
     * Motivos para cerrar una caja (cierre definitivo). La clave se guarda en cuadres_caja.motivo_cierre:
     * no cambiar una clave que ya se usó, solo su texto.
     */
    'motivos_cierre' => [
        'cuadrada' => 'Caja cuadrada, sin diferencia',
        'faltante' => 'Faltante de dinero',
        'sobrante' => 'Sobrante de dinero',
        'error_declaracion' => 'Error de la cajera al declarar en Suite',
        'pago_no_declarado' => 'Forma de pago no declarada',
        'diferencia_tasa' => 'Diferencia por tasa de cambio',
        'comision_bancaria' => 'Comisión o recargo bancario',
        'pago_por_confirmar' => 'Pago por confirmar en el banco',
        'otro' => 'Otro (explicar en la observación)',
    ],
];
