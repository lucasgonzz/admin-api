<?php

namespace Tests\Feature\PruebaGratuita;

use App\Mail\ComercioCityMail;
use App\Models\AdminSetting;
use App\Models\FollowupTemplate;
use App\Models\PruebaWhatsappEnvio;
use App\Models\SupportMessage;
use App\Models\TrialInstance;
use App\Models\WhatsappConfig;
use App\Services\Prueba\PruebaDemoSetupService;
use App\Services\Prueba\PruebaCorreoService;
use App\Services\Prueba\PruebaVideoCatalogoService;
use App\Services\Prueba\PruebaVideoSoporteService;
use App\Services\PruebaDelClienteService;
use App\Services\PruebaPlantillasService;
use App\Services\PruebaWhatsappService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class PrimerRecorridoWhatsappTest extends BaseDeLaPrueba
{
    private const URL = 'https://videos.comerciocity.store/landing-prueba/comerciocity-primer-recorrido-v1.mp4';

    private const SOPORTE = 'cc_prueba_primer_recorrido_soporte_v3';

    private const ASISTENTE = 'cc_prueba_primer_recorrido_asistente';

    public function test_soporte_y_asistente_salen_en_orden_por_sus_numeros_una_sola_vez(): void
    {
        Mail::fake();
        WhatsappConfig::query()->where('proposito', WhatsappConfig::PROPOSITO_PRINCIPAL)->update(['is_active' => false]);
        $principal = $this->crear_config_whatsapp();
        $asistente = $this->crear_config_asistente(['display_phone' => '+5493414555555', 'waba_id' => '1234567']);
        $sender = $this->espiar_sender();
        $this->admin();
        $this->plantillas_de_la_prueba(true, [self::SOPORTE]);
        $client = $this->cliente_en_prueba();
        $lead = $this->lead_en_prueba($client);
        $lead->update(['demo_setup_status' => 'exitoso']);
        $this->instancia_con_recorrido($client, $lead);
        $ticket = $this->ticket_del_cliente($client, false);
        $this->fakear_http([
            '*/admin-sync/asistente/disponibilidad' => Http::response(['disponible' => true, 'user_id' => $client->user_id], 200),
            '*/message_templates*' => Http::response(['data' => [['name' => self::ASISTENTE, 'language' => 'es_AR', 'status' => 'APPROVED']]], 200),
        ]);

        $whatsapp = app(PruebaWhatsappService::class);
        $whatsapp->enviar_bienvenida_a($client, $lead);
        $this->assertSame([self::SOPORTE], array_column($sender->plantillas, 'template_name'));
        $this->postear_webhook([
            'event' => 'whatsapp.message.delivered', 'phone_number_id' => $principal->phone_number_id,
            'message' => ['id' => 'wamid.plantilla.1'],
        ])->assertOk();
        $whatsapp->enviar_bienvenida_a($client, $lead);
        $whatsapp->enviar_bienvenida_a($client, $lead);

        $this->assertSame([$principal->phone_number_id, $asistente->phone_number_id], $sender->destinos);
        $this->assertSame([self::SOPORTE, self::ASISTENTE], array_column($sender->plantillas, 'template_name'));
        $this->assertSame('https://ferreteria-test.comerciocity.com', $sender->plantillas[0]['variables'][1]);
        $this->assertSame(self::URL, $sender->plantillas[1]['variables'][1]);
        $this->assertStringContainsString('Ver el primer recorrido', SupportMessage::where('support_ticket_id', $ticket->id)->latest('id')->value('body'));
        // Meta toma la mención de la contraseña como plantilla de autenticación (INCORRECT_CATEGORY, 9/12/2026).
        $this->assertStringNotContainsStringIgnoringCase('contraseña', SupportMessage::where('support_ticket_id', $ticket->id)->latest('id')->value('body'));
        $this->assertStringNotContainsStringIgnoringCase('contraseña', PruebaPlantillasService::cuerpo_de(PruebaPlantillasService::BIENVENIDA_PRIMER_RECORRIDO));
        $this->assertDatabaseHas('prueba_whatsapp_envios', ['client_id' => $client->id, 'plantilla' => self::ASISTENTE, 'estado' => PruebaWhatsappEnvio::ESTADO_ENVIADO]);
        $this->postear_webhook([
            'event' => 'whatsapp.message.read', 'phone_number_id' => $asistente->phone_number_id,
            'message' => ['id' => 'wamid.plantilla.2'],
        ], self::SECRETO_DEL_ASISTENTE)->assertOk();
        $this->assertDatabaseHas('prueba_whatsapp_envios', ['client_id' => $client->id, 'plantilla' => self::ASISTENTE, 'estado' => 'leido']);
        $this->assertSame('reemplazado', app(PruebaVideoSoporteService::class)->entregar_bienvenida($client, $ticket->id)['estado']);
    }

    /**
     * Meta rechazó la v1 como UTILITY sin motivo (9/12/2026): el mismo texto con «contraseña» se aprobó como MARKETING.
     * Las dos plantillas del primer recorrido se crean como MARKETING, la de Soporte con el nombre v2.
     */
    public function test_las_dos_plantillas_del_primer_recorrido_se_crean_como_marketing(): void
    {
        WhatsappConfig::query()->where('proposito', WhatsappConfig::PROPOSITO_PRINCIPAL)->update(['is_active' => false]);
        $this->crear_config_whatsapp()->forceFill(['waba_id' => '7654321'])->save();
        $this->crear_config_asistente(['waba_id' => '1234567']);
        FollowupTemplate::query()->where('template_name', 'like', 'cc_prueba_primer_recorrido%')->delete();
        $this->fakear_http([
            '*/message_templates*' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response(['data' => []], 200);
                }

                return Http::response(['id' => '1' . strlen($request['name']), 'status' => 'PENDING'], 200);
            },
        ]);

        $codigo = \Illuminate\Support\Facades\Artisan::call('prueba:crear-plantillas', ['--primer-recorrido' => true, '--crear' => true]);
        $this->assertSame(0, $codigo, \Illuminate\Support\Facades\Artisan::output());

        $creadas = [];
        Http::assertSent(function ($request) use (&$creadas) {
            if ($request->method() === 'POST' && strpos($request->url(), '/message_templates') !== false) {
                $creadas[$request['name']] = ['category' => $request['category'], 'url' => $request->url()];
            }

            return true;
        });
        $this->assertSame([self::ASISTENTE, self::SOPORTE], $this->ordenadas(array_keys($creadas)));
        $this->assertSame('MARKETING', $creadas[self::SOPORTE]['category']);
        $this->assertStringContainsString('/7654321/', $creadas[self::SOPORTE]['url']);
        $this->assertSame('MARKETING', $creadas[self::ASISTENTE]['category']);
        $this->assertStringContainsString('/1234567/', $creadas[self::ASISTENTE]['url']);

        $fila = FollowupTemplate::query()->where('template_name', self::SOPORTE)->sole();
        $this->assertSame('MARKETING', $fila->meta_category);
        $this->assertFalse((bool) $fila->activa);
    }

    /** @param array<int, string> $nombres */
    private function ordenadas(array $nombres): array
    {
        sort($nombres);

        return $nombres;
    }

    /** Persiste un alta nueva con el mismo dato que llega a la instancia por demo-setup. */
    private function instancia_con_recorrido(\App\Models\Client $client, \App\Models\Lead $lead): void
    {
        TrialInstance::create([
            'nombre' => 'prueba-' . Str::random(8), 'estado' => TrialInstance::ESTADO_ASIGNADA,
            'erp_vps_path' => '/home/prueba/erp', 'ecommerce_vps_path' => '/home/prueba/tienda',
            'client_id' => $client->id, 'lead_id' => $lead->id, 'user_id' => $client->user_id,
            'alias_slug' => 'ferreteria-test',
            'primer_recorrido_url' => self::URL,
        ]);
    }

    public function test_copia_en_el_mismo_hilo_mientras_la_plantilla_de_soporte_esta_pendiente(): void
    {
        $this->crear_config_whatsapp();
        $sender = $this->espiar_sender();
        $this->admin();
        $this->plantillas_de_la_prueba(false, [self::SOPORTE]);
        $client = $this->cliente_en_prueba();
        $lead = $this->lead_en_prueba($client);
        $this->instancia_con_recorrido($client, $lead);
        $ticket = $this->ticket_del_cliente($client, false);
        $whatsapp = app(PruebaWhatsappService::class);
        $whatsapp->enviar_bienvenida_a($client, $lead);
        $whatsapp->enviar_bienvenida_a($client, $lead);
        $this->assertSame([], $sender->plantillas);
        $copia = SupportMessage::where('support_ticket_id', $ticket->id)->whereNotNull('synced_to_client_at')->sole();
        $this->assertStringContainsString('Ver el primer recorrido', $copia->body);
        $this->assertStringContainsString('https://ferreteria-test.comerciocity.com', $copia->body);
        $this->assertStringNotContainsString('.mp4', $copia->body);
    }

    public function test_solo_la_instancia_con_recorrido_recibe_la_url_en_c1(): void
    {
        $client = $this->cliente_en_prueba();
        $lead = $this->lead_en_prueba($client);
        $instancia = new TrialInstance(['alias_slug' => 'ferreteria']);
        $setup = app(PruebaDemoSetupService::class);
        $this->assertArrayNotHasKey('primer_recorrido_url', $setup->armar_payload($instancia, $lead, $client, 'clave')['prueba']);

        $instancia->primer_recorrido_url = self::URL;
        $this->assertSame(self::URL, $setup->armar_payload($instancia, $lead, $client, 'clave')['prueba']['primer_recorrido_url']);
    }

    public function test_el_seguimiento_expone_el_porcentaje_real_solo_si_la_instancia_lo_informa(): void
    {
        $client = $this->cliente_en_prueba();
        $lead = $this->lead_en_prueba($client);
        $datos = $this->estado_de_la_instancia();
        $progreso = ['video_id' => 'comerciocity-primer-recorrido-v1', 'url' => self::URL, 'posicion_ms' => 450000, 'porcentaje_visto' => 12, 'completo' => false];
        $this->fakear_http(['*/admin-sync/prueba/estado' => Http::sequence()->push($datos)->push($datos + ['primer_recorrido' => $progreso])]);

        $pruebas = app(PruebaDelClienteService::class);
        $this->assertNull($pruebas->resumen($client, $lead, true)['primer_recorrido']);
        $this->assertSame($progreso, $pruebas->resumen($client, $lead, true)['primer_recorrido']);
    }

    public function test_el_correo_de_un_paso_no_adjunta_clips_en_el_recorrido_nuevo(): void
    {
        Mail::fake();
        AdminSetting::set(PruebaVideoCatalogoService::key('07'), PruebaVideoCatalogoService::URLS_APROBADAS['07']);
        $client = $this->cliente_en_prueba();
        $client->update(['email' => 'recorrido@test.local']);
        $lead = $this->lead_en_prueba($client);
        $this->instancia_con_recorrido($client, $lead);

        $resultado = app(PruebaCorreoService::class)->enviar_paso($client, $lead, 'compra');
        $this->assertSame('enviado', $resultado['estado']);
        Mail::assertSent(ComercioCityMail::class, function (ComercioCityMail $correo): bool {
            return $correo->payload->links === [];
        });
    }
}
