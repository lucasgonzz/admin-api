<?php

namespace App\Services;

use App\Models\Implementation;
use App\Models\ImplementationEvent;
use App\Models\ImplementationFollowup;
use App\Services\ImplementationFollowups\ImplementationFollowupService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Cancelación y reapertura AUDITABLES de una implementación de sistema (misión `cancelar-implementacion-auditable`).
 *
 * Cancelar es un CAMBIO DE ESTADO con auditoría, no un borrado ni un cierre:
 *  - no borra filas ni historial (etapas, acciones, mensajes, mails quedan como estaban);
 *  - no completa etapas ni la implementación (`completed_at` sigue en null);
 *  - guarda quién, desde dónde, cuándo y por qué, el estado previo (para poder reabrirla) y deja un evento en
 *    `implementation_events`;
 *  - pausa (nunca termina) el seguimiento proactivo del cliente, con la MISMA regla que usa el reloj
 *    (`ImplementationFollowupService::sincronizar_con_la_implementacion`);
 *  - no toca la implementación de agentes, al cliente ni al asistente del cliente.
 *
 * Reabrir deshace la cancelación: vuelve al estado previo, limpia las columnas de cancelación y reanuda el seguimiento.
 * Las dos operaciones son idempotentes. Las rutas viven en `ClaudeImplementationOpsController` (`cancel_json`, `reopen_json`).
 */
class ImplementationCancellationService
{
    /** Motivo de un 409 por intentar operar sobre una cancelada. */
    const MOTIVO_CANCELADA = 'implementacion_cancelada';

    /**
     * El 409 que reciben todas las escrituras sobre una implementación cancelada. null si no está cancelada.
     *
     * @param Implementation $implementation La implementación.
     *
     * @return JsonResponse|null
     */
    public function rechazo_si_esta_cancelada(Implementation $implementation)
    {
        if (! $implementation->esta_cancelada()) {
            return null;
        }

        return response()->json([
            'error'             => 'La implementación ' . (int) $implementation->id . ' está cancelada: no se opera nada sobre ella. No se hizo nada. '
                . 'Si fue un error, reabrila con POST claude/implementations/' . (int) $implementation->id . '/reopen.',
            'motivo'            => self::MOTIVO_CANCELADA,
            'implementation_id' => (int) $implementation->id,
            'status'            => Implementation::STATUS_CANCELADA,
            'cancelled_at'      => $implementation->cancelled_at === null ? null : $implementation->cancelled_at->toIso8601String(),
            'cancel_reason'     => $implementation->cancel_reason,
            'ayuda'             => 'POST claude/implementations/' . (int) $implementation->id . '/reopen',
        ], 409);
    }

    /**
     * Qué haría cancelar, sin escribir nada (el simulacro).
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<string, mixed> `estado` (cancelable | ya_cancelada | completada), `de` y `seguimiento` ({id, de, a} o null).
     */
    public function plan_de_cancelacion(Implementation $implementation)
    {
        if ($implementation->esta_cancelada()) {
            return ['estado' => 'ya_cancelada', 'de' => Implementation::STATUS_CANCELADA, 'seguimiento' => null];
        }

        if ((string) $implementation->status === 'completed') {
            return ['estado' => 'completada', 'de' => 'completed', 'seguimiento' => null];
        }

        $seguimiento = null;
        foreach ($this->seguimientos_de($implementation, false) as $followup) {
            if (in_array($followup->status, [ImplementationFollowup::STATUS_ACTIVO, ImplementationFollowup::STATUS_FRENADO], true)) {
                $seguimiento = ['id' => (int) $followup->id, 'de' => (string) $followup->status, 'a' => ImplementationFollowup::STATUS_PAUSADO];
                break;
            }
        }

        return ['estado' => 'cancelable', 'de' => (string) $implementation->status, 'seguimiento' => $seguimiento];
    }

