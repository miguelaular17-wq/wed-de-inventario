<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesNominaSchema;
use Tests\TestCase;

class MenuLateralTest extends TestCase
{
    use CreatesNominaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNominaSchema();
        if (! Schema::hasTable('products')) {
            Schema::create('products', function (Blueprint $table) {
                $table->id();
                $table->string('cod_centro')->nullable();
                $table->string('producto')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('product_sede_metrics')) {
            Schema::create('product_sede_metrics', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->string('sede', 20)->nullable();
                $table->integer('existencia')->default(0);
                $table->timestamps();
            });
        }
    }

    public function test_menu_de_tienda_agrupa_operacion_y_usa_iconos(): void
    {
        $user = User::create([
            'name' => 'Supervisor Virtudes',
            'email' => 'supervisor-menu@test.local',
            'password' => 'password123',
            'role' => User::ROLE_SUPERVISOR,
            'sede' => 'VIRTUDES',
        ]);

        $html = $this->actingAs($user)
            ->withSession(['sede_local' => 'VIRTUDES'])
            ->get(route('ventas.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('nav-section', $html);
        $this->assertStringContainsString('>Tienda<', $html);
        $this->assertStringContainsString('>Gestión<', $html);
        $this->assertStringContainsString('Inventario tienda', $html);
        $this->assertDoesNotMatchRegularExpression('/Inventario tienda[\\s\\S]{0,40}<circle cx="12" cy="12" r="3"/', $html);
    }
}
