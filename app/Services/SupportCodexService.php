<?php

namespace App\Services;

use App\Events\SupportMessageReceived;
use App\Events\SupportTicketUpdated;
use App\Models\AgentImplementation;
use App\Models\AgentImplementationEvent;
use App\Models\ClientUpgradeMark;
use App\Models\Implementation;
use App\Models\ImplementationStage;
use App\Models\SupportCodexCase;
use App\Models\SupportCodexMission;
use App\Models\SupportCodexMissionFixEvidence;
use App\Models\SupportCodexMissionProgress;
use App\Models\SupportCodexScheduledUpgrade;
use App\Models\SupportCodexUpgradeAgreement;
use App\Models\SupportCodexOperation;
use App\Models\SupportFeatureDispatchAudit;
use App\Models\SupportMessage;
use App\Models\SupportMessageAttachment;
use App\Models\SupportTicket;
use App\Services\Local\EscenaService;
use App\Services\Prueba\PruebaContextoSoporteService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Reservas y envíos del asistente técnico. La base, y no el worker local, decide qué sale. */
class SupportCodexService
{
    const LEASE_MINUTES = 15;

    /**
     * Motivos de atención que NO son un entrante del cliente: si Martín los revisa y no tiene nada para hacer,
     * `no_reply` deja el ticket quieto (misión martin-vacios-verificacion, ticket 165).
     */
    const QUIET_REASONS = ['mission_completed', 'upgrade_reconfirmation', 'mission_delivery_verification', 'mission_progress', 'fix_ready_for_upgrade', 'follow_up'];

    /**
     * Tope del silencio de un turno vacío sobre un motivo no entrante: pasadas estas horas el motivo vuelve a
     * ofrecerse aunque la huella no haya cambiado, así que ningún ticket queda mudo para siempre.
     */
    const QUIET_HOURS = 12;

    /**
     * En cuántos mensajes puede salir partida, como mucho, una respuesta de Martín (misión
     * `tono-humano-martin`, 13/11/2026: uno por párrafo, de 1 a 5). El separador es una línea con solo
     * `---`, el mismo del agente de leads. Lo que sobra se pega a la última parte.
     */
    const MAX_PARTES_RESPUESTA = 5;

    /** Motivo del 422 `tour_path_invalid` (ronda 4, 14/11/2026): el helper lo muestra tal cual para corregir el pedido. */
    const TOUR_PATH_INVALIDO = 'El camino del recorrido (tour_path) va en un solo renglón, de 1 a 300 caracteres, sin caracteres de control. Si el destino no tiene un camino de menús, no lo mandes.';

    private const CONFIRMATION_REVIEW_REASON = 'El cierre fue rechazado porque el mensaje no confirma el resultado. Revisar sin volver a pedir confirmación.';

    /**
     * Cuántos tickets ANTERIORES del cliente viajan en `previous_tickets` y en `history` (misión
     * `hitos-de-implementacion-por-soporte`, 26/10/2026). Cinco alcanzan para saber dónde quedó una
     * implementación o un problema recurrente sin cargarle a Martín el archivo entero del cliente.
     */
    const TICKETS_ANTERIORES = 5;

    /** Cuántos mensajes reales (los últimos) de cada ticket anterior devuelve `history`. */
    const MENSAJES_POR_TICKET_ANTERIOR = 30;

    /** Cuántos mensajes reales (los últimos) devuelve `history?ticket_id=N` del ticket puntual (misión `ficha-del-cliente`). */
    const MENSAJES_DEL_TICKET_PUNTUAL = 60;

    /** `tipo` de `implementation-note` por defecto: la implementación del SISTEMA (el comportamiento de siempre). */
    const NOTE_TYPE_SISTEMA = 'sistema';

    /** `tipo` de `implementation-note` para la implementación de Agentes de IA (misión `implementacion-agentes-ia`). */
    const NOTE_TYPE_AGENTES = 'agentes';

    /**
     * Tickets que el monitor tiene que atender ahora.
     *
     * @param bool $supports_upgrade_agreement     El monitor conoce los acuerdos de actualización (flag viejo).
     * @param bool $supports_mission_progress      El monitor conoce los avances de misión.
     * @param bool $supports_delivery_verification El monitor verifica entregas sin acuerdo (contrato C2, 25/11/2026).
     *
     * @return array<string, mixed>
     */
    public function pending(bool $supports_upgrade_agreement = false, bool $supports_mission_progress = false, bool $supports_delivery_verification = false): array
    {
        $settings = SupportCodexSettings::to_array();
        $items = [];
        if ($settings['enabled'] && $settings['activated_at'] !== null) {
            $activado = $settings['activated_at'];
            $tickets = SupportTicket::where('status', 'open')->paraCodex()
                ->where(function ($candidatos) use ($activado) {
                    $candidatos->where('last_client_message_at', '>=', $activado)
                        ->orWhere(function ($erp) use ($activado) {
                            $erp->where('source', 'erp')->whereNull('last_client_message_at')
                                ->whereHas('messages', function ($entrantes) use ($activado) {
                                    SupportCodexSettings::entrantes_desde_el_corte($entrantes, $activado);
                                });
                        });
                })
                ->with('client', 'client_employee')->orderBy('last_client_message_at')->get();
            foreach ($tickets as $ticket) {
                if (! SupportCodexSettings::manages($ticket)) {
                    continue;
                }
                $this->invalidate_stale_approval($ticket);
                $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
                if ($case !== null && $case->lease_expires_at !== null && $case->lease_expires_at->isFuture()) {
                    continue;
                }
                $reason = $this->pending_reason($ticket, $case, $supports_upgrade_agreement, $supports_mission_progress, $supports_delivery_verification);
                if ($reason === null) {
                    continue;
                }
                $last = $this->last_real_message($ticket->id);
                $items[] = [
                    'id' => (int) $ticket->id,
                    'client_id' => (int) $ticket->client_id,
                    'canal' => $ticket->source === 'erp' ? 'sistema' : 'whatsapp',
                    'client_name' => $ticket->client ? $ticket->client->resolve_display_name() : 'Cliente',
                    'contact_name' => $ticket->es_erp_sin_identidad_verificada() ? null : $ticket->resolve_contact_display_name(),
                    'expected_message_id' => (int) $last->id,
                    'thread_id' => $case ? $case->thread_id : null,
                    'reason' => $reason,
                    'state' => $case ? $case->state : 'ready',
                    // Negocio en prueba gratuita (misión prueba-martin-importacion, 3/11/2026): el monitor
                    // solo revisa los adjuntos PDF de estos tickets para abrir la tarea de importación.
                    'prueba' => app(PruebaDelClienteService::class)->es_cliente_en_prueba($ticket->client),
                ];
                if (count($items) >= 50) {
                    break;
                }
            }
        }
        return array_merge($settings, ['tickets' => $items, 'server_time' => now()->toIso8601String()]);
    }

    public function claim(int $id, array $input): array
    {
        /* El video 04 de la prueba va ANTES y AFUERA de la transacción de la toma: un rollback posterior (un
         * error armando el contexto) no puede borrar el registro de un WhatsApp que ya salió. */
        if (empty($input['lease_token'])) {
            $previo = SupportTicket::find($id);
            if ($previo !== null && $previo->status === 'open' && $previo->source === 'whatsapp'
                && $previo->client_employee_id === null && SupportCodexSettings::manages($previo)) {
                $this->entregar_video_de_prueba_antes_de_martin($previo);
            }
        }

        return DB::transaction(function () use ($id, $input) {
            $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
            $this->assert_managed($ticket);
            $case = SupportCodexCase::firstOrCreate(['support_ticket_id' => $id]);
            $case = SupportCodexCase::where('id', $case->id)->lockForUpdate()->first();
            $token = $input['lease_token'] ?? null;
            $renewing = $token !== null && $case->worker_id === $input['worker_id']
                && $case->lease_hash !== null && hash_equals($case->lease_hash, hash('sha256', $token));
            if ($renewing && ! empty($input['execution_id']) && $case->dispatch_execution_id !== null
                && $case->dispatch_execution_id !== $input['execution_id']) {
                $this->fail(409, 'operation_conflict', 'La renovación pertenece a otra ejecución.');
            }
            /* Rotación del hilo (misión cruzada ficha-del-cliente, 11/11/2026): el monitor abre una conversación nueva
             * cuando la vieja pasa los ~380.000 tokens. Solo con la reserva VIGENTE de esta misma ejecución (mismo
             * token y worker, y el execution_id que quedó en el caso al tomarlo); sin el flag, bind_thread() sigue
             * rechazando otro hilo con 409 thread_conflict. */
            $rotate_thread = ! empty($input['rotate_thread']);
            if ($rotate_thread) {
                if (! $renewing || $case->lease_expires_at === null || ! $case->lease_expires_at->isFuture()) {
                    $this->fail(423, 'invalid_lease', 'Rotar el hilo exige la reserva vigente de esta misma atención.');
                }
                if (empty($input['execution_id']) || $case->dispatch_execution_id === null
                    || $case->dispatch_execution_id !== $input['execution_id']) {
                    $this->fail(409, 'operation_conflict', 'La rotación del hilo pertenece a otra ejecución.');
                }
                if (empty($input['thread_id'])) {
                    $this->fail(422, 'thread_required', 'Para rotar el hilo hace falta el thread_id de la conversación nueva.');
                }
            }
            if (! $renewing && $case->lease_expires_at !== null && $case->lease_expires_at->isFuture()) {
                $this->fail(423, 'lease_busy', 'Otro proceso está atendiendo este ticket.');
            }
            $recover_dispatch = ! empty($input['dispatch_recovery']);
            if ($recover_dispatch) {
                if ($case->state !== 'manual_review'
                    || $case->review_reason !== 'Disparo de conversación sin confirmar; conciliar en Codex'
                    || (int) $case->expected_message_id !== (int) $input['expected_message_id']
                    || ($case->dispatch_execution_id !== null && $case->dispatch_execution_id !== ($input['execution_id'] ?? null))
                    || $this->has_unfinished_operation($id)) {
                    $this->fail(409, 'not_pending', 'La recuperación no corresponde a una apertura de chat sin confirmar.');
                }
                $case->state = trim((string) $case->mission) !== '' ? 'mission_pending' : 'ready';
                $case->review_reason = null;
            }
            $reason = $this->pending_reason($ticket, $case, ! empty($input['supports_upgrade_agreement']), ! empty($input['supports_mission_progress']),
                ! empty($input['supports_delivery_verification']));
            if ($reason === null) {
                $this->fail(409, 'not_pending', 'El ticket ya fue atendido o necesita revisión humana.');
            }
            if (isset($input['expected_progress_hash'])) {
                $progress = SupportCodexMissionProgress::current_for($ticket, $this->attention_mission_case($ticket, $case));
                if ($reason !== 'mission_progress' || $progress === null
                    || ! hash_equals($progress->progress_hash, (string) $input['expected_progress_hash'])) {
                    $this->fail(409, 'mission_progress_changed', 'El avance pendiente cambió antes de tomarlo.');
                }
            }
            $last = $this->last_real_message($id);
            if ($last === null || (int) $last->id !== (int) $input['expected_message_id']) {
                $this->fail(409, 'stale_message', 'La conversación cambió; volvé a leerla.');
            }
            $cortesia_de_prueba = ! $renewing && ! $recover_dispatch && $reason === 'inbound'
                && ! empty($input['supports_trial_import_quiet']) && $this->es_cortesia_aislada($case, $last);
            $token = $renewing ? $token : Str::random(64);
            if ($case->state === 'manual_review') {
                // Una revisión pedida por el propio agente admite información nueva. Tomar el
                // turno no la resuelve: su marcador y el aviso a Lucas se conservan hasta cerrar.
                $human_reply_pause = $this->is_human_reply_pause($case);
                // El rojo que puso el propio sistema (turnos vacíos, cierre rechazado viejo) no es algo que Lucas
                // tenga que destrabar (pedido de Lucas, 25/11/2026): al tomar el entrante nuevo se apaga.
                if ($this->is_automatic_review($case)) {
                    $case->review_reason = null;
                    $case->review_requested_message_id = null;
                    $ticket->support_attention_enabled = false;
                    $ticket->save();
                }
                $case->state = trim((string) $case->mission) !== '' ? 'mission_pending' : 'ready';
                if ($human_reply_pause) {
                    $case->review_reason = null;
                }
                $case->confirmation_due_at = null;
            }
            if ($recover_dispatch) {
                $ticket->support_attention_enabled = false;
                $ticket->save();
            }
            if (! empty($input['execution_id'])) {
                $case->dispatch_execution_id = $input['execution_id'];
            }
            $case->worker_id = $input['worker_id'];
            $case->lease_hash = hash('sha256', $token);
            $case->lease_expires_at = now()->addMinutes(self::LEASE_MINUTES);
            $case->expected_message_id = (int) $last->id;
            if (! empty($input['thread_id'])) {
                if ($rotate_thread) {
                    $this->rotate_thread($case, $input['thread_id']);
                } else {
                    $this->bind_thread($case, $input['thread_id']);
                }
            }
            $case->save();
            // Invalida borradores ya encolados del proveedor anterior.
            app(SupportAiSuggestionDraftService::class)->clear_ticket_pending_state($ticket);
            $context = $this->context($ticket, $case);
            if ($cortesia_de_prueba && ($context['importaciones_prueba_en_proceso'] === true
                || $context['importaciones_soporte_en_proceso'] === true)) {
                // El aviso de Empresa lleva la aclaración. Consumir sólo este agradecimiento evita
                // que un turno conversacional vuelva a preguntar o cierre la importación.
                $case->handled_message_id = (int) $last->id;
                $case->lease_hash = null;
                $case->lease_expires_at = null;
                $case->save();
                return ['trial_import_quiet' => true];
            }
            return [
                'lease_token' => $token,
                'lease_expires_at' => $case->lease_expires_at->toIso8601String(),
                'ticket' => $context,
            ];
        });
    }

