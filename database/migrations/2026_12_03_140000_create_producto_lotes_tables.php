<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('producto_lote_configs')) {
            Schema::create('producto_lote_configs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('producto_id')->index();
                $table->string('sede', 32);
                $table->unsignedInteger('cantidad_por_lote');
                $table->unsignedBigInteger('actualizado_by')->nullable();
                $table->timestamps();
                $table->unique(['producto_id', 'sede']);
            });
        }

        if (! Schema::hasTable('producto_lotes')) {
            Schema::create('producto_lotes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('producto_id')->index();
                $table->string('sede', 32);
                $table->unsignedInteger('numero');
                $table->unsignedInteger('cantidad');
                $table->date('fecha_vencimiento')->nullable();
                $table->string('notas', 500)->nullable();
                $table->unsignedBigInteger('actualizado_by')->nullable();
                $table->timestamps();
                $table->unique(['producto_id', 'sede', 'numero']);
                $table->index(['producto_id', 'sede', 'fecha_vencimiento']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('producto_lotes');
        Schema::dropIfExists('producto_lote_configs');
    }
};