    /**
     * Qué haría reabrir, sin escribir nada (el simulacro).
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<string, mixed> `estado` (reabrible | sin_cambios), `de`, `a` y `seguimiento` ({id, de, a} o null).
     */
    public function plan_de_reapertura(Implementation $implementation)
    {
        if (! $implementation->esta_cancelada()) {
            return ['estado' => 'sin_cambios', 'de' => (string) $implementation->status, 'a' => (string) $implementation->status, 'seguimiento' => null];
        }

        $destino     = $this->estado_de_destino($implementation);
        $seguimiento = null;

        if ($destino['status'] === 'in_progress') {
            foreach ($this->seguimientos_de($implementation, false) as $followup) {
                if ($followup->status === ImplementationFollowup::STATUS_PAUSADO && $followup->paused_until === null
                    && in_array($followup->pause_reason, [ImplementationFollowupService::MOTIVO_IMPLEMENTACION_PAUSADA, ImplementationFollowupService::MOTIVO_IMPLEMENTACION_CANCELADA], true)) {
                    $seguimiento = ['id' => (int) $followup->id, 'de' => ImplementationFollowup::STATUS_PAUSADO, 'a' => ImplementationFollowup::STATUS_ACTIVO];
                    break;
                }
            }
        }

        return ['estado' => 'reabrible', 'de' => Implementation::STATUS_CANCELADA, 'a' => $destino['status'], 'aviso' => $destino['aviso'], 'seguimiento' => $seguimiento];
    }

    /**
     * Cancela la implementación (con la fila bloqueada). Idempotente: si ya estaba cancelada no escribe nada.
     *
     * @param int    $id     Id de la implementación.
     * @param string $reason El motivo (obligatorio).
     * @param string $author Quién la cancela.
     * @param string        $origin            Desde dónde (`Implementation::ORIGENES_DE_LA_CANCELACION`).
     * @param callable|null $operacion_en_curso Recibe la implementación YA bloqueada y devuelve qué hay en curso contra el sistema
     *                                          del cliente (texto) o null. Se evalúa dentro de la transacción, con el lock de la
     *                                          fila, para que no se cuele una operación entre el chequeo y la escritura.
     *
     * @return array<string, mixed> `estado` (no_existe | completada | ya_cancelada | operacion_en_curso | cancelada), `implementation`,
     *                              `evento` (modelo o null), `seguimiento` ({id, de, a} o null) y, si hay algo corriendo, `en_curso`.
     */
    public function cancelar($id, $reason, $author, $origin, $operacion_en_curso = null)
    {
        return DB::transaction(function () use ($id, $reason, $author, $origin, $operacion_en_curso) {
            $implementation = Implementation::query()->whereKey((int) $id)->lockForUpdate()->first();

            if ($implementation === null) {
                return ['estado' => 'no_existe', 'implementation' => null, 'evento' => null, 'seguimiento' => null];
            }

            if ($implementation->esta_cancelada()) {
                return ['estado' => 'ya_cancelada', 'implementation' => $implementation, 'evento' => null, 'seguimiento' => null];
            }

            if ((string) $implementation->status === 'completed') {
                return ['estado' => 'completada', 'implementation' => $implementation, 'evento' => null, 'seguimiento' => null];
            }

            // Con el lock tomado: si hay una instalación o un user setup corriendo, no se cancela.
            if ($operacion_en_curso !== null) {
                $en_curso = $operacion_en_curso($implementation);

                if ($en_curso !== null) {
                    return ['estado' => 'operacion_en_curso', 'en_curso' => $en_curso, 'implementation' => $implementation, 'evento' => null, 'seguimiento' => null];
                }
            }

            $estado_previo = (string) $implementation->status;

            // Sólo se tocan el estado y las columnas de auditoría: ni etapas, ni completed_at, ni mensajes, ni mails.
            $implementation->status               = Implementation::STATUS_CANCELADA;
            $implementation->status_before_cancel = $estado_previo;
            $implementation->cancelled_at         = Carbon::now();
            $implementation->cancelled_by         = $author;
            $implementation->cancel_origin        = $origin;
            $implementation->cancel_reason        = $reason;
            $implementation->save();

            $evento = ImplementationEvent::create([
                'implementation_id' => (int) $implementation->id,
                'kind'              => ImplementationEvent::KIND_CANCELADA,
                'from_status'       => $estado_previo,
                'to_status'         => Implementation::STATUS_CANCELADA,
                'reason'            => $reason,
                'author'            => $author,
                'origin'            => $origin,
            ]);

            return [
                'estado'         => 'cancelada',
                'implementation' => $implementation,
                'evento'         => $evento,
                'seguimiento'    => $this->sincronizar_el_seguimiento($implementation),
            ];
        });
    }

