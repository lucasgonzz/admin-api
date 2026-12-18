<?php

namespace App\Services\Cuestionario;

use App\Helpers\AppTime;
use App\Jobs\ConfirmarReunionWebJob;
use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Models\LeadEventoMeta;
use App\Services\Diagnostico\PrimerContactoService;
use App\Services\MetaConversionesService;
use App\Services\ReunionConLucasService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La videollamada con Lucas que reserva un lead CALIFICADO desde el resultado del diagnóstico (misión formulario-calificacion-leads, 9/12/2026;
 * contratos C2 `GET api/landing/diagnostico/{uuid}/turnos` y C3 `POST api/landing/diagnostico/{uuid}/reserva`).
 *
 * No toca la agenda de la demo (`landing/agenda/*`): aquella reserva instancias de demo autogestionada, no una persona. Esto se apoya en
 * {@see ReunionConLucasService}, que es lo que ya agenda con Lucas (calendario de Google con Meet, tarea para él, respaldo de «coordinar»).
 *
 * Dos modos de turnos (D4 del plan), según haya o no calendario de Lucas conectado y Google responda:
 *  - `calendario`: horarios libres REALES (freeBusy) de lunes a viernes, con la duración de la reunión;
 *  - `franjas`: los próximos días hábiles con «mañana» y «tarde». Nunca se inventan horarios: sin calendario, Lucas coordina.
 *
 * 🔴 El calendario de Lucas no es público: el controlador sólo llega acá con un cuestionario `calificado`. Un tibio o un descalificado no
 * puede pedir turnos ni reservar.
 */
class ReunionWebService
{
    /** Zona horaria de los turnos. */
    private const ZONA = 'America/Argentina/Buenos_Aires';

    /** Nombre del lock que serializa las reservas (entre «¿está libre?» y «crear el evento» no puede entrar otra). */
    const LOCK = 'cuestionario_reunion';

    /**
     * Los turnos que se le ofrecen al calificado (contrato C2). Si ya reservó, devuelve lo que reservó y ningún día.
     *
     * @param LeadCuestionario $cuestionario Un cuestionario calificado.
     *
     * @return array<string, mixed> `modo`, `dias` y, según el modo, `duracion_minutos`; más `reservado` si ya reservó.
     */
    public function turnos(LeadCuestionario $cuestionario): array
    {
        $reservado = $this->reservado($cuestionario);
        $dias      = [];
        $modo      = 'franjas';

        if ($reservado === null) {
            if (ReunionConLucasService::calendario_disponible()) {
                $dias = ReunionConLucasService::horarios_para_la_web();
            }
            if (! empty($dias)) {
                $modo = 'calendario';
            } else {
                /* Sin calendario, o Google caído, o sin lugar libre: día y franja, no horarios inventados. */
                $dias = $this->dias_con_franjas();
            }
        } else {
            $modo = ReunionConLucasService::calendario_disponible() ? 'calendario' : 'franjas';
        }

        $cuerpo = ['modo' => $modo];
        if ($modo === 'calendario') {
            $cuerpo['duracion_minutos'] = ReunionConLucasService::duracion_para_la_web();
        }
        $cuerpo['dias'] = $reservado === null ? $dias : [];
        if ($reservado !== null) {
            $cuerpo['reservado'] = $reservado;
        }

        return $cuerpo;
    }

    /**
     * Reserva la videollamada (contrato C3).
     *
     * @param LeadCuestionario           $cuestionario Un cuestionario calificado con lead.
     * @param array<string, string>      $pedido       `inicio` (modo calendario) o `dia` y `franja` (modo franjas), ya validados por el controlador.
     * @param array<string, string>|null $contexto_web IP, user agent, fbp, fbc y URL de la página (para el `Schedule` de Meta).
     *
     * @return array{http: int, cuerpo: array<string, mixed>} 201 reservada; 409 `ya_reservado` o `turno_tomado`; 503 `reintentar` si otra reserva está en curso.
     */
    public function reservar(LeadCuestionario $cuestionario, array $pedido, ?array $contexto_web): array
    {
        $lock    = Cache::lock(self::LOCK, 8);
        $lock_ok = false;
        try {
            $lock_ok = (bool) $lock->block(5);
        } catch (LockTimeoutException $e) {
            $lock_ok = false;
        }

        if (! $lock_ok) {
            return [
                'http'   => 503,
                'cuerpo' => ['codigo' => 'reintentar', 'mensaje' => 'Estamos confirmando otra reserva en este mismo instante. Probá de nuevo en unos segundos.'],
            ];
        }

        try {
            return $this->reservar_con_el_lock($cuestionario, $pedido, $contexto_web);
        } finally {
            $lock->release();
        }
    }

