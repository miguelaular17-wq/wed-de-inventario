<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nota de crédito que Suite deja en la devolución.
 * PENDIENTE: la nota quedó con el cliente y no salió efectivo.
 * PROCESADO_DEV: la devolución sí se liquidó y puede entrar al efectivo devuelto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ventas_documentos')) {
            return;
        }
        Schema::table('ventas_documentos', function (Blueprint $table) {
            if (! Schema::hasColumn('ventas_documentos', 'nota_credito_bs')) {
                $table->decimal('nota_credito_bs', 18, 2)->nullable();
            }
            if (! Schema::hasColumn('ventas_documentos', 'nota_credito_usd')) {
                $table->decimal('nota_credito_usd', 18, 2)->nullable();
            }
            if (! Schema::hasColumn('ventas_documentos', 'nota_credito_estado')) {
                $table->string('nota_credito_estado', 24)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ventas_documentos')) {
            return;
        }
        Schema::table('ventas_documentos', function (Blueprint $table) {
            foreach (['nota_credito_bs', 'nota_credito_usd', 'nota_credito_estado'] as $columna) {
                if (Schema::hasColumn('ventas_documentos', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
};
