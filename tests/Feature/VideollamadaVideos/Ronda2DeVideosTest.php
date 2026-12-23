<?php

namespace Tests\Feature\VideollamadaVideos;

use App\Jobs\ProcesarGrabacionDelDiagnosticoJob;
use App\Models\Lead;
use App\Models\LeadCall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Ronda 2 de la revisión de videollamada-grabar-video: la transcripción que llega tarde no revive leads cerrados o en pausa, la del diagnóstico cancelado
 * o caído no se pierde y una descarga con la ficha vencida no toca el archivo de la vigente.
 */
class Ronda2DeVideosTest extends BaseDeVideosDeVideollamada
{
    /** Estados de lead que una transcripción tardía no puede mover. */
    const ESTADOS_QUIETOS = ['cerrado_ganado', 'cerrado_perdido', 'en_pausa'];

    /**
     * Una llamada con bot de un lead en un estado sin seguimientos, con su oportunidad del embudo todavía abierta.
     *
     * @param string $estado Estado del lead.
     *
     * @return array{llamada: LeadCall, bot: string, oportunidades: array<int, array<string, mixed>>}
     */
    private function llamada_de_un_lead_quieto(string $estado): array
    {
        $lead = $this->lead();
        $lead->update(['status' => 'closer_activo']);
        $llamada = $this->llamada($lead->fresh());
        $bot     = $this->mandar_bot($llamada);
        DB::table('leads')->where('id', $lead->id)->update(['status' => $estado]);
        $this->bot($bot, ['rec-' . $bot => 'done']);
        $oportunidades = $this->oportunidades((int) $lead->id);
        $this->assertCount(1, $oportunidades, 'Precondición: hay una oportunidad abierta.');

        return ['llamada' => $llamada, 'bot' => $bot, 'oportunidades' => $oportunidades];
    }

    /**
     * Oportunidades de un lead con su etapa.
     *
     * @param int $lead_id Lead.
     *
     * @return array<int, array<string, mixed>>
     */
    private function oportunidades(int $lead_id): array
    {
        return DB::table('pipeline_opportunities')->where('lead_id', $lead_id)->orderBy('id')->get(['id', 'stage_id'])
            ->map(function ($fila) {
                return (array) $fila;
            })->all();
    }

    /**
     * Comprueba que la transcripción quedó y que ni el lead ni su tarjeta se movieron.
     *
     * @param array<string, mixed> $armado Salida de {@see llamada_de_un_lead_quieto()}.
     * @param string               $estado Estado que tiene que conservar.
     *
     * @return void
     */
    private function assert_guardada_sin_mover(array $armado, string $estado): void
    {
        $llamada = $armado['llamada']->fresh();
        $this->assertSame('Lucas: Hola desde ' . $armado['bot'], (string) $llamada->transcript, $estado);
        $this->assertSame('completada', (string) $llamada->estado, $estado);
        $this->assertSame($estado, (string) Lead::findOrFail($llamada->lead_id)->status);
        $this->assertSame($armado['oportunidades'], $this->oportunidades((int) $llamada->lead_id), $estado . ': la tarjeta no se mueve.');
    }

    /**
     * Por webhook: un lead ganado, perdido o en pausa conserva estado y tarjeta.
     *
     * @return void
     */
    public function test_la_transcripcion_no_revive_un_lead_cerrado_por_webhook(): void
    {
        foreach (self::ESTADOS_QUIETOS as $estado) {
            $armado = $this->llamada_de_un_lead_quieto($estado);
            $this->webhook('bot.done', $armado['bot'])->assertStatus(200);
            $this->correr_jobs();
            $this->assert_guardada_sin_mover($armado, $estado);
        }
    }

    /**
     * Por conciliador y por rescate (que llegan tarde): igual.
     *
     * @return void
     */
    public function test_la_transcripcion_tardia_no_revive_por_conciliador_ni_rescate(): void
    {
        $conciliada = $this->llamada_de_un_lead_quieto('cerrado_perdido');
        $this->artisan('videollamadas:conciliar-videos')->assertExitCode(0);
        $this->correr_jobs();
        $this->assert_guardada_sin_mover($conciliada, 'cerrado_perdido');

        $rescatada = $this->llamada_de_un_lead_quieto('cerrado_ganado');
        DB::table('lead_videollamada_videos')->where('recall_bot_id', $rescatada['bot'])->delete();
        $this->artisan('videollamadas:rescatar-videos', ['--aplicar' => true])->assertExitCode(0);
        $this->correr_jobs();
        $this->assert_guardada_sin_mover($rescatada, 'cerrado_ganado');
    }

