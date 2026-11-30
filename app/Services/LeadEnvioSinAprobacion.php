<?php

namespace App\Services;

use App\Models\AdminSetting;
use App\Models\Lead;
use App\Models\LeadMessage;

/**
 * Interruptor «ningún mensaje a un lead espera la aprobación de Lucas» (misión simulacion-embudo-perfiles, U2).
 *
 * Pedido literal de Lucas (29/11/2026): «Ningún mensaje a un lead debe requerir mi confirmación». Hasta hoy el 37 % de lo
 * que Martín escribía quedaba retenido con `requiere_verificacion` (escudo del lead, guardas de integridad, compromisos,
 * seguimientos, link de la prueba). Con el interruptor prendido —el default— nada de eso retiene: el mensaje sale solo y sin
 * demora. Con el interruptor en '0' todo vuelve a como era antes (camino de vuelta desde Cuenta).
 *
 * Es el ÚNICO punto de lectura: todos los puntos de retención llaman a {@see LeadEnvioSinAprobacion::activo()}.
 */
class LeadEnvioSinAprobacion
{
    /** Clave en `admin_settings`. Default '1' (prendido). */
    public const KEY = 'lead_mensajes_sin_aprobacion';

    /** Valor por defecto cuando la clave nunca se guardó: prendido. */
    private const DEFAULT = '1';

    /**
     * ¿Está prendido el envío sin aprobación?
     *
     * @return bool true si ningún mensaje a un lead debe esperar la aprobación de una persona.
     */
    public static function activo(): bool
    {
        return (string) AdminSetting::get(self::KEY, self::DEFAULT) === '1';
    }

    /**
     * Guarda el interruptor.
     *
     * @param bool $activo Nuevo valor.
     *
     * @return void
     */
    public static function guardar(bool $activo): void
    {
        AdminSetting::set(self::KEY, $activo ? '1' : '0');
    }

    /**
     * ¿El paquete trae una acción que confirma o libera un turno concreto de demo (`agendar_demo` o `cancelar_demo`)?
     *
     * @param array<string, mixed> $paquete Paquete del agente o `pending_actions` de un mensaje.
     *
     * @return bool
     */
    public static function tiene_accion_de_agenda(array $paquete): bool
    {
        return ! empty($paquete['agendar_demo']) || ! empty($paquete['cancelar_demo']);
    }

    /**
     * El paquete sin la acción de agenda que la política condicional no permite (ronda 5, punto 1).
     *
     * Con `lead_agenda_demo_automatica_condicional = '1'` (producción) la política decide si Martín puede reservar o liberar un turno
     * solo. Si NO lo permite y el envío sin aprobación está prendido, el mensaje igual sale (ningún mensaje espera a Lucas), pero:
     *  - se descarta la ACCIÓN (`agendar_demo`, `cancelar_demo`): no se reserva ni se libera nada;
     *  - el estado no pasa a `demo_agendada` / `solicita_disponibilidad` (no hay reserva que lo respalde): vuelve al actual;
     *  - el texto no puede confirmar un horario: se aplica la misma guarda que reemplaza la promesa, y queda el aviso de que Juan se
     *    comunica para prepararle la demo ({@see LeadFlujoEntradaService::sin_confirmar_un_turno()}).
     *
     * @param array<string, mixed> $paquete       Paquete del agente.
     * @param string               $estado_actual Estado actual del lead.
     *
     * @return array<string, mixed> El paquete sin la acción de agenda ni la confirmación del horario.
     */
    public static function sin_la_accion_de_agenda(array $paquete, string $estado_actual): array
    {
        if (! self::tiene_accion_de_agenda($paquete)) {
            return $paquete;
        }

        /* Ronda 6: una cancelación descartada deja el turno reservado; el estado no se mueve ni el texto dice que se canceló. */
        $cancela = ! empty($paquete['cancelar_demo']);

        /* La evidencia que la política pidió para evaluar la reserva ya no tiene a qué servir. */
        unset($paquete['agendar_demo'], $paquete['cancelar_demo'], $paquete['evidencia_correo'], $paquete['destinatario_correo']);
        $paquete['solicita_disponibilidad'] = false;

        $sugerido = trim((string) ($paquete['estado_sugerido'] ?? ''));
        if ($cancela || in_array($sugerido, ['demo_agendada', 'solicita_disponibilidad'], true)) {
            $paquete['estado_sugerido'] = $estado_actual;
        }

        return LeadFlujoEntradaService::sin_confirmar_un_turno($paquete, $cancela);
    }

