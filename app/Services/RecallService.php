<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadCall;
use App\Models\RecallConfig;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Gestiona toda la comunicación con la API de Recall.ai.
 *
 * Responsabilidades:
 * - Mandar el bot de Recall.ai a la URL de Google Meet del lead.
 * - Obtener la transcripción de un bot que terminó.
 * - Formatear las utterances crudas en texto plano legible.
 *
 * Todas las operaciones son best-effort: si fallan, loguean y continúan
 * sin lanzar excepciones para no romper el flujo principal.
 */
class RecallService
{
    /** URL base de la API de Recall.ai (región US East, default para nuevas cuentas). */
    private const API_BASE = 'https://us-west-2.recall.ai/api/v1';

    /**
     * Motivo legible de la última falla de `create_bot_for_meeting_url` (null si no falló). Lo lee el diagnóstico web para dejar el motivo en la fila de la
     * grabación; el camino de LeadCall no lo usa.
     *
     * @var string|null
     */
    private $ultimo_error = null;

    /**
     * Cómo terminó el último `get_transcript` (misión diagnostico-embudo-propio, U4 ronda 2): `ok`, `sin_transcripcion` (Recall contestó y no hay: sin
     * grabaciones, sin transcript o sin configuración) o `falla_momentanea` (5xx, red o descarga que falló: conviene reintentar). `get_transcript` sigue
     * devolviendo lo mismo de siempre a `LeadCall`; esto es un estado consultable aparte.
     *
     * @var string|null
     */
    private $estado_de_la_transcripcion = null;

    /**
     * Motivo legible de la última falla o ausencia de transcripción de `get_transcript` (null si salió bien).
     *
     * @var string|null
     */
    private $motivo_de_la_transcripcion = null;

    /**
     * Motivo (`sub_code`) que dio Recall al terminar la llamada o caer el bot, leído en el último `estado_del_bot` (null si no dio ninguno).
     *
     * @var string|null
     */
    private $ultimo_sub_code = null;

    /** Estados HTTP que son una falla momentánea de Recall (el mismo pedido puede andar más tarde). */
    private const ESTADOS_MOMENTANEOS = [408, 425, 429];

    /**
     * Obtiene la configuración activa de Recall.ai desde la BD.
     *
     * Devuelve null si no hay ninguna configuración activa.
     *
     * @return RecallConfig|null
     */
    protected function get_config(): ?RecallConfig
    {
        return RecallConfig::where('is_active', true)->first();
    }

    /**
     * Manda el bot de Recall.ai a la reunión de Google Meet del lead.
     *
     * Guarda el recall_bot_id en el lead si el bot se crea correctamente.
     * Si falla por cualquier motivo (sin config, error de red, etc.), loguea y continúa.
     *
     * @param Lead $lead Lead al que se enviará el bot; debe tener meet_url asignada.
     *
     * @return void
     */
    public function send_bot_for_lead(Lead $lead): void
    {
        /* Verificar que el lead tenga URL de reunión para enviar el bot. */
        if (empty($lead->meet_url)) {
            Log::channel('daily')->warning('[RECALL] No se puede mandar bot: lead sin meet_url.', [
                'lead_id' => $lead->id,
            ]);
            return;
        }

        /* Crear el bot en Recall.ai a través del método compartido; devuelve null si falla. */
        $bot_id = $this->create_bot_for_meeting_url($lead->meet_url);
        if ($bot_id === null) {
            return;
        }

        /* Persistir el ID del bot en el lead para rastrear la transcripción. */
        $lead->update(['recall_bot_id' => $bot_id]);

        Log::channel('daily')->info('[RECALL] Bot creado y enviado a la reunión.', [
            'lead_id'  => $lead->id,
            'bot_id'   => $bot_id,
            'meet_url' => $lead->meet_url,
        ]);
    }

