<?php

namespace Tests\Feature;

use App\Services\ProductoImagenStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductoImagenStorageTest extends TestCase
{
    public function test_guarda_imagen_reducida_en_disco_local_y_la_borra(): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD no disponible.');
        }
        putenv('SUPABASE_KEY=');
        putenv('SUPABASE_SERVICE_ROLE_KEY=');
        putenv('SUPABASE_ANON_KEY=');
        unset($_ENV['SUPABASE_KEY'], $_ENV['SUPABASE_SERVICE_ROLE_KEY'], $_ENV['SUPABASE_ANON_KEY'], $_SERVER['SUPABASE_KEY'], $_SERVER['SUPABASE_SERVICE_ROLE_KEY'], $_SERVER['SUPABASE_ANON_KEY']);

        $svc = app(ProductoImagenStorage::class);
        if ($svc->supabaseDisponible()) {
            $this->markTestSkipped('Hay credenciales de Supabase en el entorno.');
        }

        Storage::fake('public');

        $img = imagecreatetruecolor(2000, 1000);
        $tmp = tempnam(sys_get_temp_dir(), 'img').'.png';
        imagepng($img, $tmp);
        imagedestroy($img);
        $file = new UploadedFile($tmp, 'foto.png', 'image/png', null, true);

        $url = $svc->guardar(77, $file);

        $this->assertStringContainsString('productos/producto_77_', $url);
        $archivos = Storage::disk('public')->files('productos');
        $this->assertCount(1, $archivos);

        [$w, $h] = getimagesizefromstring(Storage::disk('public')->get($archivos[0]));
        $this->assertSame(900, $w);
        $this->assertSame(450, $h);

        $svc->borrarSiPropia($url);
        $this->assertCount(0, Storage::disk('public')->files('productos'));

        // URL externa (del sincronizador): no se toca
        $svc->borrarSiPropia('https://ejemplo.com/foto.jpg');
        @unlink($tmp);
    }
}
