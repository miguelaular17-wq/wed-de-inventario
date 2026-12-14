<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contrato_garantias')) {
            Schema::create('contrato_garantias', function (Blueprint $table) {
                $table->id();
                $table->string('tipo', 32); // vehiculo | inmueble | otro
                $table->string('nombre');
                $table->text('descripcion')->nullable();
                $table->unsignedBigInteger('propiedad_id')->nullable()->index();
                $table->string('placa', 40)->nullable();
                $table->string('marca', 80)->nullable();
                $table->string('modelo', 80)->nullable();
                $table->unsignedSmallInteger('anio')->nullable();
                $table->string('color', 60)->nullable();
                $table->string('serial', 120)->nullable();
                $table->string('documento_url')->nullable();
                $table->boolean('genera_gastos')->default(false);
                $table->string('estado', 32)->default('disponible')->index(); // disponible | en_uso | entregada | baja
                $table->unsignedBigInteger('contrato_id')->nullable()->index();
                $table->text('notas')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('contratos')) {
            Schema::table('contratos', function (Blueprint $table) {
                if (! Schema::hasColumn('contratos', 'garantia_id')) {
                    $table->unsignedBigInteger('garantia_id')->nullable()->after('garantia_aumento')->index();
                }
                if (! Schema::hasColumn('contratos', 'concluido_at')) {
                    $table->timestamp('concluido_at')->nullable()->after('liquidado_en_contrato_id');
                }
                if (! Schema::hasColumn('contratos', 'garantia_entregada')) {
                    $table->boolean('garantia_entregada')->nullable()->after('concluido_at');
                }
                if (! Schema::hasColumn('contratos', 'conclusion_notas')) {
                    $table->text('conclusion_notas')->nullable()->after('garantia_entregada');
                }
                if (! Schema::hasColumn('contratos', 'concluido_por')) {
                    $table->unsignedBigInteger('concluido_por')->nullable()->after('conclusion_notas');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('contratos')) {
            Schema::table('contratos', function (Blueprint $table) {
                foreach (['garantia_id', 'concluido_at', 'garantia_entregada', 'conclusion_notas', 'concluido_por'] as $col) {
                    if (Schema::hasColumn('contratos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
        Schema::dropIfExists('contrato_garantias');
    }
};
