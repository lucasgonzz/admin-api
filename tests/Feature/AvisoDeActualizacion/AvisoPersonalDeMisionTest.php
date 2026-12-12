<?php

namespace Tests\Feature\AvisoDeActualizacion;

use App\Jobs\ReintentarWhatsappDeActualizacionJob;
use App\Mail\ClientVersionUpgradeMail;
use App\Models\AdminSetting;
use App\Models\ClientUpgradeMark;
use App\Models\ClientUpgradeNotice;
use App\Models\SupportCodexMission;
use App\Models\SupportCodexMissionFixEvidence;
use App\Models\SupportTicket;
use App\Models\WhatsappConfig;
use App\Services\ClientUpgradeMarkService;
use App\Services\ReleaseArtifactService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

class AvisoPersonalDeMisionTest extends BaseDelAviso
{
    private const PLANTILLA = 'asistente_actualizacion_pedido_sistema_template_name';
    private const TITULO = 'Descuentos definidos por cliente';
    private const TEXTO = 'Para activarlo, entrá en Configuración y habilitá Descuentos por cliente.';

    public function test_empresa_avisa_solo_el_pedido_instalado_y_conserva_las_novedades(): void
    {
        Mail::fake();
        Http::fake();
        $this->ventana->abierta = true;
        [$upgrade, $solicitada, $ya_instalada, $ausente, $ajena] = $this->preparar_actualizacion();

        $aviso = $this->servicio()->avisar($upgrade);
        $this->servicio()->reintentar($aviso->fresh());

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        Mail::assertSent(ClientVersionUpgradeMail::class, function (ClientVersionUpgradeMail $mail) {
            $mail->build();
            $contenido = view($mail->view, $mail->buildViewData())->render();
            return strpos($contenido, self::TITULO) !== false
                && strpos($contenido, '11/12/2026') !== false
                && strpos($contenido, 'Configuración') !== false
                && strpos($contenido, 'Novedad general') !== false
                && strpos($contenido, 'Dato interno') === false
                && strpos($contenido, 'No tenés que hacer nada') === false;
        });
        $this->assertSame($aviso->id, $solicitada->fresh()->owner_notice_id);
        $this->assertNull($ya_instalada->fresh()->owner_notice_id);
        $this->assertNull($ausente->fresh()->owner_notice_id);
        $this->assertNull($ajena->fresh()->owner_notice_id);
        $this->assertCount(1, $this->whatsapp->textos);
        $texto = $this->whatsapp->textos[0]['body'];
        $this->assertStringContainsString(self::TITULO, $texto);
        $this->assertStringContainsString(self::TEXTO, $texto);
        $this->assertStringContainsString('11/12/2026', $texto);
        $this->assertStringContainsString('Te mandamos un mail', $texto);
        $this->assertStringNotContainsString('Dato interno', $texto);
    }

    public function test_ventana_cerrada_manda_el_mail_y_reintenta_solo_el_whatsapp_con_plantilla_personalizada(): void
    {
        Mail::fake();
        Http::fake();
        $this->ventana->abierta = false;
        AdminSetting::set(self::PLANTILLA, '');
        [$upgrade] = $this->preparar_actualizacion();

        $aviso = $this->servicio()->avisar($upgrade);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertNull($aviso->whatsapp_message_id);
        $this->assertStringContainsString(self::PLANTILLA, $aviso->error);
        $this->assertSame(0, $this->whatsapp->cuantos_envios());

        AdminSetting::set(self::PLANTILLA, 'plantilla_personalizada_de_prueba');
        $aviso = $this->servicio()->reintentar($aviso->fresh());
        $this->servicio()->reintentar($aviso->fresh());

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertCount(1, $this->whatsapp->plantillas);
        $this->assertSame('plantilla_personalizada_de_prueba', $this->whatsapp->plantillas[0]['template']);
        $this->assertSame('Negocio de prueba', $this->whatsapp->plantillas[0]['variables'][0]);
        $this->assertStringContainsString('11/12/2026', $this->whatsapp->plantillas[0]['variables'][1]);
        $this->assertStringContainsString(self::TEXTO, $this->whatsapp->plantillas[0]['variables'][1]);
        $this->assertSame('wamid.DEPRUEBA', $aviso->whatsapp_message_id);
    }

