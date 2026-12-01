<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Client;
use App\Models\ClientSupportMemoryEntry;
use App\Models\FollowupTemplate;
use App\Models\ImplementationFollowup;
use App\Models\PruebaWhatsappEnvio;
use App\Services\Prueba\PruebaVpsService;
use App\Services\PruebaPlantillasService;
use App\Services\PruebaWhatsappService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\ImplementacionContratada\BaseDeLaImplementacion;
use Tests\Fakes\PruebaVpsServiceFake;

/**
 * Casos de aceptación de la misión `seguimiento-implementacion-contextual` (CA15), con datos SINTÉTICOS: ni un cliente real
 * ni un mensaje real.
 *
 * Dany (impl 12): prueba gratuita CON acompañamiento, vence el 3/12. Con el plan activo entra al seguimiento contextual, el
 * empujón genérico de la prueba no le escribe encima, la lectura trae todo (incluido cuándo vence la prueba), el envío queda
 * pendiente de entrega hasta que WhatsApp confirma, y la etapa no se da por entregada sin evidencia.
 *
 * Plazoleta (impl 9): el pago inicial lo confirmó Lucas. La lectura lo trae como acuerdo que NO se reconfirma
 * (`no_reconfirmar`) aunque la API no tenga el dato (`implementacion_mitad_pagada_at` nulo), y un mensaje que pide el
 * comprobante se frena con 409 `reconfirma_acuerdo` sin mandar nada; una pregunta que no tiene que ver sale normal.
 *
 * Mismo andamiaje de la prueba gratuita que `SinEmpujonGenericoDuplicadoTest`. Hoy fallan: la ruta del plan no existe y el
 * contexto no trae `lectura`.
 */
class CasosDanyYPlazoletaTest extends BaseDeLaImplementacion
{
    use ArmadoDelSeguimientoContextual;

    /** @var \App\Services\WhatsappSendService El espía de los envíos. */
    private $espia;

    /** @var \App\Services\AdminPushNotificationService El espía del push a Lucas. */
    private $push;

    /**
     * Sin colas ni mails, VPS falso, WhatsApp configurado, soporte de Codex prendido y espías de envío y de push.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        $this->app->instance(PruebaVpsService::class, new PruebaVpsServiceFake());
        $this->crear_config_whatsapp();
        $this->admin(true);
        $this->espia = $this->espiar_sender();
        $this->preparar_el_soporte_del_seguimiento($this->lucas);
        $this->push = $this->espiar_el_push_del_caso();
    }

    /**
     * @return array<string, string>
     */
    protected function cabeceras_de_claude(): array
    {
        return $this->headers_de_claude();
    }

    /**
     * Un seguimiento vencido y reclamado de un cliente activo con implementación manual en la etapa 3.
     *
     * @param Client $client La cliente.
     *
     * @return array{0: ImplementationFollowup, 1: string, 2: array<string, mixed>} Seguimiento, token y contexto.
     */
    private function reclamado_de(Client $client): array
    {
        $implementation = $this->implementacion_sintetica($client, 3, 'manual');
        $followup       = $this->seguimiento_sintetico($client, $implementation);
        $claim          = $this->reclamar_el_seguimiento($followup)->assertOk();

        return [$followup, (string) $claim->json('lease_token'), $claim->json('context')];
    }

    /**
     * Un cliente «Plazoleta» sintético con la decisión de Lucas en su ficha y el pago inicial SIN dato en la API.
     *
     * @param string $telefono El teléfono ficticio.
     *
     * @return Client
     */
    private function plazoleta_sintetica(string $telefono): Client
    {
        $client = $this->crear_cliente($telefono);
        Client::query()->whereKey($client->id)->update(['implementacion_mitad_pagada_at' => null]);

        ClientSupportMemoryEntry::create([
            'client_id' => $client->id, 'categoria' => 'decision', 'texto' => 'Pago inicial confirmado por Lucas (1/12).',
            'status' => 'vigente', 'source' => 'lucas',
        ]);

        return $client->fresh();
    }

