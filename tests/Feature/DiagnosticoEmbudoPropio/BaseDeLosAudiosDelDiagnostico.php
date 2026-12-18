<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\DiagnosticoWhatsapp\BaseDeDiagnosticoWhatsapp;
use Tests\Fakes\BytesDeAudioSinteticos;

/**
 * Entorno común de los tests de U6 de la misión diagnostico-embudo-propio (audios del diagnóstico transcriptos y lectura de conversaciones para el agente).
 * No es un test (el nombre no termina en `Test`): lo extienden los tests de esta carpeta que miran audios.
 *
 * Hereda de {@see BaseDeDiagnosticoWhatsapp}: número personal listo, reloj fijo (sábado 12/12/2026 10:00 de Argentina), `Queue::fake()` y `Http::fake()`
 * (nada sale a la red: OpenAI nunca se llama de verdad). Lo que suma:
 *
 *  - {@see transcripcion()}: el interruptor de OpenAI. Por defecto el del `.env` de producción: `WHATSAPP_OUTBOUND_AUDIO_TRANSCRIPTION=false` con la clave cargada.
 *  - {@see audio_entrante()}: el payload de un audio que el lead le manda al número personal.
 *  - {@see subir_audio()}: el audio que Lucas manda desde la conversación del diagnóstico.
 *  - {@see audio_sin_texto()}: un audio ya guardado, sin transcripción.
 */
abstract class BaseDeLosAudiosDelDiagnostico extends BaseDeDiagnosticoWhatsapp
{
    use BytesDeAudioSinteticos;

    /** Teléfono de alguien que NO tiene diagnóstico (un chat personal cualquiera). */
    const TEL_AJENO = '+5493416660000';

    /** @var array<int, string> Archivos temporales creados para subirlos como audio. */
    private $temporales_de_audio = [];

    /**
     * Borra los archivos temporales de audio.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ($this->temporales_de_audio as $ruta) {
            if (is_file($ruta)) {
                @unlink($ruta);
            }
        }

        parent::tearDown();
    }

    /**
     * Configura OpenAI: el interruptor de los audios salientes y la clave.
     *
     * @param bool        $interruptor `WHATSAPP_OUTBOUND_AUDIO_TRANSCRIPTION` (false como en producción).
     * @param string|null $clave       `OPENAI_TRANSCRIPTION_API_KEY` (null = sin clave).
     *
     * @return void
     */
    protected function transcripcion(bool $interruptor, ?string $clave = 'clave-openai-de-prueba'): void
    {
        config([
            'services.openai_transcription.enabled' => $interruptor,
            'services.openai_transcription.api_key' => $clave,
        ]);
    }

    /**
     * Payload de un audio que un contacto le manda al número personal, sin la transcripción de Kapso.
     *
     * @param string $desde Teléfono en formato WhatsApp (sin `+`).
     * @param string $wamid Id del mensaje.
     *
     * @return array<string, mixed>
     */
    protected function audio_entrante(string $desde, string $wamid): array
    {
        $payload = $this->entrante($desde, '', $wamid);

        $payload['message']['type']  = 'audio';
        $payload['message']['audio'] = ['id' => 'MEDIA-AUD-1', 'mime_type' => 'audio/ogg; codecs=opus'];
        unset($payload['message']['text']);
        $payload['message']['kapso']['has_media'] = true;

        return $payload;
    }

    /**
     * Un audio ya guardado en el chat personal, con adjunto y sin texto.
     *
     * @param array<string, mixed> $campos Columnas a pisar.
     *
     * @return int Id del mensaje.
     */
    protected function audio_sin_texto(array $campos = []): int
    {
        return $this->sembrar_mensaje(array_merge([
            'direccion' => 'in', 'origen' => 'cloud_api', 'estado' => 'recibido', 'tipo' => 'audio', 'cuerpo' => null,
            'media_id' => 'MEDIA-AUD-1', 'media_mime' => 'audio/ogg', 'media_filename' => 'audio.ogg',
        ], $campos));
    }

    /**
     * Corre el `handle()` del job de transcripción como lo haría la cola.
     *
     * @param int $id Id del mensaje.
     *
     * @return void
     */
    protected function correr_el_job(int $id): void
    {
        $job = new \App\Jobs\TranscribePersonalAudioJob($id);
        app()->call([$job, 'handle']);
    }

    /**
     * Stubs de Kapso (bajar el audio) y de OpenAI (la transcripción) para el job.
     *
     * @return array<string, mixed>
     */
    protected function stubs_de_la_transcripcion(): array
    {
        return [
            'https://api.kapso.ai/meta/whatsapp/v24.0/MEDIA-AUD-1*' => Http::response('OggS-bytes-del-audio-con-relleno-suficiente-para-superar-el-minimo-de-cien-bytes-que-exige-el-servicio-0123456789', 200),
            'https://api.openai.com/v1/audio/transcriptions'        => Http::response(['text' => 'texto transcripto del diagnóstico'], 200),
        ];
    }

    /**
     * Cuántos pedidos salieron hacia OpenAI.
     *
     * @return int
     */
    protected function pedidos_a_openai(): int
    {
        $cantidad = 0;
        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.openai.com') !== false) {
                $cantidad++;
            }
        }

        return $cantidad;
    }

    /**
     * `POST conversacion/audio` (multipart) como Lucas, con una nota de voz sintética.
     *
     * @param int $cuestionario_id Diagnóstico.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function subir_audio(int $cuestionario_id)
    {
        $ruta = tempnam(sys_get_temp_dir(), 'diag_audio_');
        file_put_contents($ruta, $this->bytes_ogg_opus());
        $this->temporales_de_audio[] = $ruta;

        $this->app['auth']->forgetGuards();
        Auth::forgetGuards();
        Sanctum::actingAs($this->lucas);

        return $this->post(
            $this->ruta_conversacion($cuestionario_id, '/audio'),
            ['audio' => new UploadedFile($ruta, 'nota.ogg', 'audio/ogg', null, true), 'op' => 'op-audio-u6-0001'],
            ['Accept' => 'application/json']
        );
    }

    /**
     * Stub de Kapso para el audio de Lucas: la subida devuelve `MEDIA-UP-1` y el envío un wamid.
     *
     * @return array<string, mixed>
     */
    protected function stub_de_envio_de_audio(): array
    {
        return [
            'https://api.kapso.ai/meta/whatsapp/v24.0/' . self::PNI_PERSONAL . '/media' => Http::response(['id' => 'MEDIA-UP-1'], 200),
            $this->url_de_envio(self::PNI_PERSONAL)                                     => Http::response(['messages' => [['id' => 'wamid.AUDIO.U6']]], 200),
        ];
    }

    /**
     * Cuerpo guardado de un mensaje del chat personal.
     *
     * @param int $id Id del mensaje.
     *
     * @return string|null
     */
    protected function cuerpo_guardado(int $id)
    {
        return DB::table('whatsapp_personal_messages')->where('id', $id)->value('cuerpo');
    }
}
