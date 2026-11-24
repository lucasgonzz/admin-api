<?php

namespace Tests\Feature;

use App\Events\SupportMessageReceived;
use App\Events\SupportTicketUpdated;
use App\Models\AdminSetting;
use App\Models\Admin;
use App\Models\Client;
use App\Models\ClientEmployee;
use App\Models\ClientScheduleDay;
use App\Models\ClientScheduleRange;
use App\Models\SupportCodexCase;
use App\Models\SupportCodexOperation;
use App\Models\SupportCodexUpgradeAgreement;
use App\Models\SupportMessage;
use App\Models\SupportMessageAttachment;
use App\Models\SupportTicket;
use App\Models\Version;
use App\Services\ReleaseArtifactService;
use App\Services\SupportAiSuggestionService;
use App\Services\SupportCodexService;
use App\Services\SupportCodexSettings;
use App\Services\SupportWhatsappOpenerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** HTTP real, base del slot y envío sustituido: prueba reservas, duplicados y cierre seguro. */
class SoporteAutomaticoEnCodexTest extends TestCase
{
    use DatabaseTransactions;

    private $headers = ['X-Claude-Task-Key' => 'soporte-codex-test', 'Accept' => 'application/json'];
    private $base = '/api/claude/support-codex';
    private $deliveries;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.claude_task_ingest.key' => 'soporte-codex-test']);
        Carbon::setTestNow(Carbon::parse('2026-10-24 13:00:00'));
        Http::fake(['https://api-cliente.test/*' => Http::response([
            'query_type' => 'stock', 'data' => [['name' => 'Coca', 'stock' => 3]],
        ])]);
        Event::fake([SupportMessageReceived::class, SupportTicketUpdated::class]);
        AdminSetting::set(SupportCodexSettings::KEY_ENABLED, '1');
        AdminSetting::set(SupportCodexSettings::KEY_ACTIVATED_AT, '2026-10-24 12:00:00');
        $this->deliveries = new class extends SupportWhatsappOpenerService {
            public $bodies = [];
            public $ticket_states_during_delivery = [];
            public $success = true;
            public function __construct()
            {
                // El espía no necesita transportes ni resolutores de URL.
            }
            public function deliver_follow_up(SupportTicket $ticket, SupportMessage $message, string $admin_name): array
            {
                $this->bodies[] = $message->body;
                $this->ticket_states_during_delivery[] = $ticket->fresh()->status;
                if ($this->success) {
                    $message->whatsapp_message_id = 'wamid.codex.' . count($this->bodies);
                    $message->save();
                }
                return ['delivery' => $this->success ? 'sent' : 'failed', 'message_id' => $message->whatsapp_message_id,
                    'used_template' => false, 'error' => $this->success ? null : 'Fallo simulado'];
            }
        };
        $this->app->instance(SupportWhatsappOpenerService::class, $this->deliveries);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ticket(): SupportTicket
    {
        $client = Client::create([
            'name' => 'Cliente Codex', 'company_name' => 'Comercio Codex',
            'phone' => '+5493417770000', 'is_active' => true,
            'api_url' => 'https://api-cliente.test', 'api_key' => 'secreto-que-no-sale',
        ]);
        $ticket = SupportTicket::create([
            'client_id' => $client->id, 'client_user_id' => 0, 'status' => 'open',
            'source' => 'whatsapp', 'whatsapp_phone' => $client->phone,
            'opened_at' => now(), 'last_client_message_at' => now(),
        ]);
        $this->inbound($ticket, 'No puedo vender.');
        return $ticket;
    }

    private function inbound(SupportTicket $ticket, string $body): SupportMessage
    {
        $message = SupportMessage::create([
            'support_ticket_id' => $ticket->id, 'sender_type' => 'user', 'body' => $body,
            'kind' => 'text', 'delivered_at' => now(),
        ]);
        $ticket->last_client_message_at = now();
        $ticket->save();
        return $message;
    }

    private function claim(SupportTicket $ticket): array
    {
        $last = SupportMessage::where('support_ticket_id', $ticket->id)->orderByDesc('id')->first();
        return $this->postJson($this->base . '/tickets/' . $ticket->id . '/claim', [
            'worker_id' => 'pc-lucas', 'expected_message_id' => $last->id,
        ], $this->headers)->assertOk()->json();
    }

    private function reply(SupportTicket $ticket, array $claim, array $extra = [])
    {
        return $this->postJson($this->base . '/tickets/' . $ticket->id . '/reply', array_merge([
            'lease_token' => $claim['lease_token'],
            'expected_message_id' => $claim['ticket']['expected_message_id'],
            'operation_id' => 'op-' . $ticket->id . '-' . $claim['ticket']['expected_message_id'],
            'action' => 'responder', 'body' => 'Probá abrir Ventas.',
            'thread_id' => 'thread-ticket-' . $ticket->id,
        ], $extra), $this->headers);
    }

    public function test_ventana_de_upgrade_encuentra_el_receso_y_reserva_la_noche_si_no_alcanza(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26T12:00:00-03:00'));
        $ticket = $this->ticket();
        $this->cargar_turnos_de_upgrade($ticket, 'todos', [['08:00', '13:00'], ['16:00', '21:00']]);
        $claim = $this->claim($ticket);
        $this->assertTrue($claim['ticket']['capabilities']['upgrade_window']);
        $url = $this->base . '/tickets/' . $ticket->id . '/upgrade-window?expected_message_id=' . $claim['ticket']['expected_message_id'];
        $headers = $this->headers + ['X-Support-Lease-Token' => $claim['lease_token']];

        $this->getJson($url . '&minimum_minutes=180', $headers)->assertOk()
            ->assertJsonPath('window.starts_at', '2026-10-26T13:00:00-03:00')
            ->assertJsonPath('window.ends_at', '2026-10-26T16:00:00-03:00');
        $this->getJson($url . '&minimum_minutes=181', $headers)->assertOk()
            ->assertJsonPath('window.starts_at', '2026-10-26T21:00:00-03:00')
            ->assertJsonPath('window.ends_at', '2026-10-27T08:00:00-03:00');
        $this->getJson($url . '&minimum_minutes=150&not_before=' . urlencode('2026-10-26T13:15:01-03:00'), $headers)->assertOk()
            ->assertJsonPath('window.starts_at', '2026-10-26T13:16:00-03:00');
        $this->getJson($url . '&minimum_minutes=180', $this->headers)->assertStatus(423);
        $this->getJson($url . '&minimum_minutes=180', ['Accept' => 'application/json'])->assertUnauthorized();
        $this->inbound($ticket, 'Hoy abrimos durante el receso.');
        $stale = $this->getJson($url . '&minimum_minutes=180', $headers)->assertStatus(409);
        $this->assertStringStartsWith('stale_message:', $stale->json('message'));
        $this->assertSame([], $this->deliveries->bodies);
    }

    public function test_ventana_de_upgrade_respeta_el_dia_propio_y_no_supone_que_un_dia_sin_horario_esta_cerrado(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26T12:00:00-03:00'));
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $url = $this->base . '/tickets/' . $ticket->id . '/upgrade-window?minimum_minutes=120&expected_message_id=' . $claim['ticket']['expected_message_id'];
        $headers = $this->headers + ['X-Support-Lease-Token' => $claim['lease_token']];
        $this->getJson($url, $headers)->assertOk()->assertExactJson(['window' => null, 'reason' => 'sin_configurar']);

        $this->cargar_turnos_de_upgrade($ticket, 'lunes', [['08:00', '23:00']]);
        $this->getJson($url, $headers)->assertOk()->assertExactJson(['window' => null, 'reason' => 'sin_configurar']);

        $this->cargar_turnos_de_upgrade($ticket, 'todos', [['08:00', '13:00'], ['16:00', '21:00']]);
        $this->cargar_turnos_de_upgrade($ticket, 'martes', []);
        $this->getJson($url, $headers)->assertOk()
            ->assertJsonPath('window.starts_at', '2026-10-26T23:00:00-03:00')
            ->assertJsonPath('window.ends_at', '2026-10-28T08:00:00-03:00');
    }

    private function cargar_turnos_de_upgrade(SupportTicket $ticket, string $dia, array $turnos): void
    {
        $horario = new ClientScheduleDay();
        $horario->client_id = $ticket->client_id;
        $horario->day_key = $dia;
        $horario->save();
        foreach ($turnos as $orden => [$desde, $hasta]) {
            $rango = new ClientScheduleRange();
            $rango->client_schedule_day_id = $horario->id;
            $rango->start_time = $desde;
            $rango->end_time = $hasta;
            $rango->sort_order = $orden;
            $rango->save();
        }
    }

    private function toggle_agent(SupportTicket $ticket): void
    {
        $admin = Admin::firstOrCreate(['email' => 'reactivar-' . $ticket->id . '@test.local'], ['name' => 'Lucas', 'password' => bcrypt('prueba')]);
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/support-ticket/' . $ticket->id . '/toggle-claude-auto-reply')->assertOk();
        $ticket->refresh();
    }

