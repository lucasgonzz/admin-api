<?php

namespace Tests\Feature\AvisoDeActualizacion;

use App\Mail\ClientVersionUpgradeMail;
use App\Models\ClientUpgradeMark;
use App\Models\SupportCodexCase;
use App\Models\SupportCodexMission;
use App\Models\SupportTicket;
use App\Services\ReleaseArtifactService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\PanelAgent\AgentePanelTestHelpers;

/**
 * Misión admin-mision-hecha-ticket (CA7) — la misión marcada como mergeada se recalca en el aviso de la próxima
 * actualización del cliente, con el texto por defecto y la fecha en que el dueño hizo el pedido.
 */
class AvisoDeMisionMergeadaTest extends BaseDelAviso
{
    use AgentePanelTestHelpers {
        crear_cliente as protected crear_cliente_del_agente;
    }

    /**
     * El cliente del aviso es el de BaseDelAviso (con API y casilla); se resuelve el choque con el helper del agente.
     *
     * @param array<string, mixed> $atributos Atributos del cliente.
     * @return \App\Models\Client
     */
    protected function crear_cliente(array $atributos = []): \App\Models\Client
    {
        return parent::crear_cliente($atributos);
    }

    /**
     * CA7 — Marca creada por «merged» + actualización terminada con los commits en el destino y no en el origen:
     * el mail y el WhatsApp traen título, fecha del pedido y cuerpo por defecto; la segunda actualización no la repite.
     *
     * @return void
     */
    public function test_la_mision_mergeada_se_recalca_en_el_aviso(): void
    {
        Mail::fake();
        Http::fake();
        $this->ventana->abierta = true;

        $cliente = $this->crear_cliente(['email' => 'dueno@ejemplo.test']);
        $ticket = SupportTicket::create(['name' => 'Pedido de prueba de descuentos', 'client_id' => $cliente->id,
            'client_user_id' => 0, 'status' => 'open', 'source' => 'whatsapp', 'opened_at' => '2026-12-11 15:30:00']);
        SupportCodexCase::create(['support_ticket_id' => $ticket->id, 'state' => 'mission_pending',
            'mission' => 'Encargo de prueba', 'mission_thread_id' => 'hilo-' . $ticket->id,
            'mission_started_at' => now()->subHour(), 'thread_id' => 'soporte-' . $ticket->id,
            'close_on_mission_start' => true]);
        $mision = SupportCodexMission::where('support_ticket_id', $ticket->id)->firstOrFail();
        $mision->update(['mission_type' => 'funcionalidad']);

        // La marca nace del endpoint nuevo, con el token de un agente.
        $this->pedir_como($this->token_de($this->crear_agente()), 'POST', '/api/admin/support-missions/' . $mision->id . '/merged',
            ['ticket_id' => $ticket->id, 'commits' => ['empresa-spa' => str_repeat('a', 40)]])->assertOk();
        $marca = ClientUpgradeMark::where('support_codex_mission_id', $mision->id)->firstOrFail();

        // El tag de destino contiene el commit; el de partida no.
        $version = $this->crear_version();
        $this->crear_novedad($version, 'Novedad general', 'Resumen de la versión.');
        $upgrade = $this->crear_upgrade($cliente, [$version]);
        $destino = $version->version;
        $github = new class($destino) extends ReleaseArtifactService {
            private $destino;

            public function __construct(string $destino)
            {
                $this->destino = $destino;
            }

            public function commit_in_tag(string $repo, string $sha, string $version): bool
            {
                return $version === $this->destino;
            }
        };
        $this->app->instance(ReleaseArtifactService::class, $github);
        $upgrade->update(['status' => 'terminada']);

        $aviso = $this->servicio()->avisar($upgrade->fresh());
        $this->servicio()->reintentar($aviso->fresh());

        Mail::assertSent(ClientVersionUpgradeMail::class, function (ClientVersionUpgradeMail $mail) {
            $mail->build();
            $contenido = view($mail->view, $mail->buildViewData())->render();
            return strpos($contenido, 'Pedido de prueba de descuentos') !== false
                && strpos($contenido, 'El 11/12/2026 nos pediste este cambio.') !== false
                && strpos($contenido, 'Ya está incluida en esta actualización.') !== false;
        });
        $this->assertNotEmpty($this->whatsapp->textos);
        $texto = $this->whatsapp->textos[0]['body'];
        $this->assertStringContainsString('Pedido de prueba de descuentos', $texto);
        $this->assertStringContainsString('11/12/2026', $texto);
        $this->assertStringContainsString('Ya está incluida en esta actualización.', $texto);
        $this->assertSame($aviso->id, $marca->fresh()->owner_notice_id);

        // Una segunda actualización no la repite: la marca conserva el primer aviso.
        $otra_version = $this->crear_version();
        $otro_upgrade = $this->crear_upgrade($cliente, [$otra_version]);
        $otro_upgrade->update(['status' => 'terminada']);
        $this->servicio()->avisar($otro_upgrade->fresh());
        $this->assertSame($aviso->id, $marca->fresh()->owner_notice_id);
    }
}
