<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConciliacionLinea extends Model
{
    protected $fillable = [
        'banco', 'titular',
        'fecha', 'descripcion', 'referencia', 'monto', 'estado', 'forzar_comision', 'flujo_caja_id',
        'session_id', 'tipo',
        'tesoreria_ingreso_id',
        'compra_divisa_id',
        'importacion_id',
        'fila_origen',
        'devolucion_linea_id',
        'conciliacion_nota',
    ];

    protected $casts = [
        'forzar_comision' => 'boolean',
        'fecha' => 'date',
        'monto' => 'float',
    ];

    public function flujoCaja()
    {
        return $this->belongsTo(FlujoCaja::class);
    }

    public function tesoreriaIngreso()
    {
        return $this->belongsTo(TesoreriaIngreso::class, 'tesoreria_ingreso_id');
    }

    public function compraDivisa()
    {
        return $this->belongsTo(CompraDivisa::class, 'compra_divisa_id');
    }

    public function esCargo(): bool
    {
        // Bancaribe: el PDF/OCR a veces pone "TRANSFERENCIA INMEDIATA ENVIADA" en la
        // columna de abono. Por descripción debe tratarse siempre como salida (cargo).
        $sentido = $this->sentidoPorDescripcion();
        if ($sentido !== null) {
            return $sentido === 'cargo';
        }

        if ($this->tipo !== null && trim((string) $this->tipo) !== '') {
            return strtolower(trim((string) $this->tipo)) === 'cargo';
        }

        return (float) $this->monto < 0;
    }

    public function esAbono(): bool
    {
        return ! $this->esCargo();
    }

    /** @return null|'cargo'|'abono' */
    private function sentidoPorDescripcion(): ?string
    {
        $desc = mb_strtoupper(trim((string) ($this->descripcion ?? '')), 'UTF-8');
        if ($desc === '') {
            return null;
        }

        if (str_contains($desc, 'TRANSFERENCIA INMEDIATA ENVIADA')
            || (str_contains($desc, ' ENVIADA') && str_contains($desc, 'TRANSFERENCIA') && ! str_contains($desc, 'RECIBIDA'))) {
            return 'cargo';
        }

        if (str_contains($desc, 'TRANSFERENCIA INMEDIATA RECIBIDA')
            || (str_contains($desc, ' RECIBIDA') && str_contains($desc, 'TRANSFERENCIA') && ! str_contains($desc, 'ENVIADA'))) {
            return 'abono';
        }

        return null;
    }
}
