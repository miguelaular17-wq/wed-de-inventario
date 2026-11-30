<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('insumo_productos')) {
            Schema::create('insumo_productos', function (Blueprint $table) {
                $table->id();
                $table->string('nombre', 200);
                $table->string('unidad', 40)->nullable();
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('creado_por')->nullable();
                $table->timestamps();

                $table->index('activo');
                $table->index('nombre');
            });
        }

        if (! Schema::hasTable('insumo_pedidos')) {
            Schema::create('insumo_pedidos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('sede', 80)->nullable();
                $table->text('notas')->nullable();
                $table->string('estado', 20)->default('borrador'); // borrador|enviado|en_proceso|completado|anulado
                $table->timestamp('enviado_at')->nullable();
                $table->timestamp('completado_at')->nullable();
                $table->unsignedBigInteger('completado_por')->nullable();
                $table->timestamps();

                $table->index('user_id');
                $table->index('estado');
                $table->index('created_at');
            });
        }

        if (! Schema::hasTable('insumo_pedido_items')) {
            Schema::create('insumo_pedido_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('pedido_id');
                $table->unsignedBigInteger('producto_id')->nullable();
                $table->string('nombre', 200);
                $table->decimal('cantidad', 12, 2)->default(1);
                $table->string('unidad', 40)->nullable();
                $table->string('estado_envio', 20)->default('pendiente'); // pendiente|enviado|no_enviado
                $table->text('nota')->nullable();
                $table->unsignedBigInteger('marcado_por')->nullable();
                $table->timestamp('marcado_at')->nullable();
                $table->timestamps();

                $table->index('pedido_id');
                $table->index('estado_envio');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('insumo_pedido_items');
        Schema::dropIfExists('insumo_pedidos');
        Schema::dropIfExists('insumo_productos');
    }
};
