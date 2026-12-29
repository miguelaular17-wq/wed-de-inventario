<?php

namespace Tests\Unit;

use App\Services\VentasCalculator;
use App\Services\VentasFilterService;
use Tests\TestCase;

class VentasCompararSedeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['inventario.tiempo_venta_sede' => 15]);
        config(['inventario.tiempo_pronostico_default' => 15]);
        config(['inventario.minimo_sugerido_ventas' => 3]);
        config(['inventario.sede_central' => 'JRZ']);
        config(['inventario.sedes_stock' => ['JRZ', 'DORAL', 'VIRTUDES', 'ZAMORA']]);
        config(['inventario.display' => [
            'JRZ' => 'JRZ',
            'DORAL' => 'DORAL',
            'VIRTUDES' => 'Virtudes',
            'ZAMORA' => 'Zamora',
        ]]);
    }

    public function test_compara_con_otra_sede_y_solo_pide_el_excedente(): void
    {
        $row = $this->producto([
            'existencia' => 0,
            'ventas_60d' => 20,
            'stocks' => ['DORAL' => 8, 'JRZ' => 0],
            'ventas_internas' => ['DORAL' => 3],
        ]);

        // Necesidad local: (20/60)*15 = 5. DORAL reserva (3/15)*15 = 3 y puede ceder 5.
        $this->assertTrue(VentasFilterService::esCompararSede($row, 'DORAL', 15));
        $this->assertSame(5, VentasFilterService::cantidadComparar($row, 'DORAL', 15));

        $result = (new VentasCalculator)->calcular(collect([$row]), 'VIRTUDES', 15, true, 'DORAL');

        $this->assertCount(1, $result);
        $this->assertSame(5, $result->first()['sugerido']);
        $this->assertSame('DORAL', $result->first()['opc']);
    }

    public function test_no_aparece_si_la_otra_sede_necesita_todo_su_stock(): void
    {
        $row = $this->producto([
            'existencia' => 0,
            'ventas_60d' => 20,
            'stocks' => ['DORAL' => 4],
            'ventas_internas' => ['DORAL' => 6],
        ]);

        $this->assertSame(0, VentasFilterService::excedenteSede($row, 'DORAL', 15));
        $this->assertFalse(VentasFilterService::esCompararSede($row, 'DORAL', 15));

        $result = (new VentasCalculator)->calcular(collect([$row]), 'VIRTUDES', 15, true, 'DORAL');
        $this->assertCount(0, $result);
    }

    public function test_si_el_excedente_no_alcanza_pide_solo_lo_disponible(): void
    {
        $row = $this->producto([
            'existencia' => 0,
            'ventas_60d' => 40,
            'stocks' => ['ZAMORA' => 3],
            'ventas_internas' => ['ZAMORA' => 0],
        ]);

        $result = (new VentasCalculator)->calcular(collect([$row]), 'VIRTUDES', 15, true, 'ZAMORA');

        $this->assertCount(1, $result);
        $this->assertSame(3, $result->first()['sugerido']);
        $this->assertSame(10, $result->first()['sugerido_nec']);
        $this->assertSame('req_parcial', $result->first()['req_tag']);
    }

    public function test_la_accion_vieja_de_deposito_sigue_resolviendo_jrz(): void
    {
        $this->assertTrue(VentasFilterService::esAccionComparar('COMPARAR CON DEPOSITO'));
        $this->assertSame('JRZ', VentasFilterService::sedeCompararDefault('VIRTUDES'));
        $this->assertNull(VentasFilterService::sedeCompararValida('VIRTUDES', 'VIRTUDES'));
        $this->assertContains('COMPARAR CON SEDE', (new VentasFilterService)->accionesCombo());
    }

    /** @param  array<string, mixed>  $extra */
    private function producto(array $extra): array
    {
        $stocks = array_merge([
            'JRZ' => 0,
            'DORAL' => 0,
            'VIRTUDES' => 0,
            'ZAMORA' => 0,
        ], $extra['stocks'] ?? []);
        $ventas = array_merge([
            'JRZ' => 0,
            'DORAL' => 0,
            'VIRTUDES' => 0,
            'ZAMORA' => 0,
        ], $extra['ventas_internas'] ?? []);

        return [
            'cod_centro' => 'PROD1',
            'producto' => 'Producto',
            'categoria' => 'CAT',
            'subcategoria' => 'SUB',
            'existencia' => $extra['existencia'] ?? 0,
            'venta' => 1,
            'ventas_60d' => $extra['ventas_60d'] ?? 12,
            'stocks' => $stocks,
            'ventas_internas' => $ventas,
            'ventas_internas_15d' => $ventas,
        ];
    }
}
