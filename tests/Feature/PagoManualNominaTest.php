<?php

namespace Tests\Feature;

use App\Models\Nomina\NominaPagoManual;
use App\Models\Nomina\NominaPeriodo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class PagoManualNominaTest extends TestCase
{
    use CreatesNominaSchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        $this->user = User::create([
            'name' => 'Maria Polanco',
            'email' => 'pagos-manuales@test.local',
            'password' => 'password123',
            'role' => User::ROLE_FINANZAS,
        ]);
    }

    public function test_filtra_por_fecha_de_quincena_y_exporta_excel(): void
    {
        $this->pago('Yoleisvict Iture', '31240729', '2026-12-16', '2026-12-31', NominaPagoManual::PAGADO, 151.50);
        $this->pago('Persona Noviembre', '111', '2026-11-16', '2026-11-30', NominaPagoManual::PAGADO, 90);

        $this->actingAs($this->user)
            ->get(route('finanzas.pagos_manual_nomina.index', [
                'estado' => 'PAGADO',
                'tipo' => 'NOMINA',
                'desde' => '2026-12-16',
                'hasta' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertSee('Yoleisvict Iture')
            ->assertDontSee('Persona Noviembre')
            ->assertSee('Excel')
            ->assertSee('Deshacer');

        $excel = $this->actingAs($this->user)
            ->get(route('finanzas.pagos_manual_nomina.excel', [
                'estado' => 'PAGADO',
                'tipo' => 'NOMINA',
                'desde' => '2026-12-16',
                'hasta' => '2026-12-31',
            ]));

        $excel->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $excel->headers->get('content-type'));
        $this->assertNotSame('', $excel->getContent());
    }

    public function test_deshacer_pagado_lo_devuelve_a_pendiente(): void
    {
        $pago = $this->pago('Samuel Silva', '32744707', '2026-12-16', '2026-12-31', NominaPagoManual::PAGADO, 134);

        $this->actingAs($this->user)
            ->post(route('finanzas.pagos_manual_nomina.deshacer', $pago))
            ->assertRedirect();

        $pago->refresh();
        $this->assertSame(NominaPagoManual::PENDIENTE, $pago->estado);
        $this->assertNull($pago->pagado_at);
        $this->assertNull($pago->pagado_by);
    }

    private function pago(string $nombre, string $cedula, string $inicio, string $fin, string $estado, float $usd): NominaPagoManual
    {
        $clienteId = DB::table('clientes')->insertGetId([
            'cedula' => $cedula,
            'nombre' => $nombre,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $empleadoId = DB::table('nomina_empleados')->insertGetId([
            'cliente_id' => $clienteId,
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $periodo = NominaPeriodo::query()->firstOrCreate(
            ['fecha_inicio' => $inicio, 'fecha_fin' => $fin],
            ['etiqueta' => substr($inicio, 8, 2).'/'.substr($inicio, 5, 2).'/'.substr($inicio, 0, 4).' al '.substr($fin, 8, 2).'/'.substr($fin, 5, 2).'/'.substr($fin, 0, 4), 'estado' => 'PAGADO']
        );

        return NominaPagoManual::query()->create([
            'tipo' => NominaPagoManual::TIPO_NOMINA,
            'periodo_id' => $periodo->id,
            'empleado_id' => $empleadoId,
            'monto_usd' => $usd,
            'tasa_bcv' => 100,
            'estado' => $estado,
            'pagado_by' => $estado === NominaPagoManual::PAGADO ? $this->user->id : null,
            'pagado_at' => $estado === NominaPagoManual::PAGADO ? now() : null,
        ]);
    }
}
