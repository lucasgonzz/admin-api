<?php

namespace Tests\Feature\VideollamadaVideos;

use App\Models\Lead;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * CA10 a CA12: el archivo firmado, los permisos por origen y perfil, y el borrado junto con el lead.
 */
class VerElVideoTest extends BaseDeVideosDeVideollamada
{
    /**
     * Un lead con un video `listo` de llamada y otro de diagnóstico.
     *
     * @return array{lead: Lead, llamada: \App\Models\LeadCall, cuestionario_id: int, grabacion_id: int, video: \stdClass, diagnostico: \stdClass}
     */
    private function lead_con_videos(): array
    {
        $llamada = $this->llamada();
        $bot     = $this->mandar_bot($llamada);
        $lead    = $llamada->lead;
        $diag    = $this->grabacion_de_diagnostico($lead, ['recall_bot_id' => 'bot-diag-' . $lead->id, 'estado' => 'lista', 'transcripcion' => 'Texto del diagnóstico']);
        $this->bot($bot, ['rec-l-' . $lead->id => 'done']);
        $this->bot('bot-diag-' . $lead->id, ['rec-d-' . $lead->id => 'done']);
        $this->webhook('bot.done', $bot);
        $this->webhook('bot.done', 'bot-diag-' . $lead->id);
        $this->correr_jobs();

        return [
            'lead'            => $lead,
            'llamada'         => $llamada->fresh(),
            'cuestionario_id' => $diag['cuestionario_id'],
            'grabacion_id'    => $diag['grabacion_id'],
            'video'           => $this->fila_de($bot),
            'diagnostico'     => $this->fila_de('bot-diag-' . $lead->id),
        ];
    }

    /**
     * Cuerpo que manda una respuesta de archivo.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     *
     * @return string
     */
    private function cuerpo_del_archivo($respuesta): string
    {
        ob_start();
        $respuesta->baseResponse->sendContent();

        return (string) ob_get_clean();
    }

    /**
     * CA10. 200 con `Accept-Ranges`, 206 con el rango pedido, 403 sin firma o vencida y descarga con `disposition=attachment`.
     *
     * @return void
     */
    public function test_sirve_con_rangos_y_firma(): void
    {
        $armado  = $this->lead_con_videos();
        $id      = (int) $armado['video']->id;
        $archivo = Storage::disk('local')->get($armado['video']->ruta);
        $enlace  = $this->getJson('/api/admin/videollamada-videos/' . $id . '/enlace')->assertStatus(200);
        $this->assertStringContainsString('/api/admin/lead-videollamada-video/' . $id . '/file', $enlace->json('url'));
        $this->assertStringContainsString('disposition=attachment', $enlace->json('descarga_url'));
        $this->assertNotNull($enlace->json('vence_at'));

        $entero = $this->get($enlace->json('url'))->assertStatus(200);
        $entero->assertHeader('Accept-Ranges', 'bytes');
        $entero->assertHeader('Content-Type', 'video/mp4');
        $this->assertStringContainsString('private', $entero->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=0', $entero->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline', $entero->headers->get('Content-Disposition'));
        $this->assertSame($archivo, $this->cuerpo_del_archivo($entero));

        $parte = $this->get($enlace->json('url'), ['Range' => 'bytes=10-19'])->assertStatus(206);
        $parte->assertHeader('Content-Range', 'bytes 10-19/' . strlen($archivo));
        $this->assertSame(substr($archivo, 10, 10), $this->cuerpo_del_archivo($parte));

        $this->assertStringStartsWith('attachment', $this->get($enlace->json('descarga_url'))->assertStatus(200)->headers->get('Content-Disposition'));
        $this->get('/api/admin/lead-videollamada-video/' . $id . '/file')->assertStatus(403);
        $this->pasan_minutos(7 * 60);
        $this->get($enlace->json('url'))->assertStatus(403);
    }