    /**
     * El video 04 de la prueba gratuita, ANTES de entregarle el ticket a Martín (misión
     * prueba-ayuda-unificada-en-soporte, 10/11/2026). Lo normal es que ya lo haya mandado el webhook al recibir el
     * entrante; esto cubre la carrera en que Martín toma el ticket en el medio. Así el mensaje ya está en el
     * historial y `prueba.videos[04].entregado_at` en el contexto que se devuelve, y Martín no lo repite.
     *
     * Si otro proceso lo está mandando justo ahora, la toma se rechaza con `lease_busy` (Martín reintenta): sin
     * eso Martín leería un contexto sin el video y podría mandarlo él también. Cualquier otro resultado (ventana
     * cerrada, sin video configurado, ya entregado) sigue de largo, y un error nunca frena la toma.
     *
     * @param SupportTicket $ticket
     *
     * @return void
     */
    private function entregar_video_de_prueba_antes_de_martin(SupportTicket $ticket): void
    {
        $ticket->loadMissing('client');
        if ($ticket->client === null || ! app(PruebaDelClienteService::class)->es_cliente_en_prueba($ticket->client)) {
            return;
        }

        try {
            $resultado = app(\App\Services\Prueba\PruebaVideoSoporteService::class)->entregar_bienvenida($ticket->client, (int) $ticket->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::channel('daily')->warning('SupportCodex: no se pudo mandar el video de bienvenida de la prueba antes de la toma.', [
                'ticket_id' => (int) $ticket->id,
                'error'     => $e->getMessage(),
            ]);

            return;
        }

        if ($resultado['estado'] === 'en_curso') {
            $this->fail(423, 'lease_busy', 'Se está mandando el video de bienvenida de la prueba; volvé a intentar.');
        }
    }

    private function es_cortesia_aislada(SupportCodexCase $case, SupportMessage $last): bool
    {
        if ($case->state !== 'ready' || $case->last_reply_id === null || $case->handled_message_id === null || $last->kind !== 'text'
            || $last->reply_to_message_id !== null) {
            return false;
        }
        $body = Str::ascii(mb_strtolower((string) $last->body));
        if (! preg_match('/^(?:(?:ah|ok|oka|dale|listo|perfecto|buenisimo|genial|barbaro)[,.!\s]+)*(?:(?:muchas|muchisimas|mil)\s+)?gracias[,.!\s]*$/D', $body)
            || $last->attachments()->exists()) {
            return false;
        }

        // El agradecimiento tiene que seguir al recibo del Excel. Si hubo otro entrante,
        // como «Es costo» y enseguida «Gracias», Martín tiene que leer los dos.
        $adjuntos = SupportMessageAttachment::where('support_message_id', $case->handled_message_id)
            ->whereHas('message', function ($mensaje) use ($last) {
                $mensaje->where('support_ticket_id', $last->support_ticket_id)->where('sender_type', 'user');
            })->get(['mime', 'path']);
        return $adjuntos->contains(function (SupportMessageAttachment $adjunto) {
            return isset(PruebaImportacionService::EXCEL[PruebaImportacionService::extension_del_adjunto($adjunto)]);
        }) && ! SupportMessage::where('support_ticket_id', $last->support_ticket_id)->where('sender_type', 'user')
            ->where('id', '>', $case->handled_message_id)->where('id', '<', $last->id)->exists();
    }

    /**
     * Si el ticket es de un cliente marcado como ENSAYO (`clients.es_ensayo`).
     *
     * @param SupportTicket $ticket Ticket con la relación `client` cargada o cargable.
     * @return bool true solo si el cliente existe y está marcado; un ticket sin cliente no es de ensayo.
     */
    private function es_cliente_de_ensayo(SupportTicket $ticket): bool
    {
        return $ticket->client !== null && (bool) $ticket->client->es_ensayo;
    }

    public function context(SupportTicket $ticket, SupportCodexCase $case = null, ?int $mission_id = null): array
    {
        $ticket->loadMissing('client', 'client_employee');
        $case = $case ?: SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        if ($case !== null && $mission_id !== null) {
            $selected = SupportCodexMission::where('support_ticket_id', $ticket->id)->findOrFail($mission_id);
            $case = $selected->project($case);
        }
        if ($mission_id === null) { $case = $this->attention_mission_case($ticket, $case); }
        $all_missions = SupportCodexMission::where('support_ticket_id', $ticket->id)->orderBy('id')->get();
        $mission_counts = ['bug' => ['total' => 0, 'completed' => 0], 'funcionalidad' => ['total' => 0, 'completed' => 0]];
        foreach ($all_missions as $item) { ++$mission_counts[$item->mission_type]['total']; if ($item->completed_at !== null) { ++$mission_counts[$item->mission_type]['completed']; } }
        $messages = SupportMessage::where('support_ticket_id', $ticket->id);
        SupportMessage::apply_mensaje_real_conditions($messages, 'support_messages');
        $messages = $messages->with('attachments')->orderByDesc('id')->limit(100)->get()->reverse()->values();
        $last = $messages->last();
        $messages = $messages->filter(function (SupportMessage $mensaje) use ($ticket) {
            return $ticket->mensaje_confiable_para_codex($mensaje);
        })->values();
        if ($last !== null && $last->is_trial_import_notice) {
            $last = $this->last_real_message($ticket->id);
        }
        $fix_evidence = SupportCodexMissionFixEvidence::current_for($ticket, $case);
        $importador = app(PruebaImportacionService::class);
        $importaciones = $importador->estado_en_ticket($ticket);
        $soporte_activo = $importador->puerta_activo($ticket) === null;
        $remitentes_verificados = $soporte_activo ? $importador->entrantes_del_dueno($ticket, $messages) : [];
        $robotito_disponible = SupportTourService::entrante_admite_robotito($ticket, $last);
        $capacidades_de_prueba = $importador->capacidades_de_prueba($ticket);
        // Ronda 8 (§0.3): lo nuevo de la prueba vale solo con la automatización de la prueba de ESTE ticket y si el
        // sistema del negocio lo anunció en `capacidades_prueba`. Un sistema anterior no manda la clave: todo en false.
        $anunciadas_en_la_prueba = app(PruebaDelClienteService::class)->es_cliente_en_prueba($ticket->client)
            && $capacidades_de_prueba['prueba_import_resolver'] ? ($importaciones['capacidades_prueba'] ?? []) : [];
        return [
            'id' => (int) $ticket->id,
            'status' => $ticket->status,
            'name' => $ticket->es_erp_sin_identidad_verificada() ? null : $ticket->name,
            // Quién puso el título (misión ficha-del-cliente): null | martin | sistema (Martín lo puede reemplazar) | lucas | cliente.
            'name_source' => $ticket->es_erp_sin_identidad_verificada() ? null : $ticket->name_source,
            'source' => $ticket->source,
            'canal' => $ticket->source === 'erp' ? 'sistema' : 'whatsapp',
            'client' => [
                'id' => (int) $ticket->client_id,
                'name' => $ticket->client ? $ticket->client->resolve_display_name() : 'Cliente',
                'api_url' => $ticket->client ? $ticket->client->api_url : null,
                // El programa local de Martín ubica la bitácora de la implementación por slug cuando no hay estado.json.
                'slug' => $ticket->client ? $ticket->client->slug : null,
                // `prueba` si el negocio está en prueba gratuita (misión prueba-martin-importacion, 3/11/2026); si no, null.
                'estado' => app(PruebaDelClienteService::class)->es_cliente_en_prueba($ticket->client) ? (string) $ticket->client->estado : null,
                // Cliente de ENSAYO (`clients.es_ensayo`): un negocio de prueba que maneja una sesión haciendo de
                // cliente. Misión ensayo-sin-mision-automatica (12/11/2026): sus misiones no arrancan solas.
                'es_ensayo' => $this->es_cliente_de_ensayo($ticket),
            ],
            'contact_name' => $ticket->es_erp_sin_identidad_verificada() ? null : $ticket->resolve_contact_display_name(),
            'contact_role' => $ticket->es_contacto_empleado() ? 'employee' : 'owner',
            'client_employee_id' => $ticket->client_employee_id ? (int) $ticket->client_employee_id : null,
            'can_query_system' => $ticket->contacto_puede_consultar(),
            'state' => $case ? $case->state : 'ready',
            'thread_id' => $case ? $case->thread_id : null,
            'mission_id' => $case === null ? null : optional(SupportCodexMission::where('support_ticket_id', $ticket->id)->where('mission_hash', hash('sha256', (string) $case->mission))->first())->id,
            'mission' => $case ? $case->mission : null,
            'mission_lifecycle' => $case ? $case->mission_lifecycle() : null,
            'missions' => $all_missions->map(function ($item) { return $item->summary(true); })->all(),
            'mission_counts' => $mission_counts,
            'mission_delivery' => app(SupportMissionDeliveryService::class)->context($case === null ? null : SupportCodexMission::where('support_ticket_id', $ticket->id)->where('mission_hash', hash('sha256', (string) $case->mission))->first()),
            'upgrade_reconfirmation' => app(SupportUpgradeReconfirmationService::class)->context((int) $ticket->id),
            // Elegibilidad para que el monitor abra una misión. Un cliente de ensayo ya tiene una sesión
            // corrigiendo lo que encuentra: la misión queda escrita para que esa sesión la lea. El inicio
            // manual de Lucas y el comportamiento de los monitores anteriores siguen vigentes.
            'mission_autostart' => ! $this->es_cliente_de_ensayo($ticket),
            'mission_autostart_reason' => $this->es_cliente_de_ensayo($ticket) ? 'cliente_de_ensayo' : null,
            'mission_fix_evidence' => $fix_evidence === null ? null : $fix_evidence->payload,
            'mission_progress' => $this->mission_progress_context($ticket, $case, $fix_evidence !== null),
            'upgrade_agreement' => app(SupportCodexUpgradeAgreementService::class)->context($fix_evidence),
            'review_reason' => $case ? $case->review_reason : null,
            'reason' => $this->pending_reason($ticket, $case, true, true, true),
            // Carril «no necesita respuesta» (contrato C1): el último entrante que Martín dio por atendido sin responder.
            'no_reply' => $case === null || $case->no_reply_message_id === null ? null
                : ['message_id' => (int) $case->no_reply_message_id, 'reason' => (string) $case->no_reply_reason],
            // El helper debe verificar esta capacidad ANTES de pedir el modo nuevo: un admin
            // anterior ignoraría el campo y ejecutaría el resume que consume la consulta.
            // Coordinación de horarios (contrato C4, 25/11/2026): apagada por configuración, sus capacidades salen en false.
            'capabilities' => ['feature_autostart' => true, 'feature_handoff_independent' => true, 'mission_owner_notice' => true, 'multiple_missions' => true, 'upgrade_confirmation_message' => true, 'upgrade_reconfirmation' => SupportUpgradeCoordination::enabled(), 'overnight_upgrade' => SupportUpgradeCoordination::enabled(), 'mission_started_notice' => true, 'coordinated_maintenance' => SupportMaintenancePolicy::available() && SupportUpgradeCoordination::enabled(), 'support_store_upgrade' => SupportMaintenancePolicy::available(), 'mission_progress' => true, 'continue_pending' => true, 'mission_started' => true, 'feature_handoff_closure' => true, 'human_review_action' => true, 'migration_blocked_handoff' => true, 'whatsapp_catalog_import' => true, 'human_approval' => true, 'recover_dispatch' => true, 'natural_thanks_closure' => true, 'outbound_attachments' => true, 'upgrade_window' => SupportUpgradeCoordination::enabled(), 'mission_fix_evidence' => true, 'upgrade_agreement' => SupportUpgradeCoordination::enabled(), 'scheduled_upgrade' => SupportScheduledUpgradeService::enabled(), 'verification_fallback' => SupportScheduledUpgradeService::enabled(), 'prueba_import' => $capacidades_de_prueba['prueba_import'], 'prueba_import_resolver' => $capacidades_de_prueba['prueba_import_resolver'],
                'soporte_import' => $soporte_activo, 'soporte_import_resolver' => $soporte_activo,
                'soporte_import_stock_existente' => $soporte_activo,
                // Misión cruzada importaciones-de-martin (11/11/2026): la planilla derivada del PDF del dueño, el Excel
                // de clientes y proveedores con código y deshacer, y las imágenes de la web del proveedor con el
                // permiso delegado de la tarea. La versión de la instancia se confirma con su 404 (version_vieja).
                'soporte_import_pdf' => $soporte_activo, 'soporte_import_clientes' => $soporte_activo,
                'soporte_import_web' => $soporte_activo,
                // Ronda 8: clientes y proveedores se cargan solos en la prueba; la ganancia viaja al lanzar artículos.
                'lead_context' => true, // E1 del tablero de Juan: el contexto trae `lead_del_cliente`.
                'implementacion_gate' => true, // E2: el contexto trae `implementacion_contratada` y la importación tiene compuerta.
                'prueba_import_clientes' => in_array(PruebaImportacionService::CAPACIDAD_CONTACTOS, $anunciadas_en_la_prueba, true),
                'prueba_import_margen' => in_array(PruebaImportacionService::CAPACIDAD_MARGEN_PREVIO, $anunciadas_en_la_prueba, true),
                'support_tour_consent' => true, 'support_dynamic_tour' => $robotito_disponible
                    && SupportTourService::version_habilita_oferta($ticket) === true,
                // Ronda 4 (14/11/2026): la invitación (`tour_requested`) admite `tour_path`, el camino que usa
                // tour/prepare cuando llega sin `path`. Un helper que no lo conoce no lo manda y nada cambia.
                'support_tour_path' => true,
                'support_tour_offer' => SupportTourService::entrante_admite_oferta($ticket, $last),
                // Claim con rotate_thread + thread_id nuevo (misión cruzada ficha-del-cliente, 11/11/2026).
                'thread_rotation' => true,
                // POST .../no-reply: un entrante que no necesita respuesta (misión martin-descripcion-y-actualizaciones).
                'no_reply' => true,
                // reply admite `review_resolved: true` (contrato C3): apaga el rojo de una revisión pedida por el agente.
                'agent_review_resolution' => true,
                'upgrade_coordination' => SupportUpgradeCoordination::enabled(),
                // El monitor exige descripción (titular con resumen) antes de cada respuesta de Martín.
                'ticket_description_every_reply' => true,
                // mission-delivery-verified sin schedule_id para lo instalado por la actualización (contrato C5).
                'delivery_without_schedule' => true],
            'requires_verification' => (bool) $ticket->requiere_verificacion_mensajes,
            'expected_message_id' => $last ? (int) $last->id : null,
            'robotito_available' => $robotito_disponible,
            // Por qué no salió el tour/prepare del ÚLTIMO mensaje de la persona ({code, reason, expected_message_id, at}),
            // o null: el fallo de un mensaje anterior ya no describe este turno.
            'last_tour_failure' => SupportDynamicTourService::ultimo_fallo((int) $ticket->id, $last !== null && $last->sender_type === 'user' ? (int) $last->id : null),
            'accepted_tour' => $last && ! $ticket->requiere_verificacion_mensajes
                ? app(SupportTourService::class)->guion_aceptado($ticket, $last) : null,
            'accepted_tour_request' => $last && ! $ticket->requiere_verificacion_mensajes
                && app(SupportTourService::class)->solicitud_aceptada($ticket, $last) !== null,
            'window' => $ticket->source === 'erp'
                ? ['open' => null, 'last_inbound_at' => null, 'expires_at' => null, 'origin' => null]
                : app(WhatsappSessionWindowService::class)->window_state((string) $ticket->whatsapp_phone),
            'client_context' => app(SupportClientContextService::class)->bloque_para_el_prompt($ticket),
            /* La prueba gratuita del cliente (misión prueba-alta-instancia, 3/11/2026): estado, vencimiento, días
             * restantes y los hitos `prueba.*` recibidos por C2. Solo datos; el protocolo de Martín para un negocio en
             * prueba lo escribe M4. null = el cliente no es una prueba. M4 (prueba-martin-importacion) le suma sus
             * claves (día actual, próximo paso, hitos en vivo por C3, bienvenida) por
             * `PruebaContextoSoporteService::extender()`, registrada en `SupportPruebaContextService::registrar()`. */
            'prueba' => app(PruebaContextoSoporteService::class)->bloque_para_el_cliente($ticket->client),
            'lead_del_cliente' => app(LeadContextoParaSoporteService::class)->bloque($ticket->client),
            'implementacion_contratada' => app(ImplementacionContratadaService::class)->bloque_para_soporte($ticket->client),
            'importaciones_prueba_pendientes' => $soporte_activo ? [] : $importaciones['pendientes'],
            'importaciones_prueba_en_proceso' => $soporte_activo ? false : $importaciones['en_proceso'],
            'importaciones_soporte_pendientes' => $soporte_activo ? $importaciones['pendientes'] : [],
            'importaciones_soporte_en_proceso' => $soporte_activo ? $importaciones['en_proceso'] : false,
            // Las corridas de clientes o proveedores abiertas del ticket (misión importaciones-de-martin, 11/11/2026):
            // [{corrida_id, modelo, estado, revision, codigo_requerido}]; vacía con una instancia anterior. Ronda 8: también
            // en la prueba (las de `modo_prueba`), solo si el sistema anunció `contactos` en `capacidades_prueba`.
            'importaciones_de_contactos' => $importaciones['importaciones_de_contactos'] ?? [],
            /* La implementación del sistema y de la tienda (abierta, o cerrada hace ≤ 30 días), para que
             * Martín siga la conversación de la implementación donde la dejó Lucas. null = no tiene. */
            'implementation' => app(SupportImplementationContextService::class)->bloque_para_el_ticket($ticket),
            /* El seguimiento proactivo de la implementación del cliente (misión cruzada seguimiento-de-implementaciones,
             * 11/11/2026): estado, próximo, pausa, sin respuesta e hitos de uso, sin eventos. null = no tiene. Nunca lanza. */
            'seguimiento_implementacion' => app(\App\Services\ImplementationFollowups\ImplementationFollowupService::class)->bloque_para_el_ticket($ticket),
            /* Los tickets anteriores del cliente, resumidos (hasta 5, sin el actual; de un empleado, solo los
             * suyos), para que Martín sepa que existen y los pida con GET .../history si le hacen falta. */
            'previous_tickets' => $this->previous_tickets($ticket),
            /* Misión cruzada ficha-del-cliente (11/11/2026). El resumen del ticket que escribe Martín con
             * POST .../title (el título es `name`); la ficha del cliente (la memoria del equipo con este cliente:
             * entradas vigentes + ficha_operativa, viaja aunque el contacto sea un empleado) y el índice de TODOS
             * los tickets del cliente visibles para el contacto, con el actual marcado. Las dos nunca lanzan. */
            'summary' => $ticket->es_erp_sin_identidad_verificada() ? null : $ticket->summary,
            'ficha_cliente' => app(\App\Services\ClientMemory\ClientSupportMemoryService::class)->bloque_para_el_ticket($ticket),
            'indice_tickets' => app(\App\Services\ClientMemory\ClientSupportMemoryService::class)->indice_de_tickets($ticket),
            'messages' => $messages->map(function ($message) use ($ticket, $remitentes_verificados) {
                return [
                    'id' => (int) $message->id,
                    'sender_type' => $message->sender_type,
                    'remitente_dueno_verificado' => isset($remitentes_verificados[(int) $message->id]),
                    'body' => $this->cuerpo_para_el_monitor($message),
                    'kind' => $message->kind,
                    'is_trial_import_notice' => (bool) $message->is_trial_import_notice,
                    'reply_to_message_id' => $message->reply_to_message_id === null ? null : (int) $message->reply_to_message_id,
                    'created_at' => $message->created_at ? $message->created_at->toIso8601String() : null,
                    'attachments' => $message->attachments->map(function ($attachment) use ($ticket) {
                        return [
                            'id' => (int) $attachment->id,
                            'mime' => $attachment->mime,
                            'size' => $attachment->size,
                            'download_path' => '/api/claude/support-codex/tickets/' . $ticket->id . '/attachments/' . $attachment->id,
                        ] + ($attachment->original_name !== null ? ['filename' => (string) $attachment->original_name] : []);
                    })->all(),
                ];
            })->all(),
        ];
    }

    /**
     * Los tickets anteriores del cliente, resumidos, para el bloque `previous_tickets` del contexto:
     * `[{id, status, opened_at, closed_at, mensajes}]`, donde `mensajes` es cuántos mensajes reales tiene
     * (sin los borradores del agente).
     *
     * Misma regla que `history()` (ver `consulta_de_tickets_anteriores()`): hasta 5, el más nuevo primero, sin
     * el actual, en cualquier estado; si el contacto del ticket es un empleado, solo los de ese empleado.
     *
     * @param SupportTicket $ticket El ticket que se está atendiendo.
     *
     * @return array<int, array<string, mixed>>
     */
    public function previous_tickets(SupportTicket $ticket): array
    {
        $consulta = $this->consulta_de_tickets_anteriores($ticket);
        if ($consulta === null) {
            return [];
        }

        $tickets = $consulta->withCount(['messages as mensajes_reales' => function ($mensajes) {
            SupportMessage::apply_mensaje_real_conditions($mensajes, 'support_messages');
        }])->get();

        return $tickets->map(function (SupportTicket $anterior) {
            return [
                'id' => (int) $anterior->id,
                'status' => $anterior->status,
                'opened_at' => $anterior->opened_at ? $anterior->opened_at->toIso8601String() : null,
                'closed_at' => $anterior->closed_at ? $anterior->closed_at->toIso8601String() : null,
                'mensajes' => (int) $anterior->mensajes_reales,
            ];
        })->values()->all();
    }

    /**
     * Los tickets anteriores del cliente con su conversación, para `GET support-codex/tickets/{id}/history`.
     *
     * Hasta 5 tickets (el más nuevo primero, sin el actual, en cualquier estado), cada uno con su contacto y
     * sus últimos 30 mensajes REALES en orden cronológico (sin los borradores del agente), con los adjuntos.
     * 🔴 El `download_path` de un adjunto apunta a la ruta de adjuntos del TICKET ANTERIOR
     * (`tickets/{anterior}/attachments/{aid}`), que ya valida que el adjunto sea de ese ticket: no hace falta
     * otra ruta ni aflojar la que hay.
     *
     * Es solo lectura y no pide reserva: no cambia nada del caso ni del ticket.
     *
     * Con `$ticket_id` (misión cruzada `ficha-del-cliente`, 11/11/2026: `GET .../history?ticket_id=N`) devuelve
     * SOLO ese ticket, con sus últimos 60 mensajes reales y además `titulo` y `resumen`. Tiene que ser del mismo
     * cliente y visible para el contacto (la regla de empleados de abajo); si no, 404 `ticket_ajeno`. El actual, 422
     * `es_el_ticket_actual` (sus mensajes ya vienen en el contexto).
     *
     * @param SupportTicket $ticket    El ticket que se está atendiendo.
     * @param int|null      $ticket_id Un ticket puntual del cliente, o null (los 5 anteriores, como siempre).
     *
     * @return array<string, mixed> `{ticket_id, client_id, contact_role, tickets:[...]}`.
     */
    public function history(SupportTicket $ticket, ?int $ticket_id = null): array
    {
        $limite = self::MENSAJES_POR_TICKET_ANTERIOR;
        if ($ticket_id !== null) {
            if ($ticket->id !== null && $ticket_id === (int) $ticket->id) {
                $this->fail(422, 'es_el_ticket_actual', 'Ese es el ticket que estás atendiendo: sus mensajes ya vienen en el contexto.');
            }
            $visibles = $this->consulta_de_tickets_visibles($ticket);
            $puntual = $visibles === null ? null : $visibles->with('client', 'client_employee')->where('id', $ticket_id)->first();
            if ($puntual === null) {
                $this->fail(404, 'ticket_ajeno', 'Ese ticket no existe, es de otro cliente o no es visible para este contacto.');
            }
            $tickets = collect([$puntual]);
            $limite = self::MENSAJES_DEL_TICKET_PUNTUAL;
        } else {
            $consulta = $this->consulta_de_tickets_anteriores($ticket);
            $tickets = $consulta === null ? collect() : $consulta->with('client', 'client_employee')->get();
        }

        return [
            'ticket_id' => (int) $ticket->id,
            'client_id' => $ticket->client_id ? (int) $ticket->client_id : null,
            'contact_role' => $ticket->es_contacto_empleado() ? 'employee' : 'owner',
            'tickets' => $tickets->map(function (SupportTicket $anterior) use ($limite, $ticket_id) {
                $mensajes = SupportMessage::where('support_ticket_id', $anterior->id);
                SupportMessage::apply_mensaje_real_conditions($mensajes, 'support_messages');
                $mensajes = $mensajes->with('attachments')->orderByDesc('id')
                    ->limit($limite)->get()->filter(function (SupportMessage $mensaje) use ($anterior) {
                        return $anterior->mensaje_confiable_para_codex($mensaje);
                    })->reverse()->values();

                $fila = [
                    'id' => (int) $anterior->id,
                    'status' => $anterior->status,
                    'opened_at' => $anterior->opened_at ? $anterior->opened_at->toIso8601String() : null,
                    'closed_at' => $anterior->closed_at ? $anterior->closed_at->toIso8601String() : null,
                    'contact_name' => $anterior->es_erp_sin_identidad_verificada() ? null : $anterior->resolve_contact_display_name(),
                    'contact_role' => $anterior->es_contacto_empleado() ? 'employee' : 'owner',
                    'messages' => $mensajes->map(function (SupportMessage $mensaje) use ($anterior) {
                        return [
                            'id' => (int) $mensaje->id,
                            'sender_type' => $mensaje->sender_type,
                            'body' => $this->cuerpo_para_el_monitor($mensaje),
                            'kind' => $mensaje->kind,
                            'created_at' => $mensaje->created_at ? $mensaje->created_at->toIso8601String() : null,
                            'attachments' => $mensaje->attachments->map(function ($adjunto) use ($anterior) {
                                return [
                                    'id' => (int) $adjunto->id,
                                    'mime' => $adjunto->mime,
                                    'size' => $adjunto->size,
                                    'download_path' => '/api/claude/support-codex/tickets/' . $anterior->id . '/attachments/' . $adjunto->id,
                                ];
                            })->all(),
                        ];
                    })->all(),
                ];
                if ($ticket_id !== null) {
                    $nombre = trim((string) $anterior->name);
                    $fila['titulo'] = $anterior->es_erp_sin_identidad_verificada() || $nombre === '' ? null : $nombre;
                    $fila['resumen'] = $anterior->es_erp_sin_identidad_verificada() ? null : $anterior->summary;
                }

                return $fila;
            })->values()->all(),
        ];
    }

    /**
     * La consulta de los tickets anteriores de un ticket: los del mismo `client_id` con id MENOR que el actual (los
     * que se abrieron antes; uno más nuevo no es «anterior» y un ticket viejo que se relee no tiene por qué ver lo
     * que vino después), el más nuevo primero (por id: es el orden de creación), hasta `TICKETS_ANTERIORES`, en
     * cualquier estado y de cualquier canal.
     *
     * 🔴 EMPLEADOS. Si el contacto del ticket es un empleado (`client_employee_id`), solo los tickets de ESE
     * empleado: lo que el dueño u otro empleado hablaron con soporte no es de él. Si es el dueño, todos los del
     * cliente (los de sus empleados incluidos).
     *
     * Un ticket sin cliente no tiene anteriores (null): con `client_id` vacío la consulta juntaría los tickets
     * sueltos de todos los clientes.
     *
     * @param SupportTicket $ticket El ticket actual.
     *
     * @return \Illuminate\Database\Eloquent\Builder|null
     */
    private function consulta_de_tickets_anteriores(SupportTicket $ticket)
    {
        $consulta = $this->consulta_de_tickets_visibles($ticket);
        if ($consulta === null) {
            return null;
        }

        return $consulta->where('id', '<', (int) $ticket->id)->orderByDesc('id')->limit(self::TICKETS_ANTERIORES);
    }

    /**
     * TODOS los tickets del cliente del ticket que el contacto puede ver, sin orden ni tope y sin excluir el actual:
     * la regla de visibilidad de `previous_tickets` / `history` sola (misión cruzada `ficha-del-cliente`, 11/11/2026:
     * la usan el índice de tickets, la búsqueda en todo el historial y `history?ticket_id=`, para que haya una sola
     * definición de qué ve un empleado).
     *
     * 🔴 EMPLEADOS: si el contacto es un empleado, solo los tickets de ESE empleado; el dueño, todos. Un ticket sin
     * cliente, o uno del sistema sin identidad verificada, no ve ninguno (null).
     *
     * @param SupportTicket $ticket El ticket actual (puede ser uno en memoria, del dueño).
     *
     * @return \Illuminate\Database\Eloquent\Builder|null
     */
    public function consulta_de_tickets_visibles(SupportTicket $ticket)
    {
        if (empty($ticket->client_id) || $ticket->es_erp_sin_identidad_verificada()) {
            return null;
        }

        $consulta = SupportTicket::where('client_id', (int) $ticket->client_id);

        if ($ticket->client_employee_id) {
            $consulta->where('client_employee_id', (int) $ticket->client_employee_id);
        } elseif ($ticket->es_contacto_empleado()) {
            $consulta->where('source', 'erp')->where('client_user_id', (int) $ticket->client_user_id);
        }

        return $consulta;
    }

    /**
     * El cuerpo de un mensaje tal como lo lee el monitor: a los del EQUIPO (`sender_type: admin`) se les oculta lo
     * que sigue a «contraseña» / «clave» (`[oculta]`), con la misma regla que el contexto de la implementación
     * (`SupportImplementationContextService::ocultar_claves()`). Los del cliente van tal cual.
     *
     * 🔴 Solo esa regla, no la de los números: en un ticket de soporte un número largo es un código de barras, un
     * comprobante o un precio, y taparlo dejaría a Martín sin con qué trabajar. La contraseña, en cambio, la puso
     * el equipo al entregar el acceso y Martín no la necesita para nada.
     *
     * @param SupportMessage $mensaje El mensaje.
     *
     * @return string|null
     */
    private function cuerpo_para_el_monitor(SupportMessage $mensaje)
    {
        if ($mensaje->sender_type !== 'admin') {
            return $mensaje->body;
        }

        return SupportImplementationContextService::ocultar_claves($mensaje->body);
    }

    /**
     * Si hay algo esperando a Martín en el ticket (`inbound`, `follow_up` o `mission_completed`), o null.
     *
     * Envoltorio público mínimo de `pending_reason()` (misión `hitos-de-implementacion-por-soporte`, 26/10/2026):
     * el envío de los hitos de la implementación lo mira para no tapar con un mensaje del equipo un entrante que
     * Martín todavía no contestó. No cambia nada.
     *
     * @param SupportTicket          $ticket El ticket.
     * @param SupportCodexCase|null  $case   Su caso, si ya lo tiene cargado (si no, se busca).
     *
     * @return string|null
     */
    public function motivo_pendiente(SupportTicket $ticket, SupportCodexCase $case = null): ?string
    {
        $case = $case ?: SupportCodexCase::where('support_ticket_id', $ticket->id)->first();

        return $this->pending_reason($ticket, $case);
    }

    /**
     * Martín deja asentada una nota en la implementación del cliente del ticket (`POST tickets/{id}/implementation-note`,
     * misión `hitos-de-implementacion-por-soporte`, 26/10/2026): «el cliente mandó la lista de precios», «quedó en
     * mandar las fotos el lunes».
     *
     * Solo AGREGA a `data.actions[]` de la etapa `{action: 'nota', stage, at, canal: 'whatsapp', origen: 'martin',
     * texto, support_ticket_id}`: no cambia el estado de ninguna etapa ni de la implementación, y no manda nada.
     *
     * Frenos: la reserva vigente del ticket (423 `invalid_lease`); una implementación del SISTEMA `in_progress` del
     * cliente del ticket (409 `sin_implementacion_abierta`; el cliente sale del ticket, nunca de un parámetro); la
     * etapa cargada (422 `sin_etapa`). Idempotente: el mismo texto de Martín, del mismo ticket, en la misma etapa,
     * devuelve la entrada que ya estaba con `registrada: false`. Todo en una transacción con el ticket, el caso y la
     * etapa bloqueados.
     *
     * Con `tipo: agentes` (misión `implementacion-agentes-ia`, 28/10/2026) la nota va a la implementación de Agentes
     * de IA: ver `agent_implementation_note()`. Sin `tipo` (o con `sistema`) el camino es exactamente el de siempre.
     *
     * @param int                  $id    Id del ticket.
     * @param array<string, mixed> $input lease_token, texto, etapa (opcional), tipo (opcional).
     *
     * @return array{registrada: bool, implementation_id: int, etapa: int, at: string}
     */
    public function implementation_note(int $id, array $input): array
    {
        if (isset($input['tipo']) && $input['tipo'] === self::NOTE_TYPE_AGENTES) {
            return $this->agent_implementation_note($id, $input);
        }

        return DB::transaction(function () use ($id, $input) {
            $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
            $case = SupportCodexCase::where('support_ticket_id', $id)->lockForUpdate()->first();
            $this->assert_lease($case, (string) $input['lease_token']);

            $implementation = empty($ticket->client_id) ? null : Implementation::where('client_id', (int) $ticket->client_id)
                ->where('status', 'in_progress')->orderByDesc('id')->first();
            if ($implementation === null) {
                $this->fail(409, 'sin_implementacion_abierta', 'El cliente de este ticket no tiene una implementación del sistema en curso.');
            }

            $etapa = isset($input['etapa']) && $input['etapa'] !== null ? (int) $input['etapa'] : (int) $implementation->current_stage;
            $registro = ImplementationStage::where('implementation_id', $implementation->id)
                ->where('stage_number', $etapa)->lockForUpdate()->first();
            if ($registro === null) {
                $this->fail(422, 'sin_etapa', 'La implementación no tiene esa etapa cargada.');
            }

            $texto = trim((string) $input['texto']);
            $datos = is_array($registro->data) ? $registro->data : [];
            $entradas = isset($datos['actions']) && is_array($datos['actions']) ? $datos['actions'] : [];

            foreach ($entradas as $existente) {
                if (is_array($existente)
                    && ($existente['origen'] ?? null) === 'martin'
                    && ($existente['action'] ?? null) === 'nota'
                    && (int) ($existente['support_ticket_id'] ?? 0) === (int) $ticket->id
                    && (string) ($existente['texto'] ?? '') === $texto) {
                    return [
                        'registrada' => false,
                        'implementation_id' => (int) $implementation->id,
                        'etapa' => $etapa,
                        'at' => (string) ($existente['at'] ?? ''),
                    ];
                }
            }

            $entrada = [
                'action' => 'nota',
                'stage' => $etapa,
                'at' => now()->toISOString(),
                'canal' => 'whatsapp',
                'origen' => 'martin',
                'texto' => $texto,
                'support_ticket_id' => (int) $ticket->id,
            ];
            $entradas[] = $entrada;
            $datos['actions'] = $entradas;
            $registro->data = $datos;
            $registro->save();

            return [
                'registrada' => true,
                'implementation_id' => (int) $implementation->id,
                'etapa' => $etapa,
                'at' => $entrada['at'],
            ];
        });
    }

    /**
     * La nota de Martín en la implementación de AGENTES DE IA del cliente del ticket (`implementation-note` con
     * `tipo: agentes`, misión `implementacion-agentes-ia`, 28/10/2026).
     *
     * Agrega un evento `{kind: nota, source: martin}` a la bitácora de la implementación de agentes ABIERTA del
     * cliente del ticket, en la etapa pedida (1..8) o en la actual. No cambia estados ni manda nada.
     *
     * Frenos, los mismos que la del sistema: la reserva vigente del ticket (423 `invalid_lease`); una implementación
     * de agentes `in_progress` del cliente del ticket (409 `sin_implementacion_abierta`, que `soporte.py` traduce a
     * `registrada: false` con el motivo, igual que en el sistema; el cliente sale del ticket, nunca de un
     * parámetro). Idempotente: el mismo texto de Martín en la misma etapa devuelve el evento que ya estaba con
     * `registrada: false` (la bitácora no guarda el ticket, así que la clave es texto + etapa + origen).
     *
     * @param int                  $id    Id del ticket.
     * @param array<string, mixed> $input lease_token, texto, etapa (opcional), tipo (`agentes`).
     *
     * @return array{registrada: bool, tipo: string, implementation_id: int, etapa: int, at: string}
     */
    private function agent_implementation_note(int $id, array $input): array
    {
        return DB::transaction(function () use ($id, $input) {
            $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
            $case = SupportCodexCase::where('support_ticket_id', $id)->lockForUpdate()->first();
            $this->assert_lease($case, (string) $input['lease_token']);

            $implementation = empty($ticket->client_id) ? null : AgentImplementation::where('client_id', (int) $ticket->client_id)
                ->where('status', AgentImplementation::STATUS_IN_PROGRESS)->orderByDesc('id')->lockForUpdate()->first();
            if ($implementation === null) {
                $this->fail(409, 'sin_implementacion_abierta', 'El cliente de este ticket no tiene una implementación de Agentes de IA en curso.');
            }

            $etapa = isset($input['etapa']) && $input['etapa'] !== null ? (int) $input['etapa'] : (int) $implementation->current_stage;
            $texto = trim((string) $input['texto']);

            $existente = AgentImplementationEvent::where('agent_implementation_id', $implementation->id)
                ->where('kind', AgentImplementationEvent::KIND_NOTA)
                ->where('source', AgentImplementationEvent::SOURCE_MARTIN)
                ->where('stage_number', $etapa)
                ->where('texto', AgentImplementationEvent::fit_texto($texto))
                ->orderBy('id')
                ->first();
            if ($existente !== null) {
                return [
                    'registrada' => false,
                    'tipo' => self::NOTE_TYPE_AGENTES,
                    'implementation_id' => (int) $implementation->id,
                    'etapa' => $etapa,
                    'at' => $existente->created_at === null ? '' : $existente->created_at->toISOString(),
                ];
            }

            $evento = app(AgentImplementationService::class)->add_event(
                $implementation,
                $texto,
                $etapa,
                AgentImplementationEvent::KIND_NOTA,
                AgentImplementationEvent::SOURCE_MARTIN
            );

            return [
                'registrada' => true,
                'tipo' => self::NOTE_TYPE_AGENTES,
                'implementation_id' => (int) $implementation->id,
                'etapa' => $etapa,
                'at' => $evento->created_at === null ? now()->toISOString() : $evento->created_at->toISOString(),
            ];
        });
    }

    public function reply(int $id, array $input): array
    {
        // `review_resolved` (contrato C3, 25/11/2026): sólo `true` y sólo con una acción que contesta al cliente. Se
        // valida antes de registrar nada para que el monitor reciba un código corregible y no un envío a medias.
        if (array_key_exists('review_resolved', $input) && ($input['review_resolved'] !== true
            || ! in_array($input['action'], ['responder', 'solicitar_confirmacion', 'cerrar'], true))) {
            $this->fail(422, 'invalid_review_resolution', 'review_resolved va sólo en true y con responder, solicitar_confirmacion o cerrar.');
        }
        $tour_requested = (bool) ($input['tour_requested'] ?? false);
        $tour_import_history_id = isset($input['tour_import_history_id']) ? (int) $input['tour_import_history_id'] : null;
        if ($tour_import_history_id !== null && (! $tour_requested || $tour_import_history_id < 1
            || $tour_import_history_id > SupportTourService::MAX_IMPORT_HISTORY_ID)) {
            $this->fail(422, 'tour_invitation_invalid', 'La referencia de importación requiere una invitación a Robotito.');
        }
        $input['tour_import_history_id'] = $tour_import_history_id;
        // El camino declarado con la invitación (ronda 4, 14/11/2026). Se valida acá, antes de registrar la operación
        // y de enviar nada. Sin `tour_requested` no hay invitación a la que asociarlo y se ignora.
        $tour_path = null;
        if ($tour_requested && array_key_exists('tour_path', $input)) {
            $tour_path = SupportTourPlannerService::camino_de_invitacion_valido($input['tour_path']);
            if ($tour_path === null) {
                $this->fail(422, 'tour_path_invalid', self::TOUR_PATH_INVALIDO);
            }
        }
        $input['tour_path'] = $tour_path;
        $tour_invitation = null;
        if (isset($input['tour_invitation'])) {
            $tour_invitation = SupportTourService::guion($input['tour_invitation']);
            if ($tour_invitation === null || $tour_invitation['tema'] === SupportTourService::TEMA_DINAMICO || $tour_requested) {
                $this->fail(422, 'tour_invitation_invalid', 'El recorrido de la invitación no es válido.');
            }
            $input['tour_invitation'] = $tour_invitation;
        }
        if (($tour_requested || $tour_invitation !== null) && (! SupportTourService::tiene_invitacion($input['body'])
            || SupportTourService::quitar_invitacion($input['body']) === ''
            || $input['action'] !== 'responder' || isset($input['attachment']) || isset($input['upgrade_proposal']))) {
            $this->fail(422, 'tour_invitation_invalid', 'Terminá el mensaje de texto con la pregunta de Robotito.');
        }
        $input['tour_requested'] = $tour_requested;
        // Una propuesta de actualización no puede traer líneas `---`: el acuerdo hashea el texto que llega acá
        // (record_proposal) y el que sale se normaliza sin separadores, así que la confirmación exacta del dueño
        // no coincidiría nunca. Se rechaza antes de registrar nada, con un motivo que el agente puede corregir.
        if (isset($input['upgrade_proposal']) && SupportWhatsappOpenerService::tiene_separadores((string) $input['body'])) {
            $this->fail(422, 'proposal_with_separators', 'Una propuesta de actualización sale en un solo mensaje: quitá las líneas --- del texto.');
        }
        $attachment = null;
        if (isset($input['attachment'])) {
            if ($input['action'] === 'cerrar' || mb_strlen(trim($input['body'])) > SupportCodexOutboundAttachment::MAX_CAPTION_LENGTH) {
                $this->fail(422, 'invalid_attachment_caption', 'Usá hasta 1024 caracteres y una acción distinta del cierre para enviar un adjunto.');
            }
            $attachment = app(SupportCodexOutboundAttachment::class)->prepare($input['attachment']);
            unset($input['attachment']);
        }
        $hash_payload = [
            $id, (int) $input['expected_message_id'], $input['action'], trim($input['body']),
            $input['mission'] ?? null, $input['confirmation_message_id'] ?? null,
        ];
        // Se conserva el hash anterior de las acciones existentes para sus replays tras el deploy.
        if ($input['action'] === 'pedir_revision') {
            $hash_payload[] = $input['review_reason'] ?? null;
            if (isset($input['migration_blocked_reason'])) {
                $hash_payload[] = ['migration_blocked_reason' => trim($input['migration_blocked_reason'])];
            }
        }
        if (isset($input['mission_id']) || isset($input['mission_type']) || isset($input['scope_confirmed_message_id'])) {
            $hash_payload[] = array_intersect_key($input, array_flip(['mission_id', 'mission_type', 'scope_confirmed_message_id']));
        }
        if (isset($input['origin_message_id'])) {
            $hash_payload[] = ['origin_message_id' => (int) $input['origin_message_id']];
        }
        if ($input['action'] === 'escalar' && isset($input['close_on_mission_start'])) {
            $hash_payload[] = (bool) $input['close_on_mission_start'];
        }
        if ($attachment !== null) {
            $hash_payload[] = [$attachment['filename'], hash('sha256', $attachment['bytes'])];
        }
        if (isset($input['upgrade_reconfirmation'])) { $hash_payload[] = ['upgrade_reconfirmation' => $input['upgrade_reconfirmation']]; }
        $proposal = $input['upgrade_proposal'] ?? null;
        if ($proposal !== null) {
            $hash_payload[] = $proposal;
        }
        if ($tour_invitation !== null) {
            $hash_payload[] = $tour_invitation;
        }
        if ($tour_requested) {
            $hash_payload[] = ['tour_requested' => true];
            if ($tour_import_history_id !== null) {
                $hash_payload[] = ['tour_import_history_id' => $tour_import_history_id];
            }
            // Solo si vino: el hash de las invitaciones sin camino queda igual que antes (replays tras el deploy).
            if ($tour_path !== null) {
                $hash_payload[] = ['tour_path' => $tour_path];
            }
        }
        if (! empty($input['usage_answer'])) {
            $hash_payload[] = ['usage_answer' => true];
        }
        if (isset($input['mission_progress_hash'])) {
            $hash_payload[] = ['mission_progress_hash' => $input['mission_progress_hash'], 'mission_progress_state' => $input['mission_progress_state']];
        }
        // Solo si vino: el hash de los pedidos sin el campo queda igual que antes (replays tras el deploy).
        if (! empty($input['review_resolved'])) {
            $hash_payload[] = ['review_resolved' => true];
        }
        $hash = hash('sha256', json_encode($hash_payload));
        // La operación se confirma en una transacción ANTES de enviar. Si el proceso cae
        // durante el HTTP, queda sending y requiere conciliación: jamás otro intento ciego.
        $operation = DB::transaction(function () use ($id, $input, $hash, $attachment, $proposal) {
            $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
            $old = SupportCodexOperation::where('operation_id', $input['operation_id'])->first();
            if ($old !== null && $old->status !== 'cancelled') {
                if (! hash_equals($old->request_hash, $hash)) {
                    $this->fail(409, 'operation_conflict', 'La clave idempotente ya se usó con otro contenido.');
                }
                return $old;
            }
            if ($old !== null && ((int) $old->support_ticket_id !== $id || (int) $old->expected_message_id !== (int) $input['expected_message_id'])) {
                $this->fail(409, 'operation_conflict', 'La operación cancelada corresponde a otro ticket o mensaje.');
            }
            if ($old !== null && $proposal === null && ! isset($input['upgrade_reconfirmation']) && SupportCodexUpgradeAgreement::where('support_codex_operation_id', $old->id)->exists()) {
                $this->fail(409, 'operation_conflict', 'La operación cancelada pertenece a una propuesta de actualización.');
            }
            $case = $this->assert_current($ticket, $input);
            if ($case->delivery_notice_mission_id !== null && $case->state === 'awaiting_confirmation') {
                $notice = SupportCodexMission::where('support_ticket_id', $id)->find($case->delivery_notice_mission_id);
                $incoming = SupportMessage::where('support_ticket_id', $id)->where('sender_type', 'user')->find($input['expected_message_id']);
                if ($notice !== null && $incoming !== null && $this->confirms_explicit_closure($ticket, $notice->project($case), $incoming)) { $input['_delivery_confirmation'] = true; }
            }
            app(SupportUpgradeReconfirmationService::class)->assert_reply($ticket, $input);
            if (! isset($input['mission_progress_hash']) && $input['action'] !== 'pedir_revision'
                && ! isset($input['upgrade_reconfirmation']) && $this->pending_reason($ticket, $case, true, true) === 'mission_progress') {
                $this->fail(422, 'mission_progress_required', 'Para avisar este avance, incluí su huella del contexto en mission_progress_hash.');
            }
            $evidence = $proposal === null ? null : app(SupportCodexUpgradeAgreementService::class)->assert_valid_proposal($ticket, $case, $proposal);
            if ($ticket->requiere_verificacion_mensajes && (isset($input['tour_invitation']) || $input['tour_requested'])) {
                $this->fail(422, 'verification_required', 'Este ticket exige aprobación. Prepará la respuesta escrita sin invitar a Robotito.');
            }
            if ($ticket->requiere_verificacion_mensajes && empty($input['supports_human_approval'])) {
                $this->fail(422, 'verification_required', 'Este ticket exige aprobación. Actualizá el monitor para preparar el borrador.');
            }
            if (($input['tour_requested'] || isset($input['tour_invitation']))
                && ! SupportTourService::entrante_admite_robotito($ticket, SupportMessage::find($input['expected_message_id']))) {
                $this->fail(422, 'tour_target_unavailable', 'Este mensaje llegó desde una sesión del sistema sin Robotito disponible.');
            }
            $id_importacion = $input['tour_invitation']['import_history_id'] ?? null;
            if ($id_importacion !== null && ! app(SupportTourService::class)->objetivo_disponible(
                $ticket, SupportMessage::findOrFail($input['expected_message_id']), $id_importacion
            )) {
                $this->fail(422, 'tour_target_unavailable', 'El sistema no confirmó que esa persona pueda encontrar la importación en el historial.');
            }
            if ($input['action'] === 'cerrar') {
                $confirmation = $this->confirmation_message($ticket, $input);
                if (! $this->confirms_explicit_closure($ticket, $case, $confirmation)) {
                    // Ticket 168: el cierre sin confirmación explícita del cliente no se entrega ni se degrada. No se
                    // toca el caso, la reserva ni la atención: el rechazo se resuelve fuera de la transacción con un
                    // 422 con el código `confirmation_required` (el único que el monitor ya traduce a texto para Martín;
                    // un código nuevo cae en el rechazo genérico y deja al cliente sin respuesta) y Martín reintenta `responder` en el mismo turno. Si no
                    // reintenta, la reserva vence y el mensaje sin contestar vuelve a la cola del monitor.
                    return null;
                }
                $this->assert_mission_allows_action($case, $input['action'], isset($input['mission_id']) ? (int) $input['mission_id'] : null);
            } elseif (! isset($input['mission_progress_hash']) && $attachment === null && $proposal === null && ! isset($input['upgrade_reconfirmation']) && $this->can_close_on_reply($ticket, $case, $input)) {
                // La operación guarda la acción efectiva. El replay conserva el hash del pedido original.
                $input['action'] = 'cerrar';
                $input['confirmation_message_id'] = (int) $input['expected_message_id'];
                $input['_inferred_closure'] = true;
            }
            $this->assert_feature_scope($ticket, $input);
            if ($input['action'] === 'escalar' && empty(trim((string) ($input['mission'] ?? '')))) {
                $this->fail(422, 'mission_required', 'El escalado requiere el texto de la misión preparada.');
            }
            if ($input['action'] === 'pedir_revision' && trim((string) ($input['review_reason'] ?? '')) === '') {
                $this->fail(422, 'review_reason_required', 'La revisión requiere un motivo concreto para Lucas.');
            }
            if (! $this->puede_entregar($ticket)) {
                $this->fail(422, 'window_expired', 'Venció la ventana de WhatsApp; no se envía texto libre ni una plantilla improvisada.');
            }
            if (! empty($input['thread_id'])) {
                $this->bind_thread($case, $input['thread_id']);
                $case->save();
            }
            // cancelled demuestra que jamás se tocó la red; una atención vigente puede reformular.
            // Los intentos sending/unknown/sent conservan su hash y jamás pasan por este camino.
            $operation = $old ?: new SupportCodexOperation();
            $operation->fill([
                'operation_id' => $input['operation_id'],
                'support_ticket_id' => $id,
                'expected_message_id' => $input['expected_message_id'],
                'action' => $input['action'],
                'request_hash' => $hash,
                'status' => 'sending',
                'message_id' => null, 'detail' => null, 'approval_payload' => null,
                'migration_blocked_reason' => isset($input['migration_blocked_reason']) ? trim($input['migration_blocked_reason']) : null,
                'migration_notice_sent_at' => null, 'migration_notice_state' => null,
            ]);
            $operation->save();
            app(SupportUpgradeReconfirmationService::class)->bind_operation($operation, $input);
            if (isset($input['mission_progress_hash'])) {
                $current_progress = $this->progress_for_input($ticket, $case, $input);
                // Un UUID cancelado se puede reformular para B. A no salió y no debe quedar ligado al envío de B.
                SupportCodexMissionProgress::where('support_codex_operation_id', $operation->id)
                    ->where('id', '!=', $current_progress->id)->whereNull('announced_at')
                    ->update(['support_codex_operation_id' => null]);
                $current_progress->update(['support_codex_operation_id' => $operation->id]);
            }
            if ($evidence !== null) {
                app(SupportCodexUpgradeAgreementService::class)->record_proposal($operation, $evidence, $proposal, $input['body']);
            }
            $operation->wasRecentlyCreated = true;
            if ($ticket->requiere_verificacion_mensajes) {
                $this->prepare_approval($ticket, $case, $operation, $input, $attachment);
            }
            return $operation;
        });
        if ($operation === null) {
            // Cierre sin confirmación explícita: nada se envió ni se modificó. El agente debe responder sin cerrar.
            $this->fail(422, 'confirmation_required', 'El cliente no confirmó que esté resuelto: no se cierra. Respondé con acción `responder` con tu mensaje (sin cerrar) y dejá el ticket abierto.');
        }
        if (! $operation->wasRecentlyCreated || $operation->status === 'awaiting_approval') {
            return $this->operation_result($operation);
        }
        if ($operation->action !== $input['action']) {
            $input['action'] = $operation->action;
            $input['confirmation_message_id'] = (int) $operation->expected_message_id;
            $input['_inferred_closure'] = true;
        }

        return DB::transaction(function () use ($id, $input, $operation, $attachment, $proposal) {
            $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
            $operation = SupportCodexOperation::where('id', $operation->id)->lockForUpdate()->first();
            if ($operation->status !== 'sending') {
                return $this->operation_result($operation);
            }
            try {
                $case = $this->assert_current($ticket, $input, false);
                if ($case->delivery_notice_mission_id !== null && $case->state === 'awaiting_confirmation') {
                    $notice = SupportCodexMission::where('support_ticket_id', $id)->find($case->delivery_notice_mission_id);
                    $incoming = SupportMessage::where('support_ticket_id', $id)->where('sender_type', 'user')->find($input['expected_message_id']);
                    if ($notice !== null && $incoming !== null && $this->confirms_explicit_closure($ticket, $notice->project($case), $incoming)) { $input['_delivery_confirmation'] = true; }
                }
                $this->assert_feature_scope($ticket, $input);
                app(SupportUpgradeReconfirmationService::class)->assert_reply($ticket, $input);
                if ($proposal !== null) {
                    app(SupportCodexUpgradeAgreementService::class)->assert_valid_proposal($ticket, $case, $proposal);
                }
            } catch (HttpException $exception) {
                // El envío aún no empezó: un entrante o una toma humana no son resultado incierto.
                $operation->status = 'cancelled';
                $operation->detail = $proposal !== null && strpos($exception->getMessage(), 'upgrade_window_changed:') === 0
                    ? $exception->getMessage() : 'La conversación o el agente cambió antes del envío; no se envió.';
                $operation->save();
                return $this->operation_result($operation);
            }
            // El operador pudo encender la verificación después de la primera transacción.
            if ($ticket->requiere_verificacion_mensajes) {
                if (empty($input['supports_human_approval']) || isset($input['tour_invitation']) || $input['tour_requested']) {
                    $operation->status = 'cancelled';
                    $operation->detail = 'La verificación fue activada; no se envió automáticamente.';
                    $operation->save();
                    return $this->operation_result($operation);
                }
                $this->prepare_approval($ticket, $case, $operation, $input, $attachment);
                return $this->operation_result($operation);
            }
            // sending ya existe fuera de la transacción: una caída deja un intento ambiguo.
            $input['_follow_up'] = $this->is_follow_up($case, (int) $input['expected_message_id']);
            $body = trim($input['body']);
            if ($input['action'] === 'cerrar' && mb_stripos($body, 'de nada') === false) {
                $body = 'De nada! ' . $body;
            }
            // El texto tal como lo mandó el monitor, con sus líneas `---` (y con el «De nada! » del cierre
            // delante, que así cae en la primera parte). Se guarda aparte porque el armado de la invitación a
            // Robotito de acá abajo trabaja, como siempre, sobre el texto en una sola pieza.
            $body_con_partes = $body;
            // Hasta el 13/11/2026 la respuesta salía siempre en una sola pieza y el separador se borraba acá.
            // Se sigue borrando (a renglón en blanco) para todo lo que no se puede partir; más abajo, si la
            // respuesta es elegible, se recuperan las partes.
            $body = SupportWhatsappOpenerService::sin_separadores($body);
            $tour_requested = $input['tour_requested'];
            $recordatorio = null;
            if (SupportTourService::version_habilita_oferta($ticket) !== true) {
                // También limpia ofertas del monitor viejo o redactadas a mano: el canal no acredita la versión instalada.
                $body = SupportTourService::invitacion_escrita_a_mano($body) ?? $body;
                $body = SupportTourService::quitar_invitacion($body);
                $body_con_partes = SupportTourService::quitar_invitacion($body_con_partes);
                $tour_requested = false;
                unset($input['tour_invitation']);
            } elseif (! $tour_requested && $input['action'] === 'responder' && $attachment === null
                && $proposal === null && ! isset($input['upgrade_reconfirmation']) && ! isset($input['tour_invitation']) && ! isset($input['mission_progress_hash'])) {
                $entrante = SupportMessage::find($input['expected_message_id']);
                $recordatorio = $entrante === null ? null : app(SupportTourService::class)->recordatorio_de_invitacion($ticket, $entrante);
                if ($recordatorio !== null) {
                    $body = $recordatorio['body'];
                } else {
                    /* Si el agente invitó a Robotito a mano (sin `tour_requested`), la invitación se registra igual:
                       si no, el «sí» de la persona no encuentra a qué invitación corresponde. */
                    $a_mano = SupportTourService::invitacion_escrita_a_mano($body);
                    $oferta = SupportTourService::preparar_oferta($ticket, $entrante, $a_mano !== null ? $a_mano : $body,
                        ! empty($input['usage_answer']) || $a_mano !== null);
                    if ($oferta !== null) {
                        $body = $oferta;
                        $tour_requested = true;
                    }
                }
            }
            // Elegible para salir en partes: un texto puro de Martín. Con adjunto (viaja en un mensaje solo),
            // con propuesta de actualización (su confirmación exige el texto exacto de UN mensaje), con
            // Robotito (la invitación o su recordatorio tienen que quedar en el mensaje que la contiene) o
            // con el aviso de avance de una misión, sale en una sola pieza como siempre.
            $partible = $attachment === null && $proposal === null && ! isset($input['upgrade_reconfirmation']) && ! $input['tour_requested'] && ! $tour_requested
                && ! isset($input['tour_invitation']) && $recordatorio === null && ! isset($input['mission_progress_hash']);
            if ($partible && $body_con_partes !== $body) {
                // Solo entra si había separadores: un texto sin `---` queda exactamente como antes.
                $body = $this->preparar_separadores($body_con_partes, true);
            }
            $message = SupportMessage::create([
                'support_ticket_id' => $id,
                'sender_type' => 'admin',
                'sender_admin_id' => null,
                'kind' => 'text',
                'body' => $body,
                'ai_generated_at' => now(),
                'delivered_at' => now(),
                // `tour_path` viaja solo con la invitación que pidió el helper: la que el admin arma a mano o por
                // tipo de respuesta no lo trae (el camino guardado es siempre el de ESTA invitación, nunca uno viejo).
                'erp_auto_reply' => $recordatorio['meta'] ?? ($tour_requested ? array_filter([
                    'tour_requested' => true, 'tour_import_history_id' => $input['tour_import_history_id'],
                    'tour_path' => $input['tour_requested'] ? $input['tour_path'] : null,
                ])
                    : (isset($input['tour_invitation']) ? ['tour_invitation' => $input['tour_invitation']] : null)),
            ]);
            if ($attachment !== null) {
                try {
                    app(SupportCodexOutboundAttachment::class)->persist($message, $attachment);
                } catch (\Throwable $exception) {
                    $message->delete();
                    $operation->status = 'cancelled';
                    $operation->detail = 'No se pudo guardar el adjunto. No se envió ningún mensaje.';
                    $operation->save();
                    return $this->operation_result($operation);
                }
            }
            $operation->message_id = (int) $message->id;
            $result = null;
            try {
                $result = $this->entregar_respuesta($ticket, $message);
            } catch (\Throwable $exception) {
                // No se devuelve el error crudo: puede contener encabezados/credenciales remotas.
                $message->remote_delivery_status = 'not_received';
                $message->save();
            }
            // `partial` (salieron las primeras partes y no las demás) cae acá igual que `unknown`: revisión
            // humana y sin reintento ciego, porque el cliente ya leyó una parte de la respuesta.
            if ($result === null || ($result['delivery'] ?? '') !== 'sent') {
                $operation->status = 'unknown';
                $operation->detail = $this->detalle_de_entrega_incierta($ticket, $result);
                $case->state = 'manual_review';
                $case->review_reason = $operation->detail;
                $case->review_requested_message_id = null;
                $this->request_attention($ticket);
            } else {
                $operation->status = 'sent';
                // 🔴 Con la respuesta en partes, la operación y el caso apuntan a la ÚLTIMA parte: las guardas
                // de cierre comparan el último mensaje de admin del ticket contra last_reply_id y buscan la
                // operación por ese id. Sin partes, last_message_id no viene y queda el mensaje de siempre.
                $operation->message_id = $this->id_de_la_ultima_parte($result, $message);
                SupportCodexMissionProgress::announced_by($operation);
                $case->handled_message_id = (int) $input['expected_message_id'];
                $case->last_reply_id = (int) $operation->message_id;
                $this->apply_action($ticket, $case, $input);
            }
            $case->lease_hash = null;
            $case->lease_expires_at = null;
            $case->save();
            $operation->save();
            try {
                if ($attachment !== null) {
                    SupportMessageReceived::dispatch_after_commit((int) $message->id);
                } else {
                    SupportMessageReceived::dispatch((int) $message->id);
                }
                // Las partes 2..N que se crearon por el sistema (ERP o ensayo) avisan a la pantalla igual que
                // la primera. Las de WhatsApp ya las avisó el opener al mandarlas.
                foreach ($this->ids_de_partes_nuevas($result) as $id_parte) {
                    SupportMessageReceived::dispatch($id_parte);
                }
                SupportTicketUpdated::dispatch((int) $ticket->id);
            } catch (\Throwable $exception) {
                // El canal realtime es accesorio: no revierte un mensaje que WhatsApp ya aceptó.
            }
            return $this->operation_result($operation);
        });
    }

    private function puede_entregar(SupportTicket $ticket): bool
    {
        return $ticket->source === 'erp' || $this->respuesta_solo_en_el_sistema($ticket)
            || app(WhatsappSessionWindowService::class)->window_state((string) $ticket->whatsapp_phone)['open'];
    }

    /**
     * Un ticket de WhatsApp de un cliente de ENSAYO (`clients.es_ensayo`): la respuesta de Martín no sale por WhatsApp
     * (Lucas, 12/11/2026: los WhatsApp del ensayo le bajan la reputación a la línea). Queda en la conversación y se
     * ve en el sistema del negocio (Agentes → Soporte lee los tickets de WhatsApp del admin y muestra los mensajes
     * con `synced_to_client_at`). No depende de la ventana de 24 h porque no se usa Meta.
     *
     * @param SupportTicket $ticket
     *
     * @return bool
     */
    private function respuesta_solo_en_el_sistema(SupportTicket $ticket): bool
    {
        $ticket->loadMissing('client');

        return $ticket->source === 'whatsapp' && Prueba\PruebaEnsayoSinWhatsappService::es_ensayo($ticket->client);
    }

    /**
     * Entrega la respuesta de Martín por el canal del ticket, en una pieza o en partes.
     *
     * Hay partes solo si reply()/approve_draft() dejaron líneas `---` en el body, cosa que hacen únicamente
     * con una respuesta elegible para partir (ver preparar_separadores()).
     *
     * @param SupportTicket  $ticket  Ticket ya bloqueado.
     * @param SupportMessage $message Mensaje de Martín ya persistido (pasa a ser la primera parte).
     *
     * @return array{delivery: string, last_message_id?: int, sent_parts?: int, total_parts?: int, extra_message_ids?: array<int, int>}
     *         `delivery` vale `sent`, `partial` (solo en partes), `unknown` o `failed`; `last_message_id`
     *         es el id de la última parte; `extra_message_ids`, las partes 2..N que creó el camino del sistema.
     */
    private function entregar_respuesta(SupportTicket $ticket, SupportMessage $message): array
    {
        // Partes del texto, ya con el tope de cinco aplicado.
        $partes = $this->partes_de_la_respuesta((string) $message->body);

        if ($this->respuesta_solo_en_el_sistema($ticket)) {
            if (count($partes) > 1) {
                return $this->entregar_partes_en_el_sistema($ticket, $message, $partes, false);
            }
            // Cero llamadas a Kapso/Meta: la marca de sincronizado es lo que la hace visible en el sistema.
            $message->synced_to_client_at = now();
            $message->remote_delivery_status = null;
            $message->save();

            return ['delivery' => 'sent'];
        }

        if ($ticket->source === 'whatsapp') {
            // El opener ya sabe partir (pausas, reintentos, partes persistidas antes de mandar).
            $opener = app(SupportWhatsappOpenerService::class);
            // Hasta tres partes alcanza su tope de siempre: el envío es exactamente la llamada de antes. Solo con
            // cuatro o cinco se le sube el tope para este envío y se le devuelve el suyo, aunque el envío explote.
            // 🔴 No llamarlo siempre: un mock estricto del opener (ToursDeSoporteTest) solo espera deliver_follow_up().
            if (count($partes) <= SupportWhatsappOpenerService::MAX_PARTES) {
                return $opener->deliver_follow_up($ticket, $message, 'Martín');
            }
            $opener->con_tope_de_partes(self::MAX_PARTES_RESPUESTA);
            try {
                return $opener->deliver_follow_up($ticket, $message, 'Martín');
            } finally {
                $opener->con_tope_de_partes(SupportWhatsappOpenerService::MAX_PARTES);
            }
        }

        if (count($partes) > 1) {
            return $this->entregar_partes_en_el_sistema($ticket, $message, $partes, true);
        }

        $enviado = app(SupportClientSyncService::class)->sync_message_to_client($message);
        if (! $enviado) {
            $message->remote_delivery_status = 'not_received';
            $message->save();
        }

        return ['delivery' => $enviado ? 'sent' : 'unknown'];
    }

    /**
     * Entrega una respuesta partida por el chat del sistema (ERP) o, en un cliente de ensayo, solo en el sistema.
     *
     * Mismo orden que el envío partido de WhatsApp (SupportWhatsappOpenerService::deliver_en_partes()):
     * PRIMERO se persisten todas las partes, marcadas como no recibidas, y recién después se sincronizan en
     * orden, cortando en el primer fallo. Así una parte que no llegó queda visible en el hilo en vez de
     * perderse, y mandar la tercera cuando la segunda no llegó no deja la conversación sin sentido.
     *
     * @param SupportTicket      $ticket      Ticket.
     * @param SupportMessage     $message     Mensaje original, que pasa a ser la primera parte.
     * @param array<int, string> $partes      Partes ya limpias, dos o más.
     * @param bool               $sincronizar true: se mandan al empresa-api; false (ensayo): se marcan sincronizadas.
     *
     * @return array{delivery: string, last_message_id: int, sent_parts: int, total_parts: int, extra_message_ids: array<int, int>}
     */
    private function entregar_partes_en_el_sistema(SupportTicket $ticket, SupportMessage $message, array $partes, bool $sincronizar): array
    {
        // Cantidad de partes a entregar.
        $total = count($partes);

        // La primera parte se queda en el mensaje que ya existe; las demás nacen como mensajes propios del
        // hilo, con la autoría y la marca de IA del original, no recibidas hasta que se sincronicen.
        $message->body = $partes[0];
        $message->save();
        $filas = [$message];
        $ids_nuevos = [];
        for ($indice = 1; $indice < $total; $indice++) {
            $fila = SupportMessage::create([
                'support_ticket_id' => $ticket->id,
                'sender_type' => 'admin',
                'sender_admin_id' => $message->sender_admin_id,
                'kind' => 'text',
                'body' => $partes[$indice],
                'ai_generated_at' => $message->ai_generated_at,
                'delivered_at' => now(),
                'remote_delivery_status' => 'not_received',
            ]);
            $filas[] = $fila;
            $ids_nuevos[] = (int) $fila->id;
        }

        // Id de la última parte: a ella apuntan la operación y el caso si todo salió.
        $id_ultima = (int) $filas[$total - 1]->id;

        if (! $sincronizar) {
            // Ensayo sin WhatsApp: cero llamadas afuera; la marca de sincronizado es lo que las muestra.
            foreach ($filas as $fila) {
                $fila->synced_to_client_at = now();
                $fila->remote_delivery_status = null;
                $fila->save();
            }

            return ['delivery' => 'sent', 'last_message_id' => $id_ultima, 'sent_parts' => $total,
                'total_parts' => $total, 'extra_message_ids' => $ids_nuevos];
        }

        // Sincronización en orden: sync_message_to_client() marca synced_to_client_at en cada éxito.
        $enviadas = 0;
        foreach ($filas as $fila) {
            $sincronizada = false;
            try {
                $sincronizada = app(SupportClientSyncService::class)->sync_message_to_client($fila);
            } catch (\Throwable $exception) {
                // Un error del puente es una entrega no confirmada de esta parte, no una caída del envío.
                $sincronizada = false;
            }
            if (! $sincronizada) {
                break;
            }
            $enviadas++;
        }

        // Las partes que no llegaron quedan marcadas como no recibidas (la primera incluida, si fue ella).
        foreach ($filas as $indice => $fila) {
            if ($indice >= $enviadas) {
                $fila->remote_delivery_status = 'not_received';
                $fila->save();
            }
        }

        // Ninguna: igual que la pieza única, `unknown`. Algunas: `partial`, que se revisa a mano.
        $delivery = $enviadas === $total ? 'sent' : ($enviadas === 0 ? 'unknown' : 'partial');

        return ['delivery' => $delivery, 'last_message_id' => $id_ultima, 'sent_parts' => $enviadas,
            'total_parts' => $total, 'extra_message_ids' => $ids_nuevos];
    }

    /**
     * Parte el texto de una respuesta de Martín por sus líneas `---`, con el tope de MAX_PARTES_RESPUESTA.
     *
     * El separador es una línea con solo tres guiones (espacios alrededor permitidos), el mismo criterio
     * que la regex `\n\s*---\s*\n` del agente de leads. Las partes vacías se descartan; lo que pasa del
     * tope se pega a la última parte con un renglón en blanco.
     *
     * @param string $texto Texto completo.
     *
     * @return array<int, string> Una o más partes; un texto sin separadores devuelve una sola, recortada.
     */
    private function partes_de_la_respuesta(string $texto): array
    {
        // Sin separadores es una sola parte, sin tocarle los fines de línea.
        if (! SupportWhatsappOpenerService::tiene_separadores($texto)) {
            return [trim($texto)];
        }
        // Con separadores, `\r\n` pasa a `\n` para que una línea `---` con fin de línea de Windows también corte.
        $texto = SupportWhatsappOpenerService::normalizar_fines_de_linea($texto);

        // Trozos entre separadores, sin espacios de borde y sin vacíos.
        $trozos = preg_split('/^[ \t]*---[ \t]*$/m', $texto);
        $limpias = [];
        foreach ($trozos === false ? [$texto] : $trozos as $trozo) {
            $trozo = trim($trozo);
            if ($trozo !== '') {
                $limpias[] = $trozo;
            }
        }
        if (empty($limpias)) {
            return [trim($texto)];
        }

        // Tope duro: el prompt pide de una a cinco, pero es una instrucción a un modelo, no una garantía.
        if (count($limpias) > self::MAX_PARTES_RESPUESTA) {
            $sobrantes = array_splice($limpias, self::MAX_PARTES_RESPUESTA - 1);
            $limpias[] = implode("\n\n", $sobrantes);
        }

        return $limpias;
    }

    /**
     * Deja los separadores `---` de una respuesta listos para el envío.
     *
     * Elegible para partir: las partes se vuelven a unir con un separador canónico («renglón en blanco,
     * `---`, renglón en blanco»), que el opener de WhatsApp (`\n\s*---\s*\n`) y partes_de_la_respuesta()
     * parten igual. No elegible: el separador pasa a ser un renglón en blanco, sin huecos triples.
     *
     * @param string $texto    Texto con o sin separadores.
     * @param bool   $partible Si la respuesta puede salir en partes.
     *
     * @return string
     */
    private function preparar_separadores(string $texto, bool $partible): string
    {
        // Lo que no se parte no puede llevar "---" literal al cliente.
        if (! $partible) {
            return SupportWhatsappOpenerService::sin_separadores($texto);
        }

        return implode("\n\n---\n\n", $this->partes_de_la_respuesta($texto));
    }

    /**
     * Id de la última parte entregada, o el del mensaje mismo si la respuesta salió en una pieza.
     *
     * @param array<string, mixed>|null $result  Resultado de entregar_respuesta().
     * @param SupportMessage            $message Mensaje original (primera parte).
     *
     * @return int
     */
    private function id_de_la_ultima_parte(?array $result, SupportMessage $message): int
    {
        // Sin `last_message_id` (una pieza, plantilla, adjunto o un espía de test) vale el mensaje mismo.
        $ultimo = $result === null ? null : ($result['last_message_id'] ?? null);

        return $ultimo === null ? (int) $message->id : (int) $ultimo;
    }

    /**
     * Ids de las partes 2..N que creó el camino del sistema y que todavía no avisaron a la pantalla.
     *
     * @param array<string, mixed>|null $result Resultado de entregar_respuesta().
     *
     * @return array<int, int>
     */
    private function ids_de_partes_nuevas(?array $result): array
    {
        // Solo el camino del sistema (ERP o ensayo) devuelve esta clave; WhatsApp ya avisó al mandar.
        $ids = $result === null ? [] : ($result['extra_message_ids'] ?? []);

        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * Detalle de una entrega que no quedó confirmada entera, para la operación y la revisión de Lucas.
     *
     * @param SupportTicket             $ticket Ticket.
     * @param array<string, mixed>|null $result Resultado de entregar_respuesta(), o null si explotó.
     *
     * @return string
     */
    private function detalle_de_entrega_incierta(SupportTicket $ticket, ?array $result): string
    {
        // Dónde tiene que mirar Lucas antes de reintentar a mano.
        $donde = $ticket->source === 'erp' ? 'el chat del sistema' : 'WhatsApp';

        // Entrega en partes cortada a mitad: el cliente ya recibió algunas; se dice cuántas de cuántas.
        if ($result !== null && ($result['delivery'] ?? '') === 'partial') {
            return 'Entrega parcial: salieron ' . (int) ($result['sent_parts'] ?? 0) . ' de ' . (int) ($result['total_parts'] ?? 0)
                . ' partes de la respuesta; las demás quedaron en el hilo marcadas como no enviadas. Revisá '
                . $donde . ' antes de reintentar manualmente.';
        }

        return 'Entrega no confirmada. Revisá ' . $donde . ' antes de reintentar manualmente.';
    }

    private function sincronizar_cierre_en_sistema(SupportTicket $ticket): void
    {
        if ($ticket->source === 'erp') {
            DB::afterCommit(function () use ($ticket) {
                app(SupportClientSyncService::class)->sync_ticket_to_client($ticket, true);
            });
        }
    }

    private function request_attention(SupportTicket $ticket): void
    {
        $ticket->support_attention_enabled = true;
        $ticket->save();
    }

    private function prepare_approval(SupportTicket $ticket, SupportCodexCase $case, SupportCodexOperation $operation, array $input, ?array $attachment): void
    {
        if (SupportTourService::version_habilita_oferta($ticket) !== true) {
            $input['body'] = SupportTourService::quitar_invitacion($input['body']);
        }
        if ($input['action'] === 'cerrar' && mb_stripos($input['body'], 'de nada') === false) {
            $input['body'] = 'De nada! ' . trim($input['body']);
        }
        if ($input['action'] === 'responder' && $attachment === null && ! isset($input['upgrade_proposal']) && ! isset($input['upgrade_reconfirmation'])
            && ! isset($input['mission_progress_hash'])
            && SupportTourService::version_habilita_oferta($ticket) === true) {
            $oferta = SupportTourService::preparar_oferta($ticket, SupportMessage::find($input['expected_message_id']),
                trim($input['body']), ! empty($input['usage_answer']));
            if ($oferta !== null) {
                $input['body'] = $oferta;
                $input['_tour_en_borrador'] = true;
            }
        }
        $draft_service = app(SupportAiSuggestionDraftService::class);
        $prepare = null;
        if ($attachment !== null) {
            $prepare = function (SupportMessage $draft) use ($attachment) {
                app(SupportCodexOutboundAttachment::class)->persist($draft, $attachment);
            };
            $input['requires_attachment'] = true;
        }
        try {
            $draft = $draft_service->create_draft($ticket, trim($input['body']), 0, $prepare);
        } catch (\RuntimeException $exception) {
            if ($attachment === null) {
                throw $exception;
            }
            $draft_service->clear_ticket_pending_state($ticket);
            $operation->status = 'cancelled';
            $operation->detail = 'No se pudo preparar el adjunto del borrador. No se envió ningún mensaje.';
            $operation->save();
            return;
        }
        $operation->message_id = (int) $draft->id;
        $operation->status = 'awaiting_approval';
        // No se guarda la reserva: la aprobación es humana y revalida el mensaje actual.
        unset($input['lease_token']);
        $operation->approval_payload = $input;
        $operation->detail = 'La respuesta está lista y espera tu aprobación en este ticket.';
        $operation->save();
        $case->lease_hash = null;
        $case->lease_expires_at = null;
        $case->save();
        try {
            app(SupportAttentionNotificationService::class)->registrar((int) $ticket->id);
        } catch (\Throwable $exception) {
            // El conciliador recupera la push; nunca se pierde el borrador por la cola.
            \Illuminate\Support\Facades\Log::warning('Soporte: aviso de aprobación pendiente de recuperación.', ['ticket_id' => $ticket->id]);
        }
        SupportTicketUpdated::dispatch((int) $ticket->id);
    }

    public function invalidate_stale_approval(SupportTicket $ticket): void
    {
        $last = $this->last_real_message((int) $ticket->id);
        $pending = SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('status', 'awaiting_approval')->first();
        if ($pending !== null && isset($pending->approval_payload['mission_progress_hash'])) {
            $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
            if (isset($pending->approval_payload['mission_id'])) { $case = $this->mission_for_input((int) $ticket->id, $case, $pending->approval_payload)->project($case); }
            $progress = SupportCodexMissionProgress::current_for($ticket, $case);
            $state = $progress === null ? null : (SupportCodexMissionFixEvidence::current_for($ticket, $case) !== null ? 'integrada' : $progress->payload['estado']);
            if ($progress === null || ($pending->approval_payload['mission_progress_state'] ?? null) !== $state
                || ! hash_equals($progress->progress_hash, $pending->approval_payload['mission_progress_hash'])) {
                $this->cancel_approvals($ticket, 'El avance cambió; se descartó el aviso anterior sin enviarlo.');
                return;
            }
        }
        if ($pending !== null && ($last === null || (int) $last->id !== (int) $pending->expected_message_id || $ticket->status !== 'open')) {
            $this->cancel_approvals($ticket, 'La conversación cambió; se descartó la respuesta anterior.');
        }
    }

    public function cancel_approvals(SupportTicket $ticket, string $reason): void
    {
        SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('status', 'awaiting_approval')
            ->update(['status' => 'cancelled', 'detail' => $reason, 'approval_payload' => null]);
        app(SupportAiSuggestionDraftService::class)->clear_ticket_pending_state($ticket);
    }

    public function discard_draft(int $message_id): void
    {
        DB::transaction(function () use ($message_id) {
            $found = SupportCodexOperation::where('message_id', $message_id)->firstOrFail();
            $ticket = SupportTicket::whereKey($found->support_ticket_id)->lockForUpdate()->firstOrFail();
            $operation = SupportCodexOperation::whereKey($found->id)->lockForUpdate()->first();
            if ($operation->status !== 'awaiting_approval') {
                $this->fail(409, 'operation_conflict', 'Ese borrador ya fue tomado o descartado.');
            }
            $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->lockForUpdate()->firstOrFail();
            // Descartar es la decisión humana sobre ese entrante, no una orden de generar lo mismo otra vez.
            $case->handled_message_id = max((int) $case->handled_message_id, (int) $operation->expected_message_id);
            $case->save();
            SupportCodexMissionProgress::where('support_codex_operation_id', $operation->id)
                ->whereNull('announced_at')->update(['dismissed_at' => now()]);
            $this->cancel_approvals($ticket, 'Lucas descartó el borrador sin enviarlo.');
            SupportTicketUpdated::dispatch((int) $ticket->id);
        });
    }

    private function assert_approval_action(SupportTicket $ticket, SupportCodexCase $case, array $input): void
    {
        $this->assert_mission_progress_reply($ticket, $case, $input);
        $this->assert_mission_allows_action($case, $input['action'], isset($input['mission_id']) ? (int) $input['mission_id'] : null);
        if ($input['action'] === 'cerrar') {
            $this->assert_upgrade_allows_closure($ticket, $case);
            $this->assert_importacion_cerrable($ticket);
            $this->assert_confirmation($ticket, $case, $input, empty($input['_inferred_closure']));
        }
    }

    private function assert_mission_allows_action(SupportCodexCase $case, string $action, ?int $mission_id = null): void
    {
        if ($this->mission_blocks_action($case, $action, $mission_id)) {
            $this->fail(409, 'mission_pending', 'No se puede anunciar resuelta una misión que todavía no se ejecutó.');
        }
    }

    private function mission_blocks_action(SupportCodexCase $case, string $action, ?int $mission_id = null): bool
    {
        if ($mission_id !== null) {
            $selected = $this->mission_for_input((int) $case->support_ticket_id, $case, ['mission_id' => $mission_id]);
            $case = $selected->project($case);
            if ((int) $case->delivery_notice_mission_id !== $mission_id) { $case->delivery_notice_mission_id = null; }
            if ($action === 'solicitar_confirmacion' && $selected->delivery_verified_at !== null) { return false; }
        }
        if ($case->delivery_notice_mission_id !== null) {
            $notice = SupportCodexMission::where('support_ticket_id', $case->support_ticket_id)->find($case->delivery_notice_mission_id);
            if ($notice !== null && $notice->delivery_verified_at !== null) {
                if ($action === 'solicitar_confirmacion') { return false; }
                if ($action === 'cerrar') { return SupportCodexMission::where('support_ticket_id', $case->support_ticket_id)->where('mission_type', 'bug')->whereNull('delivery_verified_at')->exists(); }
            }
        }
        if ($action === 'cerrar' && SupportCodexMission::where('support_ticket_id', $case->support_ticket_id)->where('mission_type', 'bug')
            ->where('mission_hash', '!=', hash('sha256', (string) $case->mission))->whereNull('delivery_verified_at')->exists()) { return true; }
        $mission = $case->mission_lifecycle();
        return ($mission !== null || $case->state === 'mission_pending')
            && ($action === 'solicitar_confirmacion' || ($action === 'cerrar' && ($mission['status'] ?? null) !== 'started'));
    }

    private function assert_upgrade_allows_closure(SupportTicket $ticket, SupportCodexCase $case): void
    {
        if ($this->upgrade_blocks_closure($ticket, $case)) {
            $this->fail(409, 'upgrade_in_progress', 'Hay una actualización acordada o en curso; el ticket debe seguir abierto hasta que termine.');
        }
    }

    private function upgrade_blocks_closure(SupportTicket $ticket, SupportCodexCase $case): bool
    {
        $agreements = SupportCodexUpgradeAgreement::where('support_ticket_id', $ticket->id)->whereNotNull('accepted_at');
        return (clone $agreements)->where('ends_at_utc', '>', now()->utc()->toDateTimeString())->exists()
            || SupportCodexScheduledUpgrade::whereIn('agreement_id', (clone $agreements)->select('id'))
                ->whereIn('status', array_merge(SupportCodexScheduledUpgrade::EXECUTING, [
                    SupportCodexScheduledUpgrade::SCHEDULED, 'waiting_confirmation', SupportCodexScheduledUpgrade::VERIFICATION_PENDING,
                ]))->exists()
            || DB::table('support_codex_release_claims')->whereIn('agreement_id', $agreements->select('id'))->whereNotNull('active_key')->exists();
    }

    private function assert_importacion_cerrable(SupportTicket $ticket): void
    {
        $en_proceso = app(PruebaImportacionService::class)->estado_en_ticket($ticket)['en_proceso'];
        if ($en_proceso !== false) {
            $mensaje = $en_proceso ? 'Hay una importación en curso en este ticket.' : 'Todavía no se pudo confirmar si la importación terminó.';
            $this->fail(409, 'trial_import_pending', $mensaje . ' Dejá abierta la conversación.');
        }
    }

    public function approve_draft(int $message_id, ?string $body, int $admin_id): array
    {
        // El primer commit reserva el único intento antes de tocar WhatsApp: dos clics no envían dos veces.
        $operation = DB::transaction(function () use ($message_id, $body, $admin_id) {
            $found = SupportCodexOperation::where('message_id', $message_id)->firstOrFail();
            $ticket = SupportTicket::whereKey($found->support_ticket_id)->lockForUpdate()->firstOrFail();
            $operation = SupportCodexOperation::whereKey($found->id)->lockForUpdate()->first();
            if ($operation->status !== 'awaiting_approval') {
                return $operation;
            }
            $last = $this->last_real_message((int) $ticket->id);
            if ($ticket->status !== 'open' || ! $ticket->claude_auto_reply || $last === null
                || ! $ticket->mensaje_confiable_para_codex($last)
                || (int) $last->id !== (int) $operation->expected_message_id) {
                $this->fail(409, 'stale_message', 'Cambió la conversación o el agente está apagado; no se envió el borrador.');
            }
            if (! $this->puede_entregar($ticket)) {
                $this->fail(422, 'window_expired', 'Venció la ventana de WhatsApp; el borrador no se envió.');
            }
            $message = SupportMessage::whereKey($message_id)->where('is_ai_suggestion_draft', true)->firstOrFail();
            $input = $operation->approval_payload;
            $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->lockForUpdate()->firstOrFail();
            $final = $body === null ? trim($message->body) : trim($body);
            if ($final === '') {
                $this->fail(422, 'invalid_body', 'El mensaje no puede quedar vacío.');
            }
            if (! empty($input['_inferred_closure']) && ! $this->is_closing_farewell($final)) {
                $input['action'] = 'responder';
                $operation->action = 'responder';
                unset($input['confirmation_message_id'], $input['_inferred_closure']);
            }
            if ($input['action'] === 'escalar' && ! empty($input['close_on_mission_start']) && $final !== trim($message->body)) {
                $input['close_on_mission_start'] = false;
            }
            $this->assert_feature_scope($ticket, $input);
            app(SupportUpgradeReconfirmationService::class)->assert_reply($ticket, array_replace($input, ['body' => $final]));
            $this->assert_approval_action($ticket, $case, $input);
            if (isset($input['upgrade_proposal'])) {
                // Mismo freno que en reply(): con `---` la confirmación exacta del dueño no coincidiría nunca.
                if (SupportWhatsappOpenerService::tiene_separadores($final)) {
                    $this->fail(422, 'proposal_with_separators', 'Una propuesta de actualización sale en un solo mensaje: quitá las líneas --- del texto.');
                }
                if ($final !== $input['body']) {
                    $this->fail(422, 'proposal_text_changed', 'El texto de una propuesta de actualización debe conservar su horario exacto.');
                }
                app(SupportCodexUpgradeAgreementService::class)->assert_valid_proposal($ticket, $case, $input['upgrade_proposal']);
            }
            if (! empty($input['requires_attachment'])) {
                if (mb_strlen($final) > SupportCodexOutboundAttachment::MAX_CAPTION_LENGTH) {
                    $this->fail(422, 'invalid_attachment_caption', 'El texto del adjunto admite hasta 1024 caracteres.');
                }
                $this->assert_approval_attachment($message);
            }
            if ($input['action'] === 'responder' && empty($input['requires_attachment']) && ! isset($input['upgrade_proposal'])
                && ! isset($input['upgrade_reconfirmation'])) {
                if (SupportTourService::version_habilita_oferta($ticket) !== true) {
                    $final = SupportTourService::quitar_invitacion($final);
                    $message->erp_auto_reply = null;
                }
                $uso_confirmado = ! empty($input['usage_answer']) && $final === trim($message->body);
                if (! empty($input['_tour_en_borrador'])) {
                    $final = SupportTourService::quitar_invitacion($final);
                }
                if (SupportTourService::version_habilita_oferta($ticket) === true) {
                    $oferta = SupportTourService::preparar_oferta($ticket, $last, $final, $uso_confirmado);
                    if ($oferta !== null) {
                        $final = $oferta;
                        $message->erp_auto_reply = ['tour_requested' => true];
                    }
                }
            }
            // Mismo criterio que reply() para los separadores `---`: un texto puro sale en partes; con adjunto,
            // propuesta de actualización, aviso de avance o invitación a Robotito, en una sola pieza. Hasta el
            // 13/11/2026 acá no se tocaban, y el opener partía en tres con la operación en la primera parte.
            $partible = empty($input['requires_attachment']) && ! isset($input['upgrade_proposal']) && ! isset($input['upgrade_reconfirmation'])
                && ! isset($input['mission_progress_hash']) && ! isset($input['tour_invitation'])
                && empty($input['tour_requested']) && ($message->erp_auto_reply['tour_requested'] ?? false) !== true;
            $final = $this->preparar_separadores($final, $partible);
            // La comparación con el borrador se hace con el borrador normalizado igual: reacomodar el
            // separador no es una corrección de Lucas y no debe quedar como tal en ai_original_body.
            if ($this->preparar_separadores(trim((string) $message->body), $partible) !== $final) {
                $message->ai_original_body = $message->body;
            }
            $message->body = $final;
            $message->sender_admin_id = $admin_id;
            $message->ai_auto_send_at = null;
            $message->save();
            $input['body'] = $final;
            $operation->approval_payload = $input;
            $operation->status = 'sending';
            $operation->detail = null;
            $operation->save();
            return $operation;
        });
        if ($operation->status !== 'sending' || ! $operation->wasChanged('status')) {
            return $this->operation_result($operation);
        }
        return DB::transaction(function () use ($operation) {
            $ticket = SupportTicket::whereKey($operation->support_ticket_id)->lockForUpdate()->firstOrFail();
            $operation = SupportCodexOperation::whereKey($operation->id)->lockForUpdate()->first();
            if ($operation->status !== 'sending') {
                return $this->operation_result($operation);
            }
            $last = $this->last_real_message((int) $ticket->id);
            $message = SupportMessage::findOrFail($operation->message_id);
            // La fila sigue siendo borrador hasta completar todas las validaciones del envío.
            if ($ticket->status !== 'open' || ! $ticket->claude_auto_reply || $last === null
                || ! $ticket->mensaje_confiable_para_codex($last)
                || (int) $last->id !== (int) $operation->expected_message_id
                || ! $this->puede_entregar($ticket)) {
                $operation->status = 'cancelled';
                $operation->detail = 'La conversación cambió antes del envío aprobado; no se envió.';
                $operation->save();
                return $this->operation_result($operation);
            }
            $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->lockForUpdate()->firstOrFail();
            $input = $operation->approval_payload;
            try {
                $this->assert_approval_action($ticket, $case, $input);
                if (isset($input['upgrade_proposal'])) {
                    app(SupportCodexUpgradeAgreementService::class)->assert_valid_proposal($ticket, $case, $input['upgrade_proposal']);
                }
                if (! empty($input['requires_attachment'])) {
                    $this->assert_approval_attachment($message);
                }
            } catch (HttpException $exception) {
                // Un rechazo conocido previo a la red no es una entrega incierta.
                $operation->status = 'cancelled';
                $operation->detail = 'La acción dejó de ser válida antes del envío; no se envió.';
                $operation->save();
                return $this->operation_result($operation);
            }
            $message->is_ai_suggestion_draft = false;
            $message->save();
            $result = null;
            try {
                $result = $this->entregar_respuesta($ticket, $message);
            } catch (\Throwable $exception) {
                $message->remote_delivery_status = 'not_received';
                $message->save();
            }
            if ($result !== null && ($result['delivery'] ?? '') === 'sent') {
                $operation->status = 'sent';
                // 🔴 Igual que en reply(): con partes, la operación y el caso pasan a la ÚLTIMA parte. Antes del
                // envío la operación apuntaba al borrador (la primera parte), que es como la encuentra la aprobación.
                $operation->message_id = $this->id_de_la_ultima_parte($result, $message);
                SupportCodexMissionProgress::announced_by($operation);
                $case->handled_message_id = (int) $operation->expected_message_id;
                $case->last_reply_id = (int) $operation->message_id;
                $this->apply_action($ticket, $case, $input);
            } else {
                // `partial` cae acá igual que `unknown`: revisión humana, sin reintento ciego.
                $operation->status = 'unknown';
                $operation->detail = $this->detalle_de_entrega_incierta($ticket, $result);
                $case->state = 'manual_review';
                $case->review_reason = $operation->detail;
                $case->review_requested_message_id = null;
                $this->request_attention($ticket);
            }
            $message->delivered_at = now();
            $message->save();
            $case->save();
            $operation->approval_payload = null;
            $operation->save();
            $ticket->ai_pending_suggestion = null;
            $ticket->ai_suggestion_send_at = null;
            $ticket->save();
            try {
                if (! empty($input['requires_attachment'])) {
                    SupportMessageReceived::dispatch_after_commit((int) $message->id);
                } else {
                    SupportMessageReceived::dispatch((int) $message->id);
                }
                // Partes 2..N creadas por el camino del sistema (ERP o ensayo); las de WhatsApp ya se avisaron.
                foreach ($this->ids_de_partes_nuevas($result) as $id_parte) {
                    SupportMessageReceived::dispatch($id_parte);
                }
                SupportTicketUpdated::dispatch((int) $ticket->id);
            } catch (\Throwable $exception) {
                // El envío ya fue aceptado: realtime no puede revertir el resultado durable.
            }
            return $this->operation_result($operation);
        });
    }

    private function assert_approval_attachment(SupportMessage $message): void
    {
        $attachment = $message->attachments()->first();
        if ($attachment === null || ! SupportCodexOutboundAttachment::is_private($attachment)
            || SupportCodexOutboundAttachment::resolve_private($attachment) === null) {
            $this->fail(422, 'missing_attachment', 'El adjunto del borrador no está disponible.');
        }
    }

    private function apply_action(SupportTicket $ticket, SupportCodexCase $case, array $input): void
    {
        /* La revisión que pidió el propio agente ya no aplica (contrato C3, misión martin-descripcion-y-actualizaciones):
         * con el envío confirmado se apaga el rojo. Nunca un bloqueo técnico ni una pausa de Lucas: esos no tienen
         * `review_requested_message_id` y `is_agent_requested_review()` da false. */
        if (! empty($input['review_resolved']) && $case->is_agent_requested_review()) {
            $case->review_reason = null;
            $case->review_requested_message_id = null;
            $ticket->support_attention_enabled = false;
            $ticket->save();
        }
        if (! empty($input['_delivery_confirmation']) && $input['action'] === 'responder') {
            $case->delivery_notice_mission_id = null;
            $case->state = trim((string) $case->mission) !== '' ? 'mission_pending' : 'ready';
        }
        if (! empty($input['_follow_up']) && in_array($input['action'], ['responder', 'solicitar_confirmacion'], true)) {
            $case->follow_up_sent = true;
            $case->confirmation_due_at = null;
        } elseif ($input['action'] === 'solicitar_confirmacion') {
            if ($case->state === 'mission_pending' && $this->mission_blocks_action($case, 'solicitar_confirmacion', isset($input['mission_id']) ? (int) $input['mission_id'] : null)) {
                $this->fail(409, 'mission_pending', 'Una misión pendiente no puede anunciarse como resuelta.');
            }
            $case->state = 'awaiting_confirmation';
            // Una sola pregunta por solución: el silencio conserva el pendiente sin perseguir al cliente.
            $case->confirmation_due_at = null;
            $case->follow_up_sent = false;
        } elseif ($input['action'] === 'cerrar') {
            $ticket->support_attention_enabled = false;
            $case->state = 'closed';
            $case->delivery_notice_mission_id = null;
            $case->close_on_mission_start = false;
            $case->review_reason = null;
            $case->review_requested_message_id = null;
            $case->confirmation_due_at = null;
            $ticket->status = 'closed';
            $ticket->closed_at = now();
            $ticket->escalated_at = null;
            $ticket->escalation_reason = null;
            $ticket->save();
            $this->sincronizar_cierre_en_sistema($ticket);
        } elseif ($input['action'] === 'pedir_revision') {
            $this->request_attention($ticket);
            // Una urgencia humana no exige inventar una misión; si ya existe, se conserva.
            $case->state = 'manual_review';
            $case->review_reason = trim($input['review_reason']);
            $case->review_requested_message_id = $case->last_reply_id;
            $case->confirmation_due_at = null;
        } elseif ($input['action'] === 'escalar') {
            SupportCodexMission::capture($case);
            $mission = trim($input['mission']);
            if ((string) $case->mission !== $mission) {
                $case->mission_thread_id = null;
                $case->mission_started_at = null;
                $case->local_mission_request_id = null;
                $case->local_mission_claim_token = null;
                $case->close_on_mission_start = false;
            }
            if (isset($input['close_on_mission_start'])) {
                $case->close_on_mission_start = (bool) $input['close_on_mission_start'];
            }
            $case->state = 'mission_pending';
            $case->mission = $mission;
            $known = SupportCodexMission::where('support_ticket_id', $ticket->id)->where('mission_hash', hash('sha256', $mission))->first();
            if ($known !== null) {
                $case->mission_thread_id = $known->mission_thread_id;
                $case->mission_started_at = $known->mission_started_at;
                $case->local_mission_request_id = $known->local_mission_request_id;
                $case->local_mission_claim_token = $known->local_mission_claim_token;
            }
            $case->save();
            // Un acuse posterior no cambia el pedido ya registrado por el carril independiente.
            if ($known === null || $known->feature_dispatch_key === null) {
                $evidencia = [];
                if ($case->mission_started_at === null) {
                    $evidencia = [
                        'origin_message_id' => $input['origin_message_id'] ?? null,
                        'escalation_operation_id' => SupportCodexOperation::where('operation_id', $input['operation_id'])->value('id'),
                    ];
                }
                SupportCodexMission::capture($case, array_filter($evidencia + [
                    'mission_type' => $input['mission_type'] ?? null, 'scope_confirmed_message_id' => $input['scope_confirmed_message_id'] ?? null,
                ], function ($value) { return $value !== null; }));
            }
            $case->confirmation_due_at = null;
            $ticket->escalated_at = now();
            $ticket->escalation_reason = $case->mission_started_at !== null
                ? 'Misión iniciada en Codex; pendiente de corrección verificada.'
                : 'Misión pendiente de inicio en Codex.';
            $ticket->save();
        } elseif ($case->state !== 'mission_pending') {
            $case->state = 'ready';
            $case->confirmation_due_at = null;
        }
    }

    public function release(int $id, array $input): array
    {
        return DB::transaction(function () use ($id, $input) {
            $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
            $case = SupportCodexCase::where('support_ticket_id', $id)->lockForUpdate()->first();
            $this->assert_lease($case, $input['lease_token']);
            if (! empty($input['thread_id'])) {
                $this->bind_thread($case, $input['thread_id']);
            }
            if (! empty($input['manual_review'])) {
                $case->state = 'manual_review';
                $case->review_reason = mb_substr((string) ($input['reason'] ?? 'Atención humana requerida.'), 0, 500);
                $case->review_requested_message_id = null;
                $this->request_attention($ticket);
            }
            $case->lease_hash = null;
            $case->lease_expires_at = null;
            $case->save();
            return ['released' => true];
        });
    }

    /**
     * Carril «no necesita respuesta» (contrato C1, misión martin-descripcion-y-actualizaciones, 25/11/2026).
     *
     * Martín da por atendido el último entrante sin escribirle al cliente (un acuse, un «ok»): queda registrado
     * con su motivo, se suelta la reserva y el ticket no se vuelve a disparar hasta un mensaje nuevo del cliente.
     * 🔴 No toca `support_attention_enabled` ni el estado del caso: no responder no es motivo para poner rojo
     * (antes, dos turnos vacíos terminaban en revisión manual) ni para sacar un rojo que ya estaba.
     *
     * @param int                  $id    Id del ticket.
     * @param array<string, mixed> $input lease_token, expected_message_id, reason, execution_id?, thread_id?
     *
     * @return array{registered: bool, replayed: bool, ticket: array<string, mixed>}
     */
    public function no_reply(int $id, array $input): array
    {
        return DB::transaction(function () use ($id, $input) {
            $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
            $case = SupportCodexCase::where('support_ticket_id', $id)->lockForUpdate()->first();
            $expected = (int) $input['expected_message_id'];
            // Quién trae la reserva vigente es un pedido NUEVO (otra ejecución), no la repetición de uno viejo:
            // la primera vez la reserva se suelta, así que un reintento real nunca la tiene.
            $holds_lease = $this->holds_current_lease($case, (string) $input['lease_token']);
            // Repetición del mismo pedido (el monitor reintenta tras un corte): ya no hay reserva que validar
            // porque la primera vez se soltó; se devuelve lo registrado sin cambiar nada.
            if (! $holds_lease && $case !== null && $case->no_reply_message_id !== null && (int) $case->no_reply_message_id === $expected
                && (int) $case->handled_message_id >= $expected) {
                return ['registered' => true, 'replayed' => true, 'ticket' => $this->context($ticket, $case)];
            }
            // Repetición de un silencio ya registrado sobre este mismo mensaje y esta misma huella: no extiende el tope.
            if (! $holds_lease && $case !== null && $case->quiet_until !== null && $case->quiet_until->isFuture()) {
                $quiet_last = $this->last_real_message($id);
                if ($quiet_last !== null && (int) $quiet_last->id === $expected
                    && hash_equals((string) $case->quiet_key, $this->quiet_key_for($ticket, $case, $quiet_last))) {
                    return ['registered' => true, 'replayed' => true, 'ticket' => $this->context($ticket, $case)];
                }
            }
            $this->assert_managed($ticket);
            $this->assert_lease($case, (string) $input['lease_token']);
            if (in_array($case->state, ['manual_review', 'closed'], true) || $this->has_unfinished_operation($id)) {
                $this->fail(409, 'manual_review', 'La atención está pausada y requiere revisión.');
            }
            $last = $this->last_real_message($id);
            if ($last === null || (int) $last->id !== $expected || ! $ticket->mensaje_confiable_para_codex($last)) {
                $this->fail(409, 'stale_message', 'Llegó un mensaje más nuevo; volvé a leer la conversación.');
            }
            // El monitor real anuncia siempre progreso y verificación; la coordinación de horarios está apagada.
            $reason = $this->pending_reason_for($ticket, $case, $last, true, true, true);
            $is_quiet_reason = $reason !== null && in_array($reason, self::QUIET_REASONS, true) && ! $this->has_unattended_inbound($case, $last);
            if ($reason !== 'inbound' && ! $is_quiet_reason) {
                $this->fail(409, 'not_pending', 'No hay un entrante del cliente sin atender para dar por respondido.');
            }
            if (! empty($input['thread_id'])) {
                $this->bind_thread($case, $input['thread_id']);
            }
            if ($reason === 'inbound') {
                $case->handled_message_id = max((int) $case->handled_message_id, $expected);
                $case->no_reply_message_id = $expected;
                $case->no_reply_reason = mb_substr(trim((string) $input['reason']), 0, 300);
            } else {
                // Silencio: no toca lo atendido ni el estado (así `mission_completed` y los demás motivos se
                // detectan igual que hoy); sólo recuerda la huella del estado actual y hasta cuándo callar.
                $case->quiet_reason = $reason;
                $case->quiet_note = mb_substr(trim((string) $input['reason']), 0, 300);
                $case->quiet_key = $this->quiet_key_for($ticket, $case, $last);
                $case->quiet_until = now()->addHours(self::QUIET_HOURS);
            }
            $case->lease_hash = null;
            $case->lease_expires_at = null;
            $case->save();

            return ['registered' => true, 'replayed' => false, 'ticket' => $this->context($ticket, $case)];
        });
    }

    public function pause_for_human(SupportTicket $ticket): void
    {
        if (! SupportCodexSettings::manages($ticket)) {
            return;
        }
        DB::transaction(function () use ($ticket) {
            SupportTicket::where('id', $ticket->id)->lockForUpdate()->first();
            $this->cancel_approvals($ticket, 'Lucas respondió desde el admin.');
            $case = SupportCodexCase::firstOrCreate(['support_ticket_id' => $ticket->id]);
            // Una respuesta humana cede este turno. Solo la apertura fallida conocida admite
            // recuperación; una entrega incierta o una conciliación mantienen su bloqueo.
            if ($case->state !== 'manual_review' || $this->is_human_reply_pause($case) || $case->is_agent_requested_review()
                || ($this->is_dispatch_review($case) && ! $this->has_unfinished_operation((int) $ticket->id))) {
                $case->state = 'manual_review';
                $case->review_reason = SupportCodexCase::HUMAN_REPLY_REVIEW_REASON;
                $last = $this->last_real_message($ticket->id);
                $case->expected_message_id = $last ? (int) $last->id : null;
            }
            $case->review_requested_message_id = null;
            $case->lease_hash = null;
            $case->lease_expires_at = null;
            $case->save();
        });
    }

    /**
     * El interruptor devuelve la atención cedida a Lucas, sin revivir un turno viejo.
     * El llamador debe estar en una transacción con el ticket bloqueado, igual que claim/reply.
     */
    public function agent_toggled(SupportTicket $ticket): void
    {
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->lockForUpdate()->first();
        if ($case === null) {
            return;
        }
        if (! $ticket->claude_auto_reply) {
            // El chequeo del flag solo no alcanza: apagado y encendido rápidos permitirían
            // que un agente anterior mande después de que Lucas retomó la conversación.
            $case->lease_hash = null;
            $case->lease_expires_at = null;
            $case->save();
            return;
        }
        if (! SupportCodexSettings::manages($ticket) || $ticket->status !== 'open'
            || $case->state !== 'manual_review'
            || $case->review_reason !== SupportCodexCase::HUMAN_REPLY_REVIEW_REASON
            || ! empty($case->mission) || $this->has_unfinished_operation($ticket->id)
            || ($case->lease_expires_at !== null && $case->lease_expires_at->isFuture())) {
            return;
        }
        $last = $this->last_real_message($ticket->id);
        if ($last === null || $last->sender_type !== 'user'
            || (int) $last->id <= (int) $case->handled_message_id) {
            return;
        }
        // No usar resume(): marca el último mensaje como atendido y perdería la consulta
        // que llegó mientras Lucas tenía el agente apagado (caso SanBlas, 26/10/2026).
        $case->state = 'ready';
        $case->review_reason = 'Lucas encendió el agente para atender la consulta pendiente.';
        $case->save();
    }

    /** El clic pide trabajo durable; nunca fabrica una respuesta ni consume el entrante. */
    public function request_manual_attention(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
            $case = SupportCodexCase::where('support_ticket_id', $id)->lockForUpdate()->first();
            $result = function (string $status, string $code, string $message) {
                return ['status' => $status, 'code' => $code, 'message' => $message];
            };
            if (! SupportCodexSettings::manages($ticket) || $ticket->status !== 'open'
                || ! $ticket->claude_auto_reply) {
                return $result('blocked', 'agent_disabled', 'Bloqueado: el agente está apagado o el ticket no está habilitado para Codex.');
            }
            $this->invalidate_stale_approval($ticket);
            $operation = SupportCodexOperation::where('support_ticket_id', $id)
                ->whereNotIn('status', ['sent', 'reconciled_sent', 'reconciled_not_sent', 'cancelled'])
                ->orderByDesc('created_at')->first();
            if ($operation !== null) {
                return $operation->status === 'awaiting_approval'
                    ? $result('awaiting_approval', 'approval_required', 'Pendiente de aprobación: revisá el borrador de Martín en la conversación.')
                    : $result('blocked', 'unfinished_operation', 'Bloqueado: hay un envío en curso o incierto que debe conciliarse antes de reintentar.');
            }
            if ($case !== null && $case->lease_expires_at !== null && $case->lease_expires_at->isFuture()) {
                return $result('in_progress', 'active_lease', 'En curso: Martín ya está atendiendo este ticket desde Codex.');
            }
            $last = $this->last_real_message($id);
            if ($last === null || $last->sender_type !== 'user'
                || ($case !== null && (int) $last->id <= (int) $case->handled_message_id)) {
                return $result('blocked', 'no_pending_inbound', 'Sin consulta pendiente: el último mensaje ya fue atendido o es una respuesta del equipo.');
            }
            if (! $ticket->mensaje_confiable_para_codex($last)) {
                return $result('blocked', 'inbound_not_verified', 'El origen del último mensaje del sistema no está verificado. Requiere atención humana.');
            }
            if (! $this->puede_entregar($ticket)) {
                return $result('blocked', 'whatsapp_window_closed', 'Bloqueado: venció la ventana de WhatsApp; hace falta un nuevo mensaje del cliente o una plantilla aprobada.');
            }
            $can_resume_human_pause = $case !== null && $this->is_human_reply_pause($case) && empty($case->mission);
            if ($this->pending_reason($ticket, $case) === null && ! $can_resume_human_pause) {
                return $result('blocked', 'review_required', 'Bloqueado: el ticket tiene una misión o revisión pendiente que requiere intervención.');
            }
            // Reutilizamos el estado que consulta pending. No usar resume(): consumiría el
            // entrante; tampoco liberar una revisión técnica ni una reserva del monitor.
            if ($case === null || $can_resume_human_pause) {
                $case = $case ?: new SupportCodexCase(['support_ticket_id' => $id]);
                $case->state = 'ready';
                $case->review_reason = null;
                $case->save();
            }
            return $result('queued', 'pending_inbound', 'En cola: Martín tomará la consulta pendiente en la próxima consulta del monitor de Codex.');
        });
    }

