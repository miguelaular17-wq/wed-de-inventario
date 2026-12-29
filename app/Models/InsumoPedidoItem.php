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

    /** «  CAFÉ » = «cafe». Debe coincidir con insClave() del formulario. */
    public static function clave(?string $nombre): string
    {
        $s = mb_strtolower((string) $nombre, 'UTF-8');
        $s = class_exists(\Normalizer::class)
            ? preg_replace('/[\x{0300}-\x{036f}]/u', '', \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s)
            : strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    /**
     * Productos marcados «No aplica» en despacho: no se pueden volver a pedir.
     *
     * @return array{nombres: array<string, string>, ids: array<int, string>}
     */
    public static function bloqueados(): array
    {
        $out = ['nombres' => [], 'ids' => []];
        $items = self::query()->with('producto')
            ->where('estado_envio', self::NO_ENVIADO)->where('nota', 'no_aplica')
            ->whereHas('pedido', fn ($p) => $p->whereNotIn('estado', [InsumoPedido::ANULADO, InsumoPedido::BORRADOR]))
            ->get();
        foreach ($items as $i) {
            $out['nombres'][self::clave($i->nombre)] = trim($i->nombre);
            if ($i->producto) {
                $out['ids'][(int) $i->producto_id] = $i->producto->nombre;
                $out['nombres'][self::clave($i->producto->nombre)] = $i->producto->nombre;
            }
        }

        return $out;
    }

    public static function estaBloqueado(array $bloqueados, ?string $nombre, mixed $id = null): bool
    {
        return isset($bloqueados['nombres'][self::clave($nombre)]) || ($id && isset($bloqueados['ids'][(int) $id]));
    }

    public static function mensajeBloqueado(string $nombre): string
    {
        return '«'.trim($nombre).'» está marcado como «No aplica» y no se puede pedir.';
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
