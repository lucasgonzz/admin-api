<?php

namespace App\Services\Cuestionario;

use App\Jobs\ConfirmarReunionWebJob;
use App\Models\AdminCalendarConnection;
use App\Models\DiagnosticoInvitacion;
use App\Models\LeadCuestionario;
use App\Models\WhatsappWebEnvio;
use App\Services\CloserGoogleCalendarEventService;
use App\Services\Diagnostico\DiagnosticoGrabacionService;
use App\Services\Diagnostico\PrimerContactoService;
use App\Services\ReunionConLucasService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La fecha de la reunión de un diagnóstico, editada a mano por Lucas (misión diagnostico-embudo-propio, unidad U3, 18/12/2026).
 *
 * Lucas habla con el lead por fuera del sistema y acuerda otro día u hora: acá lo deja asentado. Reglas:
 *  - Con `inicio` la reunión queda `agendada` con el texto en el mismo formato que la reserva («martes 23/12 a las 15:00»); con `inicio` null
 *    («Dejar sin fecha») se vacían estado, inicio y texto.
 *  - NO se le manda nada al lead: ni WhatsApp Web, ni mensaje personal, ni mensaje saliente, ni la confirmación de la reunión web, ni un `Schedule` a Meta
 *    (no se toca `leads.reunion_web_agendada_at`: sólo la reserva web dispara esa señal).
 *  - Si la reserva tiene un evento de Google vinculado se lo mueve o se lo borra SIN avisar a los invitados (`sendUpdates=none`). Si Google falla o no hay
 *    evento vinculado, los datos se guardan igual y la respuesta trae `aviso_calendario`.
 *
 * Devuelve `{status, body}` como {@see CuestionarioMarcaService}: el controlador sólo lo traduce a JSON.
 */
class CuestionarioReunionService
{
    /** Zona horaria en la que Lucas escribe la fecha. */
    private const ZONA = 'America/Argentina/Buenos_Aires';

    /** Lo que se le dice a Lucas cuando el evento de Google no se pudo mover o no hay evento vinculado. */
    const AVISO_CALENDARIO = 'Movelo a mano en el calendario.';

