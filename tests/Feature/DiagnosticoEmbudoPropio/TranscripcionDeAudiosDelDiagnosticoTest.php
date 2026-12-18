<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Jobs\TranscribePersonalAudioJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * U6 de la misión diagnostico-embudo-propio: los audios del WhatsApp personal que son de un diagnóstico se transcriben aunque el interruptor general de
 * audios salientes (`WHATSAPP_OUTBOUND_AUDIO_TRANSCRIPTION`) esté apagado, siempre que haya clave de OpenAI. Criterio CA14 del PLAN.
 *
 * Privacidad: los audios de chats personales que NO son de un diagnóstico siguen sin ir a OpenAI. Ese «no» tiene control positivo en cada test (el mismo
 * escenario con el teléfono del diagnóstico sí encola), para que el cero no pueda ser un código que nunca corre. Nunca se llama a OpenAI de verdad:
 * `Http::fake()` (lo arma la base) contesta y los tests cuentan los pedidos.
 *
 * 🔴 Hoy están EN ROJO: los tres gates (webhook, envío de Lucas y job) miran sólo `is_enabled()` del interruptor, así que con el interruptor apagado
 * ningún audio de un diagnóstico se encola ni se transcribe.
 */
class TranscripcionDeAudiosDelDiagnosticoTest extends BaseDeLosAudiosDelDiagnostico
{
    /**
     * Interruptor apagado y clave cargada (como producción), y un diagnóstico del teléfono de siempre (TEL_CLIENTE).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->transcripcion(false);
        $this->crear_cuestionario(['telefono' => self::TEL_CLIENTE]);
    }

    /**
     * Cantidad de jobs de transcripción encolados.
     *
     * @return int
     */
    private function jobs_encolados(): int
    {
        return Queue::pushed(TranscribePersonalAudioJob::class)->count();
    }

    /**
     * CA14 (a): un audio entrante sin texto desde el teléfono de un diagnóstico encola UN job con el id de la fila, en la conexión `database`, y el
     * webhook no sale a la red.
     *
     * @return void
     */
    public function test_audio_entrante_de_un_diagnostico_encola_con_el_interruptor_apagado(): void
    {
        $this->postear_al_webhook($this->audio_entrante(self::TEL_CLIENTE_WA, 'wamid.U6.DIAG1'))->assertOk();

        $fila = DB::table('whatsapp_personal_messages')->where('whatsapp_message_id', 'wamid.U6.DIAG1')->first();
        $this->assertNotNull($fila, 'El audio tiene que guardarse.');
        $this->assertSame('audio', $fila->tipo);

        Queue::assertPushed(TranscribePersonalAudioJob::class, 1);
        Queue::assertPushed(TranscribePersonalAudioJob::class, function ($job) use ($fila) {
            return (int) $job->message_id === (int) $fila->id && $job->connection === 'database';
        });
        $this->assertSame(0, $this->pedidos_http(), 'El webhook no sale a la red: la transcripción es del job.');
    }

    /**
     * CA14 (b), privacidad: el mismo audio desde un teléfono SIN diagnóstico no encola nada. El primer audio (del diagnóstico) es el control positivo.
     *
     * @return void
     */
    public function test_audio_de_un_chat_sin_diagnostico_no_encola(): void
    {
        $this->postear_al_webhook($this->audio_entrante(self::TEL_CLIENTE_WA, 'wamid.U6.CONTROL'))->assertOk();
        $this->assertSame(1, $this->jobs_encolados(), 'Control positivo: el del diagnóstico sí se encola.');

        $this->postear_al_webhook($this->audio_entrante(ltrim(self::TEL_AJENO, '+'), 'wamid.U6.AJENO'))->assertOk();

        $this->assertNotNull(DB::table('whatsapp_personal_messages')->where('whatsapp_message_id', 'wamid.U6.AJENO')->first(), 'El audio ajeno se guarda igual.');
        $this->assertSame(1, $this->jobs_encolados(), 'El audio de un chat sin diagnóstico no se manda a transcribir.');
        $this->assertSame(0, $this->pedidos_a_openai());
    }

    /**
     * CA14 (c): sin clave de OpenAI no se encola, ni siquiera de un diagnóstico.
     *
     * @return void
     */
    public function test_sin_clave_no_encola(): void
    {
        $this->transcripcion(false, null);

        $this->postear_al_webhook($this->audio_entrante(self::TEL_CLIENTE_WA, 'wamid.U6.SINCLAVE'))->assertOk();

        $this->assertSame(0, $this->jobs_encolados());
    }

    /**
     * El interruptor propio del diagnóstico (`cuestionario.transcribir_audios`) apagado corta la transcripción de los audios de diagnósticos.
     *
     * @return void
     */
    public function test_el_interruptor_del_diagnostico_apagado_no_encola(): void
    {
        config(['cuestionario.transcribir_audios' => false]);

        $this->postear_al_webhook($this->audio_entrante(self::TEL_CLIENTE_WA, 'wamid.U6.APAGADO'))->assertOk();

        $this->assertSame(0, $this->jobs_encolados());
    }

