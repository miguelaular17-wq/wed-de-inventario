<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CobranzaAlertaPago extends Model
{
    protected $connection = 'pgsql';

    protected $table = 'cobranza_alertas_pago';

    protected $fillable = [
        'id_documento',
        'fecha_alerta',
        'codigo_cliente',
        'nombre_cliente',
        'sede',
        'saldo_usd',
        'user_id',
        'notificada_at',
    ];

    protected $casts = [
        'fecha_alerta' => 'date',
        'saldo_usd' => 'float',
        'notificada_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
