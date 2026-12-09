<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Los códigos compuestos (principal / alternos) superan varchar(255)
 * cuando Suite tiene muchas barras para el mismo artículo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE inventario_v2.productos ALTER COLUMN codigo TYPE TEXT');
    }

    public function down(): void
    {
        // Truncar solo si hace falta volver a 255 (pérdida posible de cola de códigos).
        DB::statement("
            UPDATE inventario_v2.productos
            SET codigo = LEFT(codigo, 255)
            WHERE LENGTH(codigo) > 255
        ");
        DB::statement('ALTER TABLE inventario_v2.productos ALTER COLUMN codigo TYPE VARCHAR(255)');
    }
};
