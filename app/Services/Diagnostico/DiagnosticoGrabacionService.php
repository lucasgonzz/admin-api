<?php

namespace App\Services\Diagnostico;

use App\Jobs\ProcesarGrabacionDelDiagnosticoJob;
use App\Models\Admin;
use App\Models\DiagnosticoGrabacion;
use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Models\RecallConfig;
use App\Services\CallSummaryService;
use App\Services\MetaConversionesService;
use App\Services\RecallService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Bot de Recall que graba, transcribe y resume la videollamada de un diagnóstico web (misión diagnostico-embudo-propio, U4, D5).
 *
 * Reúne todo el ciclo en un solo lugar:
 *  - {@see enviar()}: Lucas manda el bot (`POST cuestionarios/{id}/grabaciones`): valida el link, evita dos grabaciones a la vez y da de alta el bot
 *    (programado con `join_at` si la reunión es futura);
 *  - {@see al_recibir_evento()}: el webhook de Recall mueve el estado y con `bot.done` encola {@see ProcesarGrabacionDelDiagnosticoJob};
 *  - {@see procesar()}: baja la transcripción, la resume y la deja `lista`; da la reunión por realizada (camino de U1 hacia Meta);
 *  - {@see cancelar()}: Lucas saca al bot (programado o en la llamada) o lo reemplaza con «mandar ahora»;
 *  - {@see conciliar()}: el comando de cada 5 minutos cubre lo que el webhook no avisó.
 *
 * 🔴 NO usa `LeadCall` ni `CallSummaryService::process_transcript_for_call()`: esos crean socios sugeridos, avisan al equipo por WhatsApp, pasan el lead a
 * `closer_activo` y mueven el tablero. La grabación de un diagnóstico sólo guarda transcripción y resumen.
 */
class DiagnosticoGrabacionService
{
    /** Hosts de videollamada admitidos (el de Zoom admite subdominios, como `us02web.zoom.us`). */
    const HOSTS_DE_VIDEOLLAMADA = ['meet.google.com', 'zoom.us', 'teams.microsoft.com', 'teams.live.com'];

    /** Minutos de margen: si la reunión empieza dentro de menos que esto, el bot entra ya en vez de programarse. */
    const MINUTOS_PARA_PROGRAMAR = 10;

    /** Horas que se espera a un bot programado después de su hora de entrada antes de darlo por perdido. */
    const HORAS_PARA_DAR_POR_PERDIDO = 3;

    /** Horas hacia atrás que mira el conciliador (una grabación más vieja que esto queda como está). */
    const HORAS_DEL_CONCILIADOR = 24;

    /** Minutos que tienen que pasar desde el último encolado para que el conciliador vuelva a encolar el procesado (y para dar por muerta una toma de un job). */
    const MINUTOS_ENTRE_ENCOLADOS = 10;

    /** Intentos de procesado con falla momentánea de Recall antes de pasar a `error`. */
    const INTENTOS_MAXIMOS = 6;

    /** Horas desde la hora de entrada (o desde que se mandó el bot) después de las cuales una falla momentánea ya no se reintenta. */
    const HORAS_MAXIMAS_DE_REINTENTO = 24;

    /** Texto que le dice a Lucas que el bot programado se canceló porque cambió la fecha de la reunión. */
    const AVISO_BOT_CANCELADO_POR_LA_FECHA = 'Se canceló el bot programado: mandalo de nuevo para la fecha nueva.';

    /** Lo que se le dice a Lucas cuando Recall no pudo cancelar el bot y la grabación igual quedó cancelada. */
    const AVISO_RECALL_NO_CANCELO = 'La grabación quedó cancelada acá, pero Recall no pudo cancelar el bot: si ya entró a la videollamada, sacalo a mano.';

    /** Motivos que da Recall (`sub_code`) traducidos a algo que se entiende. */
    const MOTIVOS_DE_RECALL = [
        'timeout_exceeded_waiting_room' => 'nadie admitió al bot desde la sala de espera',
        'bot_kicked_from_waiting_room'  => 'lo rechazaron en la sala de espera',
        'bot_kicked_from_call'          => 'lo sacaron de la videollamada',
        'meeting_not_found'             => 'la reunión no existe o el link no sirve',
        'meeting_not_started'           => 'la reunión todavía no había empezado',
        'timeout_exceeded_noone_joined' => 'no entró nadie a la videollamada',
        'timeout_exceeded_everyone_left' => 'todos se fueron de la videollamada',
        'timeout_exceeded_only_bots_detected_using_participant_events' => 'sólo había bots en la videollamada',
    ];

