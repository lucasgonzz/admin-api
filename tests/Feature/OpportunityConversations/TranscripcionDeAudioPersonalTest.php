<?php

namespace Tests\Feature\OpportunityConversations;

use App\Jobs\TranscribePersonalAudioJob;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\WhatsappPersonal\BaseDelNumeroPersonal;

/**
 * CA10 — Transcripción de respaldo del audio del WhatsApp personal. Cuando llega un audio sin la transcripción de Kapso y la
 * transcripción está habilitada, el webhook (sin salir a la red) encola `TranscribePersonalAudioJob` en la conexión `database`;
 * el job baja el audio con la clave PERSONAL, lo transcribe y guarda el texto en `cuerpo` sin pisar uno existente.
 *
 * Reutiliza la base del número personal (reloj, `Http::fake()`, `Queue::fake()`, config y webhook firmado).
 *
 * Contrato que fija el test del job: `new TranscribePersonalAudioJob(int $message_id)` con la propiedad pública `$message_id`
 * y un `handle()` que se resuelve por el contenedor y no lanza nunca.
 */
class TranscripcionDeAudioPersonalTest extends BaseDelNumeroPersonal
{
    /** Carpeta de temporales donde el job escribe el audio mientras lo transcribe. */
    private function carpeta_temporal(): string
    {
        return storage_path('app/tmp');
    }

    /**
     * Prende o apaga la transcripción (interruptor + clave de OpenAI).
     *
     * @param bool $habilitada Estado deseado.
     *
     * @return void
     */
    private function transcripcion(bool $habilitada): void
    {
        config([
            'services.openai_transcription.enabled' => $habilitada,
            'services.openai_transcription.api_key' => $habilitada ? 'clave-openai-de-prueba' : null,
        ]);
    }

    /**
     * Eco de un audio de Lucas (WhatsApp Web / app) con o sin la transcripción de Kapso.
     *
     * @param string      $wamid      Id del mensaje.
     * @param string      $origen     `business_app`, `history_sync`…
     * @param string|null $transcript Texto de Kapso (null = sin transcripción).
     *
     * @return array<string, mixed>
     */
    private function eco_de_audio(string $wamid, string $origen = 'business_app', ?string $transcript = null): array
    {
        $payload = $this->eco(self::TEL_CLIENTE_WA, '', $wamid, $origen, null, 'whatsapp.message.received');

        $payload['message']['type']  = 'audio';
        $payload['message']['audio'] = ['id' => 'MEDIA-AUD-1', 'mime_type' => 'audio/ogg; codecs=opus'];
        unset($payload['message']['text']);
        $payload['message']['kapso']['has_media'] = true;

        if ($transcript !== null) {
            $payload['message']['kapso']['transcript'] = ['text' => $transcript];
        }

        return $payload;
    }

    /**
     * Fila del mensaje por su wamid.
     *
     * @param string $wamid Id del mensaje.
     *
     * @return object|null
     */
    private function fila(string $wamid)
    {
        return DB::table('whatsapp_personal_messages')->where('whatsapp_message_id', $wamid)->first();
    }

    /**
     * Un audio personal ya guardado, sin transcripción, listo para que el job lo procese.
     *
     * @param array<string, mixed> $campos Columnas a pisar.
     *
     * @return int Id del mensaje.
     */
    private function audio_sin_texto(array $campos = []): int
    {
        return $this->sembrar_mensaje(array_merge([
            'direccion' => 'out', 'origen' => 'business_app', 'estado' => 'enviado', 'tipo' => 'audio', 'cuerpo' => null,
            'media_id' => 'MEDIA-AUD-1', 'media_mime' => 'audio/ogg', 'media_filename' => 'audio.ogg',
        ], $campos));
    }

    /**
     * Corre el `handle()` del job como lo haría la cola (dependencias por el contenedor).
     *
     * @param int $id Id del mensaje.
     *
     * @return void
     */
    private function correr_el_job(int $id): void
    {
        $this->assertTrue(class_exists(TranscribePersonalAudioJob::class), 'Falta App\\Jobs\\TranscribePersonalAudioJob.');

        $job = new TranscribePersonalAudioJob($id);
        app()->call([$job, 'handle']);
    }

    /**
     * CA10 (a) — Un eco `business_app` de audio sin `kapso.transcript` con la transcripción habilitada encola UN job con el
     * id de la fila, en la conexión `database`, y el webhook NO hace ningún pedido HTTP.
     *
     * @return void
     */
    public function test_eco_de_audio_sin_transcripcion_encola(): void
    {
        $this->crear_personal();
        $this->transcripcion(true);

        $this->postear_al_webhook($this->eco_de_audio('wamid.AUD1'))->assertOk();

        $fila = $this->fila('wamid.AUD1');
        $this->assertNotNull($fila, 'El audio tiene que guardarse.');
        $this->assertSame('audio', $fila->tipo);
        $this->assertTrue($fila->cuerpo === null || trim((string) $fila->cuerpo) === '');

        Queue::assertPushed(TranscribePersonalAudioJob::class, 1);
        Queue::assertPushed(TranscribePersonalAudioJob::class, function ($job) use ($fila) {
            return (int) $job->message_id === (int) $fila->id && $job->connection === 'database';
        });

        $this->assertSame(0, $this->pedidos_http(), 'El webhook no sale a la red: la transcripción es del job.');
    }

