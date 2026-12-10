<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('estado_resultados_inventarios')) {
            Schema::create('estado_resultados_inventarios', function (Blueprint $table) {
                $table->id();
                $table->string('mes', 7); // YYYY-MM
                $table->string('sede', 40);
                $table->decimal('inventario_inicial', 14, 2)->default(0);
                $table->decimal('inventario_final', 14, 2)->default(0);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['mes', 'sede']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('estado_resultados_inventarios');
    }
};
