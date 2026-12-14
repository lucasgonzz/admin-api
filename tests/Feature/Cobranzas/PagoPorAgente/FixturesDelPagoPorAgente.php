<?php

namespace Tests\Feature\Cobranzas\PagoPorAgente;

use Illuminate\Support\Facades\Storage;

/**
 * Fixtures de la misión pagos-mensualidades-martin: una imagen PNG REAL (la de la base sólo antepone la firma y
 * `finfo` la detecta como application/octet-stream), distinta por semilla para que el sha256 difiera, el disco
 * privado falso y un dueño activo sin restos de prueba.
 */
trait FixturesDelPagoPorAgente
{
    /** Un PNG válido de 8x8 cuyo contenido (y por lo tanto su hash) depende de `$semilla`. */
    protected function png(string $semilla = 'resto-de-la-imagen'): string
    {
        $h = crc32($semilla);
        $imagen = imagecreatetruecolor(8, 8);
        for ($x = 0; $x < 8; $x++) {
            for ($y = 0; $y < 8; $y++) {
                imagesetpixel($imagen, $x, $y, imagecolorallocate($imagen, ($h >> ($x % 4)) & 255, ($h * ($y + 3)) & 255, ($h + $x * $y * 17) & 255));
            }
        }
        ob_start();
        imagepng($imagen);
        $bytes = (string) ob_get_clean();
        imagedestroy($imagen);

        return $bytes;
    }

    /** Disco privado falso y dueño activo coherente (sin prueba vigente). */
    protected function preparar_fixtures_del_pago(): void
    {
        Storage::fake('local');

        $this->client->estado        = 'activo';
        $this->client->trial_days    = null;
        $this->client->trial_ends_at = null;
        $this->client->save();
    }
}
