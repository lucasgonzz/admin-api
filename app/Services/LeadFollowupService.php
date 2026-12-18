<?php

namespace App\Services;

use App\Models\FollowupRule;
use App\Models\FollowupTemplate;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadScheduledMessage;
use App\Helpers\AppTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Evalúa leads activos y dispara seguimientos automáticos vía {@see LeadAiService}
 * o pausa el lead si se agotaron los intentos.
 *
 * Para los estados demo_realizada y mail2_enviado no existen plantillas Meta aprobadas:
 * el seguimiento lo maneja el closer de forma personalizada, por lo que el sistema
 * notifica al closer vía WhatsApp en lugar de generar una sugerencia de Claude.
 */
class LeadFollowupService
{
    /**
     * Estados en los que el seguimiento automático delega al closer,
     * en vez de enviar una plantilla o generar sugerencia de Claude.
     *
     * Las plantillas de estos estados no están creadas en Meta Business Manager.
     */
    protected const ESTADOS_CLOSER = ['demo_realizada', 'mail2_enviado'];

    /**
     * Saludo de reemplazo cuando el lead no tiene un nombre utilizable para `{{1}}`.
     *
     * 🔴 No lo cambies por `''` ni por `null` "porque queda más prolijo sin nombre". Para Meta un
     * parámetro de texto vacío ES un parámetro que falta: responde `(#131008) Required parameter
     * is missing` y el mensaje no sale. Ese fue el fallo que costó 2.933 seguimientos entre julio
     * y agosto de 2026.
     *
     * El texto lo eligió Lucas el 27/8/2026: `Hola qué tal!` se lee natural en rioplatense, que es
     * lo que ve el lead cuando no sabemos cómo se llama.
     */
    public const NOMBRE_GENERICO = 'qué tal';

