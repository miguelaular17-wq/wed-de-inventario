<?php

namespace Tests\Unit;

use App\Services\VentasPagosClones;
use PHPUnit\Framework\TestCase;

class VentasPagosClonesTest extends TestCase
{
    public function test_detecta_cobro_clon_y_conserva_el_id_menor(): void
    {
        $svc = new VentasPagosClones;
        $pagos = [
            ['id' => 10, 'sede' => 'VIRTUDES', 'numero_documento' => '150603', 'codigo_metodo' => 'TDD', 'monto_usd' => 15.70, 'referencia' => '0016', 'relacion_pago' => 1],
            ['id' => 11, 'sede' => 'VIRTUDES', 'numero_documento' => '150603', 'codigo_metodo' => 'TDD', 'monto_usd' => 15.70, 'referencia' => '0016', 'relacion_pago' => 1],
            ['id' => 12, 'sede' => 'VIRTUDES', 'numero_documento' => '150605', 'codigo_metodo' => 'TDD', 'monto_usd' => 26.69, 'referencia' => 'DEVOLUCION', 'relacion_pago' => 1],
            ['id' => 13, 'sede' => 'VIRTUDES', 'numero_documento' => '150605', 'codigo_metodo' => 'TDD', 'monto_usd' => 0.77, 'referencia' => '3799', 'relacion_pago' => 2],
        ];

        $this->assertSame([11], $svc->idsClon($pagos));
    }
}
