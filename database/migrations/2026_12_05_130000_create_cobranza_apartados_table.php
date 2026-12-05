<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deudas marcadas a mano como APARTADO en Cobranza.
 * Sobrevive al sync (el estatus de Suite sigue siendo RECIENTE/MOROSO/CRÍTICO).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS inventario_v2.cobranza_apartados (
    id SERIAL PRIMARY KEY,
    id_documento VARCHAR(255) NOT NULL,
    user_id INTEGER NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id_documento)
);
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS inventario_v2.cobranza_apartados;
SQL);
    }
};