    /**
     * CA15 (Dany). Prueba + acompañamiento + plan activo + vence el 3/12: el comando crea el seguimiento; `prueba:empujar` no
     * manda nada; el claim trae la lectura completa con el vencimiento de la prueba; el envío queda
     * `enviado_pendiente_entrega` y `entregado` cuando WhatsApp lo confirma; y avanzar la etapa 3 sin evidencia es 422.
     *
     * @return void
     */
    public function test_dany_prueba_con_acompanamiento(): void
    {
        $this->clavar_el_instante('2026-12-01 11:00:00');

        /* La prueba de Dany: ya recibió la bienvenida y todas las plantillas están aprobadas. */
        $this->plantillas_de_la_prueba(true);
        [$client, $lead] = $this->prueba_con_lead('+5493415550912');
        Client::query()->whereKey($client->id)->update(['trial_ends_at' => Carbon::parse('2026-12-03 10:00:00', self::$ZONA_DEL_CASO)]);
        $client = $client->fresh();
        PruebaWhatsappEnvio::create([
            'client_id' => $client->id, 'lead_id' => $lead->id, 'plantilla' => PruebaPlantillasService::BIENVENIDA, 'hito' => null,
            'estado' => PruebaWhatsappEnvio::ESTADO_ENVIADO, 'dia' => '2026-11-26', 'enviado_at' => Carbon::parse('2026-11-26 11:00', self::$ZONA_DEL_CASO),
        ]);
        /* Sin la guarda, el empujón de la prueba mandaría el paso del primer hito que falta. */
        $this->fakear_http(['*/admin-sync/prueba/estado' => Http::response($this->estado_de_la_instancia(['ingreso', 'importo']), 200)]);
        $implementation = $this->implementacion_sintetica($client, 3, 'acompanamiento');
        $filas_antes    = PruebaWhatsappEnvio::where('client_id', $client->id)->count();

        /* El plan activo lo incorpora al seguimiento contextual. */
        $this->activar_el_plan($implementation)->assertStatus(200);
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $followup = ImplementationFollowup::where('client_id', $client->id)->first();
        $this->assertNotNull($followup, 'El comando no creó el seguimiento de Dany.');
        $this->assertSame(ImplementationFollowup::STATUS_ACTIVO, $followup->status);

        /* El empujón genérico no le escribe encima. */
        $resultado = null;
        foreach (app(PruebaWhatsappService::class)->empujar_a_todos() as $paso) {
            if ((int) $paso['client_id'] === (int) $client->id) {
                $resultado = $paso;
            }
        }
        $this->assertNotNull($resultado);
        $this->assertSame('seguimiento_contextual', $resultado['estado']);
        $this->assertCount(0, $this->espia->plantillas, 'El empujón de la prueba le escribió a Dany.');
        $this->assertSame($filas_antes, PruebaWhatsappEnvio::where('client_id', $client->id)->count());

        /* La lectura completa, con el vencimiento de la prueba. */
        $followup->next_due_at = now()->subHour();
        $followup->save();
        $claim    = $this->reclamar_el_seguimiento($followup)->assertOk();
        $token    = (string) $claim->json('lease_token');
        $lectura  = $claim->json('context.lectura');
        $this->assertIsArray($lectura, 'El claim no trae context.lectura.');
        foreach (['ficha', 'conversacion', 'acuerdos', 'hito', 'ultimo_contacto', 'pausas', 'roles', 'entregas'] as $clave) {
            $this->assertArrayHasKey($clave, $lectura);
        }
        $this->assertNotEmpty($lectura['pausas']['prueba']['vence_at']);

        /* El envío queda pendiente de entrega; WhatsApp lo confirma y pasa a entregado. */
        $envio = $this->mandar_el_seguimiento($followup, $token, 'Hola Dany, ¿cómo venís con la prueba? Cualquier cosa que no te cierre la vemos juntos.')->assertOk();
        $evento = $this->eventos_del_seguimiento($followup, 'enviado')->first();
        $this->assertSame(ContratoDeEntregaRealCompromisos::ENVIADO_PENDIENTE_ENTREGA, $evento->data['entrega'] ?? null);

        $this->informar_entrega((int) $envio->json('message_id'), ContratoDeEntregaRealCompromisos::ENTREGADO);
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertCount(1, $this->eventos_del_seguimiento($followup, 'entregado'));
        $this->assertSame(ContratoDeEntregaRealCompromisos::ENTREGADO, $evento->refresh()->data['entrega'] ?? null);

        /* La etapa 3 no se da por entregada sin evidencia. */
        $sin = $this->avanzar_la_implementacion($implementation, 3);
        $sin->assertStatus(422);
        $this->assertCodigoDeError($sin, 'sin_evidencia');
        $this->assertSame(3, (int) $implementation->refresh()->current_stage);
    }

    /**
     * CA15 (Plazoleta). El pago inicial confirmado por Lucas viaja como acuerdo `no_reconfirmar`; pedir el comprobante se
     * frena con 409 `reconfirma_acuerdo` (0 envíos) y una pregunta sobre el Excel de artículos sale normal.
     *
     * @return void
     */
    public function test_plazoleta_no_reconfirma_el_pago(): void
    {
        $this->clavar_el_instante('2026-12-01 11:00:00');

        /* La lectura trae el acuerdo marcado. */
        $plazoleta = $this->plazoleta_sintetica('+5493415550009');
        [$followup, $token, $contexto] = $this->reclamado_de($plazoleta);

        $this->assertArrayHasKey('lectura', $contexto, 'El claim no trae context.lectura.');
        $pago = null;
        foreach ($contexto['lectura']['acuerdos'] as $acuerdo) {
            if (strpos((string) $acuerdo['texto'], 'Pago inicial confirmado por Lucas') !== false) {
                $pago = $acuerdo;
            }
        }
        $this->assertNotNull($pago, 'El pago confirmado por Lucas no está entre los acuerdos.');
        $this->assertTrue((bool) $pago['no_reconfirmar']);
        $this->assertSame('lucas', $pago['fuente']);

        /* Pedir el comprobante se frena sin mandar nada. */
        $this->mandar_el_seguimiento($followup, $token, 'Hola, ¿me pasás el comprobante de la transferencia así registro el pago?')
            ->assertStatus(409)->assertJson(['error' => 'reconfirma_acuerdo']);
        $this->assertCount(0, $this->espia->plantillas);
        $this->assertCount(0, $this->espia->textos);
        $this->assertCount(0, $this->eventos_del_seguimiento($followup, 'enviado'));

        /* Una pregunta que no toca el pago sale (otro cliente: la reserva del anterior ya se usó). */
        $otra = $this->plazoleta_sintetica('+5493415550010');
        [$otro_seguimiento, $otro_token] = $this->reclamado_de($otra);

        $this->mandar_el_seguimiento($otro_seguimiento, $otro_token, 'Hola, ¿pudiste juntar el Excel de artículos? Si te ayuda, lo armamos juntos.')
            ->assertOk()->assertJsonPath('status', 'sent');
        $this->assertCount(1, $this->espia->plantillas);
    }
}