    /**
     * Edita (o vacía) la fecha de la reunión de un diagnóstico.
     *
     * @param int                  $id    Id del diagnóstico.
     * @param array<string, mixed> $datos Cuerpo del pedido: `inicio` (`AAAA-MM-DD HH:MM` en hora de Argentina, o null; la clave es obligatoria) y,
     *                                    opcional, `meet_url` (https de hasta 255 caracteres, o null para vaciarlo; si la clave no viene no se toca).
     * @param array<string, mixed> $opciones Sólo las usa la invitación por mail (misión invitacion-reunion-diagnostico); vacío = comportamiento de siempre:
     *                                    `evento_id` + `conexion` (evento de Google recién creado: se vincula y no se sincroniza), `duracion_minutos` y
     *                                    `conexion` (para mover un evento que ya existía) y `sin_calendario` (sala pegada sin evento: no se toca Google ni se avisa).
     *
     * @return array{status: int, body: array<string, mixed>} 200 con `{cuestionario, aviso_calendario, aviso_grabacion}` (este último, null salvo que se haya
     *                                                       cancelado un bot programado de la videollamada); 404 `cuestionario_inexistente`; 422 con `{errores}`.
     */
    public function editar(int $id, array $datos, array $opciones = []): array
    {
        $cuestionario = LeadCuestionario::query()->whereKey($id)->first();
        if ($cuestionario === null) {
            return [
                'status' => 404,
                'body'   => ['message' => 'No hay un diagnóstico con ese id.', 'code' => 'cuestionario_inexistente'],
            ];
        }

        $errores = [];

        /* `inicio`: la clave tiene que venir; null es «dejar sin fecha». */
        $inicio = null;
        if (! array_key_exists('inicio', $datos)) {
            $errores['inicio'] = ['Falta el inicio de la reunión (o null para dejarla sin fecha).'];
        } elseif ($datos['inicio'] !== null) {
            $inicio = $this->leer_el_inicio($datos['inicio']);
            if ($inicio === null) {
                $errores['inicio'] = ['El inicio tiene que ser una fecha y hora reales con el formato AAAA-MM-DD HH:MM.'];
            }
        }

        /* `meet_url`: sólo si viene; https y hasta 255 caracteres, o null para vaciarlo. */
        $cambia_el_link = array_key_exists('meet_url', $datos);
        $meet_url       = null;
        if ($cambia_el_link && $datos['meet_url'] !== null) {
            if (! is_string($datos['meet_url'])) {
                $errores['meet_url'] = ['El link tiene que ser un texto https.'];
            } else {
                $meet_url = trim($datos['meet_url']);
                if ($meet_url === '') {
                    $meet_url = null;
                } elseif (preg_match('#^https://\S+$#i', $meet_url) !== 1 || mb_strlen($meet_url) > 255) {
                    $errores['meet_url'] = ['El link tiene que ser https y tener hasta 255 caracteres.'];
                }
            }
        }

        if (! empty($errores)) {
            return ['status' => 422, 'body' => ['errores' => $errores]];
        }

        /* Lo que había antes: para mover el evento, vaciar la caché de los días que cambian y saber si hay algo que avisar. */
        $inicio_anterior = $cuestionario->reunion_inicio !== null ? Carbon::parse($cuestionario->reunion_inicio) : null;
        $tenia_reunion   = $cuestionario->reunion_estado !== null && $cuestionario->reunion_estado !== '';
        $evento_id       = trim((string) $cuestionario->reunion_google_event_id);

        /* Si cambió el día, la hora o el link: un bot programado para lo anterior ya no sirve (se cancela más abajo). */
        $link_anterior = trim((string) $cuestionario->reunion_meet_url);
        $cambio_la_cita = ($inicio === null) !== ($inicio_anterior === null)
            || ($inicio !== null && $inicio_anterior !== null && ! $inicio->equalTo($inicio_anterior))
            || ($cambia_el_link && trim((string) $meet_url) !== $link_anterior);

        $cuestionario->reunion_estado = $inicio !== null ? LeadCuestionario::REUNION_AGENDADA : null;
        $cuestionario->reunion_inicio = $inicio;
        $cuestionario->reunion_texto  = $inicio !== null ? mb_substr(ReunionConLucasService::texto_de_la_reunion($inicio), 0, 80) : null;
        if ($cambia_el_link) {
            $cuestionario->reunion_meet_url = $meet_url;
        }
        /* Un evento recién creado por la invitación ya tiene la fecha nueva: se vincula en el mismo guardado y no hay nada que mover. */
        $evento_nuevo = isset($opciones['evento_id']) ? trim((string) $opciones['evento_id']) : '';
        if ($evento_nuevo !== '') {
            $cuestionario->reunion_google_event_id = $evento_nuevo;
        }
        $cuestionario->save();

        $aviso = null;
        if ($evento_nuevo === '' && empty($opciones['sin_calendario'])) {
            $aviso = $this->sincronizar_el_calendario($cuestionario, $evento_id, $inicio, $inicio_anterior, $tenia_reunion, $this->como_sincronizar((int) $cuestionario->id, $evento_id, $opciones));
        }

        /* El primer contacto todavía programado nombra la reunión: pasa a usar la fecha nueva. Accesorio: un fallo se anota y la edición sigue. */
        try {
            app(PrimerContactoService::class)->recalcular_del_cuestionario($cuestionario);
        } catch (\Throwable $e) {
            Log::warning('Cuestionario: no se pudo recalcular el primer contacto al editar la fecha de la reunión.', ['cuestionario_id' => $cuestionario->id, 'error' => $e->getMessage()]);
        }

        /* La confirmación de la reunión que todavía no salió (p. ej. una reserva de noche que espera las 08:30) no puede llevar la fecha vieja. */
        try {
            $this->actualizar_confirmacion_pendiente($cuestionario);
        } catch (\Throwable $e) {
            Log::warning('Cuestionario: no se pudo actualizar la confirmación pendiente al editar la fecha de la reunión.', ['cuestionario_id' => $cuestionario->id, 'error' => $e->getMessage()]);
        }

        /* Un bot de la videollamada programado para la fecha vieja ya no entraría a la hora de la reunión: se cancela y se le avisa a Lucas (U4). */
        $aviso_grabacion = null;
        if ($cambio_la_cita) {
            try {
                $aviso_grabacion = app(DiagnosticoGrabacionService::class)->cancelar_programadas_por_cambio_de_fecha((int) $cuestionario->id);
            } catch (\Throwable $e) {
                Log::warning('Cuestionario: no se pudo cancelar el bot programado al editar la fecha de la reunión.', ['cuestionario_id' => $cuestionario->id, 'error' => $e->getMessage()]);
            }
        }

        $presentado            = CuestionarioPresenter::presentar($cuestionario->fresh());
        $presentado['lead_id'] = $cuestionario->lead_id !== null ? (int) $cuestionario->lead_id : null;

        return [
            'status' => 200,
            'body'   => ['cuestionario' => $presentado, 'aviso_calendario' => $aviso, 'aviso_grabacion' => $aviso_grabacion],
        ];
    }