    public function assert_current(SupportTicket $ticket, array $input, bool $check_unfinished = true): SupportCodexCase
    {
        $this->assert_managed($ticket);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->lockForUpdate()->first();
        $this->assert_lease($case, $input['lease_token']);
        $last = $this->last_real_message($ticket->id);
        if ($last === null || (int) $last->id !== (int) $input['expected_message_id']
            || (int) $case->expected_message_id !== (int) $last->id || ! $ticket->mensaje_confiable_para_codex($last)) {
            $this->fail(409, 'stale_message', 'Cambió la conversación; se descarta la respuesta vieja.');
        }
        if (in_array($case->state, ['manual_review', 'closed'], true)
            || ($check_unfinished && $this->has_unfinished_operation($ticket->id))) {
            $this->fail(409, 'manual_review', 'La atención está pausada y requiere revisión.');
        }
        $this->assert_mission_progress_reply($ticket, $case, $input);
        if ($case->state === 'mission_pending' || ! $check_unfinished || $input['action'] === 'solicitar_confirmacion') {
            $this->assert_mission_allows_action($case, $input['action'], isset($input['mission_id']) ? (int) $input['mission_id'] : null);
        }
        if ($input['action'] === 'cerrar') {
            $this->assert_upgrade_allows_closure($ticket, $case);
            $this->assert_importacion_cerrable($ticket);
        }
        return $case;
    }

