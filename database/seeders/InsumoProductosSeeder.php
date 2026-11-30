<?php

namespace Database\Seeders;

use App\Models\InsumoProducto;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

class InsumoProductosSeeder extends Seeder
{
    /** @return list<array{nombre: string, unidad: ?string}> */
    public static function catalogo(): array
    {
        return [
            ['nombre' => 'Hojas', 'unidad' => 'resma'],
            ['nombre' => 'Lapiceros', 'unidad' => 'und'],
            ['nombre' => 'Grapas', 'unidad' => 'caja'],
            ['nombre' => 'Tinta 544', 'unidad' => 'und'],
            ['nombre' => 'Cinta', 'unidad' => 'und'],
            ['nombre' => 'Pilas', 'unidad' => 'und'],
            ['nombre' => 'Sobre Manila', 'unidad' => 'und'],
            ['nombre' => 'Folders', 'unidad' => 'und'],
            ['nombre' => 'Ganchos', 'unidad' => 'caja'],
            ['nombre' => 'Toner', 'unidad' => 'und'],
            ['nombre' => 'Bolsas G.', 'unidad' => 'und'],
            ['nombre' => 'Bolsas P.', 'unidad' => 'und'],
            ['nombre' => 'Agua', 'unidad' => 'und'],
            ['nombre' => 'Café', 'unidad' => 'und'],
            ['nombre' => 'Azúcar', 'unidad' => 'und'],
            ['nombre' => 'Cloro', 'unidad' => 'und'],
            ['nombre' => 'Detergente', 'unidad' => 'und'],
            ['nombre' => 'Jabón Manos', 'unidad' => 'und'],
            ['nombre' => 'Papel T.', 'unidad' => 'und'],
        ];
    }

    public function run(): void
    {
        if (! Schema::hasTable('insumo_productos')) {
            return;
        }

        foreach (self::catalogo() as $i => $item) {
            $existe = InsumoProducto::query()
                ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($item['nombre'])])
                ->first();
            if ($existe) {
                $existe->update([
                    'unidad' => $item['unidad'],
                    'activo' => true,
                ]);

                continue;
            }
            InsumoProducto::query()->create([
                'nombre' => $item['nombre'],
                'unidad' => $item['unidad'],
                'activo' => true,
            ]);
        }
    }
}
