<?php

namespace Tests\Unit\Finanzas;

use App\Services\Finanzas\EstadoResultadosService;
use App\Services\GerencialDashboardService;
use App\Services\Nomina\PayrollSedeAreaTotals;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class EstadoResultadosProrrateoTest extends TestCase
{
    private function service(): EstadoResultadosService
    {
        return new EstadoResultadosService(
            Mockery::mock(GerencialDashboardService::class),
            Mockery::mock(PayrollSedeAreaTotals::class),
        );
    }

    private function invoke(object $svc, string $method, array $args): mixed
    {
        $ref = new ReflectionMethod($svc, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs($svc, $args);
    }

    public function test_prorratea_pool_de_areas_segun_porcentaje_de_ventas(): void
    {
        $svc = $this->service();
        $columnas = ['DORAL', 'JRZ'];
        $ventas = ['DORAL' => 70.0, 'JRZ' => 30.0, 'VIRTUDES' => 0.0];

        $mapa = $this->invoke($svc, 'prorratearPoolPorVentas', [100.0, $ventas, $columnas]);

        $this->assertEqualsWithDelta(70.0, $mapa['DORAL'], 0.01);
        $this->assertEqualsWithDelta(30.0, $mapa['JRZ'], 0.01);
        $this->assertEqualsWithDelta(100.0, $mapa['_TOTAL'], 0.01);
    }

    public function test_filtro_una_sede_solo_recibe_su_porcentaje_del_pool(): void
    {
        $svc = $this->service();
        // Vista filtrada solo JRZ: no debe llevarse el 100% del pool.
        $columnas = ['JRZ'];
        $ventas = ['DORAL' => 80.0, 'JRZ' => 20.0, 'CENTRO' => 0.0];

        $mapa = $this->invoke($svc, 'prorratearPoolPorVentas', [200.0, $ventas, $columnas]);

        $this->assertEqualsWithDelta(40.0, $mapa['JRZ'], 0.01);
        $this->assertEqualsWithDelta(40.0, $mapa['_TOTAL'], 0.01);
    }

    public function test_sin_ventas_reparte_en_partes_iguales_entre_sedes_del_peso(): void
    {
        $svc = $this->service();
        $columnas = ['DORAL', 'JRZ'];
        $ventas = ['DORAL' => 0.0, 'JRZ' => 0.0];

        $mapa = $this->invoke($svc, 'prorratearPoolPorVentas', [50.0, $ventas, $columnas]);

        $this->assertEqualsWithDelta(25.0, $mapa['DORAL'], 0.01);
        $this->assertEqualsWithDelta(25.0, $mapa['JRZ'], 0.01);
        $this->assertEqualsWithDelta(50.0, $mapa['_TOTAL'], 0.01);
    }

    public function test_deposito_cuenta_como_jrz(): void
    {
        $svc = $this->service();
        $this->assertSame('JRZ', $this->invoke($svc, 'normalizarSede', ['DEPÓSITO']));
        $this->assertSame('JRZ', $this->invoke($svc, 'normalizarSede', ['DEPOSITO']));
        $this->assertSame('JRZ', $this->invoke($svc, 'normalizarSede', ['Depósito']));
        $this->assertSame('ADMON', $this->invoke($svc, 'normalizarSede', ['ADMON']));
    }

    public function test_grupo_area_se_detecta_por_tipo_o_clave(): void
    {
        $svc = $this->service();
        $this->assertTrue($this->invoke($svc, 'grupoEsArea', [['tipo' => 'AREA', 'clave' => 'AREA|ADMINISTRACIÓN']]));
        $this->assertTrue($this->invoke($svc, 'grupoEsArea', [['tipo' => 'SEDE', 'clave' => 'AREA|CALL CENTER']]));
        $this->assertFalse($this->invoke($svc, 'grupoEsArea', [['tipo' => 'SEDE', 'clave' => 'SEDE|DORAL']]));
    }
}
