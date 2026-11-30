<?php

namespace App\Services;

use Carbon\CarbonInterface;

/**
 * Código de 6 dígitos que cambia cada día (zona de la app).
 * La gerente se lo dicta a Tesorería por teléfono para reabrir una caja ya cerrada.
 */
class CodigoReaperturaCajaDiario
{
    public function paraFecha(?CarbonInterface $fecha = null): string
    {
        $dia = ($fecha ?? now())->timezone(config('app.timezone'))->format('Y-m-d');
        $semilla = (string) config('cuadre_caja.codigo_reapertura_semilla', '');
        if ($semilla === '') {
            $semilla = (string) config('app.key');
        }

        $hash = hash_hmac('sha256', 'reapertura-caja|'.$dia, $semilla);

        return str_pad((string) (hexdec(substr($hash, 0, 8)) % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function esValido(?string $codigo, ?CarbonInterface $fecha = null): bool
    {
        $ingresado = preg_replace('/\D+/', '', (string) $codigo) ?? '';
        if (strlen($ingresado) !== 6) {
            return false;
        }

        return hash_equals($this->paraFecha($fecha), $ingresado);
    }
}