    /** Retomar es una acción expresa de Lucas; no vuelve a procesar mensajes viejos. */
    public function resume(int $id, array $input, string $origen = 'Retomado por Lucas'): array
    {
        return DB::transaction(function () use ($id, $input, $origen) {
            $ticket = SupportTicket::where('id', $id)->lockForUpdate()->findOrFail($id);
            $this->assert_managed($ticket);
            $case = SupportCodexCase::firstOrCreate(['support_ticket_id' => $id]);
            if ($case->lease_expires_at !== null && $case->lease_expires_at->isFuture()) {
                $this->fail(423, 'lease_busy', 'Hay una atención en curso; no se pisa.');
            }
            if ($this->has_unfinished_operation($id)) {
                $this->fail(409, 'delivery_unknown', 'Primero conciliá el envío ambiguo; retomar no autoriza reenviarlo.');
            }
            $last = $this->last_real_message($id);
            if ($last === null || (int) $last->id !== (int) $input['expected_message_id']
                || ! $ticket->mensaje_confiable_para_codex($last)) {
                $this->fail(409, 'stale_message', 'Cambió la conversación.');
            }
            if (! empty($input['continue_pending'])) {
                if (! empty($input['request_confirmation'])) {
                    $this->fail(422, 'incompatible_resume_mode', 'Continuar una consulta no anuncia una misión resuelta.');
                }
                if ($last->sender_type !== 'user' || (int) $last->id <= (int) $case->handled_message_id) {
                    $this->fail(409, 'not_pending', 'No hay una consulta nueva del cliente sin atender.');
                }
                if (! $this->puede_entregar($ticket)) {
                    $this->fail(422, 'window_expired', 'Venció la ventana de WhatsApp; no se retoma el texto libre.');
                }
                // Recuperar una consulta técnica rechazada NO resuelve la misión que ya existía.
                // Tampoco consume el entrante: pending/claim deben poder ofrecérselo a Martín.
                $case->state = trim((string) $case->mission) !== '' ? 'mission_pending' : 'ready';
                $case->review_reason = mb_substr('Retomado por Lucas: ' . $input['reason'], 0, 500);
                $case->review_requested_message_id = null;
                $case->lease_hash = null;
                $case->lease_expires_at = null;
                $case->confirmation_due_at = null;
                $case->save();
                return ['ticket' => $this->context($ticket, $case)];
            }
            $case->state = ! empty($input['request_confirmation']) ? 'ready_to_confirm' : 'ready';
            $case->handled_message_id = (int) $last->id;
            $case->review_reason = mb_substr($origen . ': ' . $input['reason'], 0, 500);
            $case->review_requested_message_id = null;
            $case->lease_hash = null;
            $case->lease_expires_at = null;
            $case->confirmation_due_at = null;
            if (! empty($input['request_confirmation']) && isset($input['mission_id'])) {
                $notice = SupportCodexMission::where('support_ticket_id', $id)->findOrFail($input['mission_id']);
                if ($notice->delivery_verified_at === null) { $this->fail(409, 'mission_not_delivered', 'La misión todavía no tiene su entrega verificada.'); }
                $case->delivery_notice_mission_id = $notice->id;
            } else {
                $case->delivery_notice_mission_id = null;
                $case->mission = null;
                $case->mission_thread_id = null;
                $case->mission_started_at = null;
                $case->close_on_mission_start = false;
                $case->local_mission_request_id = null;
                $case->local_mission_claim_token = null;
            }
            $case->save();
            $ticket->escalated_at = null;
            $ticket->escalation_reason = null;
            $ticket->save();
            return ['ticket' => $this->context($ticket, $case)];
        });
    }

