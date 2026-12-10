<?php

/**
 * Estado del Resultado Intermedio — plantilla Excel.
 * Cada ficha lista el/los tipo_gasto de finanzas_tipos_gasto.php que suman su total.
 * Etiquetas = texto oficial del catálogo (mismo que en Flujo de caja).
 */
return [
    'costo_ventas' => [
        [
            'clave' => 'compra_mercancia',
            'concepto' => 'COMPRA DE MERCANCÍA / TRASLADOS',
            'codigos' => ['001'],
            'tipos' => ['001 - COMPRA DE MERCANCIA'],
        ],
        [
            'clave' => 'flete_compra',
            'concepto' => '018 - FLETE COMPRA MERCANCIA',
            'codigos' => ['018'],
            'tipos' => ['018 - FLETE COMPRA MERCANCIA'],
        ],
        [
            'clave' => 'insumos_arreglos',
            'concepto' => '007 - INSUMOS ARREGLOS',
            'codigos' => ['007'],
            'tipos' => ['007 - INSUMOS ARREGLOS'],
        ],
        [
            'clave' => 'repuestos_st',
            'concepto' => '058 - REPUESTOS SERVICIO TECNICO',
            'codigos' => ['058'],
            'tipos' => ['058 - REPUESTOS SERVICIO TECNICO', '058 - SERVICIO TECNICO (GARANTIAS)'],
        ],
    ],

    'secciones' => [
        [
            'clave' => 'gastos_operativos',
            'titulo' => 'GASTOS OPERATIVOS',
            'lineas' => [
                [
                    'clave' => 'corpoelec',
                    'concepto' => '043 - CORPOELEC TIENDAS',
                    'codigos' => ['043'],
                    'tipos' => ['043 - CORPOELEC TIENDAS'],
                ],
                [
                    'clave' => 'condominio',
                    'concepto' => '010 - CONDOMINIO TIENDAS',
                    'codigos' => ['010'],
                    'tipos' => ['010 - CONDOMINIO TIENDAS'],
                ],
                [
                    'clave' => 'alquiler',
                    'concepto' => '003 - ALQUILERES',
                    'codigos' => ['003'],
                    'tipos' => ['003 - ALQUILERES'],
                ],
                [
                    'clave' => 'planta_gasolina',
                    'concepto' => '032 - COMBUSTIBLE PLANTAS ELECTRICAS',
                    'codigos' => ['032'],
                    'tipos' => ['032 - COMBUSTIBLE PLANTAS ELECTRICAS'],
                ],
                [
                    'clave' => 'consumibles',
                    'concepto' => '008 - CONSUMIBLES TIENDA',
                    'codigos' => ['008'],
                    'tipos' => ['008 - CONSUMIBLES TIENDA'],
                ],
            ],
        ],
        [
            'clave' => 'gastos_personal_extra',
            'titulo' => 'GASTOS DE PERSONAL',
            'solo_flujo' => true,
            'lineas' => [
                [
                    'clave' => 'incentivos',
                    'concepto' => '088 - INCENTIVOS PERSONAL',
                    'codigos' => ['088'],
                    'tipos' => ['088 - INCENTIVOS PERSONAL'],
                ],
                [
                    'clave' => 'agasajos',
                    'concepto' => '024 - AGAZAGOS PERSONAL',
                    'codigos' => ['024'],
                    'tipos' => ['024 - AGAZAGOS PERSONAL'],
                ],
                // Vacaciones / liquidaciones: por motivo (Excel) + código 026
                [
                    'clave' => 'uniforme',
                    'concepto' => '030 - UNIFORME PERSONAL',
                    'codigos' => ['030'],
                    'tipos' => ['030 - UNIFORME PERSONAL'],
                ],
                [
                    'clave' => 'utilidades',
                    'concepto' => '025 - UTILIDADES PERSONAL',
                    'codigos' => ['025'],
                    'tipos' => ['025 - UTILIDADES PERSONAL'],
                ],
                [
                    'clave' => 'medicos',
                    'concepto' => '083 - GASTOS MEDICOS EMPLEADOS',
                    'codigos' => ['083'],
                    'tipos' => ['083 - GASTOS MEDICOS EMPLEADOS'],
                ],
                [
                    'clave' => 'boutiquin',
                    'concepto' => '050 - GASTOS BOUTIQUIN MEDICINAS',
                    'codigos' => ['050'],
                    'tipos' => ['050 - GASTOS BOUTIQUIN MEDICINAS'],
                ],
                [
                    'clave' => 'agua_cisterna',
                    'concepto' => '045 - GASTOS AGUA CISTERNA',
                    'codigos' => ['045'],
                    'tipos' => ['045 - GASTOS AGUA CISTERNA'],
                ],
            ],
        ],
        [
            'clave' => 'gastos_impuestos',
            'titulo' => 'GASTOS DE IMPUESTOS',
            'lineas' => [
                [
                    'clave' => 'ivss',
                    'concepto' => '023 - IVSS',
                    'codigos' => ['023'],
                    'tipos' => ['023 - IVSS'],
                ],
                [
                    'clave' => 'faov',
                    'concepto' => '022 - FAOV',
                    'codigos' => ['022'],
                    'tipos' => ['022 - FAOV'],
                ],
                [
                    'clave' => 'inces',
                    'concepto' => '021 - INCES',
                    'codigos' => ['021'],
                    'tipos' => ['021 - INCES'],
                ],
                [
                    'clave' => 'seniat',
                    'concepto' => '020 - IMPUESTOS Y TASAS ( SENIAT)',
                    'codigos' => ['020'],
                    'tipos' => ['020 - IMPUESTOS Y TASAS ( SENIAT)'],
                ],
                [
                    'clave' => 'alcaldia',
                    'concepto' => '002 - IMPUESTO MUNICIPAL (ALCALDIAS)',
                    'codigos' => ['002'],
                    'tipos' => ['002 - IMPUESTO MUNICIPAL (ALCALDIAS)'],
                ],
                [
                    'clave' => 'imaseo',
                    'concepto' => '019 - IMASEO TIENDA',
                    'codigos' => ['019'],
                    'tipos' => ['019 - IMASEO TIENDA'],
                ],
                [
                    'clave' => 'permisologia',
                    'concepto' => '054 - GASTOS PERMISOLOGIAS',
                    'codigos' => ['054'],
                    'tipos' => ['054 - GASTOS PERMISOLOGIAS'],
                ],
            ],
        ],
        [
            'clave' => 'gastos_mantenimiento',
            'titulo' => 'GASTOS MANTENIMIENTO',
            'lineas' => [
                [
                    'clave' => 'mant_local',
                    'concepto' => '035 - MANT. Y REP. LOCALES TIENDA',
                    'codigos' => ['035'],
                    'tipos' => ['035 - MANT. Y REP. LOCALES TIENDA'],
                ],
                [
                    'clave' => 'mejoras',
                    'concepto' => '098 - MEJORAS INSTALACIONES TIENDAS',
                    'codigos' => ['098'],
                    'tipos' => ['098 - MEJORAS INSTALACIONES TIENDAS'],
                ],
                [
                    'clave' => 'insumos_mant',
                    'concepto' => '049 - INSUMOS MANTENIMIENTO',
                    'codigos' => ['049'],
                    'tipos' => ['049 - INSUMOS MANTENIMIENTO'],
                ],
            ],
        ],
        [
            'clave' => 'gastos_flota',
            'titulo' => 'GASTOS FLOTA',
            'lineas' => [
                [
                    'clave' => 'mant_veh',
                    'concepto' => '015 - MANT. Y REP. VEHICULOS TIENDAS',
                    'codigos' => ['015'],
                    'tipos' => ['015 - MANT. Y REP. VEHICULOS TIENDAS'],
                ],
                [
                    'clave' => 'comb_veh',
                    'concepto' => '033 - COMBUSTIBLE VEHICULOS TIENDAS',
                    'codigos' => ['033'],
                    'tipos' => ['033 - COMBUSTIBLE VEHICULOS TIENDAS'],
                ],
                [
                    'clave' => 'rep_veh',
                    'concepto' => '046 - REPUESTOS VEHICULOS TIENDA',
                    'codigos' => ['046'],
                    'tipos' => ['046 - REPUESTOS VEHICULOS TIENDA'],
                ],
                [
                    'clave' => 'mant_mob',
                    'concepto' => '061 - MANTENIMIENTO MOBILIARIOS Y EQUIPOS',
                    'codigos' => ['061'],
                    'tipos' => ['061 - MANTENIMIENTO MOBILIARIOS Y EQUIPOS'],
                ],
            ],
        ],
        [
            'clave' => 'gastos_administrativos',
            'titulo' => 'GASTOS ADMINISTRATIVOS',
            'lineas' => [
                [
                    'clave' => 'publicidad',
                    'concepto' => '055 - PUBLICIDAD',
                    'codigos' => ['055'],
                    'tipos' => ['055 - PUBLICIDAD'],
                ],
                [
                    'clave' => 'colaboraciones',
                    'concepto' => '005 - COLABORACIONES',
                    'codigos' => ['005'],
                    'tipos' => ['005 - COLABORACIONES'],
                ],
                [
                    'clave' => 'sistema',
                    'concepto' => '052 - GASTOS SISTEMA INTEGRA/UNIX',
                    'codigos' => ['052'],
                    'tipos' => ['052 - GASTOS SISTEMA INTEGRA/UNIX'],
                ],
                [
                    'clave' => 'telefonos',
                    'concepto' => '0141 - GASTOS TELEFONICOS',
                    'codigos' => ['0141'],
                    'tipos' => ['0141 - GASTOS TELEFONICOS'],
                ],
                [
                    'clave' => 'internet',
                    'concepto' => '014 - GASTOS INTERNET TIENDAS',
                    'codigos' => ['014'],
                    'tipos' => ['014 - GASTOS INTERNET TIENDAS'],
                ],
                [
                    'clave' => 'honorarios',
                    'concepto' => '091 - HONORARIOS PROFESIONALES',
                    'codigos' => ['091', '053', '075'],
                    'tipos' => [
                        '091 - HONORARIOS PROFESIONALES',
                        '053 - GASTOS ASESORIAS EXTERNAS',
                        '075 - COMISION HONOR',
                    ],
                ],
                [
                    'clave' => 'insumos_tienda',
                    'concepto' => '089 - INSUMOS TIENDA',
                    'codigos' => ['089'],
                    'tipos' => ['089 - INSUMOS TIENDA'],
                ],
                [
                    'clave' => 'delivery',
                    'concepto' => '092 - GASTOS DELIVERY',
                    'codigos' => ['092'],
                    'tipos' => ['092 - GASTOS DELIVERY'],
                ],
                [
                    'clave' => 'envios',
                    'concepto' => '011 - ENVIOS Y ENCOMIENDAS',
                    'codigos' => ['011'],
                    'tipos' => ['011 - ENVIOS Y ENCOMIENDAS'],
                ],
                [
                    'clave' => 'legales',
                    'concepto' => '012 - GASTOS NOTARIA/LEGALES',
                    'codigos' => ['012'],
                    'tipos' => ['012 - GASTOS NOTARIA/LEGALES'],
                ],
                [
                    'clave' => 'pagina_web',
                    'concepto' => '062 - SERVICIO PAGINA WEB',
                    'codigos' => ['062'],
                    'tipos' => ['062 - SERVICIO PAGINA WEB'],
                ],
                [
                    'clave' => 'otros_st',
                    'concepto' => 'OTROS GASTOS SERVICIO TECNICO',
                    'codigos' => ['057'],
                    'tipos' => ['057 - REPUESTOS TELEFONIA (CAJA CHICA)'],
                ],
            ],
        ],
        [
            'clave' => 'gastos_directivo',
            'titulo' => 'GASTOS DIRECTIVO',
            'lineas' => [
                [
                    'clave' => 'directivo',
                    'concepto' => '093 - GASTOS DIRECTIVO',
                    'codigos' => ['093'],
                    'tipos' => ['093 - GASTOS DIRECTIVO'],
                ],
                [
                    'clave' => 'mant_veh_dir',
                    'concepto' => '016 - MANT. Y REP. VEHICULOS DIRECTIVO',
                    'codigos' => ['016'],
                    'tipos' => ['016 - MANT. Y REP. VEHICULOS DIRECTIVO'],
                ],
                [
                    'clave' => 'comb_veh_dir',
                    'concepto' => '034 - COMBUSTIBLE VEHICULOS DIRECTIVO',
                    'codigos' => ['034'],
                    'tipos' => ['034 - COMBUSTIBLE VEHICULOS DIRECTIVO'],
                ],
                [
                    'clave' => 'condo_dir',
                    'concepto' => '038 - CONDOMINIOS DIRECTIVO',
                    'codigos' => ['038'],
                    'tipos' => ['038 - CONDOMINIOS DIRECTIVO'],
                ],
                [
                    'clave' => 'internet_dir',
                    'concepto' => '039 - GASTOS INTERNET DIRECTIVO',
                    'codigos' => ['039'],
                    'tipos' => ['039 - GASTOS INTERNET DIRECTIVO'],
                ],
                [
                    'clave' => 'sueldo_jj',
                    'concepto' => '040 - SUELDOS Y SALARIO DIRECTIVO',
                    'codigos' => ['040'],
                    'tipos' => ['040 - SUELDOS Y SALARIO DIRECTIVO'],
                ],
                [
                    'clave' => 'sueldo_mn',
                    'concepto' => '041 - SUELDO Y SALARIO MARIA NUÑEZ',
                    'codigos' => ['041'],
                    'tipos' => ['041 - SUELDO Y SALARIO MARIA NUÑEZ'],
                ],
                [
                    'clave' => 'rep_veh_dir',
                    'concepto' => '047 - REPUESTOS VEHICULOS DIRECTIVO',
                    'codigos' => ['047'],
                    'tipos' => ['047 - REPUESTOS VEHICULOS DIRECTIVO'],
                ],
                [
                    'clave' => 'ayuda_familiar',
                    'concepto' => '004 - AYUDA FAMILIAR',
                    'codigos' => ['004'],
                    'tipos' => ['004 - AYUDA FAMILIAR'],
                ],
            ],
        ],
    ],

    /**
     * No entran al ER (tesorería / nómina módulo / CXC).
     * 026 sí entra → vacaciones (además del filtro por motivo).
     */
    'excluidos' => [
        '027', '028',
        '070', '071', '072', '073',
        '051',
        '067',
        '068', '069',
        '074', '096',
        '076', '077', '078', '080', '081', '082',
        '087',
        '099',
    ],
];
