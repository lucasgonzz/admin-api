<?php

namespace Tests\Feature;

use App\Jobs\EnviarAuditoriaDeFuncionalidadDeSoporteJob;
use App\Mail\ComercioCityMail;
use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\SupportCodexMission;
use App\Models\SupportFeatureDispatchAudit;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Services\AuditoriaDeFuncionalidadDeSoporteService;
use App\Services\SupportCodexSettings;
use App\Services\SupportWhatsappOpenerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** El correo se comprueba sobre una escalación y un inicio reales con transporte falso. */
class DespachoDeFuncionalidadesDeMartinTest extends TestCase
{
    use DatabaseTransactions;

    private $headers = ['X-Claude-Task-Key' => 'despacho-martin', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.claude_task_ingest.key' => 'despacho-martin']);
        AdminSetting::set(SupportCodexSettings::KEY_ENABLED, '1');
        AdminSetting::set(SupportCodexSettings::KEY_ACTIVATED_AT, '2026-10-01 00:00:00');
        $this->app->instance(SupportWhatsappOpenerService::class, new class extends SupportWhatsappOpenerService {
            public function __construct() {}

            public function deliver_follow_up(SupportTicket $ticket, SupportMessage $message, string $name): array
            {
                $partes = explode("\n---\n", $message->body, 2);
                $message->update(['body' => $partes[0], 'whatsapp_message_id' => 'wamid.prueba.' . $message->id]);
                if (count($partes) === 1) {
                    return ['delivery' => 'sent'];
                }
                $segunda = SupportMessage::create(['support_ticket_id' => $ticket->id, 'sender_type' => 'admin',
                    'kind' => 'text', 'body' => $partes[1], 'whatsapp_message_id' => 'wamid.prueba.segunda.' . $message->id]);
                return ['delivery' => 'sent', 'last_message_id' => $segunda->id];
            }
        });
        Queue::fake([EnviarAuditoriaDeFuncionalidadDeSoporteJob::class]);
        Mail::fake();
    }

    /** Prepara un historial con conversación anterior, un audio transcripto y un borrador. */
    private function preparar_pedido(): array
    {
        $cliente = Client::create(['name' => 'Comercio de prueba', 'phone' => '+5493410000199', 'is_active' => true]);
        $ticket = SupportTicket::create(['client_id' => $cliente->id, 'client_user_id' => 0, 'source' => 'whatsapp',
            'status' => 'open', 'whatsapp_phone' => $cliente->phone, 'opened_at' => now(), 'last_client_message_at' => now()]);
        $this->mensaje($ticket, 'user', 'Consulta independiente anterior');
        $origen = $this->mensaje($ticket, 'user', 'Al facturar elijo el descuento equivocado', ['kind' => 'audio']);
        $this->mensaje($ticket, 'admin', '¿Necesitás cambiarlo durante la venta? Contraseña interna: secreta123');
        $this->mensaje($ticket, 'admin', 'Borrador que no salió', ['is_ai_suggestion_draft' => true]);
        $this->mensaje($ticket, 'admin', 'Mensaje que el proveedor no entregó', ['remote_delivery_status' => 'not_received']);
        $confirmacion = $this->mensaje($ticket, 'user', 'Sí, confirmo que pueda apagarlo por venta.');
        $base = '/api/claude/support-codex/tickets/' . $ticket->id;
        $claim = $this->postJson($base . '/claim', ['worker_id' => 'prueba', 'expected_message_id' => $confirmacion->id], $this->headers)
            ->assertOk()->json();
        $reply = ['lease_token' => $claim['lease_token'], 'expected_message_id' => $confirmacion->id,
            'operation_id' => 'despacho-' . $ticket->id, 'action' => 'escalar', 'body' => "Gracias, ya registré la mejora.\n---\nTe aviso cuando llegue en una actualización.",
            'mission' => 'Reutilizar los descuentos existentes y agregar una configuración optativa apagada por defecto.',
            'mission_type' => 'funcionalidad', 'scope_confirmed_message_id' => $confirmacion->id,
            'origin_message_id' => $origen->id];
        return [$ticket, $origen, $base, $reply];
    }

    /** Crea mensajes de fixture sin llamar a proveedores. */
    private function mensaje(SupportTicket $ticket, string $sender, string $body, array $extras = []): SupportMessage
    {
        return SupportMessage::create($extras + ['support_ticket_id' => $ticket->id, 'sender_type' => $sender,
            'kind' => 'text', 'body' => $body, 'delivered_at' => now()]);
    }