    /**
     * La reserva propiamente dicha, ya con el lock tomado.
     *
     * @param LeadCuestionario           $cuestionario
     * @param array<string, string>      $pedido
     * @param array<string, string>|null $contexto_web
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    private function reservar_con_el_lock(LeadCuestionario $cuestionario, array $pedido, ?array $contexto_web): array
    {
        /* Se vuelve a leer: otra reserva pudo haber terminado mientras se esperaba el lock. */
        $cuestionario = LeadCuestionario::query()->findOrFail($cuestionario->id);

        $reservado = $this->reservado($cuestionario);
        if ($reservado !== null) {
            return $this->ya_reservado($reservado);
        }

        $lead = $cuestionario->lead_id !== null ? Lead::query()->find((int) $cuestionario->lead_id) : null;
        if ($lead === null) {
            return ['http' => 404, 'cuerpo' => ['codigo' => 'no_disponible', 'mensaje' => 'Este diagnóstico ya no está disponible.']];
        }

        $detalle = "Diagnóstico web completado (calificado):\n"
            . CuestionarioCalificacionService::resumen_de_las_respuestas($cuestionario->respuestas, (string) $cuestionario->negocio);

        $agendado = ReunionConLucasService::agendar_desde_la_web(
            $lead,
            isset($pedido['inicio']) ? (string) $pedido['inicio'] : '',
            isset($pedido['dia']) ? (string) $pedido['dia'] : '',
            isset($pedido['franja']) ? (string) $pedido['franja'] : '',
            $detalle
        );

        if ($agendado['estado'] === 'turno_tomado') {
            return [
                'http'   => 409,
                'cuerpo' => [
                    'codigo'  => 'turno_tomado',
                    'mensaje' => 'Ese horario se acaba de ocupar. Elegí otro de los que siguen libres.',
                    'turnos'  => $this->turnos($cuestionario),
                ],
            ];
        }

        if ($agendado['estado'] === 'ya_reservada') {
            /* El lead ya tenía una reunión pedida (por Martín o por otra vía): no se crea otra. */
            return $this->ya_reservado([
                'texto'    => (string) $agendado['texto'],
                'estado'   => $agendado['meet_url'] !== '' ? LeadCuestionario::REUNION_AGENDADA : LeadCuestionario::REUNION_A_COORDINAR,
                'meet_url' => $agendado['meet_url'] !== '' ? $agendado['meet_url'] : null,
            ]);
        }

        $ahora    = AppTime::now();
        $meet_url = $agendado['meet_url'] !== '' ? (string) $agendado['meet_url'] : null;

        /* La reunión queda en la fila y la marca en el lead (la marca es lo que hace alcanzar el `Schedule` en el canal web). Por query builder:
           un save() del lead registraría el evento de Meta sin el contexto del navegador. */
        DB::transaction(function () use ($cuestionario, $agendado, $meet_url, $ahora, $lead) {
            $cuestionario->update([
                'reunion_estado'       => $agendado['estado'],
                'reunion_inicio'       => $agendado['inicio'],
                'reunion_texto'        => mb_substr((string) $agendado['texto'], 0, 80),
                'reunion_meet_url'     => $meet_url !== null ? mb_substr($meet_url, 0, 255) : null,
                'reunion_reservada_at' => $ahora,
                /* El evento de Google, para poder moverlo o borrarlo si Lucas edita la fecha después (U3). */
                'reunion_google_event_id' => ! empty($agendado['google_event_id']) ? mb_substr((string) $agendado['google_event_id'], 0, 255) : null,
            ]);
            Lead::query()->whereKey($lead->id)->update(['reunion_web_agendada_at' => $ahora]);
        });
        $lead->refresh();

        /* El primer contacto por WhatsApp Web se programó ANTES de que pidiera la reunión: si todavía no salió, sus burbujas pasan a nombrarla.
           Accesorio: un fallo se anota y la reserva sigue (misión diagnostico-whatsapp-auto, 13/12/2026). */
        try {
            app(PrimerContactoService::class)->recalcular_del_cuestionario($cuestionario);
        } catch (\Throwable $e) {
            Log::warning('Cuestionario: no se pudo recalcular el primer contacto al reservar.', ['cuestionario_id' => $cuestionario->id, 'error' => $e->getMessage()]);
        }

