<?php

namespace App\Models\V2;

use Illuminate\Database\Eloquent\Model;

class ProductoLoteConfig extends Model
{
    protected $connection = 'pgsql';

    protected $table = 'producto_lote_configs';

    protected $fillable = [
        'producto_id',
        'sede',
        'cantidad_por_lote',
        'actualizado_by',
    ];

    protected $casts = [
        'cantidad_por_lote' => 'integer',
    ];
}
