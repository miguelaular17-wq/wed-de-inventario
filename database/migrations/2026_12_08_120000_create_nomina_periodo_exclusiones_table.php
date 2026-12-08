<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nomina_periodo_exclusiones')) {
            return;
        }

        Schema::create('nomina_periodo_exclusiones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('periodo_id');
            $table->string('entidad', 40);
            $table->unsignedBigInteger('entidad_id');
            $table->unsignedBigInteger('usuario_id')->nullable();
            $table->string('motivo', 255)->nullable();
            $table->timestamps();

            $table->unique(['periodo_id', 'entidad', 'entidad_id'], 'nomina_periodo_excl_unico');
            $table->index(['entidad', 'entidad_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nomina_periodo_exclusiones');
    }
};
