<?php

namespace Tests\Feature\MisionMergeada;

use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\ClientUpgradeMark;
use App\Models\SupportCodexCase;
use App\Models\SupportCodexMission;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Services\SupportCodexSettings;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\PanelAgent\AgentePanelTestHelpers;
use Tests\TestCase;

/**
 * Misión admin-mision-hecha-ticket — una misión de soporte mergeada queda «hecha» en el ticket y deja una
 * marca para recalcarle al cliente la mejora en su próxima actualización.
 *
 * Cubre CA1 a CA6 y CA8 del PLAN. Todos los datos (clientes, tickets, misiones) los crea cada test sobre la
 * base de testing del worktree con `DatabaseTransactions`; los nombres son ficticios.
 */
class MisionMergeadaTest extends TestCase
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
     * CA1 — Mergeada cuenta como hecha en el ticket y no toca nada de la entrega.
     *
     * @return void
     */
    public function test_mergeada_cuenta_como_hecha_sin_tocar_la_entrega(): void
    {
        list($ticket, $mision) = $this->armar_mision();

        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema()])
            ->assertOk()->assertJsonPath('already_merged', false);

        $fresca = $mision->fresh();
        $this->assertTrue(now()->equalTo($fresca->completed_at));
        $this->assertTrue(now()->equalTo($fresca->merged_at));
        $this->assertSame($this->commits_de_sistema(), $fresca->merged_commits);
        $this->assertNull($fresca->installed_at);
        $this->assertNull($fresca->installed_schedule_id);
        $this->assertNull($fresca->delivery_verified_at);
        $this->assertNull($fresca->delivery_verification_evidence);

        $resumen = $ticket->fresh()->load('support_codex_case')->support_attention;
        $this->assertSame(['total' => 1, 'completed' => 1], $resumen['mission_counts']['funcionalidad']);
        $this->assertSame('completed', $fresca->summary()['status']);
        $this->assertSame(now()->toIso8601String(), $fresca->summary()['merged_at']);
    }

    /**
     * CA2 — Marca de sistema, marca de tienda y nada si sólo tocó el admin.
     *
     * @return void
     */
    public function test_crea_la_marca_de_sistema_y_la_de_tienda_y_nada_si_solo_es_admin(): void
    {
        list($ticket, $mision, $cliente) = $this->armar_mision();
        $aviso = ['sistema' => ['title' => 'Título del aviso', 'body' => 'Cuerpo del aviso.']];

        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema(),
            'owner_notice' => $aviso])->assertOk();

        $marcas = ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->get();
        $this->assertCount(1, $marcas);
        $marca = $marcas[0];
        $this->assertSame('mission:' . $mision->id, $marca->external_key);
        $this->assertSame('soporte', $marca->source);
        $this->assertSame('funcionalidad', $marca->kind);
        $this->assertSame('sistema', $marca->target);
        $this->assertSame($this->commits_de_sistema(), $marca->commits);
        $this->assertSame((int) $ticket->id, (int) $marca->support_ticket_id);
        $this->assertSame('Título del aviso', $marca->owner_notice_title);
        $this->assertSame('Cuerpo del aviso.', $marca->owner_notice_body);
        $this->assertTrue((bool) $cliente->fresh()->requires_upgrade);

        // Con commits de tienda además: segunda marca con sufijo.
        list($ticket2, $mision2) = $this->armar_mision();
        $this->mergeada($mision2, ['ticket_id' => $ticket2->id, 'commits' => $this->commits_de_sistema()
            + ['tienda-api' => str_repeat('c', 40)]])->assertOk();
        $claves = ClientUpgradeMark::where('support_codex_mission_id', $mision2->id)->orderBy('id')->pluck('external_key')->all();
        $this->assertSame(['mission:' . $mision2->id, 'mission:' . $mision2->id . ':tienda'], $claves);

        // Sólo admin-api: no hay marca, pero la misión igual queda hecha.
        list($ticket3, $mision3) = $this->armar_mision();
        $this->mergeada($mision3, ['ticket_id' => $ticket3->id, 'commits' => ['admin-api' => str_repeat('d', 40)]])->assertOk();
        $this->assertSame(0, ClientUpgradeMark::where('support_codex_mission_id', $mision3->id)->count());
        $this->assertNotNull($mision3->fresh()->completed_at);
    }

    /**
     * CA3 — Sin texto del pedido, se usa el nombre del ticket y el cuerpo por defecto según el tipo.
     *
     * @return void
     */
    public function test_sin_texto_usa_el_texto_por_defecto_de_funcionalidad_y_de_bug(): void
    {
        list($ticket, $mision) = $this->armar_mision('funcionalidad', 'Pedido de prueba de ventas');
        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema()])->assertOk();
        $marca = ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->firstOrFail();
        $this->assertSame('Pedido de prueba de ventas', $marca->owner_notice_title);
        $this->assertSame(self::CUERPO_FUNCIONALIDAD, $marca->owner_notice_body);
        $this->assertTrue($marca->has_owner_text());

        list($ticket2, $mision2) = $this->armar_mision('bug', 'Falla de prueba al guardar');
        $this->mergeada($mision2, ['ticket_id' => $ticket2->id, 'commits' => $this->commits_de_sistema()])->assertOk();
        $marca2 = ClientUpgradeMark::where('support_codex_mission_id', $mision2->id)->firstOrFail();
        $this->assertSame('Falla de prueba al guardar', $marca2->owner_notice_title);
        $this->assertSame(self::CUERPO_BUG, $marca2->owner_notice_body);
        $this->assertTrue($marca2->has_owner_text());
    }

    /**
     * CA4 — Repetir el mismo pedido es idempotente; otros commits dan conflicto y no cambian nada.
     *
     * @return void
     */
    public function test_repetir_es_idempotente_y_otros_commits_dan_conflicto(): void
    {
        list($ticket, $mision) = $this->armar_mision();
        $cuerpo = ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema()];
        $this->mergeada($mision, $cuerpo)->assertOk()->assertJsonPath('already_merged', false);
        $primera = $mision->fresh();

        Carbon::setTestNow(Carbon::parse('2026-12-18 15:00:00'));
        $this->mergeada($mision, $cuerpo)->assertOk()->assertJsonPath('already_merged', true);
        $this->assertSame(1, ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->count());
        $this->assertTrue($primera->merged_at->equalTo($mision->fresh()->merged_at));
        $this->assertTrue($primera->completed_at->equalTo($mision->fresh()->completed_at));

        $otros = ['empresa-api' => str_repeat('e', 40)];
        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $otros])
            ->assertStatus(409)->assertJsonPath('code', 'mission_merge_conflict');
        $this->assertSame($this->commits_de_sistema(), $mision->fresh()->merged_commits);
        $this->assertSame(1, ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->count());
    }

    /**
     * CA5 — Los rechazos no escriben nada.
     *
     * @return void
     */
    public function test_rechaza_otro_ticket_no_iniciada_sha_invalido_y_destino_sin_commits(): void
    {
        list($ticket, $mision) = $this->armar_mision();
        list($otro_ticket) = $this->armar_mision();
        $commits = $this->commits_de_sistema();

        // Misión de otro ticket: 404.
        $this->mergeada($mision, ['ticket_id' => $otro_ticket->id, 'commits' => $commits])->assertStatus(404);

        // Sha corto: 422.
        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => ['empresa-api' => 'abc123']])->assertStatus(422);

        // Aviso de tienda sin commits de tienda: 422 invalid_notice_target.
        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $commits,
            'owner_notice' => ['tienda' => ['title' => 'T', 'body' => 'B']]])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_notice_target');

        $this->assertNull($mision->fresh()->merged_at);
        $this->assertNull($mision->fresh()->completed_at);
        $this->assertSame(0, ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->count());

        // Misión sin iniciar: 409 mission_not_started.
        $mision->update(['mission_started_at' => null]);
        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $commits])
            ->assertStatus(409)->assertJsonPath('code', 'mission_not_started');
        $this->assertNull($mision->fresh()->merged_at);
        $this->assertSame(0, ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->count());
    }

    /**
     * CA6 — La evidencia posterior convive: una sola marca, y su texto reemplaza al genérico mientras la marca
     * siga abierta y sin aviso; con aviso ya enviado el texto no cambia. `completed_at` no se mueve.
     *
     * @return void
     */
    public function test_la_evidencia_posterior_convive_y_reemplaza_el_texto_si_no_salio(): void
    {
        $evidencia = function (SupportCodexMission $mision) {
            return ['mission_id' => $mision->id, 'mission_thread_id' => $mision->mission_thread_id,
                'mission_hash' => $mision->mission_hash, 'informe' => 'informes/20261218-prueba.md',
                'pruebas' => ['Recorrido de prueba correcto.'],
                'commits' => $this->commits_de_sistema(),
                'bases_verificadas' => ['empresa-api' => str_repeat('f', 40), 'empresa-spa' => str_repeat('f', 40)], 'estado' => 'verificada',
                'owner_notice' => ['sistema' => ['title' => 'Título de la evidencia', 'body' => 'Cuerpo de la evidencia.']]];
        };
        $url = function (SupportTicket $ticket) {
            return '/api/claude/support-codex/tickets/' . $ticket->id . '/mission-fix-evidence';
        };

        // Marca abierta y sin aviso: la evidencia reemplaza el texto genérico.
        list($ticket, $mision) = $this->armar_mision();
        $this->mergeada($mision, ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema()])->assertOk();
        $completada = $mision->fresh()->completed_at;
        // El pedido anterior autenticó al agente en el guard: se lo olvida para que `claude/` entre sólo con su clave.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->setDefaultDriver('web');
        $this->postJson($url($ticket), $evidencia($mision), $this->headers)->assertOk();
        $this->assertSame(1, ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->count());
        $marca = ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->firstOrFail();
        $this->assertSame('mission:' . $mision->id, $marca->external_key);
        $this->assertSame('Título de la evidencia', $marca->owner_notice_title);
        $this->assertSame('Cuerpo de la evidencia.', $marca->owner_notice_body);
        $this->assertTrue($completada->equalTo($mision->fresh()->completed_at));

        // Marca que ya entró a un aviso: el texto no cambia.
        list($ticket2, $mision2) = $this->armar_mision();
        $this->mergeada($mision2, ['ticket_id' => $ticket2->id, 'commits' => $this->commits_de_sistema()])->assertOk();
        $marca2 = ClientUpgradeMark::where('support_codex_mission_id', $mision2->id)->firstOrFail();
        $marca2->update(['owner_notice_id' => 999999]);
        // El pedido anterior autenticó al agente en el guard: se lo olvida para que `claude/` entre sólo con su clave.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->setDefaultDriver('web');
        $this->postJson($url($ticket2), $evidencia($mision2), $this->headers)->assertOk();
        $this->assertSame(1, ClientUpgradeMark::where('support_codex_mission_id', $mision2->id)->count());
        $this->assertSame($marca2->owner_notice_title, $marca2->fresh()->owner_notice_title);
        $this->assertSame(self::CUERPO_FUNCIONALIDAD, $marca2->fresh()->owner_notice_body);
    }

    /**
     * CA8 — Con el token de agente se ejecuta sin pedir confirmación y queda auditado; sin token, 401.
     *
     * @return void
     */
    public function test_agente_ejecuta_sin_codigo_y_queda_auditado(): void
    {
        list($ticket, $mision) = $this->armar_mision();
        $agente = $this->crear_agente();
        $token = $this->token_de($agente);
        $cuerpo = ['ticket_id' => $ticket->id, 'commits' => $this->commits_de_sistema()];

        $this->pedir_como($token, 'POST', '/api/admin/support-missions/' . $mision->id . '/merged', $cuerpo)->assertStatus(200);
        $fila = $this->ultima_auditoria_de($agente);
        $this->assertNotNull($fila);
        $this->assertSame(200, (int) $fila->status_code);

        $this->pedir_como(null, 'POST', '/api/admin/support-missions/' . $mision->id . '/merged', $cuerpo)->assertStatus(401);
    }
}
