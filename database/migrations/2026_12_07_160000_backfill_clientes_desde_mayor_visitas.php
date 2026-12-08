<?php

use App\Services\Mayor\VentasMayorService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mayor_visitas') || ! Schema::hasTable('mayor_clientes')) {
            return;
        }

        app(VentasMayorService::class)->vincularClientesDesdeVisitasExistentes();
    }

    public function down(): void
    {
        // No se deshace: los clientes creados desde visitas históricas se mantienen.
    }
};