    private function prepare_mission(SupportTicket $ticket): SupportCodexCase
    {
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'escalar', 'mission' => 'Corregir la barra del listado que tapa la foto ampliada.'])->assertOk();
        return SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
    }

    private function register_mission(SupportTicket $ticket, SupportCodexCase $case, array $extra = [])
    {
        return $this->postJson($this->base . '/tickets/' . $ticket->id . '/mission-started', array_merge([
            'mission_thread_id' => 'tarea-mision-18', 'mission_hash' => hash('sha256', $case->mission),
        ], $extra), $this->headers);
    }

    public function test_registra_evidencia_de_mision_vigente_sin_retomar_atencion(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $path = $this->base . '/tickets/' . $ticket->id . '/mission-fix-evidence';
        $evidence = $this->mission_evidence($case);
        $this->postJson($path, $evidence, $this->headers)->assertStatus(409);
        $this->register_mission($ticket, $case)->assertOk()->assertJsonPath('ticket.mission_fix_evidence', null);
        $before = $case->fresh()->getAttributes();
        $before_ticket = $ticket->fresh()->getAttributes();

        $this->postJson($path, $evidence, $this->headers)->assertOk()
            ->assertJsonPath('mission_fix_evidence.estado', 'verificada');
        $evidence['commits'] = array_reverse($evidence['commits'], true);
        $this->postJson($path, $evidence, $this->headers)->assertOk();
        $this->assertSame(1, DB::table('support_codex_mission_fix_evidence')->where('support_ticket_id', $ticket->id)->count());
        $this->getJson($this->base . '/tickets/' . $ticket->id, $this->headers)->assertOk()
            ->assertJsonPath('ticket.capabilities.mission_fix_evidence', true)
            ->assertJsonPath('ticket.mission_fix_evidence.mission_hash', $evidence['mission_hash'])
            ->assertJsonPath('ticket.mission_fix_evidence.commits.empresa-api', str_repeat('a', 40));
        $this->assertSame($before, $case->fresh()->getAttributes());
        $this->assertSame($before_ticket, $ticket->fresh()->getAttributes());
        $this->assertCount(1, $this->deliveries->bodies);

        $this->postJson($path, array_replace($evidence, ['pruebas' => ['Suite distinta']]), $this->headers)->assertStatus(409);
        $case->fresh()->update(['mission' => 'Se reemplazó el diagnóstico.']);
        // La misión anterior conserva su identidad aunque el ticket siga con un diagnóstico nuevo.
        $this->postJson($path, $evidence, $this->headers)->assertOk()
            ->assertJsonPath('mission_fix_evidence.mission_hash', $evidence['mission_hash']);
        $this->getJson($this->base . '/tickets/' . $ticket->id, $this->headers)->assertOk()
            ->assertJsonPath('ticket.mission_fix_evidence.mission_hash', $evidence['mission_hash'])
            ->assertJsonCount(2, 'ticket.missions');
    }

    public function test_evidencia_de_mision_rechaza_identidad_y_campos_invalidos(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $this->register_mission($ticket, $case)->assertOk();
        $path = $this->base . '/tickets/' . $ticket->id . '/mission-fix-evidence';
        $evidence = $this->mission_evidence($case);

        $this->postJson($path, $evidence)->assertUnauthorized();
        $this->postJson($path, array_replace($evidence, ['mission_thread_id' => $case->thread_id]), $this->headers)->assertStatus(409);
        foreach ([
            ['estado' => 'por_verificar'],
            ['ticket_id' => $ticket->id],
            ['informe' => '../informe.md'],
            ['pruebas' => ['nombre' => 'Suite real']],
            ['commits' => ['repo-ajeno' => str_repeat('a', 40)]],
            ['commits' => ['empresa-api' => 'corta']],
            ['bases_verificadas' => ['empresa-spa' => str_repeat('d', 40)]],
        ] as $invalid) {
            $this->postJson($path, array_replace($evidence, $invalid), $this->headers)->assertStatus(422);
        }
        $ticket->update(['status' => 'closed']);
        // Cerrar la atención no impide registrar la integración del trabajo que ya estaba iniciado.
        $this->postJson($path, $evidence, $this->headers)->assertOk();
        $this->assertTrue(DB::table('support_codex_mission_fix_evidence')->where('support_ticket_id', $ticket->id)->exists());
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    private function mission_evidence(SupportCodexCase $case): array
    {
        return [
            'mission_thread_id' => 'tarea-mision-18',
            'mission_hash' => hash('sha256', $case->mission),
            'informe' => 'informes/20261103-arreglo-verificado.md',
            'pruebas' => ['Suite de regresión verificada'],
            'commits' => ['empresa-api' => str_repeat('a', 40), 'empresa-spa' => str_repeat('b', 40)],
            'bases_verificadas' => ['empresa-api' => str_repeat('c', 40), 'empresa-spa' => str_repeat('d', 40)],
            'estado' => 'verificada',
        ];
    }

    public function test_upgrade_acordado_requiere_la_propuesta_citada_y_conserva_la_mision(): void
    {
        [$ticket, $case, $data] = $this->preparar_propuesta_upgrade();
        $base = $this->base . '/tickets/' . $ticket->id;
        $reply = $this->postJson($base . '/upgrade-proposal', $data, $this->headers)->assertOk()
            ->assertJsonPath('operation.status', 'sent')->json();
        $offer_id = $reply['operation']['message_id'];
        $this->assertStringContainsString('26/10/2026 a las 13:00', SupportMessage::findOrFail($offer_id)->body);
        $this->postJson($base . '/upgrade-proposal', $data, $this->headers)->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->assertCount(2, $this->deliveries->bodies);
        $this->getJson($this->base . '/pending?supports_upgrade_agreement=1', $this->headers)->assertJsonCount(0, 'tickets');

        $wrong = $this->inbound($ticket, 'Sí, confirmo');
        $wrong->update(['reply_to_message_id' => $case->last_reply_id, 'whatsapp_message_id' => 'wamid.entrada-equivocada']);
        $claim = $this->claim($ticket);
        $accept = ['lease_token' => $claim['lease_token'], 'expected_message_id' => $wrong->id, 'proposal_operation_id' => $data['operation_id']];
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(422);

        $right = $this->inbound($ticket, 'Dale!');
        $right->update(['reply_to_message_id' => $offer_id, 'whatsapp_message_id' => 'wamid.entrada-acuerdo']);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(409);
        $this->postJson($base . '/claim', [
            'worker_id' => 'pc-lucas', 'expected_message_id' => $right->id, 'lease_token' => $claim['lease_token'],
        ], $this->headers)->assertOk();
        $accept['expected_message_id'] = $right->id;
        $result = $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertOk()
            ->assertJsonPath('upgrade_agreement.status', 'accepted')
            ->assertJsonPath('upgrade_agreement.confirmation_message_id', $right->id)->json();
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertOk()
            ->assertJsonPath('upgrade_agreement.accepted_at', $result['upgrade_agreement']['accepted_at']);
        $this->getJson($base, $this->headers)->assertOk()->assertJsonPath('ticket.upgrade_agreement.proposal_message_id', $offer_id);
        $this->assertSame($case->mission, $case->fresh()->mission);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function test_upgrade_acordado_sin_cita_exige_fecha_y_revalida_horario_y_mision(): void
    {
        [$ticket, $case, $data] = $this->preparar_propuesta_upgrade();
        $base = $this->base . '/tickets/' . $ticket->id;
        $this->postJson($base . '/upgrade-proposal', array_replace($data, ['ends_at' => '2026-10-26T16:01:00-03:00']), $this->headers)->assertStatus(409);
        $this->postJson($base . '/upgrade-proposal', $data, $this->headers)->assertOk()->assertJsonPath('operation.status', 'sent');
        $message = $this->inbound($ticket, 'Sí, confirmo');
        $message->update(['whatsapp_message_id' => 'wamid.acuerdo-canonico']);
        $claim = $this->claim($ticket);
        $accept = ['lease_token' => $claim['lease_token'], 'expected_message_id' => $message->id, 'proposal_operation_id' => $data['operation_id']];
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(422);

        $message->update(['body' => 'Confirmo la actualización del 26/10/2026 a las 13:00']);
        $this->cargar_turnos_de_upgrade($ticket, 'lunes', [['08:00', '21:00']]);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(409);
        ClientScheduleDay::where('client_id', $ticket->client_id)->where('day_key', 'lunes')->delete();
        $mission = $case->mission;
        $case->fresh()->update(['mission' => 'Otra corrección pendiente.']);
        // Un diagnóstico B ya no revoca la propuesta identificada de A.
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertOk()
            ->assertJsonPath('upgrade_agreement.status', 'accepted');
        $this->assertSame('Otra corrección pendiente.', $case->fresh()->mission);
        $this->assertSame($data['mission_hash'], \App\Models\SupportCodexMissionFixEvidence::findOrFail(
            SupportCodexUpgradeAgreement::where('support_ticket_id', $ticket->id)->firstOrFail()->mission_fix_evidence_id)->mission_hash);
        $case->fresh()->update(['mission' => $mission]);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertOk()
            ->assertJsonPath('upgrade_agreement.status', 'accepted');
    }

    public function test_upgrade_acordado_preserva_la_aprobacion_y_el_texto_exacto(): void
    {
        [$ticket, $case, $data] = $this->preparar_propuesta_upgrade();
        $ticket->update(['requiere_verificacion_mensajes' => true]);
        $base = $this->base . '/tickets/' . $ticket->id;
        $draft = $this->postJson($base . '/upgrade-proposal', $data, $this->headers)->assertOk()
            ->assertJsonPath('operation.status', 'awaiting_approval')->json();
        $this->assertCount(1, $this->deliveries->bodies);
        $admin = Admin::create(['name' => 'Lucas', 'email' => uniqid('propuesta') . '@test.local', 'password' => bcrypt('prueba')]);
        $path = '/api/admin/support-message/' . $draft['operation']['message_id'] . '/approve-ai-draft';
        $this->actingAs($admin, 'sanctum')->postJson($path, ['body' => 'Podemos actualizar a las 14:00.'])->assertStatus(422);
        $this->assertCount(1, $this->deliveries->bodies);
        $this->postJson($path)->assertOk()->assertJsonPath('delivered', true);
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function test_upgrade_acordado_reofrece_una_ventana_vencida_solo_sin_envio_incierto(): void
    {
        [$ticket, $case, $data] = $this->preparar_propuesta_upgrade();
        $base = $this->base . '/tickets/' . $ticket->id;
        $sent = $this->postJson($base . '/upgrade-proposal', $data, $this->headers)->assertOk()->json();
        Carbon::setTestNow(Carbon::parse('2026-10-26T13:01:00-03:00'));
        $operation = SupportCodexOperation::where('operation_id', $data['operation_id'])->firstOrFail();
        $operation->update(['status' => 'unknown']);
        $pending = $this->base . '/pending?supports_upgrade_agreement=1';
        $this->getJson($pending, $this->headers)->assertJsonCount(0, 'tickets');
        $operation->update(['status' => 'sent']);
        $this->getJson($pending, $this->headers)->assertJsonPath('tickets.0.reason', 'fix_ready_for_upgrade');
        $claim = $this->postJson($base . '/claim', [
            'worker_id' => 'pc-lucas', 'expected_message_id' => $sent['operation']['message_id'], 'supports_upgrade_agreement' => true,
        ], $this->headers)->assertOk()->json();
        $next = array_replace($data, [
            'operation_id' => $data['operation_id'] . '-nueva', 'lease_token' => $claim['lease_token'],
            'expected_message_id' => $sent['operation']['message_id'],
            'starts_at' => '2026-10-26T21:00:00-03:00', 'ends_at' => '2026-10-27T08:00:00-03:00',
        ]);
        $this->postJson($base . '/upgrade-proposal', $next, $this->headers)->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->getJson($pending, $this->headers)->assertJsonCount(0, 'tickets');
    }

    public function test_corte_coordinado_de_quince_minutos_se_acuerda_aunque_el_negocio_este_abierto(): void
    {
        [$ticket, $case, $data] = $this->preparar_propuesta_upgrade();
        $this->cargar_turnos_de_upgrade($ticket, 'lunes', [['08:00', '21:00']]);
        $data = array_replace($data, ['maintenance_mode' => 'coordinated', 'target' => 'sistema', 'minimum_minutes' => 15,
            'starts_at' => '2026-10-26T12:30:00-03:00', 'ends_at' => '2026-10-26T12:45:00-03:00']);
        $base = $this->base . '/tickets/' . $ticket->id;
        $this->postJson($base . '/upgrade-proposal', array_replace($data, ['ends_at' => '2026-10-26T12:46:00-03:00']), $this->headers)->assertStatus(422);
        $sent = $this->postJson($base . '/upgrade-proposal', $data, $this->headers)->assertOk()->assertJsonPath('operation.status', 'sent')->json('operation');
        $body = SupportMessage::findOrFail($sent['message_id'])->body;
        $this->assertStringContainsString('entre 15 y 30 minutos', $body);
        $this->assertStringContainsString('sin que nadie use el sistema ni la tienda afectada', $body);
        $this->assertStringContainsString('Al llegar la hora te vamos a pedir que confirmes antes de empezar', $body);
        $this->assertStringContainsString('"Confirmo la actualización del 26/10/2026 a las 12:30 del sistema"', $body);
        $inbound = $this->inbound($ticket, 'Confirmo la actualización del 26/10/2026 a las 12:30 del sistema');
        $inbound->update(['whatsapp_message_id' => 'wamid.coordinado-' . $ticket->id]);
        $lease = $this->claim($ticket);
        $this->postJson($base . '/upgrade-agreement', ['lease_token' => $lease['lease_token'], 'expected_message_id' => $inbound->id,
            'proposal_operation_id' => $sent['id']], $this->headers)->assertOk()
            ->assertJsonPath('upgrade_agreement.status', 'accepted')->assertJsonPath('upgrade_agreement.maintenance_mode', 'coordinated');
        $this->assertSame('open', $ticket->fresh()->status);
    }

    public function test_ventana_coordinada_da_margen_de_release_con_segundos_y_respeta_horario_elegido(): void
    {
        [$ticket, $case, $data] = $this->preparar_propuesta_upgrade();
        Carbon::setTestNow(Carbon::parse('2026-10-26T12:00:23-03:00'));
        $url = $this->base . '/tickets/' . $ticket->id . '/upgrade-window?minimum_minutes=15&maintenance_mode=coordinated&target=sistema&expected_message_id=' . $data['expected_message_id'];
        $headers = $this->headers + ['X-Support-Lease-Token' => $data['lease_token']];
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('window.starts_at', '2026-10-26T13:31:00-03:00')
            ->assertJsonPath('window.ends_at', '2026-10-26T13:46:00-03:00')->assertJsonPath('target', 'sistema');
        $this->getJson($url . '&not_before=' . urlencode('2026-10-26T12:35:00-03:00'), $headers)->assertOk()
            ->assertJsonPath('window.starts_at', '2026-10-26T12:35:00-03:00');
    }

    /** @dataProvider formatos_de_confirmacion_copiada */
    public function test_tienda_acepta_frase_completa_copiada_con_comillas_y_conserva_guardas(string $opening, string $closing): void
    {
        [$ticket, $case, $data] = $this->preparar_propuesta_upgrade();
        $store = \App\Models\ClientEcommerce::create(['client_id' => $ticket->client_id, 'domain' => 'doblep.test',
            'spa_url' => 'https://doblep.test', 'api_url' => 'https://api.doblep.test', 'status' => 'active']);
        $evidence = \App\Models\SupportCodexMissionFixEvidence::where('support_ticket_id', $ticket->id)->firstOrFail();
        $payload = $evidence->payload; $payload['commits'] = ['tienda-api' => str_repeat('a', 40)]; $evidence->update(['payload' => $payload]);
        $data = array_replace($data, ['maintenance_mode' => 'coordinated', 'target' => 'tienda', 'client_ecommerce_id' => $store->id,
            'minimum_minutes' => 30, 'ends_at' => '2026-10-26T13:30:00-03:00']);
        $base = $this->base . '/tickets/' . $ticket->id;
        $sent = $this->postJson($base . '/upgrade-proposal', $data, $this->headers)->assertOk()->json('operation');
        $agreement = SupportCodexUpgradeAgreement::where('support_ticket_id', $ticket->id)->firstOrFail();
        $mission = \App\Models\SupportCodexMission::where('support_ticket_id', $ticket->id)->firstOrFail();
        $phrase = $agreement->confirmation_phrase;
        $message = $this->inbound($ticket, $opening . $phrase . $closing);
        $message->update(['whatsapp_message_id' => 'wamid.copia-' . $ticket->id]);
        $claim = $this->claim($ticket);
        $accept = ['lease_token' => $claim['lease_token'], 'expected_message_id' => $message->id,
            'proposal_operation_id' => $sent['id'], 'mission_id' => $mission->id];
        foreach (['Sí, confirmo', 'No ' . $phrase, $phrase . ' pero no ahora', str_replace('26/10/2026', '27/10/2026', $phrase),
            str_replace('13:00', '14:00', $phrase), str_replace('doblep.test', 'otra.test', $phrase),
            str_replace('de la tienda', 'del sistema', $phrase), '"' . $phrase, '“' . $phrase . '»'] as $wrong) {
            $message->update(['body' => $wrong]);
            $response = $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(422);
            $this->assertStringContainsString('No se modificó el acuerdo ni se autorizó el corte', $response->json('message'));
            $this->assertNull($agreement->fresh()->accepted_at);
            $this->assertNull($agreement->fresh()->confirmation_message_id);
        }
        $message->update(['body' => $opening . $phrase . $closing, 'reply_to_message_id' => $data['expected_message_id']]);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(422);
        $message->update(['reply_to_message_id' => null]);
        $other_ticket = $this->ticket();
        $other_message = $this->inbound($other_ticket, $opening . $phrase . $closing);
        $other_message->update(['whatsapp_message_id' => 'wamid.otro-ticket-' . $ticket->id]);
        $this->postJson($base . '/upgrade-agreement', array_replace($accept, ['expected_message_id' => $other_message->id]), $this->headers)->assertStatus(409);
        $this->postJson($base . '/upgrade-agreement', array_replace($accept, ['mission_id' => 999999999]), $this->headers)->assertStatus(409);
        $outbound = SupportMessage::findOrFail($sent['message_id']);
        $original_body = $outbound->body;
        $outbound->update(['body' => $original_body . ' Cambio de horario.']);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(422);
        $outbound->update(['body' => $original_body]);
        $ticket->update(['source' => 'erp']);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(403);
        $ticket->update(['source' => 'whatsapp']);
        $notice = SupportMessage::create(['support_ticket_id' => $ticket->id, 'sender_type' => 'admin', 'kind' => 'text',
            'body' => 'Estamos corrigiendo el registro de tu confirmación.', 'whatsapp_message_id' => 'wamid.avance-' . $ticket->id]);
        // La reserva vigente ya fue actualizada por el circuito que emitió el aviso.
        $case->fresh()->update(['expected_message_id' => $notice->id]);
        $this->getJson($base, $this->headers)->assertOk()->assertJsonPath('ticket.capabilities.upgrade_confirmation_message', true);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(409);
        $accept['expected_message_id'] = $notice->id;
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(422);
        $accept['confirmation_message_id'] = $message->id;
        $this->postJson($base . '/upgrade-agreement', array_replace($accept, ['confirmation_message_id' => $other_message->id]), $this->headers)->assertStatus(422);
        $this->postJson($base . '/upgrade-agreement', array_replace($accept, ['confirmation_message_id' => $notice->id]), $this->headers)->assertStatus(422);
        $this->postJson($base . '/upgrade-agreement', array_replace($accept, ['confirmation_message_id' => $data['expected_message_id']]), $this->headers)->assertStatus(422);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertOk()
            ->assertJsonPath('upgrade_agreement.status', 'accepted')->assertJsonPath('upgrade_agreement.target', 'tienda')
            ->assertJsonPath('upgrade_agreement.confirmation_message_id', $message->id);
        $this->assertNotNull($agreement->fresh()->accepted_at);
        $this->assertSame($evidence->id, $agreement->fresh()->mission_fix_evidence_id);
        $this->assertSame($case->mission, $case->fresh()->mission);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertDatabaseMissing('support_codex_scheduled_upgrades', ['agreement_id' => $agreement->id]);
        $later = $this->inbound($ticket, 'Esperen, todavía estamos usando la tienda');
        $later->update(['whatsapp_message_id' => 'wamid.posterior-' . $ticket->id]);
        $claim = $this->postJson($base . '/claim', ['worker_id' => 'pc-lucas', 'expected_message_id' => $later->id,
            'lease_token' => $accept['lease_token']], $this->headers)->assertOk()->json();
        $accept = array_replace($accept, ['lease_token' => $claim['lease_token'], 'expected_message_id' => $later->id]);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(422);
        $later->update(['body' => 'Gracias']);
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(422);
        $this->assertSame((int) $message->id, (int) $agreement->fresh()->confirmation_message_id);
        // Una propuesta nueva enviada invalida la anterior aunque su frase siga siendo exacta.
        $new_operation = SupportCodexOperation::where('operation_id', $sent['id'])->firstOrFail()->replicate();
        $new_operation->operation_id = 'propuesta-nueva-' . $ticket->id;
        $new_operation->save();
        $new_agreement = $agreement->replicate();
        $new_agreement->support_codex_operation_id = $new_operation->id;
        $new_agreement->accepted_at = null;
        $new_agreement->confirmation_message_id = null;
        $new_agreement->save();
        $this->postJson($base . '/upgrade-agreement', $accept, $this->headers)->assertStatus(409)
            ->assertJsonPath('message', 'proposal_not_current: La propuesta no es la última enviada para esta corrección.');
        $this->assertNull($new_agreement->fresh()->accepted_at);
    }

    public function formatos_de_confirmacion_copiada(): array
    {
        return ['dobles exteriores y punto' => ['"', '".'], 'punto interior' => ['"', '."'],
            'angulares' => ['«', '».'], 'tipográficas' => ['“', '”!'], 'simples' => ["'", "'."], 'sin comillas' => ['', '.']];
    }

    public function test_tienda_tiene_destino_visible_release_propio_y_programacion_por_acuerdo(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        config(['services.support_codex_scheduled_upgrades.enabled' => true]);
        [$ticket, $case, $data] = $this->preparar_propuesta_upgrade();
        $old = \App\Models\EcommerceVersion::create(['version' => '97.1.0', 'status' => 'published']);
        $store = \App\Models\ClientEcommerce::create(['client_id' => $ticket->client_id, 'domain' => 'tienda-coordinada.test',
            'spa_url' => 'https://tienda-coordinada.test', 'api_url' => 'https://tienda-coordinada.test/api', 'status' => 'active', 'ecommerce_version_id' => $old->id]);
        $evidence = \App\Models\SupportCodexMissionFixEvidence::where('support_ticket_id', $ticket->id)->firstOrFail();
        $payload = $evidence->payload; $payload['commits'] = ['tienda-api' => str_repeat('a', 40)]; $evidence->update(['payload' => $payload]);
        $data = array_replace($data, ['maintenance_mode' => 'coordinated', 'target' => 'tienda', 'client_ecommerce_id' => $store->id,
            'minimum_minutes' => 15, 'ends_at' => '2026-10-26T13:15:00-03:00']);
        $base = $this->base . '/tickets/' . $ticket->id;
        $sent = $this->postJson($base . '/upgrade-proposal', $data, $this->headers)->assertOk()->json('operation');
        $this->assertStringContainsString('tienda-coordinada.test', SupportMessage::findOrFail($sent['message_id'])->body);
        $inbound = $this->inbound($ticket, 'Sí, confirmo');
        $inbound->update(['reply_to_message_id' => $sent['message_id'], 'whatsapp_message_id' => 'wamid.tienda-acuerdo-' . $ticket->id]);
        $lease = $this->claim($ticket);
        $this->postJson($base . '/upgrade-agreement', ['lease_token' => $lease['lease_token'], 'expected_message_id' => $inbound->id,
            'proposal_operation_id' => $sent['id']], $this->headers)->assertOk()->assertJsonPath('upgrade_agreement.target', 'tienda');
        $agreement = SupportCodexUpgradeAgreement::where('support_ticket_id', $ticket->id)->firstOrFail();
        $github = \Mockery::mock(ReleaseArtifactService::class);
        $github->shouldReceive('support_fix_is_ancestor')->andReturn(true);
        $github->shouldReceive('verify_support_release')->andReturn(true);
        $this->app->instance(ReleaseArtifactService::class, $github);
        $claim = ['agreement_id' => $agreement->id, 'target' => 'tienda', 'draft_version_id' => null, 'draft_version' => '97.1.1',
            'develop' => ['tienda-api' => str_repeat('e', 40), 'tienda-spa' => str_repeat('f', 40)]];
        $this->postJson($base . '/release-claim', array_replace($claim, ['target' => 'sistema']), $this->headers)->assertStatus(409);
        $claimed = $this->postJson($base . '/release-claim', $claim, $this->headers)->assertOk()->assertJsonPath('release.target', 'tienda')->json('release');
        $proof = ['agreement_id' => $agreement->id, 'target' => 'tienda', 'version_id' => $claimed['version_id'], 'version' => '97.1.1',
            'develop' => $claim['develop'], 'trigger_commits' => ['tienda-api' => str_repeat('1', 40), 'tienda-spa' => str_repeat('2', 40)],
            'tag_commits' => ['tienda-api' => str_repeat('1', 40), 'tienda-spa' => str_repeat('2', 40)], 'artifacts' => [
                'tienda-api' => ['id' => 1, 'size' => 100, 'name' => 'tienda-api-v97.1.1.zip', 'sha256' => str_repeat('a', 64)],
                'tienda-spa' => ['id' => 2, 'size' => 200, 'name' => 'tienda-spa-v97.1.1-dist.zip', 'sha256' => str_repeat('b', 64)]]];
        $this->postJson($base . '/release-published', $proof, $this->headers)->assertOk()->assertJsonPath('release.status', 'published');
        $this->assertSame('published', \App\Models\EcommerceVersion::findOrFail($claimed['version_id'])->status);
        $erp = Version::create(['version' => '97.7.0', 'status' => 'published']);
        $api = \App\Models\ClientApi::create(['client_id' => $ticket->client_id, 'url' => 'https://coordinado-api.test', 'path' => 'coordinado/api']);
        $ticket->client->update(['user_id' => 99009900, 'current_version_id' => $erp->id, 'active_client_api_id' => $api->id]);
        $this->postJson($base . '/schedule-upgrade', ['target' => 'tienda', 'agreement_id' => $agreement->id, 'version_id' => $claimed['version_id']], $this->headers)
            ->assertCreated()->assertJsonPath('scheduled_upgrade.target', 'tienda')->assertJsonPath('scheduled_upgrade.client_ecommerce_id', $store->id);
        $ssh = $this->createMock(\App\Services\EnvSshService::class);
        $ssh->method('read_coordinated_upgrade_activity_for')->willReturn(['usuarios_activos' => 0, 'ventas_recientes' => 0, 'trabajos_pendientes' => 0]);
        $this->app->instance(\App\Services\EnvSshService::class, $ssh);
        Carbon::setTestNow(Carbon::parse('2026-10-26T13:00:45-03:00'));
        app(\App\Services\SupportScheduledUpgradeService::class)->tick();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
        $row = \App\Models\SupportCodexScheduledUpgrade::where('agreement_id', $agreement->id)->firstOrFail();
        $this->assertSame('esperando_reconfirmacion', $row->reason);
        $lease = $this->postJson($base . '/claim', ['worker_id' => 'pc-lucas', 'expected_message_id' => $inbound->id,
            'supports_upgrade_agreement' => true], $this->headers)->assertOk()->json();
        $notice = $this->postJson($base . '/upgrade-reconfirmation', ['lease_token' => $lease['lease_token'],
            'expected_message_id' => $inbound->id, 'operation_id' => 'reconfirmar-tienda-' . $ticket->id,
            'schedule_id' => $row->id], $this->headers)->assertOk()->assertJsonPath('operation.status', 'sent')->json('operation');
        $confirmation = $this->inbound($ticket, 'Sí');
        $confirmation->update(['reply_to_message_id' => $notice['message_id'], 'whatsapp_message_id' => 'wamid.reconfirmar-tienda-' . $ticket->id]);
        $lease = $this->claim($ticket);
        $this->postJson($base . '/upgrade-agreement', ['lease_token' => $lease['lease_token'], 'expected_message_id' => $confirmation->id,
            'proposal_operation_id' => $notice['id'], 'schedule_id' => $row->id], $this->headers)->assertOk()
            ->assertJsonPath('upgrade_reconfirmation.status', 'confirmed');
        Carbon::setTestNow(now()->addSeconds(31));
        app(\App\Services\SupportScheduledUpgradeService::class)->tick();
        app(\App\Services\SupportScheduledUpgradeService::class)->tick();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RunEcommerceInstallationJob::class, 1);
        $row = \App\Models\SupportCodexScheduledUpgrade::where('agreement_id', $agreement->id)->firstOrFail();
        $this->assertSame('starting', $row->status); $this->assertNull($row->live_touched_at);
        $this->assertNotNull($row->ecommerce_installation_id);
        $store->update(['domain' => 'otro-destino.test']);
        $this->assertSame('alcance_de_mantenimiento_cambio', app(\App\Services\SupportUpgradePreflight::class)->inspect($agreement->id, $row)['reason']);
    }

    private function preparar_propuesta_upgrade(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26T12:00:00-03:00'));
        $ticket = $this->ticket();
        $this->cargar_turnos_de_upgrade($ticket, 'todos', [['08:00', '13:00'], ['16:00', '21:00']]);
        $case = $this->prepare_mission($ticket);
        $this->register_mission($ticket, $case)->assertOk();
        $base = $this->base . '/tickets/' . $ticket->id;
        $evidence = $this->mission_evidence($case);
        $this->postJson($base . '/mission-fix-evidence', $evidence, $this->headers)->assertOk();
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->getJson($this->base . '/pending?supports_upgrade_agreement=1', $this->headers)->assertOk()
            ->assertJsonPath('tickets.0.reason', 'fix_ready_for_upgrade');
        $claim = $this->postJson($base . '/claim', [
            'worker_id' => 'pc-lucas', 'expected_message_id' => $case->last_reply_id, 'supports_upgrade_agreement' => true,
        ], $this->headers)->assertOk()->json();
        return [$ticket, $case, [
            'lease_token' => $claim['lease_token'], 'expected_message_id' => $case->last_reply_id,
            'operation_id' => 'propuesta-upgrade-' . $ticket->id, 'thread_id' => $claim['ticket']['thread_id'],
            'supports_human_approval' => true, 'mission_thread_id' => $evidence['mission_thread_id'],
            'mission_hash' => $evidence['mission_hash'], 'minimum_minutes' => 180,
            'starts_at' => '2026-10-26T13:00:00-03:00', 'ends_at' => '2026-10-26T16:00:00-03:00',
        ]];
    }

    public function test_release_de_soporte_publica_solo_el_borrador_reclamado_con_los_dos_artefactos(): void
    {
        [$ticket, $agreement, $acceptance_lease] = $this->aceptar_propuesta_para_release();
        $draft = Version::create(['version' => '99.998.1', 'title' => 'Arreglo', 'status' => 'draft']);
        $base = $this->base . '/tickets/' . $ticket->id;
        $github = \Mockery::mock(ReleaseArtifactService::class);
        $github->shouldReceive('support_fix_is_ancestor')->andReturn(true);
        $github->shouldReceive('verify_support_release')->with('empresa-api', \Mockery::any(), \Mockery::any(), \Mockery::any(), \Mockery::any(), \Mockery::any())->andReturn(true);
        $github->shouldReceive('verify_support_release')->with('empresa-spa', \Mockery::any(), \Mockery::any(), \Mockery::any(), \Mockery::any(), \Mockery::any())->andReturn(false, true);
        $this->app->instance(ReleaseArtifactService::class, $github);

        $this->getJson($this->base . '/release-work')->assertUnauthorized();
        $this->getJson($this->base . '/release-work', $this->headers)->assertOk()
            ->assertJsonPath('work.0.agreement_id', $agreement->id)
            ->assertJsonPath('work.0.release', null);
        $claim = $this->release_claim_payload($agreement, $draft);
        $this->postJson($base . '/release-claim', $claim, $this->headers)->assertOk()->assertJsonPath('release.status', 'claimed');
        $this->postJson($base . '/release-claim', $claim, $this->headers)->assertOk()->assertJsonPath('release.status', 'claimed');
        $this->postJson($base . '/release-claim', array_replace($claim, ['draft_version' => '99.998.2']), $this->headers)->assertStatus(409);

        $proof = $this->release_proof_payload($agreement, $draft, $claim['develop']);
        $this->postJson($base . '/release-published', $proof, $this->headers)->assertStatus(422);
        $this->assertSame('draft', $draft->fresh()->status);
        $this->postJson($base . '/release-published', $proof, $this->headers)->assertOk()
            ->assertJsonPath('release.status', 'published')->assertJsonPath('release.version_id', $draft->id);
        $this->postJson($base . '/release-published', $proof, $this->headers)->assertOk()->assertJsonPath('release.status', 'published');
        $this->postJson($base . '/release-published', array_replace($proof, ['title' => 'Otra evidencia']), $this->headers)->assertStatus(409);
        $this->assertSame('published', $draft->fresh()->status);
        $this->assertDatabaseHas('support_codex_release_claims', ['agreement_id' => $agreement->id, 'version_id' => $draft->id, 'active_key' => null]);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(2, $this->deliveries->bodies);

        DB::table('support_codex_scheduled_upgrades')->insert([
            'agreement_id' => $agreement->id, 'support_ticket_id' => $ticket->id, 'client_id' => $ticket->client_id,
            'client_api_id' => 1, 'from_version_id' => 1, 'version_id' => $draft->id, 'version' => $draft->version,
            'artifacts' => json_encode($proof['artifacts']), 'status' => 'blocked',
            'starts_at_utc' => $agreement->starts_at_utc, 'ends_at_utc' => $agreement->ends_at_utc,
        ]);
        $this->getJson($base . '/upgrade-window?minimum_minutes=180&expected_message_id=' . $agreement->confirmation_message_id,
            $this->headers + ['X-Support-Lease-Token' => $acceptance_lease])->assertOk()
            ->assertJsonPath('window.starts_at', '2026-10-26T21:00:00-03:00');
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $evidence = $this->mission_evidence($case);
        $offer = $this->postJson($base . '/upgrade-proposal', [
            'lease_token' => $acceptance_lease, 'expected_message_id' => $agreement->confirmation_message_id,
            'operation_id' => 'propuesta-nueva-' . $ticket->id, 'mission_thread_id' => $evidence['mission_thread_id'],
            'mission_hash' => $evidence['mission_hash'], 'minimum_minutes' => 180,
            'starts_at' => '2026-10-26T21:00:00-03:00', 'ends_at' => '2026-10-27T08:00:00-03:00',
        ], $this->headers)->assertOk()->assertJsonPath('operation.status', 'sent')->json('operation');
        $inbound = $this->inbound($ticket, 'Sí, confirmo');
        $inbound->update(['reply_to_message_id' => $offer['message_id'], 'whatsapp_message_id' => 'wamid.reoferta-' . $ticket->id]);
        $lease = $this->claim($ticket);
        $this->postJson($base . '/upgrade-agreement', ['expected_message_id' => $inbound->id, 'lease_token' => $lease['lease_token'],
            'proposal_operation_id' => $offer['id']], $this->headers)->assertOk();
        $this->getJson($this->base . '/release-work', $this->headers)->assertOk()->assertJsonPath('work.0.release.status', 'reusable');
        $new_agreement = SupportCodexUpgradeAgreement::where('support_ticket_id', $ticket->id)->latest('id')->firstOrFail();
        $this->postJson($base . '/release-claim', $this->release_claim_payload($new_agreement, $draft), $this->headers)->assertOk()
            ->assertJsonPath('release.status', 'published')->assertJsonPath('release.version_id', $draft->id);
    }

    public function test_release_de_soporte_corta_si_cambia_el_acuerdo_o_el_borrador(): void
    {
        [$ticket, $agreement] = $this->aceptar_propuesta_para_release();
        $draft = Version::create(['version' => '99.998.3', 'title' => 'Arreglo', 'status' => 'draft']);
        $base = $this->base . '/tickets/' . $ticket->id;
        $github = \Mockery::mock(ReleaseArtifactService::class);
        $github->shouldReceive('support_fix_is_ancestor')->andReturn(true);
        $github->shouldReceive('verify_support_release')->andReturn(true);
        $this->app->instance(ReleaseArtifactService::class, $github);
        $claim = $this->release_claim_payload($agreement, $draft);
        $this->postJson($base . '/release-claim', $claim, $this->headers)->assertOk();

        Version::create(['version' => '99.998.4', 'title' => 'Otro borrador', 'status' => 'draft']);
        $proof = $this->release_proof_payload($agreement, $draft, $claim['develop']);
        $this->postJson($base . '/release-published', $proof, $this->headers)->assertStatus(409);
        $this->inbound($ticket, 'No actualicen hoy.');
        $response = $this->postJson($base . '/release-published', $proof, $this->headers)->assertStatus(409);
        $this->assertStringStartsWith('release_agreement_changed:', $response->json('message'));
        $this->assertSame('draft', $draft->fresh()->status);
        $this->getJson($this->base . '/release-work', $this->headers)->assertJsonCount(0, 'work');
    }

    public function test_release_de_soporte_reserva_codigo_de_borrador_vacio_y_preserva_candado_ambiguo(): void
    {
        [$ticket, $agreement] = $this->aceptar_propuesta_para_release();
        Version::where('status', 'draft')->update(['status' => 'archived']);
        $base = $this->base . '/tickets/' . $ticket->id;
        $github = \Mockery::mock(ReleaseArtifactService::class);
        $github->shouldReceive('support_fix_is_ancestor')->andReturn(true);
        $github->shouldReceive('support_release_untouched')->twice()->andReturn(true);
        $this->app->instance(ReleaseArtifactService::class, $github);
        $claim = ['agreement_id' => $agreement->id, 'draft_version_id' => null, 'draft_version' => '99.998.5',
            'develop' => ['empresa-api' => str_repeat('e', 40), 'empresa-spa' => str_repeat('f', 40)]];
        $claimed = $this->postJson($base . '/release-claim', $claim, $this->headers)->assertOk()->assertJsonPath('release.version', '99.998.5');
        $draft = Version::findOrFail($claimed->json('release.version_id'));
        $this->postJson($base . '/release-claim', $claim, $this->headers)->assertOk()->assertJsonPath('release.version_id', $draft->id);
        $this->assertSame('99.998.5', $draft->version);

        $failure = ['agreement_id' => $agreement->id, 'reason' => 'workflow_failed', 'partial' => true];
        $this->postJson($base . '/release-blocked', $failure, $this->headers)->assertOk()->assertJsonPath('active', true);
        $this->getJson($this->base . '/release-work', $this->headers)->assertOk()->assertJsonCount(0, 'work')
            ->assertJsonPath('blocked_release.version', '99.998.5');
        $failure['partial'] = false;
        $this->postJson($base . '/release-blocked', $failure, $this->headers)->assertOk()->assertJsonPath('active', false);
        $this->assertSame('draft', $draft->fresh()->status);
    }

    private function aceptar_propuesta_para_release(): array
    {
        [$ticket, , $data] = $this->preparar_propuesta_upgrade();
        $base = $this->base . '/tickets/' . $ticket->id;
        $offer = $this->postJson($base . '/upgrade-proposal', $data, $this->headers)->assertOk()->json('operation');
        $inbound = $this->inbound($ticket, 'Sí, confirmo');
        $inbound->update(['reply_to_message_id' => $offer['message_id'], 'whatsapp_message_id' => 'wamid.acuerdo-' . $ticket->id]);
        $lease = $this->claim($ticket);
        $this->postJson($base . '/upgrade-agreement', [
            'expected_message_id' => $inbound->id, 'lease_token' => $lease['lease_token'], 'proposal_operation_id' => $offer['id'],
        ], $this->headers)->assertOk();

        return [$ticket, SupportCodexUpgradeAgreement::where('support_ticket_id', $ticket->id)->firstOrFail(), $lease['lease_token']];
    }

    public function test_cierre_confirmado_preserva_ticket_con_actualizacion_acordada(): void
    {
        [$ticket, $agreement, $lease_token] = $this->aceptar_propuesta_para_release();
        $message = $this->inbound($ticket, 'Ya funciona, gracias.');
        $claim = $this->postJson($this->base . '/tickets/' . $ticket->id . '/claim', [
            'worker_id' => 'pc-lucas', 'expected_message_id' => $message->id, 'lease_token' => $lease_token,
        ], $this->headers)->assertOk()->json();
        $this->reply($ticket, $claim, ['action' => 'cerrar', 'confirmation_message_id' => $message->id])
            ->assertStatus(409)->assertJsonPath('message', 'upgrade_in_progress: Hay una actualización acordada o en curso; el ticket debe seguir abierto hasta que termine.');
        $this->reply($ticket, $claim, ['body' => 'De nada!'])->assertOk()
            ->assertJsonPath('operation.action', 'responder')->assertJsonPath('ticket.status', 'open');
        $this->assertNotNull($agreement->fresh()->accepted_at);
    }

    private function release_claim_payload(SupportCodexUpgradeAgreement $agreement, Version $version): array
    {
        return ['agreement_id' => $agreement->id, 'draft_version_id' => $version->id, 'draft_version' => $version->version,
            'develop' => ['empresa-api' => str_repeat('e', 40), 'empresa-spa' => str_repeat('f', 40)]];
    }

    private function release_proof_payload(SupportCodexUpgradeAgreement $agreement, Version $version, array $develop): array
    {
        return [
            'agreement_id' => $agreement->id, 'version_id' => $version->id, 'version' => $version->version, 'develop' => $develop,
            'trigger_commits' => ['empresa-api' => str_repeat('1', 40), 'empresa-spa' => str_repeat('2', 40)],
            'tag_commits' => ['empresa-api' => str_repeat('3', 40), 'empresa-spa' => str_repeat('4', 40)],
            'artifacts' => [
                'empresa-api' => ['id' => 1, 'sha256' => str_repeat('a', 64), 'size' => 1024, 'name' => 'empresa-api-v' . $version->version . '.zip'],
                'empresa-spa' => ['id' => 2, 'sha256' => str_repeat('b', 64), 'size' => 2048, 'name' => 'empresa-spa-v' . $version->version . '-dist.zip'],
            ],
        ];
    }

    public function test_mision_pendiente_y_necesidad_humana_se_serializan_por_separado(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $attention = $ticket->fresh()->load('support_codex_case')->toArray();
        $this->assertFalse($attention['support_attention']['needs_human']);
        $this->assertSame('pending', $attention['support_attention']['mission']['status']);
        $this->assertNull($attention['support_attention']['reason']);
        $this->assertArrayNotHasKey('support_codex_case', $attention);
        $this->assertStringNotContainsString($case->mission, json_encode($attention));
        $this->assertStringNotContainsString('lease_hash', json_encode($attention));
        $case->update(['state' => 'manual_review', 'review_reason' => 'El envío necesita conciliación.']);
        $attention = $ticket->fresh()->load('support_codex_case')->support_attention;
        $this->assertTrue($attention['needs_human']);
        $this->assertSame('El envío necesita conciliación.', $attention['reason']);
        $this->assertSame('pending', $attention['mission']['status']);
        $ticket->update(['status' => 'closed']);
        $attention = $ticket->fresh()->load('support_codex_case')->support_attention;
        $this->assertSame(['needs_human' => false, 'reason' => null, 'mission' => null, 'can_toggle' => true],
            array_intersect_key($attention, array_flip(['needs_human', 'reason', 'mission', 'can_toggle'])));
        $this->assertSame(['bug' => ['total' => 1, 'completed' => 0], 'funcionalidad' => ['total' => 0, 'completed' => 0]], $attention['mission_counts']);
        $this->assertCount(1, $attention['missions']);
        $this->assertSame('pending', $attention['missions'][0]['status']);
    }

    public function test_pedir_revision_sin_mision_envia_una_respuesta_y_deja_la_revision_pendiente(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $this->getJson($this->base . '/tickets/' . $ticket->id, $this->headers)
            ->assertOk()->assertJsonPath('ticket.capabilities.human_review_action', true);
        $payload = ['action' => 'pedir_revision', 'body' => 'Le avisé a Lucas para que revise el acceso.',
            'review_reason' => 'Urgente: Mariel no puede utilizar el sistema.'];
        $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('ticket.state', 'manual_review');
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->assertNull($case->mission);
        $this->assertSame($payload['review_reason'], $case->review_reason);
        $attention = $ticket->fresh()->load('support_codex_case')->support_attention;
        $this->assertTrue($attention['needs_human']);
        $this->assertNull($attention['mission']);
        $this->reply($ticket, $claim, $payload)->assertOk();
        $this->assertCount(1, $this->deliveries->bodies);
        $this->reply($ticket, $claim, array_merge($payload, ['review_reason' => 'Otro motivo.']))->assertStatus(409);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
    }

    public function test_pedir_revision_conserva_la_mision_pendiente_y_su_inicio(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $this->register_mission($ticket, $case)->assertOk();
        $this->inbound($ticket, 'Ahora no puedo entrar al sistema.');
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'pedir_revision', 'review_reason' => 'Revisar el acceso urgente.'])
            ->assertOk()->assertJsonPath('ticket.state', 'manual_review');
        $after = $case->fresh();
        $this->assertSame($case->mission, $after->mission);
        $this->assertSame('tarea-mision-18', $after->mission_thread_id);
        $attention = $ticket->fresh()->load('support_codex_case')->support_attention;
        $this->assertTrue($attention['needs_human']);
        $this->assertSame('started', $attention['mission']['status']);
        $this->assertCount(2, $this->deliveries->bodies);
    }

    private function own_error_guidance(): string
    {
        return 'Revisé la venta 9349. El dato está guardado en "Observaciones ocultas". Ese campo es interno y no se imprime; "Observaciones" está vacío. Para que salga en el remito, abrí "Actualizar venta" y copiá el texto en "Observaciones". Guardá el cambio y volvé a generar el remito.';
    }

    public function test_error_propio_tras_orientacion_cierra_y_quita_revision_solo_despues_del_envio(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['action' => 'pedir_revision',
            'body' => $this->own_error_guidance(), 'review_reason' => 'Revisar el cambio que informa en su remito.'])->assertOk();
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame((int) $case->last_reply_id, (int) $case->review_requested_message_id);
        $message = $this->inbound($ticket, 'Sí, sí, sí, sí. Error nuestro, error nuestro');
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonPath('tickets.0.reason', 'inbound');
        $claim = $this->claim($ticket);
        // Leer el entrante no resuelve la urgencia: la bandeja mantiene el aviso hasta el envío final.
        $this->assertTrue($ticket->fresh()->load('support_codex_case')->support_attention['needs_human']);
        $payload = ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada, no hay problema!'];
        $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('ticket.status', 'closed');
        $this->assertNull($case->fresh()->review_reason);
        $this->assertNull($case->fresh()->review_requested_message_id);
        $this->assertFalse($ticket->fresh()->load('support_codex_case')->support_attention['needs_human']);
        $this->assertCount(2, $this->deliveries->bodies);
        $this->reply($ticket, $claim, $payload)->assertOk();
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function test_agradecimiento_u_otra_consulta_no_borran_la_revision_y_puede_continuar(): void
    {
        foreach (['Gracias', 'Otra consulta: cómo veo el stock?'] as $answer) {
            $ticket = $this->ticket();
            $this->reply($ticket, $this->claim($ticket), ['action' => 'pedir_revision',
                'body' => $this->own_error_guidance(), 'review_reason' => 'Todavía requiere revisar el remito.'])->assertOk();
            $this->inbound($ticket, $answer);
            $this->reply($ticket, $this->claim($ticket), ['body' => 'De nada!'])->assertOk();
            $attention = $ticket->fresh()->load('support_codex_case')->support_attention;
            $this->assertTrue($attention['needs_human']);
            $this->assertSame('Todavía requiere revisar el remito.', $attention['reason']);
            $this->inbound($ticket, 'Sigo con una dificultad.');
            $this->getJson($this->base . '/pending', $this->headers)->assertJsonFragment(['id' => $ticket->id, 'reason' => 'inbound']);
        }
    }

    /** @dataProvider admisiones_sin_resolucion */
    public function test_error_propio_con_duda_o_pendiente_no_cierra(string $answer, bool $guidance): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => $guidance ? $this->own_error_guidance() : 'Hola, todo bien?'])->assertOk();
        $message = $this->inbound($ticket, $answer);
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertStatus(422);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function admisiones_sin_resolucion(): array
    {
        return [
            ['Error nuestro, todavía no lo probé', true],
            ['Error nuestro pero sigue sin imprimir', true],
            ['Creo que fue error nuestro', true],
            ['Era error nuestro?', true],
            ['No fue error nuestro', true],
            ['Error nuestro', false],
            ['Error nuestro, mañana lo pruebo', true],
            ['Error nuestro, falta otra cosa', true],
        ];
    }

    public function test_reconocer_la_explicacion_no_exige_que_el_cliente_haya_editado_la_venta(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => 'El dato está en Observaciones ocultas. Ese campo es interno y por eso no se imprime.'])->assertOk();
        $message = $this->inbound($ticket, 'Sí, error nuestro');
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id])
            ->assertOk()->assertJsonPath('ticket.status', 'closed');
    }

    public function test_confirmacion_de_error_propio_no_sirve_si_luego_llego_otro_adjunto(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => $this->own_error_guidance()])->assertOk();
        $confirmation = $this->inbound($ticket, 'Sí, error nuestro');
        $claim = $this->claim($ticket);
        $video = $this->inbound($ticket, '');
        $video->update(['kind' => 'video']);
        $this->reply($ticket, $claim, ['action' => 'cerrar', 'confirmation_message_id' => $confirmation->id])->assertStatus(409);
        // La reserva vieja no se apropia ni se reemplaza: el mismo worker renueva con su token.
        $claim = $this->postJson($this->base . '/tickets/' . $ticket->id . '/claim', [
            'worker_id' => 'pc-lucas', 'expected_message_id' => $video->id, 'lease_token' => $claim['lease_token'],
        ], $this->headers)->assertOk()->json();
        $this->reply($ticket, $claim, ['action' => 'cerrar', 'confirmation_message_id' => $confirmation->id, 'body' => 'De nada!'])->assertStatus(422);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_derivar_con_un_porque_no_equivale_a_explicar_la_causa(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => 'Lucas va a revisar tu remito porque todavía no sabemos qué está pasando.'])->assertOk();
        $message = $this->inbound($ticket, 'Sí, error nuestro');
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertStatus(422);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_revision_tecnica_posterior_no_se_recupera_por_la_procedencia_anterior(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['action' => 'pedir_revision',
            'body' => $this->own_error_guidance(), 'review_reason' => 'Revisar el remito.'])->assertOk();
        $this->inbound($ticket, 'Tengo otra duda.');
        $claim = $this->claim($ticket);
        $this->postJson($this->base . '/tickets/' . $ticket->id . '/release', [
            'lease_token' => $claim['lease_token'], 'manual_review' => true, 'reason' => 'Falla técnica posterior.',
        ], $this->headers)->assertOk();
        $this->assertNull(SupportCodexCase::where('support_ticket_id', $ticket->id)->first()->review_requested_message_id);
        $this->inbound($ticket, 'Sí, error nuestro');
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
    }

    public function test_entrante_durante_atencion_de_revision_renueva_sin_perder_el_aviso(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['action' => 'pedir_revision',
            'body' => $this->own_error_guidance(), 'review_reason' => 'Revisar el remito.'])->assertOk();
        $this->inbound($ticket, 'Tengo una duda.');
        $claim = $this->claim($ticket);
        $last = $this->inbound($ticket, 'Te mando otro dato.');
        $this->postJson($this->base . '/tickets/' . $ticket->id . '/claim', [
            'worker_id' => 'pc-lucas', 'expected_message_id' => $last->id, 'lease_token' => $claim['lease_token'],
        ], $this->headers)->assertOk()->assertJsonPath('lease_token', $claim['lease_token']);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        $this->assertNotNull($case->review_requested_message_id);
        $this->assertTrue($ticket->fresh()->load('support_codex_case')->support_attention['needs_human']);
    }

    public function test_la_procedencia_de_revision_no_depende_de_parecerse_al_texto_de_pausa_humana(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['action' => 'pedir_revision',
            'body' => $this->own_error_guidance(), 'review_reason' => SupportCodexCase::HUMAN_REPLY_REVIEW_REASON])->assertOk();
        $this->assertTrue($ticket->fresh()->load('support_codex_case')->support_attention['needs_human']);
        $this->inbound($ticket, 'Gracias.');
        $this->claim($ticket);
        $this->assertSame(SupportCodexCase::HUMAN_REPLY_REVIEW_REASON,
            SupportCodexCase::where('support_ticket_id', $ticket->id)->first()->review_reason);
        $this->assertTrue($ticket->fresh()->load('support_codex_case')->support_attention['needs_human']);
    }

    public function test_respuesta_humana_tras_revision_del_agente_conserva_la_pausa_humana_y_frontera(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['action' => 'pedir_revision',
            'body' => $this->own_error_guidance(), 'review_reason' => 'Revisar el remito.'])->assertOk();
        $this->human_reply($ticket);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        $this->assertTrue($case->is_human_reply_pause());
        $this->assertNull($case->review_requested_message_id);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->inbound($ticket, 'Llegó información nueva.');
        $this->claim($ticket);
    }

    public function test_error_propio_no_elude_mision_ni_cierra_con_entrega_incierta(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $this->inbound($ticket, 'Otro problema en el remito.');
        $this->reply($ticket, $this->claim($ticket), ['action' => 'pedir_revision',
            'body' => $this->own_error_guidance(), 'review_reason' => 'Revisar el remito.'])->assertOk();
        $message = $this->inbound($ticket, 'Sí, error nuestro');
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id])->assertStatus(409);
        $this->assertNotNull($case->fresh()->mission);

        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['action' => 'pedir_revision',
            'body' => $this->own_error_guidance(), 'review_reason' => 'Revisar el remito.'])->assertOk();
        $message = $this->inbound($ticket, 'Sí, era error nuestro.');
        $this->deliveries->success = false;
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id])
            ->assertOk()->assertJsonPath('operation.status', 'unknown')->assertJsonPath('ticket.status', 'open');
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        $this->assertNull($case->review_requested_message_id);
        $this->assertSame('manual_review', $case->state);
    }

    public function test_pedir_revision_rechaza_motivo_ausente_y_reserva_o_mensaje_obsoletos_sin_enviar(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        foreach ([[], ['review_reason' => '   '], ['review_reason' => str_repeat('x', 501)]] as $extra) {
            $this->reply($ticket, $claim, array_merge(['action' => 'pedir_revision'], $extra))->assertStatus(422);
        }
        $this->reply($ticket, $claim, ['action' => 'pedir_revision', 'review_reason' => 'Revisar.',
            'lease_token' => str_repeat('x', 64)])->assertStatus(423);
        $this->inbound($ticket, 'Llegó nueva información.');
        $this->reply($ticket, $claim, ['action' => 'pedir_revision', 'review_reason' => 'Revisar.'])->assertStatus(409);
        $this->assertCount(0, $this->deliveries->bodies);
        $this->assertSame('ready', SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail()->state);
    }

    public function test_replay_de_operacion_anterior_conserva_su_hash_sin_review_reason(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $expected = (int) $claim['ticket']['expected_message_id'];
        SupportCodexOperation::create([
            'operation_id' => 'op-' . $ticket->id . '-' . $expected,
            'support_ticket_id' => $ticket->id, 'expected_message_id' => $expected,
            'action' => 'responder', 'status' => 'sent',
            'request_hash' => hash('sha256', json_encode([(int) $ticket->id, $expected, 'responder', 'Probá abrir Ventas.', null, null])),
        ]);
        $this->reply($ticket, $claim)->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->assertCount(0, $this->deliveries->bodies);
    }

    public function test_funcionalidad_registrada_cierra_al_iniciar_mision_sin_duplicar_la_respuesta(): void
    {
        $ticket = $this->ticket();
        $this->inbound($ticket, 'Quiero agregar una opción para elegir el medio de pago cada vez.');
        $claim = $this->claim($ticket);
        $this->assertTrue($claim['ticket']['capabilities']['feature_handoff_closure']);
        $mission = 'Agregar una opción para elegir el medio de pago en cada venta.';
        $payload = [
            'action' => 'escalar',
            'mission' => $mission,
            'body' => 'Dejé registrada la mejora para que Lucas pueda iniciarla.',
            'close_on_mission_start' => true,
        ];
        $this->reply($ticket, $claim, $payload)->assertOk()
            ->assertJsonPath('operation.status', 'sent')
            ->assertJsonPath('ticket.status', 'open')
            ->assertJsonPath('ticket.mission_lifecycle.status', 'pending');
        $this->reply($ticket, $claim, array_merge($payload, ['close_on_mission_start' => false]))
            ->assertStatus(409);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->register_mission($ticket, $case, ['mission_hash' => str_repeat('0', 64)])->assertStatus(409);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->register_mission($ticket, $case)->assertOk()
            ->assertJsonPath('ticket.status', 'closed')
            ->assertJsonPath('ticket.state', 'closed')
            ->assertJsonPath('ticket.mission_lifecycle.status', 'started')
            ->assertJsonPath('ticket.mission_lifecycle.thread_id', 'tarea-mision-18');
        $closed_at = $ticket->fresh()->closed_at;
        $this->assertNotNull($closed_at);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->register_mission($ticket, $case)->assertOk()
            ->assertJsonPath('ticket.status', 'closed');
        $this->assertSame($closed_at->toIso8601String(), $ticket->fresh()->closed_at->toIso8601String());
        $this->register_mission($ticket, $case, ['mission_thread_id' => 'otra-tarea'])->assertStatus(409);
        $this->assertSame($mission, $case->fresh()->mission);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_iniciar_mejora_preserva_entrante_nuevo_y_replay_no_cierra(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), [
            'action' => 'escalar',
            'mission' => 'Agregar una opción para elegir el medio de pago en cada venta.',
            'body' => 'Dejé registrada la mejora para que Lucas pueda iniciarla.',
            'close_on_mission_start' => true,
        ])->assertOk();
        $this->inbound($ticket, 'Me quedó otra duda, ¿cómo abro una caja nueva?');
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->register_mission($ticket, $case)->assertOk()
            ->assertJsonPath('ticket.status', 'open')
            ->assertJsonPath('ticket.mission_lifecycle.status', 'started');
        $this->reply($ticket, $this->claim($ticket), [
            'body' => 'Podés abrir una caja desde Tesorería.',
        ])->assertOk();
        $this->register_mission($ticket, $case)->assertOk()
            ->assertJsonPath('ticket.status', 'open');
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function test_registrar_mision_iniciada_es_idempotente_y_no_atiende_ni_resuelve(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $this->getJson($this->base . '/tickets/' . $ticket->id, $this->headers)
            ->assertJsonPath('ticket.capabilities.mission_started', true)
            ->assertJsonPath('ticket.mission_lifecycle.status', 'pending');
        $before = $case->getAttributes();
        $this->register_mission($ticket, $case)->assertOk()
            ->assertJsonPath('ticket.mission_lifecycle.status', 'started')
            ->assertJsonPath('ticket.mission_lifecycle.thread_id', 'tarea-mision-18');
        $started = $case->fresh()->mission_started_at->toIso8601String();
        Carbon::setTestNow(now()->addMinutes(10));
        $this->register_mission($ticket, $case)->assertOk()->assertJsonPath('ticket.mission_lifecycle.started_at', $started);
        $after = $case->fresh();
        foreach (['mission', 'state', 'thread_id', 'handled_message_id', 'expected_message_id', 'last_reply_id', 'lease_hash', 'lease_expires_at'] as $field) {
            $this->assertEquals($before[$field], $after->getRawOriginal($field), $field);
        }
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
        $this->assertStringNotContainsString('debe iniciarla', $ticket->fresh()->escalation_reason);
        Event::assertDispatched(SupportTicketUpdated::class);
    }

    /**
     * Misión ensayo-sin-mision-automatica (12/11/2026): el ticket de un cliente de ensayo prepara la misión igual
     * (queda escrita en el ticket), pero el contexto le dice al monitor que no la arranque solo.
     */
    public function test_cliente_de_ensayo_prepara_la_mision_sin_inicio_automatico(): void
    {
        $ticket = $this->ticket();
        $ticket->client->es_ensayo = true;
        $ticket->client->save();
        $case = $this->prepare_mission($ticket);
        $this->getJson($this->base . '/tickets/' . $ticket->id, $this->headers)->assertOk()
            ->assertJsonPath('ticket.client.es_ensayo', true)
            ->assertJsonPath('ticket.mission_autostart', false)
            ->assertJsonPath('ticket.mission_autostart_reason', 'cliente_de_ensayo')
            ->assertJsonPath('ticket.mission', 'Corregir la barra del listado que tapa la foto ampliada.')
            ->assertJsonPath('ticket.mission_lifecycle.status', 'pending')
            // El inicio manual (Lucas) sigue disponible: la capacidad no cambia.
            ->assertJsonPath('ticket.capabilities.mission_started', true);
        $this->assertSame('mission_pending', $case->fresh()->state);
        $this->assertNull($case->fresh()->mission_thread_id);
        $this->assertSame('open', $ticket->fresh()->status);
    }

    /**
     * Un cliente de ensayo no recibe WhatsApp (12/11/2026): la respuesta de Martín en su ticket de WhatsApp no llama a
     * Kapso/Meta. Queda en la conversación marcada como sincronizada, que es lo que la muestra en Agentes → Soporte
     * del sistema del negocio, y la operación queda enviada.
     */
    public function test_respuesta_de_martin_a_un_cliente_de_ensayo_por_whatsapp_queda_solo_en_el_sistema(): void
    {
        $ticket = $this->ticket();
        $ticket->client->es_ensayo = true;
        $ticket->client->save();
        $claim = $this->claim($ticket);

        $this->reply($ticket, $claim)->assertOk();

        $this->assertSame([], $this->deliveries->bodies, 'Ningún envío por WhatsApp al cliente de ensayo.');
        $respuesta = SupportMessage::where('support_ticket_id', $ticket->id)->where('sender_type', 'admin')->orderByDesc('id')->firstOrFail();
        $this->assertSame('Probá abrir Ventas.', $respuesta->body);
        $this->assertNotNull($respuesta->synced_to_client_at);
        $this->assertNull($respuesta->whatsapp_message_id);
        $this->assertSame('sent', SupportCodexOperation::where('message_id', $respuesta->id)->value('status'));
        $this->assertNotSame('manual_review', SupportCodexCase::where('support_ticket_id', $ticket->id)->value('state'));
    }

    /** Un cliente que no es de ensayo sigue recibiendo la respuesta de Martín por WhatsApp. */
    public function test_respuesta_de_martin_a_un_cliente_normal_sigue_saliendo_por_whatsapp(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);

        $this->reply($ticket, $claim)->assertOk();

        $this->assertSame(['Probá abrir Ventas.'], $this->deliveries->bodies);
    }

    /** Un cliente normal conserva el inicio automático, como antes de la marca. */
    public function test_cliente_normal_conserva_el_inicio_automatico_de_la_mision(): void
    {
        $ticket = $this->ticket();
        $this->prepare_mission($ticket);
        $this->getJson($this->base . '/tickets/' . $ticket->id, $this->headers)->assertOk()
            ->assertJsonPath('ticket.client.es_ensayo', false)
            ->assertJsonPath('ticket.mission_autostart', true)
            ->assertJsonPath('ticket.mission_autostart_reason', null)
            ->assertJsonPath('ticket.mission_lifecycle.status', 'pending');
    }

    public function test_registro_exige_diagnostico_vigente_y_no_reemplaza_otra_tarea(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $this->register_mission($ticket, $case, ['mission_hash' => str_repeat('0', 64)])->assertStatus(409);
        $this->assertNull($case->fresh()->mission_started_at);
        $this->register_mission($ticket, $case, ['mission_thread_id' => $case->thread_id])->assertStatus(409);
        $this->assertNull($case->fresh()->mission_started_at);
        $this->assertNull($case->fresh()->mission_thread_id);
        $this->register_mission($ticket, $case)->assertOk();
        $this->register_mission($ticket, $case, ['mission_thread_id' => 'otra-tarea'])->assertStatus(409);
        $this->assertSame('tarea-mision-18', $case->fresh()->mission_thread_id);
        $this->register_mission($ticket, $case, ['mission_thread_id' => 'https://no-es-un-id.test'])->assertStatus(422);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_registro_no_borra_revision_humana_ni_consume_reserva_activa(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $this->inbound($ticket, '¿Cómo acomodo las columnas?');
        $claim = $this->claim($ticket);
        $case = $case->fresh();
        $lease = $case->lease_hash;
        $case->update(['state' => 'manual_review', 'review_reason' => 'Revisar una entrega incierta.']);
        $this->register_mission($ticket, $case)->assertOk()->assertJsonPath('ticket.state', 'manual_review');
        $this->assertSame($lease, $case->fresh()->lease_hash);
        $attention = $ticket->fresh()->load('support_codex_case')->support_attention;
        $this->assertTrue($attention['needs_human']);
        $this->assertSame('Revisar una entrega incierta.', $attention['reason']);
        $this->assertSame('started', $attention['mission']['status']);
    }

    public function test_registro_de_tarea_no_reactiva_agente_ni_proveedor_apagados(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $this->inbound($ticket, 'También necesito acomodar las columnas.');
        $this->claim($ticket);
        $case = $case->fresh();
        $lease = $case->lease_hash;
        $handled = $case->handled_message_id;
        $ticket->update(['claude_auto_reply' => false]);
        AdminSetting::set(SupportCodexSettings::KEY_ENABLED, '0');
        $case->update(['state' => 'manual_review', 'review_reason' => 'Lucas pausó la atención.']);
        $this->register_mission($ticket, $case)->assertOk()
            ->assertJsonPath('ticket.state', 'manual_review')
            ->assertJsonPath('ticket.mission_lifecycle.status', 'started');
        $this->assertFalse($ticket->fresh()->claude_auto_reply);
        $this->assertFalse(SupportCodexSettings::enabled());
        $this->assertSame('manual_review', $case->fresh()->state);
        $this->assertSame('Lucas pausó la atención.', $case->fresh()->review_reason);
        $this->assertSame($lease, $case->fresh()->lease_hash);
        $this->assertSame($handled, $case->fresh()->handled_message_id);
        $this->assertSame($case->mission, $case->fresh()->mission);
        $this->assertCount(1, $this->deliveries->bodies);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
    }

    public function test_respuesta_humana_no_es_una_alerta_pendiente_y_la_mision_sigue_independiente(): void
    {
        foreach ([false, true] as $with_mission) {
            $ticket = $this->ticket();
            if ($with_mission) {
                $this->prepare_mission($ticket);
            } else {
                // Un escalado legado tampoco vuelve pendiente la respuesta que Lucas ya dio.
                $ticket->update(['escalated_at' => now(), 'escalation_reason' => 'Revisión anterior.']);
            }
            $this->human_reply($ticket);
            $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
            $this->assertTrue($case->is_human_reply_pause());
            $attention = $ticket->fresh()->load('support_codex_case')->support_attention;
            $this->assertFalse($attention['needs_human']);
            $this->assertNull($attention['reason']);
            $this->assertSame($with_mission ? 'pending' : null, $attention['mission']['status'] ?? null);
            $case->update(['review_reason' => 'El envío no tiene entrega confirmada.']);
            $attention = $ticket->fresh()->load('support_codex_case')->support_attention;
            $this->assertTrue($attention['needs_human']);
            $this->assertSame('El envío no tiene entrega confirmada.', $attention['reason']);
            $this->assertSame($with_mission ? 'pending' : null, $attention['mission']['status'] ?? null);
        }
    }

    public function test_mision_nueva_reinicia_su_seguimiento_y_la_misma_lo_conserva(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $this->register_mission($ticket, $case)->assertOk();
        $this->inbound($ticket, 'Otra captura del mismo problema.');
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'escalar', 'mission' => $case->mission])->assertOk();
        $this->assertSame('tarea-mision-18', $case->fresh()->mission_thread_id);
        $this->assertNotNull($case->fresh()->mission_started_at);
        $this->inbound($ticket, 'Ahora tengo otro problema.');
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'escalar', 'mission' => 'Investigar otra falla diferente del visor.'])->assertOk();
        $this->assertNull($case->fresh()->mission_thread_id);
        $this->assertNull($case->fresh()->mission_started_at);
    }

    public function test_no_registra_inicio_si_no_hay_mision_o_el_ticket_esta_cerrado(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $path = $this->base . '/tickets/' . $ticket->id . '/mission-started';
        $input = ['mission_thread_id' => 'tarea-mision-18', 'mission_hash' => hash('sha256', '')];
        $this->postJson($path, $input, $this->headers)->assertStatus(409);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        $this->assertNull($case->fresh()->mission_started_at);
        $ticket->update(['status' => 'closed']);
        $this->postJson($path, $input, $this->headers)->assertStatus(409);
        $this->assertCount(0, $this->deliveries->bodies);
    }

    public function test_bandeja_y_detalle_precargan_resumen_y_legacy_sigue_requiriendo_humano(): void
    {
        $ticket = $this->ticket();
        $case = $this->prepare_mission($ticket);
        $legacy = $this->ticket();
        $legacy->update(['escalated_at' => now(), 'escalation_reason' => 'Necesita que Lucas revise el contrato.']);
        $admin = Admin::firstOrCreate(['email' => 'misiones-bandeja@test.local'], ['name' => 'Lucas', 'password' => bcrypt('prueba')]);
        DB::enableQueryLog();
        $rows = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/support-ticket?assigned_filter=all')->assertOk()->json('models');
        $rows = collect($rows)->keyBy('id');
        $attention = $rows[$ticket->id]['support_attention'];
        $this->assertFalse($attention['needs_human']);
        $this->assertNull($attention['reason']);
        $this->assertTrue($attention['can_toggle']);
        $this->assertSame(['status' => 'pending', 'thread_id' => null, 'started_at' => null], $attention['mission']);
        $this->assertSame(['bug' => ['total' => 1, 'completed' => 0], 'funcionalidad' => ['total' => 0, 'completed' => 0]], $attention['mission_counts']);
        $this->assertCount(1, $attention['missions']);
        $legacy_attention = $rows[$legacy->id]['support_attention'];
        $this->assertTrue($legacy_attention['needs_human']);
        $this->assertSame('Necesita que Lucas revise el contrato.', $legacy_attention['reason']);
        $this->assertNull($legacy_attention['mission']);
        $this->assertTrue($legacy_attention['can_toggle']);
        $this->assertSame(['bug' => ['total' => 0, 'completed' => 0], 'funcionalidad' => ['total' => 0, 'completed' => 0]], $legacy_attention['mission_counts']);
        $this->assertSame([], $legacy_attention['missions']);
        $case_queries = array_filter(DB::getQueryLog(), function ($query) {
            return stripos($query['query'], 'support_codex_cases') !== false;
        });
        DB::disableQueryLog();
        $this->assertCount(1, $case_queries, 'Los casos se precargan en una consulta, no una por ticket.');
        $this->getJson('/api/admin/support-ticket/' . $ticket->id)->assertOk()
            ->assertJsonPath('model.support_attention.mission.status', 'pending');
        $this->assertNull($ticket->fresh()->toArray()['support_attention']);
    }

    public function test_encender_recupera_consulta_pendiente_tras_atencion_manual_sin_consumirla(): void
    {
        $ticket = $this->ticket();
        app(SupportCodexService::class)->pause_for_human($ticket);
        SupportCodexCase::where('support_ticket_id', $ticket->id)->update(['thread_id' => 'hilo-conservado']);
        SupportMessage::create(['support_ticket_id' => $ticket->id, 'sender_type' => 'admin', 'kind' => 'text', 'body' => 'Ya lo revisé.', 'delivered_at' => now()]);
        $this->toggle_agent($ticket);
        $last = $this->inbound($ticket, 'Ahora aparece una barra negra al ampliar la foto.');
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->toggle_agent($ticket);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(1, 'tickets')
            ->assertJsonPath('tickets.0.expected_message_id', $last->id)->assertJsonPath('tickets.0.thread_id', 'hilo-conservado');
        $claim = $this->claim($ticket);
        $this->assertSame($last->id, $claim['ticket']['expected_message_id']);
        $this->assertCount(0, $this->deliveries->bodies);
    }

    private function human_reply(SupportTicket $ticket): SupportMessage
    {
        $admin = Admin::firstOrCreate(['email' => 'respuesta-' . $ticket->id . '@test.local'], ['name' => 'Lucas', 'password' => bcrypt('prueba')]);
        $result = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/support-ticket/' . $ticket->id . '/message', [
            'body' => 'Entren siempre desde la dirección del sistema.', 'kind' => 'text',
        ])->assertStatus(201);
        return SupportMessage::findOrFail($result->json('model.id'));
    }

    public function test_audio_nuevo_tras_respuesta_humana_retoma_sin_interruptor_y_descarta_turno_viejo(): void
    {
        $ticket = $this->ticket();
        $old = $this->claim($ticket);
        $human = $this->human_reply($ticket);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        $case->thread_id = 'thread-ticket-' . $ticket->id;
        $case->save();
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->reply($ticket, $old)->assertStatus(423);
        $last = $this->inbound($ticket, 'Sí, ahí lo arreglamos. Era la antena de Internet.');
        $last->kind = 'audio';
        $last->save();
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(1, 'tickets')
            ->assertJsonPath('tickets.0.expected_message_id', $last->id)->assertJsonPath('tickets.0.reason', 'inbound');
        $new = $this->claim($ticket);
        $this->assertNotSame($old['lease_token'], $new['lease_token']);
        $this->assertSame('ready', $new['ticket']['state']);
        $this->assertSame('thread-ticket-' . $ticket->id, $new['ticket']['thread_id']);
        $this->reply($ticket, $old)->assertStatus(423);
        $this->reply($ticket, $new, ['body' => 'Gracias por avisar.'])->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->assertSame(['Entren siempre desde la dirección del sistema.', 'Gracias por avisar.'], $this->deliveries->bodies);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->assertGreaterThan($human->id, $last->id);
    }

    public function test_pausa_humana_no_reprocesa_entrante_anterior_a_la_pausa_ni_borrador(): void
    {
        $ticket = $this->ticket();
        app(SupportCodexService::class)->pause_for_human($ticket);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        SupportMessage::create(['support_ticket_id' => $ticket->id, 'sender_type' => 'admin', 'kind' => 'text', 'body' => 'Borrador', 'is_ai_suggestion_draft' => true]);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
    }

    public function test_respuesta_humana_y_entrante_no_eluden_apagado_revision_ni_operacion_inconclusa(): void
    {
        foreach (['apagado', 'revision', 'conciliado', 'unknown', 'sending'] as $scenario) {
            $ticket = $this->ticket();
            if (in_array($scenario, ['revision', 'conciliado'], true)) {
                SupportCodexCase::create(['support_ticket_id' => $ticket->id, 'state' => 'manual_review', 'review_reason' => 'Revisar: ' . $scenario]);
            }
            $this->human_reply($ticket);
            $last = $this->inbound($ticket, 'Ya arreglamos Internet.');
            if ($scenario === 'apagado') {
                $this->toggle_agent($ticket);
            } elseif (in_array($scenario, ['unknown', 'sending'], true)) {
                SupportCodexOperation::create(['operation_id' => 'bloqueo-' . $ticket->id, 'support_ticket_id' => $ticket->id, 'expected_message_id' => $last->id, 'action' => 'responder', 'request_hash' => str_repeat('b', 64), 'status' => $scenario]);
            }
            $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
            $this->postJson($this->base . '/tickets/' . $ticket->id . '/claim', ['worker_id' => 'pc-lucas', 'expected_message_id' => $last->id], $this->headers)->assertStatus(409);
            if (in_array($scenario, ['revision', 'conciliado'], true)) {
                $this->assertDatabaseHas('support_codex_cases', ['support_ticket_id' => $ticket->id, 'review_reason' => 'Revisar: ' . $scenario]);
            }
        }
        $this->assertSame(array_fill(0, 5, 'Entren siempre desde la dirección del sistema.'), $this->deliveries->bodies);
    }

    public function test_segunda_respuesta_humana_renueva_frontera_y_no_reprocesa_el_entrante_intermedio(): void
    {
        $ticket = $this->ticket();
        $this->human_reply($ticket);
        $this->inbound($ticket, 'Lo pruebo ahora.');
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(1, 'tickets');
        $this->human_reply($ticket);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $last = $this->inbound($ticket, 'Ahora ya funciona.');
        // claim vuelve a validar aunque el monitor no haya consultado pending antes.
        $claim = $this->claim($ticket);
        $this->assertSame($last->id, $claim['ticket']['expected_message_id']);
        $this->assertSame('ready', $claim['ticket']['state']);
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function test_pausa_humana_guardada_por_version_anterior_recupera_solo_el_entrante_nuevo(): void
    {
        $ticket = $this->ticket();
        $old = $this->claim($ticket);
        // La versión anterior dejaba este motivo y el expected del último claim, sin
        // actualizar la frontera al responder Lucas. Debe migrar por comportamiento.
        SupportCodexCase::where('support_ticket_id', $ticket->id)->update([
            'state' => 'manual_review', 'review_reason' => 'Lucas retomó la atención desde el admin.',
            'lease_hash' => null, 'lease_expires_at' => null,
        ]);
        SupportMessage::create(['support_ticket_id' => $ticket->id, 'sender_type' => 'admin', 'kind' => 'text', 'body' => 'Revisen Internet.', 'delivered_at' => now()]);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $last = $this->inbound($ticket, 'Ya arreglamos la antena.');
        $new = $this->claim($ticket);
        $this->assertNotSame($old['lease_token'], $new['lease_token']);
        $this->assertSame('ready', $new['ticket']['state']);
        $this->assertSame($last->id, $new['ticket']['expected_message_id']);
        $this->reply($ticket, $old)->assertStatus(423);
    }

    public function test_entrante_tras_respuesta_humana_conserva_mision_y_no_anuncia_resolucion(): void
    {
        $ticket = $this->ticket();
        $first = $this->claim($ticket);
        $this->reply($ticket, $first, ['action' => 'escalar', 'mission' => '/cruzada Arreglar visor'])->assertOk();
        $this->human_reply($ticket);
        $last = $this->inbound($ticket, '¿Y cómo cambio las columnas?');
        $claim = $this->claim($ticket);
        $this->assertSame('mission_pending', $claim['ticket']['state']);
        $this->assertSame('/cruzada Arreglar visor', $claim['ticket']['mission']);
        $this->reply($ticket, $claim, ['action' => 'solicitar_confirmacion'])->assertStatus(409);
        $this->reply($ticket, $claim, ['body' => 'Activá el salto de línea. El visor sigue pendiente.'])->assertOk()
            ->assertJsonPath('ticket.state', 'mission_pending');
        $this->assertNotNull($ticket->fresh()->escalated_at);
        $this->assertSame($last->id, SupportCodexCase::where('support_ticket_id', $ticket->id)->first()->handled_message_id);
        $confirmation = $this->inbound($ticket, 'Ahora ya funciona.');
        $next = $this->claim($ticket);
        $before = count($this->deliveries->bodies);
        $this->reply($ticket, $next, ['action' => 'cerrar', 'confirmation_message_id' => $confirmation->id])
            ->assertStatus(409);
        $this->assertCount($before, $this->deliveries->bodies);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertNotNull($ticket->fresh()->escalated_at);
        $this->assertDatabaseHas('support_codex_cases', ['support_ticket_id' => $ticket->id, 'state' => 'mission_pending', 'mission' => '/cruzada Arreglar visor']);
    }

    public function test_encender_sin_caso_previo_recupera_entrante_en_ambos_ordenes(): void
    {
        foreach ([true, false] as $mensaje_antes_de_apagar) {
            $ticket = $this->ticket();
            if ($mensaje_antes_de_apagar) {
                $last = $this->inbound($ticket, 'Necesito una respuesta.');
            }
            $this->toggle_agent($ticket);
            if (! $mensaje_antes_de_apagar) {
                $last = $this->inbound($ticket, 'Necesito una respuesta.');
            }
            $this->toggle_agent($ticket);
            $claim = $this->claim($ticket);
            $this->assertSame($last->id, $claim['ticket']['expected_message_id']);
        }
    }

    public function test_apagar_y_prender_no_revive_la_reserva_anterior(): void
    {
        $ticket = $this->ticket();
        $old = $this->claim($ticket);
        $this->toggle_agent($ticket);
        $this->toggle_agent($ticket);
        $this->reply($ticket, $old)->assertStatus(423);
        $new = $this->claim($ticket);
        $this->assertNotSame($old['lease_token'], $new['lease_token']);
        $this->assertCount(0, $this->deliveries->bodies);
    }

    public function test_encender_no_repite_consulta_ya_respondida_por_lucas(): void
    {
        $ticket = $this->ticket();
        app(SupportCodexService::class)->pause_for_human($ticket);
        $this->toggle_agent($ticket);
        SupportMessage::create(['support_ticket_id' => $ticket->id, 'sender_type' => 'admin', 'kind' => 'text', 'body' => 'Se hace desde Ventas.', 'delivered_at' => now()]);
        $this->toggle_agent($ticket);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->assertDatabaseHas('support_codex_cases', ['support_ticket_id' => $ticket->id, 'state' => 'manual_review']);
    }

    public function test_encender_no_repite_mensaje_ya_atendido_ni_reabre_ticket_cerrado(): void
    {
        foreach (['open', 'closed'] as $status) {
            $ticket = $this->ticket();
            $last = SupportMessage::where('support_ticket_id', $ticket->id)->orderByDesc('id')->first();
            $case = SupportCodexCase::create(['support_ticket_id' => $ticket->id, 'state' => 'manual_review', 'handled_message_id' => $last->id, 'review_reason' => 'Lucas retomó la atención desde el admin.']);
            $this->toggle_agent($ticket);
            $ticket->status = $status;
            $ticket->save();
            $this->toggle_agent($ticket);
            $this->assertSame('manual_review', $case->fresh()->state);
        }
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
    }

    public function test_encender_no_elude_revision_por_error_envio_incierto_ni_mision(): void
    {
        foreach (['revision', 'unknown', 'sending', 'mission_pending', 'mision_pausada'] as $scenario) {
            $ticket = $this->ticket();
            $last = SupportMessage::where('support_ticket_id', $ticket->id)->orderByDesc('id')->first();
            $state = $scenario === 'mission_pending' ? 'mission_pending' : 'manual_review';
            $case = SupportCodexCase::create([
                'support_ticket_id' => $ticket->id, 'state' => $state,
                'review_reason' => $scenario === 'revision' ? 'Falló la atención; revisar.' : 'Lucas retomó la atención desde el admin.',
                'mission' => in_array($scenario, ['mission_pending', 'mision_pausada'], true) ? 'Arreglo todavía pendiente.' : null,
            ]);
            if (in_array($scenario, ['unknown', 'sending'], true)) {
                SupportCodexOperation::create(['operation_id' => 'incierta-' . $ticket->id, 'support_ticket_id' => $ticket->id, 'expected_message_id' => $last->id, 'action' => 'responder', 'request_hash' => str_repeat('a', 64), 'status' => $scenario]);
            }
            $this->toggle_agent($ticket);
            $this->toggle_agent($ticket);
            $this->assertSame($state, $case->fresh()->state);
        }
        $this->assertCount(0, $this->deliveries->bodies);
    }

    public function test_reactivar_pausa_humana_es_idempotente_y_no_pisa_reserva_vigente(): void
    {
        $ticket = $this->ticket();
        app(SupportCodexService::class)->pause_for_human($ticket);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        $case->lease_hash = hash('sha256', 'reserva-vigente');
        $case->lease_expires_at = now()->addMinutes(5);
        $case->save();
        app(SupportCodexService::class)->agent_toggled($ticket);
        $this->assertSame('manual_review', $case->fresh()->state);
        $case->lease_expires_at = now()->subMinute();
        $case->save();
        app(SupportCodexService::class)->agent_toggled($ticket);
        app(SupportCodexService::class)->agent_toggled($ticket);
        $this->assertSame('ready', $case->fresh()->state);
        $this->claim($ticket);
    }

    public function test_sin_clave_no_hay_lectura_ni_activacion(): void
    {
        $this->getJson($this->base . '/pending')->assertStatus(401);
        $this->putJson($this->base . '/settings', ['enabled' => true])->assertStatus(401);
    }

    public function test_activacion_no_toma_el_backlog_y_no_filtra_secretos(): void
    {
        $ticket = $this->ticket();
        $ticket->last_client_message_at = now()->subDays(1);
        $ticket->save();
        $this->getJson($this->base . '/pending', $this->headers)->assertOk()->assertJsonCount(0, 'tickets');
        $this->inbound($ticket, 'Volví a probar y no puedo.');
        $result = $this->getJson($this->base . '/pending', $this->headers)->assertOk()->assertJsonCount(1, 'tickets');
        $result = $this->getJson($this->base . '/tickets/' . $ticket->id, $this->headers)->assertOk();
        $this->assertStringNotContainsString('secreto-que-no-sale', $result->getContent());
        $this->assertArrayNotHasKey('api_key', $result->json('ticket.client'));
    }

    public function test_una_reserva_excluye_otro_worker_y_se_puede_renovar(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $path = $this->base . '/tickets/' . $ticket->id . '/claim';
        $this->postJson($path, ['worker_id' => 'otra-pc', 'expected_message_id' => $claim['ticket']['expected_message_id']], $this->headers)->assertStatus(423);
        $this->postJson($path, [
            'worker_id' => 'pc-lucas', 'expected_message_id' => $claim['ticket']['expected_message_id'],
            'lease_token' => $claim['lease_token'], 'thread_id' => 'thread-uno',
        ], $this->headers)->assertOk()->assertJsonPath('ticket.thread_id', 'thread-uno');
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
    }

    public function test_primera_activacion_no_toma_mensajes_previos_del_mismo_segundo(): void
    {
        $ticket = $this->ticket();
        AdminSetting::where('key', SupportCodexSettings::KEY_ACTIVATED_AT)->delete();
        $this->putJson($this->base . '/settings', ['enabled' => true], $this->headers)->assertOk();
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->inbound($ticket, 'Nuevo mensaje después de activar, en el mismo segundo.');
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(1, 'tickets');
    }

    public function test_primer_envio_conserva_saludo_contextual_y_enlace_sin_duplicar_replay(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $body = 'Buenas tardes. Podés consultar el paso a paso acá: https://comerciocity.com/recursos/ventas';
        $this->reply($ticket, $claim, ['body' => $body])->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->reply($ticket, $claim, ['body' => $body])->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->assertCount(1, $this->deliveries->bodies);
        $this->assertSame($body, $this->deliveries->bodies[0]);
        $this->assertDatabaseHas('support_messages', ['support_ticket_id' => $ticket->id, 'body' => $body]);
        $this->reply($ticket, $claim, ['body' => 'Otra respuesta'])->assertStatus(409);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_mensaje_nuevo_descarta_la_respuesta_vieja(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $this->inbound($ticket, 'Pará, era otro comprobante.');
        $this->reply($ticket, $claim)->assertStatus(409);
        $this->assertCount(0, $this->deliveries->bodies);
    }

    public function test_atencion_humana_invalida_reserva_y_no_hay_competencia_de_ia_api(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        app(SupportCodexService::class)->pause_for_human($ticket);
        $this->reply($ticket, $claim)->assertStatus(423);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $generated = app(SupportAiSuggestionService::class)->generate($ticket);
        $this->assertSame('', $generated['suggested_message']);
        Http::assertNothingSent();
    }

    public function test_gracias_ambiguos_no_cierran_pero_confirmacion_si_y_recibe_de_nada(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, [
            'action' => 'solicitar_confirmacion', 'body' => '¿Me confirmás si ahora podés vender?',
        ])->assertOk();
        $message = $this->inbound($ticket, 'No, sigue igual, gracias.');
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertStatus(422);
        $this->assertSame('open', $ticket->fresh()->status);
        // El rechazo de fondo frena el mismo mensaje sin crear una operación ni cerrar.
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame('manual_review', $case->state);
        $this->assertSame($message->id, (int) $case->expected_message_id);
        $this->assertNull($case->lease_expires_at);
        $this->assertTrue((bool) $ticket->fresh()->support_attention_enabled);
        $this->assertCount(1, $this->deliveries->bodies);
        $this->assertSame(0, SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('action', 'cerrar')->count());
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->postJson($this->base . '/tickets/' . $ticket->id . '/release', [
            'lease_token' => $claim['lease_token'],
        ], $this->headers)->assertStatus(423);
        $message = $this->inbound($ticket, 'Sí, ya quedó resuelto, muchas gracias.');
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(1, 'tickets');
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, [
            'action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'Queda cerrado el caso.',
        ])->assertOk()->assertJsonPath('ticket.status', 'closed');
        $this->assertStringContainsString('De nada', end($this->deliveries->bodies));
    }

    public function test_anduvo_perfecto_cierra_con_el_mensaje_correcto_tras_dar_los_pasos(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => 'En Tesorería abrí la caja en dólares y después registrá el pago en Planes de pago.'])
            ->assertOk();
        $message = $this->inbound($ticket, 'Anduvo perfecto gracias');
        $claim = $this->claim($ticket);
        $payload = ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'];
        $this->reply($ticket, $claim, array_merge($payload, ['confirmation_message_id' => $message->id - 1]))
            ->assertStatus(422);
        $this->assertCount(1, $this->deliveries->bodies);
        $this->reply($ticket, $claim, $payload)->assertOk()
            ->assertJsonPath('operation.status', 'sent')->assertJsonPath('ticket.status', 'closed');
        $this->assertSame(['En Tesorería abrí la caja en dólares y después registrá el pago en Planes de pago.', 'De nada!'], $this->deliveries->bodies);
    }

    public function test_envio_no_confirmado_no_se_reintenta_ni_cierra(): void
    {
        $ticket = $this->ticket();
        $this->deliveries->success = false;
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim)->assertOk()->assertJsonPath('operation.status', 'unknown');
        $this->reply($ticket, $claim)->assertOk()->assertJsonPath('operation.status', 'unknown');
        $this->assertCount(1, $this->deliveries->bodies);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->assertSame('open', $ticket->fresh()->status);
    }

    /** @dataProvider cierre_confirmado_de_masquito */
    public function test_cierre_confirmado_masquito_tras_la_despedida_sin_duplicar(string $action, bool $delivered): void
    {
        $ticket = $this->ticket();
        $guidance = 'Sí. En Devoluciones, dejá apagado Regresar al stock y prendé Generar movimiento en la cuenta corriente.';
        $this->reply($ticket, $this->claim($ticket), ['body' => $guidance])->assertOk();
        $message = $this->inbound($ticket, 'Perfecto Martín salio todo de 10 gracias seguí durmiendo nomás');
        $claim = $this->claim($ticket);
        $payload = ['action' => $action, 'body' => 'De nada Gonzalo!'];
        if ($action === 'cerrar') {
            $payload['confirmation_message_id'] = $message->id;
        }
        $this->deliveries->success = $delivered;
        $response = $this->reply($ticket, $claim, $payload)->assertOk()
            ->assertJsonPath('operation.action', 'cerrar')
            ->assertJsonPath('operation.status', $delivered ? 'sent' : 'unknown')
            ->assertJsonPath('ticket.status', $delivered ? 'closed' : 'open');
        $this->reply($ticket, $claim, $payload)->assertOk()
            ->assertJsonPath('operation.id', $response->json('operation.id'))
            ->assertJsonPath('operation.status', $response->json('operation.status'));
        $this->assertSame([$guidance, 'De nada Gonzalo!'], $this->deliveries->bodies);
        $this->assertSame(['open', 'open'], $this->deliveries->ticket_states_during_delivery);
        $this->assertSame($delivered ? 'closed' : 'manual_review', SupportCodexCase::where('support_ticket_id', $ticket->id)->value('state'));
    }

    public function cierre_confirmado_de_masquito(): array
    {
        return [
            'instrucción expresa' => ['cerrar', true],
            'despedida como respuesta' => ['responder', true],
            'despedida de entrega incierta' => ['responder', false],
        ];
    }

    /** @dataProvider respuestas_sin_cierre_confirmado */
    public function test_cierre_confirmado_no_promueve_cortesia_con_trabajo_pendiente(string $inbound, string $body): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => 'En Ventas abrí el comprobante.'])->assertOk();
        $this->inbound($ticket, $inbound);
        $this->reply($ticket, $this->claim($ticket), ['body' => $body])->assertOk()
            ->assertJsonPath('operation.action', 'responder')->assertJsonPath('ticket.status', 'open');
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function respuestas_sin_cierre_confirmado(): array
    {
        return [
            'agradecimiento solo' => ['Gracias', 'De nada Gonzalo!'],
            'prueba futura' => ['Gracias, lo pruebo mañana', 'De nada Gonzalo!'],
            'dificultad vigente' => ['Salió todo de 10, pero sigue sin imprimir', 'De nada Gonzalo!'],
            'excepción excepto' => ['Salió todo de 10 excepto el QR', 'De nada Gonzalo!'],
            'excepción salvo' => ['Salió todo de 10 salvo al imprimir', 'De nada Gonzalo!'],
            'consulta adicional' => ['Salió todo de 10. Necesito que me ayudes con el QR', 'De nada Gonzalo!'],
            'respuesta con pregunta' => ['Salió todo de 10, gracias', 'De nada Gonzalo! Querés que revisemos la otra caja?'],
        ];
    }

    public function test_cierre_confirmado_fr_total_conserva_mision_iniciada_y_su_vinculo(): void
    {
        $ticket = $this->ticket();
        $mission = 'Permitir elegir el medio de pago al iniciar una venta.';
        $this->reply($ticket, $this->claim($ticket), ['action' => 'escalar', 'mission' => $mission])->assertOk();
        $this->inbound($ticket, 'Sigo con problemas con los QR. El único que me funciona es el del mostrador dos.');
        $guidance = 'En Mostrador 4, el cartel está vinculado a MOSTRADOR 4 EFECTIVO, pero Vender manda el cobro a MOSTRADOR 4 QR MERCADO PAGO. '
            . 'Por eso termina mostrando el QR general. Creá el QR para la caja de Mercado Pago. '
            . 'El cambio del medio de pago sigue en curso por separado.';
        $this->reply($ticket, $this->claim($ticket), ['body' => $guidance])->assertOk();
        $this->inbound($ticket, 'Listo');
        $message = $this->inbound($ticket, 'Me di cuenta el error');
        $claim = $this->claim($ticket);
        $payload = ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada Pablo!'];
        $this->reply($ticket, $claim, $payload)->assertStatus(409);
        $this->assertSame('open', $ticket->fresh()->status);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->register_mission($ticket, $case)->assertOk()->assertJsonPath('ticket.mission_lifecycle.status', 'started');
        $this->reply($ticket, $claim, $payload)->assertOk()
            ->assertJsonPath('operation.status', 'sent')->assertJsonPath('ticket.status', 'closed')
            ->assertJsonPath('ticket.mission_lifecycle.thread_id', 'tarea-mision-18');
        $this->assertSame($mission, $case->fresh()->mission);
        $this->assertSame('De nada Pablo!', end($this->deliveries->bodies));
    }

    public function test_cierre_confirmado_fr_total_no_toma_listo_separado_por_otra_consulta(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => 'El cartel está vinculado a la caja de efectivo.'])->assertOk();
        $this->inbound($ticket, 'Listo');
        $this->inbound($ticket, 'Ahora necesito que me ayudes con stock');
        $message = $this->inbound($ticket, 'Me di cuenta el error');
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])
            ->assertStatus(422)->assertJsonPath('message', 'confirmation_required: El mensaje no confirma de forma suficiente que el caso quedó resuelto.');
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_cierre_confirmado_fr_total_no_toma_una_confirmacion_citada_a_otro_tema(): void
    {
        $ticket = $this->ticket();
        $other = $this->inbound($ticket, 'Cómo se configura el medio de pago?');
        $this->reply($ticket, $this->claim($ticket), ['body' => 'El cartel está vinculado a la caja de efectivo.'])->assertOk();
        $this->inbound($ticket, 'Listo');
        $message = $this->inbound($ticket, 'Me di cuenta el error');
        $message->update(['reply_to_message_id' => $other->id]);
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])
            ->assertStatus(422);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    /** @dataProvider confirmaciones_contextuales */
    public function test_confirmacion_breve_reconoce_la_pregunta_y_cierra_despues_del_envio(string $question, string $answer): void
    {
        $ticket = $this->ticket();
        $first = $this->claim($ticket);
        $this->reply($ticket, $first, ['action' => 'solicitar_confirmacion', 'body' => $question])->assertOk();
        $message = $this->inbound($ticket, $answer);
        $claim = $this->claim($ticket);
        $payload = ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'Gracias por confirmar.'];
        $this->reply($ticket, $claim, $payload)->assertOk()
            ->assertJsonPath('operation.status', 'sent')->assertJsonPath('ticket.status', 'closed');
        $this->assertSame('closed', SupportCodexCase::where('support_ticket_id', $ticket->id)->first()->state);
        $this->assertCount(2, $this->deliveries->bodies);
        // Repetir la misma operación definitiva no vuelve a mandar la despedida.
        $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function confirmaciones_contextuales(): array
    {
        return [
            'Panchito todo normal' => ['¿Ya te abre el sistema en Panchito 2 y podés trabajar normalmente?', 'Todo normal'],
            'Panchito todo bien' => ['¿Me confirmás que ya podés abrir y usar el sistema con normalidad?', 'Todo bien'],
            'normal con agradecimiento' => ['¿Quedó resuelto?', 'Sí, todo normal. Muchas gracias.'],
            'sí a verificar venta' => ['¿Me confirmás si ahora podés vender?', 'Sí, gracias'],
            'confirmación breve' => ['¿Quedó resuelto?', 'Sí'],
            'Golden Brace ticket 25 literal' => ['Inés, te consulto para completar el seguimiento: ¿pudiste ver los cheques emitidos o te quedó alguna dificultad?', 'Hola! Pude verlos perfectos , disculpa q me olvide de avisarte'],
            'Golden Brace dictado' => ['Pudiste ver los cheques emitidos o te quedó alguna dificultad?', 'Hola, pude verlos perfecto, disculpá que me olvidé de avisarte.'],
            'ingreso ya realizado' => ['Probá ingresar al sistema y avisame si podés trabajar.', 'Perfecto, pude ingresar bien. gracias'],
            'sí a resultado de tarea' => ['Pudiste ver los cheques?', 'Sí, gracias'],
            'presente logrado' => ['Pudiste ver los cheques?', 'Ahora los veo'],
            'capacidad actual lograda' => ['Pudiste ver los cheques?', 'Ahora puedo verlos bien'],
            'tarea habilitada' => ['Probá guardar el artículo y avisame si funciona.', 'Me dejó hacerlo'],
            'resultado implícito de tarea' => ['Pudiste ver los cheques?', 'Pude hacerlo'],
            'resultado implícito breve' => ['Pudiste ver los cheques?', 'Listo, ya pude'],
        ];
    }

    /** @dataProvider respuestas_que_no_confirman */
    public function test_frase_breve_no_cierra_sin_contexto_de_solucion_o_con_dudas(string $action, string $question, string $answer): void
    {
        $ticket = $this->ticket();
        $first = $this->claim($ticket);
        $this->reply($ticket, $first, ['action' => $action, 'body' => $question])->assertOk();
        $message = $this->inbound($ticket, $answer);
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])
            ->assertStatus(422);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
        $this->assertSame(0, SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('action', 'cerrar')->count());
    }

    public function respuestas_que_no_confirman(): array
    {
        return [
            'saludo social' => ['solicitar_confirmacion', 'Hola, ¿cómo estás?', 'Todo bien'],
            'sí a saludo social' => ['solicitar_confirmacion', '¿Todo bien?', 'Sí, gracias'],
            'estado listo sin pedido' => ['responder', '¿Quedó resuelto?', 'Todo normal'],
            'afirmación del agente sin pregunta' => ['solicitar_confirmacion', 'Ya podés abrir el sistema.', 'Todo normal'],
            'negación' => ['solicitar_confirmacion', '¿Quedó resuelto?', 'No, todavía no funciona'],
            'problema pendiente' => ['solicitar_confirmacion', '¿Quedó resuelto?', 'Todo normal, pero no puedo vender'],
            'condicional' => ['solicitar_confirmacion', '¿Quedó resuelto?', 'Si funciona después te aviso'],
            'arreglo condicional' => ['solicitar_confirmacion', '¿Quedó resuelto?', 'Si lo arreglamos te aviso'],
            'arreglo condicionado a poder' => ['solicitar_confirmacion', '¿Quedó resuelto?', 'Si podemos lo arreglamos'],
            'arreglo negado' => ['solicitar_confirmacion', '¿Quedó resuelto?', 'Nunca lo arreglamos'],
            'resultado dudoso' => ['solicitar_confirmacion', '¿Quedó resuelto?', 'Creo que ya quedó resuelto'],
            'prueba futura' => ['solicitar_confirmacion', '¿Quedó resuelto?', 'Lo pruebo mañana'],
            'sí a disponibilidad futura' => ['solicitar_confirmacion', '¿Me confirmás si podés probar mañana?', 'Sí'],
            'sí a oferta de prueba sin resultado' => ['solicitar_confirmacion', '¿Me confirmás si podés probar?', 'Sí'],
            'sí a disponibilidad de prueba de venta' => ['solicitar_confirmacion', '¿Me confirmás si podés probar vender?', 'Sí'],
            'sí a resultado futuro' => ['solicitar_confirmacion', '¿Me confirmás si mañana podés vender?', 'Sí'],
            'afirmación con futuro' => ['solicitar_confirmacion', '¿Quedó resuelto?', 'Todo normal, lo voy a probar mañana'],
            'pregunta del cliente' => ['solicitar_confirmacion', '¿Quedó resuelto?', '¿Todo normal?'],
            'pregunta sobre arreglo' => ['solicitar_confirmacion', '¿Quedó resuelto?', '¿Ya lo arreglamos?'],
            'anduvo con consulta nueva' => ['responder', 'Probá abrir la caja.', 'Anduvo perfecto gracias y cómo imprimo'],
            'tarea negada' => ['solicitar_confirmacion', 'Pudiste ver los cheques?', 'No pude verlos'],
            'tarea con dificultad' => ['solicitar_confirmacion', 'Pudiste ver los cheques?', 'Pude verlos pero falta uno'],
            'tarea dudosa' => ['solicitar_confirmacion', 'Pudiste ver los cheques?', 'Creo que pude verlos bien'],
            'tarea a medias' => ['solicitar_confirmacion', 'Pudiste ver los cheques?', 'Pude verlos a medias'],
            'tarea parcialmente' => ['solicitar_confirmacion', 'Pudiste ver los cheques?', 'Pude verlos parcialmente'],
            'tarea futura' => ['solicitar_confirmacion', 'Pudiste ver los cheques?', 'Mañana voy a verlos'],
            'tarea diferente' => ['solicitar_confirmacion', 'Pudiste ver los cheques?', 'Pude ingresar bien'],
            'ver no significa version' => ['solicitar_confirmacion', 'Qué versión usás?', 'Pude verlos bien'],
            'sí a dificultad ambigua' => ['solicitar_confirmacion', 'Pudiste ver los cheques o quedó alguna dificultad?', 'Sí, gracias'],
            'tarea habilitada negada' => ['solicitar_confirmacion', 'Probá guardar el artículo.', 'No me dejó hacerlo'],
            'implícito a pedido futuro' => ['solicitar_confirmacion', 'Podés probar mañana si se ven los cheques?', 'Listo, ya pude'],
            'implícito a saludo social' => ['solicitar_confirmacion', 'Hola, todo bien?', 'Pude hacerlo'],
            'implícito parcial' => ['solicitar_confirmacion', 'Pudiste ver los cheques?', 'Pude hacerlo a medias'],
            'implícito con problema' => ['solicitar_confirmacion', 'Pudiste ver los cheques?', 'Listo, ya pude pero falta uno'],
        ];
    }

    public function test_pregunta_de_otro_ticket_no_habilita_confirmacion_breve(): void
    {
        $other = $this->ticket();
        $this->reply($other, $this->claim($other), ['action' => 'solicitar_confirmacion', 'body' => '¿Quedó resuelto?'])->assertOk();
        $other_case = SupportCodexCase::where('support_ticket_id', $other->id)->first();
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['action' => 'solicitar_confirmacion', 'body' => '¿Cómo estás?'])->assertOk();
        SupportCodexCase::where('support_ticket_id', $ticket->id)->update(['last_reply_id' => $other_case->last_reply_id]);
        $message = $this->inbound($ticket, 'Todo normal');
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertStatus(422);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function test_resultado_explicito_actual_o_pasado_no_depende_de_formula_masculina(): void
    {
        foreach (['Ya quedó resuelta, gracias.', 'Ya quedó resuelta la consulta, gracias.', 'Sí, lo arreglamos.', 'Ya lo solucioné.'] as $answer) {
            $ticket = $this->ticket();
            $message = $this->inbound($ticket, $answer);
            $claim = $this->claim($ticket);
            $this->reply($ticket, $claim, ['action' => 'cerrar', 'confirmation_message_id' => $message->id])
                ->assertOk()->assertJsonPath('ticket.status', 'closed');
        }
    }

    public function test_operacion_interrumpida_antes_del_commit_no_reenvia(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim)->assertOk();
        $operation = SupportCodexOperation::where('support_ticket_id', $ticket->id)->first();
        $operation->status = 'sending';
        $operation->save();
        $this->reply($ticket, $claim)->assertOk()->assertJsonPath('operation.status', 'unknown');
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_una_pregunta_de_confirmacion_no_genera_recordatorios_y_silencio_no_cierra(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'solicitar_confirmacion', 'body' => '¿Quedó resuelto?'])->assertOk();
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->assertNull($case->confirmation_due_at);
        // También se ignoran los vencimientos guardados por versiones anteriores del agente.
        $case->update(['confirmation_due_at' => now()->addHours(4), 'follow_up_sent' => false]);
        Carbon::setTestNow(now()->addHours(4)->addMinute());
        $this->getJson($this->base . '/pending', $this->headers)->assertOk()->assertJsonCount(0, 'tickets');
        Carbon::setTestNow(now()->addHours(5));
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_mision_se_guarda_y_no_anuncia_una_correccion_sin_ejecutar(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, [
            'action' => 'escalar', 'body' => 'Dejé el caso preparado para Lucas.',
            'mission' => '/cruzada Corregir la venta que falla con comprobante X.',
        ])->assertOk()->assertJsonPath('ticket.state', 'mission_pending');
        $this->inbound($ticket, '¿Ya está?');
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'solicitar_confirmacion'])->assertStatus(409);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_no_envia_texto_libre_al_vencer_ventana(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        Carbon::setTestNow(now()->addHours(25));
        // Renueva una reserva que venció mientras estaba apagada la PC.
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim)->assertStatus(422);
        $this->assertCount(0, $this->deliveries->bodies);
    }

    public function test_diagnostico_se_ata_al_cliente_del_ticket_y_no_llama_ia(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $this->postJson($this->base . '/tickets/' . $ticket->id . '/diagnostic', [
            'lease_token' => $claim['lease_token'], 'query' => 'stock Coca',
            'client_id' => 999, 'url' => 'https://otro.example',
        ], $this->headers)->assertOk()->assertJsonPath('data.data.0.stock', 3);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://api-cliente.test/api/admin-sync/sistema-query'
                && $request->hasHeader('X-Admin-Api-Key', 'secreto-que-no-sale');
        });
        Http::assertSentCount(1);
    }

    public function test_adjunto_no_se_puede_leer_desde_otro_ticket(): void
    {
        Storage::fake('public');
        $ticket = $this->ticket();
        $other = $this->ticket();
        $message = SupportMessage::where('support_ticket_id', $ticket->id)->first();
        Storage::disk('public')->put('soporte/prueba.ogg', 'audio-de-prueba');
        $attachment = SupportMessageAttachment::create([
            'support_message_id' => $message->id, 'disk' => 'public',
            'path' => 'soporte/prueba.ogg', 'mime' => 'audio/ogg', 'size' => 15,
        ]);
        $this->get($this->base . '/tickets/' . $other->id . '/attachments/' . $attachment->id, $this->headers)->assertStatus(404);
        $this->get($this->base . '/tickets/' . $ticket->id . '/attachments/' . $attachment->id, $this->headers)->assertOk();
    }

    public function test_prometer_probar_no_confirma_resolucion(): void
    {
        foreach (['Perfecto, lo pruebo mañana, gracias', 'Si funciona después te aviso'] as $body) {
            $ticket = $this->ticket();
            $claim = $this->claim($ticket);
            $this->reply($ticket, $claim, ['action' => 'solicitar_confirmacion', 'body' => '¿Quedó resuelto?'])->assertOk();
            $message = $this->inbound($ticket, $body);
            $claim = $this->claim($ticket);
            $this->reply($ticket, $claim, ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertStatus(422);
            $this->assertSame('open', $ticket->fresh()->status);
        }
    }

    public function test_resume_no_procesa_backlog_y_mision_verificada_pide_prueba(): void
    {
        $ticket = $this->ticket();
        app(SupportCodexService::class)->pause_for_human($ticket);
        $last = SupportMessage::where('support_ticket_id', $ticket->id)->latest('id')->first();
        $path = $this->base . '/tickets/' . $ticket->id . '/resume';
        $this->postJson($path, ['expected_message_id' => $last->id, 'reason' => 'Lucas retoma la atención automática.'], $this->headers)->assertOk();
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->postJson($path, [
            'expected_message_id' => $last->id,
            'reason' => 'Misión implementada y verificada en producción.', 'request_confirmation' => true,
        ], $this->headers)->assertOk()->assertJsonPath('ticket.reason', 'mission_completed');
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['action' => 'solicitar_confirmacion', 'body' => '¿Podés probar ahora y confirmar si quedó resuelto?'])->assertOk();
        $this->assertSame('open', $ticket->fresh()->status);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
    }

    public function test_continuar_consulta_pendiente_conserva_mision_y_no_consume_el_entrante(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $mission = '/cruzada Corregir el visor de imágenes.';
        $this->reply($ticket, $claim, ['action' => 'escalar', 'mission' => $mission])->assertOk();
        $message = $this->inbound($ticket, 'También necesito ver el nombre completo.');
        app(SupportCodexService::class)->pause_for_human($ticket);
        $before = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        $escalation = $ticket->fresh()->escalation_reason;
        $messages = SupportMessage::where('support_ticket_id', $ticket->id)->count();

        $this->getJson($this->base . '/tickets/' . $ticket->id, $this->headers)
            ->assertJsonPath('ticket.capabilities.continue_pending', true);
        $this->postJson($this->base . '/tickets/' . $ticket->id . '/resume', [
            'expected_message_id' => $message->id, 'reason' => 'Continuar consulta de columnas sin resolver el visor.',
            'continue_pending' => true,
        ], $this->headers)->assertOk()->assertJsonPath('ticket.state', 'mission_pending')
            ->assertJsonPath('ticket.mission', $mission)->assertJsonPath('ticket.reason', 'inbound');

        $after = $before->fresh();
        $this->assertSame($before->handled_message_id, $after->handled_message_id);
        $this->assertSame($before->last_reply_id, $after->last_reply_id);
        $this->assertSame($before->thread_id, $after->thread_id);
        $this->assertSame($escalation, $ticket->fresh()->escalation_reason);
        $this->assertNotNull($ticket->fresh()->escalated_at);
        $this->assertSame($messages, SupportMessage::where('support_ticket_id', $ticket->id)->count());
        $this->assertCount(1, $this->deliveries->bodies, 'Retomar no envía una respuesta por sí mismo.');
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonPath('tickets.0.expected_message_id', $message->id);
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['body' => 'Activá Salto de línea en Nombre. El visor sigue pendiente.'])
            ->assertOk()->assertJsonPath('ticket.state', 'mission_pending')->assertJsonPath('ticket.mission', $mission);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function test_continuar_consulta_sin_mision_la_deja_disponible_sin_consumirla(): void
    {
        $ticket = $this->ticket();
        $last = SupportMessage::where('support_ticket_id', $ticket->id)->latest('id')->first();
        app(SupportCodexService::class)->pause_for_human($ticket);
        $this->postJson($this->base . '/tickets/' . $ticket->id . '/resume', [
            'expected_message_id' => $last->id, 'reason' => 'Continuidad autorizada por Lucas.', 'continue_pending' => true,
        ], $this->headers)->assertOk()->assertJsonPath('ticket.state', 'ready')->assertJsonPath('ticket.reason', 'inbound');
        $this->assertEmpty($this->deliveries->bodies);
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonPath('tickets.0.expected_message_id', $last->id);
    }

    public function test_continuar_consulta_no_admite_confirmar_mision_ni_reprocesar_un_mensaje_atendido(): void
    {
        $ticket = $this->ticket();
        $last = SupportMessage::where('support_ticket_id', $ticket->id)->latest('id')->first();
        app(SupportCodexService::class)->pause_for_human($ticket);
        $path = $this->base . '/tickets/' . $ticket->id . '/resume';
        $payload = ['expected_message_id' => $last->id, 'reason' => 'Continuidad autorizada.', 'continue_pending' => true];
        $this->postJson($path, array_merge($payload, ['request_confirmation' => true]), $this->headers)->assertStatus(422);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->first();
        $case->handled_message_id = $last->id;
        $case->save();
        $this->postJson($path, $payload, $this->headers)->assertStatus(409);
        $this->assertSame('manual_review', $case->fresh()->state);
        $this->assertEmpty($this->deliveries->bodies);
    }

    public function test_continuar_consulta_no_repite_la_ultima_respuesta_del_equipo(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim)->assertOk();
        app(SupportCodexService::class)->pause_for_human($ticket);
        $last = SupportMessage::where('support_ticket_id', $ticket->id)->latest('id')->first();
        $this->postJson($this->base . '/tickets/' . $ticket->id . '/resume', [
            'expected_message_id' => $last->id, 'reason' => 'Continuidad autorizada.', 'continue_pending' => true,
        ], $this->headers)->assertStatus(409);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_continuar_consulta_conserva_frenos_de_reserva_y_envio_ambiguo(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $path = $this->base . '/tickets/' . $ticket->id . '/resume';
        $payload = ['expected_message_id' => $claim['ticket']['expected_message_id'], 'reason' => 'Continuidad autorizada.', 'continue_pending' => true];
        $this->postJson($path, $payload, $this->headers)->assertStatus(423);
        $this->deliveries->success = false;
        $this->reply($ticket, $claim)->assertOk()->assertJsonPath('operation.status', 'unknown');
        $last = $this->inbound($ticket, '¿Llegó mi mensaje?');
        $payload['expected_message_id'] = $last->id;
        $this->postJson($path, $payload, $this->headers)->assertStatus(409);
        $this->assertSame('manual_review', SupportCodexCase::where('support_ticket_id', $ticket->id)->first()->state);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function test_continuar_consulta_no_elude_mensaje_nuevo_ventana_vencida_ni_agente_apagado(): void
    {
        $ticket = $this->ticket();
        $old = SupportMessage::where('support_ticket_id', $ticket->id)->latest('id')->first();
        app(SupportCodexService::class)->pause_for_human($ticket);
        $last = $this->inbound($ticket, 'Otra captura.');
        $path = $this->base . '/tickets/' . $ticket->id . '/resume';
        $payload = ['expected_message_id' => $old->id, 'reason' => 'Continuidad autorizada.', 'continue_pending' => true];
        $this->postJson($path, $payload, $this->headers)->assertStatus(409);
        $payload['expected_message_id'] = $last->id;
        Carbon::setTestNow(now()->addHours(25));
        $this->postJson($path, $payload, $this->headers)->assertStatus(422);
        $ticket->claude_auto_reply = false;
        $ticket->save();
        $this->postJson($path, $payload, $this->headers)->assertStatus(409);
        $this->assertSame('manual_review', SupportCodexCase::where('support_ticket_id', $ticket->id)->first()->state);
        $this->assertEmpty($this->deliveries->bodies);
    }

    public function test_un_empleado_sin_permiso_no_consulta_datos_del_negocio(): void
    {
        $ticket = $this->ticket();
        $employee = ClientEmployee::create([
            'client_id' => $ticket->client_id, 'name' => 'Empleado de prueba',
            'phone' => '+5493417770001', 'can_query_system' => false,
        ]);
        $ticket->client_employee_id = $employee->id;
        $ticket->save();
        $claim = $this->claim($ticket);
        $this->assertFalse($claim['ticket']['can_query_system']);
        $this->assertSame('employee', $claim['ticket']['contact_role']);
        $this->postJson($this->base . '/tickets/' . $ticket->id . '/diagnostic', [
            'lease_token' => $claim['lease_token'], 'query' => 'ventas y caja del negocio',
        ], $this->headers)->assertStatus(403);
        $this->getJson($this->base . '/tickets/' . $ticket->id . '/upgrade-window?minimum_minutes=180&expected_message_id=' . $claim['ticket']['expected_message_id'],
            $this->headers + ['X-Support-Lease-Token' => $claim['lease_token']])->assertStatus(403);
        Http::assertNothingSent();
    }

    public function test_conciliar_exige_evidencia_no_reenvia_y_no_cierra(): void
    {
        foreach (['sent', 'not_sent'] as $outcome) {
            $ticket = $this->ticket();
            $this->deliveries->success = false;
            $claim = $this->claim($ticket);
            $result = $this->reply($ticket, $claim)->assertOk();
            $operation_id = $result->json('operation.id');
            $path = $this->base . '/operations/' . $operation_id . '/reconcile';
            $data = [
                'outcome' => $outcome, 'reason' => 'Lucas revisó manualmente el historial en Kapso.',
                'confirmed_by' => 'Lucas González',
            ];
            if ($outcome === 'sent') {
                $this->postJson($path, $data, $this->headers)->assertStatus(422);
                $data['whatsapp_message_id'] = 'wamid.confirmado-manualmente';
                $data['evidence'] = 'Historial de Kapso verificado por Lucas a las 13:00.';
            }
            $before = count($this->deliveries->bodies);
            $this->postJson($path, $data, $this->headers)->assertOk()
                ->assertJsonPath('operation.status', $outcome)
                ->assertJsonPath('operation.reconciliation.by', 'Lucas González')
                ->assertJsonPath('ticket.state', 'manual_review');
            $this->assertCount($before, $this->deliveries->bodies);
            $this->assertSame('open', $ticket->fresh()->status);
            $this->postJson($path, $data, $this->headers)->assertStatus(409);
        }
    }

    public function test_cambiar_a_codex_durante_la_api_impide_cierre_y_envio_viejo(): void
    {
        $ticket = $this->ticket();
        AdminSetting::set(SupportCodexSettings::KEY_ENABLED, '0');
        $scheduler = app(\App\Services\SupportAiSuggestionScheduler::class);
        \Illuminate\Support\Facades\Cache::put('support_ai_suggestion_schedule_token:' . $ticket->id, 1, 7200);
        $mock = \Mockery::mock(SupportAiSuggestionService::class);
        $mock->shouldReceive('generate')->once()->andReturnUsing(function () use ($ticket) {
            AdminSetting::set(SupportCodexSettings::KEY_ENABLED, '1');
            $this->inbound($ticket, 'Sigo necesitando ayuda.');
            // Incluso sin incrementar el token: la guarda de proveedor después de la API manda.
            return ['should_close' => true, 'should_escalate' => true, 'suggested_message' => 'Ya está resuelto.'];
        });
        $job = new \App\Jobs\SendSupportAiSuggestion($ticket->id, 1);
        $job->handle(
            $mock, app(\App\Services\SupportAiSuggestionDeliveryService::class), $scheduler,
            app(\App\Services\SupportAiSuggestionDraftService::class)
        );
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->escalated_at);
        $this->assertCount(0, $this->deliveries->bodies);
    }

    public function test_un_saludo_conciliado_como_enviado_no_se_repite(): void
    {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim)->assertOk();
        SupportCodexOperation::where('support_ticket_id', $ticket->id)->update(['status' => 'reconciled_sent']);
        $this->inbound($ticket, '¿Y cómo sigo?');
        $claim = $this->claim($ticket);
        $this->reply($ticket, $claim, ['body' => 'Ahora abrí el comprobante.'])->assertOk();
        $this->assertSame('Ahora abrí el comprobante.', end($this->deliveries->bodies));
    }

    /** @dataProvider cierres_en_varios_mensajes */
    public function test_cierra_confirmacion_y_agradecimiento_del_mismo_turno(
        array $answers,
        bool $approval,
        bool $resumed
    ): void {
        $ticket = $this->ticket();
        $question = 'Con ese cambio, te aparece el recibo 8203 por $73.690?';
        $this->reply($ticket, $this->claim($ticket), ['action' => 'solicitar_confirmacion', 'body' => $question])
            ->assertOk()->assertJsonPath('ticket.state', 'awaiting_confirmation');
        foreach ($answers as $answer) {
            $last = $this->inbound($ticket, $answer);
        }

        if ($resumed) {
            SupportCodexCase::where('support_ticket_id', $ticket->id)->update(['state' => 'manual_review']);
            $this->postJson($this->base . '/tickets/' . $ticket->id . '/resume', [
                'expected_message_id' => $last->id,
                'reason' => 'Recuperar el cierre tras el rechazo anterior.',
                'continue_pending' => true,
            ], $this->headers)->assertOk()->assertJsonPath('ticket.state', 'ready');
        }
        if ($approval) {
            $ticket->update(['requiere_verificacion_mensajes' => true]);
        }
        $claim = $this->claim($ticket);
        $payload = ['action' => 'cerrar', 'confirmation_message_id' => $last->id, 'body' => 'De nada Franco!'];
        if ($approval) {
            $payload['supports_human_approval'] = true;
            $draft = $this->reply($ticket, $claim, $payload)->assertOk()
                ->assertJsonPath('operation.status', 'awaiting_approval')->assertJsonPath('ticket.status', 'open')->json();
            $this->assertSame([$question], $this->deliveries->bodies);
            $admin = Admin::create(['name' => 'Lucas', 'email' => uniqid('cierre') . '@test.local', 'password' => bcrypt('prueba')]);
            $this->actingAs($admin, 'sanctum')->postJson('/api/admin/support-message/' . $draft['operation']['message_id'] . '/approve-ai-draft')
                ->assertOk()->assertJsonPath('delivered', true);
        } else {
            $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('ticket.status', 'closed');
        }

        $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertSame([$question, 'De nada Franco!'], $this->deliveries->bodies);
        $this->assertSame(['open', 'open'], $this->deliveries->ticket_states_during_delivery);
    }

    public function cierres_en_varios_mensajes(): array
    {
        return [
            'ticket 91' => [['Ahí está', 'Ahora si', 'Gracias hno'], false, false],
            'confirmación explícita separada' => [['Ya quedó resuelto.', 'Muchas gracias Martín.'], false, false],
            'respuesta breve en un mensaje' => [['Ahora sí, gracias!'], false, false],
            'sí tras la pregunta concreta' => [['Sí', 'Gracias capo'], false, false],
            'aprobación tras reanudar' => [['Sí', 'Te agradezco mucho.'], true, true],
        ];
    }

    /** @dataProvider impedimentos_de_cierre_en_varios_mensajes */
    public function test_no_cierra_si_la_confirmacion_no_pertenece_al_mismo_turno(
        string $obstacle,
        string $question
    ): void {
        $ticket = $this->ticket();
        $claim = $this->claim($ticket);
        $previous_id = $claim['ticket']['expected_message_id'];
        $this->reply($ticket, $claim, ['action' => 'solicitar_confirmacion', 'body' => $question])->assertOk();
        $result = $this->inbound($ticket, 'Sí');
        if ($obstacle === 'cita') {
            $result->update(['reply_to_message_id' => $previous_id]);
        } elseif ($obstacle === 'adjunto') {
            $result->attachments()->create(['disk' => 'public', 'path' => 'soporte/cierre.png', 'mime' => 'image/png', 'size' => 10]);
        } elseif ($obstacle === 'otro_remitente') {
            $result->update(['whatsapp_remitente_crudo' => '+5493417770001']);
        } elseif ($obstacle === 'otro_turno') {
            SupportMessage::create(['support_ticket_id' => $ticket->id, 'sender_type' => 'admin', 'kind' => 'text',
                'body' => 'Necesito revisar otro comprobante.']);
        } elseif ($obstacle !== '') {
            $this->inbound($ticket, $obstacle);
        }
        $last = $this->inbound($ticket, 'Gracias hno');
        $this->reply($ticket, $this->claim($ticket), [
            'action' => 'cerrar', 'confirmation_message_id' => $last->id, 'body' => 'De nada!',
        ])->assertStatus(422);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame([$question], $this->deliveries->bodies);
    }

    public function impedimentos_de_cierre_en_varios_mensajes(): array
    {
        $question = 'Con ese cambio, te aparece el recibo 8203?';

        return [
            'pregunta pendiente' => ['Cómo veo el otro pago?', $question],
            'dificultad persistente' => ['Pero sigue sin aparecer el otro recibo.', $question],
            'prueba futura' => ['Lo pruebo mañana.', $question],
            'resultado de otro tema' => ['cita', $question],
            'captura intermedia' => ['adjunto', $question],
            'otro remitente' => ['otro_remitente', $question],
            'otra intervención de soporte' => ['otro_turno', $question],
            'aceptación de una prueba futura' => ['', 'Podés probarlo mañana?'],
            'confirmación de que sigue el error' => ['', 'Te aparece el error?'],
            'pregunta de datos' => ['', 'Qué importe te aparece?'],
            'pregunta de datos que menciona la tarea' => ['', 'Qué recibo pudiste ver?'],
            'pregunta de datos con encabezado' => ['', 'Para revisar: cuál recibo te aparece?'],
            'pedido indirecto de datos' => ['', 'Me decís qué importe te aparece?'],
            'la afirmación anterior no es la pregunta' => ['', 'Te aparece el recibo. Mandaste el archivo?'],
        ];
    }

    /** @dataProvider respuestas_al_banner_con_robotito */
    public function test_cierre_del_banner_reconoce_el_resultado_previo_y_la_oferta_opcional(
        array $answers,
        bool $can_close,
        bool $approval = false,
        bool $quote_other_topic = false
    ): void {
        $ticket = $this->ticket();
        // Este escenario verifica el cierre tras una oferta válida, no la falta de versión instalada.
        $ticket->client->update(['current_version_id' => Version::firstOrCreate(['version' => '4.3.44'], ['status' => 'published'])->id]);
        $first = SupportMessage::where('support_ticket_id', $ticket->id)->firstOrFail();
        $guidance = 'Buen día Patricio! Sí, podés poner un banner en la portada que diga "Compra mínima $300.000". '
            . 'En tu sistema entrá a ABM → Tienda online → Banners → Nuevo y cargá el título, el texto y las imágenes para computadora y celular. '
            . 'El armado del banner también está incluido en el servicio si preferís que lo hagamos nosotros.'
            . "\n\nEl banner avisa, pero no impide enviar pedidos menores. Hoy no hay una opción de compra mínima que los bloquee automáticamente; para eso habría que agregar esa función."
            . "\n\nAcá tenés el video de los banners: https://recursos.comerciocity.com/?v=T9.34"
            . "\n\nQuerés que te prepare un tour con Robotito?";
        $this->reply($ticket, $this->claim($ticket), ['body' => $guidance])->assertOk();
        foreach ($answers as $index => $answer) {
            $last = $this->inbound($ticket, $answer);
            if ($quote_other_topic && $index === 0) {
                $last->update(['reply_to_message_id' => $first->id]);
            }
        }
        if ($approval) {
            $ticket->update(['requiere_verificacion_mensajes' => true]);
        }
        $claim = $this->claim($ticket);
        $payload = ['action' => 'cerrar', 'confirmation_message_id' => $last->id,
            'body' => 'De nada Patricio!', 'supports_human_approval' => true];
        if (! $can_close) {
            $this->reply($ticket, $claim, $payload)->assertStatus(422);
            $this->assertSame('open', $ticket->fresh()->status);
            $this->assertSame([$guidance], $this->deliveries->bodies);
            return;
        }
        $result = $this->reply($ticket, $claim, $payload)->assertOk();
        if ($approval) {
            $result->assertJsonPath('operation.status', 'awaiting_approval');
            $this->assertSame('open', $ticket->fresh()->status);
            $this->assertSame([$guidance], $this->deliveries->bodies);
            $admin = Admin::create(['name' => 'Lucas', 'email' => uniqid('banner') . '@test.local', 'password' => bcrypt('prueba')]);
            $this->actingAs($admin, 'sanctum')->postJson('/api/admin/support-message/' . $result->json('operation.message_id') . '/approve-ai-draft')
                ->assertOk()->assertJsonPath('delivered', true);
        }
        $this->assertSame('closed', $ticket->fresh()->status);
        $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->assertSame([$guidance, 'De nada Patricio!'], $this->deliveries->bodies);
        $this->assertSame(['open', 'open'], $this->deliveries->ticket_states_during_delivery);
    }

    public function respuestas_al_banner_con_robotito(): array
    {
        return [
            'ticket 109 exacto' => [['Exelente ya lo hice', 'Gracias'], true],
            'resultado en un mensaje' => [['Excelente, ya lo hice!'], true],
            'resultado plural' => [['Ya lo hicimos', 'Muchas gracias'], true],
            'cortesía tras orientación con oferta opcional' => [['Gracias'], true],
            'aprobación humana del mismo intercambio' => [['Exelente ya lo hice', 'Gracias'], true, true],
            'resultado citado de otro tema' => [['Exelente ya lo hice', 'Gracias'], false, false, true],
            'dificultad entre resultado y gracias' => [['Ya lo hice', 'Pero sigue fallando', 'Gracias'], false],
            'duda entre resultado y gracias' => [['Ya lo hice', 'Cómo cambio las imágenes?', 'Gracias'], false],
            'prueba futura entre resultado y gracias' => [['Ya lo hice', 'Lo pruebo mañana', 'Gracias'], false],
            'resultado con negación' => [['Excelente pero no lo hice', 'Gracias'], false],
            'solo aceptación del tour' => [['Sí', 'Gracias'], false],
        ];
    }

    /** @dataProvider orientaciones_con_formato_persistido */
    public function test_cierra_sin_perder_limites_ni_recorridos_al_normalizar_el_texto(
        string $guidance,
        string $line_ending,
        array $answers
    ): void {
        $ticket = $this->ticket();
        $ticket->client->update(['current_version_id' => Version::firstOrCreate(['version' => '4.3.44'], ['status' => 'published'])->id]);
        $result = $this->reply($ticket, $this->claim($ticket), ['body' => $guidance])->assertOk();
        // Un mensaje histórico puede conservar el fin de línea aunque el envío nuevo
        // recorte espacios. La validación debe leer ese formato guardado sin cambiarlo.
        SupportMessage::findOrFail($result->json('operation.message_id'))->update(['body' => $guidance . $line_ending]);
        foreach ($answers as $answer) {
            $last = $this->inbound($ticket, $answer);
        }
        $this->reply($ticket, $this->claim($ticket), [
            'action' => 'cerrar', 'confirmation_message_id' => $last->id, 'body' => 'De nada!',
        ])->assertOk()->assertJsonPath('ticket.status', 'closed');
        $this->assertSame([$guidance, 'De nada!'], $this->deliveries->bodies);
    }

    public function orientaciones_con_formato_persistido(): array
    {
        $guidance = "En tu sistema entrá a ABM → Tienda online → Banners → Nuevo.\n\nQuerés que te prepare un tour con Robotito?";
        return [
            'oferta con LF final' => [$guidance, "\n", ['Gracias']],
            'oferta con CRLF final' => [$guidance, "\r\n", ['Ya lo hice', 'Gracias']],
            'recorrido sin verbos' => ['ABM → Tienda online → Banners → Nuevo', '', ['Ya lo hice', 'Gracias']],
        ];
    }

    /** @dataProvider agradecimientos_naturales */
    public function test_agradecimiento_natural_cierra_despues_de_despedir_sin_duplicar(string $thanks): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => 'En Ventas podés abrir el detalle de la cuota desde el listado.'])->assertOk();
        $message = $this->inbound($ticket, $thanks);
        $claim = $this->claim($ticket);
        $this->assertTrue($claim['ticket']['capabilities']['natural_thanks_closure']);
        $payload = ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'];
        $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('ticket.status', 'closed');
        $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('operation.status', 'sent');
        $this->assertSame(['En Ventas podés abrir el detalle de la cuota desde el listado.', 'De nada!'], $this->deliveries->bodies);
        $this->assertSame(['open', 'open'], $this->deliveries->ticket_states_during_delivery);
    }

    public function agradecimientos_naturales(): array
    {
        return [
            ['Gracias'], ['Oka gracias'], ['Buenísimo Martín, muchas gracias.'],
            ['Gracias sos un genio, me hiciste el día'], ['Mil gracias Martín, un abrazo grande'],
            ['Gracias por la ayuda, te ganaste un café'],
            ['Gracias Martin sos un fenómeno en cuánto aprendas un poco más lo despedís a Lucas y seguís vos'],
        ];
    }

    /** @dataProvider agradecimientos_con_pendientes */
    public function test_agradecimiento_no_cierra_dudas_futuro_o_pedidos_de_datos(string $guidance, string $thanks): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => $guidance])->assertOk();
        $message = $this->inbound($ticket, $thanks);
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertStatus(422);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function agradecimientos_con_pendientes(): array
    {
        return [
            ['Probá guardar el artículo.', 'Gracias, pero no anda'],
            ['Probá guardar el artículo.', 'Gracias, tengo otra duda'],
            ['Probá guardar el artículo.', 'Gracias ¿cómo veo el stock?'],
            ['Probá guardar el artículo.', 'Gracias, lo pruebo mañana'],
            ['Probá mañana y avisame.', 'Gracias'],
            ['Lo estamos revisando, te aviso.', 'Gracias'],
            ['Mandame una captura de la pantalla.', 'Gracias'],
            ['¿Qué versión usás?', 'Gracias'],
            ['Hola, ¿cómo estás?', 'Gracias'],
            ['Hola', 'Gracias'],
            ['¿Qué parte no funciona?', 'Gracias'],
            ['No pude verificar la venta.', 'Gracias'],
            ['Dame un minuto que reviso la venta.', 'Gracias'],
            ['Estoy viendo tu venta.', 'Gracias'],
            ['Probá guardar el artículo.', 'Gracias sos un genio. Lo pruebo el viernes'],
            ['Probá guardar el artículo.', 'Gracias sos un genio. Te aviso en cuanto pueda probarlo'],
            ['Probá guardar el artículo.', 'Gracias Martín sos un genio, tengo otra consulta'],
            ["Mandame una captura de la pantalla.\n\nQuerés que te prepare un tour con Robotito?", 'Gracias'],
            ["Hola!\n\nQuerés que te prepare un tour con Robotito?", 'Gracias'],
            ['Podés probar mañana?', 'Ya lo hice'],
            ['Entrá a Ventas. Qué error aparece?', 'Ya lo hice'],
            ['Entrá a Ventas. Estamos investigando la falla.', 'Ya lo hice'],
        ];
    }

    public function test_agradecimiento_aislado_sin_consulta_pendiente_puede_despedir(): void
    {
        $ticket = $this->ticket();
        SupportMessage::where('support_ticket_id', $ticket->id)->delete();
        $message = $this->inbound($ticket, 'Muchas gracias');
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertOk()->assertJsonPath('ticket.status', 'closed');
        $this->assertSame(['De nada!'], $this->deliveries->bodies);
    }

    public function test_agradecimiento_no_cierra_una_consulta_previa_sin_respuesta(): void
    {
        $ticket = $this->ticket();
        $message = $this->inbound($ticket, 'Gracias');
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertStatus(422);
        $this->assertCount(0, $this->deliveries->bodies);
    }

    public function test_agradecimiento_con_entrega_incierta_no_cierra_ni_reenvia(): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => 'En Ventas abrí el detalle de la cuota.'])->assertOk();
        $message = $this->inbound($ticket, 'Gracias');
        $claim = $this->claim($ticket);
        $this->deliveries->success = false;
        $payload = ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'];
        $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('operation.status', 'unknown');
        $this->reply($ticket, $claim, $payload)->assertOk()->assertJsonPath('operation.status', 'unknown');
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertCount(2, $this->deliveries->bodies);
    }

    public function test_agradecimiento_no_cierra_mision_o_revision_pendiente(): void
    {
        foreach (['mission', 'review'] as $pending) {
            $ticket = $this->ticket();
            $this->reply($ticket, $this->claim($ticket), ['body' => 'En Ventas abrí el detalle de la cuota.'])->assertOk();
            $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
            $case->update($pending === 'mission' ? ['mission' => 'Corregir cuotas'] : ['review_reason' => 'Lucas debe revisar', 'review_requested_message_id' => $case->last_reply_id]);
            $message = $this->inbound($ticket, 'Gracias');
            $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertStatus(422);
            $this->assertSame('open', $ticket->fresh()->status);
            $current = $case->fresh();
            if ($pending === 'mission') {
                $this->assertSame('Corregir cuotas', $current->mission);
            } else {
                $this->assertSame('Lucas debe revisar', $current->review_reason);
                $this->assertSame((int) $case->last_reply_id, (int) $current->review_requested_message_id);
            }
        }
    }

    /** @dataProvider orientaciones_reales_con_agradecimiento */
    public function test_cierra_agradecimiento_tras_orientacion_real_sin_afirmar_resultado(string $guidance, string $thanks): void
    {
        $ticket = $this->ticket();
        $this->reply($ticket, $this->claim($ticket), ['body' => $guidance])->assertOk();
        $message = $this->inbound($ticket, $thanks);
        $this->reply($ticket, $this->claim($ticket), ['action' => 'cerrar', 'confirmation_message_id' => $message->id, 'body' => 'De nada!'])->assertOk()->assertJsonPath('ticket.status', 'closed');
        $this->assertSame('De nada!', end($this->deliveries->bodies));
    }

    public function orientaciones_reales_con_agradecimiento(): array
    {
        return [
            ['No puedo ver ni confirmar la contraseña de Marcelo. Si es un usuario de "Empleados", podés cambiarle la clave desde tu cuenta: en "ABM", abrí "Empleados", tocá su fila, cargá una nueva contraseña y apretá "Guardar y cerrar". Si Marcelo es el dueño de la cuenta, puede usar "Olvidé mi contraseña" en la pantalla de ingreso con su correo.', 'Oka gracias'],
            ['Sí, los podés modificar después. En ABM, entrá en Cuenta corriente y después en Cuotas. Buscá las opciones de Mercado Pago y editá el recargo de la cantidad de cuotas que quieras cambiar.

Ahí se carga el porcentaje de recargo, no el coeficiente: por ejemplo, un coeficiente de 1,0256 equivale a 2,56% de recargo. Dejá elegido Mercado Pago como método para que siga apareciendo en la tienda.

Acá se ve cómo configurar las cuotas: https://recursos.comerciocity.com/?v=T11.25', 'Gracias Martin sos un fenómeno en cuánto aprendas un poco más lo despedís a Lucas y seguís vos']
        ];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Ticket 168 (24/11/2026): un cierre rechazado por falta de confirmación no puede dejar al cliente sin respuesta.
    // Si el cuerpo que escribió Martín es una orientación útil, sale como respuesta con el ticket abierto; si es sólo
    // cortesía o anuncia el cierre, sigue la regla de siempre (422, revisión manual, nada se envía).
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Arma el caso del ticket 168: Martín ya contestó con una orientación y el cliente escribió «Solo PDF siempre»,
     * un mensaje que NO confirma que el caso quedó resuelto. Devuelve [ticket, entrante, claim].
     */
    private function caso_168_con_cierre_sin_confirmacion(): array
    {
        $ticket = $this->ticket();
        // Respuesta previa de Martín (primera entrega).
        $this->reply($ticket, $this->claim($ticket), ['body' => 'Podés elegir el formato en Configuración de impresión.'])->assertOk();
        // Mensaje del cliente que no confirma resolución.
        $entrante = $this->inbound($ticket, 'Solo PDF siempre');
        $claim = $this->claim($ticket);

        return [$ticket, $entrante, $claim];
    }

    /** Pedido de cierre con la confirmación apuntando al entrante y el cuerpo que se quiera probar. */
    private function pedir_cierre_168(SupportTicket $ticket, array $claim, SupportMessage $entrante, string $body, array $extra = [])
    {
        return $this->reply($ticket, $claim, array_merge([
            'action' => 'cerrar', 'confirmation_message_id' => $entrante->id, 'body' => $body,
        ], $extra));
    }

    public function test_168_cierre_sin_confirmacion_igual_le_contesta_al_cliente_sin_cerrar(): void
    {
        [$ticket, $entrante, $claim] = $this->caso_168_con_cierre_sin_confirmacion();
        $texto = 'Perfecto, entonces queda solo PDF. Cualquier cosa me escribís.';

        // El servidor degrada el cierre a una respuesta: 200, operación «responder» enviada y ticket abierto.
        $this->pedir_cierre_168($ticket, $claim, $entrante, $texto)->assertOk()
            ->assertJsonPath('operation.status', 'sent')
            ->assertJsonPath('operation.action', 'responder')
            ->assertJsonPath('ticket.status', 'open');

        // Lo entregado es exactamente lo que escribió Martín: la primera respuesta y ésta.
        $this->assertCount(2, $this->deliveries->bodies);
        $this->assertSame($texto, end($this->deliveries->bodies));
        $this->assertSame('open', $ticket->fresh()->status);

        // El caso no queda en revisión manual y el último envío es el mensaje nuevo.
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->assertNotSame('manual_review', $case->state);
        $ultimo = SupportMessage::where('support_ticket_id', $ticket->id)->where('sender_type', 'admin')->orderByDesc('id')->firstOrFail();
        $this->assertSame((int) $ultimo->id, (int) $case->last_reply_id);

        // No hay operación de cierre y el ticket no vuelve a la cola hasta que el cliente escriba de nuevo.
        $this->assertSame(0, SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('action', 'cerrar')->count());
        $this->getJson($this->base . '/pending', $this->headers)->assertJsonCount(0, 'tickets');
        $this->inbound($ticket, 'Gracias, una consulta más');
        $this->getJson($this->base . '/pending', $this->headers)
            ->assertJsonFragment(['id' => $ticket->id, 'reason' => 'inbound']);
    }

    public function test_168_cierre_sin_confirmacion_quita_el_de_nada_y_envia_el_resto(): void
    {
        [$ticket, $entrante, $claim] = $this->caso_168_con_cierre_sin_confirmacion();

        // La cortesía inicial sobra con el ticket abierto: se quita y sale sólo la orientación.
        $this->pedir_cierre_168($ticket, $claim, $entrante, 'De nada Cris! Cualquier cosa me escribís.')->assertOk()
            ->assertJsonPath('operation.action', 'responder')
            ->assertJsonPath('ticket.status', 'open');

        $this->assertCount(2, $this->deliveries->bodies);
        $this->assertSame('Cualquier cosa me escribís.', end($this->deliveries->bodies));
        $this->assertSame('open', $ticket->fresh()->status);
    }

    /** @dataProvider cierres_168_que_no_se_degradan */
    public function test_168_cierre_sin_confirmacion_solo_cortesia_o_anuncio_de_cierre_no_envia(string $body): void
    {
        [$ticket, $entrante, $claim] = $this->caso_168_con_cierre_sin_confirmacion();

        // Guarda: la regla de hoy se mantiene. 422, caso en revisión manual por el motivo de confirmación y sin envío.
        $this->pedir_cierre_168($ticket, $claim, $entrante, $body)->assertStatus(422);

        $this->assertSame('open', $ticket->fresh()->status);
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame('manual_review', $case->state);
        $this->assertSame(
            'El cierre fue rechazado porque el mensaje no confirma el resultado. Revisar sin volver a pedir confirmación.',
            $case->review_reason
        );
        // Sólo quedó la primera entrega y no se creó ninguna operación nueva.
        $this->assertCount(1, $this->deliveries->bodies);
        $this->assertSame(1, SupportCodexOperation::where('support_ticket_id', $ticket->id)->count());
    }

    public function cierres_168_que_no_se_degradan(): array
    {
        return [
            'solo cortesía' => ['De nada!'],
            'anuncia el cierre' => ['Queda cerrado el caso, cualquier cosa me escribís.'],
            'cortesía y anuncio de cierre' => ['De nada! Doy por cerrado el ticket.'],
        ];
    }

    public function test_168_cierre_degradado_no_se_reenvia_en_el_replay(): void
    {
        [$ticket, $entrante, $claim] = $this->caso_168_con_cierre_sin_confirmacion();
        $texto = 'Perfecto, entonces queda solo PDF. Cualquier cosa me escribís.';

        // Mismo operation_id dos veces: devuelve la misma operación y no vuelve a entregar.
        $primera = $this->pedir_cierre_168($ticket, $claim, $entrante, $texto)->assertOk()
            ->assertJsonPath('operation.status', 'sent')->assertJsonPath('operation.action', 'responder');
        $segunda = $this->pedir_cierre_168($ticket, $claim, $entrante, $texto)->assertOk()
            ->assertJsonPath('operation.status', 'sent')->assertJsonPath('operation.action', 'responder');

        $this->assertSame($primera->json('operation.id'), $segunda->json('operation.id'));
        // Primera entrega de Martín + una sola del texto degradado.
        $this->assertCount(2, $this->deliveries->bodies);
        $this->assertSame('open', $ticket->fresh()->status);
    }

    public function test_168_cierre_degradado_con_aprobacion_queda_como_respuesta_pendiente(): void
    {
        [$ticket, $entrante, $claim] = $this->caso_168_con_cierre_sin_confirmacion();
        // Ticket con verificación de mensajes: los textos esperan la aprobación de una persona.
        $ticket->requiere_verificacion_mensajes = true;
        $ticket->save();

        $this->pedir_cierre_168($ticket, $claim, $entrante, 'De nada Cris! Cualquier cosa me escribís.', ['supports_human_approval' => true])
            ->assertOk()
            ->assertJsonPath('operation.status', 'awaiting_approval')
            ->assertJsonPath('operation.action', 'responder');

        // El borrador no lleva la cortesía, nada se entregó todavía y el ticket sigue abierto.
        $operacion = SupportCodexOperation::where('support_ticket_id', $ticket->id)->where('status', 'awaiting_approval')->firstOrFail();
        $borrador = SupportMessage::findOrFail($operacion->message_id);
        $this->assertSame('Cualquier cosa me escribís.', $borrador->body);
        $this->assertStringNotContainsString('De nada', $borrador->body);
        $this->assertCount(1, $this->deliveries->bodies);
        $this->assertSame('open', $ticket->fresh()->status);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Ticket 168, ronda 2: la cortesía inicial se quita entera o no se toca; nunca sale una frase partida.
    // ---------------------------------------------------------------------------------------------------------------

    /** @dataProvider cierres_168_con_cortesia_variada */
    public function test_168_la_cortesia_inicial_se_quita_entera_y_nunca_parte_una_frase(string $body, string $esperado): void
    {
        [$ticket, $entrante, $claim] = $this->caso_168_con_cierre_sin_confirmacion();

        $this->pedir_cierre_168($ticket, $claim, $entrante, $body)->assertOk()
            ->assertJsonPath('operation.action', 'responder')->assertJsonPath('ticket.status', 'open');

        $this->assertCount(2, $this->deliveries->bodies);
        $this->assertSame($esperado, end($this->deliveries->bodies));
    }

    public function cierres_168_con_cortesia_variada(): array
    {
        return [
            'nombre seguido de coma: no se corta la frase' => ['De nada Cris, cualquier cosa me escribís', 'Cris, cualquier cosa me escribís'],
            'nombre largo sin terminador' => ['De nada Maria Fernanda, cualquier cosa me escribís', 'Maria Fernanda, cualquier cosa me escribís'],
            'signo de apertura' => ['¡De nada! Cualquier cosa me escribís.', 'Cualquier cosa me escribís.'],
            'sin signo de apertura' => ['De nada! Cualquier cosa me escribís.', 'Cualquier cosa me escribís.'],
            'con coma' => ['De nada, cualquier cosa me escribís.', 'cualquier cosa me escribís.'],
            'con punto' => ['De nada. Cualquier cosa me escribís.', 'Cualquier cosa me escribís.'],
            'con signo y nombre' => ['¡De nada Cris! Cualquier cosa me escribís.', 'Cualquier cosa me escribís.'],
            'gracias por confirmarme y después orientación' => ['De nada! Gracias por confirmarme. Probá cerrar y abrir la pantalla.', 'Probá cerrar y abrir la pantalla.'],
        ];
    }

    /** @dataProvider cierres_168_que_siguen_sin_degradarse */
    public function test_168_cortesia_con_signos_o_gracias_por_confirmar_no_se_envia(string $body): void
    {
        [$ticket, $entrante, $claim] = $this->caso_168_con_cierre_sin_confirmacion();

        $this->pedir_cierre_168($ticket, $claim, $entrante, $body)->assertStatus(422);

        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame('manual_review', SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail()->state);
        $this->assertCount(1, $this->deliveries->bodies);
    }

    public function cierres_168_que_siguen_sin_degradarse(): array
    {
        return [
            'signo de apertura' => ['¡De nada!'],
            'sin signo de apertura y con coma' => ['De nada,'],
            'con punto' => ['De nada.'],
            'con nombre' => ['¡De nada Cris!'],
            'con coma y nombre' => ['De nada, Cris!'],
            'solo gracias por confirmarme' => ['Gracias por confirmarme.'],
            'cortesía y gracias por confirmarme' => ['De nada! Gracias por confirmarme'],
            'cortesía y gracias por confirmarme con signo' => ['¡De nada! Gracias por confirmarme!'],
        ];
    }

    public function test_168_con_mision_pendiente_el_cierre_rechazado_no_se_degrada(): void
    {
        [$ticket, $entrante, $claim] = $this->caso_168_con_cierre_sin_confirmacion();
        // Con una misión sin ejecutar, `cerrar` está bloqueado: el texto no puede salir por el costado.
        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $case->update(['mission' => 'Corregir cuotas']);

        $this->pedir_cierre_168($ticket, $claim, $entrante, 'Perfecto, entonces queda solo PDF. Cualquier cosa me escribís.')->assertStatus(422);

        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame('manual_review', $case->fresh()->state);
        $this->assertCount(1, $this->deliveries->bodies);
    }
}
