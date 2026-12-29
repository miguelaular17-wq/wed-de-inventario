<?php

namespace Tests\Unit;

use App\Support\FotoProducto;
use PHPUnit\Framework\TestCase;

class FotoProductoCandidatasTest extends TestCase
{
    public function test_prueba_el_codigo_sin_numeral_y_el_codigo_alterno(): void
    {
        $urls = FotoProducto::candidatas(
            '#0707 / 6978789000952',
            'https://hbhqbmzixgcvxkilwsau.supabase.co/storage/v1/object/public/imagenes_producto/imagenes/#0707.jpg'
        );

        $this->assertSame(
            'https://hbhqbmzixgcvxkilwsau.supabase.co/storage/v1/object/public/imagenes_producto/imagenes/0707.jpg',
            $urls[0]
        );
        $this->assertContains(
            'https://hbhqbmzixgcvxkilwsau.supabase.co/storage/v1/object/public/imagenes_producto/imagenes/6978789000952.jpg',
            $urls
        );
        $this->assertSame(FotoProducto::SIN_IMAGEN, $urls[array_key_last($urls)]);
        $this->assertStringNotContainsString('/imagenes/#', implode(' ', $urls));
    }

    public function test_la_miniatura_pide_una_imagen_liviana(): void
    {
        $url = FotoProducto::miniatura(FotoProducto::BASE.'002624.jpg');

        $this->assertStringContainsString('/storage/v1/render/image/public/', $url);
        $this->assertStringContainsString('width=280', $url);
        $this->assertStringContainsString('quality=45', $url);
    }
}