    public function test_una_caida_de_github_deja_el_aviso_completo_pendiente_para_reintentar(): void
    {
        Mail::fake();
        Http::fake();
        $this->ventana->abierta = true;
        [$upgrade, $solicitada] = $this->preparar_actualizacion();
        $github = app(ReleaseArtifactService::class);
        $github->caido = true;

        $aviso = $this->servicio()->avisar($upgrade);
        $this->assertSame(ClientUpgradeNotice::ESTADO_ERROR, $aviso->estado);
        $this->assertStringContainsString('GitHub caído', $aviso->error);
        $this->assertNull($solicitada->fresh()->owner_notice_id);
        $this->assertSame(0, $this->whatsapp->cuantos_envios());
        Mail::assertNothingSent();

        $github->caido = false;
        $aviso = $this->servicio()->reintentar($aviso);
        $this->assertSame($aviso->id, $solicitada->fresh()->owner_notice_id);
        $this->assertSame(ClientUpgradeNotice::ESTADO_ENVIADO, $aviso->estado);
        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertStringContainsString(self::TEXTO, $this->whatsapp->textos[0]['body']);
    }

    public function test_rechazo_de_ventana_pasa_a_plantilla_y_un_intento_incierto_no_se_reenvia(): void
    {
        Mail::fake();
        Http::fake();
        $this->ventana->abierta = true;
        AdminSetting::set(self::PLANTILLA, 'plantilla_personalizada_de_prueba');
        $this->whatsapp = new class extends WhatsappDeMentira {
            public $error = '131047: Re-engagement message';
            public $codigo = 400;

            public function send_text(string $to, string $body, ?string $context = null, bool $skip_failure_notification = false): ?string
            {
                parent::send_text($to, $body, $context, $skip_failure_notification);
                $this->last_send_error = $this->error;
                $this->last_send_status_code = $this->codigo;

                return null;
            }
        };
        [$upgrade] = $this->preparar_actualizacion();
        $aviso = $this->servicio()->avisar($upgrade);
        $this->assertCount(1, $this->whatsapp->plantillas);
        $this->assertSame('pendiente_entrega', $aviso->whatsapp_delivery_status);

        $this->whatsapp->error = 'Tiempo agotado sin confirmación';
        $this->whatsapp->codigo = 503;
        [$otro_upgrade] = $this->preparar_actualizacion();
        $incierto = $this->servicio()->avisar($otro_upgrade);
        $this->servicio()->reintentar($incierto->fresh());

        $this->assertSame('incierto', $incierto->fresh()->whatsapp_delivery_status);
        $this->assertCount(2, $this->whatsapp->textos);
        $this->assertCount(1, $this->whatsapp->plantillas);
        Mail::assertSent(ClientVersionUpgradeMail::class, 2);
    }

    public function test_recibo_firmado_de_ventana_cerrada_encola_un_solo_reintento_y_registra_entrega_real(): void
    {
        Mail::fake();
        Http::fake();
        $this->ventana->abierta = true;
        AdminSetting::set(self::PLANTILLA, 'plantilla_personalizada_de_prueba');
        WhatsappConfig::create([
            'proposito' => WhatsappConfig::PROPOSITO_PRINCIPAL,
            'kapso_api_key' => 'clave-sintetica', 'phone_number_id' => '1234567890',
            'webhook_secret' => 'secreto-sintetico', 'is_active' => true,
        ]);
        [$upgrade] = $this->preparar_actualizacion();
        $aviso = $this->servicio()->avisar($upgrade);
        $this->assertSame('pendiente_entrega', $aviso->whatsapp_delivery_status);
        $this->assertCount(1, $this->whatsapp->textos);

        $this->recibo('failed', 'wamid.DEPRUEBA', 131047);
        $this->recibo('failed', 'wamid.DEPRUEBA', 131047);
        Queue::assertPushed(ReintentarWhatsappDeActualizacionJob::class, 1);
        $this->assertSame('ventana_cerrada', $aviso->fresh()->whatsapp_delivery_status);
        $this->assertNull($aviso->fresh()->whatsapp_enviado_at);

        $this->whatsapp->respuesta = 'wamid.PLANTILLA';
        (new ReintentarWhatsappDeActualizacionJob($aviso->id))->handle($this->servicio());
        $this->assertCount(1, $this->whatsapp->textos);
        $this->assertCount(1, $this->whatsapp->plantillas);

        $this->recibo('read', 'wamid.PLANTILLA');
        $this->recibo('delivered', 'wamid.PLANTILLA');
        $this->recibo('failed', 'wamid.PLANTILLA', 131047);
        $this->assertSame('leido', $aviso->fresh()->whatsapp_delivery_status);
        $this->assertNull($aviso->fresh()->error);
        Queue::assertPushed(ReintentarWhatsappDeActualizacionJob::class, 1);
        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
    }

