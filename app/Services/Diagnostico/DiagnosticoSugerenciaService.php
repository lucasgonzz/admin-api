<?php

namespace App\Services\Diagnostico;

use App\Models\Admin;
use App\Models\DiagnosticoSugerencia;
use App\Models\LeadCuestionario;
use App\Models\WhatsappWebEnvio;
use App\Services\AdminPushNotificationService;
use App\Services\Conversations\SubjectConversationsService;
use App\Services\DeepSeekClient;
use App\Services\LeadAiProveedor;
use App\Services\ManualRepositoryService;
use App\Services\RespaldoDeepSeek;
use App\Services\SupportWhatsappOpenerService;
use App\Services\WhatsappProtocolService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Las sugerencias de respuesta para quien completó el diagnóstico web (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * Cuando el lead le contesta a Lucas, {@see procesar_pendientes()} (el comando de cada minuto) le pide a DeepSeek la respuesta con el estilo de Lucas
 * ({@see DiagnosticoSugerenciaPrompt}), la guarda como `lista` y avisa por push; Lucas también puede pedirla a mano ({@see pedir_a_mano()}). **Una sugerencia
 * NUNCA se manda sola**: Lucas la lee, la edita y la envía (o la descarta) desde la conversación del diagnóstico.
 *
 * El webhook del número personal no dispara nada de esto (su contrato lo prohíbe): la sugerencia sale del comando, un minuto y medio después.
 */
class DiagnosticoSugerenciaService
{
    /** Segundos máximos de la llamada a la IA (con herramientas puede tardar 20 a 60). */
    const TIMEOUT_DE_LA_IA = 90;

    /** Rondas en las que la IA puede usar herramientas; después se le pide sí o sí la respuesta. */
    const RONDAS_CON_HERRAMIENTAS = 3;

    /** Segundos durante los que una sugerencia `generando` bloquea pedir otra para el mismo diagnóstico. */
    const SEGUNDOS_DEL_CANDADO = 120;

    /** Minutos que se espera la transcripción de un audio antes de sugerir sin ella. */
    const MINUTOS_DE_ESPERA_DEL_AUDIO = 5;

    /** Máximo de caracteres que devuelve una herramienta (el posicionamiento es larguísimo). */
    const MAXIMO_DE_LA_HERRAMIENTA = 60000;

    /** @var DiagnosticoSugerenciaPrompt Arma el pedido y revisa la respuesta. */
    private $prompt;

    /** @var SubjectConversationsService Mensajes del chat del número personal. */
    private $conversaciones;

    /** @var PrimerContactoCatalogo Sabe si «el nombre» es el de una persona (para el aviso). */
    private $catalogo;

    /**
     * @param DiagnosticoSugerenciaPrompt $prompt         El texto del pedido.
     * @param SubjectConversationsService $conversaciones Lectura del chat.
     * @param PrimerContactoCatalogo      $catalogo       Reglas del nombre.
     */
    public function __construct(DiagnosticoSugerenciaPrompt $prompt, SubjectConversationsService $conversaciones, PrimerContactoCatalogo $catalogo)
    {
        $this->prompt         = $prompt;
        $this->conversaciones = $conversaciones;
        $this->catalogo       = $catalogo;
    }

    /**
     * Genera una sugerencia para un diagnóstico: la deja `generando`, le pide la respuesta a la IA y la deja `lista` (la anterior `lista` pasa a
     * `reemplazada`) o `fallida` con su error. **No envía nada y no avisa**: eso lo decide quien llama.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param string           $origen       `automatica` o `manual`.
     * @param int|null         $admin_id     Admin que la pidió (null si fue el comando).
     * @param int|null         $responde_a   Id del mensaje entrante al que responde.
     *
     * @return DiagnosticoSugerencia La fila, en su estado final.
     */
    public function generar(LeadCuestionario $cuestionario, string $origen, ?int $admin_id, ?int $responde_a): DiagnosticoSugerencia
    {
        $sugerencia = DiagnosticoSugerencia::query()->create([
            'lead_cuestionario_id'  => $cuestionario->id,
            'chat_telefono'         => (string) $cuestionario->telefono,
            'responde_a_mensaje_id' => $responde_a,
            'origen'                => $origen,
            'estado'                => DiagnosticoSugerencia::ESTADO_GENERANDO,
            'modelo'                => mb_substr(LeadAiProveedor::modelo(), 0, 60),
            'pedida_por_admin_id'   => $admin_id,
        ]);

        try {
            $ahora    = Carbon::now();
            $mensajes = $this->conversaciones->personal_messages_for_phone((string) $cuestionario->telefono, null, DiagnosticoSugerenciaPrompt::MENSAJES_DEL_CHAT);
            $turnos   = $this->prompt->turnos($mensajes['mensajes']);

            $respaldo = new RespaldoDeepSeek('diagnostico_sugerencia');
            $texto    = $this->preguntarle_a_la_ia($this->prompt->sistema(), $this->prompt->contenido($cuestionario, $turnos, $ahora, $mensajes['mensajes']), $respaldo);
            $leido    = $this->prompt->parsear($texto);

            $advertencias = $this->prompt->advertencias($leido['burbujas']);
            $burbujas     = array_slice($leido['burbujas'], 0, DiagnosticoSugerenciaPrompt::MAXIMO_DE_BURBUJAS);

            DB::transaction(function () use ($sugerencia, $cuestionario, $burbujas, $leido, $advertencias, $respaldo) {
                /* La anterior que seguía `lista` ya no vale: manda la nueva. Una `manual` (la pidió Lucas) sólo la reemplaza otra `manual`. */
                $anteriores = DiagnosticoSugerencia::query()
                    ->where('lead_cuestionario_id', $cuestionario->id)
                    ->where('id', '!=', $sugerencia->id)
                    ->where('estado', DiagnosticoSugerencia::ESTADO_LISTA);
                if ($sugerencia->origen !== DiagnosticoSugerencia::ORIGEN_MANUAL) {
                    $anteriores->where('origen', '!=', DiagnosticoSugerencia::ORIGEN_MANUAL);
                }
                $anteriores->update(['estado' => DiagnosticoSugerencia::ESTADO_REEMPLAZADA, 'updated_at' => Carbon::now()->toDateTimeString()]);

                $sugerencia->update([
                    'estado'       => DiagnosticoSugerencia::ESTADO_LISTA,
                    'burbujas'     => $burbujas,
                    'razonamiento' => $leido['razonamiento'],
                    'advertencias' => $advertencias,
                    'modelo'       => mb_substr((string) ($respaldo->modelo_efectivo() ?? LeadAiProveedor::modelo()), 0, 60),
                    'error'        => null,
                ]);
            });
        } catch (\Throwable $e) {
            /* El detalle puede traer texto del cliente o de la IA: al log va sólo el tipo y un mensaje corto, a la fila un motivo genérico. */
            Log::warning('Diagnóstico: la IA no pudo armar la sugerencia.', ['sugerencia_id' => $sugerencia->id, 'error' => get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 160)]);
            $sugerencia->update([
                'estado' => DiagnosticoSugerencia::ESTADO_FALLIDA,
                'error'  => mb_substr($this->motivo_del_fallo($e), 0, 255),
            ]);
        }

        return $sugerencia->fresh();
    }

    /**
     * Avisa por push a los admins de la conversación que hay una respuesta sugerida. Un fallo del push sólo se anota.
     *
     * Usa la instancia que registra el contenedor (`app(AdminPushNotificationService::class)`), no una llamada estática directa: así una prueba puede
     * sustituir el cliente de push sin salir a la red.
     *
     * @param DiagnosticoSugerencia $sugerencia La sugerencia `lista`.
     * @param string|null           $cuerpo     Texto del aviso; null = el de siempre («<quien> respondió el diagnóstico: hay una respuesta sugerida»). El seguimiento diario
     *                                          de Claude pasa el suyo («Seguimiento de <quien>: <motivo>»).
     *
     * @return void
     */
    public function avisar(DiagnosticoSugerencia $sugerencia, ?string $cuerpo = null): void
    {
        $cuestionario = $sugerencia->lead_cuestionario_id !== null ? LeadCuestionario::query()->find((int) $sugerencia->lead_cuestionario_id) : null;
        if ($cuestionario === null) {
            return;
        }

        $quien = $this->como_se_llama($cuestionario);
        $datos = ['url' => '/diagnosticos?conversacion=' . $cuestionario->id, 'tag' => 'diag-sug-' . $cuestionario->id];

        /* Sin texto propio, el aviso de siempre de la sugerencia automática. */
        if ($cuerpo === null) {
            $cuerpo = $quien . ' respondió el diagnóstico: hay una respuesta sugerida';
        }

        try {
            foreach (DiagnosticoWhatsappSettings::admins_de_la_conversacion() as $admin_id) {
                app(AdminPushNotificationService::class)->send_to_admin($admin_id, 'Diagnóstico web', $cuerpo, $datos);
            }
            $sugerencia->update(['push_enviado_at' => Carbon::now()]);
        } catch (\Throwable $e) {
            Log::warning('Diagnóstico: no se pudo avisar por push de la sugerencia.', ['sugerencia_id' => $sugerencia->id, 'error' => get_class($e)]);
        }
    }

    /**
     * Busca los diagnósticos cuyo lead contestó y todavía no tienen sugerencia, y genera hasta `por_corrida` (y avisa de cada una que sale `lista`).
     *
     * Lo corre el comando de cada minuto. Un chat entra si su último mensaje (sin contar reacciones) es un ENTRANTE que no viene del historial
     * sincronizado, de entre `espera_segundos` y `ventana_horas` de antigüedad, y su teléfono tiene un diagnóstico que no es de ensayo, de los
     * últimos `dias_del_diagnostico` días. No entra si ya hay una sugerencia (en el estado que sea) para ese mensaje: una `fallida` no se reintenta
     * sola. Un audio sin transcribir espera hasta 5 minutos a que llegue su texto. Nunca manda nada a Kapso.
     *
     * @param Carbon $ahora Momento actual.
     *
     * @return int Cuántas sugerencias se generaron en esta corrida (listas o fallidas).
     */
    public function procesar_pendientes(Carbon $ahora): int
    {
        $espera  = (int) config('cuestionario.sugerencias.espera_segundos', 90);
        $ventana = (int) config('cuestionario.sugerencias.ventana_horas', 48);
        $dias    = (int) config('cuestionario.sugerencias.dias_del_diagnostico', 30);
        $tope    = (int) config('cuestionario.sugerencias.por_corrida', 3);

        $candidatos = $this->entrantes_sin_responder($ahora, $espera, $ventana);
        if ($candidatos === []) {
            return 0;
        }

        /* Un solo pedido con los diagnósticos recientes que no son de ensayo; para cada teléfono vale el más nuevo. */
        $diagnosticos = [];
        $filas        = DB::table('lead_cuestionarios')
            ->whereNull('eliminado_at') // El DB::table no pasa por el SoftDeletes del modelo: se filtra a mano (un diagnóstico eliminado no se procesa).
            ->where('ensayo', false)
            ->where('created_at', '>=', $ahora->copy()->subDays($dias)->toDateTimeString())
            ->orderBy('id')
            ->get(['id', 'telefono']);
        foreach ($filas as $fila) {
            $diagnosticos[$this->ultimos_diez_digitos((string) $fila->telefono)] = (int) $fila->id;
        }

        /* Mensajes que ya tienen una sugerencia (en cualquier estado). */
        $ya_sugeridos = array_flip(array_map('intval', DB::table('diagnostico_sugerencias')
            ->whereIn('responde_a_mensaje_id', array_column($candidatos, 'id'))
            ->pluck('responde_a_mensaje_id')
            ->all()));

        $generadas = 0;
        foreach ($candidatos as $candidato) {
            if ($generadas >= $tope) {
                break;
            }

            $clave = $this->ultimos_diez_digitos((string) $candidato->chat_telefono);
            if (! isset($diagnosticos[$clave]) || isset($ya_sugeridos[(int) $candidato->id])) {
                continue;
            }

            /* Un audio que todavía no se transcribió espera un rato (el job lo transcribe en segundo plano). */
            $es_audio_sin_texto = (string) $candidato->tipo === 'audio' && trim((string) $candidato->cuerpo) === '';
            if ($es_audio_sin_texto && Carbon::parse($candidato->sent_at)->gt($ahora->copy()->subMinutes(self::MINUTOS_DE_ESPERA_DEL_AUDIO))) {
                continue;
            }

            $cuestionario = LeadCuestionario::query()->find($diagnosticos[$clave]);
            if ($cuestionario === null) {
                continue;
            }

            $sugerencia = $this->generar($cuestionario, DiagnosticoSugerencia::ORIGEN_AUTOMATICA, null, (int) $candidato->id);
            $generadas++;

            if ($sugerencia->estado === DiagnosticoSugerencia::ESTADO_LISTA) {
                $this->avisar($sugerencia);
            }
        }

        return $generadas;
    }

    /**
     * Pedido de Lucas a mano (`POST conversacion/sugerencia`): genera una sugerencia `manual` y la devuelve.
     *
     * Si ya hay una `generando` de hace menos de 2 minutos para ese diagnóstico, no se llama a la IA (409 `sugerencia_en_curso`). Una `generando`
     * más vieja se da por cortada (`fallida`). La anterior `lista` pasa a `reemplazada` sola al terminar la nueva (por eso la bandera `reemplazar` del
     * contrato se acepta pero no cambia nada).
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param Admin            $admin        Quien la pide.
     *
     * @return array{status: int, sugerencia?: DiagnosticoSugerencia, code?: string, message?: string} 200 con la sugerencia `lista`; 409 `sugerencia_en_curso`; 502 `ia_no_disponible` (con la sugerencia `fallida`).
     */
    public function pedir_a_mano(LeadCuestionario $cuestionario, Admin $admin): array
    {
        $corte = Carbon::now()->subSeconds(self::SEGUNDOS_DEL_CANDADO)->toDateTimeString();

        $en_curso = DiagnosticoSugerencia::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('estado', DiagnosticoSugerencia::ESTADO_GENERANDO)
            ->where('created_at', '>', $corte)
            ->exists();
        if ($en_curso) {
            return ['status' => 409, 'code' => 'sugerencia_en_curso', 'message' => 'Ya se está armando una sugerencia para este diagnóstico: esperá unos segundos.'];
        }

        /* Una `generando` que pasó el candado se cortó (el proceso murió): se da por fallida para que no quede colgada. */
        DiagnosticoSugerencia::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('estado', DiagnosticoSugerencia::ESTADO_GENERANDO)
            ->where('created_at', '<=', $corte)
            ->update(['estado' => DiagnosticoSugerencia::ESTADO_FALLIDA, 'error' => 'Se cortó antes de terminar.', 'updated_at' => Carbon::now()->toDateTimeString()]);

        $sugerencia = $this->generar($cuestionario, DiagnosticoSugerencia::ORIGEN_MANUAL, (int) $admin->id, $this->ultimo_entrante_del_chat((string) $cuestionario->telefono));

        if ($sugerencia->estado !== DiagnosticoSugerencia::ESTADO_LISTA) {
            return ['status' => 502, 'code' => 'ia_no_disponible', 'message' => 'La IA no pudo armar la sugerencia ahora. Probá de nuevo en un rato.', 'sugerencia' => $sugerencia];
        }

        return ['status' => 200, 'sugerencia' => $sugerencia];
    }

    /**
     * Descarta una sugerencia `lista`.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     * @param int              $sugerencia_id Id de la sugerencia.
     * @param Admin            $admin         Quien la descarta.
     *
     * @return array{status: int, sugerencia?: DiagnosticoSugerencia, code?: string, message?: string} 200; 404 `sugerencia_inexistente`; 409 `sugerencia_no_vigente`.
     */
    public function descartar(LeadCuestionario $cuestionario, int $sugerencia_id, Admin $admin): array
    {
        $sugerencia = DiagnosticoSugerencia::query()->where('id', $sugerencia_id)->where('lead_cuestionario_id', $cuestionario->id)->first();
        if ($sugerencia === null) {
            return ['status' => 404, 'code' => 'sugerencia_inexistente', 'message' => 'No hay una sugerencia con ese id en este diagnóstico.'];
        }

        $ahora      = Carbon::now()->toDateTimeString();
        $descartadas = DiagnosticoSugerencia::query()
            ->where('id', $sugerencia->id)
            ->where('estado', DiagnosticoSugerencia::ESTADO_LISTA)
            ->update([
                'estado'                => DiagnosticoSugerencia::ESTADO_DESCARTADA,
                'decidida_por_admin_id' => (int) $admin->id,
                'decidida_at'           => $ahora,
                'updated_at'            => $ahora,
            ]);
        if ($descartadas !== 1) {
            return ['status' => 409, 'code' => 'sugerencia_no_vigente', 'message' => 'Esa sugerencia ya no está vigente.'];
        }

        return ['status' => 200, 'sugerencia' => $sugerencia->fresh()];
    }

    /**
     * Deja `enviada` la sugerencia que Lucas aprobó (con lo que realmente salió, ya editado) y, si fue por la cola de WhatsApp Web, enlaza el envío.
     *
     * Si la sugerencia no existe, es de otro diagnóstico o ya no está `lista`, no hace nada: el envío ya salió y no se frena por esto.
     *
     * @param LeadCuestionario $cuestionario    El diagnóstico.
     * @param int              $sugerencia_id   Id de la sugerencia aprobada.
     * @param Admin            $admin           Quien la aprobó.
     * @param array<int, string> $burbujas      Lo que se mandó.
     * @param WhatsappWebEnvio|null $envio_web  Envío de la cola de WhatsApp Web, si salió por ahí.
     *
     * @return void
     */
    public function marcar_enviada(LeadCuestionario $cuestionario, int $sugerencia_id, Admin $admin, array $burbujas, ?WhatsappWebEnvio $envio_web = null): void
    {
        $ahora = Carbon::now()->toDateTimeString();

        $marcadas = DiagnosticoSugerencia::query()
            ->where('id', $sugerencia_id)
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('estado', DiagnosticoSugerencia::ESTADO_LISTA)
            ->update([
                'estado'                => DiagnosticoSugerencia::ESTADO_ENVIADA,
                'burbujas_enviadas'     => json_encode(array_values($burbujas), JSON_UNESCAPED_UNICODE),
                'decidida_por_admin_id' => (int) $admin->id,
                'decidida_at'           => $ahora,
                'updated_at'            => $ahora,
            ]);

        if ($marcadas === 1 && $envio_web !== null) {
            $envio_web->update(['diagnostico_sugerencia_id' => $sugerencia_id]);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Internos
    // ---------------------------------------------------------------------------------------------

    /**
     * Los últimos entrantes sin responder, uno por chat, del más viejo al más nuevo (ver {@see procesar_pendientes()} para el criterio).
     *
     * @param Carbon $ahora   Momento actual.
     * @param int    $espera  Segundos mínimos de antigüedad.
     * @param int    $ventana Horas máximas de antigüedad.
     *
     * @return array<int, object> Filas de `whatsapp_personal_messages` (`id`, `chat_telefono`, `tipo`, `cuerpo`, `sent_at`).
     */
    private function entrantes_sin_responder(Carbon $ahora, int $espera, int $ventana): array
    {
        $entrantes = DB::table('whatsapp_personal_messages')
            ->where('direccion', 'in')
            ->where('origen', '!=', 'history_sync')
            ->where('tipo', '!=', 'reaction')
            ->where('sent_at', '>=', $ahora->copy()->subHours($ventana)->toDateTimeString())
            ->where('sent_at', '<=', $ahora->copy()->subSeconds($espera)->toDateTimeString())
            ->orderBy('sent_at')
            ->orderBy('id')
            ->get(['id', 'chat_telefono', 'tipo', 'cuerpo', 'sent_at']);

        /* El último de cada chat. */
        $ultimos = [];
        foreach ($entrantes as $entrante) {
            $ultimos[(string) $entrante->chat_telefono] = $entrante;
        }

        $sin_responder = [];
        foreach ($ultimos as $chat => $entrante) {
            /* Si después hubo cualquier otro mensaje (Lucas contestó, o el lead escribió de nuevo por el historial), el último ya no es éste. */
            $hay_despues = DB::table('whatsapp_personal_messages')
                ->where('chat_telefono', $chat)
                ->where('tipo', '!=', 'reaction')
                ->where(function ($despues) use ($entrante) {
                    $despues->where('sent_at', '>', $entrante->sent_at)
                        ->orWhere(function ($igual) use ($entrante) {
                            $igual->where('sent_at', $entrante->sent_at)->where('id', '>', $entrante->id);
                        });
                })
                ->exists();
            if (! $hay_despues) {
                $sin_responder[] = $entrante;
            }
        }

        /* Del más viejo al más nuevo (el tope por corrida atiende primero al que más espera). */
        usort($sin_responder, function ($a, $b) {
            $por_hora = strcmp((string) $a->sent_at, (string) $b->sent_at);

            return $por_hora !== 0 ? $por_hora : ((int) $a->id <=> (int) $b->id);
        });

        return $sin_responder;
    }

    /**
     * Id del último mensaje entrante (que no sea del historial) del chat de un teléfono, o null.
     *
     * @param string $telefono Teléfono del diagnóstico.
     *
     * @return int|null
     */
    public function ultimo_entrante_del_chat(string $telefono): ?int
    {
        $chats = array_values(array_unique(array_merge([$telefono], $this->conversaciones->personal_chats([$telefono]))));

        $id = DB::table('whatsapp_personal_messages')
            ->whereIn('chat_telefono', $chats)
            ->where('direccion', 'in')
            ->where('origen', '!=', 'history_sync')
            ->where('tipo', '!=', 'reaction')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Le pide a la IA la respuesta, con hasta 3 rondas de herramientas (posicionamiento y manual) y una última ronda sin herramientas.
     *
     * @param string           $sistema  El `system`.
     * @param string           $contenido El mensaje del usuario.
     * @param RespaldoDeepSeek $respaldo  Respaldo de modelo del turno.
     *
     * @return string El texto de la respuesta final.
     *
     * @throws \RuntimeException Si la IA responde con error, se corta o no contesta.
     */
    private function preguntarle_a_la_ia(string $sistema, string $contenido, RespaldoDeepSeek $respaldo): string
    {
        $http     = DeepSeekClient::http(self::TIMEOUT_DE_LA_IA);
        $mensajes = [['role' => 'user', 'content' => $contenido]];

        for ($ronda = 1; $ronda <= self::RONDAS_CON_HERRAMIENTAS + 1; $ronda++) {
            $pedido = [
                'model'      => LeadAiProveedor::modelo(),
                'max_tokens' => 1500,
                'system'     => [['type' => 'text', 'text' => $sistema]],
                'messages'   => $mensajes,
            ];
            /* En la última ronda no se ofrecen herramientas: la IA tiene que contestar con lo que leyó. */
            if ($ronda <= self::RONDAS_CON_HERRAMIENTAS) {
                $pedido['tools'] = $this->prompt->herramientas();
            }

            $respuesta = LeadAiProveedor::enviar($http, $pedido, self::TIMEOUT_DE_LA_IA, $respaldo);
            if ($respuesta->failed()) {
                throw new \RuntimeException('DeepSeek respondió HTTP ' . $respuesta->status() . '.');
            }

            $cuerpo   = $respuesta->json();
            $contenido_de_la_ia = is_array($cuerpo) && isset($cuerpo['content']) && is_array($cuerpo['content']) ? $cuerpo['content'] : [];
            $motivo   = is_array($cuerpo) && isset($cuerpo['stop_reason']) ? (string) $cuerpo['stop_reason'] : '';

            if ($motivo === 'tool_use' && $ronda <= self::RONDAS_CON_HERRAMIENTAS) {
                $mensajes[]  = ['role' => 'assistant', 'content' => $contenido_de_la_ia];
                $resultados  = [];
                foreach ($contenido_de_la_ia as $bloque) {
                    if (is_array($bloque) && isset($bloque['type']) && $bloque['type'] === 'tool_use') {
                        $resultados[] = [
                            'type'        => 'tool_result',
                            'tool_use_id' => isset($bloque['id']) ? (string) $bloque['id'] : '',
                            'content'     => $this->ejecutar_herramienta(isset($bloque['name']) ? (string) $bloque['name'] : '', isset($bloque['input']) && is_array($bloque['input']) ? $bloque['input'] : []),
                        ];
                    }
                }
                $mensajes[] = ['role' => 'user', 'content' => $resultados];
                continue;
            }

            if ($motivo === 'max_tokens') {
                throw new \RuntimeException('La respuesta de la IA se cortó por el tope de tokens.');
            }

            $texto = trim(DeepSeekClient::texto_de($cuerpo));
            if ($texto === '') {
                throw new \RuntimeException('La IA contestó sin texto.');
            }

            return $texto;
        }

        throw new \RuntimeException('La IA no llegó a una respuesta final.');
    }

    /**
     * Ejecuta una herramienta de la IA: lee el posicionamiento o un archivo del manual. Nunca lanza: el error vuelve como texto para que la IA lo lea.
     *
     * @param string               $nombre Nombre de la herramienta.
     * @param array<string, mixed> $entrada Parámetros que mandó la IA.
     *
     * @return string
     */
    private function ejecutar_herramienta(string $nombre, array $entrada): string
    {
        try {
            if ($nombre === 'get_recurso') {
                $recurso = isset($entrada['nombre']) ? (string) $entrada['nombre'] : '';
                if ($recurso !== 'posicionamiento') {
                    return 'Error: el único recurso disponible es «posicionamiento».';
                }
                $contenido = app(WhatsappProtocolService::class)->getRecurso('posicionamiento');

                return $contenido !== '' ? mb_substr($contenido, 0, self::MAXIMO_DE_LA_HERRAMIENTA) : 'Error: el posicionamiento no está disponible ahora. No afirmes funcionalidades que no conozcas.';
            }

            if ($nombre === 'get_manual_file') {
                $contenido = app(ManualRepositoryService::class)->get_file(isset($entrada['path']) ? (string) $entrada['path'] : '');

                return mb_substr($contenido, 0, self::MAXIMO_DE_LA_HERRAMIENTA);
            }
        } catch (\Throwable $e) {
            return 'Error: no se pudo leer (' . mb_substr($e->getMessage(), 0, 120) . ').';
        }

        return 'Error: herramienta desconocida.';
    }

    /**
     * Cómo se nombra al lead en el aviso: su primer nombre si lo que escribió parece el de una persona, y si no el nombre del negocio.
     *
     * @param LeadCuestionario $cuestionario El diagnóstico.
     *
     * @return string
     */
    public function como_se_llama(LeadCuestionario $cuestionario): string
    {
        $nombre  = trim((string) $cuestionario->nombre);
        $negocio = trim((string) $cuestionario->negocio);

        if ($this->catalogo->es_nombre_de_persona($nombre, $negocio)) {
            return SupportWhatsappOpenerService::primer_nombre($nombre);
        }

        return $negocio !== '' ? $negocio : 'Un lead';
    }

    /**
     * Texto corto y sin datos privados para la columna `error` de una sugerencia fallida.
     *
     * @param \Throwable $e La excepción.
     *
     * @return string
     */
    private function motivo_del_fallo(\Throwable $e): string
    {
        if ($e instanceof \RuntimeException) {
            return $e->getMessage();
        }

        return 'No se pudo hablar con la IA (' . get_class($e) . ').';
    }

    /**
     * Los últimos 10 dígitos de un teléfono (característica y abonado): reconocen el mismo número guardado como `+549…`, `+54…` o sin país.
     *
     * @param string $telefono Teléfono en cualquier formato.
     *
     * @return string
     */
    public function ultimos_diez_digitos(string $telefono): string
    {
        return substr((string) preg_replace('/\D+/', '', $telefono), -10);
    }
}