    private function attention_mission_case(SupportTicket $ticket, ?SupportCodexCase $case): ?SupportCodexCase
    {
        if ($case === null) { return null; }
        if ($case->delivery_notice_mission_id !== null && in_array($case->state, ['ready_to_confirm', 'awaiting_confirmation'], true)) {
            $notice = SupportCodexMission::where('support_ticket_id', $ticket->id)->whereNotNull('delivery_verified_at')->find($case->delivery_notice_mission_id);
            if ($notice !== null) { return $notice->project($case); }
        }
        $missions = SupportCodexMission::where('support_ticket_id', $ticket->id)->whereNotNull('mission_started_at')->orderBy('id')->get();
        foreach ($missions as $mission) {
            $projection = $mission->project($case);
            $progress = SupportCodexMissionProgress::current_for($ticket, $projection);
            if ($progress !== null && $progress->announced_at === null && $progress->dismissed_at === null) { return $projection; }
        }
        foreach ($missions as $mission) {
            if ($mission->installed_at !== null && $mission->delivery_verified_at === null) { return $mission->project($case); }
        }
        foreach ($missions as $mission) {
            $projection = $mission->project($case);
            if (app(SupportCodexUpgradeAgreementService::class)->pending_offer($ticket, $projection)) { return $projection; }
        }
        return $case;
    }

