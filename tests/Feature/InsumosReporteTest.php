<?php

namespace Tests\Feature;

use App\Models\InsumoPedido;
use App\Models\InsumoPedidoItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class InsumosReporteTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();

        foreach (['insumo_pedido_items', 'insumo_pedidos', 'insumo_productos'] as $t) {
            Schema::dropIfExists($t);
        }
        (include base_path('database/migrations/2026_11_30_131500_create_insumos_tables.php'))->up();
    }

    public function test_compras_y_despachadores_ven_el_reporte_y_otros_no(): void
    {
        $this->assertTrue($this->usuario(User::ROLE_COMPRADOR)->canAccess('insumos.reporte'));
        $this->assertTrue($this->usuario(User::ROLE_GERENTE)->canAccess('insumos.reporte'));
        $this->assertFalse($this->usuario(User::ROLE_SEDE)->canAccess('insumos.reporte'));
        $this->assertFalse($this->usuario(User::ROLE_MARKETING)->canAccess('insumos.reporte'));

        $this->actingAs($this->usuario(User::ROLE_SEDE))->get(route('insumos.reporte'))->assertForbidden();
        $this->actingAs($this->usuario(User::ROLE_COMPRADOR))->get(route('insumos.reporte'))->assertOk();
    }

    public function test_lista_filtra_y_permite_cambiar_el_motivo(): void
    {
        $pedido = $this->pedido(InsumoPedido::COMPLETADO, 'JRZ');
        $comprar = $this->item($pedido, 'Cinta de embalaje', 'por_comprar');
        $noAplica = $this->item($pedido, 'Bolsas negras', 'no_aplica');
        $this->item($pedido, 'Marcadores', InsumoPedidoItem::ENVIADO);
        $anulado = $this->pedido(InsumoPedido::ANULADO, 'JRZ');
        $this->item($anulado, 'Item de pedido anulado', 'por_comprar');

        $user = $this->usuario(User::ROLE_COMPRADOR);

        $resp = $this->actingAs($user)->get(route('insumos.reporte'));
        $resp->assertOk()->assertSee('Cinta de embalaje')->assertSee('Bolsas negras');
        $resp->assertDontSee('Marcadores')->assertDontSee('Item de pedido anulado');

        $this->actingAs($user)->get(route('insumos.reporte', ['motivo' => 'por_comprar']))
            ->assertSee('Cinta de embalaje')->assertDontSee('Bolsas negras');

        $this->actingAs($user)->post(route('insumos.reporte.motivo', $comprar), ['motivo' => 'no_aplica'])
            ->assertRedirect();
        $this->assertSame('no_aplica', $comprar->fresh()->nota);

        $this->actingAs($user)->post(route('insumos.reporte.motivo_lote'), [
            'motivo' => 'por_comprar',
            'ids' => [$comprar->id, $noAplica->id],
        ])->assertRedirect();
        $this->assertSame('por_comprar', $comprar->fresh()->nota);
        $this->assertSame('por_comprar', $noAplica->fresh()->nota);

        $this->actingAs($user)->get(route('insumos.reporte', ['agrupar' => 1]))
            ->assertOk()->assertSee('Cantidad total');
        $this->actingAs($user)->get(route('insumos.reporte', ['export' => 'csv']))->assertOk();
    }

    public function test_quien_no_tiene_permiso_no_puede_cambiar_el_motivo(): void
    {
        $pedido = $this->pedido(InsumoPedido::COMPLETADO, 'JRZ');
        $item = $this->item($pedido, 'Cinta', 'por_comprar');

        $this->actingAs($this->usuario(User::ROLE_SEDE))
            ->post(route('insumos.reporte.motivo', $item), ['motivo' => 'no_aplica'])
            ->assertForbidden();
        $this->assertSame('por_comprar', $item->fresh()->nota);
    }

    public function test_producto_no_aplica_no_se_puede_pedir(): void
    {
        $prod = \App\Models\InsumoProducto::create(['nombre' => 'Café molido', 'activo' => true]);
        \App\Models\InsumoProducto::create(['nombre' => 'Vasos', 'activo' => true]);
        $this->item($this->pedido(InsumoPedido::ANULADO, 'JRZ'), 'Vasos', 'no_aplica');
        $user = $this->usuario(User::ROLE_COMPRADOR);
        $this->actingAs($user);
        $lista = fn ($n, $id = null) => ['sede' => 'JRZ', 'items' => [['producto_id' => $id, 'nombre' => $n, 'cantidad' => 1]]];

        $this->post(route('insumos.store'), $lista('Café molido'))->assertSessionHasNoErrors();
        $borrador = InsumoPedido::where('user_id', $user->id)->sole();

        $marca = $this->item($this->pedido(InsumoPedido::COMPLETADO, 'DORAL'), 'Café molido', 'no_aplica');
        $marca->update(['producto_id' => $prod->id]);

        $this->get(route('insumos.create'))->assertOk()->assertDontSee('value="Café molido"', false)->assertSee('value="Vasos"', false);
        $this->get(route('insumos.catalogo'));
        $this->post(route('insumos.store'), $lista('  CAFE   Molido'))->assertSessionHasErrors('items.0.nombre');
        $this->post(route('insumos.store'), $lista('Otro', $prod->id))->assertSessionHasErrors('items.0.nombre');
        $this->post(route('insumos.update', $borrador), $lista('café molido'))->assertSessionHasErrors('items.0.nombre');
        $this->post(route('insumos.enviar', $borrador))->assertRedirect(route('insumos.edit', $borrador));
        $this->get(route('insumos.edit', $borrador))->assertOk();
        $this->assertSame(InsumoPedido::BORRADOR, $borrador->fresh()->estado);

        $this->post(route('insumos.reporte.motivo', $marca), ['motivo' => 'por_comprar']);
        $this->post(route('insumos.enviar', $borrador))->assertRedirect(route('insumos.show', $borrador));
    }

    private function usuario(string $role): User
    {
        return User::create([
            'name' => 'U '.$role,
            'email' => $role.'-'.uniqid().'@test.local',
            'password' => 'password123',
            'role' => $role,
        ]);
    }

    private function pedido(string $estado, string $sede): InsumoPedido
    {
        $solicitante = $this->usuario(User::ROLE_SEDE);

        return InsumoPedido::query()->create([
            'user_id' => $solicitante->id,
            'sede' => $sede,
            'estado' => $estado,
            'enviado_at' => now(),
        ]);
    }

    private function item(InsumoPedido $pedido, string $nombre, string $estadoONota): InsumoPedidoItem
    {
        $enviado = $estadoONota === InsumoPedidoItem::ENVIADO;

        return $pedido->items()->create([
            'nombre' => $nombre,
            'cantidad' => 2,
            'unidad' => 'und',
            'estado_envio' => $enviado ? InsumoPedidoItem::ENVIADO : InsumoPedidoItem::NO_ENVIADO,
            'nota' => $enviado ? null : $estadoONota,
            'marcado_at' => now(),
        ]);
    }
}
