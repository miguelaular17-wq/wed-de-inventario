<?php

namespace App\Support;

use App\Models\CuentaPorPagar;
use App\Models\FlujoCaja;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Descuento de un pago a proveedor. Lo que queda después del descuento es la deuda;
 * el monto del egreso es lo que se paga hoy y la diferencia sigue como cuenta por pagar.
 */
class DescuentoProveedor
{
    public static function disponible(): bool
    {
        return Schema::hasColumn('flujo_cajas', 'descuento_proveedor');
    }

    /**
     * @param  ?CuentaPorPagar  $cuenta  cuenta existente: la base es su saldo pendiente
     * @param  ?FlujoCaja  $editando  egreso que se edita
     * @return array{0: ?array, 1: ?string}
     */
    public static function desdeRequest(Request $request, ?string $tipoGasto, ?string $categoria, float $usd, float $bs, ?CuentaPorPagar $cuenta = null, ?FlujoCaja $editando = null): array
    {
        if (! $request->boolean('dp_activo')
            || ! str_contains(mb_strtoupper((string) $tipoGasto), 'PAGO PROVEEDOR')
            || in_array($categoria, ['traslados', 'compra_divisas', 'ingresos'], true)) {
            return [null, null];
        }
        if (! self::disponible()) {
            return [null, 'Falta actualizar la base de datos para guardar el descuento del proveedor.'];
        }

        $motivo = trim((string) preg_replace('/\s+/u', ' ', is_string($request->input('dp_motivo')) ? $request->input('dp_motivo') : ''));
        $total = self::monto($request->input('dp_total'));
        $descuento = self::monto($request->input('dp_descuento'));
        $moneda = $request->input('dp_moneda') === 'BS' ? 'BS' : 'USD';
        $previo = $editando ? self::de($editando) : null;
        $disponible = null;
        $informativo = $previo && empty($previo['aplicado']);

        if ($cuenta && ! $informativo) {
            $moneda = strtoupper((string) $cuenta->moneda) === 'BS' ? 'BS' : 'USD';
            $disponible = $cuenta->disponibleSin($editando);
            // Al editar se conserva la base con la que se registró.
            $total = $previo ? (float) $previo['total_factura'] : $disponible;
        }

        if ($motivo === '') {
            return [null, 'Indica el motivo del descuento del proveedor.'];
        }
        if ($total <= 0) {
            return [null, 'Indica el total de la factura antes del descuento.'];
        }
        if ($descuento <= 0) {
            return [null, 'El descuento del proveedor debe ser mayor a cero.'];
        }
        if ($informativo ? $descuento > $total : $descuento >= $total) {
            return [null, 'El descuento debe ser menor que el total de la factura.'];
        }

        $d = [
            'moneda' => $moneda,
            'total_factura' => $total,
            'descuento' => $descuento,
            'restante' => round($total - $descuento, 2),
            'motivo' => mb_substr($motivo, 0, 255),
            'aplicado' => true,
        ];
        if ($informativo) {
            unset($d['aplicado']);

            return [$d, null];
        }
        $pago = self::pago($d, $usd, $bs);
        $campo = $moneda === 'BS' ? 'Monto BS' : 'Monto USD';
        if ($pago <= 0) {
            return [null, "Indica en {$campo} cuánto vas a pagar hoy de la factura."];
        }
        $tope = $disponible !== null ? round($disponible - $descuento, 2) : $d['restante'];
        if ($pago - $tope > 0.01) {
            return [null, 'El pago de hoy ('.self::formato($d + ['pago' => $pago], 'pago').') supera lo que hay que pagar después del descuento ('.self::formato($d + ['tope' => max(0, $tope)], 'tope').').'];
        }
        $d['pendiente'] = round(max(0, $tope - $pago), 2);

        return [$d, null];
    }

    public static function pago(array $d, float $usd, float $bs): float
    {
        return round(($d['moneda'] ?? 'USD') === 'BS' ? $bs : $usd, 2);
    }

    public static function de(mixed $mov): ?array
    {
        $d = $mov->descuento_proveedor ?? null;
        if (is_string($d)) {
            $d = json_decode($d, true);
        }

        return is_array($d) && isset($d['total_factura']) ? $d : null;
    }

    /** Descuento que rebaja la deuda de la cuenta por pagar. */
    public static function aplicado(mixed $mov): float
    {
        $d = self::de($mov);

        return ! empty($d['aplicado']) ? (float) $d['descuento'] : 0.0;
    }

    public static function formato(array $d, string $campo): string
    {
        return (($d['moneda'] ?? 'USD') === 'BS' ? 'Bs. ' : '$').number_format((float) ($d[$campo] ?? 0), 2, ',', '.');
    }

    /** Mismo criterio que window.parseLocalNumber. */
    private static function monto(mixed $v): float
    {
        if (! is_scalar($v)) {
            return 0.0;
        }
        if (is_string($v)) {
            $v = trim($v);
            if (str_contains($v, ',') || preg_match('/\.\d{3}$/', $v)) {
                $v = str_replace(['.', ','], ['', '.'], $v);
            }
        }

        return is_numeric($v) && is_finite((float) $v) && abs((float) $v) < 1e13 ? round((float) $v, 2) : 0.0;
    }
}