    /**
     * Comprueba la transcripción de un diagnóstico que terminó mal: queda el texto, sin reabrir, sin encolar el procesado ni dar la reunión por hecha, y
     * la API del lead la lista y la entrega.
     *
     * @param Lead                                               $lead   Lead.
     * @param array{cuestionario_id: int, grabacion_id: int}     $diag   Grabación.
     * @param string                                             $estado Estado que conserva.
     * @param string                                             $bot    Bot.
     *
     * @return void
     */
    private function assert_texto_del_diagnostico(Lead $lead, array $diag, string $estado, string $bot): void
    {
        $fila = DB::table('diagnostico_grabaciones')->where('id', $diag['grabacion_id'])->first();
        $this->assertSame('Lucas: Hola desde ' . $bot, $fila->transcripcion);
        $this->assertSame($estado, $fila->estado);
        Queue::assertNotPushed(ProcesarGrabacionDelDiagnosticoJob::class);
        $this->assertNull(DB::table('lead_cuestionarios')->where('id', $diag['cuestionario_id'])->value('reunion_realizada_at'));
        $this->assertSame('demo_realizada', (string) $lead->fresh()->status);

        $lista = $this->getJson('/api/admin/lead/' . $lead->id . '/videollamada-videos')->assertStatus(200);
        $this->assertContains($diag['grabacion_id'], array_column($lista->json('transcripciones'), 'id'));
        $this->getJson('/api/admin/lead/' . $lead->id . '/videollamada-transcripciones/diagnostico/' . $diag['grabacion_id'])
            ->assertStatus(200)->assertJsonPath('transcripcion', 'Lucas: Hola desde ' . $bot);
    }

    /**
     * Lucas sacó el bot en plena llamada (`cancelado`) y después llega `bot.done`: se guarda el texto. Una falla momentánea se reintenta.
     *
     * @return void
     */
    public function test_el_diagnostico_cancelado_conserva_su_transcripcion(): void
    {
        $lead = $this->lead();
        $diag = $this->grabacion_de_diagnostico($lead, ['estado' => 'cancelado', 'recall_bot_id' => 'bot-c']);
        $this->bot('bot-c', ['rec-c' => 'done'], ['transcript_http' => 503]);

        $this->webhook('bot.done', 'bot-c')->assertStatus(200);
        $this->correr_jobs();
        $this->assertNull(DB::table('diagnostico_grabaciones')->where('id', $diag['grabacion_id'])->value('transcripcion'));

        $this->bots['bot-c']['transcript_http'] = 200;
        $this->pasan_minutos(11);
        $this->artisan('videollamadas:conciliar-videos')->assertExitCode(0);
        $this->correr_jobs();
        $this->assert_texto_del_diagnostico($lead, $diag, 'cancelado', 'bot-c');
    }

    /**
     * El bot da `fatal` (la grabación queda `error`) y después `done`: se guarda el texto sin reabrirla.
     *
     * @return void
     */
    public function test_el_diagnostico_caido_conserva_su_transcripcion(): void
    {
        $lead = $this->lead();
        $diag = $this->grabacion_de_diagnostico($lead, ['estado' => 'en_la_llamada', 'recall_bot_id' => 'bot-f']);
        $this->bot('bot-f', [], ['codigo' => 'fatal']);
        $this->webhook('bot.fatal', 'bot-f')->assertStatus(200);
        $this->correr_jobs();

        $this->bot('bot-f', ['rec-f' => 'done']);
        $this->webhook('bot.done', 'bot-f')->assertStatus(200);
        $this->correr_jobs();
        $this->assert_texto_del_diagnostico($lead, $diag, 'error', 'bot-f');
    }

    /**
     * Si la ficha cambió mientras bajaba (otro job ya dejó el archivo), la descarga vieja no lo pisa ni borra la carpeta.
     *
     * @return void
     */
    public function test_una_descarga_con_la_ficha_vencida_no_toca_el_archivo(): void
    {
        $llamada = $this->llamada();
        $bot     = $this->mandar_bot($llamada);
        $this->bot($bot, ['rec-z' => 'done']);
        $this->webhook('bot.done', $bot);

        /* «Mientras baja»: otro job toma una ficha nueva y termina primero. */
        $this->app->instance(\App\Services\EspacioEnDisco::class, new class extends \App\Services\EspacioEnDisco {
            public function libre(string $ruta): float
            {
                $video = DB::table('lead_videollamada_videos')->first();
                $final = 'lead_videollamadas/' . $video->lead_id . '/' . $video->id . '/video.mp4';
                Storage::disk('local')->put($final, 'archivo del job vigente');
                DB::table('lead_videollamada_videos')->where('id', $video->id)
                    ->update(['intento' => $video->intento + 1, 'estado' => 'listo', 'disco' => 'local', 'ruta' => $final]);

                return 100 * 1024 * 1024 * 1024;
            }
        });
        $this->correr_jobs();

        $fila = $this->fila_de($bot);
        $this->assertSame('listo', $fila->estado);
        $this->assertTrue(Storage::disk('local')->exists($fila->ruta), 'No se borra la carpeta del vigente.');
        $this->assertSame('archivo del job vigente', Storage::disk('local')->get($fila->ruta));
        $this->assertSame([], Storage::disk('local')->files('lead_videollamadas/tmp'));
    }
}
