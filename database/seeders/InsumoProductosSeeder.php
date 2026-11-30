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
            // Oficina / papelería
            ['nombre' => 'Alcohol', 'unidad' => 'und'],
            ['nombre' => 'Anime', 'unidad' => 'und'],
            ['nombre' => 'Bolígrafos', 'unidad' => 'und'],
            ['nombre' => 'Celoven fino', 'unidad' => 'und'],
            ['nombre' => 'Chinches / tachuelas', 'unidad' => 'caja'],
            ['nombre' => 'Corrector líquido', 'unidad' => 'und'],
            ['nombre' => 'Exacto', 'unidad' => 'und'],
            ['nombre' => 'Folders', 'unidad' => 'und'],
            ['nombre' => 'Ganchos', 'unidad' => 'caja'],
            ['nombre' => 'Grapadora', 'unidad' => 'und'],
            ['nombre' => 'Grapas', 'unidad' => 'caja'],
            ['nombre' => 'Grapas lisas', 'unidad' => 'caja'],
            ['nombre' => 'Huellero', 'unidad' => 'und'],
            ['nombre' => 'Lapiceros', 'unidad' => 'und'],
            ['nombre' => 'Marcador negro', 'unidad' => 'und'],
            ['nombre' => 'Marcadores de pizarra', 'unidad' => 'und'],
            ['nombre' => 'Opalina', 'unidad' => 'und'],
            ['nombre' => 'Pega en barra', 'unidad' => 'und'],
            ['nombre' => 'Pilas', 'unidad' => 'und'],
            ['nombre' => 'Pizarra acrílica mediana', 'unidad' => 'und'],
            ['nombre' => 'Resaltador', 'unidad' => 'und'],
            ['nombre' => 'Resma de hojas', 'unidad' => 'resma'],
            ['nombre' => 'Sobre Manila', 'unidad' => 'und'],
            ['nombre' => 'Tijeras', 'unidad' => 'und'],
            ['nombre' => 'Tinta 544', 'unidad' => 'und'],
            ['nombre' => 'Toner', 'unidad' => 'und'],

            // Cintas / silicón
            ['nombre' => 'Cinta de embalar', 'unidad' => 'und'],
            ['nombre' => 'Cinta doble faz', 'unidad' => 'und'],
            ['nombre' => 'Cinta', 'unidad' => 'und'],
            ['nombre' => 'Pistola de silicón', 'unidad' => 'und'],
            ['nombre' => 'Pistola de silicón fino', 'unidad' => 'und'],
            ['nombre' => 'Silicón fino', 'unidad' => 'und'],

            // Bolsas
            ['nombre' => 'Bolsa negra de basura', 'unidad' => 'und'],
            ['nombre' => 'Bolsas negras', 'unidad' => 'und'],
            ['nombre' => 'Bolsas boutique', 'unidad' => 'und'],
            ['nombre' => 'Bolsas boutique grandes', 'unidad' => 'und'],
            ['nombre' => 'Bolsas boutique pequeñas', 'unidad' => 'und'],
            ['nombre' => 'Bolsas blancas con asa 5kg', 'unidad' => 'und'],
            ['nombre' => 'Bolsas blancas con asa 10kg', 'unidad' => 'und'],
            ['nombre' => 'Bolsas blancas con asa 15kg', 'unidad' => 'und'],
            ['nombre' => 'Bolsas blancas con asa 25kg', 'unidad' => 'und'],
            ['nombre' => 'Bolsas grandes 20kg', 'unidad' => 'und'],
            ['nombre' => 'Bolsas grandes 25kg', 'unidad' => 'und'],
            ['nombre' => 'Bolsas medianas', 'unidad' => 'und'],
            ['nombre' => 'Bolsas pequeñas', 'unidad' => 'und'],
            ['nombre' => 'Bolsas pequeñas 5kg', 'unidad' => 'und'],
            ['nombre' => 'Bolsas pequeñas 10kg', 'unidad' => 'und'],
            ['nombre' => 'Bolsas G.', 'unidad' => 'und'],
            ['nombre' => 'Bolsas P.', 'unidad' => 'und'],

            // Limpieza / aseo
            ['nombre' => 'Agua', 'unidad' => 'und'],
            ['nombre' => 'Aromatizante', 'unidad' => 'und'],
            ['nombre' => 'Atomizador', 'unidad' => 'und'],
            ['nombre' => 'Azúcar', 'unidad' => 'und'],
            ['nombre' => 'Café', 'unidad' => 'und'],
            ['nombre' => 'Cloro', 'unidad' => 'und'],
            ['nombre' => 'Desinfectante', 'unidad' => 'und'],
            ['nombre' => 'Detergente', 'unidad' => 'und'],
            ['nombre' => 'Jabón', 'unidad' => 'und'],
            ['nombre' => 'Jabón líquido', 'unidad' => 'und'],
            ['nombre' => 'Jabón Manos', 'unidad' => 'und'],
            ['nombre' => 'Limpia vidrio', 'unidad' => 'und'],
            ['nombre' => 'Pañitos', 'unidad' => 'und'],
            ['nombre' => 'Papel higiénico', 'unidad' => 'und'],
            ['nombre' => 'Papel T.', 'unidad' => 'und'],
            ['nombre' => 'Trapo de microfibra', 'unidad' => 'und'],

            // Rollos / punto de venta
            ['nombre' => 'Rollo fiscal', 'unidad' => 'und'],
            ['nombre' => 'Rollo punto de venta', 'unidad' => 'und'],
            ['nombre' => 'Rollo térmico punto', 'unidad' => 'und'],

            // Farmacia / botiquín
            ['nombre' => 'Acetaminofén', 'unidad' => 'und'],
            ['nombre' => 'Acetona', 'unidad' => 'und'],
            ['nombre' => 'Cetirizina', 'unidad' => 'und'],
            ['nombre' => 'Diclofenac potásico', 'unidad' => 'und'],
            ['nombre' => 'Domperidona', 'unidad' => 'und'],
            ['nombre' => 'Ibuprofeno', 'unidad' => 'und'],
            ['nombre' => 'Loratadina', 'unidad' => 'und'],
            ['nombre' => 'Protector gástrico', 'unidad' => 'und'],

            // Otros
            ['nombre' => 'Palitos de altura', 'unidad' => 'und'],
            ['nombre' => 'Silla para cajera', 'unidad' => 'und'],
        ];
    }

    public function run(): void
    {
        if (! Schema::hasTable('insumo_productos')) {
            return;
        }

        foreach (self::catalogo() as $item) {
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

        // Alias antiguos → nombres usados en las sedes
        $alias = [
            'Hojas' => 'Resma de hojas',
        ];
        foreach ($alias as $viejo => $nuevo) {
            $row = InsumoProducto::query()
                ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($viejo)])
                ->first();
            if ($row && ! InsumoProducto::query()->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nuevo)])->exists()) {
                $row->update(['nombre' => $nuevo, 'activo' => true]);
            }
        }
    }
}
