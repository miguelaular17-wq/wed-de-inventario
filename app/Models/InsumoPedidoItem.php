<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InsumoPedidoItem extends Model
{
    public const PENDIENTE = 'pendiente';

    public const ENVIADO = 'enviado';

    public const NO_ENVIADO = 'no_enviado';

    protected $table = 'insumo_pedido_items';

    protected $fillable = [
        'pedido_id',
        'producto_id',
        'nombre',
        'cantidad',
        'unidad',
        'estado_envio',
        'nota',
        'marcado_por',
        'marcado_at',
    ];

    protected $casts = [
        'cantidad' => 'decimal:2',
        'marcado_at' => 'datetime',
    ];

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(InsumoPedido::class, 'pedido_id');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(InsumoProducto::class, 'producto_id');
    }

    public function marcadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marcado_por');
    }

    public function marcar(string $estado, int $userId, ?string $nota = null): void
    {
        if (! in_array($estado, [self::ENVIADO, self::NO_ENVIADO, self::PENDIENTE], true)) {
            return;
        }

        $this->update([
            'estado_envio' => $estado,
            'nota' => $nota !== null ? $nota : $this->nota,
            'marcado_por' => $estado === self::PENDIENTE ? null : $userId,
            'marcado_at' => $estado === self::PENDIENTE ? null : now(),
        ]);
    }

    public static function etiquetaEstado(string $estado): string
    {
        return match ($estado) {
            self::PENDIENTE => 'Pendiente',
            self::ENVIADO => 'Enviado',
            self::NO_ENVIADO => 'No enviado',
            default => $estado,
        };
    }
}