    private function progress_for_input(SupportTicket $ticket, SupportCodexCase $case, array $input): ?SupportCodexMissionProgress
    {
        if (isset($input['mission_id'])) {
            $mission = $this->mission_for_input((int) $ticket->id, $case, $input);
            $case = $mission->project($case);
        }
        else { $case = $this->attention_mission_case($ticket, $case); }
        return SupportCodexMissionProgress::current_for($ticket, $case);
    }

    private function mission_for_input(int $ticket_id, ?SupportCodexCase $case, array $input): ?SupportCodexMission
    {
        $mission = SupportCodexMission::resolve($ticket_id, $input);
        if ($mission === null && isset($input['mission_id'])) {
            $this->fail(409, 'mission_changed', 'El selector no corresponde a esta misión del ticket.');
        }
        if ($mission === null && $case !== null && ! isset($input['mission_id'])
            && (! isset($input['mission_hash']) || hash_equals(hash('sha256', (string) $case->mission), $input['mission_hash']))) {
            $mission = SupportCodexMission::capture($case);
        }
        return $mission;
    }

    /**
     * Persiste un pedido confirmado con la reserva vigente. El acuse sigue su propio carril:
     * puede necesitar aprobación o una plantilla mientras el encargo ya queda listo para lanzar.
     */
    public function feature_handoff(int $id, array $input): array
    {
        $result = DB::transaction(function () use ($id, $input) {
            $ticket = SupportTicket::whereKey($id)->lockForUpdate()->firstOrFail();
            $texto = trim($input['mission']);
            $hash = hash('sha256', $texto);
            $mission = SupportCodexMission::where('support_ticket_id', $id)->where('feature_dispatch_key', $input['operation_id'])->first();
            if ($mission !== null) {
                // Un reintento de lectura puede llegar después de que el acuse haya consumido la reserva.
                if (! hash_equals($mission->feature_dispatch_key, $input['operation_id']) || ! hash_equals($mission->mission_hash, $hash)
                    || (int) $mission->origin_message_id !== (int) $input['origin_message_id']
                    || (int) $mission->scope_confirmed_message_id !== (int) $input['scope_confirmed_message_id']
                    || (int) $mission->scope_confirmed_message_id !== (int) $input['expected_message_id']) {
                    $this->fail(409, 'operation_conflict', 'La clave de despacho corresponde a otro alcance.');
                }
                return ['mission_id' => (int) $mission->id, 'ticket' => $this->context($ticket, null, (int) $mission->id)];
            }

            // Reusa el control del turno y la confirmación, sin exigir ventana ni verificar el envío del acuse.
            $case = $this->assert_current($ticket, $input + ['action' => 'escalar'], false);
            $this->assert_feature_scope($ticket, $input + ['mission_type' => 'funcionalidad']);
            if ($this->es_cliente_de_ensayo($ticket)) {
                $this->fail(409, 'disabled_or_ineligible', 'Ese negocio de ensayo no inicia misiones automáticamente.');
            }
            $mission = SupportCodexMission::where('support_ticket_id', $id)->where('mission_hash', $hash)->first();
            if ($mission !== null && ($mission->feature_dispatch_key === null || $mission->mission_started_at !== null
                    || $mission->completed_at !== null || $mission->local_mission_request_id !== null
                    || (int) $mission->origin_message_id !== (int) $input['origin_message_id']
                    || (int) $mission->scope_confirmed_message_id >= (int) $input['scope_confirmed_message_id'])) {
                $this->fail(409, 'operation_conflict', 'El mismo encargo ya está registrado con otra clave.');
            }
            $this->bind_thread($case, $input['thread_id']);
            $case->save();

            // El mismo alcance pendiente puede requerir una confirmación posterior si llegó otro
            // entrante antes del inicio. La nueva clave sustituye la autorización anterior.
            $mission = $mission ?? new SupportCodexMission([
                'support_ticket_id' => $id,
                'mission_type' => 'funcionalidad',
                'mission' => $texto,
                'mission_hash' => $hash,
                'origin_message_id' => (int) $input['origin_message_id'],
            ]);
            $mission->fill([
                'scope_confirmed_message_id' => (int) $input['scope_confirmed_message_id'],
                'feature_dispatch_key' => $input['operation_id'],
            ])->save();

            return ['mission_id' => (int) $mission->id, 'ticket' => $this->context($ticket, $case, (int) $mission->id)];
        });
        Cache::forget(EscenaService::CACHE_KEY);

        return $result;
    }

    private function assert_feature_scope(SupportTicket $ticket, array $input): void
    {
        if (isset($input['origin_message_id'])) {
            $origen = SupportMessage::where('support_ticket_id', $ticket->id)->where('sender_type', 'user')->find($input['origin_message_id']);
            $es_funcionalidad = ($input['mission_type'] ?? null) === 'funcionalidad';
            if ($origen === null || ! SupportMessage::cuenta_para_respuesta($origen) || ! $ticket->mensaje_confiable_para_codex($origen)
                || (int) $origen->id > (int) $input['expected_message_id']
                || ($es_funcionalidad && (int) $origen->id === (int) $input['expected_message_id'])) {
                $this->fail(422, 'invalid_feature_origin', 'El origen debe ser un mensaje real del cliente en este ticket, anterior a la confirmación de una mejora.');
            }
        }

        if (($input['mission_type'] ?? null) !== 'funcionalidad') { return; }
        $confirmation = SupportMessage::where('support_ticket_id', $ticket->id)->where('sender_type', 'user')
            ->find($input['scope_confirmed_message_id'] ?? 0);
        $body = $confirmation === null ? '' : Str::ascii(mb_strtolower(trim((string) $confirmation->body)));
        if ($confirmation === null || ! SupportMessage::cuenta_para_respuesta($confirmation) || ! $ticket->mensaje_confiable_para_codex($confirmation)
            || (int) $confirmation->id !== (int) $input['expected_message_id']
            || strpos($body, '?') !== false || ! preg_match('/^(si\b|dale\b|confirmo\b|de acuerdo\b|exacto\b|correcto\b|asi\b|eso\b|perfecto\b)/u', $body)
            || preg_match('/\b(no|pero|falta|todavia)\b/u', $body)) {
            $this->fail(422, 'feature_scope_confirmation_required', 'Hace falta la confirmación vigente del alcance por el negocio, en este ticket.');
        }
    }

    /**
     * Valida el vínculo con la escalación enviada y encola la auditoría dentro de la
     * misma transacción que registra el inicio. Las llamadas manuales no crean correo.
     */
    private function auditar_inicio_de_funcionalidad(SupportTicket $ticket, ?SupportCodexMission $mission, array $input): SupportFeatureDispatchAudit
    {
        if ($mission === null || $mission->mission_type !== 'funcionalidad' || $this->es_cliente_de_ensayo($ticket)
            || (int) $mission->origin_message_id !== (int) $input['origin_message_id']
            || $mission->scope_confirmed_message_id === null || $mission->local_mission_claim_token !== null) {
            $this->fail(409, 'invalid_feature_dispatch', 'La tarea no corresponde a una mejora confirmada para el inicio automático.');
        }

        if ($mission->feature_dispatch_key !== null) {
            if (! hash_equals($mission->feature_dispatch_key, $input['operation_id'])) {
                $this->fail(409, 'invalid_feature_dispatch', 'La clave no corresponde al despacho de esta mejora.');
            }

            // El último mensaje del tramo es la confirmación real. El acuse puede seguir en borrador.
            return app(AuditoriaDeFuncionalidadDeSoporteService::class)->registrar($mission, (int) $mission->scope_confirmed_message_id);
        }

        // Ni el texto del caso ni el UUID presentado prueban una escalación: tiene que ser la operación exacta que
        // registró la misión, con la confirmación real y la última respuesta enviada como límite de la conversación.
        $operacion = SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('operation_id', $input['operation_id'])
            ->where('status', 'sent')->where('action', 'escalar')->find($mission->escalation_operation_id);
        if ($operacion === null || (int) $operacion->expected_message_id !== (int) $mission->scope_confirmed_message_id
            || (int) $operacion->message_id <= (int) $operacion->expected_message_id) {
            $this->fail(409, 'invalid_feature_dispatch', 'No se comprobó la escalación enviada para esta misión.');
        }

        return app(AuditoriaDeFuncionalidadDeSoporteService::class)->registrar($mission, (int) $operacion->message_id);
    }

    /** Registra una tarea ya creada y, si corresponde, cierra el traspaso de una mejora. */
    public function mission_started(int $id, array $input): array
    {
        $auditoria = null;
        $result = DB::transaction(function () use ($id, $input, &$auditoria) {
            $ticket = SupportTicket::where('id', $id)->lockForUpdate()->findOrFail($id);
            $case = SupportCodexCase::where('support_ticket_id', $id)->lockForUpdate()->first();
            if ($case !== null) { SupportCodexMission::capture($case); }
            $mission = $this->mission_for_input($id, $case, $input);
            if (isset($input['origin_message_id'])) {
                $auditoria = $this->auditar_inicio_de_funcionalidad($ticket, $mission, $input);
            }
            if ($mission !== null && SupportCodexMission::where('support_ticket_id', $id)
                ->where('mission_thread_id', $input['mission_thread_id'])->where('id', '!=', $mission->id)->exists()) {
                $this->fail(409, 'mission_thread_conflict', 'Ese hilo ya corresponde a otra misión de este ticket.');
            }
            if ($mission !== null && ($ticket->status !== 'open' || hash('sha256', (string) $case->mission) !== $mission->mission_hash)) {
                if ($case->thread_id === $input['mission_thread_id'] || ($mission->mission_thread_id !== null && $mission->mission_thread_id !== $input['mission_thread_id'])) {
                    $this->fail(409, 'mission_thread_conflict', 'La tarea ya pertenece a otra misión.');
                }
                if ($mission->mission_started_at === null) { $mission->update(['mission_thread_id' => $input['mission_thread_id'], 'mission_started_at' => now()]); }
                if (isset($input['mission_type']) && $mission->scope_confirmed_message_id === null) { $mission->update(['mission_type' => $input['mission_type']]); }
                return ['ticket' => $this->context($ticket, $case, (int) $mission->id)];
            }
            // Registrar una tarea ya creada no es retomar la atención: debe poder asentarse
            // aunque Lucas haya apagado al agente o pausado el proveedor mientras tanto.
            if ($ticket->status !== 'open') {
                if ($case !== null && $case->state === 'closed' && $case->close_on_mission_start
                    && $case->mission_started_at !== null && $case->mission_thread_id === $input['mission_thread_id']
                    && hash_equals(hash('sha256', (string) $case->mission), $input['mission_hash'])) {
                    return ['ticket' => $this->context($ticket, $case)];
                }
                $this->fail(409, 'disabled_or_ineligible', 'El ticket cerrado no admite registrar una misión pendiente.');
            }
            if ($case === null || trim((string) $case->mission) === '') {
                $this->fail(409, 'mission_missing', 'El ticket no tiene una misión pendiente para vincular.');
            }
            if (! hash_equals(hash('sha256', (string) $case->mission), $input['mission_hash'])) {
                $this->fail(409, 'mission_changed', 'El diagnóstico cambió; volvé a leerlo antes de vincular la tarea.');
            }
            if ($case->thread_id !== null && $case->thread_id === $input['mission_thread_id']) {
                $this->fail(409, 'mission_thread_conflict', 'El hilo de atención no es la tarea de la misión.');
            }
            if ($case->mission_thread_id !== null && $case->mission_thread_id !== $input['mission_thread_id']) {
                $this->fail(409, 'mission_thread_conflict', 'La misión ya tiene otra tarea vinculada.');
            }
            if ($case->mission_started_at === null) {
                $case->mission_thread_id = $input['mission_thread_id'];
                $case->mission_started_at = now();
                $case->save();
                if (isset($input['mission_type'])) { SupportCodexMission::capture($case, ['mission_type' => $input['mission_type']]); }
                if (($input['mission_type'] ?? null) === 'bug' && ! $case->close_on_mission_start) {
                    $payload = ['tipo' => 'inicio_mision', 'estado' => 'en_correccion',
                        'causa' => 'Ya identificamos el error y lo estamos corrigiendo.',
                        'evidencia' => 'La misión de corrección quedó iniciada y vinculada a este ticket.', 'alternativa' => null];
                    SupportCodexMissionProgress::firstOrCreate([
                        'support_ticket_id' => $id, 'mission_thread_id' => $input['mission_thread_id'],
                        'mission_hash' => $input['mission_hash'], 'progress_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
                    ], ['payload' => $payload]);
                }
                if ($case->close_on_mission_start && $this->can_close_on_mission_start($ticket, $case)) {
                    $this->apply_action($ticket, $case, ['action' => 'cerrar']);
                    $case->close_on_mission_start = true; // Permite reconocer la repetición del mismo inicio.
                    $case->save();
                    return ['ticket' => $this->context($ticket, $case)];
                }
                $case->save();
            }
            // Es una actualización de seguimiento: no cambia manual_review ni consume la reserva.
            // El motivo humano, si lo hubiera, sigue en review_reason y convive con la misión.
            $ticket->escalation_reason = 'Misión iniciada en Codex; pendiente de corrección verificada.';
            $ticket->save();
            return ['ticket' => $this->context($ticket, $case)];
        });
        try {
            Cache::forget(EscenaService::CACHE_KEY);
            SupportTicketUpdated::dispatch($id);
        } catch (\Throwable $exception) {
            // El registro durable no se revierte si el caché o el realtime no están disponibles.
        }
        if ($auditoria !== null) {
            $result['feature_audit'] = ['status' => $auditoria->status];
        }
        return $result;
    }

    private function can_close_on_mission_start(SupportTicket $ticket, SupportCodexCase $case): bool
    {
        if (SupportCodexMission::where('support_ticket_id', $ticket->id)->where('mission_type', 'bug')->whereNull('delivery_verified_at')->exists()) { return false; }
        if ($case->state !== 'mission_pending' || $case->is_agent_requested_review()
            || ($case->lease_expires_at !== null && $case->lease_expires_at->isFuture())
            || $case->last_reply_id === null || $this->has_unfinished_operation($ticket->id)) {
            return false;
        }
        $last = $this->last_real_message($ticket->id);
        return $last !== null && $last->sender_type === 'admin' && (int) $last->id === (int) $case->last_reply_id
            && SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('message_id', $last->id)
                ->where('action', 'escalar')->where('status', 'sent')->exists()
            && ! $this->upgrade_blocks_closure($ticket, $case)
            && app(PruebaImportacionService::class)->estado_en_ticket($ticket)['en_proceso'] === false;
    }

