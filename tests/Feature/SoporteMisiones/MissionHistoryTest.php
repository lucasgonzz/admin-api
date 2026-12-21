<?php

namespace Tests\Feature\SoporteMisiones;

use App\Models\Admin;
use App\Models\Client;
use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use App\Models\ClientUpgradeMark;
use App\Models\ClientUpgradeNotice;
use App\Models\ClientVersionUpgrade;
use App\Models\EcommerceVersion;
use App\Models\MissionTracking;
use App\Models\SupportCodexMission;
use App\Models\SupportCodexMissionFixEvidence;
use App\Models\SupportCodexScheduledUpgrade;
use App\Models\SupportTicket;
use App\Models\Version;
use App\Services\SupportMissionMergeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Misión soporte-modal-misiones (CA1 a CA4 y CA6 a CA9): `GET admin/support-ticket/{id}/missions`.
 *
 * El endpoint es sólo de lectura y arma, por misión del ticket, qué se hizo, las etapas con su fecha, quién la
 * desarrolló, cuándo y con qué versión llegó a producción del cliente y si el mail de aviso lo informó. Todo se crea
 * sobre la base de testing (con `DatabaseTransactions`) y nada sale a internet: la cola es falsa y no hay GitHub.
 */
class MissionHistoryTest extends TestCase
{
    use DatabaseTransactions;

    /** Zona de la aplicación: las fechas de la base se escriben en ella. */
    const ZONA = 'America/Argentina/Buenos_Aires';

    /** @var int Contador para que cada hash, hilo y cliente de un test sea distinto. */
    private $contador = 0;

    /**
     * La cola es falsa: terminar una actualización dispara jobs y avisos que acá no se prueban.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    // ------------------------------------------------------------------------------------------------------------
    // Andamiaje
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Administrador con sesión de panel.
     *
     * @return Admin
     */
    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Lucas ' . Str::random(4);
        $admin->email = 'lucas+' . Str::random(10) . '@comerciocity.com';
        $admin->password = bcrypt('secret');
        $admin->save();