    /**
     * Procesa todos los leads que no están cerrados / en pausa final.
     *
     * 🔴 Solo dentro de la franja horaria de los seguimientos automáticos (09:00 a 21:00, hora de
     * Argentina, {@see FranjaHorariaDeSeguimientos}; misión asistente-arreglos-segunda-prueba, N11,
     * 19/10/2026). El cron corre cada dos horas también de noche (`Kernel.php`, `everyTwoHours()`), y
     * el 18/10 a las 00:00 esta corrida le mandó «Hace un par de días te escribimos…» al dueño de
     * demo3. Fuera de la franja no se procesa NINGÚN lead —ni plantilla, ni sugerencia, ni pausa—:
     * la primera corrida de la mañana (10:00) los toma igual, porque `process_lead()` decide por horas
     * desde el último mensaje y de noche no se escribió nada. La franja va acá y no en
     * `process_lead()` a propósito: `process_single_lead()` (el comando de prueba local) y el botón
     * manual no son la cadencia automática.
     *
     * @return array{processed:int,suggestions:int,paused:int,errors:int,embudo:int,compromiso:int,fuera_de_franja:bool}
     *   `fuera_de_franja` en true: la corrida no procesó nada porque era de noche. `embudo` cuenta los leads que no se
     *   tocaron porque los lleva el embudo nuevo (pasos programados, E3).
     */
    public function process_all_active_leads(): array
    {
        $stats = ['processed' => 0, 'suggestions' => 0, 'paused' => 0, 'errors' => 0, 'embudo' => 0, 'compromiso' => 0, 'fuera_de_franja' => false];

        if (! FranjaHorariaDeSeguimientos::ahora_esta_dentro()) {
            $stats['fuera_de_franja'] = true;
            Log::info('LeadFollowupService: corrida fuera de la franja horaria de seguimientos; no se procesa ningún lead.', [
                'ahora'  => AppTime::now(FranjaHorariaDeSeguimientos::ZONA_HORARIA)->toDateTimeString(),
                'franja' => FranjaHorariaDeSeguimientos::HORA_DE_INICIO . ':00-' . FranjaHorariaDeSeguimientos::HORA_DE_FIN . ':00',
            ]);

            return $stats;
        }

        $rules = FollowupRule::query()->where('activa', true)->get()->keyBy('estado');

        $leads = Lead::query()
            ->whereNotIn('status', ['cerrado_ganado', 'cerrado_perdido', 'en_pausa'])
            ->get();

        /* Un directorio por corrida: arma el índice de teléfonos de clientes una sola vez (cuatro
           consultas) y lo reusa para todos los leads. Ver ClientPhoneDirectory::es_lead_de_un_cliente(). */
        $directorio = new ClientPhoneDirectory();

        foreach ($leads as $lead) {
            $stats['processed']++;
            try {
                $result = $this->process_lead($lead, $rules, $directorio);
                if ($result === 'suggestion') {
                    $stats['suggestions']++;
                }
                if ($result === 'paused') {
                    $stats['paused']++;
                }
                if ($result === 'embudo') {
                    $stats['embudo']++;
                }
                if ($result === 'compromiso') {
                    $stats['compromiso']++;
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::error('LeadFollowupService error', ['lead_id' => $lead->id, 'msg' => $e->getMessage()]);

                /* Notificar a admins suscritos que falló el procesamiento del seguimiento. */
                app(SystemErrorWhatsappService::class)->notify_send_error(
                    "Seguimiento automático - Lead #{$lead->id}",
                    $e->getMessage()
                );
            }
        }

        return $stats;
    }

    /**
     * Punto de entrada público para procesar un único lead.
     *
     * Carga las reglas activas y delega en {@see process_lead}.
     * Diseñado para uso desde comandos de testing local que necesitan
     * disparar el seguimiento sin esperar el cron.
     *
     * @param Lead $lead Lead a procesar (con o sin mensajes precargados).
     *
     * @return string|null 'suggestion' si Claude generó sugerencia, 'paused' si se pausó, null si se omitió.
     */
    public function process_single_lead(Lead $lead): ?string
    {
        /* Cargar todas las reglas activas indexadas por estado para la evaluación */
        $rules = FollowupRule::query()->where('activa', true)->get()->keyBy('estado');

        return $this->process_lead($lead, $rules);
    }

    /**
     * 🔴 LA definición de "este lead contestó", y la única que hay. La usan el cron, el botón de
     * forzar seguimiento, el reintento de seguimientos fallidos y `/leads`.
     *
     * Un lead contestó si tiene un entrante (`sender = 'lead'`, sin contar eventos de estado) cuyo
     * `id` es MAYOR que el del primer saliente del hilo (`sender != 'lead'`, también sin eventos de
     * estado). Si no tiene ningún saliente, no contestó — todavía no le dijimos nada.
     *
     * **Por qué "después del primer saliente" y no "cualquier entrante".** En los leads de
     * clic-a-WhatsApp el primer mensaje del hilo es del propio lead (*"¡Hola! Quiero más
     * información"*, el automático del anuncio) y recién después sale la bienvenida. Ese primer
     * entrante no es una respuesta a nada: si contara, todo lead de anuncio quedaría afuera del
     * cron antes de recibir un solo seguimiento.
     *
     * **Por qué existe** (decisión de Lucas, 14/9/2026): el cron de seguimientos se ocupa SOLO de
     * los leads que nunca contestaron. Entre el 10/9 y el 14/9 el motor pausó "por inactividad" a
     * 27 leads, 8 de ellos en plena conversación (el #637 contestó y fue pausado 25 hs después), y
     * mandó `contactado_d4` ("contame a qué se dedica tu empresa") a leads que ya lo habían
     * contado. Todo lead que respondió al menos una vez lo lleva `/leads` a mano: ni plantilla
     * automática ni pausa automática.
     *
     * **"Saliente" acá es cualquier fila nuestra que no sea evento de estado, haya salido o no**
     * (a diferencia de `LeadMessage::apply_reply_to_lead_conditions()`, que exige `whatsapp_message_id`
     * para contar un saliente como respuesta al lead). Es a propósito: si nuestra bienvenida quedó
     * en `sugerido`, se rechazó o falló, y el lead escribió por segunda vez igual, ese lead está
     * conversando y esperando — lo tiene que ver `/leads`, no el cron con una plantilla genérica.
     * El error, si lo hay, es en la dirección conservadora: el cron no toca de más.
     *
     * 🔴 El "reinicio del contador de seguimientos con cada entrante" NO hace falta con esta regla
     * y no hay que agregarlo "por las dudas": un lead con un entrante posterior al primer saliente
     * está afuera del cron, así que su contador de cupo no se evalúa nunca. Agregar el reinicio
     * sería código muerto que confunde sobre quién lleva a ese lead.
     *
     * @param Lead $lead Lead a evaluar.
     *
     * @return bool true si el lead contestó al menos una vez después del primer saliente.
     */
    public function lead_respondio(Lead $lead): bool
    {
        /* Primer saliente real del hilo. Los eventos de estado (pausa automática, cambios de
           estado) llevan sender 'sistema' pero no son mensajes que el lead haya recibido. */
        $primer_saliente_id = LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->where('sender', '!=', 'lead')
            ->where('is_status_event', false)
            ->min('id');

        if ($primer_saliente_id === null) {
            return false;
        }

        return LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->where('sender', 'lead')
            ->where('is_status_event', false)
            ->where('id', '>', (int) $primer_saliente_id)
            ->exists();
    }

    /**
     * Fuerza el envío del seguimiento que corresponde a un lead AHORA MISMO,
     * ignorando horas_espera y tiene_sugerencia_pendiente. Pensado para testing
     * manual desde el panel admin. El resto de la lógica (conteo de followups,
     * elección de template, pausado por límite alcanzado) es idéntica a producción.
     *
     * Lo único que NO ignora es que el lead haya contestado: desde el 14/9/2026 un lead que
     * respondió está afuera del motor automático (ver {@see lead_respondio()}), y forzarlo desde el
     * panel mandaría exactamente la plantilla genérica que se quiso evitar. Devuelve
     * `lead_respondio` sin tocar nada; `LeadController::force_followup_json` reenvía el array tal
     * cual en `outcome` (hoy ningún componente de admin-spa despacha `force_followup`, así que el
     * valor nuevo no lo interpreta nadie: compatible hacia atrás sin tocar la SPA).
     *
     * @param Lead $lead
     *
     * @return array{result:string, followup_number:int|null, via:string|null}
     *   result: 'suggestion'|'paused'|'no_rule'|'lead_respondio'|'limit_reached_already_paused'
     *   via: 'template'|'verificacion'|'claude'|'closer_notified'|null
     */
    public function force_followup_now(Lead $lead): array
    {
        /* Un lead que contestó no recibe seguimientos automáticos, ni siquiera forzados: lo lleva
           /leads a mano (decisión de Lucas, 14/9/2026). Se evalúa antes que la regla porque, con o
           sin regla, el motivo que le sirve al operador es este. */
        if ($this->lead_respondio($lead)) {
            return ['result' => 'lead_respondio', 'followup_number' => null, 'via' => null];
        }

        $rules_by_estado = FollowupRule::query()->where('activa', true)->get()->keyBy('estado');

        if (! $rules_by_estado->has($lead->status)) {
            return ['result' => 'no_rule', 'followup_number' => null, 'via' => null];
        }

        /** @var FollowupRule $rule */
        $rule = $rules_by_estado->get($lead->status);

        // FIX (2/7/2026): mismo criterio que en process_lead() — un seguimiento por plantilla fallido
        // no consume el cupo. Ver comentario completo en process_lead().
        $followups = LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->where('is_followup', true)
            ->where('status', '!=', 'rechazado')
            ->where(function ($q) {
                $q->whereNull('followup_template_id')
                    ->orWhereNotNull('whatsapp_message_id');
            })
            ->count();

        if ($followups >= (int) $rule->max_followups) {
            $this->pause_lead($lead);
            return ['result' => 'paused', 'followup_number' => null, 'via' => null];
        }

        $fresh = Lead::query()->with('messages')->where('id', $lead->id)->first();
        if (! $fresh) {
            return ['result' => 'no_rule', 'followup_number' => null, 'via' => null];
        }

        $followup_number = $followups + 1;

        /*
         * Mismo criterio de bifurcación que process_lead():
         * si el lead confirmó ingreso a la demo, usar las plantillas "en curso".
         */
        $ingreso_confirmado = (bool) ($lead->demo_ingreso_confirmado ?? false);
        $template = $this->find_template_for($lead->status, $followup_number, $ingreso_confirmado);

        if ($template !== null) {
            /*
             * INTERRUPTOR GLOBAL (1/9/2026): el operando requiere_verificacion_mensajes es
             * deliberado, no redundante. Sin él, apagar el interruptor global también anularía el
             * toggle manual por-lead para seguimientos: un lead marcado a mano vería salir su
             * seguimiento solo. El escudo por-lead siempre gana, apagado o prendido el interruptor.
             */
            // 22/10/2026 (decisión de Lucas): solo retiene el escudo del lead. Estar en el tramo con
            // el escudo apagado a mano ya no retiene el seguimiento.
            // 29/11/2026 (Lucas: ningún mensaje a un lead espera su confirmación): con el envío sin aprobación prendido el escudo no
            // retiene el seguimiento; sale por la plantilla.
            $retener_seguimiento = (bool) $fresh->requiere_verificacion_mensajes && ! LeadEnvioSinAprobacion::activo();

            if ($retener_seguimiento) {
                $this->create_pending_followup_for_verification($fresh, $template, $followup_number);
                $via = 'verificacion';
            } else {
                $this->send_followup_via_template($fresh, $template, $followup_number);
                $via = 'template';
            }
        } else {
            if (in_array($fresh->status, self::ESTADOS_CLOSER, true)) {
                // Para demo_realizada y mail2_enviado: notificar al closer en vez de envío automático.
                $this->notify_closer_for_followup($fresh, $followup_number);
                $via = 'closer_notified';
            } else {
                // Fallback general: generar sugerencia de Claude para aprobación manual.
                app(LeadAiService::class)->generate_suggestion($fresh, true);
                $via = 'claude';
            }
        }

        return ['result' => 'suggestion', 'followup_number' => $followup_number, 'via' => $via];
    }

    /**
     * @param Lead                                       $lead
     * @param \Illuminate\Support\Collection $rules_by_estado
     * @param ClientPhoneDirectory|null                  $directorio Directorio de teléfonos de clientes
     *                                                               de la corrida (con su índice ya
     *                                                               armado). Null: se crea uno para este
     *                                                               lead (camino de process_single_lead()).
     *
     * @return string|null suggestion|paused|embudo|compromiso|null
     */
    protected function process_lead(Lead $lead, $rules_by_estado, ?ClientPhoneDirectory $directorio = null): ?string
    {
        /*
         * Embudo propio del diagnóstico (misión diagnostico-embudo-propio, U2): al lead que creó el diagnóstico web lo atiende Lucas desde Diagnósticos,
         * así que este cron no le genera sugerencia ni pausa. `null` y nada más (como con el número de un cliente): queda como estaba. Es un freno
         * explícito y no sólo la marca `fuera_del_embudo_motivo`, porque este cron no la miraba.
         */
        if ($lead->es_del_embudo_diagnostico()) {
            return null;
        }

        if ($lead->tiene_sugerencia_pendiente) {
            return null;
        }
        if (! $rules_by_estado->has($lead->status)) {
            return null;
        }

        /*
         * Compromiso de contacto vigente (misión leads-referidos-compromisos, E2): el próximo contacto ya está acordado, este cron no
         * genera nada. Resultado propio, `compromiso`, para el log. Con el motor apagado no mira nada.
         */
        if (LeadCompromisoService::suspende_los_seguimientos($lead)) {
            return 'compromiso';
        }

        /*
         * E3 de embudo-juan-pipeline: un lead del flujo de entrada NUNCA recibe las plantillas de seguimiento de la demo (`cc_seg_*`):
         * ese cron habla de la demo, que el flujo nuevo no ofrece. Con el flujo apagado `en_el_flujo` da false y todo queda como hoy.
         */
        if (LeadFlujoEntradaService::en_el_flujo($lead)) {
            return 'embudo';
        }

        /*
         * 🔴 Un lead que llegó por OTRO medio (referido, WhatsApp personal, llamada: misión leads-referidos-compromisos) no es de
         * este cron. Las plantillas cc_seg_nuevo_* y cc_seg_contactado_* dicen «Hace un par de días te escribimos…», y a
         * quien ya habló con Lucas o con Juan eso le suena a un sistema que no sabe quién es. Lo llevan Juan, Martín cuando el
         * lead escribe y, desde E2, los compromisos. `null` y nada más: ni pausa ni evento, queda como estaba.
         */
        if (LeadOrigenService::es_externo($lead)) {
            return null;
        }

        /*
         * Embudo nuevo (misión embudo-whatsapp-precios, E3): un lead que tiene pasos de seguimiento del embudo en un estado con
         * pasos (`nuevo`, `contactado`, `link_enviado`) lo llevan ellos, no este cron: si no, recibiría dos cadencias a la vez
         * (la de 48 h de este cron encima de la de 3 h y 22 h). Sale un resultado propio, `embudo`, para el log de la corrida.
         * Un lead que ya salió de esos estados (demo, closer...) vuelve a ser del cron aunque conserve filas de pasos viejas.
         */
        if (LeadEmbudoSeguimientosService::lo_lleva_el_embudo($lead)) {
            return 'embudo';
        }

        /*
         * 🔴 El número de un cliente no recibe seguimientos de lead (misión
         * asistente-arreglos-segunda-prueba, N11, 19/10/2026). El 18/10 a las 00:00 este cron le mandó
         * «Hace un par de días te escribimos…» al dueño de demo3 (cliente 58), porque el lead 644
         * seguía vivo con su mismo teléfono. Tampoco al lead ya promovido a cliente.
         *
         * `return null` y NADA MÁS, a propósito: ni pausa, ni evento en el hilo, ni cambio de estado.
         * El lead queda exactamente como estaba; si mañana el cliente se da de baja o se corrige el
         * teléfono, el cron lo vuelve a llevar sin que haya que deshacer nada. Va antes de
         * lead_respondio() porque es más barato (el índice ya está armado para toda la corrida) y
         * porque, contestara o no, a un cliente no se le manda la cadencia de un lead.
         */
        $directorio = $directorio !== null ? $directorio : new ClientPhoneDirectory();
        $motivo     = $directorio->motivo_de_lead_de_un_cliente($lead);
        if ($motivo !== null) {
            /* El rastro de por qué este lead no recibió nada (una línea por lead y por corrida): sin
               él, un lead de prueba con el número de un admin queda mudo sin explicación. */
            Log::info('LeadFollowupService: lead callado por ser de un cliente; no recibe seguimientos automáticos.', [
                'lead_id' => $lead->id,
                'motivo'  => $motivo,
            ]);

            return null;
        }

        /* Ronda 7: escalado a una persona con motivo no recibe seguimientos de venta (después de los frenos de ruido, que tienen su
           propio motivo): no se le escribe y los seguimientos programados que tuviera se cancelan con motivo `escalado`. */
        if (LeadEmbudoSeguimientosService::esta_escalado_con_motivo($lead)) {
            LeadScheduledMessage::query()
                ->where('lead_id', (int) $lead->id)
                ->where('status', LeadScheduledMessage::STATUS_PENDIENTE)
                /* Sólo los pasos del embudo: lo que programó una persona (sin paso_embudo) no se toca. */
                ->whereNotNull('paso_embudo')
                ->get()
                ->each(function (LeadScheduledMessage $pendiente) {
                    $pendiente->status          = LeadScheduledMessage::STATUS_CANCELADO;
                    $pendiente->canceled_reason = LeadScheduledMessage::CANCELED_ESCALADO;
                    $pendiente->save();
                });

            return null;
        }

        /*
         * 🔴 El cron se ocupa SOLO de los leads que nunca contestaron (decisión de Lucas,
         * 14/9/2026). Un lead que respondió al menos una vez después del primer saliente sale del
         * alcance: ni plantilla automática ni pausa por cupo agotado — lo lleva /leads a mano.
         * Va ANTES del cálculo de horas y del conteo de cupo a propósito: hasta el 14/9 el motor
         * llegaba al `pause_lead()` con leads en plena conversación (8 de los 27 pausados entre
         * el 10/9 y el 14/9) y les mandaba plantillas que ya no tenían sentido. Ver lead_respondio().
         */
        if ($this->lead_respondio($lead)) {
            return null;
        }

        /*
         * Guard para demo_agendada: si la demo aún no llegó, no disparar seguimiento.
         * Las plantillas cc_seg_demo_agendada_* son para leads que no se presentaron
         * DESPUÉS del horario acordado — no para los que todavía esperan su turno.
         */
        if ($lead->status === 'demo_agendada' && isset($lead->demo_date)) {
            $demo_date_str = $lead->demo_date->format('Y-m-d');
            if (!empty($lead->demo_start_time)) {
                $demo_start = Carbon::parse($demo_date_str . ' ' . $lead->demo_start_time);
            } else {
                $demo_start = Carbon::parse($demo_date_str . ' 23:59:59');
            }
            if ($demo_start->isFuture()) {
                return null;
            }
        }

        /** @var FollowupRule $rule */
        $rule = $rules_by_estado->get($lead->status);
        $last_at = $this->last_message_at($lead);
        $hours = $last_at->diffInHours(AppTime::now());
        if ($hours < (int) $rule->horas_espera) {
            return null;
        }

        // FIX (2/7/2026): un seguimiento por plantilla que falló al enviarse (whatsapp_message_id null)
        // no debe consumir el cupo de max_followups — el lead nunca lo recibió. Se identifica por tener
        // followup_template_id seteado (viene de send_followup_via_template) y whatsapp_message_id null.
        // Los seguimientos que no pasan por plantilla (ej: notify_closer_for_followup, sin
        // followup_template_id) siguen contando igual que siempre.
        $followups = LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->where('is_followup', true)
            ->where('status', '!=', 'rechazado')
            ->where(function ($q) {
                $q->whereNull('followup_template_id')
                    ->orWhereNotNull('whatsapp_message_id');
            })
            ->count();

        if ($followups >= (int) $rule->max_followups) {
            $this->pause_lead($lead);

            return 'paused';
        }

        $fresh = Lead::query()->with('messages')->where('id', $lead->id)->first();
        if (! $fresh) {
            return null;
        }

        // El número de seguimiento que vamos a enviar ahora es $followups + 1
        // pero usamos $followups como índice del día ya que empieza en 0 antes del primer envío.
        $followup_number = $followups + 1; // 1-based: primer seguimiento = 1

        /*
         * Para leads en demo_agendada bifurcamos por demo_ingreso_confirmado:
         * true  → el lead entró a la demo pero no la terminó (plantillas cc_seg_demo_en_curso_*)
         * false → el lead nunca llegó a entrar (plantillas cc_seg_demo_agendada_*)
         */
        $ingreso_confirmado = (bool) ($lead->demo_ingreso_confirmado ?? false);

        // Buscamos la plantilla Meta que corresponde a este estado, número de seguimiento y flag de ingreso.
        $template = $this->find_template_for($lead->status, $followup_number, $ingreso_confirmado);

        if ($template !== null) {
            // INTERRUPTOR GLOBAL (1/9/2026): el operando requiere_verificacion_mensajes es
            // deliberado, no redundante — ver el comentario del otro call site en este archivo.
            // 22/10/2026 (decisión de Lucas): solo retiene el escudo del lead. Estar en el tramo con
            // el escudo apagado a mano ya no retiene el seguimiento.
            // 29/11/2026 (Lucas: ningún mensaje a un lead espera su confirmación): con el envío sin aprobación prendido el escudo no
            // retiene el seguimiento; sale por la plantilla.
            $retener_seguimiento = (bool) $fresh->requiere_verificacion_mensajes && ! LeadEnvioSinAprobacion::activo();

            if ($retener_seguimiento) {
                // Tramo de agenda (solicita_disponibilidad en adelante) con el interruptor global
                // prendido, o escudo por-lead prendido a mano: el seguimiento NO se auto-envía.
                // Se crea como sugerencia pendiente de aprobación del setter y se enviará por su plantilla
                // al aprobar / al vencer el timer de respaldo (ver create_pending_followup_for_verification).
                $this->create_pending_followup_for_verification($fresh, $template, $followup_number);
            } else {
                // Fuera del tramo (o interruptor global apagado, sin escudo por-lead): envío directo
                // por plantilla como siempre.
                $this->send_followup_via_template($fresh, $template, $followup_number);
            }
        } else {
            if (in_array($fresh->status, self::ESTADOS_CLOSER, true)) {
                // Para demo_realizada y mail2_enviado: notificar al closer en vez de envío automático.
                $this->notify_closer_for_followup($fresh, $followup_number);
            } else {
                // Fallback general: generar sugerencia de Claude para aprobación manual.
                app(LeadAiService::class)->generate_suggestion($fresh, true);
            }
        }

        return 'suggestion';
    }

    /**
     * Notifica al closer vía WhatsApp que un lead en etapa avanzada
     * (demo_realizada o mail2_enviado) requiere seguimiento personalizado.
     *
     * Reutiliza LeadEscalationWhatsappService y la plantilla `lead_escalacion_humana`
     * (ya aprobada en Meta), pasando un motivo contextual según el estado del lead.
     *
     * @param Lead $lead             Lead que requiere atención del closer.
     * @param int  $followup_number  Número de seguimiento (1-based), para dar contexto en el motivo.
     *
     * @return void
     */
    protected function notify_closer_for_followup(Lead $lead, int $followup_number): void
    {
        /* Motivo contextual según el estado del lead para que el closer entienda el contexto. */
        $motivos = [
            'demo_realizada' => "Lead hizo la demo - seguimiento #{$followup_number}",
            'mail2_enviado'  => "Lead en etapa de cierre - seguimiento #{$followup_number}",
        ];

        /* Usar el motivo específico del estado o uno genérico de fallback. */
        $motivo = $motivos[$lead->status] ?? "Seguimiento #{$followup_number} requerido";

        /* Enviar notificación al closer usando el servicio de escalación existente. */
        app(LeadEscalationWhatsappService::class)->notify($lead, $motivo);

        /*
         * Registrar el seguimiento como LeadMessage con is_followup=true para que el
         * contador de followups (is_followup=true AND status!='rechazado') suba.
         * Sin este registro el scheduler reprocesaría el mismo lead cada 2 horas y
         * reenviaría la notificación al closer indefinidamente, en vez de pausarlo
         * cuando se agote max_followups.
         */
        LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => "[Notificación al closer — {$motivo}]",
            'status'                => 'enviado',
            'is_followup'           => true,
            'requiere_verificacion' => false,
        ]);

