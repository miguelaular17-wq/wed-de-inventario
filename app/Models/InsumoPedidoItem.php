<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InsumoPedidoItem extends Model
{
    public const PENDIENTE = 'pendiente';

    public const ENVIADO = 'enviado';

    public const NO_ENVIADO = 'no_enviado';

    /** Motivos al marcar «No» en despacho (se guardan en nota). */
    public const MOTIVOS_NO_ENVIADO = [
        'por_comprar' => 'Por comprar',
        'no_aplica' => 'No aplica',
    ];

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

        if ($estado === self::NO_ENVIADO) {
            $nota = $nota !== null && $nota !== '' ? $nota : $this->nota;
        } elseif ($estado === self::ENVIADO || $estado === self::PENDIENTE) {
            $nota = null;
        }

        $this->update([
            'estado_envio' => $estado,
            'nota' => $nota,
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

    public static function etiquetaMotivoNo(?string $nota): string
    {
        if ($nota === null || $nota === '') {
            return '';
        }

        return self::MOTIVOS_NO_ENVIADO[$nota] ?? $nota;
    }
}
