<?php

namespace App\Models;

use App\Models\Patrimonial\Propiedad;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContratoGarantia extends Model
{
    protected $table = 'contrato_garantias';

    public const TIPOS = [
        'vehiculo' => 'Vehículo',
        'inmueble' => 'Inmueble / Casa',
        'otro' => 'Otra garantía',
    ];

    public const ESTADOS = [
        'disponible' => 'Disponible',
        'en_uso' => 'En préstamo',
        'entregada' => 'Entregada al cliente',
        'baja' => 'Baja',
    ];

    protected $fillable = [
        'tipo', 'nombre', 'descripcion', 'propiedad_id',
        'placa', 'marca', 'modelo', 'anio', 'color', 'serial',
        'documento_url', 'genera_gastos', 'estado', 'contrato_id',
        'notas', 'created_by',
    ];

    protected $casts = [
        'genera_gastos' => 'boolean',
        'anio' => 'integer',
    ];

    public function propiedad(): BelongsTo
    {
        return $this->belongsTo(Propiedad::class, 'propiedad_id');
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class, 'contrato_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeDisponibles($query)
    {
        return $query->where('estado', 'disponible');
    }

    public function tipoLabel(): string
    {
        return self::TIPOS[$this->tipo] ?? ucfirst((string) $this->tipo);
    }

    public function estadoLabel(): string
    {
        return self::ESTADOS[$this->estado] ?? ucfirst((string) $this->estado);
    }

    public function resumen(): string
    {
        if ($this->tipo === 'vehiculo') {
            $partes = array_filter([
                $this->marca,
                $this->modelo,
                $this->anio ? (string) $this->anio : null,
                $this->placa ? 'Placa '.$this->placa : null,
            ]);

            return $partes !== [] ? implode(' · ', $partes) : $this->nombre;
        }

        if ($this->tipo === 'inmueble' && $this->propiedad) {
            return trim($this->propiedad->nombre.($this->propiedad->codigo ? ' ('.$this->propiedad->codigo.')' : ''));
        }

        return $this->nombre;
    }

    public function marcarEnUso(int $contratoId): void
    {
        $this->update([
            'estado' => 'en_uso',
            'contrato_id' => $contratoId,
        ]);
    }

    public function liberarParaReuso(): void
    {
        $this->update([
            'estado' => 'disponible',
            'contrato_id' => null,
        ]);
    }

    public function marcarEntregada(): void
    {
        $this->update([
            'estado' => 'entregada',
            'contrato_id' => null,
        ]);
    }
}