    /** El correo contiene el pedido exacto y solo el tramo real de la conversación. */
    public function test_encola_una_vez_el_correo_con_el_encargo_y_la_conversacion(): void
    {
        [$ticket, $origen, $base, $reply] = $this->preparar_pedido();
        $this->postJson($base . '/reply', $reply, $this->headers)->assertOk()
            ->assertJsonPath('ticket.capabilities.feature_autostart', true)
            ->assertJsonPath('operation.status', 'sent');
        $mision = SupportCodexMission::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->mensaje($ticket, 'user', 'Consulta posterior independiente');
        $inicio = ['mission_id' => $mision->id, 'mission_thread_id' => 'funcionalidad-despachada',
            'mission_hash' => $mision->mission_hash, 'origin_message_id' => $origen->id, 'operation_id' => $reply['operation_id']];

        $this->postJson($base . '/mission-started', $inicio, $this->headers)->assertOk()
            ->assertJsonPath('feature_audit.status', 'pending');
        $this->postJson($base . '/mission-started', $inicio, $this->headers)->assertOk()
            ->assertJsonPath('feature_audit.status', 'pending');
        Queue::assertPushed(EnviarAuditoriaDeFuncionalidadDeSoporteJob::class, 1);
        $job = Queue::pushed(EnviarAuditoriaDeFuncionalidadDeSoporteJob::class)->first();
        $job->handle(app(AuditoriaDeFuncionalidadDeSoporteService::class));
        $job->handle(app(AuditoriaDeFuncionalidadDeSoporteService::class));
        $this->postJson($base . '/mission-started', $inicio, $this->headers)->assertOk()
            ->assertJsonPath('feature_audit.status', 'sent');
        Mail::assertSent(ComercioCityMail::class, 1);
        Mail::assertSent(ComercioCityMail::class, function (ComercioCityMail $mail) use ($reply) {
            $texto = implode("\n", $mail->payload->paragraphs);
            $this->assertStringContainsString($reply['mission'], $texto);
            $this->assertStringContainsString('Al facturar elijo el descuento equivocado', $texto);
            $this->assertStringContainsString('¿Necesitás cambiarlo durante la venta?', $texto);
            $this->assertStringContainsString('Sí, confirmo que pueda apagarlo por venta.', $texto);
            $this->assertStringContainsString('Gracias, ya registré la mejora.', $texto);
            $this->assertStringContainsString('Te aviso cuando llegue en una actualización.', $texto);
            $this->assertStringNotContainsString('Consulta independiente anterior', $texto);
            $this->assertStringNotContainsString('Consulta posterior independiente', $texto);
            $this->assertStringNotContainsString('Borrador que no salió', $texto);
            $this->assertStringNotContainsString('Mensaje que el proveedor no entregó', $texto);
            $this->assertStringNotContainsString('secreta123', $texto);
            return $mail->hasTo('lucasgonzalez5500@gmail.com');
        });
    }

    /** Otro origen o una operación que no corresponde no acreditan el inicio automático. */
    public function test_rechaza_origenes_ajenos_u_operaciones_distintas(): void
    {
        [$ticket, $origen, $base, $reply] = $this->preparar_pedido();
        $misma_confirmacion = array_replace($reply, ['origin_message_id' => $reply['expected_message_id']]);
        $this->postJson($base . '/reply', $misma_confirmacion, $this->headers)->assertStatus(422)
            ->assertSee('invalid_feature_origin');
        $this->postJson($base . '/reply', $reply, $this->headers)->assertOk();
        $mision = SupportCodexMission::where('support_ticket_id', $ticket->id)->firstOrFail();

        $this->postJson($base . '/mission-started', ['mission_id' => $mision->id, 'mission_thread_id' => 'tarea-incorrecta',
            'mission_hash' => $mision->mission_hash, 'origin_message_id' => $origen->id,
            'operation_id' => 'otra-operacion'], $this->headers)->assertStatus(409)
            ->assertSee('invalid_feature_dispatch');
        $this->assertNull($mision->fresh()->mission_started_at);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    /** Una falla luego del reclamo puede haber enviado el correo. No se repite aunque la cola lo levante enseguida. */
    public function test_un_reintento_que_encuentra_un_envio_reclamado_deja_estado_incierto(): void
    {
        [$ticket, $origen, $base, $reply] = $this->preparar_pedido();
        $this->postJson($base . '/reply', $reply, $this->headers)->assertOk();
        $mision = SupportCodexMission::where('support_ticket_id', $ticket->id)->firstOrFail();
        $inicio = ['mission_id' => $mision->id, 'mission_thread_id' => 'funcionalidad-aviso-interrumpido',
            'mission_hash' => $mision->mission_hash, 'origin_message_id' => $origen->id, 'operation_id' => $reply['operation_id']];
        $this->postJson($base . '/mission-started', $inicio, $this->headers)->assertOk();
        $auditoria = SupportFeatureDispatchAudit::where('support_codex_mission_id', $mision->id)->firstOrFail();
        $auditoria->update(['status' => 'sending']);

        app(AuditoriaDeFuncionalidadDeSoporteService::class)->enviar((int) $auditoria->id, true);
        $this->postJson($base . '/mission-started', $inicio, $this->headers)->assertOk()
            ->assertJsonPath('feature_audit.status', 'uncertain');
        Queue::assertPushed(EnviarAuditoriaDeFuncionalidadDeSoporteJob::class, 1);
        Mail::assertNothingSent();
    }
}