        $meta_eventos = $this->registrar_el_schedule_en_meta($lead, $contexto_web);

        /* Se encola después de responder. El worker del WhatsApp personal hará el envío. */
        try {
            dispatch(new ConfirmarReunionWebJob((int) $cuestionario->id))->afterResponse();
        } catch (\Throwable $e) {
            Log::error('Cuestionario: no se pudo despachar la confirmación de la reunión.', ['cuestionario_id' => $cuestionario->id, 'error' => $e->getMessage()]);
        }

        return [
            'http'   => 201,
            'cuerpo' => [
                'estado'       => $agendado['estado'],
                'turno'        => ['texto' => (string) $agendado['texto']],
                'meet_url'     => $meet_url,
                'meta_eventos' => $meta_eventos,
            ],
        ];
    }

    /**
     * El 409 de una reunión que ya estaba reservada (idempotente: no se crea otra tarea ni otro evento).
     *
     * @param array<string, mixed> $reservado `texto`, `estado` y `meet_url`.
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    private function ya_reservado(array $reservado): array
    {
        return [
            'http'   => 409,
            'cuerpo' => [
                'codigo'    => 'ya_reservado',
                'mensaje'   => 'Ya tenés una videollamada reservada con Lucas.',
                'reservado' => $reservado,
            ],
        ];
    }

    /**
     * Lo que ya reservó el cuestionario, o null si todavía no reservó.
     *
     * @param LeadCuestionario $cuestionario
     *
     * @return array{texto: string, estado: string, meet_url: string|null}|null
     */
    private function reservado(LeadCuestionario $cuestionario): ?array
    {
        if ($cuestionario->reunion_estado === null || $cuestionario->reunion_estado === '') {
            return null;
        }

        return [
            'texto'    => (string) $cuestionario->reunion_texto,
            'estado'   => (string) $cuestionario->reunion_estado,
            'meet_url' => $cuestionario->reunion_meet_url !== null && $cuestionario->reunion_meet_url !== '' ? (string) $cuestionario->reunion_meet_url : null,
        ];
    }

    /**
     * Los próximos días hábiles desde mañana, cada uno con las franjas de la configuración (modo `franjas`).
     *
     * @return array<int, array{fecha: string, franjas: array<int, array{clave: string, texto: string}>}>
     */
    private function dias_con_franjas(): array
    {
        $franjas = [];
        foreach ((array) config('cuestionario.franjas', []) as $clave => $franja) {
            $franjas[] = ['clave' => (string) $clave, 'texto' => (string) $franja['texto']];
        }

        $cantidad = max(1, (int) config('cuestionario.dias_franjas', 5));
        $dia      = AppTime::now(self::ZONA)->startOfDay()->addDay();
        $dias     = [];

        while (count($dias) < $cantidad) {
            if ($dia->isWeekday()) {
                $dias[] = ['fecha' => $dia->format('Y-m-d'), 'franjas' => $franjas];
            }
            $dia = $dia->copy()->addDay();
        }

        return $dias;
    }

    /**
     * Registra el `Schedule` del canal web (con el contexto del navegador) y devuelve su id para el píxel de la página. Un ensayo no devuelve ids.
     *
     * @param Lead                       $lead
     * @param array<string, string>|null $contexto_web
     *
     * @return array<int, array{nombre: string, event_id: string}>
     */
    private function registrar_el_schedule_en_meta(Lead $lead, ?array $contexto_web): array
    {
        $meta_eventos = [];

        try {
            /* Sin despachar: sale después de responder (ver `CuestionarioCalificacionService::enviar_a_meta_despues_de_responder`). */
            $filas = app(MetaConversionesService::class)->registrar_alcanzados($lead, null, false, $contexto_web);
            CuestionarioCalificacionService::enviar_a_meta_despues_de_responder($filas);
            foreach ($filas as $fila) {
                if ($fila->canal !== LeadEventoMeta::CANAL_WEB || $fila->estado === LeadEventoMeta::ESTADO_OMITIDO) {
                    continue;
                }
                if ($fila->evento === LeadEventoMeta::EVENTO_WEB_SCHEDULE) {
                    $meta_eventos[] = ['nombre' => (string) $fila->evento, 'event_id' => (string) $fila->event_id];
                }
            }
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Cuestionario: no se pudo registrar el Schedule de Meta de la reunión.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }

        return $meta_eventos;
    }
}