    /**
     * CA10. Enlace y reintento: 409 si no corresponde, 404 si falta el archivo, y reintentar un `error` vigente lo deja `pendiente`.
     *
     * @return void
     */
    public function test_enlace_y_reintento(): void
    {
        $armado = $this->lead_con_videos();
        $id     = (int) $armado['video']->id;
        $this->postJson('/api/admin/videollamada-videos/' . $id . '/reintentar')->assertStatus(409)->assertJsonPath('code', 'video_no_reintentable');

        DB::table('lead_videollamada_videos')->where('id', $id)->update(['estado' => 'error', 'error' => 'algo', 'proximo_intento_at' => null]);
        $this->getJson('/api/admin/videollamada-videos/' . $id . '/enlace')->assertStatus(409)->assertJsonPath('code', 'video_no_listo');
        $this->getJson('/api/admin/lead/' . $armado['lead']->id . '/videollamada-videos?lead_call_id=' . $armado['llamada']->id)
            ->assertStatus(200)->assertJsonPath('videos.0.puede_reintentar', true)->assertJsonPath('videos.0.se_reintenta', false);
        $antes = Queue::pushed(\App\Jobs\DescargarVideoDeVideollamadaJob::class)->count();
        $this->postJson('/api/admin/videollamada-videos/' . $id . '/reintentar')->assertStatus(200)->assertJsonPath('video.estado', 'pendiente');
        $this->assertSame($antes + 1, Queue::pushed(\App\Jobs\DescargarVideoDeVideollamadaJob::class)->count());

        DB::table('lead_videollamada_videos')->where('id', $id)->update(['estado' => 'error', 'vence_at' => Carbon::now()->subMinute()]);
        $this->postJson('/api/admin/videollamada-videos/' . $id . '/reintentar')->assertStatus(409);

        $diag = (int) $armado['diagnostico']->id;
        Storage::disk('local')->delete($armado['diagnostico']->ruta);
        $this->getJson('/api/admin/videollamada-videos/' . $diag . '/enlace')->assertStatus(404);
        $this->getJson('/api/admin/videollamada-videos/999999/enlace')->assertStatus(404);
    }

    /**
     * CA11. Contrato de las listas y del texto; un admin común no ve lo del diagnóstico; «Sólo Leads» 403; sin sesión 401.
     *
     * @return void
     */
    public function test_permisos_por_origen_y_perfil(): void
    {
        $armado = $this->lead_con_videos();
        $lead   = (int) $armado['lead']->id;
        $call   = (int) $armado['llamada']->id;
        $lista  = '/api/admin/lead/' . $lead . '/videollamada-videos';
        $texto  = '/api/admin/lead/' . $lead . '/videollamada-transcripciones/';
        $diag   = (int) $armado['diagnostico']->id;

        $lucas = $this->getJson($lista)->assertStatus(200);
        $this->assertCount(2, $lucas->json('videos'));
        $this->assertSame(
            ['id', 'origen', 'lead_call_id', 'diagnostico_grabacion_id', 'estado', 'error', 'se_reintenta', 'puede_reintentar', 'bytes', 'duracion_segundos', 'grabado_at', 'listo_at'],
            array_keys($lucas->json('videos.0'))
        );
        $this->assertStringNotContainsString('lead_videollamadas', $lucas->getContent());
        $this->assertStringNotContainsString('bot-', $lucas->getContent());
        $this->assertStringNotContainsString('Hola desde', $lucas->getContent(), 'La lista no lleva el texto.');
        $origenes = array_column($lucas->json('transcripciones'), 'origen');
        sort($origenes);
        $this->assertSame(['diagnostico', 'llamada'], $origenes);
        $this->assertSame(['origen', 'id', 'fecha'], array_keys($lucas->json('transcripciones.0')));
        $this->getJson($texto . 'llamada/' . $call)->assertStatus(200)->assertJsonPath('transcripcion', (string) $armado['llamada']->transcript);
        $this->getJson($texto . 'diagnostico/' . $armado['grabacion_id'])->assertStatus(200)->assertJsonPath('transcripcion', 'Texto del diagnóstico');
        $this->getJson('/api/admin/lead/' . $this->lead()->id . '/videollamada-transcripciones/llamada/' . $call)->assertStatus(404);
        $this->getJson($texto . 'llamada/' . $this->llamada($armado['lead'])->id)->assertStatus(404);
        $this->getJson('/api/admin/lead/999999/videollamada-videos')->assertStatus(404);
        $this->assertCount(1, $this->getJson('/api/admin/cuestionarios/' . $armado['cuestionario_id'] . '/videollamada-videos')->assertStatus(200)->json('videos'));

        $this->loguear_a($this->crear_admin_del_tablero('Otro'));
        $otro = $this->getJson($lista)->assertStatus(200);
        $this->assertSame(['llamada'], array_column($otro->json('videos'), 'origen'));
        $this->assertSame(['llamada'], array_column($otro->json('transcripciones'), 'origen'));
        $this->getJson('/api/admin/videollamada-videos/' . $armado['video']->id . '/enlace')->assertStatus(200);
        $this->getJson('/api/admin/videollamada-videos/' . $diag . '/enlace')->assertStatus(404);
        $this->postJson('/api/admin/videollamada-videos/' . $diag . '/reintentar')->assertStatus(404);
        $this->getJson($texto . 'diagnostico/' . $armado['grabacion_id'])->assertStatus(404);
        $this->getJson('/api/admin/cuestionarios/' . $armado['cuestionario_id'] . '/videollamada-videos')->assertStatus(404);

        $this->loguear_a($this->crear_admin_del_tablero('Juan', true));
        foreach ([$lista, $texto . 'llamada/' . $call, '/api/admin/videollamada-videos/' . $armado['video']->id . '/enlace', '/api/admin/cuestionarios/' . $armado['cuestionario_id'] . '/videollamada-videos'] as $ruta) {
            $this->getJson($ruta)->assertStatus(403);
        }

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson($lista)->assertStatus(401);
    }

