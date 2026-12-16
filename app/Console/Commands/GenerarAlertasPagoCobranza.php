<?php

namespace App\Console\Commands;

use App\Services\Cobranza\CobranzaAlertaPagoService;
use Illuminate\Console\Command;

class GenerarAlertasPagoCobranza extends Command
{
    protected $signature = 'cobranza:alertas-pago';

    protected $description = 'Genera notificaciones de alertas de pago de cobranza para el día';

    public function handle(CobranzaAlertaPagoService $service): int
    {
        $creadas = $service->dispararPendientes();
        $this->info("Notificaciones de alerta de pago creadas: {$creadas}");

        return self::SUCCESS;
    }
}
