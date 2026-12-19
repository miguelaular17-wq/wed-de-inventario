<?php

namespace Tests\Unit\Nomina;

use App\Models\Cliente;
use App\Models\Nomina\NominaComisionAbono;
use App\Models\Nomina\NominaConfig;
use App\Models\Nomina\NominaEmpleado;
use App\Models\Nomina\NominaPeriodo;
use App\Models\Nomina\NominaSede;
use App\Services\Nomina\CommissionCalculationService;
use App\Services\Nomina\CommissionSettlementService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class CommissionCalculationServiceTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        NominaConfig::put('descuento_venta_pct', 0);
        NominaConfig::put('comision_supervisor_pct', 0.05);
        NominaConfig::put('comision_marketing_pct', 0.10);
        NominaConfig::put('comision_nunes_pct', 0.60);
        NominaConfig::put('comision_telefonia_pct', 0.20);
        NominaConfig::put('comision_telefonia_sin_hs_pct', 0.10);
        NominaConfig::put('comision_otros_pct', 1);
        NominaConfig::put('comision_servicio_tecnico_pct', 50);
        NominaConfig::put('retencion_comision_pct', 10);
        DB::table('nomina_grupos_comision')->insert([
            'grupo' => 'TELEFONIA',
            'categoria' => 'TELEFONIA',
            'categoria_normalizada' => 'TELEFONIA',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_ventas_propias_telefonia_al_cero_punto_veinte_y_resto_al_uno(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-001');
        $periodo = $this->periodo();
        $telefoniaId = DB::table('productos')->insertGetId([
            'codigo' => 'P-001',
            'nombre' => 'Teléfono',
            'categoria' => 'TELEFONIA',
            'subcategoria' => 'EQUIPOS',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otrosId = DB::table('productos')->insertGetId([
            'codigo' => 'P-002',
            'nombre' => 'Perfume',
            'categoria' => 'PERFUMERIA',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->venta('VEND-001', 1000, ['producto_id' => $telefoniaId]);
        $this->venta('VEND-001', 500, ['producto_id' => $otrosId]);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(2.0, $resultado['comision_telefonia']);
        $this->assertSame(5.0, $resultado['comision_otros']);
        $this->assertSame(7.0, $resultado['total']);
        $this->assertSame(1500.0, $resultado['base']);
    }

    public function test_calcular_sin_persistir_no_guarda_las_lineas(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-PREVIA');
        $periodo = $this->periodo();
        $this->venta('VEND-PREVIA', 1000);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado, false);

        $this->assertSame(10.0, $resultado['total']);
        $this->assertDatabaseCount('nomina_comision_registros', 0);

        $guardado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);
        $this->assertSame(10.0, $guardado['total']);
        $this->assertDatabaseCount('nomina_comision_registros', 1);
    }

    public function test_ventas_propias_sin_hs_excluye_telefonos_honor_y_samsung(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS_SIN_HS, 'VEND-HS');
        $periodo = $this->periodo();
        $otraMarcaId = DB::table('productos')->insertGetId([
            'codigo' => 'P-HS-1',
            'nombre' => 'Teléfono Xiaomi',
            'categoria' => 'TELEFONIA',
            'subcategoria' => 'XIAOMI',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $samsungId = DB::table('productos')->insertGetId([
            'codigo' => 'P-HS-2',
            'nombre' => 'Teléfono Samsung',
            'categoria' => 'TELEFONIA',
            'subcategoria' => 'SAMSUNG',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $honorId = DB::table('productos')->insertGetId([
            'codigo' => 'P-HS-3',
            'nombre' => 'Teléfono Honor',
            'categoria' => 'TELEFONIA',
            'subcategoria' => 'HONOR',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $forroId = DB::table('productos')->insertGetId([
            'codigo' => 'P-HS-4',
            'nombre' => 'Forro Samsung',
            'categoria' => 'FORROS',
            'subcategoria' => 'FORROS SAMSUNG',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $perfumeId = DB::table('productos')->insertGetId([
            'codigo' => 'P-HS-5',
            'nombre' => 'Perfume',
            'categoria' => 'PERFUMERIA',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->venta('VEND-HS', 1000, ['producto_id' => $otraMarcaId]); // 0.10% = 1
        $this->venta('VEND-HS', 2000, ['producto_id' => $samsungId]); // excluido
        $this->venta('VEND-HS', 1500, ['producto_id' => $honorId]); // excluido
        $this->venta('VEND-HS', 400, ['producto_id' => $forroId]); // resto 1% = 4
        $this->venta('VEND-HS', 300, ['producto_id' => $perfumeId]); // resto 1% = 3

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(1.0, $resultado['comision_telefonia']);
        $this->assertSame(7.0, $resultado['comision_otros']);
        $this->assertSame(8.0, $resultado['total']);
        $this->assertSame(1700.0, $resultado['base']);
        $this->assertSame(0.1, $resultado['pct_telefonia']);
        $this->assertSame(2000.0, $resultado['ventas_samsung_excluidas']);
        $this->assertSame(1500.0, $resultado['ventas_honor_excluidas']);
        $this->assertSame(3500.0, $resultado['ventas_honor_samsung_excluidas']);
        $this->assertSame('Ventas propias', NominaEmpleado::modosComision()[NominaEmpleado::COMISION_VENTAS_PROPIAS]);
        $this->assertSame('Propias sin HS', NominaEmpleado::modosComision()[NominaEmpleado::COMISION_VENTAS_PROPIAS_SIN_HS]);
        $this->assertStringContainsString('0,20%', NominaEmpleado::modosComisionDetalle()[NominaEmpleado::COMISION_VENTAS_PROPIAS]);
        $this->assertStringContainsString('0,10%', NominaEmpleado::modosComisionDetalle()[NominaEmpleado::COMISION_VENTAS_PROPIAS_SIN_HS]);
    }

    public function test_ignora_ventas_de_sede_excluida_de_comision(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-EXCL');
        NominaSede::query()->where('codigo', 'CENTRO')->update(['excluir_comision' => true]);
        $periodo = $this->periodo();
        $this->venta('VEND-EXCL', 1000);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(0.0, $resultado['total']);
        $this->assertSame(0.0, $resultado['base']);
        $this->assertDatabaseCount('nomina_comision_registros', 0);
    }

    public function test_supervisor_de_sede_cobra_cero_punto_cero_cinco_sobre_toda_la_tienda(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_SUPERVISOR_SEDE, 'SUP-001', true);
        $periodo = $this->periodo();
        $this->venta('SUP-001', 400);
        $this->documento('CENTRO', 400);
        $this->venta('OTRO-001', 600);
        $this->documento('CENTRO', 600);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(0.5, $resultado['total']);
        $this->assertSame(1000.0, $resultado['base']);
        $this->assertDatabaseCount('nomina_comision_registros', 1);
    }

    public function test_encargado_de_tienda_cobra_su_porcentaje_sobre_toda_la_tienda(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_ENCARGADO, 'ENC-001', true);
        $periodo = $this->periodo();
        $this->venta('ENC-001', 400);
        $this->documento('CENTRO', 400);
        $this->venta('OTRO-ENC', 600);
        $this->documento('CENTRO', 600);

        // Sin porcentaje configurado no paga nada.
        $sinConfigurar = app(CommissionCalculationService::class)->calcular($periodo, $empleado);
        $this->assertSame(1000.0, $sinConfigurar['base']);
        $this->assertSame(0.0, $sinConfigurar['total']);

        NominaConfig::put('comision_encargado_pct', 0.03);
        app(CommissionCalculationService::class)->limpiarPeriodo($periodo);
        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(1000.0, $resultado['base']);
        $this->assertSame(0.3, $resultado['total']);
        $this->assertContains(NominaEmpleado::COMISION_ENCARGADO, NominaEmpleado::modosComisionAgregadosSede());
    }

    public function test_supervisor_de_sede_usa_venta_neta_con_precio_neto(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_SUPERVISOR_SEDE, 'SUP-NETO', true);
        $periodo = $this->periodo();
        $this->venta('OTRO-001', 1000, ['precio_neto' => 800]);
        $this->documento('CENTRO', 800);
        $this->venta('OTRO-002', 500, ['precio_neto' => 400]);
        $this->documento('CENTRO', 400);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(1200.0, $resultado['base']);
        $this->assertSame(0.6, $resultado['total']);
    }

    public function test_supervisor_de_equipo_cobra_solo_ventas_de_subordinados(): void
    {
        $supervisor = $this->empleado(NominaEmpleado::COMISION_SUPERVISOR_EQUIPO, 'MKT-001', true);
        $vendedor = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-EQ');
        $vendedor->update(['supervisor_id' => $supervisor->id]);
        $periodo = $this->periodo();
        $this->venta('VEND-EQ', 2000);
        $this->venta('MKT-001', 5000);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $supervisor);

        $this->assertSame(2.0, $resultado['total']);
        $this->assertSame(2000.0, $resultado['base']);
    }

    public function test_digital_cobra_cero_punto_tres_sobre_ventas_de_trabajadores(): void
    {
        $digital = $this->empleado(NominaEmpleado::COMISION_DIGITAL, 'DIG-001', true);
        $vendedor = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-DIG');
        $vendedor->update(['supervisor_id' => $digital->id]);
        $periodo = $this->periodo();
        $this->venta('VEND-DIG', 1000);
        $this->venta('DIG-001', 5000);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $digital);

        $this->assertSame(1000.0, $resultado['base']);
        $this->assertSame(3.0, $resultado['total']);
    }

    public function test_pcp_cobra_cero_punto_cero_uno_cinco_sobre_tienda(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_PCP, 'PCP-001', true);
        $periodo = $this->periodo();
        $this->venta('PCP-001', 400);
        $this->documento('CENTRO', 400);
        $this->venta('OTRO-PCP', 600);
        $this->documento('CENTRO', 600);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(1000.0, $resultado['base']);
        $this->assertSame(0.15, $resultado['total']);
    }

    public function test_sambil_cobra_cero_punto_dos_sobre_tienda(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_SAMBIL, 'SAM-001', true);
        $periodo = $this->periodo();
        $this->venta('SAM-001', 400);
        $this->documento('CENTRO', 400);
        $this->venta('OTRO-SAM', 600);
        $this->documento('CENTRO', 600);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(1000.0, $resultado['base']);
        $this->assertSame(2.0, $resultado['total']);
    }

    public function test_sambil_sin_hs_excluye_honor_y_samsung_de_tienda_sambil(): void
    {
        NominaConfig::put('comision_sambil_sin_hs_pct', 0.20);
        $empleado = $this->empleado(NominaEmpleado::COMISION_SAMBIL_SIN_HS, 'SAM-HS');
        $periodo = $this->periodo();

        $xiaomiId = DB::table('productos')->insertGetId([
            'codigo' => 'P-XIA-SAM',
            'nombre' => 'Xiaomi',
            'categoria' => 'TELEFONIA',
            'subcategoria' => 'XIAOMI',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $samsungId = DB::table('productos')->insertGetId([
            'codigo' => 'P-SAM-SAM',
            'nombre' => 'Samsung',
            'categoria' => 'TELEFONIA',
            'subcategoria' => 'SAMSUNG',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $honorId = DB::table('productos')->insertGetId([
            'codigo' => 'P-HON-SAM',
            'nombre' => 'Honor',
            'categoria' => 'TELEFONIA',
            'subcategoria' => 'HONOR',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->venta('SAM-HS', 1000, ['sede' => 'SAMBIL', 'producto_id' => $xiaomiId]);
        $this->venta('SAM-HS', 2000, ['sede' => 'SAMBIL', 'producto_id' => $samsungId]);
        $this->venta('SAM-HS', 500, ['sede' => 'SAMBIL', 'producto_id' => $honorId]);
        $this->documento('SAMBIL', 3500);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(1000.0, $resultado['base']); // 3500 - 2000 - 500
        $this->assertSame(2.0, $resultado['total']);
        $this->assertSame(2000.0, $resultado['ventas_samsung_excluidas']);
        $this->assertSame(500.0, $resultado['ventas_honor_excluidas']);
    }

    public function test_tecnohouse_sin_hs_excluye_honor_y_samsung(): void
    {
        NominaConfig::put('comision_tecnohouse_sin_hs_pct', 0.20);
        $empleado = $this->empleado(NominaEmpleado::COMISION_TECNOHOUSE_SIN_HS, 'TH-HS');
        $periodo = $this->periodo();

        $otrosId = DB::table('productos')->insertGetId([
            'codigo' => 'P-ACC-TH',
            'nombre' => 'Accesorio',
            'categoria' => 'ACCESORIOS',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $samsungId = DB::table('productos')->insertGetId([
            'codigo' => 'P-SAM-TH',
            'nombre' => 'Samsung TH',
            'categoria' => 'TELEFONIA',
            'subcategoria' => 'SAMSUNG',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->venta('TH-HS', 800, ['sede' => 'TECNOHOUSE', 'producto_id' => $otrosId]);
        $this->venta('TH-HS', 1200, ['sede' => 'TECNOHOUSE', 'producto_id' => $samsungId]);
        $this->documento('TECNOHOUSE', 2000);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(800.0, $resultado['base']);
        $this->assertSame(1.6, $resultado['total']);
        $this->assertSame(1200.0, $resultado['ventas_samsung_excluidas']);
    }

    public function test_colaborador_cobra_cero_punto_veinticinco_sobre_cinco_tiendas(): void
    {
        NominaConfig::put('comision_colaborador_pct', 0.25);
        $empleado = $this->empleado(NominaEmpleado::COMISION_COLABORADOR, 'COLAB-001');
        $periodo = $this->periodo();

        // Incluidas: Sambil, Doral, Zamora, Centro, Virtudes
        $this->documento('SAMBIL', 1000);
        $this->documento('DORAL', 2000);
        $this->documento('ZAMORA', 500);
        $this->documento('CENTRO', 1500);
        $this->documento('VIRTUDES', 1000);
        // Excluidas del cálculo
        $this->documento('NUNES', 9000);
        $this->documento('JRZ', 8000);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(6000.0, $resultado['base']);
        $this->assertSame(15.0, $resultado['total']); // 6000 * 0.25%
    }

    public function test_ventas_propias_usan_precio_neto_cuando_existe(): void
    {
        NominaConfig::put('descuento_venta_pct', 20);
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-NETO');
        $periodo = $this->periodo();
        $this->venta('VEND-NETO', 1000, ['precio_neto' => 910.25]);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(910.25, $resultado['base']);
        $this->assertSame(9.1, $resultado['total']);
    }

    public function test_ventas_propias_ajustan_a_ventas_documentos_cuando_difiere_de_lineas(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-DOC');
        $periodo = $this->periodo();
        $otrosId = DB::table('productos')->insertGetId([
            'codigo' => 'P-DOC',
            'nombre' => 'Accesorio',
            'categoria' => 'PERFUMERIA',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->venta('VEND-DOC', 100, [
            'producto_id' => $otrosId,
            'precio_neto' => 80,
            'numero_documento' => 'DOC-1',
        ]);
        $this->documento('CENTRO', 95, 'FAC', 'VEND-DOC', 'DOC-1');

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(95.0, $resultado['base']);
        $this->assertSame(0.95, $resultado['total']);
    }

    public function test_comision_nunes_cobra_sobre_venta_neta_total_de_la_sede(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_NUNES, 'NUNES-001');
        $periodo = $this->periodo();
        $this->venta('OTRO-001', 1000, ['sede' => 'NUNES']);
        $this->documento('NUNES', 1000);
        $this->venta('OTRO-002', 500, ['sede' => 'CENTRO']);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(1000.0, $resultado['base']);
        $this->assertSame(6.0, $resultado['total']);
    }

    public function test_ventas_4pct_cobra_cuatro_por_ciento_sobre_venta_neta_propia(): void
    {
        NominaConfig::put('comision_ventas_4_pct', 4.0);
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_4PCT, 'VEND-4PCT');
        $periodo = $this->periodo();
        $this->venta('VEND-4PCT', 250, ['sede' => 'BOLIVAR']);
        $this->venta('VEND-4PCT', 750, ['sede' => 'BOLIVAR']);
        $this->venta('OTRO-X', 999, ['sede' => 'BOLIVAR']);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(1000.0, $resultado['base']);
        $this->assertSame(40.0, $resultado['total']);
        $this->assertSame('4% sobre venta', NominaEmpleado::modosComision()[NominaEmpleado::COMISION_VENTAS_4PCT]);
        $this->assertStringContainsString('4%', NominaEmpleado::modosComisionDetalle()[NominaEmpleado::COMISION_VENTAS_4PCT]);
    }

    public function test_movistar_excluye_facturas_de_servicio_tecnico(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_MOVISTAR, 'MOV-001');
        $periodo = $this->periodo();
        $otrosId = DB::table('productos')->insertGetId([
            'codigo' => 'P-MOV',
            'nombre' => 'Accesorio',
            'categoria' => 'PERFUMERIA',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->venta('MOV-001', 200, ['producto_id' => $otrosId, 'numero_documento' => 'MOV-1', 'sede' => 'MOVISTAR']);
        $this->venta('MOV-001', 300, ['nombre_producto' => 'SERVICIO TECNICO', 'numero_documento' => 'ST-1', 'sede' => 'VIRTUDES']);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(200.0, $resultado['base']);
        $this->assertSame(2.0, $resultado['total']);
        $this->assertSame(1, $resultado['lineas']);
    }

    public function test_movistar_excluye_st_de_cualquier_sede(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_MOVISTAR, 'MOV-002');
        $periodo = $this->periodo();
        $this->venta('MOV-002', 200, ['numero_documento' => 'VEN-1', 'sede' => 'DORAL']);
        $this->venta('MOV-002', 300, ['nombre_producto' => 'SERVICIO TECNICO', 'numero_documento' => 'ST-DORAL', 'sede' => 'DORAL']);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(200.0, $resultado['base']);
    }

    public function test_servicio_tecnico_resta_egresos_058_en_usd_del_mismo_periodo(): void
    {
        NominaConfig::put('descuento_venta_pct', 20);
        $empleado = $this->empleado(NominaEmpleado::COMISION_SERVICIO_TECNICO, 'TEC-001', false, true);
        $periodo = $this->periodo();
        $this->venta('TEC-001', 1000, ['nombre_producto' => 'SERVICIO TECNICO', 'sede' => 'VIRTUDES']);
        DB::table('flujo_cajas')->insert([
            'fecha' => '2026-08-10',
            'tipo' => 'egreso',
            'tipo_gasto' => '058 - SERVICIO TECNICO (GARANTIAS)',
            'nomina_empleado_id' => $empleado->id,
            'monto_usd' => 300,
            'monto_bs' => 0,
            'tasa_cambio' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(800.0, $resultado['ventas_st']);
        $this->assertSame(500.0, $resultado['base_st']);
        $this->assertSame(300.0, $resultado['gastos']);
        $this->assertSame(250.0, $resultado['total']);
    }

    public function test_servicio_tecnico_puede_excluir_algunos_egresos_058(): void
    {
        NominaConfig::put('descuento_venta_pct', 0);
        $empleado = $this->empleado(NominaEmpleado::COMISION_SERVICIO_TECNICO, 'TEC-EXC', false, true);
        $periodo = $this->periodo();
        $this->venta('TEC-EXC', 1000, ['nombre_producto' => 'SERVICIO TECNICO', 'sede' => 'VIRTUDES']);
        $incluido = DB::table('flujo_cajas')->insertGetId([
            'fecha' => '2026-08-10',
            'tipo' => 'egreso',
            'tipo_gasto' => '058 - SERVICIO TECNICO (GARANTIAS)',
            'nomina_empleado_id' => $empleado->id,
            'monto_usd' => 200,
            'monto_bs' => 0,
            'tasa_cambio' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $excluido = DB::table('flujo_cajas')->insertGetId([
            'fecha' => '2026-08-11',
            'tipo' => 'egreso',
            'tipo_gasto' => '058 - SERVICIO TECNICO (GARANTIAS)',
            'nomina_empleado_id' => $empleado->id,
            'monto_usd' => 150,
            'monto_bs' => 0,
            'tasa_cambio' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('nomina_st_egreso_exclusiones')->insert([
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleado->id,
            'flujo_caja_id' => $excluido,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(1000.0, $resultado['ventas_st']);
        $this->assertSame(200.0, $resultado['gastos']);
        $this->assertSame(800.0, $resultado['base_st']);
        $this->assertSame(400.0, $resultado['comision_st']);
        $this->assertNotSame($incluido, $excluido);
    }

    public function test_servicio_tecnico_aplica_058_solo_a_st_y_el_resto_como_vendedor(): void
    {
        NominaConfig::put('descuento_venta_pct', 0);
        $empleado = $this->empleado(NominaEmpleado::COMISION_SERVICIO_TECNICO, 'TEC-MIX', false, true);
        $periodo = $this->periodo();
        $otrosId = DB::table('productos')->insertGetId([
            'codigo' => 'P-MORRAL',
            'nombre' => 'Morral',
            'categoria' => 'PERFUMERIA',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->venta('TEC-MIX', 304, ['nombre_producto' => 'SERVICIO TECNICO', 'precio_neto' => 304, 'sede' => 'MOVISTAR']);
        $this->venta('TEC-MIX', 49.76, [
            'producto_id' => $otrosId,
            'nombre_producto' => 'MORRAL 2EN1 NINA',
        ]);
        DB::table('flujo_cajas')->insert([
            'fecha' => '2026-08-10',
            'tipo' => 'egreso',
            'tipo_gasto' => '058 - SERVICIO TECNICO (GARANTIAS)',
            'nomina_empleado_id' => $empleado->id,
            'monto_usd' => 58.39,
            'monto_bs' => 0,
            'tasa_cambio' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(304.0, $resultado['ventas_st']);
        $this->assertSame(58.39, $resultado['gastos']);
        $this->assertSame(245.61, $resultado['base_st']);
        $this->assertSame(122.81, $resultado['comision_st']);
        $this->assertSame(49.76, $resultado['base_otros']);
        $this->assertSame(0.5, $resultado['comision_otros']);
        $this->assertSame(123.31, $resultado['total']);
    }

    public function test_servicio_tecnico_cuenta_facturas_st_aunque_no_sean_de_virtudes(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_SERVICIO_TECNICO, 'TEC-DORAL', tecnico: true);
        $periodo = $this->periodo();
        $this->venta('TEC-DORAL', 400, ['nombre_producto' => 'SERVICIO TECNICO', 'sede' => 'DORAL']);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertSame(400.0, $resultado['ventas_st']);
        $this->assertSame(200.0, $resultado['comision_st']);
    }

    public function test_recalculo_vuelve_a_aplicar_abonos_de_la_quincena(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-ABO');
        $periodo = $this->periodo();
        $this->venta('VEND-ABO', 1000);
        $abono = NominaComisionAbono::create([
            'empleado_id' => $empleado->id,
            'fecha' => '2026-08-18',
            'monto' => 20,
            'estado' => 'PENDIENTE',
        ]);

        $calculo = app(CommissionCalculationService::class)->calcular($periodo, $empleado);
        $liq = app(CommissionSettlementService::class)->liquidar($periodo, $empleado, $calculo);
        $this->assertSame(20.0, (float) $liq->abonos);

        app(CommissionSettlementService::class)->limpiarPeriodo($periodo);
        $liq2 = app(CommissionSettlementService::class)->liquidar($periodo, $empleado, $calculo);

        $this->assertSame(20.0, (float) $liq2->abonos);
        $this->assertSame('APLICADO', $abono->fresh()->estado);
        $this->assertSame($periodo->id, $abono->fresh()->periodo_id);
    }

    public function test_liquidacion_suma_abono_aplica_retencion_y_no_usa_neto(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-LIQ');
        $periodo = $this->periodo();
        $this->venta('VEND-LIQ', 1000);
        NominaComisionAbono::create([
            'empleado_id' => $empleado->id,
            'fecha' => '2026-08-10',
            'monto' => 20,
            'estado' => 'PENDIENTE',
        ]);

        $calculo = app(CommissionCalculationService::class)->calcular($periodo, $empleado);
        $liq = app(CommissionSettlementService::class)->liquidar($periodo, $empleado, $calculo, 5);

        $this->assertSame(10.0, (float) $liq->comision_total);
        $this->assertSame(20.0, (float) $liq->abonos);
        $this->assertSame(3.0, (float) $liq->retencion);
        $this->assertSame(5.0, (float) $liq->prestamos);
        $this->assertSame(22.0, (float) $liq->total_pagar);
    }

    public function test_empleado_exento_no_aplica_retencion(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-EXENTO');
        $empleado->exento_retencion_comision = true;
        $empleado->save();
        $periodo = $this->periodo();
        $this->venta('VEND-EXENTO', 1000);
        NominaComisionAbono::create([
            'empleado_id' => $empleado->id,
            'fecha' => '2026-08-10',
            'monto' => 20,
            'estado' => 'PENDIENTE',
        ]);

        $calculo = app(CommissionCalculationService::class)->calcular($periodo, $empleado);
        $liq = app(CommissionSettlementService::class)->liquidar($periodo, $empleado, $calculo, 5);

        $this->assertSame(10.0, (float) $liq->comision_total);
        $this->assertSame(20.0, (float) $liq->abonos);
        $this->assertSame(0.0, (float) $liq->retencion);
        $this->assertSame(0.0, (float) $liq->retencion_pct);
        $this->assertSame(5.0, (float) $liq->prestamos);
        $this->assertSame(25.0, (float) $liq->total_pagar);
    }

    public function test_servicio_tecnico_liquida_sin_retencion(): void
    {
        NominaConfig::put('descuento_venta_pct', 0);
        $empleado = $this->empleado(NominaEmpleado::COMISION_SERVICIO_TECNICO, 'TEC-RET', false, true);
        $periodo = $this->periodo();
        $this->venta('TEC-RET', 200, ['nombre_producto' => 'SERVICIO TECNICO', 'sede' => 'VIRTUDES']);

        $calculo = app(CommissionCalculationService::class)->calcular($periodo, $empleado);
        $liq = app(CommissionSettlementService::class)->liquidar($periodo, $empleado, $calculo);

        $this->assertSame(100.0, (float) $liq->comision_total);
        $this->assertSame(0.0, (float) $liq->retencion);
        $this->assertSame(100.0, (float) $liq->total_pagar);
    }

    public function test_servicio_tecnico_no_infla_venta_neta_con_factura_mixta_st_y_producto(): void
    {
        NominaConfig::put('descuento_venta_pct', 0);
        $empleado = $this->empleado(NominaEmpleado::COMISION_SERVICIO_TECNICO, 'TEC-MIX-DOC', false, true);
        $periodo = $this->periodo();
        $otrosId = DB::table('productos')->insertGetId([
            'codigo' => 'P-PANT',
            'nombre' => 'Pantalla',
            'categoria' => 'PERFUMERIA',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $telId = DB::table('productos')->insertGetId([
            'codigo' => 'P-TEL',
            'nombre' => 'Linea',
            'categoria' => 'TELEFONIA',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Misma factura: ST 22 + pantalla 23.33 → ST solo 22; pantalla a otros.
        $this->venta('TEC-MIX-DOC', 22, [
            'nombre_producto' => 'SERVICIO TECNICO',
            'numero_documento' => '1913',
            'sede' => 'MOVISTAR',
            'precio_neto' => 22,
        ]);
        $this->venta('TEC-MIX-DOC', 23.33, [
            'producto_id' => $otrosId,
            'nombre_producto' => 'PANTALLA COMPLETA',
            'numero_documento' => '1913',
            'sede' => 'MOVISTAR',
            'precio_neto' => 23.33,
        ]);
        $this->documento('MOVISTAR', 45.33, 'FAC', 'TEC-MIX-DOC', '1913');

        $this->venta('TEC-MIX-DOC', 50.12, [
            'producto_id' => $telId,
            'nombre_producto' => 'LINEA MOVISTAR',
            'numero_documento' => '1907',
            'sede' => 'MOVISTAR',
            'precio_neto' => 50.12,
        ]);
        $this->documento('MOVISTAR', 50.12, 'FAC', 'TEC-MIX-DOC', '1907');

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertEqualsWithDelta(22.0, $resultado['ventas_st'], 0.02);
        $this->assertEqualsWithDelta(23.33, $resultado['base_otros'], 0.02);
        $this->assertEqualsWithDelta(50.12, $resultado['base_telefonia'], 0.02);
    }

    public function test_movistar_excluye_solo_lineas_de_servicio_tecnico(): void
    {
        $empleado = $this->empleado(NominaEmpleado::COMISION_MOVISTAR, 'MOV-MIX');
        $periodo = $this->periodo();
        $otrosId = DB::table('productos')->insertGetId([
            'codigo' => 'P-PANT-M',
            'nombre' => 'Pantalla',
            'categoria' => 'PERFUMERIA',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->venta('MOV-MIX', 22, [
            'nombre_producto' => 'SERVICIO TECNICO',
            'numero_documento' => 'MIX-1',
            'sede' => 'MOVISTAR',
        ]);
        $this->venta('MOV-MIX', 23.33, [
            'producto_id' => $otrosId,
            'nombre_producto' => 'PANTALLA',
            'numero_documento' => 'MIX-1',
            'sede' => 'MOVISTAR',
        ]);
        $this->venta('MOV-MIX', 100, [
            'producto_id' => $otrosId,
            'nombre_producto' => 'ACCESORIO',
            'numero_documento' => 'VEN-2',
            'sede' => 'MOVISTAR',
        ]);

        $resultado = app(CommissionCalculationService::class)->calcular($periodo, $empleado);

        $this->assertEqualsWithDelta(123.33, $resultado['base'], 0.02);
    }

    public function test_servicio_tecnico_retiene_solo_sobre_otros_productos(): void
    {
        NominaConfig::put('descuento_venta_pct', 0);
        $empleado = $this->empleado(NominaEmpleado::COMISION_SERVICIO_TECNICO, 'TEC-MIX-RET', false, true);
        $periodo = $this->periodo();
        $otrosId = DB::table('productos')->insertGetId([
            'codigo' => 'P-OTRO-RET',
            'nombre' => 'Otro',
            'categoria' => 'PERFUMERIA',
            'subcategoria' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->venta('TEC-MIX-RET', 200, ['nombre_producto' => 'SERVICIO TECNICO', 'sede' => 'VIRTUDES']);
        $this->venta('TEC-MIX-RET', 100, [
            'producto_id' => $otrosId,
            'nombre_producto' => 'PRODUCTO OTRO',
        ]);

        $calculo = app(CommissionCalculationService::class)->calcular($periodo, $empleado);
        $liq = app(CommissionSettlementService::class)->liquidar($periodo, $empleado, $calculo);

        // ST 50% de 200 = 100; otros 1% de 100 = 1; reten 10% solo sobre 1.
        $this->assertSame(101.0, (float) $liq->comision_total);
        $this->assertSame(1.0, (float) $liq->comision_otros + (float) $liq->comision_telefonia);
        $this->assertSame(0.1, (float) $liq->retencion);
        $this->assertSame(0.1, $liq->retencionOtrosProductos());
        $this->assertSame(100.9, (float) $liq->total_pagar);
    }

    public function test_no_liquida_comision_a_inactivos_ni_sin_comision(): void
    {
        $sinComision = $this->empleado(NominaEmpleado::COMISION_NINGUNA, 'SIN-001');
        $inactivo = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'INA-001');
        $inactivo->update(['estado' => 'INACTIVO']);
        $activo = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'ACT-001');
        $periodo = $this->periodo();
        $this->venta('SIN-001', 900);
        $this->venta('INA-001', 800);
        $this->venta('ACT-001', 700);

        app(\App\Services\Nomina\PayrollPeriodService::class)->calcular($periodo);

        $this->assertDatabaseHas('nomina_registros', ['empleado_id' => $sinComision->id, 'periodo_id' => $periodo->id]);
        $this->assertDatabaseMissing('nomina_registros', ['empleado_id' => $inactivo->id, 'periodo_id' => $periodo->id]);
        $this->assertDatabaseMissing('nomina_liquidaciones_comision', ['empleado_id' => $sinComision->id, 'periodo_id' => $periodo->id]);
        $this->assertDatabaseMissing('nomina_liquidaciones_comision', ['empleado_id' => $inactivo->id, 'periodo_id' => $periodo->id]);
        $this->assertDatabaseHas('nomina_liquidaciones_comision', ['empleado_id' => $activo->id, 'periodo_id' => $periodo->id]);
        $this->assertSame(700.0, (float) \App\Models\Nomina\NominaLiquidacionComision::query()->where('empleado_id', $activo->id)->value('base_total'));
    }

    public function test_al_liquidar_aplica_bono_automatico_por_productos_meta(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('meta_quincena_productos')) {
            (require database_path('migrations/2026_09_03_120000_create_meta_quincena_productos_table.php'))->up();
        }
        if (! \Illuminate\Support\Facades\Schema::hasColumn('meta_quincena_productos', 'valor_unitario')) {
            (require database_path('migrations/2026_11_19_160000_add_valor_unitario_to_meta_quincena_productos_table.php'))->up();
        }

        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'VEND-META');
        $periodo = $this->periodo();
        $productoId = DB::table('productos')->insertGetId([
            'codigo' => 'META-1',
            'nombre' => 'Producto meta',
            'categoria' => 'PERFUMERIA',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \App\Models\MetaQuincenaProducto::create([
            'producto_id' => $productoId,
            'sede' => 'CENTRO',
            'quincena_inicio' => '2026-08-01',
            'quincena_fin' => '2026-08-15',
            'cantidad_inicial' => 4,
            'valor_unitario' => 2.5,
            'responsable_empleado_id' => $empleado->id,
        ]);
        DB::table('ventas_detalle')->insert([
            'sede' => 'CENTRO',
            'tipo_documento' => 'FAC',
            'numero_documento' => 'M-100',
            'fecha' => '2026-08-10',
            'producto_id' => $productoId,
            'cantidad' => 3,
            'precio_venta' => 10,
            'costo_unitario' => 0,
            'ganancia' => 30,
            'vendedor' => 'OTRO',
            'anulado' => false,
        ]);
        $this->venta('VEND-META', 1000);

        $calculo = app(CommissionCalculationService::class)->calcular($periodo, $empleado);
        $liq = app(CommissionSettlementService::class)->liquidar($periodo, $empleado, $calculo);

        // 3 u. × $2.50 = $7.50 bono meta automático
        $this->assertSame(7.5, (float) $liq->abonos);
        $this->assertSame(7.5, $liq->bonoProductosMeta());
        $this->assertSame(0.0, $liq->bonoManual());
        $this->assertSame(7.5, (float) ($liq->snapshot['bono_productos_meta'] ?? 0));
    }

    public function test_txt_de_comisiones_es_por_empresa(): void
    {
        $empresa = \App\Models\Nomina\NominaEmpresa::create([
            'codigo' => 'EMP1',
            'nombre' => 'Empresa 1',
            'estado' => 'ACTIVO',
        ]);
        $empleado = $this->empleado(NominaEmpleado::COMISION_VENTAS_PROPIAS, 'TXT-001');
        $empleado->update(['empresa_id' => $empresa->id]);
        $periodo = $this->periodo();
        $this->venta('TXT-001', 1000);
        app(\App\Services\Nomina\PayrollPeriodService::class)->calcular($periodo);

        $bank = app(\App\Services\Nomina\PayrollBankFileService::class);
        $txt = $bank->generarComisiones($periodo, $empresa, 100, '2026-08-18');

        $this->assertStringContainsString('V', $txt);
        $this->assertSame('comision_EMP1_'.$periodo->id.'_20260818.txt', $bank->nombreArchivoComisiones($periodo, $empresa, '2026-08-18'));
        $resumen = $bank->resumenComisionesPorEmpresa($periodo->load('liquidacionesComision.empleado.empresa'));
        $this->assertSame(1, $resumen->count());
        $this->assertSame('EMP1', $resumen->first()->empresa->codigo);
    }

    private function empleado(string $modo, string $codigo, bool $supervisor = false, bool $tecnico = false): NominaEmpleado
    {
        $sede = NominaSede::query()->firstOrCreate(
            ['codigo' => 'CENTRO'],
            ['nombre' => 'Centro', 'tipo' => 'SEDE', 'estado' => 'ACTIVO', 'excluir_comision' => false]
        );
        $cliente = Cliente::create([
            'cedula' => 'V-'.uniqid(),
            'nombre' => 'Empleado '.uniqid(),
        ]);

        return NominaEmpleado::create([
            'cliente_id' => $cliente->id,
            'sede_id' => $sede->id,
            'sede' => $sede->codigo,
            'estado' => 'ACTIVO',
            'salario_base' => 0,
            'tipo_salario' => 'SOLO_COMISION',
            'codigo_vendedor' => $codigo,
            'modo_comision' => $modo,
            'es_supervisor' => $supervisor,
            'es_servicio_tecnico' => $tecnico,
        ])->load('sedeCatalogo');
    }

    private function periodo(): NominaPeriodo
    {
        return NominaPeriodo::create([
            'fecha_inicio' => '2026-08-01',
            'fecha_fin' => '2026-08-15',
            'fecha_pago_comision' => '2026-08-18',
            'etiqueta' => '01/08/2026 al 15/08/2026',
            'estado' => NominaPeriodo::ABIERTO,
        ]);
    }

    private function venta(string $vendedor, float $monto, array $extra = []): int
    {
        return DB::table('ventas_detalle')->insertGetId($extra + [
            'sede' => 'CENTRO',
            'tipo_documento' => 'FAC',
            'numero_documento' => (string) random_int(10000, 99999),
            'fecha' => '2026-08-10',
            'cantidad' => 1,
            'precio_venta' => $monto,
            'costo_unitario' => 0,
            'ganancia' => $monto,
            'vendedor' => $vendedor,
            'anulado' => false,
        ]);
    }

    private function documento(string $sede, float $monto, string $tipo = 'FAC', ?string $vendedor = null, ?string $numero = null): void
    {
        DB::table('ventas_documentos')->insert([
            'sede' => $sede,
            'tipo_documento' => $tipo,
            'numero_documento' => $numero ?? (string) random_int(10000, 99999),
            'fecha' => '2026-08-10',
            'estado' => 'registrado',
            'total_neto_bs' => 0,
            'total_neto_usd' => $monto,
            'vendedor' => $vendedor,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