    /** Envía un recibo firmado por el proveedor de pruebas al webhook real. */
    private function recibo(string $estado, string $wamid, ?int $error = null): void
    {
        $message = ['id' => $wamid, 'errors' => $error === null ? [] : [['code' => $error]]];
        $body = json_encode(['event' => 'whatsapp.message.' . $estado, 'message' => $message]);
        $this->call('POST', '/api/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_KAPSO_SIGNATURE' => hash_hmac('sha256', $body, 'secreto-sintetico'),
        ], $body)->assertStatus(200);
    }

    /** Crea cuatro marcas reales y finge sólo la consulta de pertenencia al tag de GitHub. */
    private function preparar_actualizacion(): array
    {
        $cliente = $this->crear_cliente(['email' => 'dueno@ejemplo.test']);
        $otro = $this->crear_cliente(['email' => 'otro@ejemplo.test']);
        $version = $this->crear_version();
        $this->crear_novedad($version, 'Novedad general', 'Resumen de la versión.');
        $upgrade = $this->crear_upgrade($cliente, [$version]);
        $origen = $upgrade->from_version->version;
        $github = new class($origen, $version->version) extends ReleaseArtifactService {
            /** Simula una caída de la comprobación sin afirmar que la versión incluya el cambio. */
            public $caido = false;

            public function __construct(string $origen, string $destino)
            {
                $this->origen = $origen;
                $this->destino = $destino;
            }

            public function commit_in_tag(string $repo, string $sha, string $version): bool
            {
                if ($this->caido) {
                    throw new \RuntimeException('GitHub caído (simulado).');
                }
                if ($sha === str_repeat('c', 40)) {
                    return false;
                }
                return $version === $this->destino
                    || ($sha === str_repeat('b', 40) && $version === $this->origen);
            }

            private $origen;
            private $destino;
        };
        $this->app->instance(ReleaseArtifactService::class, $github);
        $solicitada = $this->crear_marca_de_mision($cliente->id, 'funcionalidad', 'a', self::TITULO);
        $ya_instalada = $this->crear_marca_de_mision($cliente->id, 'bug', 'b', 'Ya instalada');
        $ausente = $this->crear_marca_de_mision($cliente->id, 'bug', 'c', 'Faltante');
        $ajena = $this->crear_marca_de_mision($otro->id, 'funcionalidad', 'a', 'De otro cliente');
        // Una marca resuelta sólo por fecha tampoco acredita que su cambio esté en el artefacto.
        $ausente->update(['available_version_id' => $version->id, 'available_by' => 'fecha',
            'resolved_at' => now(), 'resolved_reason' => 'instalada']);
        $upgrade->update(['status' => 'terminada']);

        return [$upgrade->fresh(), $solicitada, $ya_instalada, $ausente, $ajena];
    }

    /** Persiste la evidencia con el mismo contenido público que entrega la misión. */
    private function crear_marca_de_mision(int $cliente_id, string $tipo, string $sha, string $titulo): ClientUpgradeMark
    {
        $ticket = SupportTicket::create([
            'name' => 'Dato interno del ticket', 'client_id' => $cliente_id, 'client_user_id' => 0,
            'status' => 'open', 'source' => 'whatsapp', 'opened_at' => '2026-12-11 15:30:00',
        ]);
        $mission = SupportCodexMission::create([
            'support_ticket_id' => $ticket->id, 'mission_type' => $tipo, 'mission' => 'Dato interno de la misión',
            'mission_hash' => hash('sha256', 'Dato interno de la misión'), 'mission_started_at' => now()->subMinutes(15),
            'mission_thread_id' => 'mision-' . $ticket->id, 'completed_at' => now()->subMinutes(10),
        ]);
        $evidence = new SupportCodexMissionFixEvidence(['payload' => [
            'commits' => ['empresa-spa' => str_repeat($sha, 40)],
            'owner_notice' => ['sistema' => ['title' => $titulo, 'body' => self::TEXTO]],
        ]]);

        return app(ClientUpgradeMarkService::class)->from_mission($mission, $evidence)[0];
    }
}
