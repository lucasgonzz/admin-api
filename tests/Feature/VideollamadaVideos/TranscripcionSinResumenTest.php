<?php

namespace Tests\Feature\VideollamadaVideos;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * CA16 a CA19: se guarda la transcripción y no se arma resumen ni ninguno de sus efectos.
 */
class TranscripcionSinResumenTest extends BaseDeVideosDeVideollamada
{
    /** Separador entre grabaciones de una misma llamada. */
    const SEPARADOR = '--- Otra grabación de la misma llamada ---';

    /**
     * CA16. Con DeepSeek configurado y con la clave vacía: transcripción, `completada`, sin resumen, lead en `closer_activo` y ningún efecto.
     *
     * @return void
     */
    public function test_la_llamada_guarda_la_transcripcion_sin_llamar_al_modelo(): void
    {
        foreach (['sk-con-clave', ''] as $clave) {
            config(['services.deepseek.api_key' => $clave]);
            $llamada = $this->llamada();
            $bot     = $this->mandar_bot($llamada);
            $this->bot($bot, ['rec-' . $bot => 'done']);
            $socios  = DB::table('lead_partners')->count();
            $textos  = count($this->whatsapp->textos);
            $mensajes = DB::table('lead_messages')->where('lead_id', $llamada->lead_id)->count();

            $this->webhook('bot.done', $bot)->assertStatus(200);

            $llamada->refresh();
            $this->assertSame('Lucas: Hola desde ' . $bot, (string) $llamada->transcript);
            $this->assertSame('completada', (string) $llamada->estado);
            $this->assertNull($llamada->call_summary);
            $this->assertSame('closer_activo', (string) $llamada->lead->fresh()->status);
            $this->assertSame($socios, DB::table('lead_partners')->count());
            $this->assertSame($textos, count($this->whatsapp->textos));
            $this->assertSame($mensajes, DB::table('lead_messages')->where('lead_id', $llamada->lead_id)->count());
            $this->assertCount(0, $this->pedidos('api.deepseek.com'));
            $this->assertSame('guardada', $this->fila_de($bot)->transcripcion_estado);
        }
    }

    /**
     * CA17. La grabación de un diagnóstico queda `lista` con transcripción y `resumen` null, sin pedidos al modelo; la reunión queda realizada.
     *
     * @return void
     */
    public function test_el_diagnostico_queda_listo_sin_resumen(): void
    {
        $diagnostico = $this->diagnostico('calificado', Carbon::now()->subDay());
        $id          = (int) $diagnostico['cuestionario']->id;
        $this->postJson('/api/admin/cuestionarios/' . $id . '/grabaciones', ['meet_url' => self::MEET])->assertStatus(201);
        $this->bot('bot-1', ['rec-1' => 'done']);
        $grabacion_id = (int) DB::table('diagnostico_grabaciones')->where('lead_cuestionario_id', $id)->value('id');

        app(\App\Services\Diagnostico\DiagnosticoGrabacionService::class)->procesar($grabacion_id);

        $fila = DB::table('diagnostico_grabaciones')->where('id', $grabacion_id)->first();
        $this->assertSame('lista', $fila->estado);
        $this->assertSame('Lucas: Hola desde bot-1', $fila->transcripcion);
        $this->assertNull($fila->resumen);
        $this->assertNotNull(DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_realizada_at'));
        $this->assertCount(1, $this->filas_de_evento((int) $diagnostico['lead']->id, \App\Models\LeadEventoMeta::CANAL_WEB, 'Schedule'));
        $this->assertCount(0, $this->pedidos('api.deepseek.com'));
    }

    /**
     * CA18. Un resumen viejo se conserva; un segundo bot con otro texto suma; el mismo webhook dos veces no duplica; el bot pisado también queda.
     *
     * @return void
     */
    public function test_conserva_resumenes_y_suma_textos(): void
    {
        $llamada = $this->llamada(null, ['call_summary' => ['resumen_general' => 'Resumen viejo']]);
        $primero = $this->mandar_bot($llamada);
        $segundo = $this->mandar_bot($llamada->fresh());
        $this->bot($primero, ['rec-1' => 'done'], ['texto' => 'primera parte']);
        $this->bot($segundo, ['rec-2' => 'done'], ['texto' => 'segunda parte']);

        $this->webhook('bot.done', $segundo);
        $this->webhook('bot.done', $segundo);
        $this->assertSame('Lucas: segunda parte', (string) $llamada->fresh()->transcript);

        /* El primero ya está pisado en la llamada. */
        $this->webhook('bot.done', $primero);
        $this->webhook('bot.done', $primero);
        $this->correr_jobs();

        $llamada->refresh();
        $this->assertSame("Lucas: segunda parte\n\n" . self::SEPARADOR . "\n\nLucas: primera parte", (string) $llamada->transcript);
        $this->assertSame(['resumen_general' => 'Resumen viejo'], $llamada->call_summary);
    }

    /**
     * CA19. Sin webhook el conciliador guarda la transcripción; ante un 503 sigue `pendiente` y la guarda en la próxima vuelta; sin transcripción
     * queda `sin_texto` y no se vuelve a pedir.
     *
     * @return void
     */
    public function test_el_conciliador_guarda_la_transcripcion(): void
    {
        $llamada = $this->llamada();
        $bot     = $this->mandar_bot($llamada);
        $muda    = $this->llamada();
        $sin     = $this->mandar_bot($muda);
        $this->bot($bot, ['rec-1' => 'done'], ['transcript_http' => 503]);
        $this->bot($sin, []);

        $this->artisan('videollamadas:conciliar-videos')->assertExitCode(0);
        $this->correr_jobs();
        $this->assertNull($llamada->fresh()->transcript);
        $this->assertSame('pendiente', $this->fila_de($bot)->transcripcion_estado);
        $this->assertSame('sin_texto', $this->fila_de($sin)->transcripcion_estado);
        $consultas = count($this->pedidos('/bot/' . $sin . '/'));

        $this->bots[$bot]['transcript_http'] = 200;
        $this->pasan_minutos(11);
        $this->artisan('videollamadas:conciliar-videos')->assertExitCode(0);
        $this->correr_jobs();

        $this->assertSame('Lucas: Hola desde ' . $bot, (string) $llamada->fresh()->transcript);
        $this->assertSame('closer_activo', (string) $llamada->lead->fresh()->status);
        $this->assertSame('guardada', $this->fila_de($bot)->transcripcion_estado);
        $this->assertCount($consultas, $this->pedidos('/bot/' . $sin . '/'), 'Sin texto no se vuelve a pedir.');
    }
}
