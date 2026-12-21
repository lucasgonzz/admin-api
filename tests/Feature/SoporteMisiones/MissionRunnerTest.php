<?php

namespace Tests\Feature\SoporteMisiones;

use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\SupportCodexCase;
use App\Models\SupportCodexMission;
use App\Models\SupportTicket;
use App\Services\SupportCodexSettings;
use App\Services\SupportWhatsappOpenerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Misión soporte-modal-misiones (CA5): `mission-started` guarda quién desarrolla la misión (`mission_runner`).
 *
 * El campo es opcional (un monitor viejo no lo manda), se valida (`claude_code` o `codex`) y se anota sólo en la
 * misión del ticket que quedó vinculada al hilo recibido, sin tocar a las otras misiones del mismo ticket.
 * Todo se crea sobre la base de testing; nada sale a internet.
 */
class MissionRunnerTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave del puente del monitor local para la prueba. */
    const CLAVE = 'clave-runner-de-mision';

    /** Cabeceras del monitor local. */
    private $headers = ['X-Claude-Task-Key' => self::CLAVE, 'Accept' => 'application/json'];

    /**
     * Prepara la clave del puente, Martín encendido y un transporte de WhatsApp que no sale a internet.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.claude_task_ingest.key' => self::CLAVE]);
        AdminSetting::set(SupportCodexSettings::KEY_ENABLED, '1');
        AdminSetting::set(SupportCodexSettings::KEY_ACTIVATED_AT, '2026-10-01 00:00:00');
        $this->app->instance(SupportWhatsappOpenerService::class, new class extends SupportWhatsappOpenerService {
            public function __construct() {}
        });
    }

    /**
     * Ticket abierto con un caso de atención que tiene una misión pendiente (todavía sin hilo).
     *
     * @return array{0: SupportTicket, 1: SupportCodexCase, 2: SupportCodexMission}
     */
    private function ticket(): array
    {
        $client = Client::create(['name' => 'Negocio runner', 'phone' => '+5493410000077', 'is_active' => true]);
        $ticket = SupportTicket::create(['client_id' => $client->id, 'client_user_id' => 0, 'source' => 'whatsapp',
            'status' => 'open', 'whatsapp_phone' => $client->phone, 'opened_at' => now(), 'last_client_message_at' => now()]);
        $case = SupportCodexCase::create(['support_ticket_id' => $ticket->id, 'state' => 'mission_pending',
            'mission' => 'Primera misión del ticket.', 'thread_id' => 'soporte-runner-' . $ticket->id]);

        return [$ticket, $case, SupportCodexMission::where('support_ticket_id', $ticket->id)->firstOrFail()];
    }

    /**
     * Llama a `mission-started` como lo hace el monitor.
     *
     * @param SupportTicket        $ticket
     * @param SupportCodexMission  $mision
     * @param string               $hilo
     * @param array<string, mixed> $extra Campos extra (p. ej. `mission_runner`).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function iniciar(SupportTicket $ticket, SupportCodexMission $mision, string $hilo, array $extra = [])
    {
        return $this->postJson('/api/claude/support-codex/tickets/' . $ticket->id . '/mission-started', $extra + [
            'mission_id' => $mision->id, 'mission_thread_id' => $hilo, 'mission_hash' => $mision->mission_hash,
        ], $this->headers);
    }

    /**
     * CA5: el corredor se guarda sólo en la misión de ese hilo.
     *
     * @return void
     */
    public function test_mission_started_stores_runner_only_for_its_thread(): void
    {
        [$ticket, $case, $primera] = $this->ticket();
        $case->update(['mission' => 'Segunda misión del ticket.', 'mission_thread_id' => null, 'mission_started_at' => null]);
        $segunda = SupportCodexMission::where('support_ticket_id', $ticket->id)->latest('id')->firstOrFail();

        $this->iniciar($ticket, $primera, 'hilo-runner-primera', ['mission_runner' => 'codex'])->assertOk();

        $this->assertSame('codex', $primera->fresh()->mission_runner);
        $this->assertNull($segunda->fresh()->mission_runner);

        $this->iniciar($ticket, $segunda, 'hilo-runner-segunda', ['mission_runner' => 'claude_code'])->assertOk();

        $this->assertSame('claude_code', $segunda->fresh()->mission_runner);
        $this->assertSame('codex', $primera->fresh()->mission_runner);
    }

    /**
     * CA5: sin el campo sigue andando (queda null) y un valor inválido da 422.
     *
     * @return void
     */
    public function test_runner_is_optional_and_validated(): void
    {
        [$ticket, $case, $mision] = $this->ticket();

        $this->iniciar($ticket, $mision, 'hilo-runner-invalido', ['mission_runner' => 'gemini'])->assertStatus(422);
        $this->assertNull($mision->fresh()->mission_runner);
        $this->assertNull($mision->fresh()->mission_thread_id);

        $this->iniciar($ticket, $mision, 'hilo-runner-sin-campo')->assertOk();
        $this->assertNull($mision->fresh()->mission_runner);
        $this->assertSame('hilo-runner-sin-campo', $mision->fresh()->mission_thread_id);
    }
}
