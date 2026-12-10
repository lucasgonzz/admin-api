<?php

namespace Tests\Feature\AvisoDeActualizacionTienda;

use App\Mail\ClientVersionUpgradeMail;
use App\Models\ClientEcommerce;
use App\Models\ClientUpgradeNotice;
use App\Models\SupportCodexScheduledUpgrade;
use App\Services\AvisoDeActualizacionService;
use Illuminate\Support\Facades\Mail;

/**
 * CA3 a CA7, CA10 y CA11: qué se le avisa al dueño, qué se resuelve en silencio y qué no se toca.
 */
class AvisoDeTiendaTest extends BaseDelAvisoDeTienda
{
    public function test_avisa_con_el_texto_del_dueno_y_resuelve_la_marca(): void
    {
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $aviso = $this->aviso_de($corrida);
        $this->assertNotNull($aviso);
        $this->assertSame(ClientUpgradeNotice::ESTADO_ENVIADO, $aviso->estado);
        $this->assertNull($aviso->client_version_upgrade_id);
        $this->assertSame('dueno@ejemplo.test', $aviso->email);
        $this->assertNotNull($aviso->mail_enviado_at);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        Mail::assertSent(ClientVersionUpgradeMail::class, function ($mail) {
            if (! $mail->hasTo('dueno@ejemplo.test') || $mail->mailer !== AvisoDeActualizacionService::MAILER) {
                return false;
            }
            $html = $this->html_de($mail);

            return strpos($html, self::TITULO_DEL_DUENO) !== false
                && strpos($html, self::CUERPO_DEL_DUENO) !== false
                && stripos($mail->payload->subject, 'tienda online') !== false;
        });

        $marca->refresh();
        $this->assertSame('resuelta', $marca->estado());
        $this->assertSame('instalada', $marca->resolved_reason);
        $this->assertSame((int) $this->version_de_tienda(self::VERSION_NUEVA)->id, (int) $marca->resolved_ecommerce_version_id);
        $this->assertSame((int) $aviso->id, (int) $marca->owner_notice_id);
        $this->assertFalse((bool) $tienda->client->fresh()->requires_upgrade);
    }

    public function test_el_mail_no_lleva_el_titulo_interno(): void
    {
        $tienda = $this->crear_tienda();
        $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        Mail::assertSent(ClientVersionUpgradeMail::class, function ($mail) {
            return strpos($this->html_de($mail), self::TITULO_INTERNO) === false
                && strpos($mail->payload->subject, self::TITULO_INTERNO) === false
                && stripos($mail->payload->subject, 'sistema') === false;
        });
    }

    public function test_whatsapp_en_ventana_habla_de_la_tienda(): void
    {
        $this->ventana->abierta = true;
        $tienda = $this->crear_tienda();
        $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $this->assertCount(1, $this->whatsapp->textos);
        $this->assertStringContainsString('tienda online', $this->whatsapp->textos[0]['body']);
        $this->assertStringContainsString('dueno@ejemplo.test', $this->whatsapp->textos[0]['body']);
        $this->assertNotNull($this->aviso_de($corrida)->whatsapp_enviado_at);
    }

