<?php

namespace Tests\Feature\MisionMergeada;

use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\ClientUpgradeMark;
use App\Models\SupportCodexCase;
use App\Models\SupportCodexMission;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\Version;
use App\Services\ClientUpgradeMarkService;
use App\Services\ReleaseArtifactService;
use Illuminate\Support\Str;
use App\Services\SupportCodexSettings;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\PanelAgent\AgentePanelTestHelpers;
use Tests\TestCase;

/**
 * Ronda 2 (hallazgo M1): la fecha real del merge viaja en el pedido y la usan misión y marca.
 *
 * Misión admin-mision-hecha-ticket — una misión de soporte mergeada queda «hecha» en el ticket y deja una
 * marca para recalcarle al cliente la mejora en su próxima actualización.
 *
 * Cubre CA1 a CA6 y CA8 del PLAN. Todos los datos (clientes, tickets, misiones) los crea cada test sobre la
 * base de testing del worktree con `DatabaseTransactions`; los nombres son ficticios.
 */
class MisionMergeadaFechaRealTest extends TestCase
{
    use DatabaseTransactions;
    use AgentePanelTestHelpers;

    /** Texto por defecto que se espera para una funcionalidad (CA3). */
    private const CUERPO_FUNCIONALIDAD = 'Ya está incluida en esta actualización. Si querés que te ayudemos a activarla o a usarla, escribinos por soporte.';

    /** Texto por defecto que se espera para un bug (CA3). */
    private const CUERPO_BUG = 'Ya quedó corregido en esta actualización.';

    /** Cabeceras del circuito `claude/` (sólo para la evidencia posterior de CA6). */
    private $headers = ['X-Claude-Task-Key' => 'mision-mergeada', 'Accept' => 'application/json'];

    /**
     * Fija la hora de prueba y enciende el circuito de soporte, igual que VariasMisionesPorTicketTest.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-18 12:00:00'));
        config(['services.claude_task_ingest.key' => 'mision-mergeada']);
        AdminSetting::set(SupportCodexSettings::KEY_ENABLED, '1');
        AdminSetting::set(SupportCodexSettings::KEY_ACTIVATED_AT, '2026-10-01 00:00:00');
    }

    /**
     * Restablece el reloj para no contaminar otros tests.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Crea cliente, ticket, caso y una misión iniciada (hilo y fecha de inicio cargados).
     *
     * @param  string      $tipo   `funcionalidad` o `bug`.
     * @param  string|null $nombre Nombre del ticket (null = sin nombre).
     * @return array{0: SupportTicket, 1: SupportCodexMission, 2: Client}
     */
    private function armar_mision(string $tipo = 'funcionalidad', ?string $nombre = 'Pedido de prueba de ventas'): array
    {
        $cliente = Client::create(['name' => 'Negocio de prueba', 'phone' => '+5493410000077', 'is_active' => true]);
        $ticket = SupportTicket::create(['client_id' => $cliente->id, 'client_user_id' => 0, 'source' => 'whatsapp',
            'status' => 'open', 'name' => $nombre, 'whatsapp_phone' => $cliente->phone, 'opened_at' => now(),
            'last_client_message_at' => now()]);
        SupportMessage::create(['support_ticket_id' => $ticket->id, 'sender_type' => 'user', 'kind' => 'text',
            'body' => 'Mensaje de prueba.', 'delivered_at' => now()]);
        SupportCodexCase::create(['support_ticket_id' => $ticket->id, 'state' => 'mission_pending',
            'mission' => 'Encargo de prueba ' . $tipo, 'mission_thread_id' => 'hilo-' . $ticket->id,
            'mission_started_at' => now(), 'thread_id' => 'soporte-' . $ticket->id,
            'close_on_mission_start' => $tipo === 'funcionalidad']);
        $mision = SupportCodexMission::where('support_ticket_id', $ticket->id)->firstOrFail();
        $mision->update(['mission_type' => $tipo]);

        return [$ticket, $mision->fresh(), $cliente];
    }

    /**
     * Commits de ejemplo de sistema (empresa-api y empresa-spa).
     *
     * @return array<string, string>
     */
    private function commits_de_sistema(): array
    {
        return ['empresa-api' => str_repeat('a', 40), 'empresa-spa' => str_repeat('b', 40)];
    }

