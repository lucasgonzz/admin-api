<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportCodexCase;
use App\Models\SupportCodexOperation;
use App\Models\SupportMessage;
use App\Models\SupportMessageAttachment;
use App\Models\SupportTicket;
use App\Services\ClientScheduleResolver;
use App\Services\Mensualidad\PagoPorAgenteService;
use App\Services\PruebaImportacionService;
use App\Services\SupportCodexDiagnosticService;
use App\Services\SupportCodexErpVerificationService;
use App\Services\SupportCodexService;
use App\Services\SupportCodexSettings;
use App\Services\SupportCodexUpgradeAgreementService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Puente del monitor local. Todo acceso conserva el cliente que figura en el ticket. */
class ClaudeSupportCodexController extends Controller
{
    public function settings()
    {
        return response()->json(SupportCodexSettings::to_array());
    }

    public function update_settings(Request $request)
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        return response()->json(SupportCodexSettings::set_enabled((bool) $data['enabled']));
    }

    public function health(Request $request, \App\Services\SupportCodexHealthService $service)
    {
        $data = $request->validate([
            'source' => 'sometimes|in:monitor,supervisor',
            'incident_id' => 'required_if:source,supervisor|uuid',
            'recovery_state' => 'required_if:source,supervisor|in:attempting,failed,recovered',
            'reason_code' => 'required_if:source,supervisor|in:' . implode(',', \App\Services\SupportCodexHealthService::RECOVERY_REASONS),
            'attempt' => 'required_if:source,supervisor|integer|min:0|max:100',
            'status' => 'sometimes|in:ok,error',
            'error_code' => 'nullable|in:' . implode(',', \App\Services\SupportCodexHealthService::ERROR_CODES),
            'monitor_version' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_.-]+$/'],
        ]);
        $state = $service->heartbeat($data);
        return response()->json(['accepted' => true, 'server_time' => now()->toIso8601String(),
            'last_success_at' => $state['last_success_at'] ?? null,
            'capabilities' => ['supervisor_recovery_v1' => true]]);
    }

    public function pending(Request $request, SupportCodexService $service)
    {
        return response()->json($service->pending($request->boolean('supports_upgrade_agreement'), $request->boolean('supports_mission_progress'),
            $request->boolean('supports_delivery_verification')) + ['local_missions' => true]);
    }

    public function erp_verification_candidates(Request $request, SupportCodexErpVerificationService $service)
    {
        $this->autorizar_verificador_erp($request);
        $data = $request->validate(['after_message_id' => 'sometimes|integer|min:0']);
        return response()->json($service->candidates((int) ($data['after_message_id'] ?? 0)));
    }

    public function erp_verification_confirm(Request $request, SupportCodexErpVerificationService $service)
    {
        $this->autorizar_verificador_erp($request);
        $hash = 'regex:/\A[a-f0-9]{64}\z/';
        $data = $request->validate([
            'ticket_id' => 'required|integer|min:1',
            'client_id' => 'required|integer|min:1',
            'client_user_id' => 'required|integer|min:1',
            'ticket_uuid' => 'required|uuid',
            'message_id' => 'required|integer|min:1',
            'message_uuid' => 'required|uuid',
            'kind' => 'required|string|max:40',
            'body_sha256' => ['required', 'string', $hash],
            'attachments' => 'present|array|max:' . SupportCodexErpVerificationService::MAX_ADJUNTOS,
            'attachments.*' => ['required', 'string', $hash],
        ]);
        $service->confirm($data);
        return response()->json(['verified' => true]);
    }

    private function autorizar_verificador_erp(Request $request): void
    {
        $clave = (string) config('services.support_erp_verifier.key');
        abort_unless($clave !== '' && hash_equals($clave, (string) $request->header('X-Support-ERP-Verifier-Key')), 403);
    }

    public function claim(Request $request, $id, SupportCodexService $service)
    {
        $data = $request->validate([
            'worker_id' => 'required|string|max:150',
            'expected_message_id' => 'required|integer|min:1',
            'lease_token' => 'sometimes|string|min:32|max:128',
            'thread_id' => 'sometimes|string|max:150',
            'dispatch_recovery' => 'sometimes|boolean',
            'execution_id' => 'required_if:dispatch_recovery,true|uuid',
            'supports_upgrade_agreement' => 'sometimes|boolean',
            'supports_mission_progress' => 'sometimes|boolean',
            // Contrato C2 (25/11/2026): el monitor verifica entregas instaladas por la actualización, sin acuerdo.
            'supports_delivery_verification' => 'sometimes|boolean',
            'expected_progress_hash' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'supports_trial_import_quiet' => 'sometimes|boolean',
            // Rotación del hilo de Codex (misión cruzada ficha-del-cliente, 11/11/2026): con thread_id nuevo y execution_id.
            'rotate_thread' => 'sometimes|boolean',
        ]);
        return response()->json($service->claim((int) $id, $data));
    }

    public function show(Request $request, $id, SupportCodexService $service)
    {
        $data = $request->validate(['mission_id' => 'sometimes|integer|min:1']);
        return response()->json(['ticket' => $service->context(SupportTicket::findOrFail($id), null, isset($data['mission_id']) ? (int) $data['mission_id'] : null)]);
    }

    /**
     * Los tickets anteriores del cliente del ticket (hasta 5, sin el actual, cualquier estado), con sus últimos
     * 30 mensajes reales y sus adjuntos. Si el contacto es un empleado, solo los de ese empleado.
     *
     * Solo lectura y sin reserva (misión `hitos-de-implementacion-por-soporte`, 26/10/2026): Martín la pide
     * cuando el resumen `previous_tickets` del contexto le dice que hay conversaciones anteriores que le
     * sirven (dónde quedó la implementación, un problema que vuelve). El cliente sale SIEMPRE del ticket, no
     * de un parámetro. 404 si el ticket no existe.
     *
     * @param int|string          $id      Id del ticket actual.
     * @param SupportCodexService $service El servicio del puente.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function history($id, SupportCodexService $service)
    {
        return response()->json($service->history(SupportTicket::findOrFail($id)));
    }

    public function upgrade_window(Request $request, $id, SupportCodexService $service, ClientScheduleResolver $resolver)
    {
        $data = $request->validate([
            'mission_id' => 'sometimes|integer|min:1',
            'minimum_minutes' => 'required|integer|between:1,1440',
            'not_before' => 'sometimes|date_format:Y-m-d\TH:i:sP',
            'maintenance_mode' => 'sometimes|in:closed,coordinated,overnight',
            'target' => 'sometimes|in:sistema,tienda',
            'client_ecommerce_id' => 'sometimes|nullable|integer|min:1',
            'expected_message_id' => 'required|integer|min:1',
        ]);
        $resultado = DB::transaction(function () use ($request, $id, $service, $resolver, $data) {
            $ticket = SupportTicket::with('client', 'client_employee')->lockForUpdate()->findOrFail($id);
            $case = $service->assert_current($ticket, [
                'lease_token' => (string) $request->header('X-Support-Lease-Token'),
                'expected_message_id' => $data['expected_message_id'],
                'action' => 'responder',
            ]);
            if (isset($data['mission_id'])) { $case = \App\Models\SupportCodexMission::where('support_ticket_id', $id)->findOrFail($data['mission_id'])->project($case); }
            abort_unless($ticket->contacto_puede_consultar(), 403, 'Este contacto no tiene permiso para consultar datos del negocio.');

            $desde = now();
            if (isset($data['not_before'])) {
                $pedido = Carbon::parse($data['not_before']);
                if ($pedido->greaterThan($desde)) {
                    $desde = $pedido;
                }
            }
            $reoffer = app(SupportCodexUpgradeAgreementService::class)->reoffer_after($ticket, $case);
            if ($reoffer !== null && $reoffer->greaterThan($desde)) {
                $desde = $reoffer;
            }

            if (($data['maintenance_mode'] ?? 'closed') === 'overnight') {
                abort_unless(\App\Services\SupportUpgradeReconfirmationService::available(), 409, 'overnight_upgrade_unavailable');
                $evidence = \App\Models\SupportCodexMissionFixEvidence::current_for($ticket, $case);
                abort_unless($evidence !== null, 409, 'Falta la corrección integrada vigente.');
                $store = \App\Services\SupportMaintenancePolicy::assert_scope($ticket, $evidence, $data);
                $start = \App\Services\SupportUpgradeReconfirmationService::next_overnight($desde);
                return ['window' => ['starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addHour()->toIso8601String()], 'maintenance_mode' => 'overnight', 'minimum_minutes' => 60, 'target' => $data['target'] ?? 'sistema', 'client_ecommerce_id' => $store === null ? null : (int) $store->id];
            }
            if (($data['maintenance_mode'] ?? 'closed') === 'coordinated') {
                abort_unless(\App\Services\SupportMaintenancePolicy::available(), 409, 'maintenance_unavailable');
                $evidence = \App\Models\SupportCodexMissionFixEvidence::current_for($ticket, $case);
                abort_unless($evidence !== null, 409, 'Falta la corrección integrada vigente.');
                $store = \App\Services\SupportMaintenancePolicy::assert_scope($ticket, $evidence, $data);
                return \App\Services\SupportMaintenancePolicy::window($desde, (int) $data['minimum_minutes'], isset($data['not_before']))
                    + ['target' => $data['target'] ?? 'sistema', 'client_ecommerce_id' => $store === null ? null : (int) $store->id];
            }
            return $resolver->primera_ventana_cerrada($ticket->client, $desde, (int) $data['minimum_minutes'], 'America/Argentina/Buenos_Aires');
        });

        return response()->json($resultado);
    }

    public function upgrade_proposal(Request $request, $id, SupportCodexService $service, SupportCodexUpgradeAgreementService $agreements)
    {
        // Coordinación de horarios apagada (contrato C4, 25/11/2026): no se propone horario ni se crea acuerdo.
        abort_unless(\App\Services\SupportUpgradeCoordination::enabled(), 409,
            'upgrade_coordination_disabled: La coordinación de horarios está apagada; la corrección va en la próxima actualización.');
        $data = $request->validate([
            'lease_token' => 'required|string|min:32|max:128',
            'expected_message_id' => 'required|integer|min:1',
            'operation_id' => 'required|string|max:120|regex:/^[a-zA-Z0-9_-]+$/',
            'thread_id' => 'sometimes|string|max:150',
            'supports_human_approval' => 'sometimes|boolean',
            'mission_id' => 'sometimes|integer|min:1',
            'mission_thread_id' => ['required', 'string', 'max:150', 'regex:/\A[a-zA-Z0-9_-]+\z/'],
            'mission_hash' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'starts_at' => 'required|date_format:Y-m-d\TH:i:sP',
            'ends_at' => 'required|date_format:Y-m-d\TH:i:sP',
            'minimum_minutes' => 'required|integer|between:1,1440',
            'maintenance_mode' => 'sometimes|in:closed,coordinated,overnight',
            'target' => 'sometimes|in:sistema,tienda',
            'client_ecommerce_id' => 'sometimes|nullable|integer|min:1',
        ]);

        return response()->json($service->reply((int) $id, $agreements->proposal_input($data, SupportTicket::with('client')->findOrFail($id))));
    }

    public function upgrade_agreement(Request $request, $id, SupportCodexService $service, SupportCodexUpgradeAgreementService $agreements)
    {
        $data = $request->validate([
            'lease_token' => 'required|string|min:32|max:128',
            'expected_message_id' => 'required|integer|min:1',
            'confirmation_message_id' => 'sometimes|integer|min:1',
            'proposal_operation_id' => 'required|string|max:120|regex:/^[a-zA-Z0-9_-]+$/',
            'schedule_id' => 'sometimes|integer|min:1',
            'mission_id' => 'sometimes|integer|min:1',
        ]);

        return response()->json($agreements->accept((int) $id, $data, $service));
    }

    public function upgrade_reconfirmation(Request $request, $id, \App\Services\SupportUpgradeReconfirmationService $service)
    {
        return $this->send_upgrade_notice($request, (int) $id, $service, 'confirm');
    }

    public function upgrade_overnight(Request $request, $id, \App\Services\SupportUpgradeReconfirmationService $service)
    {
        return $this->send_upgrade_notice($request, (int) $id, $service, 'overnight');
    }

    private function send_upgrade_notice(Request $request, int $id, \App\Services\SupportUpgradeReconfirmationService $service, string $kind)
    {
        $data = $request->validate([
            'lease_token' => 'required|string|min:32|max:128', 'expected_message_id' => 'required|integer|min:1',
            'operation_id' => 'required|string|max:120|regex:/^[a-zA-Z0-9_-]+$/',
            'supports_human_approval' => 'sometimes|boolean', 'schedule_id' => 'sometimes|integer|min:1',
            'mission_id' => 'sometimes|integer|min:1', 'thread_id' => 'sometimes|string|max:150',
        ]);
        return response()->json($service->request($id, $data, $kind));
    }

    /**
     * Martín deja asentada una nota en la implementación del cliente del ticket (solo agrega a `data.actions[]` de
     * la etapa; no cambia estados ni manda nada). Exige la reserva vigente del ticket. El cliente y la
     * implementación salen del ticket, nunca del body. Frenos y forma en `SupportCodexService::implementation_note()`.
     *
     * Campo opcional `tipo` (misión `implementacion-agentes-ia`, 28/10/2026): `sistema` (default: sin `tipo` se
     * comporta exactamente como antes) o `agentes`, que deja la nota en la bitácora de la implementación de
     * Agentes de IA abierta del cliente (etapa 1..8). La etapa máxima depende del tipo: 7 del sistema, 8 de agentes.
     *
     * @param Request             $request Body: lease_token, texto (1..1000), etapa (opcional: la actual), tipo (opcional).
     * @param int|string          $id      Id del ticket.
     * @param SupportCodexService $service El servicio del puente.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function implementation_note(Request $request, $id, SupportCodexService $service)
    {
        $es_de_agentes = $request->input('tipo') === SupportCodexService::NOTE_TYPE_AGENTES;
        $data = $request->validate([
            'lease_token' => 'required|string|min:32|max:128',
            'texto' => 'required|string|min:1|max:1000',
            'etapa' => 'sometimes|nullable|integer|between:1,'
                . ($es_de_agentes ? \App\Models\AgentImplementation::LAST_STAGE : \App\Models\Implementation::ULTIMA_ETAPA),
            'tipo' => 'sometimes|nullable|string|in:' . SupportCodexService::NOTE_TYPE_SISTEMA . ',' . SupportCodexService::NOTE_TYPE_AGENTES,
        ]);
        $resultado = $service->implementation_note((int) $id, $data);

        return response()->json($resultado, $resultado['registrada'] ? 201 : 200);
    }

    public function reply(Request $request, $id, SupportCodexService $service)
    {
        $data = $request->validate([
            'supports_human_approval' => 'sometimes|boolean',
            'lease_token' => 'required|string|min:32|max:128',
            'expected_message_id' => 'required|integer|min:1',
            'operation_id' => 'required|string|max:120|regex:/^[a-zA-Z0-9_-]+$/',
            'action' => 'required|in:responder,solicitar_confirmacion,cerrar,escalar,pedir_revision',
            'body' => 'required|string|max:3500',
            'usage_answer' => 'sometimes|boolean|prohibited_unless:action,responder',
            'mission_progress_hash' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/', 'prohibited_unless:action,responder'],
            'mission_progress_state' => 'required_with:mission_progress_hash|in:identificado,en_correccion,integrada|prohibited_unless:action,responder',
            'tour_invitation' => 'sometimes|required|array|prohibited_unless:action,responder',
            'tour_requested' => 'sometimes|boolean|prohibited_unless:action,responder',
            'tour_import_history_id' => 'sometimes|required|integer|min:1|max:' . \App\Services\SupportTourService::MAX_IMPORT_HISTORY_ID,
            // El camino de la invitación (ronda 4). Lo valida SupportCodexService::reply() solo si `tour_requested`
            // viene en true: sin invitación se ignora, y con ella un valor inválido da 422 `tour_path_invalid`.
            'tour_path' => 'sometimes|nullable',
            'attachment' => 'sometimes|required|array',
            'attachment.filename' => 'required_with:attachment|string|max:160',
            'attachment.content_base64' => 'required_with:attachment|string|max:' . \App\Services\SupportCodexOutboundAttachment::MAX_ENCODED_LENGTH,
            'mission' => 'sometimes|nullable|string|max:30000',
            'mission_id' => 'sometimes|integer|min:1',
            'mission_type' => 'sometimes|in:bug,funcionalidad',
            'scope_confirmed_message_id' => 'sometimes|integer|min:1',
            'origin_message_id' => 'sometimes|required|integer|min:1|prohibited_unless:action,escalar',
            'close_on_mission_start' => 'sometimes|boolean|prohibited_unless:action,escalar',
            'review_reason' => 'required_if:action,pedir_revision|nullable|string|max:500',
            'migration_blocked_reason' => 'sometimes|required|string|max:2000|prohibited_unless:action,pedir_revision',
            'thread_id' => 'sometimes|string|max:150',
            'confirmation_message_id' => 'sometimes|nullable|integer|min:1',
            // Contrato C3: sin regla de tipo a propósito; SupportCodexService::reply() devuelve 422
            // `invalid_review_resolution` (un código que el monitor reconoce) si no es true o la acción no corresponde.
            'review_resolved' => 'sometimes',
        ]);
        return response()->json($service->reply((int) $id, $data));
    }

    /**
     * Carril «no necesita respuesta» (contrato C1, misión martin-descripcion-y-actualizaciones, 25/11/2026): Martín da
     * por atendido el último entrante sin escribirle al cliente. Reglas y errores en `SupportCodexService::no_reply()`.
     *
     * @param Request             $request Body: lease_token, expected_message_id, reason (10..300), execution_id?, thread_id?
     * @param int|string          $id      Id del ticket.
     * @param SupportCodexService $service
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function no_reply(Request $request, $id, SupportCodexService $service)
    {
        $data = $request->validate([
            'lease_token' => 'required|string|min:32|max:128',
            'expected_message_id' => 'required|integer|min:1',
            'reason' => 'required|string|min:10|max:300',
            'execution_id' => 'sometimes|nullable|string|max:64',
            'thread_id' => 'sometimes|string|max:150|regex:/^[a-zA-Z0-9_-]+$/',
        ]);
        return response()->json($service->no_reply((int) $id, $data));
    }

    public function release(Request $request, $id, SupportCodexService $service)
    {
        $data = $request->validate([
            'lease_token' => 'required|string|min:32|max:128',
            'thread_id' => 'sometimes|string|max:150',
            'reason' => 'sometimes|nullable|string|max:500',
            'manual_review' => 'sometimes|boolean',
        ]);
        return response()->json($service->release((int) $id, $data));
    }

    public function operation($operation_id, SupportCodexService $service)
    {
        return response()->json($service->operation_result(
            SupportCodexOperation::where('operation_id', $operation_id)->firstOrFail()
        ));
    }

    public function diagnostic(Request $request, $id, SupportCodexService $service, SupportCodexDiagnosticService $diagnostic)
    {
        $data = $request->validate([
            'lease_token' => 'required|string|min:32|max:128',
            'query' => 'required|string|max:1500',
        ]);
        $ticket = SupportTicket::with('client', 'client_employee')->findOrFail($id);
        $service->assert_lease(SupportCodexCase::where('support_ticket_id', $id)->first(), $data['lease_token']);
        abort_unless(SupportCodexSettings::manages($ticket) && $ticket->status === 'open', 409, 'Ticket fuera de atención automática.');
        abort_unless($ticket->contacto_puede_consultar(), 403, 'Este contacto no tiene permiso para consultar datos del negocio.');
        // El ID de cliente/owner/URL no se toma del body: no hay forma de saltar a otra empresa.
        $result = $diagnostic->read($ticket->client, $data['query']);
        if ($result === null) {
            return response()->json(['error' => 'diagnostic_unavailable', 'message' => 'No se pudo consultar el sistema. No se infiere que no tenga datos.'], 502);
        }
        return response()->json(['data' => $result, 'queried_at' => now()->toIso8601String()]);
    }

    public function resume(Request $request, $id, SupportCodexService $service)
    {
        $data = $request->validate([
            'expected_message_id' => 'required|integer|min:1',
            'reason' => 'required|string|max:500',
            'request_confirmation' => 'sometimes|boolean',
            'continue_pending' => 'sometimes|boolean',
        ]);
        return response()->json($service->resume((int) $id, $data));
    }

    /** Registra el encargo confirmado sin crear una operación de WhatsApp o ERP. */
    public function feature_handoff(Request $request, $id, SupportCodexService $service)
    {
        $data = $request->validate([
            'lease_token' => 'required|string|min:32|max:128',
            'expected_message_id' => 'required|integer|min:1',
            'operation_id' => 'required|string|max:120|regex:/^[a-zA-Z0-9_-]+$/',
            'mission' => 'required|string|max:30000',
            'scope_confirmed_message_id' => 'required|integer|min:1',
            'origin_message_id' => 'required|integer|min:1',
            'thread_id' => 'required|string|max:150|regex:/^[a-zA-Z0-9_-]+$/',
        ]);

        return response()->json($service->feature_handoff((int) $id, $data));
    }

    public function mission_started(Request $request, $id, SupportCodexService $service)
    {
        $data = $request->validate([
            'mission_id' => 'required_with:origin_message_id|integer|min:1',
            'mission_thread_id' => 'required|string|max:150|regex:/^[a-zA-Z0-9_-]+$/',
            'mission_hash' => 'required|string|size:64|regex:/^[a-f0-9]{64}$/',
            'origin_message_id' => 'required_with:operation_id|integer|min:1',
            'operation_id' => 'required_with:origin_message_id|string|max:120|regex:/^[a-zA-Z0-9_-]+$/',
            // Quién desarrolla la misión (opcional: un monitor viejo no lo manda).
            'mission_runner' => 'sometimes|in:claude_code,codex',
        ]);
        if ($request->has('mission_type')) {
            $request->validate(['mission_type' => 'required|in:bug,funcionalidad']);
            $data['mission_type'] = $request->input('mission_type');
        }
        // El corredor no es parte del ciclo de la misión: se separa antes de llamar al servicio.
        $runner = $data['mission_runner'] ?? null;
        unset($data['mission_runner']);
        $response = $service->mission_started((int) $id, $data);
        if ($runner !== null) {
            // Sólo se anota (no cambia nada del ciclo) y sólo en la misión del ticket ya vinculada a ese hilo.
            \App\Models\SupportCodexMission::where('support_ticket_id', (int) $id)
                ->where('mission_thread_id', $data['mission_thread_id'])->update(['mission_runner' => $runner]);
        }
        return response()->json($response);
    }

    public function mission_progress(Request $request, $id, SupportCodexService $service)
    {
        $data = $request->validate([
            'mission_id' => 'sometimes|integer|min:1',
            'mission_thread_id' => 'required|string|max:150|regex:/^[a-zA-Z0-9_-]+$/',
            'mission_hash' => 'required|string|size:64|regex:/^[a-f0-9]{64}$/',
            'estado' => 'required|in:identificado,en_correccion',
            'causa' => 'required|string|min:5|max:1000',
            'evidencia' => 'required|string|min:5|max:2000',
            'alternativa' => 'nullable|string|max:1500',
        ]);
        return response()->json($service->register_mission_progress((int) $id, $data));
    }

    public function mission_fix_evidence(Request $request, $id, SupportCodexService $service)
    {
        $repos = 'empresa-api,empresa-spa,admin-api,admin-spa,tienda-api,tienda-spa';
        $sha = ['required', 'string', 'regex:/\A[0-9a-f]{40}\z/'];
        $data = $request->validate([
            'ticket_id' => 'prohibited',
            'mission_id' => 'sometimes|integer|min:1',
            'mission_thread_id' => ['required', 'string', 'max:150', 'regex:/\A[a-zA-Z0-9_-]+\z/'],
            'mission_hash' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'informe' => ['required', 'string', 'regex:~\Ainformes/[0-9]{8}-[a-z0-9][a-z0-9-]{0,100}\.md\z~'],
            'pruebas' => 'required|array|min:1|max:10',
            'pruebas.*' => 'required|string|min:5|max:500',
            'commits' => 'required|array:' . $repos . '|min:1|max:6',
            'commits.*' => $sha,
            'bases_verificadas' => 'required|array:' . $repos . '|min:1|max:6',
            'bases_verificadas.*' => $sha,
            'estado' => 'required|string|in:verificada',
            'owner_notice' => 'sometimes|array:sistema,tienda|min:1|max:2',
            'owner_notice.*' => 'required|array:title,body',
            'owner_notice.*.title' => 'required|string|min:1|max:120',
            'owner_notice.*.body' => 'required|string|min:1|max:1500',
        ]);
        unset($data['ticket_id']);

        return response()->json($service->register_mission_fix_evidence((int) $id, $data));
    }

    public function reconcile(Request $request, $operation_id, SupportCodexService $service)
    {
        $data = $request->validate([
            'outcome' => 'required|in:sent,not_sent',
            'reason' => 'required|string|min:10|max:2000',
            'confirmed_by' => 'required|in:Lucas González',
            'whatsapp_message_id' => 'nullable|string|max:255',
            'erp_message_uuid' => 'nullable|uuid',
            'evidence' => 'required_if:outcome,sent|nullable|string|min:15|max:3000',
        ]);
        return response()->json($service->reconcile((string) $operation_id, $data));
    }

    /**
     * Reenvía el Excel a la instancia del cliente. El modo de soporte para un activo requiere
     * adjunto del ticket y una reserva vigente. Se conserva el modo anterior de la prueba.
     *
     * Body: `attachment_id` (adjunto de ESTE ticket) o `file {filename, content_base64}`; opcionales `model`
     * (article|client|provider), `provider_id`, `origen` y `pdf_attachment_id` (adjunto original cuando `file` deriva de un PDF).
     * Opcional `columnas_previas`: el mapeo de columnas que soporte ya confirmó con el cliente, de 1 a 80
     * `{hoja?, columna, campo}` (`hoja` string ≤120 o null; `columna` en letras `A`..`ZZZ`; `campo` string 1..120:
     * la clave o la etiqueta del campo del negocio, o `ignorar`). Se reenvía como string JSON al análisis de
     * artículos; el sistema del negocio lo aplica y solo pregunta lo que no quedó cubierto. Sin el campo, todo
     * igual que antes. La ruta de solo stock no lo admite (422).
     *
     * Ronda 8 (15/11/2026, `docs/soporte-codex-contrato.md`): `automatizar_prueba: true` con `model` client|provider, la
     * reserva y un adjunto lleva el Excel de contactos de un negocio EN PRUEBA al motor de soporte de empresa con
     * `modo_prueba=1` (sin código). `margen_de_ganancia` (opcional, ya normalizado) viaja solo en la prueba de artículos
     * con automatización y vuelve `margen_previo`.
     *
     * @return \Illuminate\Http\JsonResponse 200 aceptado/analizado_sin_corrida/rechazado · 404 no_es_prueba ·
     *                                       409 ticket_cerrado/sin_api_key/sin_url · 422 · 502 no_responde
     */
    public function import_excel(Request $request, $id, PruebaImportacionService $service, SupportCodexService $soporte)
    {
        abort_if($request->has('alcance'), 422, 'Usá la ruta de importación de solo stock para indicar un alcance.');

        return $this->importar_excel_del_ticket($request, $id, $service, $soporte);
    }

    public function import_excel_stock_existente(Request $request, $id, PruebaImportacionService $service, SupportCodexService $soporte)
    {
        abort_if($request->has('columnas_previas'), 422, 'El mapeo previo de columnas es para la importación general de artículos.');
        abort_unless($request->boolean('automatizar_soporte'), 422, 'El alcance de stock requiere el modo de soporte.');

        return $this->importar_excel_del_ticket($request, $id, $service, $soporte, true);
    }

    private function importar_excel_del_ticket(Request $request, $id, PruebaImportacionService $service, SupportCodexService $soporte, bool $solo_stock = false)
    {
        $data = $request->validate([
            'attachment_id' => 'sometimes|nullable|integer|min:1',
            'file' => 'sometimes|required|array',
            'file.filename' => 'required_with:file|string|max:160',
            'file.content_base64' => 'required_with:file|string|max:14000000',
            'pdf_attachment_id' => 'sometimes|integer|min:1',
            'whatsapp_catalog_url' => 'required_with:whatsapp_catalog_message_id|nullable|string|max:500',
            'whatsapp_catalog_message_id' => 'required_with:whatsapp_catalog_url|nullable|integer|min:1',
            'model' => 'sometimes|nullable|in:article,client,provider',
            'provider_id' => 'sometimes|nullable|integer|min:1',
            'origen' => 'sometimes|nullable|string|max:40',
            'automatizar_soporte' => 'sometimes|boolean',
            // Ronda 8 (D1): la carga sola de clientes o proveedores de un negocio en prueba, con la reserva del turno.
            'automatizar_prueba' => 'sometimes|boolean',
            'lease_token' => 'required_if:automatizar_soporte,true|required_if:automatizar_prueba,true|nullable|string|min:32|max:128',
            'expected_message_id' => 'required_if:automatizar_soporte,true|required_if:automatizar_prueba,true|nullable|integer|min:1',
            // Ronda 8 (D2): la ganancia ya dicha por el dueño, normalizada por el helper. En array: la regex lleva `|`.
            'margen_de_ganancia' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:' . PruebaImportacionService::REGEX_MARGEN,
                function ($atributo, $valor, $falla) {
                    if (is_string($valor) && PruebaImportacionService::margen_valido($valor) === null) {
                        $falla('La ganancia tiene que ser un porcentaje mayor a 0 y hasta 1000, precio:N con N mayor a 0, o despues.');
                    }
                }],
        ] + ($solo_stock ? ['alcance' => 'required|in:' . PruebaImportacionService::ALCANCE_STOCK_EXISTENTE] : [
            // Mapeo de columnas que soporte ya confirmó con el cliente: el sistema no vuelve a preguntarlo.
            'columnas_previas' => 'sometimes|array|min:1|max:80',
            'columnas_previas.*.hoja' => 'sometimes|nullable|string|max:120',
            'columnas_previas.*.columna' => 'required|string|regex:/^[A-Za-z]{1,3}$/',
            'columnas_previas.*.campo' => 'required|string|min:1|max:120',
        ]));
        $margen = isset($data['margen_de_ganancia']) && $data['margen_de_ganancia'] !== null;
        if ($request->boolean('automatizar_prueba')) {
            // La rama de la prueba es solo para clientes y proveedores: los artículos siguen por su camino de siempre.
            abort_if($request->boolean('automatizar_soporte'), 422, 'automatizar_prueba y automatizar_soporte no van juntos.');
            abort_if($solo_stock || ($data['model'] ?? 'article') === 'article', 422, 'automatizar_prueba es para clientes o proveedores (model client|provider).');
            abort_if($margen, 422, 'La ganancia es solo para la carga de artículos.');

            $resultado = DB::transaction(function () use ($id, $data, $service, $soporte) {
                $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
                $puerta = $service->puerta($ticket);
                if ($puerta !== null) {
                    return $puerta;
                }
                if (!$service->automatizacion_disponible($ticket)) {
                    return ['estado' => 'contacto_no_habilitado',
                        'mensaje' => 'La carga de clientes o proveedores de la prueba es solo para el dueño, con la prueba vigente.'];
                }

                $soporte->assert_current($ticket, $data + ['action' => 'responder']);

                return $service->importar_contactos_de_prueba($ticket, $data);
            });

            return response()->json($resultado, $this->http_de_la_importacion($resultado['estado']));
        }
        abort_if($margen && ($request->boolean('automatizar_soporte') || $solo_stock), 422, 'La ganancia al lanzar es solo para la prueba.');
        if ($request->boolean('automatizar_soporte')) {
            $resultado = DB::transaction(function () use ($id, $data, $service, $soporte) {
                $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
                $puerta = $service->puerta_activo($ticket);
                if ($puerta !== null) {
                    return $puerta;
                }

                abort_unless(isset($data['lease_token'], $data['expected_message_id']), 422, 'Hace falta la reserva del turno.');
                $soporte->assert_current($ticket, $data + ['action' => 'responder']);
                // La planilla derivada de un PDF (misión importaciones-de-martin) la sube Martín en una atención
                // posterior: lo que acredita al dueño es el PDF, que el servicio exige entrante del dueño.
                $derivado = isset($data['pdf_attachment_id']) || isset($data['whatsapp_catalog_url']);
                $mensaje = $derivado ? null : SupportMessage::find($data['expected_message_id']);
                if (!$derivado && !$service->es_entrante_del_dueno($ticket, $mensaje)) {
                    return ['estado' => 'archivo_sin_remitente_verificado',
                        'mensaje' => 'Reenviá el Excel desde el WhatsApp registrado del dueño para poder usarlo.'];
                }

                return $service->importar_excel($ticket, $data, true);
            });
        } else {
            $resultado = $service->importar_excel(SupportTicket::findOrFail($id), $data);
        }
        return response()->json($resultado, $this->http_de_la_importacion($resultado['estado']));
    }

    public function import_prueba_resolver(Request $request, $id, SupportCodexService $soporte, PruebaImportacionService $importacion)
    {
        $datos = $request->validate([
            'analysis_uuid' => 'required|uuid',
            'revision' => 'required|integer|min:1',
            'respuestas' => 'required|array|min:1|max:500',
            'respuestas.*' => 'required|string|max:255',
            'lease_token' => 'required|string|min:32|max:128',
            'expected_message_id' => 'required|integer|min:1',
        ]);

        $resultado = DB::transaction(function () use ($id, $datos, $soporte, $importacion) {
            $ticket = SupportTicket::lockForUpdate()->findOrFail($id);
            $soporte->assert_current($ticket, $datos + ['action' => 'responder']);
            $mensaje = SupportMessage::whereKey($datos['expected_message_id'])->where('support_ticket_id', $ticket->id)
                ->where('sender_type', 'user')->first();
            abort_unless($mensaje !== null, 409, 'Hace falta una respuesta del negocio en este ticket.');

            return $importacion->resolver($ticket, $datos, $mensaje);
        });

        return response()->json($resultado['cuerpo'], $resultado['status']);
    }

    /**
     * Reenvía fotos (base64, hasta 25 por pedido) a `admin-sync/ai-excel-import/imagenes` de la instancia del
     * cliente en prueba: el nombre de cada archivo es el código del artículo.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function import_images(Request $request, $id, PruebaImportacionService $service)
    {
        $data = $request->validate([
            'imagenes' => 'required|array|min:1|max:25',
            'imagenes.*.filename' => 'required|string|max:160',
            'imagenes.*.content_base64' => 'required|string|max:5600000',
            'provider_id' => 'sometimes|nullable|integer|min:1',
            'reemplazar' => 'sometimes|nullable|boolean',
        ]);
        $ticket = SupportTicket::findOrFail($id);
        $resultado = $service->importar_imagenes($ticket, $data);
        return response()->json($resultado, $this->http_de_la_importacion($resultado['estado']));
    }

    /**
     * El HTTP que corresponde a cada `estado` de la importación. Lo que contestó la INSTANCIA viaja adentro
     * de un 200 (`http` + `cuerpo`), como en el puente: un 422 del cliente no es un 422 del admin.
     *
     * @param string $estado
     *
     * @return int
     */
    private function http_de_la_importacion(string $estado): int
    {
        $tabla = [
            'aceptado' => 200,
            'analizado_sin_corrida' => 200,
            'rechazado' => 200,
            'version_vieja' => 200,
            'no_es_prueba' => 404,
            'contacto_no_habilitado' => 403,
            'ticket_cerrado' => 409,
            'sin_api_key' => 409,
            'sin_url' => 409,
            'sin_fuente' => 422,
            'archivo_invalido' => 422,
            'archivo_sin_remitente_verificado' => 422,
            'no_responde' => 502,
        ];
        return isset($tabla[$estado]) ? $tabla[$estado] : 200;
    }

    /**
     * Lo que Martín necesita para cotejar un comprobante de la mensualidad (misión pagos-mensualidades-martin,
     * 14/12/2026): el mes que corresponde y cuánto es, ambos desde el servidor. El cliente sale del ticket.
     *
     * @param Request            $request
     * @param int|string         $id
     * @param PagoPorAgenteService $pagos
     *
     * @return \Illuminate\Http\JsonResponse `importe_esperado_centavos` y `periodo_que_corresponde` al tope del JSON.
     */
    public function mensualidad_a_pagar(Request $request, $id, PagoPorAgenteService $pagos)
    {
        $ticket = SupportTicket::with('client')->findOrFail($id);
        $resultado = $pagos->a_pagar($ticket);

        return response()->json($resultado['cuerpo'], $resultado['status']);
    }

    /**
     * Registra el pago de la mensualidad que el cliente comprobó con una captura. Todo lo que decide plata se
     * decide en `PagoPorAgenteService`; esta ruta sólo valida el contrato y delega. La reserva viaja en el body
     * (`lease_token`) o en el header `X-Support-Lease-Token`.
     *
     * 🔴 Contrato de la respuesta: `registrada`, `pago_guardado` y `cartel` quedan al tope del JSON, y `pago.id` es el
     * id que Martín adjunta al ticket. 201 si registró, 200 `registrada: false` si era una repetición.
     *
     * @param Request              $request
     * @param int|string           $id
     * @param PagoPorAgenteService $pagos
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function mensualidad_pago(Request $request, $id, PagoPorAgenteService $pagos)
    {
        $header = trim((string) $request->header('X-Support-Lease-Token'));
        if ($header !== '') {
            $request->merge(['lease_token' => $header]);
        }

        // El medio se acepta sin importar mayúsculas ('transferencia'); se guarda en la forma de `MEDIOS`.
        if ($request->filled('medio') && is_string($request->input('medio')) && PagoPorAgenteService::medio_normalizado($request->input('medio')) !== null) {
            $request->merge(['medio' => PagoPorAgenteService::medio_normalizado($request->input('medio'))]);
        }

        // Validación acá (y no sólo en el servicio) porque es plata y es contrato: el cliente de la ruta es un agente.
        $datos = $request->validate([
            'lease_token'          => 'required|string|min:32|max:128',
            'operation_id'         => ['required', 'string', 'max:120', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'attachment_id'        => 'required|integer|min:1',
            'importe'              => ['required', 'regex:/^\d{1,9}([.,]\d{1,2})?$/'],
            'periodo'              => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'fecha_pago'           => 'nullable|date_format:Y-m-d',
            'referencia_operacion' => 'nullable|string|max:80',
            'medio'                => 'nullable|in:' . implode(',', PagoPorAgenteService::MEDIOS),
            'expected_message_id'  => 'nullable|integer|min:1',
        ]);

        try {
            $resultado = $pagos->registrar(SupportTicket::with('client')->findOrFail($id), (string) $datos['lease_token'], $datos);
        } catch (HttpException $e) {
            // Los frenos de la reserva (`codigo: texto`), con la misma forma que las demás rutas del monitor.
            $partes = explode(': ', (string) $e->getMessage(), 2);
            $codigo = count($partes) === 2 && preg_match('/^[a-z_]+$/', $partes[0]) ? $partes[0] : 'error';

            return response()->json(['error' => $codigo, 'motivo' => $codigo, 'message' => (string) $e->getMessage()], $e->getStatusCode());
        }

        return response()->json($resultado['cuerpo'], $resultado['status']);
    }

    public function attachment($id, $attachment_id)
    {
        $attachment = SupportMessageAttachment::where('id', $attachment_id)
            ->whereHas('message', function ($query) use ($id) {
                $query->where('support_ticket_id', $id);
            })->with('message.ticket')->firstOrFail();
        abort_unless($attachment->message->ticket !== null
            && $attachment->message->ticket->mensaje_confiable_para_codex($attachment->message), 404);
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->path), 404);
        return $disk->download($attachment->path, 'adjunto-' . (int) $attachment->id, [
            'Content-Type' => $attachment->mime ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