    /** Estados de Recall en los que el bot está en la videollamada (en la sala de espera o grabando). */
    const CODIGOS_EN_LA_LLAMADA = ['joining_call', 'in_waiting_room', 'in_call_not_recording', 'recording_permission_allowed', 'recording_permission_denied', 'in_call_recording'];

    /**
     * Manda el bot a la videollamada del diagnóstico y deja la fila `programado`.
     *
     * @param int                  $cuestionario_id Id del diagnóstico.
     * @param array<string, mixed> $datos           Cuerpo del pedido: `meet_url` opcional (si falta se usa `reunion_meet_url`) y `ahora` opcional.
     * @param Admin                $admin           Admin que lo manda.
     *
     * @return array{status: int, body: array<string, mixed>} 201 `{grabacion}`; 404 `cuestionario_inexistente`; 422 `{errores}` (sin link, link que no es de
     *                                                       una videollamada o Recall sin configurar); 409 si ya hay una en la llamada, procesando o
     *                                                       entrando ya; 502 si Recall falla (la fila queda `error` con el motivo). `ahora: true` entra
     *                                                       ya y reemplaza a un bot programado para más adelante.
     */
    public function enviar(int $cuestionario_id, array $datos, Admin $admin): array
    {
        $cuestionario = LeadCuestionario::query()->whereKey($cuestionario_id)->first();
        if ($cuestionario === null) {
            return ['status' => 404, 'body' => ['message' => 'No hay un diagnóstico con ese id.', 'code' => 'cuestionario_inexistente']];
        }

        /* El link: el pegado por Lucas y, si no, el de la reunión del diagnóstico. */
        $pegado = isset($datos['meet_url']) && is_string($datos['meet_url']) ? trim($datos['meet_url']) : '';
        $link   = $pegado !== '' ? $pegado : trim((string) $cuestionario->reunion_meet_url);
        if ($link === '') {
            return $this->rechazo(422, 'meet_url', 'Falta el link de la videollamada: pegalo para mandar el bot.');
        }
        if (! $this->es_link_de_videollamada($link)) {
            return $this->rechazo(422, 'meet_url', 'El link tiene que ser de Google Meet, Zoom o Teams (https).');
        }

        /* Sin Recall configurado no hay nada que hacer. */
        if (! RecallConfig::query()->where('is_active', true)->exists()) {
            return $this->rechazo(422, 'recall', 'Recall no está configurado: cargá la clave en la configuración antes de mandar el bot.');
        }

        /* «Mandar ahora»: entra ya aunque la reunión sea futura. */
        $ahora = isset($datos['ahora']) && filter_var($datos['ahora'], FILTER_VALIDATE_BOOLEAN);

        /* Hora de entrada: sólo se programa si NO es «ahora», la reunión es futura con más de 10 minutos de margen y el link es el de la reunión (si Lucas
           pegó otro link, no se sabe cuándo entra: va ahora). */
        $inicio        = $cuestionario->reunion_inicio !== null ? Carbon::parse($cuestionario->reunion_inicio) : null;
        $es_el_link    = $pegado === '' || $pegado === trim((string) $cuestionario->reunion_meet_url);
        $join_at       = ! $ahora && $es_el_link && $inicio !== null && $inicio->greaterThan(Carbon::now()->addMinutes(self::MINUTOS_PARA_PROGRAMAR)) ? $inicio : null;

        /* La fila se crea bajo el candado del diagnóstico: dos pedidos a la vez no dejan dos bots en curso. Un bot programado para más adelante (con `join_at`,
           todavía sin entrar) no bloquea: se lo reemplaza y se lo cancela en Recall después. */
        $reemplazadas = [];
        $grabacion    = DB::transaction(function () use ($cuestionario, $link, $join_at, $admin, &$reemplazadas) {
            LeadCuestionario::query()->whereKey($cuestionario->id)->lockForUpdate()->first();
            $en_curso = DiagnosticoGrabacion::query()
                ->where('lead_cuestionario_id', (int) $cuestionario->id)
                ->whereIn('estado', DiagnosticoGrabacion::ESTADOS_EN_CURSO)
                ->get();
            foreach ($en_curso as $fila) {
                $es_programada_a_futuro = (string) $fila->estado === DiagnosticoGrabacion::ESTADO_PROGRAMADO && $fila->join_at !== null;
                if (! $es_programada_a_futuro) {
                    return null;
                }
            }
            foreach ($en_curso as $fila) {
                $fila->update(['estado' => DiagnosticoGrabacion::ESTADO_CANCELADO]);
                $reemplazadas[] = $fila;
            }

            return DiagnosticoGrabacion::create([
                'lead_cuestionario_id' => (int) $cuestionario->id,
                'lead_id'              => $cuestionario->lead_id !== null ? (int) $cuestionario->lead_id : null,
                'meet_url'             => $link,
                'estado'               => DiagnosticoGrabacion::ESTADO_PROGRAMADO,
                'join_at'              => $join_at,
                'admin_id'             => (int) $admin->id,
            ]);
        });
        if ($grabacion === null) {
            return ['status' => 409, 'body' => ['message' => 'Ya hay una grabación en curso para este diagnóstico.', 'code' => 'grabacion_en_curso']];
        }

        /* Los bots programados que se reemplazaron se cancelan en Recall (llamada de red, fuera de la transacción). */
        foreach ($reemplazadas as $vieja) {
            $this->cancelar_en_recall($vieja);
        }

        /* El alta del bot en Recall (fuera de la transacción: es una llamada de red). */
        $recall = app(RecallService::class);
        $bot_id = $recall->enviar_bot_a_la_videollamada($link, $join_at);
        if ($bot_id === null) {
            $motivo = $recall->ultimo_error() !== null ? $recall->ultimo_error() : 'Recall no respondió';
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_ERROR, 'error' => mb_substr($motivo, 0, 255)]);

