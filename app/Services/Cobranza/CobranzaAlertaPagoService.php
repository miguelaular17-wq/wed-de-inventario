<?php

namespace App\Services\Cobranza;

use App\Models\CobranzaAlertaPago;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CobranzaAlertaPagoService
{
    public function disponible(): bool
    {
        return Schema::connection('pgsql')->hasTable('cobranza_alertas_pago');
    }

    /**
     * @return array{success: bool, message: string, alerta?: array<string, mixed>|null}
     */
    public function guardar(
        string $idDocumento,
        ?string $fechaAlerta,
        ?int $userId = null,
        ?string $codigoCliente = null,
        ?string $nombreCliente = null,
        ?string $sede = null,
        ?float $saldoUsd = null,
    ): array {
        if (! $this->disponible()) {
            return ['success' => false, 'message' => 'Falta la tabla cobranza_alertas_pago (correr migraciones).'];
        }

        $clave = trim($idDocumento);
        if ($clave === '') {
            return ['success' => false, 'message' => 'Documento inválido.'];
        }

        $fecha = trim((string) $fechaAlerta);
        if ($fecha === '') {
            CobranzaAlertaPago::query()->where('id_documento', $clave)->delete();

            return [
                'success' => true,
                'message' => 'Alerta de pago quitada.',
                'alerta' => null,
            ];
        }

        try {
            $dia = Carbon::parse($fecha)->startOfDay();
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Fecha inválida.'];
        }

        $alerta = CobranzaAlertaPago::query()->updateOrCreate(
            ['id_documento' => $clave],
            [
                'fecha_alerta' => $dia->toDateString(),
                'codigo_cliente' => $codigoCliente ? trim($codigoCliente) : null,
                'nombre_cliente' => $nombreCliente ? trim($nombreCliente) : null,
                'sede' => $sede ? trim($sede) : null,
                'saldo_usd' => $saldoUsd,
                'user_id' => $userId,
                // Si cambian la fecha, se vuelve a notificar ese día.
                'notificada_at' => null,
            ]
        );

        return [
            'success' => true,
            'message' => 'Alerta de pago programada para el '.$dia->format('d/m/Y').'.',
            'alerta' => [
                'id_documento' => $alerta->id_documento,
                'fecha_alerta' => $alerta->fecha_alerta?->toDateString(),
                'fecha_alerta_fmt' => $alerta->fecha_alerta?->format('d/m/Y'),
            ],
        ];
    }

    public function quitarPorDocumento(string $idDocumento): void
    {
        if (! $this->disponible()) {
            return;
        }
        $clave = trim($idDocumento);
        if ($clave === '') {
            return;
        }
        CobranzaAlertaPago::query()->where('id_documento', $clave)->delete();
    }

    /**
     * Alertas vencidas o del día (para banner en Cobranza).
     *
     * @return Collection<int, CobranzaAlertaPago>
     */
    public function pendientesHastaHoy(?Carbon $hoy = null): Collection
    {
        if (! $this->disponible()) {
            return collect();
        }
        $hoy ??= Carbon::today();

        return CobranzaAlertaPago::query()
            ->whereDate('fecha_alerta', '<=', $hoy->toDateString())
            ->orderBy('fecha_alerta')
            ->orderBy('nombre_cliente')
            ->get();
    }

    /**
     * Crea notificaciones en la campana para alertas con fecha <= hoy aún no notificadas.
     */
    public function dispararPendientes(?Carbon $hoy = null): int
    {
        if (! $this->disponible()) {
            return 0;
        }
        $hoy ??= Carbon::today();
        $alertas = CobranzaAlertaPago::query()
            ->whereDate('fecha_alerta', '<=', $hoy->toDateString())
            ->whereNull('notificada_at')
            ->get();

        if ($alertas->isEmpty()) {
            return 0;
        }

        $receivers = User::query()
            ->whereIn('role', [User::ROLE_COBRANZA, User::ROLE_ADMIN, User::ROLE_GERENTE])
            ->get(['id']);

        $creadas = 0;
        foreach ($alertas as $alerta) {
            $mensaje = $this->mensaje($alerta, $hoy);
            $url = route('cobranza.index', array_filter([
                'buscar_cliente' => $alerta->codigo_cliente ?: $alerta->nombre_cliente,
            ]));

            foreach ($receivers as $receiver) {
                Notification::create([
                    'sender_id' => $alerta->user_id,
                    'receiver_id' => $receiver->id,
                    'message' => Str::limit($mensaje, 2000, ''),
                    'action_url' => $url,
                    'action_label' => 'Ver factura',
                ]);
                $creadas++;
            }

            $alerta->update(['notificada_at' => now()]);
        }

        return $creadas;
    }

    private function mensaje(CobranzaAlertaPago $alerta, Carbon $hoy): string
    {
        $cliente = $alerta->nombre_cliente ?: ($alerta->codigo_cliente ?: 'Cliente');
        $doc = $alerta->id_documento;
        $fecha = $alerta->fecha_alerta?->format('d/m/Y') ?: $hoy->format('d/m/Y');
        $saldo = $alerta->saldo_usd !== null
            ? '$'.number_format((float) $alerta->saldo_usd, 2, '.', ',')
            : null;
        $esHoy = $alerta->fecha_alerta && $alerta->fecha_alerta->isSameDay($hoy);

        $base = $esHoy
            ? "Hoy debía cancelarse la deuda de {$cliente} (factura {$doc})."
            : "Debía cancelarse el {$fecha} la deuda de {$cliente} (factura {$doc}).";

        if ($saldo !== null) {
            $base .= " Saldo: {$saldo}.";
        }
        if ($alerta->sede) {
            $base .= " Sede: {$alerta->sede}.";
        }

        return $base;
    }
}
