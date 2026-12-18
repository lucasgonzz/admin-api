<?php

namespace App\Jobs;

use App\Services\Diagnostico\DiagnosticoAudiosService;
use App\Services\WhatsappOutboundAudioTranscriptionService;
use App\Services\WhatsappPersonal\WhatsappPersonalLecturaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Transcripción de respaldo de un audio del WhatsApp personal de Lucas (misión wa-conversaciones-lead, 27/11/2026).
 *
 * Kapso suele mandar la transcripción dentro del webhook (`message.kapso.transcript.text`) y entonces el `cuerpo` ya viene lleno.
 * Cuando no viene, el webhook encola este job (sin salir a la red) para que el audio quede transcripto en el admin: baja el binario
 * con la clave del número PERSONAL, lo transcribe con OpenAI y escribe el texto en `cuerpo`.
 *
 * Es idempotente y no pisa nada: si el mensaje no existe, no es un audio, ya tiene texto o no corresponde transcribirlo (interruptor general apagado y
 * el chat no es de un diagnóstico), no hace nada ni llama a ninguna red. Nunca lanza (un fallo de cortesía no tiene que terminar como `failed_job` ni reintentar).
 * El audio sólo existe en un temporal bajo `storage/app/tmp/` mientras se transcribe y se borra siempre.
 */
class TranscribePersonalAudioJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Un solo intento: la transcripción es de cortesía y no debe reintentar en loop. */
    public $tries = 1;

    /** Segundos máximos de ejecución (bajar el audio y OpenAI tienen sus propios timeouts). */
    public $timeout = 120;

    /** @var int Id del mensaje en `whatsapp_personal_messages`. */
    public $message_id;

    /**
     * @param int $message_id Id del mensaje cuyo audio hay que transcribir.
     */
    public function __construct(int $message_id)
    {
        $this->message_id = $message_id;
    }

    /**
     * Baja el audio, lo transcribe y guarda el texto si el `cuerpo` sigue vacío. No lanza nunca.
     *
     * @param WhatsappOutboundAudioTranscriptionService $transcripcion Cliente de OpenAI.
     * @param WhatsappPersonalLecturaService            $lectura       Baja el binario de Kapso con la clave personal.
     *
     * @return void
     */
    public function handle(WhatsappOutboundAudioTranscriptionService $transcripcion, WhatsappPersonalLecturaService $lectura): void
    {
        $temporal = null;

        try {
            $mensaje = DB::table('whatsapp_personal_messages')->where('id', $this->message_id)->first();
            if ($mensaje === null || (string) $mensaje->tipo !== 'audio' || trim((string) $mensaje->cuerpo) !== ''
                || $mensaje->media_id === null || $mensaje->media_id === '') {
                return;
            }

            /* Se vuelve a mirar si corresponde transcribirlo: pasó tiempo desde que se encoló y alguien pudo apagar el interruptor. Corresponde si el interruptor
               general está prendido o si el chat es de un diagnóstico (misión diagnostico-embudo-propio, U6); el audio de cualquier otro chat no sale a la red. */
            if (! (new DiagnosticoAudiosService())->debe_transcribir((string) $mensaje->chat_telefono)) {
                return;
            }

            $media = $lectura->media((int) $mensaje->id);
            if ($media['status'] !== 200 || ! isset($media['binario']) || $media['binario'] === '') {
                Log::channel('daily')->warning('TranscribePersonalAudioJob: no se pudo bajar el audio.', [
                    'message_id' => $this->message_id,
                    'code'       => isset($media['code']) ? $media['code'] : null,
                ]);

                return;
            }

            $extension = $this->extension_de((string) $media['mime']);
            $carpeta   = storage_path('app/tmp');
            if (! is_dir($carpeta)) {
                @mkdir($carpeta, 0775, true);
            }

            $temporal = $carpeta . '/wpa_' . $this->message_id . '_' . uniqid('', true) . '.' . $extension;
            if (@file_put_contents($temporal, $media['binario']) === false) {
                $temporal = null;
                Log::channel('daily')->warning('TranscribePersonalAudioJob: no se pudo escribir el temporal.', ['message_id' => $this->message_id]);

                return;
            }

            /* `true`: el gate de arriba ya decidió; el interruptor general no tiene que volver a vetar un audio de un diagnóstico (sí exige la clave). */
            $texto = $transcripcion->transcribe($temporal, 'audio.' . $extension, true);
            if ($texto === null || trim($texto) === '') {
                return;
            }

            /* UPDATE condicional: si mientras tanto llegó el texto de Kapso (o de otro job) no se pisa. */
            DB::table('whatsapp_personal_messages')
                ->where('id', $this->message_id)
                ->where(function ($consulta) {
                    $consulta->whereNull('cuerpo')->orWhere('cuerpo', '');
                })
                ->update(['cuerpo' => $texto, 'updated_at' => now()->toDateTimeString()]);
        } catch (\Throwable $e) {
            Log::channel('daily')->warning('TranscribePersonalAudioJob: error inesperado.', [
                'message_id' => $this->message_id,
                'error'      => get_class($e),
            ]);
        } finally {
            if ($temporal !== null && is_file($temporal)) {
                @unlink($temporal);
            }
        }
    }

    /**
     * Extensión del archivo temporal según el mime (OpenAI detecta el formato por la extensión). `ogg` por defecto: es lo que
     * manda WhatsApp para las notas de voz.
     *
     * @param string $mime Mime del audio (puede traer parámetros).
     *
     * @return string
     */
    private function extension_de(string $mime): string
    {
        $mime = strtolower(trim((string) strtok($mime, ';')));

        $mapa = [
            'audio/ogg'  => 'ogg',
            'audio/opus' => 'ogg',
            'audio/mpeg' => 'mp3',
            'audio/mp3'  => 'mp3',
            'audio/mp4'  => 'm4a',
            'audio/aac'  => 'm4a',
            'audio/x-m4a' => 'm4a',
            'audio/amr'  => 'amr',
            'audio/wav'  => 'wav',
            'audio/webm' => 'webm',
        ];

        return isset($mapa[$mime]) ? $mapa[$mime] : 'ogg';
    }
}