        Log::info('LeadFollowupService: closer notificado por WhatsApp por seguimiento en etapa avanzada.', [
            'lead_id'         => $lead->id,
            'estado'          => $lead->status,
            'followup_number' => $followup_number,
        ]);
    }

    /**
     * Resuelve la plantilla Meta a usar para un estado y número de seguimiento.
     *
     * Las plantillas activas del estado se ordenan por dia_numero ascendente y se
     * indexan 1-based: el primer seguimiento usa la primera plantilla, el segundo
     * la segunda, etc. Si no existe esa posición, retorna null.
     *
     * Para el estado demo_agendada, el flag $ingreso_confirmado bifurca el conjunto
     * de plantillas: false → "¿pudiste hacer la demo?" | true → "¿pudiste terminarla?".
     *
     * @param string $estado             Estado del lead.
     * @param int    $followup_number    Número de seguimiento (1-based).
     * @param bool   $ingreso_confirmado Si el lead confirmó ingreso a la demo (default false).
     *
     * @return FollowupTemplate|null
     */
    protected function find_template_for(string $estado, int $followup_number, bool $ingreso_confirmado = false): ?FollowupTemplate
    {
        /*
         * Filtrar por solo_si_ingreso_confirmado para bifurcar el seguimiento
         * cuando el lead en demo_agendada ya confirmó haber ingresado.
         */
        $templates = FollowupTemplate::query()
            ->where('estado', $estado)
            ->where('activa', true)
            ->where('solo_si_ingreso_confirmado', $ingreso_confirmado)
            ->orderBy('dia_numero', 'asc')
            ->get();

        // Índice 0-based correspondiente al número de seguimiento (1-based).
        $index = $followup_number - 1;

        return $templates->get($index);
    }

    /**
     * Crea el seguimiento como sugerencia PENDIENTE de aprobación del setter, sin enviarlo.
     *
     * Aplica a los leads que ya están en el tramo de agenda (solicita_disponibilidad en adelante,
     * ver LeadAiService::ESTADOS_REQUIEREN_SUPERVISION_AGENDAMIENTO) CON el interruptor global de
     * Cuenta prendido (regla de negocio 6/7/2026, condicionada desde el 1/9/2026 — ver
     * LeadWhatsappOnboardingSettings::get_auto_activar_verificacion_al_solicitar_disponibilidad()),
     * y también a cualquier lead con el escudo por-lead requiere_verificacion_mensajes prendido a
     * mano, sin importar el interruptor global. Este método deja el
     * seguimiento en estado 'sugerido' + requiere_verificacion, guardando followup_template_id para
     * que, al aprobarlo (o al vencer el timer de respaldo), se envíe por su plantilla Meta —
     * LeadSuggestionSendService::send_suggestion() detecta el seguimiento y usa send_template() en vez
     * de send_text(), imprescindible porque la ventana de 24hs suele estar cerrada cuando dispara un
     * seguimiento.
     *
     * Mecánicamente se comporta igual que un mensaje de verificación conversacional del tramo: mismas
     * notificaciones (push + WhatsApp opcional + sonido) y mismo timer de auto-envío de respaldo
     * (LeadAiSuggestionAutoSendScheduler, que ya respeta el guard de intervención humana del prompt 276).
     *
     * @param Lead             $lead
     * @param FollowupTemplate $template
     * @param int              $followup_number
     *
     * @return void
     */
    protected function create_pending_followup_for_verification(Lead $lead, FollowupTemplate $template, int $followup_number): void
    {
        $msg = LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => $this->render_template_body($template, $lead),
            'status'                => 'sugerido',
            'is_followup'           => true,
            'followup_template_id'  => $template->id,
            'requiere_verificacion' => true,
            'whatsapp_message_id'   => null,
            'sent_at'               => null,
        ]);

        /*
         * Marca la sugerencia pendiente para que el scheduler no genere otro seguimiento mientras
         * espera aprobación (process_lead() corta temprano si tiene_sugerencia_pendiente). NO se marca
         * tiene_seguimiento_sin_ver: ese flag es para seguimientos YA enviados sin revisar; acá el aviso
         * es el badge violeta de "por aprobar" (prompt 284).
         */
        $lead->tiene_sugerencia_pendiente = true;
        $lead->requiere_seguimiento       = true;
        $lead->save();

        /* Aviso al setter: mismo combo que un mensaje de verificación conversacional del tramo
         * (push siempre + WhatsApp opcional + sonido en el navegador). */
        try {
            $agendamiento_service = new LeadVerificacionAgendamientoNotificationService(
                new WhatsappSendService()
            );
            $agendamiento_service->notify($lead->fresh(), $msg);
            event(new \App\Events\LeadVerificacionAgendamientoAlert($lead->fresh(), $msg));
        } catch (\Throwable $e) {
            Log::error('LeadFollowupService: error al notificar seguimiento pendiente de verificación.', [
                'lead_id'    => $lead->id,
                'message_id' => $msg->id,
                'error'      => $e->getMessage(),
            ]);
        }

        /* Timer de auto-envío de respaldo (mismo que los mensajes de verificación conversacional). El
         * scheduler ya respeta el guard de intervención humana (prompt 276). Al vencer, send_suggestion()
         * enviará el seguimiento por su plantilla. */
        (new LeadAiSuggestionAutoSendScheduler())->schedule_for_suggested_message($msg);

        LeadBroadcastService::emit_conversation_updated((int) $lead->id, (int) $msg->id);

        Log::info('LeadFollowupService: seguimiento del tramo de agenda creado como pendiente de verificación.', [
            'lead_id'         => $lead->id,
            'estado'          => $lead->status,
            'followup_number' => $followup_number,
            'template'        => $template->template_name,
        ]);
    }

    /**
     * Envía un seguimiento directo vía plantilla Meta y registra el mensaje.
     *
     * Público (no protected) porque BatchLeadAiRecoveryService::retry_failed_followups() (prompt 246) lo
     * invoca directamente para reintentar, sin pasar por process_lead()/force_followup_now(), un
     * seguimiento que falló en un intento anterior (mismo lead, misma plantilla ya resuelta).
     *
     * FIX (2/7/2026): antes este método marcaba SIEMPRE `status = 'enviado'` sin revisar si
     * send_template() había devuelto null (falló el envío real). Eso hacía que un seguimiento que nunca
     * llegó al lead igual consumiera el cupo de max_followups. Ahora, si el envío falla, no se marca
     * tiene_seguimiento_sin_ver ni se dispara el broadcast (nada cambió todavía para el setter), y el
     * mensaje queda identificable como fallido por whatsapp_message_id null + followup_template_id no
     * null. La UI (MessageBubble.vue) ya muestra el banner de error de entrega para ese caso — no hace
     * falta ningún cambio de frontend.
     *
     * @param Lead             $lead
     * @param FollowupTemplate $template
     * @param int              $followup_number Número de seguimiento (1-based). No se usa dentro del
     *                                            método (se conserva por compatibilidad de firma con las
     *                                            llamadas existentes); en un reintento manual puede
     *                                            pasarse 0.
     *
     * @return void
     */
    public function send_followup_via_template(Lead $lead, FollowupTemplate $template, int $followup_number): void
    {
        // Variables del body armadas desde los placeholders REALES de esta plantilla.
        $variables = $this->build_template_variables($template, $lead);

        // Envío directo del template aprobado a través de Kapso/Meta.
        // El contexto se pasa directo para que, si falla, WhatsappSendService notifique a
        // los admins de forma centralizada (con throttle de máx 1 aviso cada 10 min).
        // Se retiene la instancia ($sender) para poder leer su last_send_error si el envío falla (prompt 336).
        $sender = app(WhatsappSendService::class);
        $whatsapp_message_id = $sender->send_template(
            $lead->phone,
            $template->template_name,
            $variables,
            $template->language_code,
            "Seguimiento automático - Lead #{$lead->id} ({$lead->contact_name})"
        );

        // Registramos el seguimiento en la conversación del lead (trazabilidad), haya fallado o no.
        // Usamos el texto real de la plantilla (con nombre sustituido) si está disponible.
        // followup_template_id queda grabado siempre: identifica qué plantilla se intentó enviar, tanto
        // para el fix del conteo de cupo (más arriba en este archivo) como para que un reintento manual
        // sepa qué plantilla reenviar sin volver a resolverla por estado del lead.
        LeadMessage::create([
            'lead_id'               => $lead->id,
            'sender'                => 'sistema',
            'content'               => $this->render_template_body($template, $lead),
            'status'                => 'enviado',
            'is_followup'           => true,
            'whatsapp_message_id'   => $whatsapp_message_id,
            'followup_template_id'  => $template->id,
            'requiere_verificacion' => false,
            // Motivo real del fallo (prompt 336): solo se persiste si el envío no se confirmó.
            'whatsapp_send_error'   => $whatsapp_message_id === null ? $sender->last_send_error : null,
        ]);

        if ($whatsapp_message_id === null) {
            // Envío fallido: WhatsappSendService ya notificó a los admins de forma centralizada
            // (throttle de máx 1 aviso cada 10 min). Acá solo logueamos y cortamos: no marcamos
            // tiene_seguimiento_sin_ver (no hay nada nuevo que el setter deba revisar) ni disparamos
            // el broadcast — el mensaje sigue apareciendo en el hilo con el banner de error de entrega
            // que ya renderiza MessageBubble.vue.
            Log::channel('daily')->warning('LeadFollowupService: seguimiento por plantilla falló al enviarse.', [
                'lead_id'  => $lead->id,
                'template' => $template->template_name,
            ]);

            // Deja asentado en el hilo que el seguimiento automático falló al enviarse (prompt 299),
            // para que quede visible al operador aunque nadie haya disparado la acción. Se usa el motivo
            // real capturado por WhatsappSendService (prompt 336), con fallback al texto genérico si no
            // se pudo capturar ninguno.
            (new LeadConversationErrorLogger())->log(
                (int) $lead->id,
                'No se pudo enviar el seguimiento automático por WhatsApp',
                $sender->last_send_error ?: 'El envío por plantilla no se confirmó (revisar conexión con WhatsApp/Kapso).'
            );

            return;
        }

        // Marcamos que el lead tiene un seguimiento que el setter todavía no vio.
        $lead->tiene_seguimiento_sin_ver = true;
        $lead->save();

        // Notificamos a admin-spa que la conversación cambió.
        LeadBroadcastService::emit_conversation_updated((int) $lead->id);
    }

    /**
     * Momento del último mensaje no rechazado del hilo, o la creación del lead si no tiene ninguno.
     *
     * 🔴 Para los SALIENTES cuenta cuándo salieron (`sent_at`), no cuándo se crearon, con
     * `COALESCE(sent_at, created_at)`; para los entrantes, `created_at` (cuando llegaron). Revisión
     * independiente de la misión asistente-arreglos-segunda-prueba (N11, 19/10/2026): con la franja
     * horaria, un seguimiento retenido creado a las 20:50 sale recién a las 09:01 del día siguiente, y
     * midiendo por `created_at` el cron de las 10:00 veía 13 horas «desde el último mensaje» y mandaba
     * el siguiente seguimiento una hora después del anterior. Lo mismo pasaba, con menos horas, con
     * cualquier seguimiento retenido que un setter aprobaba tarde.
     *
     * El `COALESCE` deja todo lo demás como estaba: un saliente sin `sent_at` (el seguimiento directo
     * por plantilla no lo graba; una sugerencia todavía `sugerido`) cuenta por su `created_at`, igual
     * que siempre. Y se toma el MÁXIMO de esas fechas en vez de «el último por `id`»: con `sent_at`, el
     * mensaje que salió más tarde no es necesariamente el de `id` más alto (un seguimiento creado de
     * noche y aprobado a la mañana tiene un `id` más bajo que lo que se escribió en el medio).
     *
     * @param Lead $lead
     *
     * @return Carbon
     */
    protected function last_message_at(Lead $lead): Carbon
    {
        $fila = LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->where('status', '!=', 'rechazado')
            ->selectRaw("MAX(CASE WHEN sender = 'lead' THEN created_at ELSE COALESCE(sent_at, created_at) END) AS ultimo_at")
            ->first();
        if ($fila && ! empty($fila->ultimo_at)) {
            return Carbon::parse((string) $fila->ultimo_at);
        }

        return $lead->created_at ? Carbon::parse($lead->created_at) : AppTime::now();
    }

    /**
     * Pasa el lead a en_pausa y registra mensaje de sistema.
     *
     * @param Lead $lead
     *
     * @return void
     */
    protected function pause_lead(Lead $lead): void
    {
        $lead->status = 'en_pausa';
        $lead->requiere_seguimiento = false;
        $lead->tiene_sugerencia_pendiente = false;
        $lead->tiene_seguimiento_sin_ver = false;
        $lead->save();

        LeadMessage::create([
            'lead_id'          => $lead->id,
            'sender'           => 'sistema',
            'content'          => 'Lead pasado a En Pausa automáticamente por inactividad.',
            'status'           => 'enviado',
            'is_followup'      => false,
            /* Marcado como evento de estado para que no actualice last_message_at
               ni aparezca en el listado de notificaciones del panel. */
            'is_status_event'  => true,
            'requiere_verificacion' => false,
        ]);
    }

    /**
     * Arma los valores de las variables del body de la plantilla, en el orden en que Meta los
     * espera ({{1}}, {{2}}…).
     *
     * 🔴 SE ARMA DESDE LOS PLACEHOLDERS REALES DE LA PLANTILLA, NO A CIEGAS. No lo vuelvas a
     * reducir a `[$lead->contact_name]`: así estaba hasta el 27/8/2026 y rompía por los dos lados.
     *
     *   - Plantilla SIN `{{1}}`: se mandaba igual un parámetro, o sea que se armaba el componente
     *     `body` con un valor de más para una plantilla que no lo pide. Meta rechaza el envío.
     *   - Lead sin nombre: viajaba `''`. Para Meta un parámetro de texto vacío ES un parámetro que
     *     falta — `(#131008) Required parameter is missing`. 2.933 seguimientos perdidos sobre 159
     *     leads entre julio y agosto de 2026.
     *
     * El parseo de los `{{n}}` NO se reimplementa acá: lo hace el accessor `variables` de
     * {@see FollowupTemplate}, que es el único lugar donde se sabe qué significa cada placeholder
     * de cada plantilla (el `{{2}}` es la hora de la demo en los recordatorios y el motivo de la
     * demora en `cc_recuperacion_motivo`). Dos parseos separados se desincronizan solos.
     *
     * 🔴 Es PÚBLICO porque hay dos caminos de envío de plantillas de seguimiento, no uno:
     * `send_followup_via_template()` (seguimiento automático directo) y
     * {@see LeadSuggestionSendService::send_followup_suggestion_via_template()} (los seis estados
     * que pasan por supervisión de agendamiento, entre ellos `demo_agendada`, que tiene 6
     * plantillas activas). Ese segundo camino armaba las variables a mano y por eso el arreglo del
     * 27/8/2026 no lo cubría: seguía mandando `{{1}}` vacío. Que haya UNA sola definición de qué va
     * en cada placeholder es el punto entero de que este método esté acá y sea público.
     *
     * @param FollowupTemplate $template Plantilla a enviar.
     * @param Lead             $lead     Lead destinatario.
     *
     * @return array<int, string> Valores posicionales; array vacío si la plantilla no tiene {{n}}.
     */
    public function build_template_variables(FollowupTemplate $template, Lead $lead): array
    {
        $pares = $this->build_template_variable_pairs($template, $lead);

        $variables = [];
        foreach ($pares as $par) {
            $variables[] = $par['valor'];
        }

        return $variables;
    }

    /**
     * Pares `placeholder => valor` de la plantilla, en el orden en que Meta los espera.
     *
     * Existe como método aparte para que el envío y el texto que se guarda en el hilo salgan de la
     * MISMA lista. Si `render_template_body()` volviera a hacer su propio `str_replace('{{1}}')`,
     * una plantilla con `{{2}}` mostraría el placeholder crudo en la conversación mientras el lead
     * recibía el valor real: dos textos distintos para el mismo mensaje.
     *
     * @param FollowupTemplate $template Plantilla a enviar.
     * @param Lead             $lead     Lead destinatario.
     *
     * @return array<int, array{placeholder: string, valor: string}>
     */
    private function build_template_variable_pairs(FollowupTemplate $template, Lead $lead): array
    {
        /* Espejo local del texto aprobado en Meta. Puede estar vacío o desactualizado. */
        $body = trim((string) ($template->body_template ?? ''));

        /* Placeholders realmente presentes en body_template, ya parseados por el modelo. */
        $placeholders = $template->variables;
        if (! is_array($placeholders)) {
            $placeholders = [];
        }

        if ($body === '') {
            /*
             * 🔴 SIN BODY NO SE MANDA CERO VARIABLES. `body_template` es un espejo local que se
             * puede blanquear desde el panel (FollowupTemplateController::update_json permite
             * guardar null o string vacío, sin mirar `activa`), así que su ausencia NO es evidencia
             * de que la plantilla aprobada en Meta no tenga `{{1}}`. Si mandáramos el array vacío,
             * una plantilla activa con `{{1}}` recibiría cero parámetros y Meta contestaría el
             * mismo 131008 que vinimos a arreglar — y el guard de WhatsappSendService NO lo
             * atraparía, porque recorre el array y un array vacío nunca entra al loop: fallo mudo,
             * sin last_send_error, síntoma idéntico al bug original.
             *
             * Ante la duda se vuelve al comportamiento anterior —mandar el nombre—, que es la
             * convención del proyecto y está escrita en el propio accessor del modelo: «{{1}} es
             * siempre el nombre del contacto en todas las plantillas de ComercioCity». Nunca vacío.
             */
            return [[
                'placeholder' => '{{1}}',
                'valor'       => $this->resolve_contact_name_variable($lead),
            ]];
        }

        if (count($placeholders) === 0) {
            /* Body cargado y sin ningún {{n}}: acá sí sabemos que no lleva variables, así que va el
               array vacío para que send_template() no arme el componente `body` de más. */
            return [];
        }

        $pares = [];
        foreach ($placeholders as $placeholder) {
            $nombre = isset($placeholder['placeholder']) ? (string) $placeholder['placeholder'] : '';

            if ($nombre === '{{1}}') {
                $pares[] = ['placeholder' => $nombre, 'valor' => $this->resolve_contact_name_variable($lead)];
                continue;
            }

            /* Cualquier otro {{n}} sale del campo del lead que declara el accessor. Si no hay campo
               declarado, o el lead lo tiene vacío, el valor queda vacío A PROPÓSITO: el guard de
               WhatsappSendService::send_template() corta antes de salir a la red y deja dicho en
               last_send_error qué placeholder faltó. Es preferible un seguimiento que no sale y
               queda registrado como fallido, a uno que sale con un hueco adentro. */
            $campo = isset($placeholder['field']) ? (string) $placeholder['field'] : '';
            $pares[] = [
                'placeholder' => $nombre,
                'valor'       => $campo !== '' ? trim((string) ($lead->{$campo} ?? '')) : '',
            ];
        }

        return $pares;
    }

    /**
     * Valor de `{{1}}` (nombre del contacto), con el reemplazo genérico si el lead no tiene uno
     * utilizable.
     *
     * 🔴 `trim()` y no `??`: el lead puede tener `contact_name = ''` o `'   '` en base, y `??` solo
     * atrapa null. Es exactamente el agujero que dejó pasar el string vacío hasta Meta.
     *
     * Público y en un método propio para que sea la ÚNICA definición de qué va en `{{1}}` cuando no
     * hay nombre. La usan el envío automático, el envío tras supervisión de agendamiento
     * ({@see LeadSuggestionSendService}) y el texto que se guarda en el hilo: si cada uno lo
     * resolviera por su cuenta, la conversación mostraría un texto distinto del que recibió el lead
     * y el arreglo valdría para un camino y no para el otro.
     *
     * 🔴 Usa `contact_first_name` (primer nombre, sin apellido) y no `contact_name` desde el
     * 8/9/2026 (decisión de Lucas): saludar con el nombre completo quedaba muy poco personalizado
     * ("Hola Guillermo González"). `Lead::getContactFirstNameAttribute()` refleja la misma
     * nulabilidad que `contact_name`, así que el `trim()` de acá sigue cubriendo el mismo agujero
     * de siempre (string vacío o de espacios, que `??` no atrapa) sin reabrir el 131008.
     *
     * @param Lead $lead Lead destinatario.
     *
     * @return string Nombre del contacto, o {@see self::NOMBRE_GENERICO}.
     */
    public function resolve_contact_name_variable(Lead $lead): string
    {
        $contact_name = trim((string) ($lead->contact_first_name ?? ''));

        return $contact_name !== '' ? $contact_name : self::NOMBRE_GENERICO;
    }

    /**
     * Devuelve el texto del mensaje a mostrar en la conversación del lead.
     *
     * Si la plantilla tiene `body_template` cargado, reemplaza {{1}} con el nombre
     * del contacto (o con {@see self::NOMBRE_GENERICO} si no hay uno utilizable, igual que el
     * envío) y devuelve el texto real enviado al lead.
     * Si no tiene body_template (ej: estados gestionados por el closer), usa el
     * placeholder clásico para mantener trazabilidad del nombre de plantilla.
     *
     * @param FollowupTemplate $template  Plantilla usada para el envío.
     * @param Lead             $lead      Lead destinatario del mensaje.
     *
     * @return string Texto a registrar en LeadMessage::content.
     */
    public function render_template_body(FollowupTemplate $template, Lead $lead): string
    {
        /* Texto literal de la plantilla (puede ser null si no fue cargado). */
        $body = trim((string) ($template->body_template ?? ''));

        if ($body === '') {
            /* Sin body_template: usar placeholder para no perder trazabilidad del nombre de plantilla. */
            return "[Seguimiento automático — plantilla: {$template->template_name}]";
        }

        /*
         * 🔴 El hilo se arma desde la MISMA lista de placeholders y los MISMOS valores que se le
         * mandan a Meta. No lo reduzcas de vuelta a `str_replace('{{1}}', ...)`:
         *
         *   - con el nombre crudo del lead, un lead sin nombre producía `Hola !` en el hilo
         *     mientras el envío mandaba `''` — la conversación mostraba un texto que nadie recibió;
         *   - sustituyendo solo `{{1}}`, una plantilla con `{{2}}` deja el `{{2}}` literal a la
         *     vista del setter mientras el lead recibe el valor real.
         *
         * Mientras el texto salga de esta lista, los dos no pueden divergir por construcción.
         */
        foreach ($this->build_template_variable_pairs($template, $lead) as $par) {
            $body = str_replace($par['placeholder'], $par['valor'], $body);
        }

        return $body;
    }
}

