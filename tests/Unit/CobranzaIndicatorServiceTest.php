<?php

namespace Tests\Unit;

use App\Services\CobranzaIndicatorService;
use Tests\TestCase;

class CobranzaIndicatorServiceTest extends TestCase
{
    public function test_cuenta_clientes_unicos_y_no_facturas(): void
    {
        $registros = collect([
            (object) [
                'id' => 1,
                'sede_nombre' => 'DORAL',
                'codigo_cliente' => 'C-001',
                'id_documento' => 'FAC-1',
                'saldo' => 100,
                'estatus' => 'MOROSO',
            ],
            (object) [
                'id' => 2,
                'sede_nombre' => 'DORAL',
                'codigo_cliente' => 'C-001',
                'id_documento' => 'FAC-2',
                'saldo' => 50,
                'estatus' => 'CRITICO',
            ],
            (object) [
                'id' => 3,
                'sede_nombre' => 'DORAL',
                'codigo_cliente' => 'C-002',
                'id_documento' => 'FAC-3',
                'saldo' => 25,
                'estatus' => 'RECIENTE',
            ],
        ]);

        $resultado = (new CobranzaIndicatorService())->calcular($registros);
        $porEstatus = collect($resultado['por_estatus'])->keyBy('estatus');

        $this->assertSame(2, $resultado['total_clientes']);
        $this->assertSame(2, $resultado['por_sede'][0]->total_clientes);
        $this->assertSame(175.0, $resultado['total_saldo']);
        $this->assertSame(1, $porEstatus['CRITICO']->total_clientes);
        $this->assertSame(150.0, $porEstatus['CRITICO']->total_saldo);
        $this->assertSame(1, $porEstatus['RECIENTE']->total_clientes);
    }

    public function test_deuda_marcada_apartado_va_al_bucket_apartado(): void
    {
        $registros = collect([
            (object) [
                'id' => 1,
                'sede_nombre' => 'DORAL',
                'codigo_cliente' => 'C-001',
                'id_documento' => 'FAC-1',
                'saldo' => 100,
                'estatus' => 'CRITICO',
                'es_apartado' => true,
            ],
            (object) [
                'id' => 2,
                'sede_nombre' => 'DORAL',
                'codigo_cliente' => 'C-001',
                'id_documento' => 'FAC-2',
                'saldo' => 40,
                'estatus' => 'MOROSO',
                'es_apartado' => false,
            ],
        ]);

        $porEstatus = collect((new CobranzaIndicatorService())->calcular($registros)['por_estatus'])->keyBy('estatus');

        $this->assertSame(1, $porEstatus['APARTADO']->total_clientes);
        $this->assertSame(100.0, $porEstatus['APARTADO']->total_saldo);
        $this->assertSame(1, $porEstatus['MOROSO']->total_clientes);
        $this->assertSame(40.0, $porEstatus['MOROSO']->total_saldo);
        $this->assertSame(0, $porEstatus['CRITICO']->total_clientes);
    }

    public function test_no_cuenta_clientes_ni_saldos_ya_pagados(): void
    {
        $registros = collect([
            (object) [
                'id' => 1,
                'sede_nombre' => 'CENTRO',
                'codigo_cliente' => 'C-001',
                'id_documento' => 'FAC-1',
                'saldo' => 40,
                'estatus' => 'MOROSO',
            ],
            (object) [
                'id' => 2,
                'sede_nombre' => 'CENTRO',
                'codigo_cliente' => 'C-002',
                'id_documento' => 'FAC-2',
                'saldo' => 0,
                'estatus' => 'CRITICO',
            ],
            (object) [
                'id' => 3,
                'sede_nombre' => 'CENTRO',
                'codigo_cliente' => 'C-003',
                'id_documento' => 'FAC-3',
                'saldo' => -5,
                'estatus' => 'RECIENTE',
            ],
        ]);

        $resultado = (new CobranzaIndicatorService())->calcular($registros);

        $this->assertSame(1, $resultado['total_clientes']);
        $this->assertSame(1, $resultado['por_sede'][0]->total_clientes);
        $this->assertSame(40.0, $resultado['total_saldo']);
    }
}