    /**
     * Pedido al endpoint nuevo con el token de un agente real.
     *
     * @param  SupportCodexMission  $mision Misión que se marca.
     * @param  array<string, mixed> $cuerpo Cuerpo JSON.
     * @return \Illuminate\Testing\TestResponse
     */
    private function mergeada(SupportCodexMission $mision, array $cuerpo)
    {
        return $this->pedir_como($this->token_de($this->crear_agente()), 'POST',
            '/api/admin/support-missions/' . $mision->id . '/merged', $cuerpo);
    }

    /**
     * (a) Con `merged_at` de hace 30 días, misión y marca llevan esa fecha y no la de hoy.
     *
     * @return void
     */
    public function test_la_fecha_real_del_merge_se_usa_en_la_mision_y_en_la_marca(): void
    {
        list($ticket, $mision) = $this->armar_mision();
        $fecha = now()->subDays(30)->startOfSecond();

        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema(),
            'merged_at' => $fecha->toIso8601String()])->assertOk();

        $fresca = $mision->fresh();
        $this->assertTrue($fecha->equalTo($fresca->merged_at));
        $this->assertTrue($fecha->equalTo($fresca->completed_at));
        $marca = ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->firstOrFail();
        $this->assertTrue($fecha->equalTo($marca->merged_at));
    }

    /**
     * (b) Una fecha futura (más allá de 5 minutos) se rechaza y no escribe nada.
     *
     * @return void
     */
    public function test_una_fecha_de_merge_futura_da_422(): void
    {
        list($ticket, $mision) = $this->armar_mision();

        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema(),
            'merged_at' => now()->addHour()->toIso8601String()])->assertStatus(422);

        $this->assertNull($mision->fresh()->merged_at);
        $this->assertNull($mision->fresh()->completed_at);
        $this->assertSame(0, ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->count());
    }

    /**
     * (c) Una misión mergeada hace semanas, cuya versión publicada después ya tiene el cliente, queda resuelta
     * por el refresco de marcas (con la fecha de hoy la versión se descartaba por ser anterior al merge).
     *
     * @return void
     */
    public function test_la_marca_vieja_se_resuelve_con_la_version_que_ya_tiene_el_cliente(): void
    {
        list($ticket, $mision, $cliente) = $this->armar_mision();
        $version = Version::create(['uuid' => (string) Str::uuid(), 'version' => '9.9.' . random_int(100, 999),
            'title' => 'Versión de prueba', 'status' => 'published', 'published_at' => now()->subDays(20)]);
        $cliente->update(['current_version_id' => $version->id]);
        $this->app->instance(ReleaseArtifactService::class, new class extends ReleaseArtifactService {
            public function commit_in_tag(string $repo, string $sha, string $version): bool
            {
                return true;
            }
        });

        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema(),
            'merged_at' => now()->subDays(30)->toIso8601String()])->assertOk();
        app(ClientUpgradeMarkService::class)->refresh_client((int) $cliente->id);

        $marca = ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->firstOrFail();
        $this->assertNotNull($marca->resolved_at);
        $this->assertSame('instalada', $marca->resolved_reason);
        $this->assertSame((int) $version->id, (int) $marca->available_version_id);
    }

    /**
     * (M2) Una fecha en UTC con sufijo `Z` (el formato real de misiones_cc) representa el mismo instante en la
     * misión y en la marca: no se guarda la hora UTC como si fuera hora local de la aplicación.
     *
     * @return void
     */
    public function test_una_fecha_utc_con_z_conserva_el_instante(): void
    {
        list($ticket, $mision) = $this->armar_mision();
        $marca_de_tiempo = now()->subDays(30)->timestamp;

        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema(),
            'merged_at' => gmdate('Y-m-d\TH:i:s\Z', $marca_de_tiempo)])->assertOk();

        $fresca = $mision->fresh();
        $this->assertSame($marca_de_tiempo, $fresca->merged_at->timestamp);
        $this->assertSame($marca_de_tiempo, $fresca->completed_at->timestamp);
        $marca = ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->firstOrFail();
        $this->assertSame($marca_de_tiempo, $marca->merged_at->timestamp);
    }
}