    /**
     * CA10 (b) — No se encola con transcript de Kapso, con la transcripción deshabilitada ni con `history_sync`. El primer
     * audio (control positivo) sí se encola: así el «cero» de los demás no puede ser un job que no existe.
     *
     * @return void
     */
    public function test_no_encola_con_transcript_deshabilitado_o_history_sync(): void
    {
        $this->crear_personal();
        $this->transcripcion(true);

        // Control positivo.
        $this->postear_al_webhook($this->eco_de_audio('wamid.CTRL'))->assertOk();
        Queue::assertPushed(TranscribePersonalAudioJob::class, 1);

        // Con transcript de Kapso.
        $this->postear_al_webhook($this->eco_de_audio('wamid.CON', 'business_app', 'texto de kapso'))->assertOk();
        $this->assertSame('texto de kapso', $this->fila('wamid.CON')->cuerpo);

        // Historial sincronizado.
        $this->postear_al_webhook($this->eco_de_audio('wamid.HIST', 'history_sync'))->assertOk();
        $this->assertNotNull($this->fila('wamid.HIST'));

        // Transcripción deshabilitada.
        $this->transcripcion(false);
        $this->postear_al_webhook($this->eco_de_audio('wamid.OFF'))->assertOk();
        $this->assertNotNull($this->fila('wamid.OFF'));

        Queue::assertPushed(TranscribePersonalAudioJob::class, 1);
        $this->assertSame(0, $this->pedidos_http());
    }

    /**
     * CA10 (c) — El job baja el audio con Kapso, lo transcribe con OpenAI, guarda `cuerpo = 'texto transcripto'` y no deja
     * temporales en disco.
     *
     * @return void
     */
    public function test_job_transcribe_y_guarda(): void
    {
        $this->crear_personal();
        $this->transcripcion(true);
        $this->fakear_http([
            'https://api.kapso.ai/meta/whatsapp/v24.0/MEDIA-AUD-1*'   => Http::response('OggS-bytes-del-audio-con-relleno-suficiente-para-superar-el-minimo-de-cien-bytes-que-exige-el-servicio-0123456789', 200),
            'https://api.openai.com/v1/audio/transcriptions'          => Http::response(['text' => 'texto transcripto'], 200),
        ]);

        $id = $this->audio_sin_texto();

        $antes = glob($this->carpeta_temporal() . '/*') ?: [];

        $this->correr_el_job($id);

        $this->assertSame('texto transcripto', DB::table('whatsapp_personal_messages')->where('id', $id)->value('cuerpo'));

        Http::assertSent(function (Request $request) {
            return strpos($request->url(), 'MEDIA-AUD-1') !== false
                && strpos($request->url(), 'phone_number_id=' . self::PNI_PERSONAL) !== false;
        });
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.openai.com/v1/audio/transcriptions';
        });

        $despues = glob($this->carpeta_temporal() . '/*') ?: [];
        $this->assertSame($antes, $despues, 'El temporal del audio no puede quedar en disco.');
    }

    /**
     * CA10 (d) — Si el `cuerpo` ya tiene texto el job no lo pisa y no llama a OpenAI ni a Kapso.
     *
     * @return void
     */
    public function test_job_no_pisa_cuerpo(): void
    {
        $this->crear_personal();
        $this->transcripcion(true);
        $this->fakear_http([
            'https://api.kapso.ai/meta/whatsapp/v24.0/MEDIA-AUD-1*'   => Http::response('OggS-bytes-del-audio', 200),
            'https://api.openai.com/v1/audio/transcriptions'          => Http::response(['text' => 'otro texto'], 200),
        ]);

        $id = $this->audio_sin_texto(['cuerpo' => 'ya estaba transcripto']);

        $this->correr_el_job($id);

        $this->assertSame('ya estaba transcripto', DB::table('whatsapp_personal_messages')->where('id', $id)->value('cuerpo'));
        Http::assertNotSent(function (Request $request) {
            return strpos($request->url(), 'openai.com') !== false;
        });
        $this->assertSame(0, $this->pedidos_http(), 'Con texto ya guardado no hace falta bajar nada.');
    }

    /**
     * CA10 (e) — Si la transcripción está deshabilitada cuando el job corre, no hay pedidos HTTP y el `cuerpo` queda como estaba.
     *
     * @return void
     */
    public function test_job_deshabilitado_no_sale_a_la_red(): void
    {
        $this->crear_personal();
        $this->transcripcion(false);

        $id = $this->audio_sin_texto();

        $this->correr_el_job($id);

        $this->assertSame(0, $this->pedidos_http());
        $this->assertNull(DB::table('whatsapp_personal_messages')->where('id', $id)->value('cuerpo'));
    }
}
