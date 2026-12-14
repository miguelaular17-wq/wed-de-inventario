<?php

namespace Tests\Unit;

use App\Models\ConciliacionLinea;
use App\Services\BankReconciliationMatcher;
use PHPUnit\Framework\TestCase;

class BankReconciliationMatcherTest extends TestCase
{
    private BankReconciliationMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new BankReconciliationMatcher();
    }

    public function test_encuentra_lote_de_punto_en_la_descripcion_del_banco(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-08-03',
            'referencia' => '99',
            'descripcion' => 'TDB CAPIT. 123 L.000095 30687',
            'monto' => 26357.10,
            'tipo' => 'abono',
        ]);
        $lote = (object) [
            'tipo' => 'punto_venta',
            'banco' => 'Banesco',
            'titular' => 'Doral',
            'fecha' => '2026-08-03',
            'monto' => 26357.10,
            'lote_referencia' => '95',
        ];

        $this->assertTrue($this->matcher->coincideLotePunto($linea, $lote));
        $this->assertTrue($this->matcher->haystackTieneLote($this->matcher->textoBanco($linea), '95'));
        $this->assertTrue($this->matcher->haystackTieneLote('TMD L.58 EMBUTIDOS', '58'));
    }

    public function test_bnc_lote_en_referencia_con_pos_en_descripcion(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'BNC',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-23',
            'referencia' => '487',
            'descripcion' => 'POS: 860963370 GRUPO JRZ TECH ELECTRONIC FECHA:23/08/2026',
            'monto' => 12554.56,
            'tipo' => 'abono',
        ]);
        $lote = (object) [
            'tipo' => 'punto_venta',
            'banco' => 'BNC',
            'titular' => 'JRZ',
            'fecha' => '2026-08-23',
            'monto' => 12554.56,
            'lote_referencia' => '0487',
        ];

        $this->assertTrue($this->matcher->mismoTitular('GRUPO JRZ', 'JRZ', 'BNC', 'BNC'));
        $this->assertTrue($this->matcher->loteIgualReferencia('487', '0487'));
        $this->assertTrue($this->matcher->haystackTieneLote($this->matcher->textoBanco($linea), '0487'));
        $this->assertTrue($this->matcher->coincideLotePunto($linea, $lote));
        // El terminal POS no es el lote
        $this->assertFalse($this->matcher->loteIgualReferencia('487', '860963370'));
    }

    public function test_lote_tesoreria_banesco_doral_sin_monto_exacto(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-08-03',
            'referencia' => '58',
            'descripcion' => 'TDB CAPIT. 0052320997 L.000058 30687',
            'monto' => 117675.46,
            'tipo' => 'abono',
        ]);
        $lote = (object) [
            'tipo' => 'punto_venta',
            'banco' => 'BANESCO DORAL',
            'titular' => null,
            'fecha' => '2026-08-01',
            'monto' => 126817,
            'lote_referencia' => '000058',
        ];

        $this->assertTrue($this->matcher->mismoBanco('BANESCO', 'BANESCO DORAL'));
        $this->assertTrue($this->matcher->coincideLotePunto($linea, $lote));
    }

    public function test_egreso_por_referencia_aunque_el_monto_bs_difiera(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-08-04',
            'referencia' => '5003740987',
            'descripcion' => 'TodoTicket 2004 C.A.',
            'monto' => 44759.17,
            'tipo' => 'cargo',
        ]);
        $flujo = (object) [
            'banco' => 'Banesco',
            'titular' => 'Doral',
            'fecha' => '2026-08-04',
            'monto_bs' => 37757.50,
            'referencia' => '5003740987',
            'motivo' => 'ANTICIPO DE NOMINA MARIA POLANCO',
        ];

        $this->assertTrue($this->matcher->coincideEgreso($linea, $flujo));
    }

    public function test_concilia_egreso_por_monto_banco_y_referencia(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-08-06',
            'referencia' => '5003745290',
            'descripcion' => 'PAGO PROVEEDOR',
            'monto' => 30268,
            'tipo' => 'cargo',
        ]);
        $flujo = (object) [
            'banco' => 'Banesco',
            'titular' => 'Doral',
            'fecha' => '2026-08-06',
            'monto_bs' => 30268.00,
            'monto_usd' => 30,
            'referencia' => '5003745290',
            'concepto' => 'ANTICIPO DE NOMINA ANDRES QUEVEDO',
            'motivo' => '073 - ANTICIPO NOMINAS BOLIVARES',
        ];

        $this->assertTrue($this->matcher->coincideEgreso($linea, $flujo));
    }

    public function test_concilia_egreso_aunque_el_monto_usd_no_coincida(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-08-08',
            'referencia' => '5003751137',
            'descripcion' => 'ANTICIPO',
            'monto' => 11465.10,
            'tipo' => 'cargo',
        ]);
        $flujo = (object) [
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-08-08',
            'monto_bs' => 11465.10,
            'monto_usd' => 12.50,
            'referencia' => '1137',
            'concepto' => 'ANTICIPO DE NOMINA ALEJANDRA SALAS 15S',
            'motivo' => null,
        ];

        $this->assertTrue($this->matcher->coincideEgreso($linea, $flujo));
    }

    public function test_concilia_los_dos_lados_de_un_traslado_bancario(): void
    {
        $traslado = (object) [
            'categoria_egreso' => 'traslados',
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'banco_receptor' => 'MERCANTIL',
            'titular_receptor' => 'JRZ',
            'fecha' => '2026-09-08',
            'monto_bs' => 12500.75,
            'referencia' => '5003998765',
        ];
        $salida = new ConciliacionLinea([
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-09-08',
            'referencia' => '5003998765',
            'monto' => -12500.75,
            'tipo' => 'cargo',
        ]);
        $entrada = new ConciliacionLinea([
            'banco' => 'MERCANTIL',
            'titular' => 'JRZ',
            'fecha' => '2026-09-08',
            'referencia' => '8765',
            'monto' => 12500.75,
            'tipo' => 'abono',
        ]);

        $this->assertSame('salida', $this->matcher->ladoTraslado($salida, $traslado));
        $this->assertSame('entrada', $this->matcher->ladoTraslado($entrada, $traslado));
        $this->assertTrue($this->matcher->coincideTraslado($salida, $traslado));
        $this->assertTrue($this->matcher->coincideTraslado($entrada, $traslado));
    }

    public function test_traslado_salida_con_enviada_mal_marcada_como_abono(): void
    {
        $traslado = (object) [
            'categoria_egreso' => 'traslados',
            'banco' => 'BANCARIBE',
            'titular' => 'DORAL',
            'banco_receptor' => 'MERCANTIL',
            'titular_receptor' => 'JENU',
            'fecha' => '2026-09-30',
            'monto_bs' => 4295300.00,
            'referencia' => '2888188186',
        ];
        // Extracto OCR: ENVIADA pero tipo=abono (columna invertida).
        // Sin casts de fecha (este test unitario no arranca el contenedor Laravel).
        $salida = new class extends ConciliacionLinea
        {
            protected $casts = [];
        };
        $salida->forceFill([
            'banco' => 'BANCARIBE',
            'titular' => 'DORAL',
            'fecha' => '2026-09-30',
            'descripcion' => 'TRANSFERENCIA INMEDIATA ENVIADA',
            'referencia' => '4282888188186',
            'monto' => 4295300.00,
            'tipo' => 'abono',
        ]);

        $this->assertTrue($salida->esCargo());
        $this->assertSame('salida', $this->matcher->ladoTraslado($salida, $traslado));
        $this->assertTrue($this->matcher->coincideTraslado($salida, $traslado));
    }

    public function test_traslado_exige_monto_correcto_y_permite_sin_referencia_mismo_dia(): void
    {
        $traslado = (object) [
            'categoria_egreso' => 'traslados',
            'banco' => 'BNC',
            'titular' => 'JRZ',
            'banco_receptor' => 'MERCANTIL',
            'titular_receptor' => 'JENU',
            'fecha' => '2026-08-07',
            'monto_bs' => 3783550.00,
            'referencia' => '96212757',
        ];
        $montoIncorrecto = new ConciliacionLinea([
            'banco' => 'BNC',
            'titular' => 'JRZ',
            'fecha' => '2026-08-07',
            'referencia' => '999',
            'monto' => -3783550.01,
            'tipo' => 'cargo',
        ]);
        // Extracto BNC: misma fecha/monto, referencia distinta → concilia por monto
        $salidaSoloMonto = new ConciliacionLinea([
            'banco' => 'BNC',
            'titular' => 'JRZ',
            'fecha' => '2026-08-07',
            'referencia' => '88445566',
            'monto' => -3783550.00,
            'tipo' => 'cargo',
        ]);
        $otraFecha = new ConciliacionLinea([
            'banco' => 'BNC',
            'titular' => 'JRZ',
            'fecha' => '2026-08-09',
            'referencia' => '88445566',
            'monto' => -3783550.00,
            'tipo' => 'cargo',
        ]);

        $this->assertFalse($this->matcher->coincideTraslado($montoIncorrecto, $traslado));
        $this->assertTrue($this->matcher->coincideTraslado($salidaSoloMonto, $traslado));
        $this->assertFalse($this->matcher->coincideTraslado($otraFecha, $traslado));
    }

    public function test_traslado_salida_bancaribe_cruza_ref_con_prefijo_aunque_caiga_dias_despues(): void
    {
        // Confirmación: 1521077468 el 07/11; extracto: 4281521077468 el 09/11.
        $traslado = (object) [
            'categoria_egreso' => 'traslados',
            'banco' => 'BANCARIBE',
            'titular' => 'DORAL',
            'banco_receptor' => 'MERCANTIL',
            'titular_receptor' => 'GRUPO JRZ',
            'fecha' => '2026-11-07',
            'monto_bs' => 1795080.00,
            'referencia' => '1521077468',
        ];
        $salida = new ConciliacionLinea([
            'banco' => 'BANCARIBE',
            'titular' => 'DORAL',
            'fecha' => '2026-11-09',
            'referencia' => '4281521077468',
            'monto' => -1795080.00,
            'tipo' => 'cargo',
            'descripcion' => 'Transferencia inmediata enviada',
        ]);

        $this->assertTrue($this->matcher->coincideTraslado($salida, $traslado));
        $this->assertTrue($this->matcher->referenciasCruzan($salida->referencia, $traslado->referencia));
    }

    public function test_entrada_de_traslado_puede_acreditarse_dias_despues_pero_no_antes(): void
    {
        // Traslado hecho el sábado 01/08 desde BNC; Mercantil lo acredita el lunes 03/08 con otra referencia.
        $traslado = (object) [
            'id' => 382,
            'categoria_egreso' => 'traslados',
            'banco' => 'BNC',
            'titular' => 'L.S. Cashea',
            'banco_receptor' => 'Mercantil',
            'titular_receptor' => 'Grupo JENU',
            'fecha' => '2026-08-01',
            'monto_bs' => 3743950.00,
            'referencia' => '95901002',
        ];
        $mismoDia = (object) array_merge((array) $traslado, ['id' => 406, 'fecha' => '2026-08-03', 'referencia' => '95950208']);
        $entrada = fn (string $fecha) => new ConciliacionLinea([
            'banco' => 'MERCANTIL',
            'titular' => 'GRUPO JENU',
            'fecha' => $fecha,
            'referencia' => '20400350798',
            'monto' => 3743950.00,
            'tipo' => 'abono',
        ]);

        $this->assertTrue($this->matcher->coincideTraslado($entrada('2026-08-03'), $traslado));
        $this->assertFalse($this->matcher->coincideTraslado($entrada('2026-07-31'), $traslado));
        $this->assertFalse($this->matcher->coincideTraslado($entrada('2026-08-05'), $traslado));
        $this->assertSame(406, $this->matcher->mejorEgreso($entrada('2026-08-03'), [$traslado, $mismoDia])->id);
    }

    public function test_venezuela_egreso_concilia_monto_neto_comision_2_porciento(): void
    {
        // BDD: bruto 100000; extracto BDV: 98000 (neto −2%)
        $linea = new ConciliacionLinea([
            'banco' => 'VENEZUELA',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-14',
            'referencia' => '0429716928121',
            'descripcion' => 'PAGO A OTROS BANCOS 0134 V11767394',
            'monto' => -98000.00,
            'tipo' => 'cargo',
        ]);
        $flujo = (object) [
            'banco' => 'Venezuela',
            'titular' => 'Grupo JRZ',
            'fecha' => '2026-08-14',
            'monto_bs' => 100000.00,
            'referencia' => 'otro-ref',
            'motivo' => '049 - INSUMOS MANTENIMIENTO',
            'categoria_egreso' => 'egreso_realizado',
        ];

        $this->assertTrue($this->matcher->esBancoVenezuela('BANCO DE VENEZUELA'));
        $this->assertTrue($this->matcher->montoLoteNetoBdv(98000, 100000));
        $this->assertTrue($this->matcher->coincideEgreso($linea, $flujo));
    }

    public function test_venezuela_traslado_entrada_neto_2_porciento(): void
    {
        $traslado = (object) [
            'categoria_egreso' => 'traslados',
            'banco' => 'BNC',
            'titular' => 'JRZ',
            'banco_receptor' => 'VENEZUELA',
            'titular_receptor' => 'GRUPO JRZ',
            'fecha' => '2026-08-27',
            'monto_bs' => 4000000.00,
            'referencia' => '97245073',
        ];
        // En Venezuela abona 3.920.000 (bruto − 2%)
        $entrada = new ConciliacionLinea([
            'banco' => 'VENEZUELA',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-27',
            'referencia' => '5073',
            'monto' => 3920000.00,
            'tipo' => 'abono',
        ]);

        $this->assertTrue($this->matcher->coincideTraslado($entrada, $traslado));
    }

    public function test_el_indice_no_recorre_egresos_de_otro_banco(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'BANESCO',
            'titular' => 'DORAL',
            'fecha' => '2026-08-04',
            'referencia' => '5003740987',
            'descripcion' => 'TodoTicket 2004 C.A.',
            'monto' => 44759.17,
            'tipo' => 'cargo',
        ]);
        $mismo = (object) [
            'id' => 11,
            'banco' => 'Banesco',
            'titular' => 'Doral',
            'fecha' => '2026-08-04',
            'monto_bs' => 37757.50,
            'referencia' => '5003740987',
            'motivo' => 'ANTICIPO',
        ];
        $otroBanco = (object) [
            'id' => 12,
            'banco' => 'BNC',
            'titular' => 'DORAL',
            'fecha' => '2026-08-04',
            'monto_bs' => 44759.17,
            'referencia' => '5003740987',
            'motivo' => 'OTRO',
        ];
        $neto = new ConciliacionLinea([
            'banco' => 'VENEZUELA',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-14',
            'referencia' => '0429716928121',
            'descripcion' => 'PAGO A OTROS BANCOS',
            'monto' => -98000.00,
            'tipo' => 'cargo',
        ]);
        $bruto = (object) [
            'id' => 13,
            'banco' => 'Venezuela',
            'titular' => 'Grupo JRZ',
            'fecha' => '2026-08-14',
            'monto_bs' => 100000.00,
            'referencia' => 'otro-ref',
            'motivo' => 'INSUMOS',
            'categoria_egreso' => 'egreso_realizado',
        ];

        $this->matcher->indexarEgresos([$mismo, $otroBanco, $bruto]);

        $this->assertSame(11, $this->matcher->mejorEgreso($linea, $this->matcher->candidatosEgreso($linea))->id);
        $this->assertSame(13, $this->matcher->mejorEgreso($neto, $this->matcher->candidatosEgreso($neto))->id);
        $this->assertArrayNotHasKey(12, $this->matcher->candidatosEgreso($linea));
    }

    public function test_parte_cuenta_separa_banco_y_titular(): void
    {
        [$banco, $titular] = $this->matcher->partesCuenta('BANESCO DORAL', null);
        $this->assertSame('BANESCO', $banco);
        $this->assertSame('DORAL', $titular);

        [$banco2, $titular2] = $this->matcher->partesCuenta('PROVINCIAL JRZ', '');
        $this->assertSame('PROVINCIAL', $banco2);
        $this->assertSame('JRZ', $titular2);
    }

    public function test_banco_de_venezuela_se_canoniza_a_venezuela(): void
    {
        [$banco, $titular] = $this->matcher->partesCuenta('BANCO DE VENEZUELA', 'GRUPO JRZ');
        $this->assertSame('VENEZUELA', $banco);
        $this->assertSame('GRUPO JRZ', $titular);

        [$banco2, $titular2] = $this->matcher->partesCuenta('Banco de Venezuela', '');
        $this->assertSame('VENEZUELA', $banco2);
        $this->assertSame('', $titular2);

        $this->assertContains('BANCO DE VENEZUELA', $this->matcher->variantesBanco('VENEZUELA'));
        $this->assertTrue($this->matcher->mismoBanco('VENEZUELA', 'BANCO DE VENEZUELA'));
    }

    public function test_bdv_liq_tarjeta_ya_no_cruza_por_comision_2_porciento_sin_medios(): void
    {
        // Extracto BDV: sin nº de lote; abona lote 45320.13 − 2% = 44413.73 (T+1).
        // Ya no se concilia solo con el extracto: requiere Excel medios de pago (Monto Neto).
        $linea = new ConciliacionLinea([
            'banco' => 'VENEZUELA',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-08',
            'referencia' => '1742502407086',
            'descripcion' => 'LIQ.TARJETA DEBITO MAESTRO BDV',
            'monto' => 44413.73,
            'tipo' => 'abono',
        ]);
        $lote = (object) [
            'tipo' => 'punto_venta',
            'banco' => 'VENEZUELA',
            'titular' => 'JRZ',
            'fecha' => '2026-08-07',
            'monto' => 45320.13,
            'lote_referencia' => '121',
        ];

        $this->assertTrue($this->matcher->esLiquidacionPuntoVenta($linea->descripcion));
        $this->assertTrue($this->matcher->montoLoteNetoBdv(44413.73, 45320.13));
        $this->assertFalse($this->matcher->coincideLotePunto($linea, $lote));
        $this->assertFalse($this->matcher->coincideLiqMediosPago($linea, $lote));
    }

    public function test_bdv_no_cruza_pagomovil_con_lote_corto_por_substring(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'VENEZUELA',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-10',
            'referencia' => '0677288021694',
            'descripcion' => 'PAGOMOVIL BDV V019647116 MAURICIO   PUENTE',
            'monto' => 4868.00,
            'tipo' => 'abono',
        ]);
        $lote = (object) [
            'tipo' => 'punto_venta',
            'banco' => 'VENEZUELA',
            'titular' => 'JRZ',
            'fecha' => '2026-08-06',
            'monto' => 30615.98,
            'lote_referencia' => '116',
        ];

        $this->assertFalse($this->matcher->haystackTieneLote($this->matcher->textoBanco($linea), '116'));
        $this->assertFalse($this->matcher->coincideLotePunto($linea, $lote));
    }

    public function test_bdv_pagomovil_no_cruza_con_lote_igual_a_codigo_banco(): void
    {
        // Extracto real: "PAGOMOVIL OTROS BANCOS 0134 …" — 0134 es Banesco, no el lote.
        $linea = new ConciliacionLinea([
            'banco' => 'VENEZUELA',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-27',
            'referencia' => '0050993242654',
            'descripcion' => 'PAGOMOVIL OTROS BANCOS 0134 04123382151',
            'monto' => 5.00,
            'tipo' => 'abono',
        ]);
        $lote = (object) [
            'tipo' => 'punto_venta',
            'banco' => 'VENEZUELA',
            'titular' => 'JRZ',
            'fecha' => '2026-08-27',
            'monto' => 5.00,
            'lote_referencia' => '0134',
        ];

        $this->assertTrue($this->matcher->esPagoMovil($linea->descripcion));
        $this->assertTrue($this->matcher->esCodigoBancoVenezuela('0134'));
        $this->assertFalse($this->matcher->haystackTieneLote($this->matcher->textoBanco($linea), '0134'));
        $this->assertFalse($this->matcher->coincideLotePunto($linea, $lote));
    }

    public function test_bdv_liq_medios_pago_por_monto_neto_exacto(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'VENEZUELA',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-08',
            'referencia' => '1742502407086',
            'descripcion' => 'LIQ.TARJETA DEBITO MAESTRO BDV',
            'monto' => 85186.98,
            'tipo' => 'abono',
        ]);
        $lote = (object) [
            'tipo' => 'punto_venta',
            'banco' => 'VENEZUELA',
            'titular' => 'JRZ',
            'fecha' => '2026-08-07',
            'monto' => 85186.98, // Monto Neto del Excel medios de pago
            'lote_referencia' => '57997',
        ];

        $this->assertFalse($this->matcher->coincideLotePunto($linea, $lote));
        $this->assertTrue($this->matcher->coincideLiqMediosPago($linea, $lote));
        $this->assertSame($lote, $this->matcher->mejorIngresoTesoreria($linea, [$lote]));
    }

    public function test_bdv_liq_tarjeta_monto_exacto_sin_lote_en_texto(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'VENEZUELA',
            'titular' => 'GRUPO JRZ',
            'fecha' => '2026-08-08',
            'referencia' => '1742502407086',
            'descripcion' => 'LIQ.TARJETA DEBITO MAESTRO BDV',
            'monto' => 85186.98,
            'tipo' => 'abono',
        ]);
        $lote = (object) [
            'tipo' => 'punto_venta',
            'banco' => 'VENEZUELA',
            'titular' => 'JRZ',
            'fecha' => '2026-08-08',
            'monto' => 85186.98,
            'lote_referencia' => '999',
        ];

        $this->assertFalse($this->matcher->coincideLotePunto($linea, $lote));
        $this->assertTrue($this->matcher->coincideLiqMediosPago($linea, $lote));
    }

    public function test_unifica_venezuela_grupo_jrz_y_jrz_en_misma_clave(): void
    {
        $this->assertSame(
            $this->matcher->claveCuenta('VENEZUELA', 'GRUPO JRZ'),
            $this->matcher->claveCuenta('VENEZUELA', 'JRZ')
        );
        $this->assertSame('VENEZUELA|JRZ', $this->matcher->claveCuenta('VENEZUELA', 'JRZ'));
        $this->assertSame('GRUPO JRZ', $this->matcher->titularPreferido('JRZ', 'GRUPO JRZ'));
        $this->assertTrue($this->matcher->mismoTitular('GRUPO JRZ', 'JRZ', 'VENEZUELA', 'VENEZUELA'));
    }

    public function test_mercantil_une_grupo_jrz_con_jrz_y_deja_jenu_aparte(): void
    {
        $this->assertSame(
            $this->matcher->claveCuenta('MERCANTIL', 'GRUPO JRZ'),
            $this->matcher->claveCuenta('MERCANTIL', 'JRZ')
        );
        $this->assertSame('MERCANTIL|JRZ', $this->matcher->claveCuenta('MERCANTIL', 'JRZ'));
        $this->assertSame('MERCANTIL|JENU', $this->matcher->claveCuenta('MERCANTIL', 'GRUPO JENU'));
        $this->assertNotSame(
            $this->matcher->claveCuenta('MERCANTIL', 'GRUPO JENU'),
            $this->matcher->claveCuenta('MERCANTIL', 'JRZ')
        );
    }

    public function test_un_gasto_vacio_copia_del_banco_cede_el_lugar_al_egreso_real_del_mismo_dia(): void
    {
        $linea = new ConciliacionLinea([
            'banco' => 'BANCAMIGA',
            'titular' => 'DORAL',
            'fecha' => '2026-08-22',
            'referencia' => "'584126937658",
            'descripcion' => 'Recarga Digitel',
            'monto' => 9000,
            'tipo' => 'cargo',
        ]);
        $vacio = (object) [
            'id' => 2471,
            'banco' => 'Bancamiga',
            'titular' => 'Doral',
            'fecha' => '2026-08-22',
            'referencia' => '584126937658',
            'motivo' => null,
            'comprobante_url' => null,
            'monto_bs' => 9000,
            'categoria_egreso' => 'egreso_realizado',
            'es_conciliado' => true,
        ];
        $real = (object) [
            'id' => 2470,
            'banco' => 'Bancamiga',
            'titular' => 'Doral',
            'fecha' => '2026-08-22',
            'referencia' => '584126937859',
            'motivo' => 'RECARGA TELEFONICA',
            'comprobante_url' => null,
            'monto_bs' => 9000,
            'categoria_egreso' => 'egreso_realizado',
            'es_conciliado' => false,
        ];

        $reemplazo = $this->matcher->reemplazoDeGastoVacio($linea, $vacio, [$vacio, $real]);

        $this->assertNotNull($reemplazo);
        $this->assertSame(2470, $reemplazo->id);
    }

    public function test_tesoro_lq_tdd_es_lote_pos_y_su_comision_no(): void
    {
        $this->assertTrue($this->matcher->esAbonoLotePuntoVenta('LQ TDD 82258507 0008 0052', '0'));
        $this->assertTrue($this->matcher->esAbonoLotePuntoVenta('LQ TDC 87758230 0001 0016', '0'));
        $this->assertTrue($this->matcher->esAbonoLotePuntoVenta('LQ ELE 82258507 0008 0049', '0'));
        $this->assertFalse($this->matcher->esAbonoLotePuntoVenta('COM/LIQ/TDD 82258507 0008', '0'));
    }

    public function test_mercantil_cancelacion_resumen_de_ventas_es_lote_pos(): void
    {
        $this->assertTrue($this->matcher->esAbonoLotePuntoVenta(
            'CANCELACION RESUMEN DE VENTAS Y RETENCIO',
            '14502001242'
        ));
        $this->assertFalse($this->matcher->esAbonoLotePuntoVenta(
            'CREDITO INMEDIATO CAMARA DE COMPENSACION',
            '20490581436'
        ));
    }

    public function test_detecta_abono_banesco_con_l_punto_como_lote_pos(): void
    {
        $this->assertTrue($this->matcher->esAbonoLotePuntoVenta(
            'TDB CAPIT. 0052320997 L.000058 30687',
            '58'
        ));
        $this->assertTrue($this->matcher->esAbonoLotePuntoVenta(
            'LIQ.TARJETA DEBITO MAESTRO BDV',
            null
        ));
        $this->assertFalse($this->matcher->esAbonoLotePuntoVenta(
            'PAGOMOVIL OTROS BANCOS 0134 04141234567',
            null
        ));
    }

    public function test_pago_movil_cruza_referencia_corta_con_ceros_a_la_izquierda(): void
    {
        $this->assertTrue($this->matcher->referenciaPagoContenida('0677233029922', '029922'));
        $this->assertTrue($this->matcher->referenciaPagoContenida('0677228002940', '2940'));
        $this->assertTrue($this->matcher->referenciaPagoContenida('0677288021694', '021694'));
        $this->assertTrue($this->matcher->referenciaPagoContenida('0677280087169', '087169'));
        $this->assertFalse($this->matcher->referenciaPagoContenida('0677288021694', '116'));
        $this->assertFalse($this->matcher->referenciasCruzan('0677288021694', '116'));
    }

    public function test_referencias_iguales_aunque_una_tenga_ceros_a_la_izquierda(): void
    {
        $this->assertTrue($this->matcher->referenciasCruzan('000000000181', '181'));
        $this->assertTrue($this->matcher->referenciasCruzan('181', '000000000181'));
        $this->assertTrue($this->matcher->referenciasCruzan('000916', '916'));
        $this->assertFalse($this->matcher->referenciasCruzan('000000000181', '182'));
    }
}