    /**
     * Lee el `inicio` del pedido: `AAAA-MM-DD HH:MM` como fecha y hora reales de Argentina (31/02 o las 25:00 no valen).
     *
     * @param mixed $valor Lo que vino en el cuerpo.
     *
     * @return Carbon|null null si no es una cadena con ese formato o la fecha no existe.
     */
    private function leer_el_inicio($valor): ?Carbon
    {
        if (! is_string($valor) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $valor) !== 1) {
            return null;
        }

        $fecha = Carbon::createFromFormat('!Y-m-d H:i', $valor, self::ZONA);

        /* `createFromFormat` corre las fechas imposibles (31/02 pasa a marzo): se compara con lo escrito. */
        return $fecha !== false && $fecha->format('Y-m-d H:i') === $valor ? $fecha : null;
    }

    /**
     * Mueve o borra el evento de Google de la reunión, sin avisar a nadie, y devuelve lo que Lucas tiene que saber.
     *
     * @param LeadCuestionario $cuestionario   El diagnóstico ya guardado con la fecha nueva.
     * @param string           $evento_id      Evento vinculado antes de editar ('' = ninguno).
     * @param Carbon|null      $inicio         Nuevo inicio, o null si se dejó sin fecha.
     * @param Carbon|null      $inicio_anterior Inicio que tenía antes.
     * @param bool             $tenia_reunion  Si antes había una reunión (estado cargado).
     * @param array{conexion: AdminCalendarConnection|null, duracion_minutos: int} $como Con qué calendario y qué duración (ver {@see como_sincronizar()}).
     *
     * @return string|null El aviso (`AVISO_CALENDARIO`) si el calendario quedó para mover a mano; null si no hay nada que avisar.
     */
    private function sincronizar_el_calendario(LeadCuestionario $cuestionario, string $evento_id, ?Carbon $inicio, ?Carbon $inicio_anterior, bool $tenia_reunion, array $como): ?string
    {
        /* Sin reunión antes y sin fecha ahora no hay nada que mover en el calendario. */
        if ($inicio === null && ! $tenia_reunion && $evento_id === '') {
            return null;
        }

        $conexion = $como['conexion'];
        if ($evento_id === '' || $conexion === null) {
            return self::AVISO_CALENDARIO;
        }

        $servicio = app(CloserGoogleCalendarEventService::class);

        if ($inicio !== null) {
            $fin   = $inicio->copy()->addMinutes($como['duracion_minutos']);
            $hecho = $servicio->patch_meeting_event($conexion, $evento_id, $inicio, $fin);
        } else {
            $hecho = $servicio->delete_meeting_event($conexion, $evento_id);
            if ($hecho) {
                /* El evento ya no existe: se desvincula. */
                $cuestionario->reunion_google_event_id = null;
                $cuestionario->save();
            }
        }

        if (! $hecho) {
            return self::AVISO_CALENDARIO;
        }

        /* El calendario cambió: se vacía la caché de ocupados de los días que tocó para que los turnos libres no usen datos viejos. */
        if ($inicio_anterior !== null) {
            ReunionConLucasService::olvidar_ocupados_del_dia($conexion, $inicio_anterior->copy()->setTimezone(self::ZONA)->format('Y-m-d'));
        }
        if ($inicio !== null) {
            ReunionConLucasService::olvidar_ocupados_del_dia($conexion, $inicio->format('Y-m-d'));
        }

        return null;
    }

    /**
     * Con qué calendario y qué duración se toca el evento vinculado. Manda lo que pida quien llama; si no pide nada y el evento lo creó (o lo
     * acompañó) una invitación por mail, se usan la duración de esa invitación y la conexión del admin dueño del calendario.
     *
     * 🔴 POR QUÉ: sin esto, cambiar la hora a mano achicaría a 45 minutos una reunión de 60, o buscaría el evento en otro calendario (el admin que
     * invitó no tiene por qué ser el de `lead_reunion_admin_id`). Sin invitación coincidente, el comportamiento es el de siempre.
     *
     * @param int                  $cuestionario_id Id del diagnóstico.
     * @param string               $evento_id       Evento vinculado ('' = ninguno).
     * @param array<string, mixed> $opciones        Opciones de {@see editar()}.
     *
     * @return array{conexion: AdminCalendarConnection|null, duracion_minutos: int}
     */
    private function como_sincronizar(int $cuestionario_id, string $evento_id, array $opciones): array
    {
        $invitacion = $evento_id !== '' ? DiagnosticoInvitacion::query()
            ->where('lead_cuestionario_id', $cuestionario_id)
            ->where('google_event_id', $evento_id)
            ->orderByDesc('id')
            ->first() : null;

        $duracion = $invitacion !== null ? (int) $invitacion->duracion_minutos : ReunionConLucasService::duracion_para_la_web();
        if (isset($opciones['duracion_minutos'])) {
            $duracion = (int) $opciones['duracion_minutos'];
        }

        $conexion = isset($opciones['conexion']) ? $opciones['conexion'] : null;
        if ($conexion === null && $invitacion !== null && $invitacion->calendar_admin_id !== null) {
            $conexion = AdminCalendarConnection::query()
                ->where('admin_id', $invitacion->calendar_admin_id)
                ->where('is_active', true)
                ->whereNotNull('google_calendar_id')
                ->where('google_calendar_id', '!=', '')
                ->first();
        }

        return [
            'conexion'         => $conexion !== null ? $conexion : ReunionConLucasService::conexion_del_calendario(),
            'duracion_minutos' => $duracion,
        ];
    }

    /**
     * Pone al día la confirmación de la reunión por WhatsApp Web que todavía no salió (`programado`).
     *
     * Con fecha: se rearma la burbuja con el mismo texto del job que la encoló (fecha y link vigentes). Sin fecha («Dejar sin fecha»): se cancela, porque
     * no hay nada que confirmar. Sólo se toca el estado `programado`: uno `reclamado` (el worker lo está mandando) o ya enviado/cerrado queda como está.
     * Si la nueva hora ya venció el envío (la reunión empieza antes de que salga), pasa a `vencido` como lo haría el job.
     *
     * @param LeadCuestionario $cuestionario Diagnóstico con la reunión ya guardada.
     *
     * @return void
     */
    private function actualizar_confirmacion_pendiente(LeadCuestionario $cuestionario): void
    {
        $job = new ConfirmarReunionWebJob((int) $cuestionario->id);

        WhatsappWebEnvio::query()
            ->where('lead_cuestionario_id', $cuestionario->id)
            ->where('origen', WhatsappWebEnvio::ORIGEN_CONFIRMACION_REUNION)
            ->where('estado', WhatsappWebEnvio::ESTADO_PROGRAMADO)
            ->pluck('id')
            ->each(function ($envio_id) use ($cuestionario, $job): void {
                DB::transaction(function () use ($envio_id, $cuestionario, $job): void {
                    /* Se relee con candado y sólo se sigue si continúa `programado`: si el worker lo reclamó en el medio, no se pisa. */
                    $envio = WhatsappWebEnvio::query()->whereKey($envio_id)->where('estado', WhatsappWebEnvio::ESTADO_PROGRAMADO)->lockForUpdate()->first();
                    if ($envio === null) {
                        return;
                    }

                    if ($cuestionario->reunion_inicio === null) {
                        $envio->estado       = WhatsappWebEnvio::ESTADO_CANCELADO;
                        $envio->cancelado_at = Carbon::now();
                        $envio->save();
                        Log::info('Cuestionario: confirmación de la reunión cancelada porque se dejó el diagnóstico sin fecha.', ['envio_id' => $envio->id]);

                        return;
                    }

                    $envio->burbujas = [$job->texto_de_confirmacion($cuestionario)];
                    /* La cola decide sólo por vence_at: se recalcula con la regla del job y el estado sale de compararlo con programado_para. */
                    if ($envio->programado_para !== null) {
                        $envio->vence_at = ConfirmarReunionWebJob::calcular_vence_at(Carbon::parse($envio->programado_para), $cuestionario);
                        if ($envio->vence_at->lte($envio->programado_para)) {
                            $envio->estado = WhatsappWebEnvio::ESTADO_VENCIDO;
                        }
                    }
                    $envio->save();
                });
            });
    }
}