    /** Registra hechos para una atención; no toma reservas ni envía un mensaje. */
    public function register_mission_progress(int $id, array $input): array
    {
        $payload = [
            'estado' => $input['estado'], 'causa' => trim($input['causa']),
            'evidencia' => trim($input['evidencia']), 'alternativa' => isset($input['alternativa']) ? trim($input['alternativa']) : null,
        ];
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($id, $input, $payload, $hash) {
            $ticket = SupportTicket::where('id', $id)->lockForUpdate()->findOrFail($id);
            $case = SupportCodexCase::where('support_ticket_id', $id)->lockForUpdate()->first();
            $mission = $this->mission_for_input($id, $case, $input);
            if ($case !== null && $mission !== null && (isset($input['mission_id']) || ! hash_equals(hash('sha256', (string) $case->mission), $mission->mission_hash))) { $case = $mission->project($case); }
            if ($ticket->status !== 'open' || $case === null || ($case->mission_lifecycle()['status'] ?? null) !== 'started') {
                $this->fail(409, 'mission_not_started', 'El ticket no tiene una misión iniciada y abierta.');
            }
            if ($case->mission_thread_id !== $input['mission_thread_id'] || $case->thread_id === $input['mission_thread_id']
                || ! hash_equals(hash('sha256', (string) $case->mission), $input['mission_hash'])) {
                $this->fail(409, 'mission_changed', 'El avance no corresponde a la misión vigente.');
            }
            $progress = SupportCodexMissionProgress::firstOrCreate([
                'support_ticket_id' => $id, 'mission_thread_id' => $input['mission_thread_id'],
                'mission_hash' => $input['mission_hash'], 'progress_hash' => $hash,
            ], ['payload' => $payload]);
            $this->invalidate_stale_approval($ticket);
            // Una revisión o una pausa humana se conservan. El avance queda disponible para cuando se reanude.
            return ['registered' => true, 'progress_hash' => $progress->progress_hash,
                'announced' => $progress->announced_at !== null, 'ticket' => $this->context($ticket, $case)];
        });
    }

    private function mission_progress_context(SupportTicket $ticket, ?SupportCodexCase $case, bool $integrated): ?array
    {
        $progress = SupportCodexMissionProgress::current_for($ticket, $case);
        if ($progress === null) {
            return null;
        }
        return array_merge($progress->payload, ['hash' => $progress->progress_hash,
            'estado_actual' => $integrated ? 'integrada' : $progress->payload['estado'],
            'announced' => $progress->announced_at !== null, 'dismissed' => $progress->dismissed_at !== null]);
    }

    private function assert_mission_progress_reply(SupportTicket $ticket, SupportCodexCase $case, array $input): void
    {
        if (isset($input['mission_progress_state']) && ! isset($input['mission_progress_hash'])) {
            $this->fail(422, 'invalid_progress_action', 'El estado de avance requiere su huella.');
        }
        if (! isset($input['mission_progress_hash'])) {
            return;
        }
        $progress = $this->progress_for_input($ticket, $case, $input);
        if (isset($input['mission_id'])) { $case = $this->mission_for_input((int) $ticket->id, $case, $input)->project($case); }
        else { $case = $this->attention_mission_case($ticket, $case); }
        if ($input['action'] !== 'responder' || ! empty($input['tour_requested']) || isset($input['tour_invitation'])
            || isset($input['attachment']) || isset($input['upgrade_proposal'])) {
            $this->fail(422, 'invalid_progress_action', 'El aviso de avance solo admite una respuesta de texto.');
        }
        $state = $progress === null ? null : (SupportCodexMissionFixEvidence::current_for($ticket, $case) !== null ? 'integrada' : $progress->payload['estado']);
        if ($progress === null || $progress->announced_at !== null || $progress->dismissed_at !== null
            || ($input['mission_progress_state'] ?? null) !== $state
            || ! hash_equals($progress->progress_hash, (string) $input['mission_progress_hash'])) {
            $this->fail(409, 'mission_progress_changed', 'El avance cambió o la corrección ya está integrada; releé el contexto.');
        }
    }

    public function register_mission_fix_evidence(int $id, array $input): array
    {
        $identity = $input;
        unset($input['mission_id']);
        ksort($input['commits']);
        ksort($input['bases_verificadas']);
        if (array_keys($input['commits']) !== array_keys($input['bases_verificadas'])) {
            $this->fail(422, 'invalid_evidence_repositories', 'Las bases verificadas deben corresponder a todos los repositorios de los commits.');
        }
        foreach (array_keys($input['owner_notice'] ?? []) as $destino) {
            if (array_intersect(array_keys($input['commits']), ClientUpgradeMark::REPOS_POR_TARGET[$destino]) === []) {
                $this->fail(422, 'invalid_notice_target', 'El aviso al cliente debe corresponder a un destino de los commits verificados.');
            }
        }
        if (isset($input['owner_notice'])) {
            ksort($input['owner_notice']);
            foreach ($input['owner_notice'] as &$aviso) { ksort($aviso); }
            unset($aviso);
        }
        if (array_values($input['pruebas']) !== $input['pruebas']) {
            $this->fail(422, 'invalid_evidence_tests', 'Las pruebas deben ser una lista.');
        }
        ksort($input);
        $payload_hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($id, $input, $identity, $payload_hash) {
            $ticket = SupportTicket::where('id', $id)->lockForUpdate()->findOrFail($id);
            $case = SupportCodexCase::where('support_ticket_id', $id)->lockForUpdate()->first();
            $mission = $this->mission_for_input($id, $case, $identity);
            if ($case !== null && $mission !== null) { $case = $mission->project($case); }
            if ($case === null || ($case->mission_lifecycle()['status'] ?? null) !== 'started') {
                $this->fail(409, 'mission_not_started', 'El ticket no tiene una misión iniciada.');
            }
            if ($case->mission_thread_id !== $input['mission_thread_id'] || $case->thread_id === $input['mission_thread_id']) {
                $this->fail(409, 'mission_thread_conflict', 'La evidencia no corresponde al hilo vigente de la misión.');
            }
            if (! hash_equals(hash('sha256', (string) $case->mission), $input['mission_hash'])) {
                $this->fail(409, 'mission_changed', 'El diagnóstico de la misión cambió.');
            }

            $evidence = SupportCodexMissionFixEvidence::firstOrCreate([
                'support_ticket_id' => $id,
                'mission_thread_id' => $input['mission_thread_id'],
                'mission_hash' => $input['mission_hash'],
            ], ['payload_hash' => $payload_hash, 'payload' => $input]);
            if (! hash_equals($evidence->payload_hash, $payload_hash)) {
                $this->fail(409, 'mission_evidence_conflict', 'La misión ya tiene evidencia distinta registrada.');
            }

            if ($mission !== null) {
                if ($mission->completed_at === null) { $mission->update(['completed_at' => now()]); }
                app(SupportMissionDeliveryService::class)->refresh($mission);
                // El cliente queda marcado «requiere actualización» si la corrección toca lo que se le instala
                // (misión martin-descripcion-y-actualizaciones, 25/11/2026). Nunca lanza.
                if ($mission->installed_at === null) {
                    app(ClientUpgradeMarkService::class)->from_mission($mission, $evidence);
                }
            }
            return ['mission_fix_evidence' => $evidence->payload];
        });
    }

    public function assert_lease(?SupportCodexCase $case, string $token): void
    {
        if ($case === null || $case->lease_hash === null || $case->lease_expires_at === null
            || ! $case->lease_expires_at->isFuture() || ! hash_equals($case->lease_hash, hash('sha256', $token))) {
            $this->fail(423, 'invalid_lease', 'La reserva venció o pertenece a otro proceso.');
        }
    }

    public function operation_result(SupportCodexOperation $operation): array
    {
        return [
            'operation' => [
                'id' => $operation->operation_id,
                'status' => in_array($operation->status, ['sent', 'reconciled_sent'], true) ? 'sent' : (in_array($operation->status, ['reconciled_not_sent', 'cancelled'], true) ? 'not_sent' : ($operation->status === 'awaiting_approval' ? 'awaiting_approval' : 'unknown')),
                'raw_status' => $operation->status,
                'message_id' => $operation->message_id ? (int) $operation->message_id : null,
                'action' => $operation->action,
                'detail' => $operation->detail,
                'migration_notice' => $operation->migration_blocked_reason === null ? null : [
                    'status' => $operation->migration_notice_state ?? 'pending',
                    'sent_at' => $operation->migration_notice_sent_at,
                ],
                'reconciliation' => $operation->reconciled_at === null ? null : [
                    'outcome' => $operation->reconciliation_outcome,
                    'by' => $operation->reconciled_by,
                    'at' => $operation->reconciled_at,
                    'reason' => $operation->reconciliation_reason,
                    'evidence' => $operation->reconciliation_evidence,
                    'whatsapp_message_id' => Str::isUuid((string) $operation->reconciliation_reference) ? null : $operation->reconciliation_reference,
                    'erp_message_uuid' => Str::isUuid((string) $operation->reconciliation_reference) ? $operation->reconciliation_reference : null,
                ],
            ],
            'ticket' => $this->context(SupportTicket::findOrFail($operation->support_ticket_id)),
        ];
    }

    /** Conciliación MANUAL: jamás reenvía ni ejecuta la transición de cierre pendiente. */
    public function reconcile(string $operation_id, array $input): array
    {
        $found = SupportCodexOperation::where('operation_id', $operation_id)->firstOrFail();
        return DB::transaction(function () use ($found, $input) {
            $ticket = SupportTicket::where('id', $found->support_ticket_id)->lockForUpdate()->firstOrFail();
            $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->lockForUpdate()->first();
            $operation = SupportCodexOperation::where('id', $found->id)->lockForUpdate()->first();
            if (in_array($operation->status, ['sent', 'reconciled_sent', 'reconciled_not_sent'], true)) {
                $this->fail(409, 'already_final', 'La operación ya tiene un resultado definitivo.');
            }
            if ($case !== null && $case->lease_expires_at !== null && $case->lease_expires_at->isFuture()) {
                $this->fail(423, 'lease_busy', 'Esperá a que termine o venza la reserva antes de conciliar.');
            }
            $erp_uuid = $input['erp_message_uuid'] ?? null;
            $message = $operation->message_id === null ? null : SupportMessage::where('id', $operation->message_id)
                ->where('support_ticket_id', $ticket->id)->first();
            if ($input['outcome'] === 'sent') {
                if (empty($input['evidence']) || ($erp_uuid === null && empty($input['whatsapp_message_id']))) {
                    $this->fail(422, 'evidence_required', 'Confirmar un envío exige su identificador y evidencia de la verificación manual.');
                }
                if ($erp_uuid !== null && ($ticket->source !== 'erp' || $message === null || $message->synced_to_client_at === null
                        || ! hash_equals((string) $message->uuid, $erp_uuid))) {
                    $this->fail(422, 'evidence_required', 'El mensaje indicado todavía no tiene confirmación del sistema.');
                }
            }
            $operation->status = $input['outcome'] === 'sent' ? 'reconciled_sent' : 'reconciled_not_sent';
            SupportCodexMissionProgress::announced_by($operation);
            $operation->reconciliation_outcome = $input['outcome'];
            $operation->reconciled_at = now();
            $operation->reconciled_by = $input['confirmed_by'];
            $operation->reconciliation_reason = trim($input['reason']);
            $operation->reconciliation_evidence = $input['evidence'] ?? null;
            $operation->reconciliation_reference = $erp_uuid ?? ($input['whatsapp_message_id'] ?? null);
            $operation->detail = 'Conciliado manualmente por Lucas; no hubo reenvío ni cierre automático.';
            $operation->save();
            if ($case !== null) {
                $case->state = 'manual_review';
                $case->review_reason = $operation->detail;
                $case->review_requested_message_id = null;
                $case->handled_message_id = max((int) $case->handled_message_id, (int) $operation->expected_message_id);
                $case->save();
            }
            if ($input['outcome'] === 'sent' && $erp_uuid === null && $message !== null && empty($message->whatsapp_message_id)) {
                $message->whatsapp_message_id = $input['whatsapp_message_id'];
                $message->remote_delivery_status = null;
                $message->save();
            }
            return $this->operation_result($operation);
        });
    }

    private function pending_reason(SupportTicket $ticket, ?SupportCodexCase $case, bool $supports_upgrade_agreement = false, bool $supports_mission_progress = false, bool $supports_delivery_verification = false): ?string
    {
        $last = $this->last_real_message($ticket->id);
        if ($last === null || ! $ticket->mensaje_confiable_para_codex($last)) {
            return null;
        }

        return $this->pending_reason_for($ticket, $case, $last, $supports_upgrade_agreement, $supports_mission_progress, $supports_delivery_verification);
    }

    /** El solicitante debe haber seleccionado el último mensaje real del ticket. */
    public function puede_cotejar_entrante_erp(SupportTicket $ticket, SupportMessage $mensaje): bool
    {
        $case = $ticket->support_codex_case;
        return $ticket->es_erp_sin_identidad_verificada() && $ticket->status === 'open'
            && $ticket->claude_auto_reply && $mensaje->sender_type === 'user' && ! $mensaje->is_trial_import_notice
            && (int) $mensaje->support_ticket_id === (int) $ticket->id
            && ($case === null || $case->lease_expires_at === null || ! $case->lease_expires_at->isFuture())
            && SupportCodexSettings::manages($ticket)
            && $this->pending_reason_for($ticket, $case, $mensaje) === 'inbound';
    }

    /**
     * Por qué el RESPALDO automático de la prueba gratuita no puede contestar este ticket aunque Martín esté caído
     * (misión prueba-ayuda-unificada-en-soporte, 10/11/2026), o null si puede. Reusa la misma decisión con la que
     * Martín se calla ({@see self::callado_para_codex()}, la primera guarda de `pending_reason_for()`) y suma lo que
     * en Martín es una conversación a leer pero en una respuesta automática es una persona a cargo: la revisión
     * humana pedida y una misión en curso.
     *
     * @param SupportTicket $ticket
     *
     * @return string|null `no_gestionado`, `respuesta_automatica_apagada`, `cerrado`, `operacion_en_curso`,
     *                     `revision_humana` o `mision_en_curso`.
     */
    public function motivo_de_silencio_para_respaldo(SupportTicket $ticket): ?string
    {
        if (! SupportCodexSettings::manages($ticket)) {
            return 'no_gestionado';
        }
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        if ($this->callado_para_codex($ticket, $case)) {
            if (! $ticket->claude_auto_reply) {
                return 'respuesta_automatica_apagada';
            }

            return $this->has_unfinished_operation($ticket->id) ? 'operacion_en_curso' : 'cerrado';
        }
        if ($case !== null && $case->state === 'manual_review') {
            return 'revision_humana';
        }
        if ($case !== null && ($case->state === 'mission_pending' || trim((string) $case->mission) !== '')) {
            return 'mision_en_curso';
        }

        return null;
    }

    /**
     * La guarda con la que Martín no atiende un ticket: cerrado, caso cerrado, respuesta automática apagada u
     * operación sin terminar. Extraída tal cual de `pending_reason_for()`.
     *
     * @param SupportTicket          $ticket
     * @param SupportCodexCase|null  $case
     *
     * @return bool
     */
    private function callado_para_codex(SupportTicket $ticket, ?SupportCodexCase $case): bool
    {
        return $ticket->status !== 'open' || ($case !== null && $case->state === 'closed')
            || ! $ticket->claude_auto_reply || $this->has_unfinished_operation($ticket->id);
    }

    /**
     * Por qué el monitor tiene que atender el ticket ahora, o null. Respeta el silencio de un turno vacío sobre un
     * motivo no entrante (`no_reply`): mientras la huella del estado no cambie y no pase el tope, devuelve null.
     *
     * @param SupportTicket    $ticket
     * @param SupportCodexCase $case
     * @param SupportMessage   $last                           Último mensaje real de la conversación.
     * @param bool             $supports_upgrade_agreement     Flag viejo de acuerdos de actualización.
     * @param bool             $supports_mission_progress      El monitor sabe atender `mission_progress`.
     * @param bool             $supports_delivery_verification El monitor sabe atender `mission_delivery_verification`.
     * @return string|null
     */
    private function pending_reason_for(SupportTicket $ticket, ?SupportCodexCase $case, SupportMessage $last, bool $supports_upgrade_agreement = false, bool $supports_mission_progress = false, bool $supports_delivery_verification = false): ?string
    {
        $reason = $this->raw_pending_reason_for($ticket, $case, $last, $supports_upgrade_agreement, $supports_mission_progress, $supports_delivery_verification);
        if ($reason !== null && $reason !== 'inbound' && ! $this->has_unattended_inbound($case, $last) && $this->is_quiet($ticket, $case, $last)) {
            return null;
        }
        return $reason;
    }

    /**
     * El silencio vigente: hay `quiet_until` en el futuro y la huella del estado sigue siendo la que se guardó.
     * Si `quiet_until` es null o pasó no calcula la huella (no suma consultas a `pending()`).
     *
     * @param SupportTicket    $ticket
     * @param SupportCodexCase $case
     * @param SupportMessage   $last
     * @return bool
     */
    private function is_quiet(SupportTicket $ticket, ?SupportCodexCase $case, SupportMessage $last): bool
    {
        if ($case === null || $case->quiet_until === null || ! $case->quiet_until->isFuture() || $case->quiet_key === null) {
            return false;
        }
        return hash_equals((string) $case->quiet_key, $this->quiet_key_for($ticket, $case, $last));
    }

    /**
     * ¿El último mensaje real es un entrante del cliente que todavía no se atendió?
     *
     * @param SupportCodexCase|null $case
     * @param SupportMessage        $last
     * @return bool
     */
    private function has_unattended_inbound(?SupportCodexCase $case, SupportMessage $last): bool
    {
        return $last->sender_type === 'user' && ($case === null || (int) $last->id > (int) $case->handled_message_id);
    }

    /**
     * ¿El token es la reserva vigente de este caso? Mismo criterio que `assert_lease`, pero sin lanzar error.
     *
     * @param SupportCodexCase|null $case
     * @param string                $token Token de reserva que mandó el monitor.
     * @return bool
     */
    private function holds_current_lease(?SupportCodexCase $case, string $token): bool
    {
        return $case !== null && $case->lease_hash !== null && $case->lease_expires_at !== null
            && $case->lease_expires_at->isFuture() && hash_equals($case->lease_hash, hash('sha256', $token));
    }

    /**
     * Huella de «algo nuevo»: cambia si llega un mensaje (del cliente o nuestro), cambia el estado del caso, se
     * verifica o reinstala una misión, aparece otra misión o hay un avance nuevo. No incluye el motivo, así un
     * monitor con otros flags ve el mismo silencio.
     *
     * @param SupportTicket    $ticket
     * @param SupportCodexCase $case
     * @param SupportMessage   $last Último mensaje real.
     * @return string Hash sha256 en hexadecimal (64 caracteres).
     */
    private function quiet_key_for(SupportTicket $ticket, SupportCodexCase $case, SupportMessage $last): string
    {
        // Una entrada por misión del ticket, en orden de creación.
        $missions = [];
        foreach (SupportCodexMission::where('support_ticket_id', $ticket->id)->orderBy('id')->get() as $mission) {
            $missions[] = [
                (int) $mission->id, $mission->mission_hash,
                $mission->mission_started_at === null ? null : $mission->mission_started_at->toIso8601String(),
                $mission->installed_at === null ? null : $mission->installed_at->toIso8601String(),
                $mission->delivery_verified_at === null ? null : $mission->delivery_verified_at->toIso8601String(),
            ];
        }
        return hash('sha256', json_encode([
            (int) $last->id, $last->sender_type, $case->state, hash('sha256', (string) $case->mission),
            $case->last_reply_id, $case->delivery_notice_mission_id, $missions,
            (int) SupportCodexMissionProgress::where('support_ticket_id', $ticket->id)->max('id'),
        ]));
    }

    /**
     * Por qué el monitor tiene que atender el ticket ahora, o null, SIN mirar el silencio (lo aplica `pending_reason_for`).
     *
     * @param bool $supports_delivery_verification Con true (o con el flag viejo de acuerdos) puede devolver
     *                                             `mission_delivery_verification` (contrato C2, 25/11/2026).
     */
    private function raw_pending_reason_for(SupportTicket $ticket, ?SupportCodexCase $case, SupportMessage $last, bool $supports_upgrade_agreement = false, bool $supports_mission_progress = false, bool $supports_delivery_verification = false): ?string
    {
        if ($this->callado_para_codex($ticket, $case)) {
            return null;
        }
        if ($case !== null && $case->state === 'manual_review') {
            // La procedencia durable distingue pedir_revision de errores de envío, conciliación
            // o pausas técnicas. Un entrante no borra el motivo: solo permite que Martín lo lea.
            // Los dos turnos vacíos del monitor tampoco son un bloqueo técnico (25/11/2026): sin esto el ticket
            // quedaba trabado en rojo aunque el cliente volviera a escribir.
            return ($this->is_human_reply_pause($case) || $case->is_agent_requested_review() || $this->is_dispatch_review($case)
                || $case->review_reason === self::CONFIRMATION_REVIEW_REASON || $case->is_empty_turns_review()) && $last->sender_type === 'user'
                && (int) $last->id > max((int) $case->expected_message_id, (int) $case->handled_message_id)
                ? 'inbound' : null;
        }
        if ($case !== null && $case->state === 'ready_to_confirm'
            && (int) $last->id === (int) $case->handled_message_id
            && $this->puede_entregar($ticket)) {
            return 'mission_completed';
        }
        // Con la coordinación de horarios apagada (25/11/2026) ni se reconfirma ni se ofrece coordinar: la corrección
        // va en la próxima actualización nocturna que programa Lucas.
        $coordinacion = SupportUpgradeCoordination::enabled();
        if ($supports_upgrade_agreement && $coordinacion && app(SupportUpgradeReconfirmationService::class)->needs_attention((int) $ticket->id)) {
            return 'upgrade_reconfirmation';
        }
        if ($last->sender_type === 'user' && ($case === null || (int) $last->id > (int) $case->handled_message_id)) {
            return 'inbound';
        }
        $case = $this->attention_mission_case($ticket, $case);
        if (($supports_upgrade_agreement || $supports_delivery_verification) && $case !== null) {
            $delivery_mission = SupportCodexMission::where('support_ticket_id', $ticket->id)->where('mission_hash', hash('sha256', (string) $case->mission))->first();
            if ($delivery_mission !== null && $delivery_mission->installed_at !== null && $delivery_mission->delivery_verified_at === null && $this->puede_entregar($ticket)) { return 'mission_delivery_verification'; }
        }
        // Primero comunicar causa/alternativa con el estado actual. Después coordinar la instalación por su carril.
        if ($supports_mission_progress && $case !== null && $this->puede_entregar($ticket)) {
            $progress = SupportCodexMissionProgress::current_for($ticket, $case);
            if ($progress !== null && $progress->announced_at === null && $progress->dismissed_at === null) {
                return 'mission_progress';
            }
        }
        if ($supports_upgrade_agreement && $coordinacion && $case !== null
            && app(SupportCodexUpgradeAgreementService::class)->pending_offer($ticket, $case)
            && $this->puede_entregar($ticket)) {
            return 'fix_ready_for_upgrade';
        }
        if ($case !== null && (int) $last->id === (int) $case->last_reply_id
            && $this->is_follow_up($case, (int) $last->id)
            && $this->puede_entregar($ticket)) {
            return 'follow_up';
        }
        return null;
    }

    /**
     * Revisión que puso el propio sistema y no algo que Lucas tenga que destrabar: los dos turnos vacíos del
     * monitor o el cierre rechazado de antes del ticket 168. Nunca una revisión pedida por el agente, una pausa
     * de Lucas ni un bloqueo técnico (misión martin-descripcion-y-actualizaciones, ajuste de la revisión).
     *
     * @param SupportCodexCase $case
     *
     * @return bool
     */
    private function is_automatic_review(SupportCodexCase $case): bool
    {
        return $case->state === 'manual_review' && ! $case->is_agent_requested_review()
            && ($case->is_empty_turns_review() || $case->review_reason === self::CONFIRMATION_REVIEW_REASON);
    }

    /**
     * Apaga el rojo de los tickets abiertos que están en revisión automática (ver `is_automatic_review()`).
     * Sólo `support_attention_enabled`: el caso conserva estado y motivo, así el próximo entrante del cliente lo
     * reabre como siempre. No manda nada a nadie. Idempotente: un ticket ya apagado no se vuelve a listar.
     *
     * @param bool $dry_run Con true sólo devuelve los ids, sin cambiar nada.
     *
     * @return int[] Ids de los tickets afectados (o que se afectarían), de menor a mayor.
     */
    public function clear_automatic_reviews(bool $dry_run = false): array
    {
        $ids = [];
        $cases = SupportCodexCase::where('state', 'manual_review')
            ->whereIn('support_ticket_id', SupportTicket::where('status', 'open')->where(function ($rojo) {
                $rojo->where('support_attention_enabled', true)->orWhereNull('support_attention_enabled');
            })->select('id'))->orderBy('support_ticket_id')->get();
        foreach ($cases as $case) {
            if (! $this->is_automatic_review($case)) {
                continue;
            }
            $ids[] = (int) $case->support_ticket_id;
            if (! $dry_run) {
                SupportTicket::where('id', $case->support_ticket_id)->update(['support_attention_enabled' => false]);
            }
        }

        return $ids;
    }

    private function is_dispatch_review(SupportCodexCase $case): bool
    {
        // Solo un rechazo de apertura conocido: un envío desconocido sigue exigiendo conciliación.
        return $case->state === 'manual_review'
            && $case->review_reason === 'Disparo de conversación sin confirmar; conciliar en Codex';
    }

    private function is_human_reply_pause(SupportCodexCase $case): bool
    {
        return $case->is_human_reply_pause();
    }

    private function is_follow_up(SupportCodexCase $case, int $expected): bool
    {
        // Incluye los vencimientos guardados antes del cambio: tampoco generan otra pregunta.
        return false;
    }

    private function has_unfinished_operation(int $id): bool
    {
        return SupportCodexOperation::where('support_ticket_id', $id)
            ->whereNotIn('status', ['sent', 'reconciled_sent', 'reconciled_not_sent', 'cancelled'])->exists();
    }

    private function last_real_message(int $id): ?SupportMessage
    {
        $query = SupportMessage::where('support_ticket_id', $id);
        SupportMessage::apply_mensaje_real_conditions($query, 'support_messages');
        // Una notificación de otra corrida puede llegar después de la respuesta del dueño.
        // Queda visible en el hilo, pero no puede desplazar ese entrante ni invalidar su reserva.
        return $query->where('is_trial_import_notice', false)->orderByDesc('id')->first();
    }

    private function assert_managed(SupportTicket $ticket): void
    {
        if ($ticket->status !== 'open' || ! SupportCodexSettings::manages($ticket)) {
            $this->fail(409, 'disabled_or_ineligible', 'Este ticket no está habilitado para atención automática en Codex.');
        }
        if (! (bool) $ticket->claude_auto_reply) {
            $this->fail(409, 'ticket_paused', 'Lucas apagó el agente de este ticket.');
        }
    }

    private function bind_thread(SupportCodexCase $case, string $thread): void
    {
        if ($case->thread_id !== null && $case->thread_id !== $thread) {
            $this->fail(409, 'thread_conflict', 'El ticket ya está vinculado a otra conversación de Codex.');
        }
        $case->thread_id = $thread;
    }

    /**
     * Reemplaza el hilo de Codex del caso por uno nuevo (claim con `rotate_thread`, ya validada la reserva de la
     * ejecución) y deja el rastro: el caso no tiene bitácora de cambios, así que el hilo anterior queda en
     * `previous_thread_id` y la hora en `thread_rotated_at`, más una línea en el log. El mismo hilo, o un caso sin
     * hilo todavía, es un vínculo común.
     */
    private function rotate_thread(SupportCodexCase $case, string $thread): void
    {
        if ($case->thread_id === null || $case->thread_id === $thread) {
            $case->thread_id = $thread;
            return;
        }
        $case->previous_thread_id = $case->thread_id;
        $case->thread_rotated_at = now();
        $case->thread_id = $thread;
        \Illuminate\Support\Facades\Log::channel('daily')->info('Soporte Codex: rotación del hilo del ticket.', [
            'support_ticket_id' => (int) $case->support_ticket_id,
            'previous_thread_id' => $case->previous_thread_id,
            'thread_id' => $thread,
            'execution_id' => $case->dispatch_execution_id,
        ]);
    }

    private function assert_confirmation(SupportTicket $ticket, SupportCodexCase $case, array $input, bool $allow_thanks_only = true): void
    {
        $message = $this->confirmation_message($ticket, $input);
        $confirmed = $allow_thanks_only
            ? $this->confirms_explicit_closure($ticket, $case, $message)
            : $this->confirms_resolution($ticket, $case, $message, false);
        if (! $confirmed) {
            $this->fail(422, 'confirmation_required', 'El mensaje no confirma de forma suficiente que el caso quedó resuelto.');
        }
    }

    private function confirmation_message(SupportTicket $ticket, array $input): SupportMessage
    {
        $message = $this->last_real_message($ticket->id);
        if ($message === null || $message->sender_type !== 'user'
            || (int) ($input['confirmation_message_id'] ?? 0) !== (int) $message->id) {
            $this->fail(422, 'confirmation_required', 'El cierre requiere el último mensaje de confirmación del cliente.');
        }
        return $message;
    }

    private function can_close_on_reply(SupportTicket $ticket, SupportCodexCase $case, array $input): bool
    {
        if ($input['action'] !== 'responder' || isset($input['mission']) || isset($input['review_reason'])
            || isset($input['confirmation_message_id']) || ! $this->is_closing_farewell($input['body'])
            || $case->is_agent_requested_review() || $case->last_reply_id === null
            || $this->mission_blocks_action($case, 'cerrar')) {
            return false;
        }

        $message = $this->last_real_message($ticket->id);
        if ($message === null || $message->sender_type !== 'user'
            || ($message->reply_to_message_id !== null && (int) $message->reply_to_message_id !== (int) $case->last_reply_id)) {
            return false;
        }
        $previous = $this->previous_conversation_message($ticket, $message);
        return $previous !== null && (int) $previous->id === (int) $case->last_reply_id
            && $this->confirms_resolution($ticket, $case, $message, false)
            && ! $this->upgrade_blocks_closure($ticket, $case)
            && app(PruebaImportacionService::class)->estado_en_ticket($ticket)['en_proceso'] === false;
    }

    private function is_closing_farewell(string $body): bool
    {
        return (bool) preg_match('/^de nada(?: [a-z]+)?[.! ]*$/D', Str::ascii(mb_strtolower(trim($body))));
    }

    private function confirms_explicit_closure(SupportTicket $ticket, SupportCodexCase $case, SupportMessage $message): bool
    {
        return $this->confirms_resolution($ticket, $case, $message)
            || $this->confirms_recent_exchange($ticket, $case, $message);
    }

    private function confirms_recent_exchange(SupportTicket $ticket, SupportCodexCase $case, SupportMessage $message): bool
    {
        $thanks = '(?:(?:muchas|muchisimas|mil)\s+)?(?:gracias|te agradezco(?: mucho)?)(?:[,.!\s]+(?:martin|lucas|hno|hermano|amigo|capo|crack|genio|por todo|por la ayuda|por responder|un abrazo))*';
        $brief_result = '(?:si|ahora\s+si|ahi\s+esta|ya\s+aparecio|ya\s+lo\s+veo)';
        $farewell = '/^(?:(?:ok|oka|perfecto|buenisimo|genial|listo)[,.!\s]+)*' . $thanks . '[.!\s]*$/D';
        $brief = '/^' . $brief_result . '(?:[,.!\s]+' . $thanks . ')?[.!\s]*$/D';
        $last_body = Str::ascii(mb_strtolower(trim((string) $message->body)));
        if ($case->last_reply_id === null || (! preg_match($farewell, $last_body) && ! preg_match($brief, $last_body))) {
            return false;
        }

        // La respuesta más reciente de Martín delimita el tramo. No se recupera una
        // confirmación anterior a esa respuesta ni se salta un mensaje intermedio.
        $query = SupportMessage::where('support_ticket_id', $ticket->id)
            ->whereBetween('id', [$case->last_reply_id, $message->id]);
        SupportMessage::apply_mensaje_real_conditions($query, 'support_messages');
        $exchange = $query->withCount('attachments')->orderBy('id')->limit(7)->get();
        $guidance = $exchange->shift();
        if ($guidance === null || (int) $guidance->id !== (int) $case->last_reply_id || $guidance->sender_type !== 'admin'
            || ! $ticket->mensaje_confiable_para_codex($guidance)
            || $exchange->count() > 5 || $exchange->last() === null || ! $exchange->last()->is($message)) {
            return false;
        }

        $question = Str::ascii(mb_strtolower((string) $guidance->body));
        $asks_for_result = preg_match('/(?:^|[!?\r\n]|\.\h+)\h*((?:(?!\.\h)[^!?\r\n])+)\?\s*$/D', $question, $parts)
            && ! preg_match('/\b(?:que|cual|cuales|como|donde|adonde|cuanto|cuanta|cuantos|cuantas|quien|quienes)\b/', $parts[1])
            && ! preg_match('/\b(manana|luego|despues|cuando|no|sin|sigue|falta|error|problema|dificultad|todavia|aun|o|(?:podes|puedes) probar)\b/', $parts[1])
            && preg_match('/\b(pudiste|pudieron|lograste|lograron|(?:te|les) (?:aparece[n]?|figura[n]?|sale[n]?|muestra[n]?|deja[n]?|abre[n]?)|(?:ya|ahora) (?:se )?(?:ve|ves|ven|funciona|anda|abre))\b/', $parts[1])
            && SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('message_id', $guidance->id)
                ->where('action', 'solicitar_confirmacion')->whereIn('status', ['sent', 'reconciled_sent'])->exists();

        $has_confirmation = false;
        $same_exchange = [(int) $guidance->id];
        $since = $message->created_at->copy()->subDay();
        foreach ($exchange as $entry) {
            if ($entry->sender_type !== 'user' || $entry->kind !== 'text' || (int) $entry->attachments_count !== 0
                || ! $ticket->mensaje_confiable_para_codex($entry) || $entry->created_at->lt($since)
                || $entry->whatsapp_remitente_crudo !== $message->whatsapp_remitente_crudo
                || ($entry->reply_to_message_id !== null && ! in_array((int) $entry->reply_to_message_id, $same_exchange, true))) {
                return false;
            }
            $same_exchange[] = (int) $entry->id;
            $body = Str::ascii(mb_strtolower(trim((string) $entry->body)));
            $is_result = preg_match($brief, $body)
                ? $asks_for_result
                : $this->confirms_resolution($ticket, $case, $entry, false);
            if ($is_result) {
                $has_confirmation = true;
            } elseif (! preg_match($farewell, $body)) {
                return false;
            }
        }

        return $has_confirmation;
    }

    private function confirms_resolution(SupportTicket $ticket, SupportCodexCase $case, SupportMessage $message, bool $allow_thanks_only = true): bool
    {
        $body = Str::ascii(mb_strtolower(trim((string) $message->body)));
        $negative = strpos($body, '?') !== false
            || preg_match('/\b(no|nunca|tampoco|todavia|aun|sigue|pero|falta|error|problema|dificultad|manana|luego|despues|probare|probar|voy|cuando|veremos|ojala|deberia|podria|creo|supongo|parece|quizas|parcialmente|parcial|incompleto|incompleta|algunos|algunas)\b/', $body)
            || preg_match('/\b(?:excepto|salvo|necesito|necesitamos|quiero|queremos|podes|podrias|mandame|pasame|enviame|pruebo|hare|haremos)\b|\b(?:otra|nueva) (?:consulta|duda|pregunta)\b|\b(?:te|les) aviso\b/', $body)
            || preg_match('/\b(a medias|una parte|solo pude|solamente pude)\b/', $body)
            || preg_match('/\bsi (funciona|anda|queda|(?:ya )?lo (arreglamos|arregle|solucionamos|solucione))\b/', $body);
        // «Todo normal» confirma el resultado si contesta una pregunta sobre la solución,
        // pero puede ser un saludo fuera de ese contexto. No alcanza con guardar el estado:
        // se comprueba también el mensaje que originó el pedido, dentro de este mismo ticket.
        $question = $case->last_reply_id !== null
            ? SupportMessage::where('support_ticket_id', $ticket->id)->where('id', $case->last_reply_id)
                ->where('sender_type', 'admin')->first()
            : null;
        if ($question !== null && ! $ticket->mensaje_confiable_para_codex($question)) {
            $question = null;
        }
        $question_body = $question === null ? '' : Str::ascii(mb_strtolower((string) $question->body));
        $answer_to_resolution = $case->state === 'awaiting_confirmation'
            && $question !== null && $question->id < $message->id
            && strpos($question_body, '?') !== false
            // Un sí a «¿podés probar mañana?» acepta una tarea, no confirma su resultado.
            && ! preg_match('/\b(manana|luego|despues|cuando|proximamente)\b/', $question_body)
            && (preg_match('/\b(resuelt[oa]|solucionad[oa])\b/', $question_body)
                || (! preg_match('/\b(podes|puedes) probar\b/', $question_body)
                    && preg_match('/\b(confirm[a-z]*|ya|ahora)\b.*\b(funciona|funcionando|anda|abre|abrir|trabajar|usar|vender)\b/s', $question_body)));
        // «Perfecto, lo pruebo mañana» no confirma nada. Se exige un resultado concreto
        // actual/pasado, o una respuesta breve al pedido de verificar ese resultado.
        $resolved = preg_match('/\b(ya )?(esta|quedo) (resuelt[oa]|solucionad[oa]|bien|funcionando)\b/', $body)
            || preg_match('/\b(ya|ahora) (funciona|anda|funciono)\b/', $body)
            || ($question !== null && $question->id < $message->id && preg_match('/\bsalio todo (?:bien|perfecto|de (?:10|diez))\b/', $body))
            || preg_match('/^(?:(?:ya|ahora)[,.!\s]+)?(?:anduvo|funciono)(?:[,.!\s]+(?:bien|perfecto|correctamente))?(?:[,.!\s]+(?:muchas\s+)?gracias)?[.!\s]*$/', $body)
            || preg_match('/^(si[,.! ]+)?(ya )?lo (arreglamos|arregle|solucionamos|solucione)([,.! ]+(muchas )?gracias)?[!. ]*$/', $body)
            || preg_match('/^(si[,.! ]+)?(ya )?(resuelt[oa]|solucionad[oa])[,.! ]*(muchas )?gracias[!. ]*$/', $body);
        $short_answer = $answer_to_resolution
            && preg_match('/^(si[,.! ]+)?(todo (normal|bien)|si)([,.! ]+(muchas )?gracias)?[!. ]*$/', $body);
        // Golden Brace #25: «pude verlos perfecto» ya informa el resultado de ver los cheques.
        // Se cruza la acción con la orientación anterior; un resultado de otra tarea no cierra esta.
        $task_completed = false;
        $task_question = false;
        if ($question !== null && $question->id < $message->id) {
            $tasks = [
                'ver' => '(?:ver(?:lo|la|los|las)?|vi|vimos)',
                'abr' => '(?:abrir(?:lo|la|los|las)?|abri|abrimos)',
                'ingres' => '(?:ingresar|ingrese|ingresamos)',
                'entr' => '(?:entrar|entre|entramos)',
                'vend' => '(?:vender|vendi|vendimos)',
                'carg' => '(?:cargar(?:lo|la|los|las)?|cargue|cargamos)',
                'emit' => '(?:emitir(?:lo|la|los|las)?|emiti|emitimos)',
                'imprim' => '(?:imprimir(?:lo|la|los|las)?|imprimi|imprimimos)',
                'guard' => '(?:guardar(?:lo|la|los|las)?|guarde|guardamos)',
                'encontr' => '(?:encontrar(?:lo|la|los|las)?|encontre|encontramos)',
            ];
            $present = [
                'ver' => '(?:veo|vemos)', 'abr' => '(?:abro|abrimos)',
                'ingres' => '(?:ingreso|ingresamos)', 'entr' => '(?:entro|entramos)',
                'vend' => '(?:vendo|vendemos)', 'carg' => '(?:cargo|cargamos)',
                'emit' => '(?:emito|emitimos)', 'imprim' => '(?:imprimo|imprimimos)',
                'guard' => '(?:guardo|guardamos)', 'encontr' => '(?:encuentro|encontramos)',
            ];
            foreach ($tasks as $stem => $completed) {
                $question_task = $stem === 'ver' ? '(?:ver(?:lo|la|los|las)?|ves|veo|vieron)' : $stem . '[a-z]*';
                if (! preg_match('/\b' . $question_task . '\b/', $question_body)) {
                    continue;
                }
                $task_question = $task_question || ($case->state === 'awaiting_confirmation'
                    && strpos($question_body, '?') !== false
                    && ! preg_match('/\b(manana|luego|despues|cuando|probar|dificultad|problema|no)\b/', $question_body)
                    && preg_match('/\b(pudiste|pudieron|lograste|ya|ahora)\b/', $question_body));
                if (preg_match('/\b(?:pude|pudimos|logre|logramos)\s+' . $completed . '\b/', $body)
                    || preg_match('/\b(?:ya|ahi|ahora)\s+(?:(?:lo|la|los|las)\s+)?(?:' . $completed . '|' . $present[$stem] . ')\b/', $body)
                    || preg_match('/\b(?:ya|ahi|ahora)\s+(?:puedo|podemos)\s+' . $completed . '\b/', $body)
                    || preg_match('/\bme dejo hacerlo\b/', $body)) {
                    $task_completed = true;
                    break;
                }
            }
        }
        $short_answer = $short_answer || ($task_question
            && preg_match('/^si([,.! ]+(muchas )?gracias)?[!. ]*$/', $body));
        $implicit_completed = ($task_question || $answer_to_resolution)
            && preg_match('/^(?:(?:listo|perfecto|si)[,.! ]+)?(?:ya )?pude(?: hacerlo)?(?:[,.! ]+(?:muchas )?gracias)?[!. ]*$/', $body);
        // Ticket #109: «ya lo hice» confirma los pasos anteriores aunque la acción no se
        // repita por nombre. No alcanza con buscar esas palabras: la orientación y la
        // respuesta deben ser contiguas, del mismo tema y sin una tarea aún pendiente.
        $implicit_completed = $implicit_completed || ($question !== null
            && $this->completed_task_after_guidance($ticket, $message, $question, $body));
        $own_error = $question !== null && $question->id < $message->id
            && ($this->acknowledges_own_error_after_guidance($body, $question_body)
                || $this->completed_after_identifying_error($ticket, $message, $question, $body, $question_body));
        $natural_thanks = $allow_thanks_only && $this->natural_thanks_can_close($ticket, $case, $message, $body);
        return ($own_error || ! $negative)
            && ($resolved || $short_answer || $task_completed || $implicit_completed || $own_error || $natural_thanks);
    }

    private function completed_task_after_guidance(SupportTicket $ticket, SupportMessage $message, SupportMessage $guidance, string $body): bool
    {
        if (! preg_match('/^(?:(?:excelente|exelente|perfecto|buenisimo|genial|listo|si|ok|oka)[,.!\s]+)*ya (?:lo|la|los|las) (?:hice|hicimos)(?:[,.!\s]+(?:muchas )?gracias)?[.!\s]*$/D', $body)
            || ($message->reply_to_message_id !== null && (int) $message->reply_to_message_id !== (int) $guidance->id)) {
            return false;
        }
        $previous = $this->previous_conversation_message($ticket, $message);
        if ($previous === null || ! $previous->is($guidance)) {
            return false;
        }
        $instructions = $this->guidance_for_closure((string) $guidance->body);
        return $this->guidance_can_end_exchange($instructions)
            // La flecha identifica un recorrido y Str::ascii la elimina: se consulta
            // en el original, sin aflojar la guarda de preguntas o tareas pendientes.
            && (strpos((string) $guidance->body, '→') !== false
                || preg_match('/\b(?:entra|ingresa|abri|crea|carga|guarda|selecciona|marca|toca|apreta|busca|edita|cambia|activa|desactiva)\b/', $instructions));
    }

    /**
     * Lucas cambió la política el 02/11/2026: «gracias» puede terminar la conversación
     * sin afirmar que se probó una solución. Una cortesía no resuelve tareas pendientes.
     */
    private function natural_thanks_can_close(SupportTicket $ticket, SupportCodexCase $case, SupportMessage $message, string $body): bool
    {
        if ($case->state === 'mission_pending' || trim((string) $case->mission) !== ''
            || ($case->review_requested_message_id !== null && trim((string) $case->review_reason) !== '')) {
            return false;
        }
        $words = trim(preg_replace('/[^a-z ]/', ' ', $body));
        $words = preg_replace('/\s+/', ' ', $words);
        // El agente elige cerrar por el sentido del mensaje. El servidor verifica el
        // agradecimiento y rechaza señales explícitas de otra consulta o trabajo futuro;
        // un elogio o un chiste no requieren reproducir una frase de un cliente concreto.
        $thanks = preg_match('/^(?:(?:hola|si|ah|ok|oka|dale|listo|perfecto|buenisimo|genial|barbaro|excelente|martin) )*(?:(?:muchas|muchisimas|mil) )?gracias\b/', $words);
        if (! $thanks || preg_match('/\b(?:consulta|duda|pregunta|necesito|quiero|podes|podrias|como|donde|cual|cuales|cuantos|mandame|pasame|enviame|revisame|fijate|tengo|ademas|tambien|otra|otro|proba[a-z]*|prueb[a-z]*|verific[a-z]*|hare|haremos|hago|haremos|esper[a-z]*|pendiente|viernes|lunes|martes|miercoles|jueves|sabado|domingo)\b|\b(?:te|les) aviso\b/', $words)) {
            return false;
        }
        $last = $this->previous_conversation_message($ticket, $message);
        if ($last === null) {
            return true; // Solo llegó una despedida; no hay consulta anterior que dejar abierta.
        }
        if ($last->sender_type !== 'admin' || ! $ticket->mensaje_confiable_para_codex($last)) {
            return false; // Hay otra consulta entrante que todavía nadie contestó.
        }
        return $this->guidance_can_end_exchange($this->guidance_for_closure((string) $last->body));
    }

    private function guidance_for_closure(string $body): string
    {
        // El enlace no es una pregunta. La invitación opcional de Robotito tampoco
        // convierte en pendiente una orientación ya entregada; las demás preguntas sí.
        $guidance = trim(preg_replace('~https?://\S+~', '', $body));
        // Str::ascii también aplana los saltos de línea: se recorta antes para no
        // perder el límite que distingue la invitación de una pregunta en los pasos.
        $guidance = preg_replace('/(?:^|[\r\n])\h*quer[eé]s que te prepare un tour con robotito\?\h*$/iuD', '', $guidance);
        return Str::ascii(mb_strtolower(trim($guidance)));
    }

    private function guidance_can_end_exchange(string $guidance): bool
    {
        if (preg_match('/\b(manana|proximamente|pendiente|revisando|investigando|escalado)\b|\b(?:voy|vamos) a\b|\b(?:te|lo) (?:aviso|avisamos|reviso|revisamos|confirmo|confirmamos)\b|\b(?:pasame|mandame|enviame|necesito|necesitamos)\b|\b(?:proba|probar|prueba|probarlo) (?:luego|despues)\b|\bcuando (?:puedas|puedan|podamos)\b|\b(?:dame|danos) un (?:minuto|momento)\b|\b(?:estoy|estamos|sigo|seguimos) (?:viendo|revisando|investigando)\b|\bque reviso\b/', $guidance)) {
            return false;
        }
        if (preg_match('/\b(?:no pude|no pudimos|no sabemos|no funciona|no anda|todavia|aun)\b/', $guidance)
            || (strpos($guidance, '?') !== false && preg_match('/\b(que|cual|cuales|como|donde|cuanto|cuantos|dificultad|problema)\b/', $guidance))) {
            return false;
        }
        // Una pregunta de datos o una tarea por coordinar siguen abiertas. Una pregunta
        // de cierre sí permite que el cliente termine con su agradecimiento natural.
        $greeting_only = preg_match('/^(?:(?:hola|buenas|buen dia|buenos dias|buenas tardes|buenas noches|soy martin|martin|todo bien|como estas)[,.! ?]*)+$/', trim($guidance));
        return ! $greeting_only && trim($guidance) !== '';
    }

    /**
     * Masquito #30: «error nuestro» confirma la explicación del campo oculto, no una falla
     * pendiente. Se exige la orientación concreta anterior de ESTE ticket y una admisión
     * completa: una duda, una prueba futura u otra dificultad no pasan por tener esas palabras.
     */
    private function acknowledges_own_error_after_guidance(string $body, string $guidance): bool
    {
        $admission = '(?:(?:(?:fue|era|es|habia sido)\s+)?(?:un\s+)?error\s+(?:nuestro|mio|de nuestra parte)|nos equivocamos|me equivoque)';
        $complete_admission = preg_match('/^(?:(?:si|claro|perfecto|ah|ok|listo)[,.!\s]+)*' . $admission
            . '(?:[,.!\s]+' . $admission . ')*(?:[,.!\s]+(?:muchas\s+)?gracias)?[.!\s]*$/', $body);
        return $complete_admission && $this->guidance_explains_cause($guidance);
    }

    private function completed_after_identifying_error(SupportTicket $ticket, SupportMessage $message, SupportMessage $guidance, string $body, string $guidance_body): bool
    {
        // FR Total #68: «Listo» y «Me di cuenta el error» confirman juntos la orientación del QR.
        if (! preg_match('/^(listo[,.!\s]+)?(?:ya\s+)?me di cuenta (?:el|del) error(?:[,.!\s]+gracias)?[.!\s]*$/D', $body, $parts)
            || ! $this->guidance_explains_cause($guidance_body)) {
            return false;
        }

        $previous = $this->previous_conversation_message($ticket, $message);
        $quoted = $message->reply_to_message_id === null ? null : (int) $message->reply_to_message_id;
        if (! empty($parts[1])) {
            return $previous !== null && $previous->is($guidance)
                && ($quoted === null || $quoted === (int) $guidance->id);
        }
        if ($previous === null || $previous->sender_type !== 'user' || ! $ticket->mensaje_confiable_para_codex($previous)
            || ($previous->reply_to_message_id !== null && (int) $previous->reply_to_message_id !== (int) $guidance->id)
            || ! preg_match('/^listo[.! ]*$/D', mb_strtolower(trim((string) $previous->body)))) {
            return false;
        }
        $before_listo = $this->previous_conversation_message($ticket, $previous);
        return $before_listo !== null && $before_listo->is($guidance)
            && ($quoted === null || in_array($quoted, [(int) $guidance->id, (int) $previous->id], true));
    }

    private function previous_conversation_message(SupportTicket $ticket, SupportMessage $message): ?SupportMessage
    {
        $query = SupportMessage::where('support_ticket_id', $ticket->id)->where('id', '<', $message->id);
        SupportMessage::apply_mensaje_real_conditions($query, 'support_messages');
        return $query->orderByDesc('id')->first();
    }

    private function guidance_explains_cause(string $guidance): bool
    {
        // Alcanza una causa concreta; reconocerla no exige haber editado ya la venta. Un
        // saludo o «lo verá Lucas» no son una explicación que pueda confirmar el cliente.
        return ! preg_match('/\b(?:no sabemos|no pude verificar|no pude comprobar|podria ser|puede que|quizas)\b/', $guidance)
            && preg_match('/\b(?:campo|opcion|dato|observaciones|filtro|fecha|caja|sucursal|cliente|remito|venta|cuota|permiso|configuracion|qr|cartel)\b[^.!?\n]{0,160}\b(?:esta|estan|quedo|quedaron|figura|aparece|es|son) (?:intern[oa]s?|ocult[oa]s?|vaci[oa]s?|guardad[oa]s?|cargad[oa]s?|seleccionad[oa]s?|marcad[oa]s?|tildad[oa]s?|activad[oa]s?|desactivad[oa]s?|apagad[oa]s?|encendid[oa]s?|incorrect[oa]s?|vinculad[oa]s?|en)\b/', $guidance);
    }

    private function fail(int $status, string $code, string $message): void
    {
        throw new HttpException($status, $code . ': ' . $message);
    }
}
