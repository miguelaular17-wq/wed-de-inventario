<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Detecta cobros de Suite repetidos: mismo documento, método, monto, referencia y
 * relación de pago, con distinto id_movimiento. Suite a veces los manda dos veces
 * y eso infla el reporte de pagos y el lado Suite del arqueo.
 */
class VentasPagosClones
{
    /**
     * IDs de filas clon (se conserva la de menor id).
     *
     * @param  iterable<int|object|array>  $pagos  filas con id, sede, numero_documento, codigo_metodo, monto_usd, referencia?, relacion_pago?
     * @return list<int>
     */
    public function idsClon(iterable $pagos): array
    {
        $vistos = [];
        $clones = [];
        foreach ($pagos as $pago) {
            $row = (array) $pago;
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $clave = $this->huella($row);
            if ($clave === null) {
                continue;
            }
            if (! isset($vistos[$clave])) {
                $vistos[$clave] = $id;

                continue;
            }
            // Conservar el id más bajo; el resto son clones.
            if ($id < $vistos[$clave]) {
                $clones[] = $vistos[$clave];
                $vistos[$clave] = $id;
            } else {
                $clones[] = $id;
            }
        }

        return array_values(array_unique($clones));
    }

    /**
     * Suma de clones por clave método|cuenta (para restar del lado Suite del arqueo).
     *
     * @return array<string, array{usd: float, bs: float}>
     */
    public function montosClonPorMetodoCuenta(
        string $sede,
        string $fecha,
        ?string $codigoCaja,
        ?string $usuario
    ): array {
        if (! Schema::hasTable('ventas_pagos')) {
            return [];
        }

        $q = DB::table('ventas_pagos')
            ->where('sede', $sede)
            ->where('fecha', '>=', $fecha.' 00:00:00')
            ->where('fecha', '<=', $fecha.' 23:59:59');
        if ($codigoCaja) {
            $q->where('codigo_caja', $codigoCaja);
        }
        if ($usuario) {
            $q->where('usuario', $usuario);
        }

        $pagos = $q->orderBy('id')->get([
            'id', 'sede', 'numero_documento', 'codigo_metodo', 'codigo_cuenta', 'forma_pago',
            'monto_usd', 'monto_bs', 'referencia', 'relacion_pago',
        ]);
        if ($pagos->isEmpty()) {
            return [];
        }

        $clonIds = array_flip($this->idsClon($pagos));
        if ($clonIds === []) {
            return [];
        }

        $out = [];
        foreach ($pagos as $p) {
            if (! isset($clonIds[(int) $p->id])) {
                continue;
            }
            // Misma clave que CuadreCajaService::clave (MÉTODO|CUENTA en mayúsculas).
            // CACHEA tipado con código 10 debe restarse de CASHEA|, no de 10| (IPHONE).
            $metodo = $this->metodoParaClave((string) $p->codigo_metodo, $p->forma_pago ?? null);
            $clave = strtoupper(trim($metodo)).'|'.strtoupper(trim((string) ($p->codigo_cuenta ?? '')));
            $out[$clave] ??= ['usd' => 0.0, 'bs' => 0.0];
            $out[$clave]['usd'] += (float) $p->monto_usd;
            $out[$clave]['bs'] += (float) $p->monto_bs;
        }
        foreach ($out as &$m) {
            $m['usd'] = round($m['usd'], 2);
            $m['bs'] = round($m['bs'], 2);
        }

        return $out;
    }

    /**
     * Cobros FACVEN sin número de documento: Suite los dejó sueltos y el cierre los suma
     * aunque no correspondan a ninguna factura.
     *
     * @return array<string, array{usd: float, bs: float}>
     */
    public function montosSinFactura(
        string $sede,
        string $fecha,
        ?string $codigoCaja,
        ?string $usuario
    ): array {
        if (! Schema::hasTable('ventas_pagos')) {
            return [];
        }

        $q = DB::table('ventas_pagos')
            ->where('sede', $sede)
            ->where('fecha', '>=', $fecha.' 00:00:00')
            ->where('fecha', '<=', $fecha.' 23:59:59')
            ->where(function ($w) {
                $w->whereNull('numero_documento')->orWhere('numero_documento', '');
            })
            ->where(function ($w) {
                $w->whereNull('origen')->orWhere('origen', '')->orWhereRaw("UPPER(origen) = 'FACVEN'");
            });
        if ($codigoCaja) {
            $q->where('codigo_caja', $codigoCaja);
        }
        if ($usuario) {
            $q->where('usuario', $usuario);
        }

        $out = [];
        foreach ($q->get(['codigo_metodo', 'codigo_cuenta', 'forma_pago', 'monto_usd', 'monto_bs', 'tipo_movimiento']) as $p) {
            $metodo = $this->metodoParaClave((string) $p->codigo_metodo, $p->forma_pago ?? null);
            $clave = strtoupper(trim($metodo)).'|'.strtoupper(trim((string) ($p->codigo_cuenta ?? '')));
            $signo = strtoupper((string) $p->tipo_movimiento) === 'EGRESO' ? -1 : 1;
            $out[$clave] ??= ['usd' => 0.0, 'bs' => 0.0];
            $out[$clave]['usd'] += $signo * (float) $p->monto_usd;
            $out[$clave]['bs'] += $signo * (float) $p->monto_bs;
        }
        foreach ($out as &$m) {
            $m['usd'] = round($m['usd'], 2);
            $m['bs'] = round($m['bs'], 2);
        }

        return $out;
    }

    /** @param  array<string, mixed>  $row */
    private function huella(array $row): ?string
    {
        $doc = trim((string) ($row['numero_documento'] ?? ''));
        $metodo = trim((string) ($row['codigo_metodo'] ?? ''));
        if ($doc === '' || $metodo === '') {
            return null;
        }
        $usd = number_format((float) ($row['monto_usd'] ?? 0), 2, '.', '');
        $ref = trim((string) ($row['referencia'] ?? ''));
        $rel = (int) ($row['relacion_pago'] ?? 0);
        $sede = trim((string) ($row['sede'] ?? ''));

        return $sede.'|'.$doc.'|'.$metodo.'|'.$usd.'|'.$ref.'|'.$rel;
    }

    /** Suite a veces tipéa Cashea como CACHEA con código 10 (IPHONE). */
    private function metodoParaClave(string $codigoMetodo, ?string $formaPago): string
    {
        $formaUp = mb_strtoupper(trim((string) $formaPago), 'UTF-8');
        $formaUp = strtr($formaUp, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
        if ($formaUp !== '' && (str_contains($formaUp, 'CACHEA') || preg_match('/\bCASHEA\b/', $formaUp))) {
            return 'CASHEA';
        }

        return $codigoMetodo;
    }
}
