<?php

namespace Tests\Feature;

use App\Models\Mayor\MayorCliente;
use App\Models\Mayor\MayorVisita;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class VisitasMayorTest extends TestCase
{
    use CreatesNominaSchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        (require database_path('migrations/2026_11_12_150000_create_ventas_mayor_tables.php'))->up();
        (require database_path('migrations/2026_11_12_160000_create_mayor_visitas_table.php'))->up();
        Http::fake(['*' => Http::response([], 200)]);
        Storage::fake('public');
        $this->user = User::create(['name' => 'Mayorista', 'email' => 'visitas-'.uniqid().'@test.local', 'password' => 'password123', 'role' => User::ROLE_MAYOR]);
    }

    private function firma(): string
    {
        $img = imagecreatetruecolor(300, 120);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        $negro = imagecolorallocate($img, 0, 0, 0);
        for ($i = 0; $i < 40; $i++) {
            imageline($img, random_int(0, 299), random_int(0, 119), random_int(0, 299), random_int(0, 119), $negro);
        }
        ob_start();
        imagepng($img);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    private function visita(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->post(route('ventas_mayor.visitas.store'), $extra + [
            'fecha' => now()->toDateString(),
            'negocio_nombre' => 'Bodegón La Esquina',
            'negocio_documento' => 'j-30111222-3',
            'negocio_telefono' => '0261-5550000',
            'zona' => 'Centro',
            'atendio_nombre' => 'Carlos Pérez',
            'atendio_cargo' => 'Encargado',
            'resultado' => 'interesado',
            'proxima_visita' => now()->addDays(3)->toDateString(),
            'firma' => $this->firma(),
            'evidencias' => [UploadedFile::fake()->image('local.jpg')],
            'latitud' => 10.6427,
            'longitud' => -71.6125,
        ]);
    }

    public function test_registra_visita_con_firma_y_evidencia_obligatorias(): void
    {
        $this->visita(['firma' => ''])->assertSessionHasErrors('firma');
        $this->visita(['evidencias' => []])->assertSessionHasErrors('evidencias');
        $this->assertSame(0, MayorVisita::query()->count());

        $this->visita()->assertSessionHasNoErrors()->assertRedirect();
        $v = MayorVisita::query()->firstOrFail();
        $this->assertSame('J301112223', $v->negocio_documento);
        $this->assertSame('Carlos Pérez', $v->atendio_nombre);
        $this->assertNotEmpty($v->firma_url);
        $this->assertCount(1, $v->evidencias);
        $this->assertNotNull($v->cliente_id);
        $cliente = MayorCliente::query()->findOrFail($v->cliente_id);
        $this->assertSame('Bodegón La Esquina', $cliente->nombre);
        $this->assertSame('J301112223', $cliente->documento);

        $this->actingAs($this->user)->get(route('ventas_mayor.visitas.index'))->assertOk()->assertSee('Bodegón La Esquina')->assertSee('Próximas visitas');
        $this->actingAs($this->user)->get(route('ventas_mayor.visitas.show', $v))->assertOk()->assertSee('Carlos Pérez')->assertSee('Ver en el mapa');

        // Otra vendedora no ve visitas ajenas.
        $otra = User::create(['name' => 'Otra', 'email' => 'otra-'.uniqid().'@test.local', 'password' => 'password123', 'role' => User::ROLE_MAYOR]);
        $this->actingAs($otra)->get(route('ventas_mayor.visitas.show', $v))->assertForbidden();
        $this->actingAs($otra)->get(route('ventas_mayor.visitas.index'))->assertOk()->assertDontSee('Bodegón La Esquina');
    }

    public function test_al_registrar_visita_el_negocio_queda_como_cliente(): void
    {
        $this->visita(['negocio_documento' => ''])->assertSessionHasNoErrors();
        $v = MayorVisita::query()->firstOrFail();
        $this->assertNotNull($v->cliente_id);
        $cliente = MayorCliente::query()->findOrFail($v->cliente_id);
        $this->assertSame('Bodegón La Esquina', $cliente->nombre);
        $this->assertSame(1, MayorCliente::query()->count());

        // Misma visita sin RIF (mismo teléfono) reutiliza el cliente.
        $this->visita(['negocio_documento' => '', 'resultado' => 'pedido'])->assertSessionHasNoErrors();
        $this->assertSame(1, MayorCliente::query()->count());
        $this->assertSame($cliente->id, (int) MayorVisita::query()->latest('id')->value('cliente_id'));

        // Si después llegan con RIF, se actualiza el mismo cliente (no se duplica).
        $this->visita(['negocio_documento' => 'j-30111222-3', 'resultado' => 'pedido'])->assertSessionHasNoErrors();
        $this->assertSame(1, MayorCliente::query()->count());
        $this->assertSame($cliente->id, (int) MayorVisita::query()->latest('id')->value('cliente_id'));
        $this->assertSame('J301112223', $cliente->fresh()->documento);
    }

    public function test_desde_la_visita_se_puede_ir_a_facturar_el_cliente(): void
    {
        $this->visita()->assertSessionHasNoErrors();
        $v = MayorVisita::query()->firstOrFail();
        $clienteId = (int) $v->cliente_id;

        $this->actingAs($this->user)->post(route('ventas_mayor.visitas.cliente', $v))
            ->assertRedirect(route('ventas_mayor.create', ['cliente_id' => $clienteId]));
        $this->assertSame($clienteId, (int) $v->fresh()->cliente_id);
        $this->assertSame(1, MayorCliente::query()->count());
    }

    public function test_backfill_vincula_visitas_historicas_como_clientes(): void
    {
        $vieja = MayorVisita::create([
            'fecha' => now()->subDays(5)->toDateString(),
            'user_id' => $this->user->id,
            'cliente_id' => null,
            'negocio_nombre' => 'Bodegón el dorado',
            'negocio_documento' => '506347512',
            'negocio_telefono' => '04121636206',
            'negocio_direccion' => 'La puerta',
            'atendio_nombre' => 'Encargado',
            'resultado' => 'interesado',
            'firma_url' => 'https://example.test/firma.png',
            'evidencias' => ['https://example.test/foto.jpg'],
        ]);
        $otra = MayorVisita::create([
            'fecha' => now()->subDays(2)->toDateString(),
            'user_id' => $this->user->id,
            'cliente_id' => null,
            'negocio_nombre' => 'Cay corner',
            'negocio_documento' => null,
            'negocio_telefono' => '04246273292',
            'atendio_nombre' => 'Encargado',
            'resultado' => 'interesado',
            'firma_url' => 'https://example.test/firma2.png',
            'evidencias' => ['https://example.test/foto2.jpg'],
        ]);

        $res = app(\App\Services\Mayor\VentasMayorService::class)->vincularClientesDesdeVisitasExistentes();

        $this->assertSame(2, $res['vinculadas']);
        $this->assertSame(0, $res['omitidas']);
        $this->assertNotNull($vieja->fresh()->cliente_id);
        $this->assertNotNull($otra->fresh()->cliente_id);
        $this->assertSame(2, MayorCliente::query()->count());
        $this->assertSame('Bodegón el dorado', MayorCliente::query()->find($vieja->fresh()->cliente_id)->nombre);
        $this->assertSame('Cay corner', MayorCliente::query()->find($otra->fresh()->cliente_id)->nombre);

        // Reejecutar no duplica.
        $otraVez = app(\App\Services\Mayor\VentasMayorService::class)->vincularClientesDesdeVisitasExistentes();
        $this->assertSame(0, $otraVez['vinculadas']);
        $this->assertSame(2, MayorCliente::query()->count());
    }
}
