<?php

/**
 * Plantilla del Estado de Resultados intermedio (parcial).
 * Los códigos son prefijos de finanzas_tipos_gasto (ej. "043" → "043 - CORPOELEC TIENDAS").
 *
 * Nómina/comisiones de personal operativo vienen del módulo Nómina (no de 027/070–073)
 * para no duplicar. Aquí solo van conceptos de personal “extra” del flujo.
 */
return [
    'secciones' => [
        [
            'clave' => 'gastos_operativos',
            'titulo' => 'GASTOS OPERATIVOS',
            'lineas' => [
                ['clave' => 'corpoelec', 'concepto' => 'CORPOELEC', 'codigos' => ['043']],
                ['clave' => 'hidrofalcon', 'concepto' => 'HIDROFALCON / AGUA', 'codigos' => ['044', '045']],
                ['clave' => 'condominio', 'concepto' => 'CONDOMINIO', 'codigos' => ['010', '037', '038']],
                ['clave' => 'alquiler', 'concepto' => 'ALQUILER DE LOCAL', 'codigos' => ['003']],
                ['clave' => 'planta_gasolina', 'concepto' => 'PLANTA ELÉCTRICA (GASOLINA)', 'codigos' => ['032']],
                ['clave' => 'consumibles', 'concepto' => 'CONSUMIBLES / INSUMOS TIENDA', 'codigos' => ['008', '089', '007']],
            ],
        ],
        [
            'clave' => 'gastos_personal_extra',
            'titulo' => 'GASTOS DE PERSONAL (extras flujo)',
            'lineas' => [
                ['clave' => 'agasajos', 'concepto' => 'AGASAJOS PERSONAL', 'codigos' => ['024']],
                ['clave' => 'utilidades', 'concepto' => 'UTILIDADES PERSONAL', 'codigos' => ['025']],
                ['clave' => 'vacaciones', 'concepto' => 'VACACIONES', 'codigos' => ['026']],
                ['clave' => 'prestaciones', 'concepto' => 'PRESTACIONES SOCIALES', 'codigos' => ['029']],
                ['clave' => 'uniforme', 'concepto' => 'DOTACIÓN UNIFORME / SEGURIDAD', 'codigos' => ['030']],
                ['clave' => 'incentivos', 'concepto' => 'INCENTIVOS PERSONAL', 'codigos' => ['088']],
                ['clave' => 'todoticket', 'concepto' => 'TODOTICKET', 'codigos' => ['100']],
            ],
        ],
        [
            'clave' => 'gastos_impuestos',
            'titulo' => 'GASTOS DE IMPUESTOS',
            'lineas' => [
                ['clave' => 'ivss', 'concepto' => 'IVSS', 'codigos' => ['023']],
                ['clave' => 'faov', 'concepto' => 'FAOV', 'codigos' => ['022']],
                ['clave' => 'inces', 'concepto' => 'INCES', 'codigos' => ['021']],
                ['clave' => 'fonacit', 'concepto' => 'FONACIT / FONDO PENSIONES', 'codigos' => ['065']],
                ['clave' => 'alcaldia', 'concepto' => 'ALCALDÍA', 'codigos' => ['002']],
                ['clave' => 'imaseo', 'concepto' => 'IMASEO', 'codigos' => ['019']],
                ['clave' => 'seniat', 'concepto' => 'IMPUESTOS Y TASAS (SENIAT)', 'codigos' => ['020']],
                ['clave' => 'tasas', 'concepto' => 'TASAS Y CONTRIBUCIONES', 'codigos' => ['095']],
                ['clave' => 'permisologia', 'concepto' => 'PERMISOLOGÍAS', 'codigos' => ['054']],
            ],
        ],
        [
            'clave' => 'gastos_administrativos',
            'titulo' => 'GASTOS ADMINISTRATIVOS',
            'lineas' => [
                ['clave' => 'envios', 'concepto' => 'GASTOS DE ENVÍOS', 'codigos' => ['011', '092']],
                ['clave' => 'limpieza', 'concepto' => 'ARTÍCULOS LIMPIEZA', 'codigos' => ['031']],
                ['clave' => 'publicidad', 'concepto' => 'PUBLICIDAD', 'codigos' => ['055']],
                ['clave' => 'cloud_pago', 'concepto' => 'SERVICIO CLOUD PAGO', 'codigos' => ['056']],
                ['clave' => 'pagina_web', 'concepto' => 'PÁGINA WEB / SISTEMAS', 'codigos' => ['062', '052', '063', '064']],
                ['clave' => 'mant_vehiculos', 'concepto' => 'MTTO Y REP VEHÍCULOS', 'codigos' => ['015', '016', '017', '046', '047', '048']],
                ['clave' => 'combustible_veh', 'concepto' => 'COMBUSTIBLE VEHÍCULOS', 'codigos' => ['033', '034']],
                ['clave' => 'medicina', 'concepto' => 'GASTOS MÉDICOS / MEDICINA', 'codigos' => ['050', '083']],
                ['clave' => 'mant_local', 'concepto' => 'MTTO Y REP LOCAL / MEJORAS', 'codigos' => ['035', '036', '049', '097', '098']],
                ['clave' => 'papeleria', 'concepto' => 'ARTÍCULOS PAPELERÍA', 'codigos' => ['009']],
                ['clave' => 'suscripciones', 'concepto' => 'SUSCRIPCIONES', 'codigos' => ['060']],
                ['clave' => 'internet', 'concepto' => 'INTERNET / TELÉFONO', 'codigos' => ['014', '0141', '039']],
                ['clave' => 'asesorias', 'concepto' => 'ASESORÍAS / HONORARIOS', 'codigos' => ['053', '091', '075']],
                ['clave' => 'legales', 'concepto' => 'NOTARÍA / LEGALES', 'codigos' => ['012', '013']],
                ['clave' => 'mant_equipos', 'concepto' => 'MANT. MOBILIARIO Y EQUIPOS', 'codigos' => ['061']],
                ['clave' => 'cursos', 'concepto' => 'CURSOS Y ADIESTRAMIENTOS', 'codigos' => ['066']],
                ['clave' => 'peajes', 'concepto' => 'PEAJES', 'codigos' => ['085']],
                ['clave' => 'directivos', 'concepto' => 'GASTOS DIRECTIVO', 'codigos' => ['093', '040', '041', '101']],
                ['clave' => 'cafetin', 'concepto' => 'GASTOS CAFETÍN', 'codigos' => ['042']],
                ['clave' => 'otros_admin', 'concepto' => 'OTROS ADMIN (ayuda, donaciones, etc.)', 'codigos' => ['004', '005', '006', '084', '090', '094', '057', '058', '059', '079', '086']],
            ],
        ],
    ],

    /**
     * Códigos de flujo que no entran al ER intermedio
     * (compras/costo, tesorería, traslados, nómina ya tomada del módulo, etc.).
     */
    'excluidos' => [
        '001', // compra mercancía → costo de ventas
        '018', // flete compras → costo
        '027', '028', // nómina legal/especial → módulo nómina
        '070', '071', '072', '073', // desembolsos/anticipos nómina
        '051', // activos
        '067', // ingreso ventas
        '068', '069', // CXC
        '074', '096', // préstamos personal
        '076', '077', '078', '080', '081', '082', // tesorería / divisas / depósitos
        '087', // proveedores
        '099', // devoluciones clientes (ya en ventas)
    ],
];
