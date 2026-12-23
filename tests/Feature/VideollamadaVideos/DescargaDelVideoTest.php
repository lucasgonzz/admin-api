<?php

namespace Tests\Feature\VideollamadaVideos;

use App\Services\EspacioEnDisco;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * CA5 a CA7: la descarga guarda todas las grabaciones, las fallas se reintentan con una URL nueva sin dejar rastros de la firma y sin lugar no se baja.
 */
class DescargaDelVideoTest extends BaseDeVideosDeVideollamada
{
    /**
     * CA5. Un bot con 2 grabaciones deja 2 videos `listo`, cada uno con su archivo, bytes correctos y sin `.part`.
     *
     * @return void
     */
    public function test_guarda_todas_las_grabaciones(): void
    {
        $llamada = $this->llamada();
        $bot     = $this->mandar_bot($llamada);
        $this->bot($bot, ['rec-1' => 'done', 'rec-2' => 'done']);
        $this->webhook('bot.done', $bot);
        $this->correr_jobs();

        $filas = $this->filas(['recall_bot_id' => $bot]);
        $this->assertCount(2, $filas);
        foreach ($filas as $fila) {
            $contenido = $this->mp4($fila->recall_recording_id);
            $this->assertSame('listo', $fila->estado);
            $this->assertSame('lead_videollamadas/' . $llamada->lead_id . '/' . $fila->id . '/video.mp4', $fila->ruta);
            $this->assertSame('local', $fila->disco);
            $this->assertSame($contenido, Storage::disk('local')->get($fila->ruta));
            $this->assertSame(strlen($contenido), (int) $fila->bytes);
            $this->assertSame(45 * 60, (int) $fila->duracion_segundos);
            $this->assertNotNull($fila->listo_at);
        }
        $this->assertSame([], Storage::disk('local')->files('lead_videollamadas/tmp'));
    }

    /**
     * CA6. 503, archivo incompleto o contenido que no es mp4 dejan `error` sin archivo final y reintento a los 5 minutos; el siguiente intento pide una URL
     * nueva y queda `listo`. Ni la fila ni el log contienen la URL firmada.
     *
     * @return void
     */
    public function test_fallas_se_reintentan_con_url_nueva_sin_guardar_la_url(): void
    {
        $casos = [
            'rec-503'        => ['status' => 503],
            'rec-incompleto' => ['anunciado' => 100, 'contenido' => "\x00\x00\x00\x18ftyp" . str_repeat('a', 52)],
            'rec-texto'      => ['contenido' => 'esto es una pagina de error'],
        ];
        $bots = [];
        foreach ($casos as $rec => $cambio) {
            $bots[$rec] = $this->mandar_bot($this->llamada());
            $this->bot($bots[$rec], [$rec => 'done']);
            $this->archivos[$rec] = array_merge($this->archivos[$rec], $cambio);
            $this->webhook('bot.done', $bots[$rec]);
        }
        $this->correr_jobs();

        foreach ($bots as $rec => $bot) {
            $fila = $this->fila_de($bot);
            $this->assertSame('error', $fila->estado, $rec);
            $this->assertNotSame('', (string) $fila->error);
            $this->assertNull($fila->ruta);
            $this->assertSame(1, (int) $fila->intentos);
            $this->assertSame(Carbon::now()->addMinutes(5)->toDateTimeString(), $fila->proximo_intento_at);
            $this->assertFalse(Storage::disk('local')->exists('lead_videollamadas/' . $fila->lead_id . '/' . $fila->id . '/video.mp4'));
            $this->assertStringNotContainsString('SECRETA', json_encode($fila));
            $this->assertStringNotContainsString('recall-videos.test', json_encode($fila));
        }
        $this->assertSame([], Storage::disk('local')->files('lead_videollamadas/tmp'));
        $this->assertStringNotContainsString('SECRETA', implode("\n", $this->registro));

        foreach (array_keys($casos) as $rec) {
            $this->archivos[$rec] = ['contenido' => $this->mp4($rec), 'anunciado' => null, 'status' => 200];
        }
        $usadas = array_map(function ($pedido) {
            return $pedido->url();
        }, $this->descargas());
        $this->pasan_minutos(6);
        $this->artisan('videollamadas:conciliar-videos')->assertExitCode(0);
        $this->correr_jobs();

        foreach ($bots as $rec => $bot) {
            $this->assertSame('listo', $this->fila_de($bot)->estado, $rec);
        }
        $nuevas = array_slice($this->descargas(), count($usadas));
        $this->assertCount(3, $nuevas);
        foreach ($nuevas as $pedido) {
            $this->assertNotContains($pedido->url(), $usadas, 'Cada intento pide una URL nueva.');
        }
    }

    /**
     * CA7. Sin lugar (video de 1 GB, reserva de 5 GB, 5,5 GB libres) queda `error` sin pedir la descarga; con 7 GB libres el conciliador lo baja.
     *
     * @return void
     */
    public function test_sin_espacio_avisa_y_despues_se_recupera(): void
    {
        config(['videollamada_videos.reserva_bytes' => 5 * 1024 * 1024 * 1024]);
        $disco = new class extends EspacioEnDisco {
            /** @var float Bytes libres simulados. */
            public $bytes = 0;

            public function libre(string $ruta): float
            {
                return $this->bytes;
            }
        };
        $disco->bytes = 5.5 * 1024 * 1024 * 1024;
        $this->app->instance(EspacioEnDisco::class, $disco);

        $bot = $this->mandar_bot($this->llamada());
        $this->bot($bot, ['rec-g' => 'done']);
        $this->archivos['rec-g']['anunciado'] = 1024 * 1024 * 1024;
        $this->webhook('bot.done', $bot);
        $this->correr_jobs();

        $fila = $this->fila_de($bot);
        $this->assertSame('error', $fila->estado);
        $this->assertStringContainsString('No hay lugar en el servidor', $fila->error);
        $this->assertNotNull($fila->proximo_intento_at);
        $this->assertCount(0, $this->descargas());

        /* Se libera lugar; el archivo simulado pasa a anunciar su tamaño real (no se puede armar 1 GB en un test). */
        $disco->bytes                          = 7 * 1024 * 1024 * 1024;
        $this->archivos['rec-g']['anunciado'] = null;
        $this->pasan_minutos(6);
        $this->artisan('videollamadas:conciliar-videos')->assertExitCode(0);
        $this->correr_jobs();
        $this->assertSame('listo', $this->fila_de($bot)->estado);
    }
}