            return ['status' => 502, 'body' => ['message' => 'No se pudo mandar el bot: ' . $motivo . '.', 'grabacion' => $this->presentar($grabacion->fresh())]];
        }

        $grabacion->update(['recall_bot_id' => (string) $bot_id]);

        /* Si mientras se daba de alta la cancelaron (otro pedido la reemplazó), el bot recién creado no puede quedar suelto en Recall. */
        if ((string) $grabacion->fresh()->estado === DiagnosticoGrabacion::ESTADO_CANCELADO) {
            $this->cancelar_en_recall($grabacion->fresh());
        }

        return ['status' => 201, 'body' => ['grabacion' => $this->presentar($grabacion->fresh())]];
    }

    /**
     * Las grabaciones de un diagnóstico, la más nueva primero.
     *
     * @param int $cuestionario_id Id del diagnóstico.
     *
     * @return array{status: int, body: array<string, mixed>} 200 `{grabaciones}`; 404 si el diagnóstico no existe.
     */
    public function listar(int $cuestionario_id): array
    {
        if (! LeadCuestionario::query()->whereKey($cuestionario_id)->exists()) {
            return ['status' => 404, 'body' => ['message' => 'No hay un diagnóstico con ese id.', 'code' => 'cuestionario_inexistente']];
        }

        $lista = [];
        foreach (DiagnosticoGrabacion::query()->where('lead_cuestionario_id', $cuestionario_id)->orderBy('id', 'desc')->get() as $grabacion) {
            $lista[] = $this->presentar($grabacion);
        }

        return ['status' => 200, 'body' => ['grabaciones' => $lista]];
    }

    /**
     * La grabación como la ven el panel, la ficha y el agente: estado, motivo, cuándo, resumen y transcripción.
     *
     * @param DiagnosticoGrabacion $grabacion         La fila.
     * @param bool                 $con_transcripcion Si va la transcripción completa. El listado general no la manda (sólo `tiene_transcripcion`): el detalle
     *                                                la pide con `GET cuestionarios/{id}/grabaciones` cuando se abre.
     *
     * @return array<string, mixed>
     */
    public function presentar(DiagnosticoGrabacion $grabacion, bool $con_transcripcion = true): array
    {
        $tiene_transcripcion = $grabacion->transcripcion !== null && (string) $grabacion->transcripcion !== '';
        $presentada          = [
            'id'                  => (int) $grabacion->id,
            'estado'              => (string) $grabacion->estado,
            'error'               => $grabacion->error !== null && (string) $grabacion->error !== '' ? (string) $grabacion->error : null,
            'meet_url'            => (string) $grabacion->meet_url,
            'join_at'             => $grabacion->join_at !== null ? $grabacion->join_at->toIso8601String() : null,
            'created_at'          => $grabacion->created_at !== null ? $grabacion->created_at->toIso8601String() : null,
            'terminada_at'        => $grabacion->terminada_at !== null ? $grabacion->terminada_at->toIso8601String() : null,
            'resumen'             => is_array($grabacion->resumen) ? $grabacion->resumen : null,
            'tiene_transcripcion' => $tiene_transcripcion,
        ];
        if ($con_transcripcion) {
            $presentada['transcripcion'] = $tiene_transcripcion ? (string) $grabacion->transcripcion : null;
        }

        return $presentada;
    }

    /**
     * Cancela una grabación en la llamada o programada (`DELETE cuestionarios/{id}/grabaciones/{grabacion_id}`): saca al bot en Recall (lo borra si todavía
     * no entró, lo hace salir si ya está) y deja la fila `cancelado`. Si Recall falla igual queda `cancelado` (para no bloquear a Lucas) con el error anotado
     * y la respuesta lo dice.
     *
     * @param int $cuestionario_id Id del diagnóstico.
     * @param int $grabacion_id    Id de la grabación.
     *
     * @return array{status: int, body: array<string, mixed>} 200 `{grabacion, recall_cancelado, aviso}`; 404 si el diagnóstico o la grabación no existen (o la
     *                                                       grabación es de otro diagnóstico); 409 si ya no se puede cancelar (procesando, lista, error…).
     */
    public function cancelar(int $cuestionario_id, int $grabacion_id): array
    {
        $grabacion = DiagnosticoGrabacion::query()->whereKey($grabacion_id)->where('lead_cuestionario_id', $cuestionario_id)->first();
        if ($grabacion === null || ! LeadCuestionario::query()->whereKey($cuestionario_id)->exists()) {
            return ['status' => 404, 'body' => ['message' => 'No hay una grabación con ese id en este diagnóstico.', 'code' => 'grabacion_inexistente']];
        }

        /* La transición es de una sola vez: si el webhook o el conciliador la movieron mientras tanto, no se cancela. */
        $cambiadas = DiagnosticoGrabacion::query()
            ->whereKey($grabacion->id)
            ->whereIn('estado', DiagnosticoGrabacion::ESTADOS_CANCELABLES)
            ->update(['estado' => DiagnosticoGrabacion::ESTADO_CANCELADO, 'updated_at' => Carbon::now()]);
        if ($cambiadas === 0) {
            return ['status' => 409, 'body' => ['message' => 'Esa grabación ya no se puede cancelar (el bot ya terminó o se cayó).', 'code' => 'grabacion_no_cancelable']];
        }

        $grabacion        = $grabacion->fresh();
        $recall_cancelado = $this->cancelar_en_recall($grabacion);

        return ['status' => 200, 'body' => [
            'grabacion'        => $this->presentar($grabacion->fresh()),
            'recall_cancelado' => $recall_cancelado,
            'aviso'            => $recall_cancelado ? null : self::AVISO_RECALL_NO_CANCELO,
        ]];
    }

    /**
     * Saca al bot de una grabación ya marcada `cancelado` en Recall. Si Recall falla anota el motivo en la fila (`error`) y sigue: la grabación queda cancelada
     * igual.
     *
     * @param DiagnosticoGrabacion $grabacion La grabación cancelada.
     *
     * @return bool true si Recall canceló el bot (o no había bot); false si falló.
     */
    private function cancelar_en_recall(DiagnosticoGrabacion $grabacion): bool
    {
        if ((string) $grabacion->recall_bot_id === '') {
            return true;
        }

        $recall = app(RecallService::class);
        if ($recall->cancelar_bot((string) $grabacion->recall_bot_id)) {
            return true;
        }

        $motivo = $recall->ultimo_error() !== null ? $recall->ultimo_error() : 'Recall no pudo cancelar el bot';
        $grabacion->update(['error' => mb_substr($motivo, 0, 255)]);

        return false;
    }

    /**
     * Al editar la fecha de la reunión: si hay un bot programado para la fecha vieja (`programado` con `join_at`) lo cancela en Recall, porque ya no entraría a
     * la hora de la reunión. Lo llama {@see \App\Services\Cuestionario\CuestionarioReunionService}.
     *
     * @param int $cuestionario_id Id del diagnóstico.
     *
     * @return string|null El aviso para Lucas (`aviso_grabacion`) si se canceló un bot; null si no había ninguno.
     */
    public function cancelar_programadas_por_cambio_de_fecha(int $cuestionario_id): ?string
    {
        $programadas = DiagnosticoGrabacion::query()
            ->where('lead_cuestionario_id', $cuestionario_id)
            ->where('estado', DiagnosticoGrabacion::ESTADO_PROGRAMADO)
            ->whereNotNull('join_at')
            ->get();
        if ($programadas->isEmpty()) {
            return null;
        }

        $cancelo = false;
        foreach ($programadas as $fila) {
            $cambiadas = DiagnosticoGrabacion::query()
                ->whereKey($fila->id)
                ->where('estado', DiagnosticoGrabacion::ESTADO_PROGRAMADO)
                ->update(['estado' => DiagnosticoGrabacion::ESTADO_CANCELADO, 'updated_at' => Carbon::now()]);
            if ($cambiadas > 0) {
                $this->cancelar_en_recall($fila->fresh());
                $cancelo = true;
            }
        }

        return $cancelo ? self::AVISO_BOT_CANCELADO_POR_LA_FECHA : null;
    }

    /**
     * Traduce el motivo (`sub_code`) que dio Recall a algo que se entiende, dejando siempre el código entre paréntesis.
     *
     * @param string|null $sub_code Código de Recall.
     *
     * @return string|null «la reunión no existe o el link no sirve (meeting_not_found)»; para un código que no se conoce, el código solo; null si no hay.
     */
    public function motivo_legible(?string $sub_code): ?string
    {
        if ($sub_code === null || trim($sub_code) === '') {
            return null;
        }

        $sub_code = trim($sub_code);
        if (isset(self::MOTIVOS_DE_RECALL[$sub_code])) {
            return self::MOTIVOS_DE_RECALL[$sub_code] . ' (' . $sub_code . ')';
        }

        return $sub_code;
    }

    /**
     * Si el bot es de la grabación de un diagnóstico, procesa el evento del webhook y avisa que ya está atendido.
     *
     * @param string      $bot_id   Id del bot que mandó el evento.
     * @param string      $evento   Nombre del evento de Recall (`bot.in_call_recording`, `bot.done`…).
     * @param string|null $sub_code Detalle del evento (viene en los `bot.fatal`).
     *
     * @return bool true si el bot es de una grabación de diagnóstico (el webhook no tiene que seguir con `LeadCall`); false si no lo es.
     */
    public function al_recibir_evento(string $bot_id, string $evento, ?string $sub_code = null): bool
    {
        $grabacion = DiagnosticoGrabacion::query()->where('recall_bot_id', $bot_id)->orderBy('id', 'desc')->first();
        if ($grabacion === null) {
            return false;
        }

        $codigo = strpos($evento, 'bot.') === 0 ? substr($evento, 4) : $evento;
        $this->aplicar_codigo($grabacion, $codigo, $sub_code);

        return true;
    }

    /**
     * Aplica un cambio de estado de Recall a la grabación. Sólo avanza: una grabación `lista`, en `error` o `cancelado` no se toca, y una que ya está
     * procesando no vuelve a «en la llamada».
     *
     * @param DiagnosticoGrabacion $grabacion La grabación.
     * @param string               $codigo    Código de Recall sin el prefijo `bot.` (`in_call_recording`, `call_ended`, `done`, `fatal`…).
     * @param string|null          $sub_code  Detalle del `call_ended` o del `fatal`.
     *
     * @return void
     */
    private function aplicar_codigo(DiagnosticoGrabacion $grabacion, string $codigo, ?string $sub_code): void
    {
        $grabacion->refresh();
        if (! in_array((string) $grabacion->estado, DiagnosticoGrabacion::ESTADOS_EN_CURSO, true)) {
            return;
        }

        if ($codigo === 'done' || $codigo === 'analysis_done') {
            /* Se encola una sola vez: un `bot.done` repetido o un `analysis_done` no vuelven a encolar. */
            $this->encolar_procesado($grabacion, false);

            return;
        }

        if ($codigo === 'call_ended') {
            /* Se guarda el motivo del fin de la llamada: si después no hay transcripción, es lo que se le dice a Lucas. */
            $cambios = ['estado' => DiagnosticoGrabacion::ESTADO_PROCESANDO];
            if ($sub_code !== null && trim($sub_code) !== '') {
                $cambios['sub_code'] = mb_substr(trim($sub_code), 0, 80);
            }
            $grabacion->update($cambios);

            return;
        }

        if ($codigo === 'fatal') {
            $legible = $this->motivo_legible($sub_code);
            $motivo  = 'El bot de Recall falló' . ($legible !== null ? ': ' . $legible : '');
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_ERROR, 'error' => mb_substr($motivo, 0, 255)]);

            return;
        }

        if (in_array($codigo, self::CODIGOS_EN_LA_LLAMADA, true) && (string) $grabacion->estado === DiagnosticoGrabacion::ESTADO_PROGRAMADO) {
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_EN_LA_LLAMADA]);
        }
    }

    /**
     * Pasa la grabación a `procesando` y encola su procesado, una sola vez: el update es condicional y sólo el pedido que lo gana encola. El webhook sólo
     * encola si nunca se encoló; el conciliador además vuelve a encolar si pasó un tiempo prudente (10 minutos) desde el último encolado (el job murió o
     * Recall tuvo una falla momentánea).
     *
     * @param DiagnosticoGrabacion $grabacion    La grabación.
     * @param bool                 $es_conciliador true si lo pide el conciliador (puede re-encolar pasados 10 minutos).
     *
     * @return bool true si encoló el job; false si ya estaba encolado.
     */
    private function encolar_procesado(DiagnosticoGrabacion $grabacion, bool $es_conciliador): bool
    {
        $ahora = Carbon::now();

        $consulta = DiagnosticoGrabacion::query()
            ->whereKey($grabacion->id)
            ->whereIn('estado', DiagnosticoGrabacion::ESTADOS_EN_CURSO);
        if ($es_conciliador) {
            $limite = $ahora->copy()->subMinutes(self::MINUTOS_ENTRE_ENCOLADOS);
            $consulta->where(function ($donde) use ($limite) {
                $donde->whereNull('encolado_at')->orWhere('encolado_at', '<', $limite);
            });
        } else {
            $consulta->whereNull('encolado_at');
        }

        $cambiadas = $consulta->update(['estado' => DiagnosticoGrabacion::ESTADO_PROCESANDO, 'encolado_at' => $ahora, 'updated_at' => $ahora]);
        if ($cambiadas === 0) {
            return false;
        }

        ProcesarGrabacionDelDiagnosticoJob::dispatch((int) $grabacion->id);

        return true;
    }

    /**
     * Baja la transcripción del bot, la resume y deja la grabación `lista`. Es idempotente y seguro con dos jobs a la vez: toma la grabación con candado
     * (`lockForUpdate` + `tomada_at`) y sale si ya está en un estado final o si otro job la tomó hace menos de 10 minutos.
     *
     * Si Recall falla de forma momentánea (5xx, red, descarga) la grabación sigue `procesando`, se cuenta el intento y el conciliador la vuelve a tomar; a los 6
     * intentos, o pasadas 24 horas, pasa a `error`. Sin transcripción confirmada (Recall contestó y no hay) queda `error` con el motivo real si Recall lo dio
     * (`sub_code` del fin de la llamada) y, si no, «Recall no devolvió transcripción». Si el resumen falla, igual se guarda la transcripción.
     *
     * Al quedar lista da la reunión por realizada (si no lo estaba) y registra la etapa en Meta, el mismo camino que «Tuvo reunión» (U1).
     *
     * @param int $grabacion_id Id de la grabación.
     *
     * @return void
     */
    public function procesar(int $grabacion_id): void
    {
        /* Se toma la grabación bajo candado: la lectura y la marca de «tomada» son una sola operación, así dos jobs no la procesan a la vez. */
        $grabacion = DB::transaction(function () use ($grabacion_id) {
            $fila = DiagnosticoGrabacion::query()->whereKey($grabacion_id)->lockForUpdate()->first();
            if ($fila === null || ! in_array((string) $fila->estado, DiagnosticoGrabacion::ESTADOS_EN_CURSO, true) || (string) $fila->recall_bot_id === '') {
                return null;
            }
            if ($fila->tomada_at !== null && Carbon::parse($fila->tomada_at)->greaterThan(Carbon::now()->subMinutes(self::MINUTOS_ENTRE_ENCOLADOS))) {
                return null;
            }
            $fila->update(['tomada_at' => Carbon::now()]);

            return $fila;
        });
        if ($grabacion === null) {
            return;
        }

        $recall     = app(RecallService::class);
        $utterances = $recall->get_transcript((string) $grabacion->recall_bot_id);
        $texto      = empty($utterances) ? '' : trim($recall->format_transcript($utterances));
        if ($texto === '') {
            if ($recall->estado_de_la_transcripcion() === 'falla_momentanea') {
                $this->reintentar_mas_tarde($grabacion, (string) $recall->motivo_de_la_transcripcion());

                return;
            }

            $legible = $this->motivo_legible($grabacion->sub_code);
            $motivo  = $legible !== null ? 'No se grabó: ' . $legible : 'Recall no devolvió transcripción';
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_ERROR, 'error' => mb_substr($motivo, 0, 255), 'tomada_at' => null]);

            return;
        }

        /* El resumen es de cortesía: si el modelo falla se guarda igual la transcripción. */
        $cuestionario = LeadCuestionario::query()->whereKey($grabacion->lead_cuestionario_id)->first();
        $resumen      = $this->resumir($grabacion, $cuestionario, $texto);

        $grabacion->update([
            'estado'        => DiagnosticoGrabacion::ESTADO_LISTA,
            'error'         => null,
            'transcripcion' => $texto,
            'resumen'       => $resumen,
            'terminada_at'  => Carbon::now(),
            'tomada_at'     => null,
        ]);

        if ($cuestionario !== null) {
            $this->dar_por_realizada_la_reunion($cuestionario, $grabacion);
        }
    }

    /**
     * Una falla momentánea de Recall al bajar la transcripción: cuenta el intento y deja la grabación `procesando` y libre para que el conciliador la vuelva a
     * tomar. A los 6 intentos, o si pasaron 24 horas desde la hora de entrada del bot (o desde que se lo mandó), pasa a `error` con el motivo.
     *
     * @param DiagnosticoGrabacion $grabacion La grabación que tomó el job.
     * @param string               $motivo    Qué falló (viene de {@see RecallService::motivo_de_la_transcripcion()}).
     *
     * @return void
     */
    private function reintentar_mas_tarde(DiagnosticoGrabacion $grabacion, string $motivo): void
    {
        $intentos   = (int) $grabacion->intentos + 1;
        $referencia = $grabacion->join_at !== null ? $grabacion->join_at : $grabacion->created_at;

        if ($intentos >= self::INTENTOS_MAXIMOS) {
            $texto = 'Recall no respondió después de ' . self::INTENTOS_MAXIMOS . ' intentos' . ($motivo !== '' ? ' (' . $motivo . ')' : '');
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_ERROR, 'error' => mb_substr($texto, 0, 255), 'intentos' => $intentos, 'tomada_at' => null]);

            return;
        }

        if ($referencia !== null && Carbon::parse($referencia)->addHours(self::HORAS_MAXIMAS_DE_REINTENTO)->lessThan(Carbon::now())) {
            $texto = 'Recall no respondió en ' . self::HORAS_MAXIMAS_DE_REINTENTO . ' horas: se dejó de reintentar' . ($motivo !== '' ? ' (' . $motivo . ')' : '');
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_ERROR, 'error' => mb_substr($texto, 0, 255), 'intentos' => $intentos, 'tomada_at' => null]);

            return;
        }

        /* Sigue procesando: sin tomada_at para que el próximo job (el conciliador la re-encola pasados 10 minutos) la pueda tomar. */
        $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_PROCESANDO, 'intentos' => $intentos, 'tomada_at' => null]);
    }

    /**
     * Resume la transcripción con el servicio de resumen de llamadas, SIN sus efectos. Nunca lanza.
     *
     * @param DiagnosticoGrabacion  $grabacion    La grabación.
     * @param LeadCuestionario|null $cuestionario Su diagnóstico.
     * @param string                $texto        Transcripción formateada.
     *
     * @return array|null El resumen, o null si no se pudo armar.
     */
    private function resumir(DiagnosticoGrabacion $grabacion, ?LeadCuestionario $cuestionario, string $texto): ?array
    {
        try {
            $lead = $grabacion->lead_id !== null ? Lead::query()->find((int) $grabacion->lead_id) : null;
            if ($lead === null) {
                /* Un diagnóstico sin lead: el servicio sólo necesita un Lead para el registro, no se guarda. */
                $lead = new Lead();
            }
            $resumen = app(CallSummaryService::class)->resumir_transcripcion($lead, $texto);
            if ($resumen === null) {
                return null;
            }

            /* La fecha de la reunión: la de la reunión del diagnóstico y, si no hay, la de hoy. */
            $fecha = $cuestionario !== null && $cuestionario->reunion_inicio !== null ? Carbon::parse($cuestionario->reunion_inicio) : Carbon::now();
            $resumen['fecha_llamada'] = $fecha->format('Y-m-d');

            return $resumen;
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Diagnóstico: no se pudo resumir la grabación de la videollamada.', ['grabacion_id' => $grabacion->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Da la reunión por realizada (si no lo estaba) y registra la etapa del embudo en Meta, como «Tuvo reunión». Un fallo queda en el log: la grabación ya
     * está lista y no se revierte.
     *
     * @param LeadCuestionario     $cuestionario El diagnóstico.
     * @param DiagnosticoGrabacion $grabacion    La grabación que quedó lista.
     *
     * @return void
     */
    private function dar_por_realizada_la_reunion(LeadCuestionario $cuestionario, DiagnosticoGrabacion $grabacion): void
    {
        try {
            if ($cuestionario->reunion_realizada_at === null) {
                $cuestionario->reunion_realizada_at           = Carbon::now();
                $cuestionario->reunion_realizada_por_admin_id = $grabacion->admin_id !== null ? (int) $grabacion->admin_id : null;
                $cuestionario->save();
            }

            $lead = $cuestionario->lead_id !== null ? Lead::query()->find((int) $cuestionario->lead_id) : null;
            if ($lead !== null) {
                app(MetaConversionesService::class)->registrar_alcanzados($lead);
            }
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Diagnóstico: no se pudo registrar la reunión realizada por la grabación.', ['grabacion_id' => $grabacion->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Concilia con Recall las grabaciones en curso cuya hora de entrada (o, si entra ya, la de alta) cae dentro de las últimas 24 horas o en el futuro
     * (cada 5 minutos): procesa un bot que terminó sin que llegara el webhook (o que quedó reintentando una falla momentánea: lo re-encola pasados 10
     * minutos), marca `error` al que se cayó o al programado que nunca entró (3 horas después de su hora de entrada) y refleja si ya está en la videollamada.
     * La ventana se mide sobre `COALESCE(join_at, created_at)`: un bot programado con días de anticipación no queda `programado` para siempre.
     *
     * @return array{revisadas: int, procesadas: int, con_error: int, actualizadas: int}
     */
    public function conciliar(): array
    {
        $cuenta = ['revisadas' => 0, 'procesadas' => 0, 'con_error' => 0, 'actualizadas' => 0];
        $recall = app(RecallService::class);

        $grabaciones = DiagnosticoGrabacion::query()
            ->whereIn('estado', DiagnosticoGrabacion::ESTADOS_EN_CURSO)
            ->whereNotNull('recall_bot_id')
            ->whereRaw('COALESCE(join_at, created_at) >= ?', [Carbon::now()->subHours(self::HORAS_DEL_CONCILIADOR)->toDateTimeString()])
            ->orderBy('id')
            ->get();

        foreach ($grabaciones as $grabacion) {
            $cuenta['revisadas']++;
            $estado_anterior = (string) $grabacion->estado;
            $codigo          = $recall->estado_del_bot((string) $grabacion->recall_bot_id);
            $sub_code        = $recall->ultimo_sub_code();

            /* Terminó y el webhook no llegó (o el procesado quedó pendiente): se encola el mismo job que encola el webhook, una sola vez. */
            if ($codigo === 'done' || $codigo === 'analysis_done') {
                if ($sub_code !== null && (string) $grabacion->sub_code === '') {
                    $grabacion->update(['sub_code' => mb_substr($sub_code, 0, 80)]);
                }
                if ($this->encolar_procesado($grabacion, true)) {
                    $cuenta['procesadas']++;
                }
                continue;
            }

            if ($codigo === 'fatal') {
                $this->aplicar_codigo($grabacion, 'fatal', $sub_code);
                $cuenta['con_error']++;
                continue;
            }

            /* Programado que nunca entró: pasaron 3 horas desde su hora de entrada (o desde que se mandó, si entraba ya). */
            $referencia = $grabacion->join_at !== null ? $grabacion->join_at : $grabacion->created_at;
            if ($estado_anterior === DiagnosticoGrabacion::ESTADO_PROGRAMADO && $referencia !== null
                && Carbon::parse($referencia)->addHours(self::HORAS_PARA_DAR_POR_PERDIDO)->lessThan(Carbon::now())) {
                $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_ERROR, 'error' => 'El bot no entró a la videollamada']);
                $cuenta['con_error']++;
                continue;
            }

            if ($codigo !== null) {
                $this->aplicar_codigo($grabacion, $codigo, $sub_code);
                if ((string) $grabacion->fresh()->estado !== $estado_anterior) {
                    $cuenta['actualizadas']++;
                }
            }
        }

        return $cuenta;
    }

    /**
     * Si el link es de una videollamada admitida: https y el host exacto de Meet o Teams, o Zoom con o sin subdominio.
     *
     * @param string $link Link pegado o guardado en la reunión.
     *
     * @return bool
     */
    private function es_link_de_videollamada(string $link): bool
    {
        $partes = parse_url($link);
        if (! is_array($partes) || ! isset($partes['scheme'], $partes['host']) || strtolower((string) $partes['scheme']) !== 'https') {
            return false;
        }

        $host = strtolower((string) $partes['host']);
        foreach (self::HOSTS_DE_VIDEOLLAMADA as $admitido) {
            if ($host === $admitido) {
                return true;
            }
        }

        /* Los links de Zoom llevan subdominio (`us02web.zoom.us`): se acepta como sufijo sólo para zoom.us. */
        return strlen($host) > strlen('.zoom.us') && substr($host, -strlen('.zoom.us')) === '.zoom.us';
    }

    /**
     * Un rechazo de validación con el formato del módulo (`errores` con el campo y `message` con el motivo).
     *
     * @param int    $status  Estado HTTP.
     * @param string $campo   Campo que falla.
     * @param string $mensaje Motivo.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function rechazo(int $status, string $campo, string $mensaje): array
    {
        return ['status' => $status, 'body' => ['message' => $mensaje, 'errores' => [$campo => [$mensaje]]]];
    }
}
