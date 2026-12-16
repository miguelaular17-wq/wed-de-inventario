<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Services\Cobranza\CobranzaAlertaPagoService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class CobranzaAlertaPagoTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        config(['database.connections.pgsql' => config('database.connections.sqlite')]);
        DB::purge('pgsql');

        Schema::connection('pgsql')->dropIfExists('cobranza_alertas_pago');
        Schema::connection('pgsql')->create('cobranza_alertas_pago', function (Blueprint $table) {
            $table->id();
            $table->string('id_documento')->unique();
            $table->date('fecha_alerta');
            $table->string('codigo_cliente')->nullable();
            $table->string('nombre_cliente')->nullable();
            $table->string('sede')->nullable();
            $table->decimal('saldo_usd', 15, 2)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('notificada_at')->nullable();
            $table->timestamps();
        });
    }

    public function test_guarda_alerta_y_dispara_notificacion_el_dia(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');

        $cobranza = User::create([
            'name' => 'Analista Cobranza',
            'email' => 'alerta-cob-'.uniqid().'@test.local',
            'password' => 'password123',
            'role' => User::ROLE_COBRANZA,
        ]);
        User::create([
            'name' => 'Otro Admin',
            'email' => 'alerta-adm-'.uniqid().'@test.local',
            'password' => 'password123',
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($cobranza)
            ->postJson(route('cobranza.guardar_alerta_pago'), [
                'id_documento' => 'V20568561',
                'fecha_alerta' => '2026-12-16',
                'codigo_cliente' => 'V20568561',
                'nombre_cliente' => 'BRAYAN JOSE GUEVARA',
                'sede' => 'SAMBIL',
                'saldo_usd' => 950,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('alerta.fecha_alerta', '2026-12-16');

        $fechaGuardada = DB::connection('pgsql')->table('cobranza_alertas_pago')
            ->where('id_documento', 'V20568561')
            ->value('fecha_alerta');
        $this->assertNotNull($fechaGuardada);
        $this->assertSame('2026-12-16', Carbon::parse($fechaGuardada)->toDateString());

        $creadas = app(CobranzaAlertaPagoService::class)->dispararPendientes();
        $this->assertGreaterThanOrEqual(2, $creadas);
        $this->assertTrue(
            Notification::query()->where('message', 'like', '%BRAYAN JOSE GUEVARA%')->exists()
        );
        $this->assertNotNull(
            DB::connection('pgsql')->table('cobranza_alertas_pago')->where('id_documento', 'V20568561')->value('notificada_at')
        );

        // No duplica al volver a disparar.
        $this->assertSame(0, app(CobranzaAlertaPagoService::class)->dispararPendientes());

        $this->actingAs($cobranza)
            ->postJson(route('cobranza.guardar_alerta_pago'), [
                'id_documento' => 'V20568561',
                'fecha_alerta' => null,
            ])
            ->assertOk()
            ->assertJsonPath('alerta', null);

        $this->assertDatabaseMissing('cobranza_alertas_pago', [
            'id_documento' => 'V20568561',
        ], 'pgsql');

        Carbon::setTestNow();
    }
}
