<?php

namespace Tests\Unit;

use App\Services\BancaribePdfParser;
use App\Services\BancaribePdfVisionService;
use App\Services\PdfTextExtractor;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class BancaribePdfVisionServiceTest extends TestCase
{
    private function jsonBase(array $overrides = []): array
    {
        return array_merge([
            'saldo_mes_anterior' => '1.000,00',
            'saldo_final' => '299,50',
            'movimientos' => [
                [
                    'fecha' => '2026-11-03',
                    'referencia' => '31014823014',
                    'descripcion' => 'NC TRANSFERENCIA INMEDIATA RECIBIDA',
                    'cargo' => '0,00',
                    'abono' => '500,00',
                    'saldo' => '1.500,00',
                ],
                [
                    'fecha' => '2026-11-04',
                    'referencia' => '4281388667084',
                    'descripcion' => 'ND TRANSFERENCIA INMEDIATA ENVIADA',
                    'cargo' => '1.200,50',
                    'abono' => '0,00',
                    'saldo' => '299,50',
                ],
            ],
        ], $overrides);
    }

    public function test_acepta_cadena_de_saldos_correcta(): void
    {
        $movs = (new BancaribePdfVisionService)->movimientosValidados($this->jsonBase());

        $this->assertCount(2, $movs);
        $this->assertSame('2026-11-03', $movs[0]['fecha']);
        $this->assertSame('31014823014', $movs[0]['referencia']);
        $this->assertSame('abono', $movs[0]['tipo']);
        $this->assertEqualsWithDelta(500.0, $movs[0]['monto'], 0.001);
        $this->assertSame('TRANSFERENCIA INMEDIATA RECIBIDA', $movs[0]['descripcion']);
        $this->assertSame('cargo', $movs[1]['tipo']);
        $this->assertEqualsWithDelta(1200.5, $movs[1]['monto'], 0.001);
    }

    public function test_convierte_montos_con_formato_venezolano(): void
    {
        $json = $this->jsonBase([
            'saldo_mes_anterior' => '5.444.279,10',
            'saldo_final' => '6.543.859,77',
            'movimientos' => [[
                'fecha' => '2026-11-03',
                'referencia' => '31014823014',
                'descripcion' => 'NC TRANSFERENCIA INMEDIATA RECIBIDA',
                'cargo' => '0,00',
                'abono' => '1.099.580,67',
                'saldo' => '6.543.859,77',
            ]],
        ]);

        $movs = (new BancaribePdfVisionService)->movimientosValidados($json);

        $this->assertEqualsWithDelta(1099580.67, $movs[0]['monto'], 0.001);
    }

    public function test_corrige_enviada_mal_puesta_en_columna_abono(): void
    {
        // El OCR dejó el monto en "abono" aunque el texto es ENVIADA; el tipo debe ser cargo.
        $json = [
            'saldo_mes_anterior' => '5.000,00',
            'saldo_final' => '6.200,00',
            'movimientos' => [[
                'fecha' => '2026-09-30',
                'referencia' => '4282888188186',
                'descripcion' => 'ND TRANSFERENCIA INMEDIATA ENVIADA',
                'cargo' => '0,00',
                'abono' => '1.200,00',
                'saldo' => '6.200,00',
            ]],
        ];

        $movs = (new BancaribePdfVisionService)->movimientosValidados($json);

        $this->assertCount(1, $movs);
        $this->assertSame('cargo', $movs[0]['tipo']);
        $this->assertSame('TRANSFERENCIA INMEDIATA ENVIADA', $movs[0]['descripcion']);
        $this->assertEqualsWithDelta(1200.0, $movs[0]['monto'], 0.001);
    }

    public function test_rechaza_fila_cuyo_saldo_no_cuadra(): void
    {
        $json = $this->jsonBase();
        $json['movimientos'][1]['saldo'] = '300,50';
        $json['saldo_final'] = '300,50';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fila 2');

        (new BancaribePdfVisionService)->movimientosValidados($json);
    }

    public function test_rechaza_si_el_ultimo_saldo_no_coincide_con_el_saldo_final(): void
    {
        // Una fila faltante rompe la cadena o deja el saldo final distinto.
        $json = $this->jsonBase(['saldo_final' => '1.525.381,54']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('saldo final');

        (new BancaribePdfVisionService)->movimientosValidados($json);
    }

    public function test_rechaza_fila_con_cargo_y_abono_a_la_vez(): void
    {
        $json = $this->jsonBase();
        $json['movimientos'][0]['cargo'] = '10,00';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cargo y abono');

        (new BancaribePdfVisionService)->movimientosValidados($json);
    }

    public function test_sin_movimientos_lanza_error_claro(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No se detectaron movimientos');

        (new BancaribePdfVisionService)->movimientosValidados($this->jsonBase(['movimientos' => []]));
    }

    public function test_parser_usa_ia_cuando_el_pdf_no_tiene_texto(): void
    {
        $extractor = new class extends PdfTextExtractor
        {
            public function texto(string $path): string
            {
                return '';
            }
        };

        $vision = new class extends BancaribePdfVisionService
        {
            public bool $llamado = false;

            public function extraer(string $path): array
            {
                $this->llamado = true;

                return [[
                    'fecha' => '2026-11-03',
                    'referencia' => 'R1',
                    'descripcion' => 'TEST',
                    'monto' => 10.0,
                    'tipo' => 'abono',
                ]];
            }
        };

        $parser = new BancaribePdfParser($extractor, $vision);
        $movs = $parser->parse(__FILE__);

        $this->assertTrue($vision->llamado);
        $this->assertCount(1, $movs);
        $this->assertSame('R1', $movs[0]['referencia']);
    }
}