    /**
     * CA12. Borrar un lead borra filas y archivos suyos (también los de su diagnóstico) y no los de otro; un webhook posterior no vuelve a registrar.
     *
     * @return void
     */
    public function test_borrar_el_lead_borra_sus_videos(): void
    {
        $uno = $this->lead_con_videos();
        $dos = $this->lead_con_videos();
        /* La fila del diagnóstico sin lead_id también es del lead. */
        DB::table('lead_videollamada_videos')->where('id', $uno['diagnostico']->id)->update(['lead_id' => null]);

        Lead::findOrFail($uno['lead']->id)->delete();

        $this->assertSame(
            [(int) $dos['video']->id, (int) $dos['diagnostico']->id],
            array_map('intval', array_column($this->filas(), 'id'))
        );
        $this->assertFalse(Storage::disk('local')->exists($uno['video']->ruta));
        $this->assertFalse(Storage::disk('local')->exists($uno['diagnostico']->ruta));
        $this->assertTrue(Storage::disk('local')->exists($dos['video']->ruta));
        $this->assertTrue(Storage::disk('local')->exists($dos['diagnostico']->ruta));

        $this->webhook('bot.done', 'bot-diag-' . $uno['lead']->id)->assertStatus(200);
        $this->webhook('bot.done', $uno['video']->recall_bot_id)->assertStatus(200);
        $this->assertCount(2, $this->filas());
    }

    /**
     * CA12. Si el lead se borra durante la descarga, no queda archivo.
     *
     * @return void
     */
    public function test_borrar_durante_la_descarga(): void
    {
        $llamada = $this->llamada();
        $bot     = $this->mandar_bot($llamada);
        $this->bot($bot, ['rec-x' => 'done']);
        $this->webhook('bot.done', $bot);

        /* El «mientras baja»: la consulta del lugar libre es el último paso antes de la descarga. */
        $this->app->instance(\App\Services\EspacioEnDisco::class, new class((int) $llamada->lead_id) extends \App\Services\EspacioEnDisco {
            /** @var int */
            private $lead_id;

            public function __construct(int $lead_id)
            {
                $this->lead_id = $lead_id;
            }

            public function libre(string $ruta): float
            {
                Lead::findOrFail($this->lead_id)->delete();

                return 100 * 1024 * 1024 * 1024;
            }
        });
        $this->correr_jobs();

        $this->assertSame([], $this->filas());
        $this->assertCount(1, $this->descargas());
        $this->assertSame([], Storage::disk('local')->allFiles('lead_videollamadas'));
    }
}