    public function test_sin_texto_resuelve_en_silencio(): void
    {
        $this->ventana->abierta = true;
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client, ['owner_notice_title' => null, 'owner_notice_body' => null]);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $this->assertSame('resuelta', $marca->fresh()->estado());
        $this->assertNull($marca->fresh()->owner_notice_id);
        $this->assertNull($this->aviso_de($corrida));
        Mail::assertNothingSent();
        $this->assertSame(0, $this->whatsapp->cuantos_envios());
    }

    public function test_si_ya_estaba_en_la_version_anterior_no_avisa(): void
    {
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client, [], [self::VERSION_ANTERIOR, self::VERSION_NUEVA]);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $this->assertSame('resuelta', $marca->fresh()->estado());
        $this->assertNull($this->aviso_de($corrida));
        Mail::assertNothingSent();
    }

    public function test_sin_version_previa_y_despliegue_posterior_al_merge_no_avisa(): void
    {
        $tienda = $this->crear_tienda();
        $marca  = $this->crear_marca($tienda->client, ['merged_at' => now()->subDays(5)]);
        // Un despliegue posterior al merge (vía vieja, sin versión): el arreglo pudo haber llegado ahí.
        $this->crear_corrida($tienda, ['ecommerce_version_id' => null, 'from_ecommerce_version_id' => null,
            'finished_at' => now()->subDays(2)]);
        $corrida = $this->crear_corrida($tienda, ['from_ecommerce_version_id' => null]);

        $this->correr_job($corrida);

        $this->assertSame('resuelta', $marca->fresh()->estado());
        $this->assertNull($this->aviso_de($corrida));
        Mail::assertNothingSent();
    }

    public function test_sin_version_previa_ni_despliegue_posterior_avisa(): void
    {
        $tienda = $this->crear_tienda();
        $this->crear_corrida($tienda, ['ecommerce_version_id' => null, 'from_ecommerce_version_id' => null,
            'finished_at' => now()->subDays(20)]);
        $this->crear_marca($tienda->client, ['merged_at' => now()->subDays(5)]);
        $corrida = $this->crear_corrida($tienda, ['from_ecommerce_version_id' => null]);

        $this->correr_job($corrida);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertSame(ClientUpgradeNotice::ESTADO_ENVIADO, $this->aviso_de($corrida)->estado);
    }

    public function test_una_marca_no_contenida_queda_abierta(): void
    {
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client, [], []);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);

        $this->assertSame('tienda_manual', $marca->fresh()->estado());
        $this->assertNull($this->aviso_de($corrida));
        Mail::assertNothingSent();
        $this->assertTrue((bool) $tienda->client->fresh()->requires_upgrade);
    }

    public function test_dos_corridas_del_job_mandan_un_mail(): void
    {
        $this->ventana->abierta = true;
        $tienda  = $this->crear_tienda();
        $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);

        $this->correr_job($corrida);
        $this->correr_job($corrida);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertSame(1, $this->whatsapp->cuantos_envios());

        app(AvisoDeActualizacionService::class)->reintentar($this->aviso_de($corrida));

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertSame(1, $this->whatsapp->cuantos_envios());
    }

    public function test_la_marca_avisada_no_entra_en_la_corrida_siguiente(): void
    {
        $tienda = $this->crear_tienda();
        $marca  = $this->crear_marca($tienda->client, [], [self::VERSION_NUEVA, '91.0.2']);
        $primera = $this->crear_corrida($tienda);
        $this->correr_job($primera);

        $siguiente_version = $this->version_de_tienda('91.0.2');
        $tienda->update(['ecommerce_version_id' => $siguiente_version->id]);
        $this->version_servida = '91.0.2';
        $segunda = $this->crear_corrida($tienda, ['ecommerce_version_id' => $siguiente_version->id,
            'from_ecommerce_version_id' => $this->version_de_tienda(self::VERSION_NUEVA)->id, 'finished_at' => now()]);
        $this->correr_job($segunda);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        $this->assertNull($this->aviso_de($segunda));
        $this->assertSame((int) $this->aviso_de($primera)->id, (int) $marca->fresh()->owner_notice_id);
    }

    public function test_corrida_reemplazada_no_hace_nada(): void
    {
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client);
        $vieja   = $this->crear_corrida($tienda);
        $this->crear_corrida($tienda, ['status' => 'pendiente', 'finished_at' => null]);

        $this->correr_job($vieja);

        $this->assertNull($this->aviso_de($vieja));
        $this->assertSame('tienda_manual', $marca->fresh()->estado());

        // Y la tienda con otra versión que la de la corrida, tampoco.
        $tienda_b  = $this->crear_tienda();
        $marca_b   = $this->crear_marca($tienda_b->client);
        $corrida_b = $this->crear_corrida($tienda_b);
        $tienda_b->update(['ecommerce_version_id' => $this->version_de_tienda(self::VERSION_ANTERIOR)->id]);

        $this->correr_job($corrida_b);

        $this->assertNull($this->aviso_de($corrida_b));
        $this->assertSame('tienda_manual', $marca_b->fresh()->estado());
        Mail::assertNothingSent();
    }

    public function test_tienda_de_demo_no_avisa(): void
    {
        $de_cliente = $this->crear_tienda();
        $marca = $this->crear_marca($de_cliente->client);
        $demo = ClientEcommerce::create(['demo_id' => \App\Models\Demo::create(['erp_spa_url' => 'demo-aviso.test', 'erp_api_url' => 'https://api-demo-aviso.test', 'ecommerce_spa_url' => 'https://demo-tienda.test', 'ecommerce_api_url' => 'https://api.demo-tienda.test'])->id, 'domain' => 'demo-tienda.test',
            'spa_url' => 'https://demo-tienda.test', 'api_url' => 'https://api.demo-tienda.test', 'status' => 'active',
            'ecommerce_version_id' => $this->version_de_tienda(self::VERSION_NUEVA)->id]);
        $corrida = $this->crear_corrida($demo);

        $this->correr_job($corrida);

        $this->assertNull($this->aviso_de($corrida));
        $this->assertSame('tienda_manual', $marca->fresh()->estado());
        Mail::assertNothingSent();
    }

    public function test_via_vieja_no_avisa(): void
    {
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client);
        $tienda->update(['ecommerce_version_id' => null]);
        $corrida = $this->crear_corrida($tienda, ['ecommerce_version_id' => null]);

        $this->correr_job($corrida);

        $this->assertNull($this->aviso_de($corrida));
        $this->assertSame('tienda_manual', $marca->fresh()->estado());
        Mail::assertNothingSent();
    }

    public function test_corrida_de_soporte_sin_verificar_no_hace_nada(): void
    {
        $tienda  = $this->crear_tienda();
        $marca   = $this->crear_marca($tienda->client);
        $corrida = $this->crear_corrida($tienda);
        $this->programacion_de_soporte($tienda, $corrida, SupportCodexScheduledUpgrade::VERIFICATION_PENDING);

        $this->correr_job($corrida);

        $this->assertNull($this->aviso_de($corrida));
        $this->assertSame('tienda_manual', $marca->fresh()->estado());
        Mail::assertNothingSent();
    }

    public function test_la_marca_del_ticket_programado_no_se_avisa_y_la_mision_queda_instalada(): void
    {
        $tienda  = $this->crear_tienda();
        $corrida = $this->crear_corrida($tienda);
        $datos = $this->programacion_de_soporte($tienda, $corrida, SupportCodexScheduledUpgrade::VERIFIED);
        $del_ticket = $this->crear_marca($tienda->client, [
            'support_ticket_id' => $datos['ticket']->id, 'support_codex_mission_id' => $datos['mission']->id,
            'owner_notice_title' => 'Lo del ticket', 'owner_notice_body' => 'Se comunica por el ticket.',
        ]);
        $otra = $this->crear_marca($tienda->client);

        $this->correr_job($corrida);

        Mail::assertSent(ClientVersionUpgradeMail::class, 1);
        Mail::assertSent(ClientVersionUpgradeMail::class, function ($mail) {
            return array_column($mail->payload->detail_lines, 'label') === [self::TITULO_DEL_DUENO];
        });
        $this->assertSame('resuelta', $del_ticket->fresh()->estado());
        $this->assertNull($del_ticket->fresh()->owner_notice_id);
        $this->assertStringContainsString('se comunica en el ticket', (string) $del_ticket->fresh()->resolution_note);
        $this->assertSame((int) $this->aviso_de($corrida)->id, (int) $otra->fresh()->owner_notice_id);
        $this->assertNotNull($datos['mission']->fresh()->installed_at);
    }
}
