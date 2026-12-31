<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('pgsql')->create('cobranza_conceptos_estado_cuenta', function (Blueprint $table) {
            $table->id();
            $table->string('codigo_cliente', 40);
            $table->string('clave', 180);
            $table->string('concepto', 180);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['codigo_cliente', 'clave']);
        });
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('cobranza_conceptos_estado_cuenta');
    }
};