    /**
     * Le avisa a Juan que una acción de agenda se descartó (ronda 6): sin esto el pedido del lead se perdía en silencio.
     *
     * Con el lead escalado el pedido se suma al contenido de la `lead_alert` abierta; si no, a la tarea de Juan abierta del lead o, si no
     * tiene, nace UNA tarea del embudo («pidió cancelar o reagendar la demo» / «pidió agendar la demo»). Nunca falla el turno.
     *
     * @param Lead                 $lead    Lead del turno.
     * @param array<string, mixed> $paquete Paquete ANTES de sacarle la acción.
     *
     * @return void
     */
    public static function avisar_a_juan_de_la_agenda(Lead $lead, array $paquete): void
    {
        /* Ronda 8: sin una acción de agenda (agendar_demo / cancelar_demo) no se descartó nada y no hay nada que avisar. */
        if (! self::tiene_accion_de_agenda($paquete)) {
            return;
        }

        try {
            $cancela = ! empty($paquete['cancelar_demo']);
            $ultimo  = LeadMessage::query()
                ->where('lead_id', (int) $lead->id)->where('sender', 'lead')
                ->where(function ($consulta) {
                    $consulta->whereNull('is_status_event')->orWhere('is_status_event', false);
                })
                ->orderByDesc('id')->value('content');

            LeadTareaVendedorService::dejar_el_pedido_de_agenda($lead, $cancela ? 'cancelar o reagendar la demo' : 'agendar la demo', (string) $ultimo);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::channel('daily')->warning('LeadEnvioSinAprobacion: no se pudo avisar a Juan del pedido de agenda.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * ¿La política de agenda condicional retiene este mensaje para que lo apruebe una persona?
     *
     * Es el único lugar donde los pasos que siguen a la generación (programación del envío, job, envío bajo candado) consultan la
     * política. Sin el envío sin aprobación (camino de vuelta) retiene como siempre. Con él NUNCA retiene: si la política no permite y
     * el mensaje trae una acción de agenda, se la saca del mensaje guardado (acción y texto) y el mensaje sale.
     *
     * @param Lead                 $lead     Lead del mensaje (recargado por quien llama).
     * @param array<string, mixed> $paquete  `pending_actions` del mensaje.
     * @param LeadMessage|null     $mensaje  Mensaje; si trae una acción de agenda no permitida se actualiza en el lugar.
     * @param string               $etapa    Nombre de la etapa, para el registro de la política.
     *
     * @return bool true si el mensaje tiene que esperar a una persona.
     */
    public static function politica_de_agenda_retiene(Lead $lead, array $paquete, ?LeadMessage $mensaje, string $etapa): bool
    {
        if (! AgendaDemoAutomaticaPolicy::activa()) {
            return false;
        }
        if (app(AgendaDemoAutomaticaPolicy::class)->evaluar($lead, $paquete, $mensaje, $etapa)['permitido']) {
            return false;
        }
        if (! self::activo()) {
            return true;
        }

        if ($mensaje !== null && self::tiene_accion_de_agenda($paquete)) {
            $limpio = self::sin_la_accion_de_agenda($paquete, (string) $lead->status);
            self::avisar_a_juan_de_la_agenda($lead, $paquete);
            $mensaje->content         = (string) ($limpio['mensaje_sugerido'] ?? $mensaje->content);
            $mensaje->pending_actions = $limpio;
            $mensaje->save();
        }

        return false;
    }
}