        return $admin;
    }

    /**
     * Cliente de prueba con casilla.
     *
     * @return Client
     */
    private function cliente(): Client
    {
        $client = new Client();
        $client->name = 'Dueño historial';
        $client->company_name = 'Negocio historial';
        $client->slug = 'cliente-historial-' . Str::random(8);
        $client->api_key = 'clave-api-' . Str::random(6);
        $client->inbound_api_key = 'clave-inbound';
        $client->phone = '3444111222';
        $client->email = 'dueno-historial@ejemplo.test';
        $client->is_active = true;
        $client->save();

        return $client;
    }

    /**
     * Ticket abierto de un cliente nuevo.
     *
     * @return SupportTicket
     */
    private function ticket(): SupportTicket
    {
        $client = $this->cliente();

        return SupportTicket::create([
            'client_id' => $client->id, 'client_user_id' => 0, 'status' => 'open', 'source' => 'whatsapp',
            'whatsapp_phone' => $client->phone, 'opened_at' => now(), 'last_client_message_at' => now(),
        ]);
    }

    /**
     * Misión de soporte del ticket.
     *
     * @param SupportTicket        $ticket
     * @param array<string, mixed> $atributos Pisan los de la misión.
     *
     * @return SupportCodexMission
     */
    private function mision(SupportTicket $ticket, array $atributos = []): SupportCodexMission
    {
        ++$this->contador;
        $texto = $atributos['mission'] ?? 'Encargo original número ' . $this->contador . ' ' . Str::random(6);

        return SupportCodexMission::create($atributos + [
            'support_ticket_id' => $ticket->id, 'mission_type' => 'bug', 'mission' => $texto,
            'mission_hash' => hash('sha256', $texto),
        ]);
    }

    /**
     * Pide el historial de misiones del ticket como administrador.
     *
     * @param SupportTicket $ticket
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function historial(SupportTicket $ticket)
    {
        return $this->actingAs($this->admin(), 'sanctum')->getJson('/api/admin/support-ticket/' . $ticket->id . '/missions');
    }

    /**
     * La misión con ese id dentro de la respuesta.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param int                              $id
     *
     * @return array<string, mixed>
     */
    private function de($respuesta, int $id): array
    {
        foreach ($respuesta->json('missions') as $item) {
            if ((int) $item['id'] === $id) {
                return $item;
            }
        }
        $this->fail('La misión ' . $id . ' no está en la respuesta.');
    }

    /**
     * Afirma que una fecha ISO 8601 es el mismo instante que otra escrita en la zona de la aplicación.
     *
     * @param string      $esperada Fecha local `Y-m-d H:i:s`.
     * @param string|null $real     Fecha de la respuesta.
     * @param string      $mensaje
     *
     * @return void
     */
    private function assertInstante(string $esperada, ?string $real, string $mensaje = ''): void
    {
        $this->assertNotNull($real, $mensaje . ' (llegó null)');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}([+-]\d{2}:\d{2}|Z)$/', $real, 'ISO 8601 con zona');
        $this->assertTrue(Carbon::parse($real)->equalTo(Carbon::parse($esperada, self::ZONA)),
            $mensaje . ' esperaba ' . $esperada . ' y llegó ' . $real);
    }

    /**
     * Versión de empresa publicada (se reutiliza si ya existe).
     *
     * @param string $codigo
     *
     * @return Version
     */
    private function version(string $codigo): Version
    {
        return Version::firstOrCreate(['version' => $codigo], ['title' => 'Versión ' . $codigo, 'status' => 'published', 'published_at' => now()]);
    }

    /**
     * Versión de tienda publicada (se reutiliza si ya existe).
     *
     * @param string $codigo
     *
     * @return EcommerceVersion
     */
    private function version_de_tienda(string $codigo): EcommerceVersion
    {
        return EcommerceVersion::firstOrCreate(['version' => $codigo], ['title' => 'Tienda ' . $codigo, 'status' => 'published', 'published_at' => now()]);
    }

    /**
     * Actualización del sistema del cliente ya terminada. Se crea `pendiente` y se pasa a `terminada` por SQL: así
     * no corren los hooks que avisan al dueño.
     *
     * @param Client $client
     * @param string $version       Versión de destino.
     * @param string $finished_at   Fin real (hora local).
     *
     * @return ClientVersionUpgrade
     */
    private function actualizacion(Client $client, string $version, string $finished_at): ClientVersionUpgrade
    {
        $upgrade = ClientVersionUpgrade::create([
            'client_id' => $client->id, 'from_version_id' => $this->version('4.0.0')->id,
            'to_version_id' => $this->version($version)->id, 'status' => 'pendiente', 'scheduled_date' => now()->toDateString(),
        ]);
        DB::table('client_version_upgrades')->where('id', $upgrade->id)->update(['status' => 'terminada', 'finished_at' => $finished_at]);

        return $upgrade->fresh();
    }

    /**
     * Corrida de actualización de la tienda del cliente, completada.
     *
     * @param Client $client
     * @param string $version     Versión de ecommerce de destino.
     * @param string $finished_at Fin real (hora local).
     *
     * @return ClientEcommerceInstallation
     */
    private function corrida_de_tienda(Client $client, string $version, string $finished_at): ClientEcommerceInstallation
    {
        $dominio = 'tienda-' . Str::lower(Str::random(8)) . '.test';
        $tienda = ClientEcommerce::firstOrCreate(['client_id' => $client->id], [
            'domain' => $dominio, 'spa_url' => 'https://' . $dominio, 'api_url' => 'https://api.' . $dominio,
            'status' => 'active', 'ecommerce_version_id' => $this->version_de_tienda($version)->id,
        ]);

        return ClientEcommerceInstallation::create([
            'client_ecommerce_id' => $tienda->id, 'mode' => 'update', 'status' => 'completada',
            'ecommerce_version_id' => $this->version_de_tienda($version)->id,
            'from_ecommerce_version_id' => $this->version_de_tienda('1.0.0')->id,
            'started_at' => Carbon::parse($finished_at, self::ZONA)->subMinutes(10), 'finished_at' => $finished_at,
        ]);
    }

    /**
     * Marca «requiere actualización» de la misión.
     *
     * @param SupportCodexMission  $mision
     * @param array<string, mixed> $atributos Pisan los de la marca.
     *
     * @return ClientUpgradeMark
     */
    private function marca(SupportCodexMission $mision, array $atributos = []): ClientUpgradeMark
    {
        $ticket = SupportTicket::find($mision->support_ticket_id);
        ++$this->contador;

        return ClientUpgradeMark::create($atributos + [
            'client_id' => $ticket->client_id, 'kind' => $mision->mission_type, 'target' => 'sistema', 'source' => 'soporte',
            'title' => 'Título interno ' . $this->contador, 'support_ticket_id' => $ticket->id,
            'support_codex_mission_id' => $mision->id, 'external_key' => 'mission:' . $mision->id . ':' . $this->contador,
            'commits' => ['empresa-api' => str_repeat('a', 40)], 'merged_at' => '2026-12-20 10:00:00',
            'owner_notice_title' => 'Ya podés cobrar con QR', 'owner_notice_body' => 'Ahora el cobro con QR queda guardado en la venta.',
        ]);
    }

    /**
     * Marca ya resuelta por instalación.
     *
     * @param SupportCodexMission  $mision
     * @param string               $resolved_at Hora local de la resolución.
     * @param string|null          $version     Versión de empresa con la que se resolvió.
     * @param array<string, mixed> $atributos
     *
     * @return ClientUpgradeMark
     */
    private function marca_instalada(SupportCodexMission $mision, string $resolved_at, ?string $version, array $atributos = []): ClientUpgradeMark
    {
        return $this->marca($mision, $atributos + [
            'resolved_at' => $resolved_at, 'resolved_reason' => 'instalada',
            'resolved_version_id' => $version === null ? null : $this->version($version)->id,
        ]);
    }

    /**
     * Aviso al dueño de una actualización del sistema, vinculado a la marca.
     *
     * @param ClientVersionUpgrade $upgrade
     * @param array<string, mixed> $atributos Pisan los del aviso.
     *
     * @return ClientUpgradeNotice
     */
    private function aviso(ClientVersionUpgrade $upgrade, array $atributos = []): ClientUpgradeNotice
    {
        return ClientUpgradeNotice::create($atributos + [
            'client_version_upgrade_id' => $upgrade->id, 'client_id' => $upgrade->client_id,
            'email' => 'dueno-historial@ejemplo.test', 'estado' => ClientUpgradeNotice::ESTADO_ENVIADO,
            'mail_enviado_at' => '2026-12-21 01:30:00',
        ]);
    }

    /**
     * Seguimiento de una misión de soporte tal como lo publica la Gamer.
     *
     * @param SupportTicket        $ticket
     * @param SupportCodexMission  $mision
     * @param array<string, mixed> $atributos Pisan los del seguimiento.
     *
     * @return MissionTracking
     */
    private function seguimiento(SupportTicket $ticket, SupportCodexMission $mision, array $atributos = []): MissionTracking
    {
        $slug = 'soporte-t' . $ticket->id . '-m' . $mision->id;

        return MissionTracking::create($atributos + [
            'mission_key' => 'cc:' . $slug, 'slug' => $slug, 'origen' => 'soporte', 'estado' => 'activa',
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------
    // CA1
    // ------------------------------------------------------------------------------------------------------------

    /**
     * CA1: sin sesión 401, ticket inexistente 404, ticket sin misiones `missions: []` y sólo las del propio ticket.
     *
     * @return void
     */
    public function test_requires_session_and_existing_ticket_and_isolates_tickets(): void
    {
        $ticket = $this->ticket();
        $vacio = $this->ticket();
        $mia = $this->mision($ticket);
        $otra_de_otro = $this->mision($this->ticket(), ['mission' => 'Encargo de un tercero']);

        $this->getJson('/api/admin/support-ticket/' . $ticket->id . '/missions')->assertStatus(401);

        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/support-ticket/999999999/missions')->assertStatus(404);

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/support-ticket/' . $vacio->id . '/missions')
            ->assertOk()->assertExactJson(['ticket_id' => $vacio->id, 'missions' => []]);

        $respuesta = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/support-ticket/' . $ticket->id . '/missions')->assertOk();
        $this->assertSame($ticket->id, $respuesta->json('ticket_id'));
        $this->assertSame([$mia->id], array_column($respuesta->json('missions'), 'id'));
        $this->assertNotContains($otra_de_otro->id, array_column($respuesta->json('missions'), 'id'));
    }

    // ------------------------------------------------------------------------------------------------------------
    // CA2
    // ------------------------------------------------------------------------------------------------------------

    /**
     * CA2: ambos tipos con creación, inicio y fin; el fin es la fecha del merge y, sin cierre, no hay fin.
     *
     * @return void
     */
    public function test_returns_both_types_with_stage_dates(): void
    {
        $ticket = $this->ticket();
        $bug = $this->mision($ticket, [
            'mission_type' => 'bug', 'created_at' => '2026-12-18 09:00:00', 'mission_started_at' => '2026-12-18 09:30:00',
            'merged_at' => '2026-12-18 10:00:00', 'completed_at' => '2026-12-18 12:00:00', 'mission_thread_id' => (string) Str::uuid(),
        ]);
        $funcionalidad = $this->mision($ticket, ['mission_type' => 'funcionalidad', 'created_at' => '2026-12-19 08:00:00']);
        $en_curso = $this->mision($ticket, ['mission_type' => 'bug', 'created_at' => '2026-12-20 08:00:00', 'mission_started_at' => '2026-12-20 08:15:00']);
        $sin_merge = $this->mision($ticket, [
            'mission_type' => 'funcionalidad', 'created_at' => '2026-12-17 08:00:00', 'mission_started_at' => '2026-12-17 08:05:00',
            'completed_at' => '2026-12-17 11:00:00',
        ]);

        $respuesta = $this->historial($ticket)->assertOk();

        $this->assertSame([$sin_merge->id, $en_curso->id, $funcionalidad->id, $bug->id], array_column($respuesta->json('missions'), 'id'),
            'de la más nueva a la más vieja');
        $a = $this->de($respuesta, $bug->id);
        $this->assertSame('bug', $a['mission_type']);
        $this->assertSame('completed', $a['status']);
        $this->assertInstante('2026-12-18 09:00:00', $a['created_at'], 'creación');
        $this->assertInstante('2026-12-18 09:30:00', $a['started_at'], 'inicio');
        $this->assertInstante('2026-12-18 10:00:00', $a['finished_at'], 'fin = merge, no completed_at (12:00)');

        $b = $this->de($respuesta, $funcionalidad->id);
        $this->assertSame('funcionalidad', $b['mission_type']);
        $this->assertSame('pending', $b['status']);
        $this->assertNull($b['started_at']);
        $this->assertNull($b['finished_at']);

        $c = $this->de($respuesta, $en_curso->id);
        $this->assertSame('started', $c['status']);
        $this->assertNull($c['finished_at']);

        $d = $this->de($respuesta, $sin_merge->id);
        $this->assertSame('completed', $d['status']);
        $this->assertInstante('2026-12-17 11:00:00', $d['finished_at'], 'sin merge registrado, fin = completed_at');

        // Privacidad: el identificador del hilo y el hash del encargo no salen en el panel.
        $this->assertArrayNotHasKey('thread_id', $a);
        $this->assertArrayNotHasKey('mission_thread_id', $a);
        $this->assertArrayNotHasKey('mission_hash', $a);
    }

    // ------------------------------------------------------------------------------------------------------------
    // CA3
    // ------------------------------------------------------------------------------------------------------------

    /**
     * CA3: «qué se hizo» sale del informe del seguimiento o del texto para el dueño; nunca del encargo ni del cuerpo
     * por defecto. El encargo original viaja siempre en `request`.
     *
     * @return void
     */
    public function test_done_text_never_uses_the_request_or_default_notice(): void
    {
        $ticket = $this->ticket();

        $terminada = $this->mision($ticket, ['mission' => 'Encargo A: corregir el redondeo']);
        $this->seguimiento($ticket, $terminada, ['estado' => 'terminada', 'ultimo_avance' => 'Se corrigió el redondeo de la factura.']);
        $this->marca($terminada, ['owner_notice_title' => 'Texto del dueño A', 'owner_notice_body' => 'No debería ganarle al informe.']);

        $activa = $this->mision($ticket, ['mission' => 'Encargo B: agregar cobro con QR']);
        $this->seguimiento($ticket, $activa, ['estado' => 'activa', 'ultimo_avance' => 'Avance a medias que no es el informe final.']);
        $this->marca($activa, ['owner_notice_title' => 'Cobro con QR', 'owner_notice_body' => 'Ya podés cobrar con QR desde la venta.']);

        $por_defecto = $this->mision($ticket, ['mission' => 'Encargo C: arreglar el stock']);
        $this->marca($por_defecto, ['owner_notice_title' => 'Stock', 'owner_notice_body' => SupportMissionMergeService::DEFAULT_BODY_BUG]);

        $sin_nada = $this->mision($ticket, ['mission' => 'Encargo D: sin registro']);

        $respuesta = $this->historial($ticket)->assertOk();

        $a = $this->de($respuesta, $terminada->id);
        $this->assertSame('Se corrigió el redondeo de la factura.', $a['done']['text']);
        $this->assertSame('mission_report', $a['done']['source']);
        $this->assertSame('Encargo A: corregir el redondeo', $a['request']);

        $b = $this->de($respuesta, $activa->id);
        $this->assertSame('client_notice', $b['done']['source']);
        $this->assertStringContainsString('Cobro con QR', $b['done']['text']);
        $this->assertStringContainsString('Ya podés cobrar con QR desde la venta.', $b['done']['text']);
        $this->assertStringNotContainsString('Avance a medias', $b['done']['text']);

        $c = $this->de($respuesta, $por_defecto->id);
        $this->assertNull($c['done']['text']);
        $this->assertNull($c['done']['source']);
        $this->assertSame('Encargo C: arreglar el stock', $c['request']);

        $d = $this->de($respuesta, $sin_nada->id);
        $this->assertNull($d['done']['text']);
        $this->assertNull($d['done']['source']);
        $this->assertSame('Encargo D: sin registro', $d['request']);
        $this->assertSame([], $d['tests']);
    }

    /**
     * Las pruebas salen de la evidencia con el mismo ticket, hash e hilo.
     *
     * @return void
     */
    public function test_tests_come_from_the_matching_evidence(): void
    {
        $ticket = $this->ticket();
        $mision = $this->mision($ticket, ['mission_thread_id' => 'hilo-evidencia-' . Str::random(6)]);
        $otra = $this->mision($ticket, ['mission_thread_id' => 'hilo-otro-' . Str::random(6)]);
        SupportCodexMissionFixEvidence::create([
            'support_ticket_id' => $ticket->id, 'mission_thread_id' => $mision->mission_thread_id, 'mission_hash' => $mision->mission_hash,
            'payload_hash' => hash('sha256', 'pruebas-' . $mision->id),
            'payload' => ['pruebas' => ['Recorrido de venta correcto.', 'Regresión sin rojos.'], 'commits' => ['empresa-api' => str_repeat('a', 40)]],
        ]);

        $respuesta = $this->historial($ticket)->assertOk();

        $this->assertSame(['Recorrido de venta correcto.', 'Regresión sin rojos.'], $this->de($respuesta, $mision->id)['tests']);
        $this->assertSame([], $this->de($respuesta, $otra->id)['tests']);
    }

    // ------------------------------------------------------------------------------------------------------------
    // CA4
    // ------------------------------------------------------------------------------------------------------------

    /**
     * CA4: quién la desarrolló. Primero el seguimiento, después la columna y al final la versión del UUID del hilo.
     *
     * @return void
     */
    public function test_runner_precedence(): void
    {
        $ticket = $this->ticket();
        $v7 = '01a214d4-27f8-7622-8a1b-0123456789ab';
        $v4 = '3f1c2d4e-5a6b-4c7d-8e9f-0123456789ab';

        // 1) El seguimiento `codex` gana sobre la columna.
        $a = $this->mision($ticket, ['mission_runner' => 'claude_code', 'mission_thread_id' => $v4]);
        $this->seguimiento($ticket, $a, ['origen' => 'codex']);
        // 1b) El seguimiento `soporte` gana sobre un hilo v7.
        $b = $this->mision($ticket, ['mission_thread_id' => $v7]);
        $this->seguimiento($ticket, $b, ['origen' => 'soporte']);
        // 1c) Los otros orígenes de Claude Code.
        $b2 = $this->mision($ticket);
        $this->seguimiento($ticket, $b2, ['origen' => 'claude-code']);
        $b3 = $this->mision($ticket);
        $this->seguimiento($ticket, $b3, ['origen' => 'openclaw']);
        $b4 = $this->mision($ticket);
        $this->seguimiento($ticket, $b4, ['origen' => 'dots']);
        // 2) Sin seguimiento, la columna.
        $c = $this->mision($ticket, ['mission_runner' => 'codex', 'mission_thread_id' => $v4]);
        // 2b) Un seguimiento `desconocido` no decide: sigue la columna.
        $c2 = $this->mision($ticket, ['mission_runner' => 'codex']);
        $this->seguimiento($ticket, $c2, ['origen' => 'desconocido']);
        // 3) Sin seguimiento ni columna, el UUID del hilo: v7 es de Codex y v4 de Claude Code.
        $d = $this->mision($ticket, ['mission_thread_id' => $v7]);
        $e = $this->mision($ticket, ['mission_thread_id' => $v4]);
        // 4) Un hilo que no es UUID y una misión sin hilo: no se inventa.
        $f = $this->mision($ticket, ['mission_thread_id' => 'hilo-cualquiera']);
        $g = $this->mision($ticket);

        $respuesta = $this->historial($ticket)->assertOk();

        $this->assertSame('codex', $this->de($respuesta, $a->id)['runner']);
        $this->assertSame('claude_code', $this->de($respuesta, $b->id)['runner']);
        $this->assertSame('claude_code', $this->de($respuesta, $b2->id)['runner']);
        $this->assertSame('claude_code', $this->de($respuesta, $b3->id)['runner']);
        $this->assertSame('claude_code', $this->de($respuesta, $b4->id)['runner']);
        $this->assertSame('codex', $this->de($respuesta, $c->id)['runner']);
        $this->assertSame('codex', $this->de($respuesta, $c2->id)['runner']);
        $this->assertSame('codex', $this->de($respuesta, $d->id)['runner']);
        $this->assertSame('claude_code', $this->de($respuesta, $e->id)['runner']);
        $this->assertNull($this->de($respuesta, $f->id)['runner']);
        $this->assertNull($this->de($respuesta, $g->id)['runner']);
    }

    // ------------------------------------------------------------------------------------------------------------
    // CA6
    // ------------------------------------------------------------------------------------------------------------

    /**
     * CA6: la fecha y la versión de producción salen de la actualización terminada, no del refresco de la marca.
     *
     * @return void
     */
    public function test_production_date_and_version_come_from_the_upgrade(): void
    {
        // a) Marca instalada sin aviso: la última actualización a esa versión terminada antes de la resolución.
        $ticket = $this->ticket();
        $client_id = $ticket->client_id;
        $cliente = Client::find($client_id);
        $this->actualizacion($cliente, '4.4.9', '2026-12-21 00:10:00');
        $this->actualizacion($cliente, '4.4.9', '2026-12-21 01:20:00');
        $this->actualizacion($cliente, '4.4.9', '2026-12-21 01:40:00');
        $exacta = $this->mision($ticket, ['mission_type' => 'funcionalidad']);
        $this->marca_instalada($exacta, '2026-12-21 01:27:00', '4.4.9');

        // c) Sin actualización hallada: se usa la fecha de la resolución, marcada como no exacta.
        $sin_actualizacion = $this->mision($ticket);
        $this->marca_instalada($sin_actualizacion, '2026-12-21 01:27:00', '4.6.0');

        $respuesta = $this->historial($ticket)->assertOk();

        $entrega = $this->de($respuesta, $exacta->id)['deliveries'][0];
        $this->assertSame('sistema', $entrega['target']);
        $this->assertSame('installed', $entrega['status']);
        $this->assertSame('4.4.9', $entrega['version']);
        $this->assertTrue($entrega['installed_at_exact']);
        $this->assertInstante('2026-12-21 01:20:00', $entrega['installed_at'], 'producción 01:20 y no 01:27');

        $entrega = $this->de($respuesta, $sin_actualizacion->id)['deliveries'][0];
        $this->assertSame('installed', $entrega['status']);
        $this->assertFalse($entrega['installed_at_exact']);
        $this->assertInstante('2026-12-21 01:27:00', $entrega['installed_at'], 'sin actualización: resolved_at');

        // b) Con aviso vinculado a 4.4.9 y la marca resuelta en 4.5.0, informa 4.4.9.
        $otro = $this->ticket();
        $upgrade = $this->actualizacion(Client::find($otro->client_id), '4.4.9', '2026-12-21 01:20:00');
        $con_aviso = $this->mision($otro, ['mission_type' => 'funcionalidad']);
        $marca = $this->marca_instalada($con_aviso, '2026-12-22 03:00:00', '4.5.0');
        $aviso = $this->aviso($upgrade);
        $marca->update(['owner_notice_id' => $aviso->id]);

        $entrega = $this->de($this->historial($otro)->assertOk(), $con_aviso->id)['deliveries'][0];
        $this->assertSame('4.4.9', $entrega['version'], 'la versión del aviso y no la vigente al refrescar');
        $this->assertTrue($entrega['installed_at_exact']);
        $this->assertInstante('2026-12-21 01:20:00', $entrega['installed_at']);
    }

    // ------------------------------------------------------------------------------------------------------------
    // CA7
    // ------------------------------------------------------------------------------------------------------------

    /**
     * CA7: lo que no está probado como instalado no informa fecha ni versión de producción.
     *
     * @return void
     */
    public function test_delivery_states_without_proven_installation(): void
    {
        $ticket = $this->ticket();

        $manual = $this->mision($ticket);
        $this->marca($manual, ['resolved_at' => '2026-12-21 02:00:00', 'resolved_reason' => 'manual', 'resolution_note' => 'Lo hizo el cliente a mano',
            'resolved_version_id' => $this->version('4.4.9')->id]);
        $descartada = $this->mision($ticket);
        $this->marca($descartada, ['resolved_at' => '2026-12-21 02:00:00', 'resolved_reason' => 'descartada', 'resolution_note' => 'Ya no aplica']);
        $esperando = $this->mision($ticket);
        $this->marca($esperando);
        $pendiente = $this->mision($ticket);
        $this->marca($pendiente, ['available_version_id' => $this->version('4.7.0')->id, 'available_by' => 'tag']);
        $solo_admin = $this->mision($ticket, ['merged_commits' => ['admin-api' => str_repeat('c', 40)], 'completed_at' => '2026-12-20 12:00:00']);
        $sin_terminar = $this->mision($ticket);
        $terminada_sin_marca = $this->mision($ticket, ['merged_commits' => ['empresa-api' => str_repeat('d', 40)], 'completed_at' => '2026-12-20 12:00:00']);

        $respuesta = $this->historial($ticket)->assertOk();

        $e = $this->de($respuesta, $manual->id)['deliveries'][0];
        $this->assertSame('closed_manually', $e['status']);
        $this->assertNull($e['installed_at']);
        $this->assertNull($e['version']);
        $this->assertSame('Lo hizo el cliente a mano', $e['note']);

        $e = $this->de($respuesta, $descartada->id)['deliveries'][0];
        $this->assertSame('discarded', $e['status']);
        $this->assertNull($e['installed_at']);
        $this->assertNull($e['version']);
        $this->assertSame('Ya no aplica', $e['note']);

        $e = $this->de($respuesta, $esperando->id)['deliveries'][0];
        $this->assertSame('waiting_release', $e['status']);
        $this->assertNull($e['installed_at']);

        $e = $this->de($respuesta, $pendiente->id)['deliveries'][0];
        $this->assertSame('pending_install', $e['status']);
        $this->assertSame('4.7.0', $e['available_version']);
        $this->assertNull($e['installed_at']);

        $e = $this->de($respuesta, $solo_admin->id)['deliveries'][0];
        $this->assertSame('not_applicable', $e['status']);
        $this->assertSame('not_applicable', $e['notice']['status']);

        $this->assertSame('not_finished', $this->de($respuesta, $sin_terminar->id)['deliveries'][0]['status']);
        $this->assertSame('unknown', $this->de($respuesta, $terminada_sin_marca->id)['deliveries'][0]['status']);
    }

    /**
     * CA7: una misión instalada por programación informa la versión y el destino de la programación.
     *
     * @return void
     */
    public function test_scheduled_installation(): void
    {
        $ticket = $this->ticket();
        $cliente = Client::find($ticket->client_id);
        $upgrade = $this->actualizacion($cliente, '4.4.9', '2026-12-21 02:15:00');
        $programada = SupportCodexScheduledUpgrade::create([
            'agreement_id' => random_int(1000000, 9000000), 'support_ticket_id' => $ticket->id, 'client_id' => $cliente->id,
            'client_api_id' => 1, 'from_version_id' => $upgrade->from_version_id, 'version_id' => $upgrade->to_version_id,
            'version' => '4.4.9', 'artifacts' => [], 'upgrade_id' => $upgrade->id, 'status' => 'verified', 'target' => 'sistema',
            'starts_at_utc' => '2026-12-21 05:00:00', 'ends_at_utc' => '2026-12-21 06:00:00',
        ]);
        $mision = $this->mision($ticket, ['installed_schedule_id' => $programada->id, 'installed_at' => '2026-12-22 09:00:00', 'completed_at' => '2026-12-20 12:00:00']);

        $e = $this->de($this->historial($ticket)->assertOk(), $mision->id)['deliveries'];

        $this->assertCount(1, $e);
        $this->assertSame('sistema', $e[0]['target']);
        $this->assertSame('installed', $e[0]['status']);
        $this->assertSame('4.4.9', $e[0]['version']);
        $this->assertTrue($e[0]['installed_at_exact']);
        $this->assertInstante('2026-12-21 02:15:00', $e[0]['installed_at'], 'fin de la actualización y no installed_at de la misión');
    }

    // ------------------------------------------------------------------------------------------------------------
    // CA8
    // ------------------------------------------------------------------------------------------------------------

    /**
     * CA8: una misión con marcas de sistema y de tienda devuelve dos entregas, cada una con su fecha, versión y aviso.
     *
     * @return void
     */
    public function test_system_and_store_are_reported_separately(): void
    {
        $ticket = $this->ticket();
        $cliente = Client::find($ticket->client_id);
        $upgrade = $this->actualizacion($cliente, '4.4.9', '2026-12-21 01:20:00');
        $corrida = $this->corrida_de_tienda($cliente, '2.3.1', '2026-12-21 03:05:00');
        $mision = $this->mision($ticket, ['mission_type' => 'funcionalidad']);

        $del_sistema = $this->marca_instalada($mision, '2026-12-21 01:27:00', '4.4.9', ['target' => 'sistema']);
        $del_sistema->update(['owner_notice_id' => $this->aviso($upgrade)->id]);
        $de_tienda = $this->marca($mision, [
            'target' => 'tienda', 'resolved_at' => '2026-12-21 03:10:00', 'resolved_reason' => 'instalada',
            'resolved_ecommerce_version_id' => $this->version_de_tienda('2.3.1')->id,
            'commits' => ['tienda-spa' => str_repeat('b', 40)],
        ]);
        $aviso_tienda = ClientUpgradeNotice::create([
            'client_version_upgrade_id' => null, 'client_ecommerce_installation_id' => $corrida->id, 'client_id' => $cliente->id,
            'email' => 'dueno-historial@ejemplo.test', 'estado' => ClientUpgradeNotice::ESTADO_ENVIADO, 'mail_enviado_at' => '2026-12-21 03:20:00',
        ]);
        $de_tienda->update(['owner_notice_id' => $aviso_tienda->id]);

        $entregas = $this->de($this->historial($ticket)->assertOk(), $mision->id)['deliveries'];

        $this->assertSame(['sistema', 'tienda'], array_column($entregas, 'target'), 'sistema primero');
        $this->assertSame('4.4.9', $entregas[0]['version']);
        $this->assertInstante('2026-12-21 01:20:00', $entregas[0]['installed_at']);
        $this->assertSame('sent', $entregas[0]['notice']['status']);
        $this->assertInstante('2026-12-21 01:30:00', $entregas[0]['notice']['sent_at']);

        $this->assertSame('installed', $entregas[1]['status']);
        $this->assertSame('2.3.1', $entregas[1]['version']);
        $this->assertInstante('2026-12-21 03:05:00', $entregas[1]['installed_at']);
        $this->assertSame('sent', $entregas[1]['notice']['status']);
        $this->assertInstante('2026-12-21 03:20:00', $entregas[1]['notice']['sent_at']);
    }

    // ------------------------------------------------------------------------------------------------------------
    // CA9
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Misión instalada con su aviso en el estado indicado.
     *
     * @param SupportTicket        $ticket
     * @param array<string, mixed> $aviso      Atributos del aviso.
     * @param array<string, mixed> $marca      Atributos de la marca.
     * @param string               $version    Versión de la actualización (una distinta por aviso: el par upgrade-cliente es único).
     *
     * @return SupportCodexMission
     */
    private function mision_con_aviso(SupportTicket $ticket, array $aviso, array $marca, string $version): SupportCodexMission
    {
        $mision = $this->mision($ticket, ['mission_type' => 'funcionalidad']);
        $fila = $this->marca_instalada($mision, '2026-12-21 01:27:00', $version, $marca);
        $upgrade = $this->actualizacion(Client::find($ticket->client_id), $version, '2026-12-21 01:20:00');
        $fila->update(['owner_notice_id' => $this->aviso($upgrade, $aviso)->id]);

        return $mision;
    }

    /**
     * CA9: «enviado» sólo con vínculo, mail enviado y texto; el resto informa el motivo.
     *
     * @return void
     */
    public function test_notice_states(): void
    {
        $ticket = $this->ticket();
        $sin_mail_at = ['mail_enviado_at' => null];

        $enviado = $this->mision_con_aviso($ticket, [], [], '5.0.1');
        $sin_mail = $this->mision_con_aviso($ticket, $sin_mail_at + ['estado' => 'sin_mail', 'email' => null], [], '5.0.2');
        $error = $this->mision_con_aviso($ticket, $sin_mail_at + ['estado' => 'error', 'error' => 'SMTP rechazó la casilla'], [], '5.0.3');
        $omitido = $this->mision_con_aviso($ticket, $sin_mail_at + ['estado' => 'omitido'], [], '5.0.4');
        $pendiente = $this->mision_con_aviso($ticket, $sin_mail_at + ['estado' => 'pendiente'], [], '5.0.5');
        $enviando = $this->mision_con_aviso($ticket, $sin_mail_at + ['estado' => 'enviando'], [], '5.0.6');
        $sin_novedades = $this->mision_con_aviso($ticket, $sin_mail_at + ['estado' => 'sin_novedades'], [], '5.0.7');
        $enviado_sin_fecha = $this->mision_con_aviso($ticket, $sin_mail_at + ['estado' => 'enviado'], [], '5.0.8');
        $sin_texto = $this->mision_con_aviso($ticket, [], ['owner_notice_title' => null, 'owner_notice_body' => null], '5.0.9');

        // Instalada sin vínculo al aviso.
        $sin_vinculo = $this->mision($ticket, ['mission_type' => 'funcionalidad']);
        $this->marca_instalada($sin_vinculo, '2026-12-21 01:27:00', '5.1.0', ['resolution_note' => 'Instalada antes del aviso']);
        // Aviso de OTRO cliente: no prueba nada para éste.
        $ajeno = $this->mision($ticket, ['mission_type' => 'funcionalidad']);
        $fila_ajena = $this->marca_instalada($ajeno, '2026-12-21 01:27:00', '5.1.1');
        $otro_cliente = $this->cliente();
        $fila_ajena->update(['owner_notice_id' => $this->aviso($this->actualizacion($otro_cliente, '5.1.1', '2026-12-21 01:20:00'))->id]);
        // Marca abierta, sin instalar.
        $no_instalada = $this->mision($ticket, ['mission_type' => 'funcionalidad']);
        $this->marca($no_instalada);

        $respuesta = $this->historial($ticket)->assertOk();
        $aviso = function (SupportCodexMission $mision) use ($respuesta) {
            return $this->de($respuesta, $mision->id)['deliveries'][0]['notice'];
        };

        $n = $aviso($enviado);
        $this->assertSame('sent', $n['status']);
        $this->assertSame('dueno-historial@ejemplo.test', $n['email']);
        $this->assertSame('Ya podés cobrar con QR', $n['title']);
        $this->assertSame('Ahora el cobro con QR queda guardado en la venta.', $n['body']);
        $this->assertInstante('2026-12-21 01:30:00', $n['sent_at']);

        $this->assertSame('no_email', $aviso($sin_mail)['status']);
        $n = $aviso($error);
        $this->assertSame('error', $n['status']);
        $this->assertSame('SMTP rechazó la casilla', $n['detail']);
        $this->assertSame('skipped', $aviso($omitido)['status']);
        $this->assertSame('pending', $aviso($pendiente)['status']);
        $this->assertSame('sending', $aviso($enviando)['status']);
        $this->assertSame('no_news', $aviso($sin_novedades)['status']);
        $this->assertSame('error', $aviso($enviado_sin_fecha)['status'], 'enviado sin fecha de mail no es enviado');
        $this->assertNotSame('sent', $aviso($enviado_sin_fecha)['status']);
        $this->assertSame('not_included', $aviso($sin_texto)['status'], 'mail enviado pero sin texto de la novedad');

        $n = $aviso($sin_vinculo);
        $this->assertSame('not_included', $n['status']);
        $this->assertSame('Instalada antes del aviso', $n['detail']);
        $this->assertSame('not_included', $aviso($ajeno)['status']);
        $this->assertSame('not_installed', $aviso($no_instalada)['status']);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Ronda 2: el aviso de una entrega SIN aviso vinculado distingue «no» de «no sé»
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Aviso de la primera entrega de la misión.
     *
     * @param SupportTicket       $ticket
     * @param SupportCodexMission $mision
     *
     * @return array<string, mixed>
     */
    private function aviso_de_la_entrega(SupportTicket $ticket, SupportCodexMission $mision): array
    {
        return $this->de($this->historial($ticket)->assertOk(), $mision->id)['deliveries'][0]['notice'];
    }

    /**
     * Afirma el aviso `unknown`: ningún otro campo trae dato.
     *
     * @param array<string, mixed> $notice
     *
     * @return void
     */
    private function assertAvisoDesconocido(array $notice): void
    {
        $this->assertSame(['status' => 'unknown', 'sent_at' => null, 'email' => null, 'title' => null, 'body' => null, 'detail' => null], $notice);
    }

    /**
     * Ronda 2: lo que todavía no se instaló (espera release, espera instalar, no terminó) es «no se avisó aún».
     *
     * @return void
     */
    public function test_notice_not_installed_when_delivery_is_not_installed_yet(): void
    {
        $ticket = $this->ticket();
        $espera_release = $this->mision($ticket);
        $this->marca($espera_release);
        $espera_instalar = $this->mision($ticket);
        $this->marca($espera_instalar, ['available_version_id' => $this->version('4.7.0')->id, 'available_by' => 'tag']);
        $sin_terminar = $this->mision($ticket);

        $this->assertSame('not_installed', $this->aviso_de_la_entrega($ticket, $espera_release)['status']);
        $this->assertSame('not_installed', $this->aviso_de_la_entrega($ticket, $espera_instalar)['status']);
        $this->assertSame('not_installed', $this->aviso_de_la_entrega($ticket, $sin_terminar)['status']);
    }

    /**
     * Ronda 2: instalada CON marca y sin aviso vinculado es «no lo incluyó», con la nota de resolución.
     *
     * @return void
     */
    public function test_notice_not_included_when_installed_with_mark_and_no_link(): void
    {
        $ticket = $this->ticket();
        $mision = $this->mision($ticket);
        $this->marca_instalada($mision, '2026-12-21 01:27:00', '5.2.0', ['resolution_note' => 'Instalada sin aviso']);

        $notice = $this->aviso_de_la_entrega($ticket, $mision);

        $this->assertSame('not_included', $notice['status']);
        $this->assertSame('Instalada sin aviso', $notice['detail']);
    }

    /**
     * Ronda 2: instalada SIN marca (por installed_at o por programación) no permite saber si se avisó.
     *
     * @return void
     */
    public function test_notice_unknown_when_installed_without_mark(): void
    {
        $ticket = $this->ticket();
        $cliente = Client::find($ticket->client_id);
        $por_fecha = $this->mision($ticket, ['installed_at' => '2026-12-22 09:00:00', 'completed_at' => '2026-12-20 12:00:00']);

        $upgrade = $this->actualizacion($cliente, '5.3.0', '2026-12-21 02:15:00');
        $programada = SupportCodexScheduledUpgrade::create([
            'agreement_id' => random_int(1000000, 9000000), 'support_ticket_id' => $ticket->id, 'client_id' => $cliente->id,
            'client_api_id' => 1, 'from_version_id' => $upgrade->from_version_id, 'version_id' => $upgrade->to_version_id,
            'version' => '5.3.0', 'artifacts' => [], 'upgrade_id' => $upgrade->id, 'status' => 'verified', 'target' => 'sistema',
            'starts_at_utc' => '2026-12-21 05:00:00', 'ends_at_utc' => '2026-12-21 06:00:00',
        ]);
        $por_programacion = $this->mision($ticket, ['installed_schedule_id' => $programada->id, 'completed_at' => '2026-12-20 12:00:00']);

        $this->assertAvisoDesconocido($this->aviso_de_la_entrega($ticket, $por_fecha));
        $this->assertAvisoDesconocido($this->aviso_de_la_entrega($ticket, $por_programacion));
    }

    /**
     * Ronda 2: cerrada a mano y «terminada sin saber qué pasó» son «no sé» si se avisó.
     *
     * @return void
     */
    public function test_notice_unknown_when_closed_manually_or_delivery_unknown(): void
    {
        $ticket = $this->ticket();
        $manual = $this->mision($ticket);
        $this->marca($manual, ['resolved_at' => '2026-12-21 02:00:00', 'resolved_reason' => 'manual', 'resolution_note' => 'Lo hizo el cliente']);
        $desconocida = $this->mision($ticket, ['merged_commits' => ['empresa-api' => str_repeat('d', 40)], 'completed_at' => '2026-12-20 12:00:00']);

        $this->assertAvisoDesconocido($this->aviso_de_la_entrega($ticket, $manual));
        $this->assertAvisoDesconocido($this->aviso_de_la_entrega($ticket, $desconocida));
    }

    /**
     * Ronda 2: descartada y no aplicable no tienen aviso que esperar.
     *
     * @return void
     */
    public function test_notice_not_applicable_when_discarded_or_not_applicable(): void
    {
        $ticket = $this->ticket();
        $descartada = $this->mision($ticket);
        $this->marca($descartada, ['resolved_at' => '2026-12-21 02:00:00', 'resolved_reason' => 'descartada']);
        $solo_admin = $this->mision($ticket, ['merged_commits' => ['admin-api' => str_repeat('c', 40)], 'completed_at' => '2026-12-20 12:00:00']);

        $this->assertSame('not_applicable', $this->aviso_de_la_entrega($ticket, $descartada)['status']);
        $this->assertSame('not_applicable', $this->aviso_de_la_entrega($ticket, $solo_admin)['status']);
    }
}