    /**
     * Crea un bot de Recall.ai para una URL de Meet dada y devuelve su id, o null si falla
     * (sin config activa, error de red, error HTTP). No persiste nada — el llamador decide
     * dónde guardar el bot_id (Lead o LeadCall según el caso).
     *
     * @param string      $meeting_url URL de Google Meet a la que se manda el bot.
     * @param Carbon|null $join_at     Si viene, Recall programa el bot para entrar a esa hora (el diagnóstico web lo usa con reuniones futuras); null = entra ya.
     *                                 El camino de LeadCall no lo pasa y el cuerpo del pedido queda exactamente igual que antes.
     *
     * @return string|null
     */
    private function create_bot_for_meeting_url(string $meeting_url, ?Carbon $join_at = null): ?string
    {
        $this->ultimo_error = null;

        /* Obtener la configuración activa de Recall; si no hay, nada que hacer. */
        $config = $this->get_config();
        if (!$config) {
            Log::channel('daily')->warning('[RECALL] No hay RecallConfig activa configurada.');
            $this->ultimo_error = 'Recall no está configurado';
            return null;
        }

        try {
            /* Cuerpo del alta: transcripción en español y, si hay hora de entrada, `join_at` en UTC. */
            $cuerpo = [
                'meeting_url'      => $meeting_url,
                'recording_config' => [
                    'transcript' => [
                        'provider' => [
                            'recallai_streaming' => ['language_code' => 'es']
                        ],
                    ],
                    /* El video de la reunión. Recall espera un OBJETO: nunca `[]`, que PHP serializa como lista. */
                    'video_mixed_mp4' => new \stdClass(),
                ],
                'bot_name' => 'ComercioCity',
            ];
            if ($join_at !== null) {
                $cuerpo['join_at'] = $join_at->copy()->setTimezone('UTC')->toIso8601ZuluString();
            }

            /* Crear el bot en Recall.ai. */
            $response = Http::withHeaders([
                'Authorization' => 'Token ' . $config->recall_api_key,
                'Content-Type'  => 'application/json',
            ])->post(self::API_BASE . '/bot/', $cuerpo);

            if ($response->failed()) {
                $this->ultimo_error = 'Recall rechazó el pedido (HTTP ' . $response->status() . ')';
                Log::channel('daily')->warning('[RECALL] Error al crear bot.', [
                    'meeting_url' => $meeting_url,
                    'status'      => $response->status(),
                    'body'        => substr($response->body(), 0, 500),
                ]);
                return null;
            }

            return $response->json('id');
        } catch (\Throwable $e) {
            $this->ultimo_error = 'No se pudo hablar con Recall';
            Log::channel('daily')->error('[RECALL] Excepción al crear bot.', [
                'meeting_url' => $meeting_url,
                'error'       => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Manda el bot de Recall.ai a la videollamada de un diagnóstico web y devuelve su id (misión diagnostico-embudo-propio, U4). No persiste nada: el
     * llamador guarda el id en `diagnostico_grabaciones`. Con `$join_at` Recall programa el bot para entrar a esa hora.
     *
     * @param string      $url     Link de la videollamada (Meet, Zoom o Teams).
     * @param Carbon|null $join_at Hora de entrada del bot; null = entra ya.
     *
     * @return string|null Id del bot, o null si falló (el motivo queda en {@see ultimo_error()}).
     */
    public function enviar_bot_a_la_videollamada(string $url, ?Carbon $join_at = null): ?string
    {
        return $this->create_bot_for_meeting_url($url, $join_at);
    }

    /**
     * Motivo legible de la última falla al dar de alta un bot.
     *
     * @return string|null Null si el último alta no falló.
     */
    public function ultimo_error(): ?string
    {
        return $this->ultimo_error;
    }

    /**
     * Motivo (`sub_code`) que dio Recall al terminar la llamada o caer el bot, leído en la última consulta de {@see estado_del_bot()}.
     *
     * @return string|null Null si no dio ninguno.
     */
    public function ultimo_sub_code(): ?string
    {
        return $this->ultimo_sub_code;
    }

    /**
     * Cómo terminó el último {@see get_transcript()}: `ok`, `sin_transcripcion` o `falla_momentanea`.
     *
     * @return string|null Null si todavía no se pidió ninguna.
     */
    public function estado_de_la_transcripcion(): ?string
    {
        return $this->estado_de_la_transcripcion;
    }

    /**
     * Motivo legible de la última falla o ausencia de transcripción.
     *
     * @return string|null Null si la última transcripción salió bien.
     */
    public function motivo_de_la_transcripcion(): ?string
    {
        return $this->motivo_de_la_transcripcion;
    }

    /**
     * Saca al bot de la videollamada del diagnóstico (misión diagnostico-embudo-propio, U4 ronda 2). Según dónde esté el bot: si todavía no entró (programado)
     * lo borra con `DELETE bot/{id}/`; si ya está en la llamada lo hace salir con `POST bot/{id}/leave_call/`; si ya terminó no hay nada que cancelar. Si no
     * se puede saber el estado, prueba borrarlo y, si Recall no lo deja, hacerlo salir. Best-effort: nunca lanza; el motivo de una falla queda en
     * {@see ultimo_error()}.
     *
     * @param string $bot_id Id del bot de Recall.
     *
     * @return bool true si el bot quedó cancelado (o ya había terminado); false si Recall no pudo cancelarlo.
     */
    public function cancelar_bot(string $bot_id): bool
    {
        $this->ultimo_error = null;
        $config = $this->get_config();
        if (!$config) {
            $this->ultimo_error = 'Recall no está configurado';
            return false;
        }

        /* Dónde está el bot: define si se lo borra o se lo hace salir. */
        $codigo = $this->estado_del_bot($bot_id);
        if (in_array($codigo, ['done', 'analysis_done', 'call_ended', 'fatal'], true)) {
            return true;
        }

        try {
            $encabezados = ['Authorization' => 'Token ' . $config->recall_api_key];

            /* Ya está en la llamada (o entrando): se lo hace salir. */
            if ($codigo !== null && in_array($codigo, ['joining_call', 'in_waiting_room', 'in_call_not_recording', 'recording_permission_allowed', 'recording_permission_denied', 'in_call_recording'], true)) {
                $respuesta = Http::withHeaders($encabezados)->post(self::API_BASE . '/bot/' . $bot_id . '/leave_call/');
            } else {
                /* Programado, todavía sin entrar: se lo borra; si Recall no lo deja (ya entró), se lo hace salir. */
                $respuesta = Http::withHeaders($encabezados)->delete(self::API_BASE . '/bot/' . $bot_id . '/');
                if ($respuesta->failed()) {
                    $respuesta = Http::withHeaders($encabezados)->post(self::API_BASE . '/bot/' . $bot_id . '/leave_call/');
                }
            }

            if ($respuesta->failed()) {
                $this->ultimo_error = 'Recall no pudo cancelar el bot (HTTP ' . $respuesta->status() . ')';
                Log::channel('daily')->warning('[RECALL] Error al cancelar el bot.', ['bot_id' => $bot_id, 'status' => $respuesta->status()]);
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            $this->ultimo_error = 'No se pudo hablar con Recall para cancelar el bot';
            Log::channel('daily')->error('[RECALL] Excepción al cancelar el bot.', ['bot_id' => $bot_id, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Estado actual de un bot en Recall: el código de su último cambio de estado (`joining_call`, `in_waiting_room`, `in_call_recording`, `call_ended`,
     * `done`, `fatal`…). Sirve al conciliador cuando el webhook no llegó. Best-effort: nunca lanza.
     *
     * @param string $bot_id Id del bot de Recall.
     *
     * @return string|null Código del último estado; null si no hay estados todavía, no hay Recall configurado o la consulta falla.
     */
    public function estado_del_bot(string $bot_id): ?string
    {
        $this->ultimo_sub_code = null;
        $config = $this->get_config();
        if (!$config) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Token ' . $config->recall_api_key,
            ])->get(self::API_BASE . '/bot/' . $bot_id . '/');

            if ($response->failed()) {
                Log::channel('daily')->warning('[RECALL] Error al consultar el estado del bot.', [
                    'bot_id' => $bot_id,
                    'status' => $response->status(),
                ]);
                return null;
            }

            /* El último cambio de estado es el actual. */
            $cambios = $response->json('status_changes') ?? [];
            if (!is_array($cambios) || empty($cambios)) {
                return null;
            }
            /* El motivo del fin de la llamada o de la caída, si Recall lo dio en alguno de los cambios. */
            foreach ($cambios as $cambio) {
                if (is_array($cambio) && isset($cambio['code'], $cambio['sub_code']) && in_array($cambio['code'], ['call_ended', 'fatal'], true) && $cambio['sub_code'] !== '') {
                    $this->ultimo_sub_code = (string) $cambio['sub_code'];
                }
            }
            $ultimo = end($cambios);

            return isset($ultimo['code']) && $ultimo['code'] !== '' ? (string) $ultimo['code'] : null;
        } catch (\Throwable $e) {
            Log::channel('daily')->error('[RECALL] Excepción al consultar el estado del bot.', [
                'bot_id' => $bot_id,
                'error'  => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Manda el bot de Recall.ai a la reunión de una LeadCall puntual.
     * Persiste recall_bot_id en la llamada (no en el lead). Best-effort:
     * si falla, loguea y no lanza excepción.
     *
     * @param LeadCall $call Llamada a la que se envía el bot; debe tener meet_url asignada.
     *
     * @return void
     */
    public function send_bot_for_call(LeadCall $call): void
    {
        /* Verificar que la llamada tenga URL de reunión para enviar el bot. */
        if (empty($call->meet_url)) {
            Log::channel('daily')->warning('[RECALL] No se puede mandar bot: llamada sin meet_url.', [
                'lead_call_id' => $call->id,
                'lead_id'      => $call->lead_id,
            ]);
            return;
        }

        /* Crear el bot en Recall.ai a través del método compartido; devuelve null si falla. */
        $bot_id = $this->create_bot_for_meeting_url($call->meet_url);
        if ($bot_id === null) {
            return;
        }

        /* Persistir el ID del bot en la llamada (no en el lead). */
        $call->update(['recall_bot_id' => $bot_id]);

        /* Cada bot queda aparte: si después se manda otro, `recall_bot_id` se pisa y el video y el texto de éste se perderían. */
        $this->registrar_bot_de_llamada($call, (string) $bot_id);

        Log::channel('daily')->info('[RECALL] Bot creado y enviado a la reunión (por llamada).', [
            'lead_call_id' => $call->id,
            'lead_id'      => $call->lead_id,
            'bot_id'       => $bot_id,
            'meet_url'     => $call->meet_url,
        ]);
    }

    /**
     * Obtiene la transcripción completa de un bot que terminó de grabar.
     *
     * El endpoint legacy `GET /bot/{id}/transcript/` (API v1.10) ya no está disponible
     * para workspaces creados en la API nueva (v1.11), que es la que usamos para crear
     * el bot (recording_config.transcript.provider). En la API nueva la transcripción se
     * obtiene en dos pasos: 1) Retrieve Bot trae el array `recordings[]`, 2) cada recording
     * expone `media_shortcuts.transcript.data.download_url`, que es la URL pre-firmada
     * desde donde se descarga el JSON de utterances (sin necesidad de header de auth).
     *
     * Devuelve el array de utterances crudas tal como las devuelve Recall,
     * o null si no hay configuración activa o si la petición falla.
     *
     * @param string $bot_id ID del bot de Recall.ai del que se quiere la transcripción.
     *
     * @return array|null Array de utterances [{speaker, words: [{text, ...}]}] o null.
     */
    public function get_transcript(string $bot_id): ?array
    {
        $this->estado_de_la_transcripcion = 'ok';
        $this->motivo_de_la_transcripcion = null;

        /* Sin config activa no es posible autenticar la petición a Recall. */
        $config = $this->get_config();
        if (!$config) {
            return $this->sin_transcripcion('Recall no está configurado');
        }

        try {
            /* Paso 1: traer el bot completo, incluye el array recordings[] con media_shortcuts. */
            $bot_response = Http::withHeaders([
                'Authorization' => 'Token ' . $config->recall_api_key,
            ])->get(self::API_BASE . '/bot/' . $bot_id . '/');

            if ($bot_response->failed()) {
                Log::channel('daily')->warning('[RECALL] Error al obtener bot.', [
                    'bot_id' => $bot_id,
                    'status' => $bot_response->status(),
                ]);
                return $this->transcripcion_no_disponible($bot_response->status(), 'Recall no respondió al pedir el bot');
            }

            $recordings = $bot_response->json('recordings') ?? [];
            if (empty($recordings)) {
                Log::channel('daily')->warning('[RECALL] Bot sin recordings.', [
                    'bot_id' => $bot_id,
                ]);
                return $this->sin_transcripcion('El bot no tiene grabaciones');
            }

            /* Usar la última recording (por si hubo Start/Stop Recording múltiples). */
            $recording    = end($recordings);
            $download_url = $recording['media_shortcuts']['transcript']['data']['download_url'] ?? null;

            if (!$download_url) {
                Log::channel('daily')->warning('[RECALL] Recording sin transcript disponible.', [
                    'bot_id' => $bot_id,
                ]);
                return $this->sin_transcripcion('La grabación no tiene transcripción');
            }

            /* Paso 2: descargar el JSON de utterances desde la URL pre-firmada (sin auth). */
            $transcript_response = Http::get($download_url);

            if ($transcript_response->failed()) {
                Log::channel('daily')->warning('[RECALL] Error al descargar transcript desde download_url.', [
                    'bot_id' => $bot_id,
                    'status' => $transcript_response->status(),
                ]);
                /* El enlace de descarga se pide de nuevo en cada intento: una descarga que falla siempre es momentánea. */
                return $this->falla_momentanea_de_la_transcripcion('Falló la descarga de la transcripción (HTTP ' . $transcript_response->status() . ')');
            }

            /* Una respuesta que no es una lista de intervenciones (p. ej. una página de error) se trata como falla momentánea. */
            $utterances = $transcript_response->json();
            if (!is_array($utterances)) {
                return $this->falla_momentanea_de_la_transcripcion('La transcripción descargada no se pudo leer');
            }

            return $utterances;
        } catch (\Throwable $e) {
            Log::channel('daily')->error('[RECALL] Excepción al obtener transcripción.', [
                'bot_id' => $bot_id,
                'error'  => $e->getMessage(),
            ]);
            return $this->falla_momentanea_de_la_transcripcion('No se pudo hablar con Recall');
        }
    }

    /**
     * Deja anotado que Recall contestó y no hay transcripción (no vale reintentar).
     *
     * @param string $motivo Motivo legible.
     *
     * @return null Siempre null: es lo que devuelve `get_transcript`.
     */
    private function sin_transcripcion(string $motivo)
    {
        $this->estado_de_la_transcripcion = 'sin_transcripcion';
        $this->motivo_de_la_transcripcion = $motivo;

        return null;
    }

    /**
     * Deja anotado que Recall falló de forma momentánea (conviene reintentar).
     *
     * @param string $motivo Motivo legible.
     *
     * @return null Siempre null: es lo que devuelve `get_transcript`.
     */
    private function falla_momentanea_de_la_transcripcion(string $motivo)
    {
        $this->estado_de_la_transcripcion = 'falla_momentanea';
        $this->motivo_de_la_transcripcion = $motivo;

        return null;
    }

    /**
     * Clasifica una respuesta HTTP fallida al pedir el bot: 5xx, 408 y 429 son momentáneas; el resto de los 4xx (bot inexistente, clave rechazada) no.
     *
     * @param int    $status Estado HTTP de Recall.
     * @param string $motivo Motivo base.
     *
     * @return null Siempre null: es lo que devuelve `get_transcript`.
     */
    private function transcripcion_no_disponible(int $status, string $motivo)
    {
        if ($status >= 500 || in_array($status, self::ESTADOS_MOMENTANEOS, true)) {
            return $this->falla_momentanea_de_la_transcripcion($motivo . ' (HTTP ' . $status . ')');
        }

        return $this->sin_transcripcion($motivo . ' (HTTP ' . $status . ')');
    }

    /**
     * Estado del bot y los videos de TODAS sus grabaciones, con un solo `GET bot/{id}/` (misión videollamada-grabar-video). Las URL son firmadas y
     * vencen antes que el archivo: se piden de nuevo en cada intento y nunca se guardan ni se loguean. Nunca lanza.
     *
     * @param string $bot_id Id del bot de Recall.
     *
     * @return array{resultado: string, codigo: string|null, codigo_at: string|null, sub_code: string|null, videos: array<int, array<string, mixed>>}
     *         `resultado`: `ok`, `no_existe` (404) o `falla_momentanea` (red, 401/403, 408, 425, 429, 5xx o sin configuración).
     */
    public function videos_del_bot(string $bot_id): array
    {
        $respuesta = ['resultado' => 'falla_momentanea', 'codigo' => null, 'codigo_at' => null, 'sub_code' => null, 'videos' => []];

        $config = $this->get_config();
        if (!$config) {
            return $respuesta;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Token ' . $config->recall_api_key,
            ])->timeout(30)->get(self::API_BASE . '/bot/' . $bot_id . '/');

            if ($response->status() === 404) {
                $respuesta['resultado'] = 'no_existe';

                return $respuesta;
            }
            if ($response->failed()) {
                Log::channel('daily')->warning('[RECALL] Error al pedir los videos del bot.', ['bot_id' => $bot_id, 'status' => $response->status()]);

                return $respuesta;
            }

            $respuesta['resultado'] = 'ok';
            $cambios                = $response->json('status_changes');
            if (is_array($cambios) && !empty($cambios)) {
                foreach ($cambios as $cambio) {
                    if (is_array($cambio) && isset($cambio['sub_code']) && $cambio['sub_code'] !== '') {
                        $respuesta['sub_code'] = (string) $cambio['sub_code'];
                    }
                }
                $ultimo                 = end($cambios);
                $respuesta['codigo']    = isset($ultimo['code']) ? (string) $ultimo['code'] : null;
                $respuesta['codigo_at'] = isset($ultimo['created_at']) ? (string) $ultimo['created_at'] : null;
            }

            $grabaciones = $response->json('recordings');
            foreach (is_array($grabaciones) ? array_values($grabaciones) : [] as $indice => $grabacion) {
                $video = isset($grabacion['media_shortcuts']['video_mixed']) ? $grabacion['media_shortcuts']['video_mixed'] : null;

                $respuesta['videos'][] = [
                    'recording_id'  => substr(isset($grabacion['id']) ? (string) $grabacion['id'] : $bot_id . '-' . $indice, 0, 80),
                    /* `processing`, `done`, `failed`, `deleted`; null si la grabación no trae video. */
                    'estado'        => isset($video['status']['code']) ? (string) $video['status']['code'] : null,
                    'url'           => isset($video['data']['download_url']) ? (string) $video['data']['download_url'] : null,
                    'grabado_at'    => isset($grabacion['started_at']) ? $grabacion['started_at'] : null,
                    'completado_at' => isset($grabacion['completed_at']) ? $grabacion['completed_at'] : null,
                    'vence_at'      => isset($grabacion['expires_at']) ? $grabacion['expires_at'] : null,
                ];
            }

            return $respuesta;
        } catch (\Throwable $e) {
            /* Sólo la clase: un error de Guzzle puede traer una URL firmada en el mensaje. */
            Log::channel('daily')->warning('[RECALL] Excepción al pedir los videos del bot.', ['bot_id' => $bot_id, 'error' => get_class($e)]);
            $respuesta['resultado'] = 'falla_momentanea';
            $respuesta['videos']    = [];

            return $respuesta;
        }
    }

    /**
     * Anota el bot recién creado para bajar después su video. Un fallo acá no cambia nada del envío del bot.
     *
     * @param LeadCall $call   Llamada a la que se mandó.
     * @param string   $bot_id Id del bot.
     *
     * @return void
     */
    private function registrar_bot_de_llamada(LeadCall $call, string $bot_id): void
    {
        try {
            app(VideoDeVideollamadaService::class)->registrar_bot('llamada', $bot_id, $call->lead_id, $call->id, null, Carbon::now());
        } catch (\Throwable $e) {
            Log::channel('daily')->error('[RECALL] No se pudo registrar el bot para su video.', ['bot_id' => $bot_id, 'error' => get_class($e)]);
        }
    }

    /**
     * Convierte el array de utterances de Recall en texto plano legible.
     *
     * Formato resultante: "Speaker: texto\nSpeaker: texto\n..."
     * Las utterances con texto vacío son ignoradas.
     *
     * @param array $utterances Array de utterances devuelto por Recall.ai.
     *
     * @return string Transcripción formateada como texto plano.
     */
    public function format_transcript(array $utterances): string
    {
        /* Acumular líneas de la transcripción formateada. */
        $lines = [];

        foreach ($utterances as $utterance) {
            /* Nombre del speaker tal como lo identifica Recall (ej: "Tommy", "Invitado"). */
            $speaker = $utterance['speaker'] ?? 'Desconocido';

            /* Las palabras vienen en el array 'words', unirlas en una sola cadena. */
            $words = $utterance['words'] ?? [];
            $text  = implode(' ', array_column($words, 'text'));

            if (trim($text) !== '') {
                $lines[] = $speaker . ': ' . trim($text);
            }
        }

        return implode("\n", $lines);
    }
}

