<?php

namespace Tests\Feature\VideollamadaVideos;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * CA1 a CA4: el alta del bot pide el video, cada bot queda registrado (también el que después se pisa) y el webhook sólo encola.
 */
class RegistroDelBotTest extends BaseDeVideosDeVideollamada
{
    /**
     * CA1. El alta manda `"video_mixed_mp4":{}` (objeto, no lista) y conserva el transcript en español, en los dos caminos.
     *
     * @return void
     */
    public function test_el_alta_pide_el_video_como_objeto(): void
    {
        $this->mandar_bot($this->llamada());
        $diagnostico = $this->diagnostico('calificado', Carbon::now()->subDay());
        $this->postJson('/api/admin/cuestionarios/' . $diagnostico['cuestionario']->id . '/grabaciones', ['meet_url' => self::MEET])->assertStatus(201);

        $altas = $this->pedidos('/api/v1/bot/');
        $this->assertCount(2, $altas);
        foreach ($altas as $alta) {
            $this->assertStringContainsString('"video_mixed_mp4":{}', $alta->body());
            $this->assertSame('es', $alta->data()['recording_config']['transcript']['provider']['recallai_streaming']['language_code']);
        }
    }

    /**
     * CA2. Mandar un bot (llamada o diagnóstico) deja una fila `esperando` con su lead, origen y bot; el programado espera desde su `join_at`.
     *
     * @return void
     */
    public function test_cada_bot_queda_registrado(): void
    {
        $llamada = $this->llamada();
        $bot     = $this->mandar_bot($llamada);

        $fila = $this->fila_de($bot);
        $this->assertSame('esperando', $fila->estado);
        $this->assertSame('llamada', $fila->origen);
        $this->assertSame((int) $llamada->lead_id, (int) $fila->lead_id);
        $this->assertSame((int) $llamada->id, (int) $fila->lead_call_id);
        $this->assertSame('pendiente', $fila->transcripcion_estado);
        $this->assertNull($fila->recall_recording_id);

        $diagnostico = $this->diagnostico('calificado', Carbon::now()->subDay());
        $inicio      = Carbon::now()->addHours(2)->startOfMinute();
        DB::table('lead_cuestionarios')->where('id', $diagnostico['cuestionario']->id)->update(['reunion_inicio' => $inicio, 'reunion_meet_url' => self::MEET]);
        $respuesta = $this->postJson('/api/admin/cuestionarios/' . $diagnostico['cuestionario']->id . '/grabaciones', []);
        $respuesta->assertStatus(201);

        $fila = $this->fila_de('bot-2');
        $this->assertSame('diagnostico', $fila->origen);
        $this->assertSame((int) $respuesta->json('grabacion.id'), (int) $fila->diagnostico_grabacion_id);
        $this->assertSame((int) $diagnostico['lead']->id, (int) $fila->lead_id);
        $this->assertSame('no_aplica', $fila->transcripcion_estado);
        $this->assertSame($inicio->toDateTimeString(), $fila->esperar_desde);
    }

    /**
     * CA2. Si el registro falla, el bot igual se manda y la respuesta es la de siempre.
     *
     * @return void
     */
    public function test_un_registro_que_falla_no_frena_al_bot(): void
    {
        $this->app->instance(\App\Services\VideoDeVideollamadaService::class, new class extends \App\Services\VideoDeVideollamadaService {
            public function registrar_bot(string $origen, string $bot_id, $lead_id, $lead_call_id, $grabacion_id, $esperar_desde): void
            {
                throw new \RuntimeException('registro roto');
            }
        });

        $llamada = $this->llamada();
        $this->assertSame('bot-1', $this->mandar_bot($llamada));

        $diagnostico = $this->diagnostico('calificado', Carbon::now()->subDay());
        $this->postJson('/api/admin/cuestionarios/' . $diagnostico['cuestionario']->id . '/grabaciones', ['meet_url' => self::MEET])
            ->assertStatus(201)->assertJsonPath('grabacion.estado', 'programado');
    }