    /**
     * Un diagnóstico eliminado (borrado lógico) deja de justificar la transcripción de ese teléfono.
     *
     * @return void
     */
    public function test_un_diagnostico_eliminado_no_habilita_la_transcripcion(): void
    {
        DB::table('lead_cuestionarios')->update(['eliminado_at' => '2026-12-11 09:00:00']);

        $this->postear_al_webhook($this->audio_entrante(self::TEL_CLIENTE_WA, 'wamid.U6.ELIMINADO'))->assertOk();

        $this->assertSame(0, $this->jobs_encolados());
    }

    /**
     * El teléfono se compara por los últimos 10 dígitos: un diagnóstico guardado sin código de país habilita el chat `+549…`.
     *
     * @return void
     */
    public function test_el_telefono_se_compara_por_los_ultimos_diez_digitos(): void
    {
        DB::table('lead_cuestionarios')->update(['telefono' => '3412345678']);

        $this->postear_al_webhook($this->audio_entrante(self::TEL_CLIENTE_WA, 'wamid.U6.DIEZ'))->assertOk();

        $this->assertSame(1, $this->jobs_encolados());
    }

    /**
     * CA14 (d): el audio que Lucas manda desde la conversación del diagnóstico también encola la transcripción con el interruptor apagado.
     *
     * @return void
     */
    public function test_el_audio_de_lucas_desde_la_conversacion_encola(): void
    {
        Storage::fake('local');
        $cuestionario = DB::table('lead_cuestionarios')->orderByDesc('id')->first();
        $this->abrir_ventana(self::TEL_CLIENTE);
        $this->fakear_http($this->stub_de_envio_de_audio());

        $respuesta = $this->subir_audio((int) $cuestionario->id);

        $respuesta->assertStatus(200);
        $id = (int) $respuesta->json('mensaje_id');
        Queue::assertPushed(TranscribePersonalAudioJob::class, function ($job) use ($id) {
            return (int) $job->message_id === $id && $job->connection === 'database';
        });
    }

    /**
     * CA14 (e): el job de un audio de un diagnóstico llama a OpenAI y deja el texto en `cuerpo`, con el interruptor apagado.
     *
     * @return void
     */
    public function test_el_job_transcribe_el_audio_de_un_diagnostico(): void
    {
        $this->fakear_http($this->stubs_de_la_transcripcion());
        $id = $this->audio_sin_texto(['chat_telefono' => self::TEL_CLIENTE]);

        $this->correr_el_job($id);

        $this->assertSame('texto transcripto del diagnóstico', $this->cuerpo_guardado($id));
        $this->assertSame(1, $this->pedidos_a_openai());
    }

    /**
     * CA14 (f), privacidad: el job de un audio de un chat SIN diagnóstico no baja el audio ni llama a OpenAI, aunque alguien lo encole por error. El
     * audio del diagnóstico del mismo escenario es el control positivo.
     *
     * @return void
     */
    public function test_el_job_de_un_chat_sin_diagnostico_no_sale_a_la_red(): void
    {
        $this->fakear_http($this->stubs_de_la_transcripcion());

        $control = $this->audio_sin_texto(['chat_telefono' => self::TEL_CLIENTE]);
        $this->correr_el_job($control);
        $this->assertSame(1, $this->pedidos_a_openai(), 'Control positivo: el del diagnóstico sí se transcribe.');

        $ajeno = $this->audio_sin_texto(['chat_telefono' => self::TEL_AJENO]);
        $this->correr_el_job($ajeno);

        $this->assertNull($this->cuerpo_guardado($ajeno), 'El audio ajeno queda sin transcribir.');
        $this->assertSame(1, $this->pedidos_a_openai(), 'Ningún pedido más a OpenAI por el chat ajeno.');
    }

    /**
     * Compatibilidad: con el interruptor general prendido (como antes de la misión) un chat sin diagnóstico sigue encolando y transcribiendo.
     *
     * @return void
     */
    public function test_con_el_interruptor_general_prendido_todo_sigue_igual(): void
    {
        $this->transcripcion(true);
        $this->fakear_http($this->stubs_de_la_transcripcion());

        $this->postear_al_webhook($this->audio_entrante(ltrim(self::TEL_AJENO, '+'), 'wamid.U6.GENERAL'))->assertOk();
        $this->assertSame(1, $this->jobs_encolados());

        $id = $this->audio_sin_texto(['chat_telefono' => self::TEL_AJENO]);
        $this->correr_el_job($id);

        $this->assertSame('texto transcripto del diagnóstico', $this->cuerpo_guardado($id));
    }
}
