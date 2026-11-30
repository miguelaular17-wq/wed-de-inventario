<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InsumoPedido extends Model
{
    public const BORRADOR = 'borrador';

    public const ENVIADO = 'enviado';

    public const EN_PROCESO = 'en_proceso';

    public const COMPLETADO = 'completado';

    public const ANULADO = 'anulado';

    protected $table = 'insumo_pedidos';

    protected $fillable = [
        'user_id',
        'sede',
        'notas',
        'estado',
        'enviado_at',
        'completado_at',
        'completado_por',
    ];

    protected $casts = [
        'enviado_at' => 'datetime',
        'completado_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function completadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completado_por');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InsumoPedidoItem::class, 'pedido_id')->orderBy('id');
    }

    public function esEditable(): bool
    {
        return $this->estado === self::BORRADOR;
    }

    public function esDespachable(): bool
    {
        return in_array($this->estado, [self::ENVIADO, self::EN_PROCESO], true);
    }

    public function puedeImprimirNota(): bool
    {
        return $this->estado === self::COMPLETADO;
    }

    public function itemsPendientes(): int
    {
        return $this->items->where('estado_envio', InsumoPedidoItem::PENDIENTE)->count();
    }

    public function refrescarEstado(): void
    {
        if (! in_array($this->estado, [self::ENVIADO, self::EN_PROCESO], true)) {
            return;
        }

        $this->loadMissing('items');
        if ($this->items->isEmpty()) {
            return;
        }

        if ($this->itemsPendientes() < $this->items->count()) {
            $this->update(['estado' => self::EN_PROCESO]);
        }
    }

    public function completar(int $userId): void
    {
        $this->update([
            'estado' => self::COMPLETADO,
            'completado_at' => now(),
            'completado_por' => $userId,
        ]);
    }

    public static function etiquetaEstado(string $estado): string
    {
        return match ($estado) {
            self::BORRADOR => 'Borrador',
            self::ENVIADO => 'Enviado a JRZ',
            self::EN_PROCESO => 'En proceso',
            self::COMPLETADO => 'Completado',
            self::ANULADO => 'Anulado',
            default => $estado,
        };
    }

    public static function colorEstado(string $estado): string
    {
        return match ($estado) {
            self::BORRADOR => '#64748b',
            self::ENVIADO => '#d97706',
            self::EN_PROCESO => '#2563eb',
            self::COMPLETADO => '#15803d',
            self::ANULADO => '#b91c1c',
            default => '#475569',
        };
    }
}