    /**
     * Reabre una cancelada (con la fila bloqueada): vuelve al estado previo y limpia la cancelación. Si no estaba
     * cancelada no escribe nada.
     *
     * @param int    $id     Id de la implementación.
     * @param string $reason El motivo (obligatorio).
     * @param string $author Quién la reabre.
     * @param string $origin Desde dónde.
     *
     * @return array<string, mixed> `estado` (no_existe | sin_cambios | reabierta), `implementation`, `evento`, `seguimiento` y `aviso`.
     */
    public function reabrir($id, $reason, $author, $origin)
    {
        return DB::transaction(function () use ($id, $reason, $author, $origin) {
            $implementation = Implementation::query()->whereKey((int) $id)->lockForUpdate()->first();

            if ($implementation === null) {
                return ['estado' => 'no_existe', 'implementation' => null, 'evento' => null, 'seguimiento' => null, 'aviso' => null];
            }

            if (! $implementation->esta_cancelada()) {
                return ['estado' => 'sin_cambios', 'implementation' => $implementation, 'evento' => null, 'seguimiento' => null, 'aviso' => null];
            }

            $destino = $this->estado_de_destino($implementation);

            $implementation->status               = $destino['status'];
            $implementation->status_before_cancel = null;
            $implementation->cancelled_at         = null;
            $implementation->cancelled_by         = null;
            $implementation->cancel_origin        = null;
            $implementation->cancel_reason        = null;
            $implementation->save();

            $evento = ImplementationEvent::create([
                'implementation_id' => (int) $implementation->id,
                'kind'              => ImplementationEvent::KIND_REABIERTA,
                'from_status'       => Implementation::STATUS_CANCELADA,
                'to_status'         => $destino['status'],
                'reason'            => $reason,
                'author'            => $author,
                'origin'            => $origin,
            ]);

            return [
                'estado'         => 'reabierta',
                'implementation' => $implementation,
                'evento'         => $evento,
                'seguimiento'    => $this->sincronizar_el_seguimiento($implementation),
                'aviso'          => $destino['aviso'],
            ];
        });
    }

    /**
     * El estado al que vuelve una cancelada: el que tenía antes; si no hay uno válido, `paused` con un aviso.
     *
     * @param Implementation $implementation La cancelada.
     *
     * @return array{status: string, aviso: string|null}
     */
    protected function estado_de_destino(Implementation $implementation)
    {
        $previo = (string) $implementation->status_before_cancel;

        if (in_array($previo, ['pending', 'in_progress', 'paused'], true)) {
            return ['status' => $previo, 'aviso' => null];
        }

        return ['status' => 'paused', 'aviso' => 'No había un estado previo válido guardado: se reabrió en pausa.'];
    }

    /**
     * Los seguimientos del cliente que corresponden a esta implementación: los que apuntan a ella o a ninguna
     * (uno que apunte a otra implementación no se toca).
     *
     * @param Implementation $implementation La implementación.
     * @param bool           $bloquear       true = `lockForUpdate()` (dentro de una transacción).
     *
     * @return \Illuminate\Support\Collection
     */
    protected function seguimientos_de(Implementation $implementation, $bloquear)
    {
        $consulta = ImplementationFollowup::query()
            ->where('client_id', (int) $implementation->client_id)
            ->where(function ($donde) use ($implementation) {
                $donde->where('implementation_id', (int) $implementation->id)->orWhereNull('implementation_id');
            })
            ->orderBy('id');

        if ($bloquear) {
            $consulta->lockForUpdate();
        }

        return $consulta->get();
    }

    /**
     * Aplica al seguimiento la regla única del reloj (pausar si está cancelada, reanudar si volvió a `in_progress`).
     *
     * @param Implementation $implementation La implementación, ya con su estado nuevo guardado.
     *
     * @return array<string, mixed>|null El primer seguimiento que cambió, {id, de, a}; null si ninguno.
     */
    protected function sincronizar_el_seguimiento(Implementation $implementation)
    {
        $servicio = app(ImplementationFollowupService::class);
        $ahora    = Carbon::now(\App\Services\ImplementationFollowups\DiasHabiles::ZONA_HORARIA);
        $cambio   = null;

        foreach ($this->seguimientos_de($implementation, true) as $followup) {
            $de = (string) $followup->status;
            $servicio->sincronizar_con_la_implementacion($followup, $implementation, $ahora);

            if ($cambio === null && (string) $followup->status !== $de) {
                $cambio = ['id' => (int) $followup->id, 'de' => $de, 'a' => (string) $followup->status];
            }
        }

        return $cambio;
    }
}