    /**
     * CA3. Dos bots en la misma llamada dejan dos filas; el `bot.done` del primero (ya pisado) guarda su video en ese lead y el segundo no lo reemplaza.
     *
     * @return void
     */
    public function test_un_bot_pisado_conserva_su_video(): void
    {
        $llamada = $this->llamada();
        $primero = $this->mandar_bot($llamada);
        $segundo = $this->mandar_bot($llamada->fresh());
        $this->assertNotSame($primero, $segundo);
        $this->assertCount(2, $this->filas(['lead_call_id' => $llamada->id]));

        $this->bot($primero, ['rec-a' => 'done']);
        $this->bot($segundo, ['rec-b' => 'done']);
        $this->webhook('bot.done', $primero)->assertStatus(200);
        $this->correr_jobs();
        $this->webhook('bot.done', $segundo)->assertStatus(200);
        $this->correr_jobs();

        $uno = $this->fila_de($primero);
        $dos = $this->fila_de($segundo);
        $this->assertSame(['listo', 'listo'], [$uno->estado, $dos->estado]);
        $this->assertSame((int) $llamada->lead_id, (int) $uno->lead_id);
        $this->assertNotSame($uno->ruta, $dos->ruta);
        $this->assertSame($this->mp4('rec-a'), \Illuminate\Support\Facades\Storage::disk('local')->get($uno->ruta));
    }

    /**
     * CA4. `bot.done` sólo encola en `database` / `videollamadas-video`, no baja nada en el pedido; repetido 3 veces no duplica filas. Un bot que no
     * estaba registrado (mandado antes del deploy) se registra desde la llamada.
     *
     * @return void
     */
    public function test_el_webhook_solo_encola_y_no_duplica(): void
    {
        $this->llamada(null, ['recall_bot_id' => 'bot-viejo']);
        $this->bot('bot-viejo', ['rec-v' => 'done']);

        for ($i = 0; $i < 3; $i++) {
            $this->webhook('bot.done', 'bot-viejo')->assertStatus(200);
        }

        $this->assertCount(1, $this->filas());
        $this->assertCount(0, $this->pedidos('.mp4'), 'El video no se baja dentro del webhook.');
        $jobs = Queue::pushed(\App\Jobs\BuscarVideosDelBotJob::class);
        $this->assertGreaterThanOrEqual(1, $jobs->count());
        $this->assertSame('database', $jobs->first()->connection);
        $this->assertSame(self::COLA, $jobs->first()->queue);

        $this->correr_jobs();
        $this->assertCount(1, $this->filas());
        $this->assertSame('listo', $this->fila_de('bot-viejo')->estado);
        $descarga = Queue::pushed(\App\Jobs\DescargarVideoDeVideollamadaJob::class);
        $this->assertCount(1, $descarga);
        $this->assertSame('database', $descarga->first()->connection);
        $this->assertSame(self::COLA, $descarga->first()->queue);
    }

    /**
     * CA4. La transcripción se guarda aunque falle el video, y el video se encola aunque no haya transcripción. `bot.fatal` y `bot.call_ended` también
     * encolan la búsqueda.
     *
     * @return void
     */
    public function test_video_y_transcripcion_son_independientes(): void
    {
        $llamada = $this->llamada();
        $bot     = $this->mandar_bot($llamada);
        $this->bot($bot, ['rec-1' => 'done']);
        $this->archivos['rec-1']['status'] = 503;
        $this->webhook('bot.done', $bot)->assertStatus(200);
        $this->correr_jobs();
        $this->assertSame('Lucas: Hola desde ' . $bot, (string) $llamada->fresh()->transcript);
        $this->assertSame('error', $this->fila_de($bot)->estado);

        $otra = $this->llamada();
        $dos  = $this->mandar_bot($otra);
        $this->bot($dos, ['rec-2' => 'done'], ['transcript_http' => 503]);
        $this->webhook('bot.done', $dos)->assertStatus(200);
        $this->correr_jobs();
        $this->assertNull($otra->fresh()->transcript);
        $this->assertSame('listo', $this->fila_de($dos)->estado);
        $this->assertSame('pendiente', $this->fila_de($dos)->transcripcion_estado);

        $antes = Queue::pushed(\App\Jobs\BuscarVideosDelBotJob::class)->count();
        $this->webhook('bot.fatal', $dos)->assertStatus(200);
        $this->webhook('bot.call_ended', $dos)->assertStatus(200);
        $this->assertSame($antes + 2, Queue::pushed(\App\Jobs\BuscarVideosDelBotJob::class)->count());
    }
}
