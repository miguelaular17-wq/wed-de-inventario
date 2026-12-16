<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('pgsql')->create('cobranza_alertas_pago', function (Blueprint $table) {
            $table->id();
            $table->string('id_documento')->unique();
            $table->date('fecha_alerta');
            $table->string('codigo_cliente')->nullable();
            $table->string('nombre_cliente')->nullable();
            $table->string('sede')->nullable();
            $table->decimal('saldo_usd', 15, 2)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('notificada_at')->nullable();
            $table->timestamps();

            $table->index('fecha_alerta');
        });
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('cobranza_alertas_pago');
    }
};
