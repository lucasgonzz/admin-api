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

    /** Estados de Recall en los que el bot está en la videollamada (en la sala de espera o grabando). */
    const CODIGOS_EN_LA_LLAMADA = ['joining_call', 'in_waiting_room', 'in_call_not_recording', 'recording_permission_allowed', 'recording_permission_denied', 'in_call_recording'];

    /**
     * Manda el bot a la videollamada del diagnóstico y deja la fila `programado`.
     *
     * @param int                  $cuestionario_id Id del diagnóstico.
     * @param array<string, mixed> $datos           Cuerpo del pedido: `meet_url` opcional (si falta se usa `reunion_meet_url`).
     * @param Admin                $admin           Admin que lo manda.
     *
     * @return array{status: int, body: array<string, mixed>} 201 `{grabacion}`; 404 `cuestionario_inexistente`; 422 `{errores}` (sin link, link que no es de
     *                                                       una videollamada o Recall sin configurar); 409 si ya hay una en curso; 502 si Recall falla (la
     *                                                       fila queda `error` con el motivo).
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

        /* Hora de entrada: sólo se programa una reunión futura con más de 10 minutos de margen. */
        $inicio  = $cuestionario->reunion_inicio !== null ? Carbon::parse($cuestionario->reunion_inicio) : null;
        $join_at = $inicio !== null && $inicio->greaterThan(Carbon::now()->addMinutes(self::MINUTOS_PARA_PROGRAMAR)) ? $inicio : null;

        /* La fila se crea bajo el candado del diagnóstico: dos pedidos a la vez no dejan dos bots en curso. */
        $grabacion = DB::transaction(function () use ($cuestionario, $link, $join_at, $admin) {
            LeadCuestionario::query()->whereKey($cuestionario->id)->lockForUpdate()->first();
            $en_curso = DiagnosticoGrabacion::query()
                ->where('lead_cuestionario_id', (int) $cuestionario->id)
                ->whereIn('estado', DiagnosticoGrabacion::ESTADOS_EN_CURSO)
                ->exists();
            if ($en_curso) {
                return null;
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

        /* El alta del bot en Recall (fuera de la transacción: es una llamada de red). */
        $recall = app(RecallService::class);
        $bot_id = $recall->enviar_bot_a_la_videollamada($link, $join_at);
        if ($bot_id === null) {
            $motivo = $recall->ultimo_error() !== null ? $recall->ultimo_error() : 'Recall no respondió';
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_ERROR, 'error' => mb_substr($motivo, 0, 255)]);

            return ['status' => 502, 'body' => ['message' => 'No se pudo mandar el bot: ' . $motivo . '.', 'grabacion' => $this->presentar($grabacion->fresh())]];
        }

        $grabacion->update(['recall_bot_id' => (string) $bot_id]);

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
     * @param DiagnosticoGrabacion $grabacion La fila.
     *
     * @return array<string, mixed>
     */
    public function presentar(DiagnosticoGrabacion $grabacion): array
    {
        return [
            'id'            => (int) $grabacion->id,
            'estado'        => (string) $grabacion->estado,
            'error'         => $grabacion->error !== null && (string) $grabacion->error !== '' ? (string) $grabacion->error : null,
            'meet_url'      => (string) $grabacion->meet_url,
            'join_at'       => $grabacion->join_at !== null ? $grabacion->join_at->toIso8601String() : null,
            'created_at'    => $grabacion->created_at !== null ? $grabacion->created_at->toIso8601String() : null,
            'terminada_at'  => $grabacion->terminada_at !== null ? $grabacion->terminada_at->toIso8601String() : null,
            'resumen'       => is_array($grabacion->resumen) ? $grabacion->resumen : null,
            'transcripcion' => $grabacion->transcripcion !== null && (string) $grabacion->transcripcion !== '' ? (string) $grabacion->transcripcion : null,
        ];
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
     * Aplica un cambio de estado de Recall a la grabación. Sólo avanza: una grabación `lista` o en `error` no se toca, y una que ya está procesando no vuelve
     * a «en la llamada».
     *
     * @param DiagnosticoGrabacion $grabacion La grabación.
     * @param string               $codigo    Código de Recall sin el prefijo `bot.` (`in_call_recording`, `call_ended`, `done`, `fatal`…).
     * @param string|null          $sub_code  Detalle del `fatal`.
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
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_PROCESANDO]);
            ProcesarGrabacionDelDiagnosticoJob::dispatch((int) $grabacion->id);

            return;
        }

        if ($codigo === 'call_ended') {
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_PROCESANDO]);

            return;
        }

        if ($codigo === 'fatal') {
            $motivo = 'El bot de Recall falló' . ($sub_code !== null && $sub_code !== '' ? ' (' . $sub_code . ')' : '');
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_ERROR, 'error' => mb_substr($motivo, 0, 255)]);

            return;
        }

        if (in_array($codigo, self::CODIGOS_EN_LA_LLAMADA, true) && (string) $grabacion->estado === DiagnosticoGrabacion::ESTADO_PROGRAMADO) {
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_EN_LA_LLAMADA]);
        }
    }

    /**
     * Baja la transcripción del bot, la resume y deja la grabación `lista`. Es idempotente: una grabación ya final no se vuelve a procesar. Sin
     * transcripción queda `error` («Recall no devolvió transcripción»); si el resumen falla, igual se guarda la transcripción.
     *
     * Al quedar lista da la reunión por realizada (si no lo estaba) y registra la etapa en Meta, el mismo camino que «Tuvo reunión» (U1).
     *
     * @param int $grabacion_id Id de la grabación.
     *
     * @return void
     */
    public function procesar(int $grabacion_id): void
    {
        $grabacion = DiagnosticoGrabacion::query()->whereKey($grabacion_id)->first();
        if ($grabacion === null || ! in_array((string) $grabacion->estado, DiagnosticoGrabacion::ESTADOS_EN_CURSO, true) || (string) $grabacion->recall_bot_id === '') {
            return;
        }

        $recall     = app(RecallService::class);
        $utterances = $recall->get_transcript((string) $grabacion->recall_bot_id);
        $texto      = empty($utterances) ? '' : trim($recall->format_transcript($utterances));
        if ($texto === '') {
            $grabacion->update(['estado' => DiagnosticoGrabacion::ESTADO_ERROR, 'error' => 'Recall no devolvió transcripción']);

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
        ]);

        if ($cuestionario !== null) {
            $this->dar_por_realizada_la_reunion($cuestionario, $grabacion);
        }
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
     * Concilia con Recall las grabaciones en curso de las últimas 24 horas (cada 5 minutos): procesa un bot que terminó sin que llegara el webhook, marca
     * `error` al que se cayó o al programado que nunca entró (3 horas después de su hora de entrada) y refleja si ya está en la videollamada.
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
            ->where('created_at', '>=', Carbon::now()->subHours(self::HORAS_DEL_CONCILIADOR))
            ->orderBy('id')
            ->get();

        foreach ($grabaciones as $grabacion) {
            $cuenta['revisadas']++;
            $estado_anterior = (string) $grabacion->estado;
            $codigo          = $recall->estado_del_bot((string) $grabacion->recall_bot_id);

            /* Terminó y el webhook no llegó: se encola el mismo job que encola el webhook. */
            if ($codigo === 'done' || $codigo === 'analysis_done') {
                $this->aplicar_codigo($grabacion, 'done', null);
                $cuenta['procesadas']++;
                continue;
            }

            if ($codigo === 'fatal') {
                $this->aplicar_codigo($grabacion, 'fatal', null);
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
                $this->aplicar_codigo($grabacion, $codigo, null);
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
