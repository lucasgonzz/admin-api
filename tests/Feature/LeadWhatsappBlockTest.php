<?php

namespace Tests\Feature;

use App\Events\LeadConversationUpdated;
use App\Events\LeadSuggestionCreated;
use App\Models\Admin;
use App\Models\AdminTask;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\WhatsappConfig;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Aceptación de «Bloquear un número de WhatsApp desde Leads» (misión bloquear-numero-lead), lado admin-api.
 *
 * Pedido de Lucas: poder bloquear desde el admin el número de un lead para que no lleguen más mensajes de
 * esa persona. Lo que se protege acá:
 *
 * 1. El recurso `GET|PUT /api/admin/lead/{id}/whatsapp-block`: estado inicial, bloquear, desbloquear,
 *    idempotencia, teléfono devuelto en E.164 con `+`, sin teléfono utilizable, sesión, perfil «Sólo Leads»
 *    y teléfono desactualizado.
 * 2. El webhook institucional REAL, firmado y por HTTP: de un remitente bloqueado no se persiste ningún
 *    mensaje, no se crea lead ni tarea, no se emite ningún evento, no se encola nada y no se responde.
 *    Las reacciones se descartan igual. El historial anterior se conserva y, al desbloquear, los mensajes
 *    futuros vuelven a entrar.
 * 3. La identidad es el NÚMERO COMPLETO, nunca un sufijo: formatos locales argentinos y E.164 equivalentes
 *    son el mismo número, fichas duplicadas comparten el bloqueo, un número con el mismo sufijo y otro
 *    prefijo sigue entrando y un teléfono internacional explícito conserva su país.
 * 4. El bloqueo vive aparte de la ficha: sobrevive a que la ficha se borre.
 * 5. No se aplica en los números dedicados (asistente): ahí el remitente sigue siendo atendido.
 *
 * Todo corre sin red (`Http::fake()`), con la cola y los eventos falsos, y la prueba del webhook usa la
 * firma HMAC real sobre el body exacto.
 */
class LeadWhatsappBlockTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Secreto del webhook del número institucional con el que se firman los payloads.
     */
    private const SECRETO = 'secreto-de-prueba-del-bloqueo';

    /**
     * Phone Number ID del número institucional (propósito principal).
     */
    private const PHONE_NUMBER_ID = '1234567890';

    /**
     * Secreto del webhook del número dedicado del asistente.
     */
    private const SECRETO_ASISTENTE = 'secreto-del-asistente-del-bloqueo';

    /**
     * Phone Number ID del número dedicado del asistente.
     */
    private const PHONE_NUMBER_ID_ASISTENTE = '9990001112';

    /**
     * Teléfono argentino de las pruebas, canónico (E.164 con `+`).
     */
    private const TELEFONO = '+5493416665544';

    /**
     * Prepara el entorno: sin red, sin cola y con los eventos de lead capturados.
     *
     * Deja una sola config activa, la institucional, en modo normal (no `test_mode`) para que, si algún
     * camino intentara responder, saliera un POST visible en `Http::recorded()`.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Queue::fake();
        Event::fake([LeadConversationUpdated::class, LeadSuggestionCreated::class]);

        WhatsappConfig::query()->update(['is_active' => false]);

        $config                  = new WhatsappConfig();
        $config->proposito       = WhatsappConfig::PROPOSITO_PRINCIPAL;
        $config->kapso_api_key   = 'clave-de-prueba';
        $config->phone_number_id = self::PHONE_NUMBER_ID;
        $config->webhook_secret  = self::SECRETO;
        $config->is_active       = true;
        $config->test_mode       = false;
        $config->save();
    }

    // ------------------------------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un admin. Con `$solo_leads` en true es el perfil restringido «Sólo Leads».
     *
     * @param bool $solo_leads Si el admin tiene el perfil restringido.
     *
     * @return Admin
     */
    private function crear_admin(bool $solo_leads = false): Admin
    {
        return Admin::create([
            'name'       => 'Admin de prueba',
            'email'      => 'bloqueo-' . uniqid() . '@test.local',
            'password'   => bcrypt('secret'),
            'solo_leads' => $solo_leads,
        ]);
    }

    /**
     * Crea un lead con el teléfono tal cual se pasa (el formato lo decide cada prueba).
     *
     * @param string|null $telefono Teléfono guardado en la ficha, o null para una ficha sin teléfono.
     * @param string      $nombre   Nombre de contacto.
     *
     * @return Lead
     */
    private function crear_lead(?string $telefono, string $nombre = 'Contacto de prueba'): Lead
    {
        $lead               = new Lead();
        $lead->uuid         = (string) Str::uuid();
        $lead->contact_name = $nombre;
        $lead->phone        = $telefono;
        $lead->status       = 'contactado';
        $lead->save();

        return $lead;
    }

    /**
     * Mensaje saliente de la conversación, con un wamid conocido para poder reaccionarle.
     *
     * @param Lead   $lead  Lead dueño del hilo.
     * @param string $wamid ID de WhatsApp del mensaje.
     *
     * @return LeadMessage
     */
    private function crear_mensaje(Lead $lead, string $wamid): LeadMessage
    {
        return LeadMessage::create([
            'lead_id'             => $lead->id,
            'sender'              => 'sistema',
            'kind'                => 'text',
            'content'             => 'Mensaje anterior del hilo',
            'status'              => 'enviado',
            'whatsapp_message_id' => $wamid,
            'sent_at'             => now()->subHour(),
        ]);
    }

    /**
     * Pide el estado del bloqueo autenticado como el admin dado.
     *
     * @param Admin $admin Admin autenticado.
     * @param Lead  $lead  Lead de la ficha abierta.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function consultar(Admin $admin, Lead $lead)
    {
        return $this->actingAs($admin, 'sanctum')->getJson('/api/admin/lead/' . $lead->id . '/whatsapp-block');
    }

    /**
     * Bloquea o desbloquea el número autenticado como el admin dado.
     *
     * @param Admin  $admin   Admin autenticado.
     * @param Lead   $lead    Lead de la ficha abierta.
     * @param string $phone   Teléfono que la pantalla tenía cargado (el que devolvió el GET).
     * @param bool   $blocked Estado pedido.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function cambiar(Admin $admin, Lead $lead, string $phone, bool $blocked)
    {
        return $this->actingAs($admin, 'sanctum')->putJson(
            '/api/admin/lead/' . $lead->id . '/whatsapp-block',
            ['phone' => $phone, 'blocked' => $blocked]
        );
    }

    /**
     * Pega al webhook real con el body crudo firmado igual que lo firma Kapso.
     *
     * Se usa `call()` y no `postJson()`: la firma es HMAC sobre el body EXACTO, así que el test controla el
     * string que viaja.
     *
     * @param array<string, mixed> $payload Cuerpo del webhook.
     * @param string               $secreto Secreto con el que se firma (el de la config del número).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function postear_webhook(array $payload, string $secreto = self::SECRETO)
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_X_KAPSO_SIGNATURE' => hash_hmac('sha256', $body, $secreto),
        ], $body);
    }

    /**
     * Payload de mensaje entrante de texto.
     *
     * @param string $desde           Teléfono del remitente tal como lo manda Kapso (sólo dígitos).
     * @param string $wamid           ID del mensaje (idempotencia del webhook).
     * @param string $phone_number_id Número de la empresa que lo recibe.
     *
     * @return array<string, mixed>
     */
    private function payload_entrante(string $desde, string $wamid, string $phone_number_id = self::PHONE_NUMBER_ID): array
    {
        return [
            'event'           => 'whatsapp.message.received',
            'phone_number_id' => $phone_number_id,
            'conversation'    => ['phone_number' => '+' . $desde, 'contact_name' => 'Persona bloqueada'],
            'message'         => [
                'id'        => $wamid,
                'from'      => $desde,
                'type'      => 'text',
                'text'      => ['body' => 'Hola, quiero ver el sistema'],
                'timestamp' => (string) time(),
            ],
        ];
    }

    /**
     * Payload de reacción entrante a un mensaje nuestro.
     *
     * @param string $desde    Teléfono del remitente (sólo dígitos).
     * @param string $objetivo wamid del mensaje al que reacciona.
     * @param string $wamid    ID del evento de reacción.
     * @param string $emoji    Emoji de la reacción.
     *
     * @return array<string, mixed>
     */
    private function payload_de_reaccion(string $desde, string $objetivo, string $wamid, string $emoji = '👍'): array
    {
        return [
            'event'           => 'whatsapp.message.received',
            'phone_number_id' => self::PHONE_NUMBER_ID,
            'conversation'    => ['phone_number' => '+' . $desde],
            'message'         => [
                'id'        => $wamid,
                'from'      => $desde,
                'timestamp' => (string) time(),
                'type'      => 'reaction',
                'reaction'  => ['message_id' => $objetivo, 'emoji' => $emoji],
            ],
        ];
    }

    /**
     * Cantidad de mensajes de lead guardados en toda la base.
     *
     * @return int
     */
    private function total_de_mensajes(): int
    {
        return LeadMessage::query()->count();
    }

    /**
     * Exige que el webhook haya sido un 200 mudo: nada persistido, ningún lead ni tarea nuevos, ningún evento,
     * nada en la cola y ningún envío saliente.
     *
     * @param int $mensajes_antes Mensajes que había antes del webhook.
     * @param int $leads_antes    Leads que había antes del webhook.
     * @param int $tareas_antes   Tareas del admin que había antes del webhook.
     *
     * @return void
     */
    private function exigir_silencio(int $mensajes_antes, int $leads_antes, int $tareas_antes): void
    {
        $this->assertSame($mensajes_antes, $this->total_de_mensajes(), 'No se tenía que guardar ningún mensaje.');
        $this->assertSame($leads_antes, Lead::query()->count(), 'No se tenía que crear ningún lead.');
        $this->assertSame($tareas_antes, AdminTask::query()->count(), 'No se tenía que generar ninguna tarea.');

        Event::assertNotDispatched(LeadConversationUpdated::class);
        Event::assertNotDispatched(LeadSuggestionCreated::class);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------------------------------
    // 1. Endpoint GET / PUT
    // ------------------------------------------------------------------------------------------

    /**
     * El estado inicial es «no bloqueado» y el teléfono vuelve canónico en E.164 con `+`, venga como venga
     * guardado en la ficha.
     *
     * @return void
     */
    public function test_el_estado_inicial_devuelve_el_telefono_canonico_y_sin_bloqueo()
    {
        $admin = $this->crear_admin();

        foreach (['3416665544', '03416665544', '5493416665544', '+54 9 341 666-5544'] as $guardado) {
            $lead = $this->crear_lead($guardado);

            $this->consultar($admin, $lead)
                ->assertStatus(200)
                ->assertExactJson(['phone' => self::TELEFONO, 'blocked' => false]);
        }
    }

    /**
     * Bloquear, recargar y desbloquear: el estado persiste entre pedidos y la respuesta del PUT tiene la
     * misma forma que la del GET.
     *
     * @return void
     */
    public function test_bloquear_persiste_y_desbloquear_lo_revierte()
    {
        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('3416665544');

        $this->cambiar($admin, $lead, self::TELEFONO, true)
            ->assertStatus(200)
            ->assertExactJson(['phone' => self::TELEFONO, 'blocked' => true]);

        // «Recarga»: un GET nuevo ve el bloqueo.
        $this->consultar($admin, $lead)
            ->assertStatus(200)
            ->assertExactJson(['phone' => self::TELEFONO, 'blocked' => true]);

        $this->cambiar($admin, $lead, self::TELEFONO, false)
            ->assertStatus(200)
            ->assertExactJson(['phone' => self::TELEFONO, 'blocked' => false]);

        $this->consultar($admin, $lead)
            ->assertStatus(200)
            ->assertExactJson(['phone' => self::TELEFONO, 'blocked' => false]);
    }

    /**
     * Repetir el mismo PUT es idempotente: ni error ni duplicados, y el estado sigue siendo el pedido.
     *
     * @return void
     */
    public function test_repetir_el_mismo_put_es_idempotente()
    {
        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('3416665544');

        foreach ([1, 2, 3] as $vuelta) {
            $this->cambiar($admin, $lead, self::TELEFONO, true)
                ->assertStatus(200)
                ->assertExactJson(['phone' => self::TELEFONO, 'blocked' => true]);
        }

        // Un solo desbloqueo alcanza: si las repeticiones hubieran dejado filas duplicadas, seguiría bloqueado.
        $this->cambiar($admin, $lead, self::TELEFONO, false)->assertStatus(200);
        $this->cambiar($admin, $lead, self::TELEFONO, false)
            ->assertStatus(200)
            ->assertExactJson(['phone' => self::TELEFONO, 'blocked' => false]);

        $this->consultar($admin, $lead)->assertExactJson(['phone' => self::TELEFONO, 'blocked' => false]);
    }

    /**
     * Sin un teléfono utilizable no hay nada que bloquear: el GET lo dice con `phone: null` y el PUT no
     * crea un bloqueo de un número vacío.
     *
     * @return void
     */
    public function test_sin_telefono_utilizable_el_get_devuelve_null_y_el_put_no_bloquea()
    {
        $admin = $this->crear_admin();

        foreach ([null, '', '   ', 'sin numero'] as $guardado) {
            $lead = $this->crear_lead($guardado);

            $this->consultar($admin, $lead)
                ->assertStatus(200)
                ->assertExactJson(['phone' => null, 'blocked' => false]);

            $respuesta = $this->cambiar($admin, $lead, '', true);
            $this->assertContains($respuesta->getStatusCode(), [409, 422], 'Un PUT sin teléfono utilizable se rechaza.');

            $this->consultar($admin, $lead)->assertExactJson(['phone' => null, 'blocked' => false]);
        }
    }

    /**
     * Un lead inexistente es 404 en las dos operaciones.
     *
     * @return void
     */
    public function test_un_lead_inexistente_es_404()
    {
        $admin = $this->crear_admin();

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/lead/999999999/whatsapp-block')->assertStatus(404);
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/admin/lead/999999999/whatsapp-block', ['phone' => self::TELEFONO, 'blocked' => true])
            ->assertStatus(404);
    }

    /**
     * Sin sesión, ni GET ni PUT: 401, y el PUT no cambia nada.
     *
     * @return void
     */
    public function test_sin_sesion_get_y_put_responden_401_y_no_cambian_nada()
    {
        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('3416665544');

        $this->getJson('/api/admin/lead/' . $lead->id . '/whatsapp-block')->assertStatus(401);
        $this->putJson('/api/admin/lead/' . $lead->id . '/whatsapp-block', ['phone' => self::TELEFONO, 'blocked' => true])
            ->assertStatus(401);

        $this->consultar($admin, $lead)->assertExactJson(['phone' => self::TELEFONO, 'blocked' => false]);
    }

    /**
     * El perfil «Sólo Leads» no puede bloquear: 403 con el código de la política existente y el estado no
     * cambia. El admin con acceso completo sí puede.
     *
     * @return void
     */
    public function test_el_perfil_solo_leads_no_puede_bloquear()
    {
        $restringido = $this->crear_admin(true);
        $completo    = $this->crear_admin(false);
        $lead        = $this->crear_lead('3416665544');

        $this->cambiar($restringido, $lead, self::TELEFONO, true)
            ->assertStatus(403)
            ->assertJsonPath('code', 'solo_leads');

        $this->consultar($completo, $lead)->assertExactJson(['phone' => self::TELEFONO, 'blocked' => false]);

        $this->cambiar($completo, $lead, self::TELEFONO, true)->assertStatus(200);
        $this->consultar($completo, $lead)->assertExactJson(['phone' => self::TELEFONO, 'blocked' => true]);
    }

    /**
     * Un PUT con un teléfono distinto del guardado (el lead cambió desde que se abrió el chat) se rechaza y
     * no bloquea ni el número que mandó la pantalla ni el actual.
     *
     * @return void
     */
    public function test_un_telefono_desactualizado_se_rechaza_sin_bloquear_nada()
    {
        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('3416665544');

        $viejo     = '+5493515550000';
        $respuesta = $this->cambiar($admin, $lead, $viejo, true);

        $this->assertContains($respuesta->getStatusCode(), [409, 422], 'El teléfono desactualizado se rechaza.');

        // Ni el número de la ficha ni el que mandó la pantalla quedaron bloqueados.
        $this->consultar($admin, $lead)->assertExactJson(['phone' => self::TELEFONO, 'blocked' => false]);

        $mensajes_antes = $this->total_de_mensajes();
        $this->postear_webhook($this->payload_entrante('5493515550000', 'wamid.DESACT1'))->assertStatus(200);
        $this->assertGreaterThan($mensajes_antes, $this->total_de_mensajes(), 'El número viejo no quedó bloqueado.');
    }

    /**
     * El formato local de la pantalla equivale al canónico: un PUT con el teléfono escrito en local se
     * acepta, porque es el mismo número completo.
     *
     * @return void
     */
    public function test_el_put_acepta_el_mismo_numero_en_formato_local()
    {
        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('+5493416665544');

        $this->cambiar($admin, $lead, '03416665544', true)
            ->assertStatus(200)
            ->assertExactJson(['phone' => self::TELEFONO, 'blocked' => true]);
    }

    // ------------------------------------------------------------------------------------------
    // 2. Webhook institucional
    // ------------------------------------------------------------------------------------------

    /**
     * Recorrido completo: se bloquea, el mensaje del remitente se descarta en silencio (el historial anterior
     * queda intacto), se desbloquea y el mensaje futuro vuelve a entrar.
     *
     * @return void
     */
    public function test_el_mensaje_de_un_numero_bloqueado_se_descarta_y_al_desbloquear_vuelve_a_entrar()
    {
        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('5493416665544');
        $this->crear_mensaje($lead, 'wamid.ANTERIOR1');

        $this->cambiar($admin, $lead, self::TELEFONO, true)->assertStatus(200);

        $historial_antes = LeadMessage::query()->where('lead_id', $lead->id)->count();
        $mensajes_antes  = $this->total_de_mensajes();
        $leads_antes     = Lead::query()->count();
        $tareas_antes    = AdminTask::query()->count();

        $this->postear_webhook($this->payload_entrante('5493416665544', 'wamid.BLOQ1'))
            ->assertStatus(200);

        $this->exigir_silencio($mensajes_antes, $leads_antes, $tareas_antes);
        $this->assertSame(
            $historial_antes,
            LeadMessage::query()->where('lead_id', $lead->id)->count(),
            'El historial anterior se conserva y no suma el mensaje bloqueado.'
        );
        $this->assertNull(LeadMessage::query()->where('whatsapp_message_id', 'wamid.BLOQ1')->first());

        // Desbloquear: los mensajes futuros entran como siempre.
        $this->cambiar($admin, $lead, self::TELEFONO, false)->assertStatus(200);

        $this->postear_webhook($this->payload_entrante('5493416665544', 'wamid.LIBRE1'))
            ->assertStatus(200);

        $entrante = LeadMessage::query()->where('whatsapp_message_id', 'wamid.LIBRE1')->first();
        $this->assertNotNull($entrante, 'Desbloqueado, el mensaje nuevo tenía que guardarse.');
        $this->assertSame((int) $lead->id, (int) $entrante->lead_id);
        $this->assertSame(
            $historial_antes + 1,
            LeadMessage::query()->where('lead_id', $lead->id)->count(),
            'El historial anterior sigue ahí y suma sólo el mensaje nuevo.'
        );
    }

    /**
     * Un remitente bloqueado que NO tiene ficha (el bloqueo sobrevivió a que se borrara) tampoco crea un
     * lead nuevo: el bloqueo es del número, no de la ficha.
     *
     * @return void
     */
    public function test_el_bloqueo_sobrevive_a_que_se_borre_la_ficha()
    {
        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('5493416665544');

        $this->cambiar($admin, $lead, self::TELEFONO, true)->assertStatus(200);
        $lead->delete();

        $mensajes_antes = $this->total_de_mensajes();
        $leads_antes    = Lead::query()->count();
        $tareas_antes   = AdminTask::query()->count();

        $this->postear_webhook($this->payload_entrante('5493416665544', 'wamid.SINFICHA1'))->assertStatus(200);

        $this->exigir_silencio($mensajes_antes, $leads_antes, $tareas_antes);
    }

    /**
     * La reacción de un remitente bloqueado se descarta: el mensaje al que reaccionó no cambia y no se emite
     * nada. Desbloqueado, la misma reacción se aplica.
     *
     * @return void
     */
    public function test_la_reaccion_de_un_numero_bloqueado_se_descarta()
    {
        $admin   = $this->crear_admin();
        $lead    = $this->crear_lead('5493416665544');
        $mensaje = $this->crear_mensaje($lead, 'wamid.SALIENTE1');

        $this->cambiar($admin, $lead, self::TELEFONO, true)->assertStatus(200);

        $mensajes_antes = $this->total_de_mensajes();
        $leads_antes    = Lead::query()->count();
        $tareas_antes   = AdminTask::query()->count();

        $this->postear_webhook($this->payload_de_reaccion('5493416665544', 'wamid.SALIENTE1', 'wamid.REACBLOQ1'))
            ->assertStatus(200);

        $this->exigir_silencio($mensajes_antes, $leads_antes, $tareas_antes);
        $this->assertNull($mensaje->fresh()->lead_reaction_emoji, 'La reacción bloqueada no se aplica.');
        $this->assertNull($mensaje->fresh()->lead_reaction_whatsapp_message_id);

        // Desbloqueado, la reacción vuelve a aplicarse como siempre.
        $this->cambiar($admin, $lead, self::TELEFONO, false)->assertStatus(200);

        $this->postear_webhook($this->payload_de_reaccion('5493416665544', 'wamid.SALIENTE1', 'wamid.REACLIBRE1'))
            ->assertStatus(200);

        $this->assertSame('👍', (string) $mensaje->fresh()->lead_reaction_emoji);
    }

    /**
     * El bloqueo no aplica en los números dedicados: por el número del asistente el remitente sigue siendo
     * atendido (acá, con el texto fijo de «remitente ajeno», que sale por Kapso).
     *
     * @return void
     */
    public function test_el_bloqueo_no_se_aplica_en_el_numero_dedicado_del_asistente()
    {
        $asistente                  = new WhatsappConfig();
        $asistente->proposito       = WhatsappConfig::PROPOSITO_ASISTENTE;
        $asistente->kapso_api_key   = 'clave-del-asistente';
        $asistente->phone_number_id = self::PHONE_NUMBER_ID_ASISTENTE;
        $asistente->webhook_secret  = self::SECRETO_ASISTENTE;
        $asistente->display_phone   = '+54 9 11 5555-0000';
        $asistente->is_active       = true;
        $asistente->test_mode       = false;
        $asistente->save();

        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('5493416665544');
        $this->cambiar($admin, $lead, self::TELEFONO, true)->assertStatus(200);

        $this->postear_webhook(
            $this->payload_entrante('5493416665544', 'wamid.ASIST1', self::PHONE_NUMBER_ID_ASISTENTE),
            self::SECRETO_ASISTENTE
        )->assertStatus(200);

        $respondio = false;
        foreach (Http::recorded() as $par) {
            if (strpos((string) $par[0]->url(), '/' . self::PHONE_NUMBER_ID_ASISTENTE . '/messages') !== false) {
                $respondio = true;
            }
        }

        $this->assertTrue($respondio, 'Por el número del asistente el bloqueo no aplica: el remitente sigue recibiendo su respuesta.');
    }

    // ------------------------------------------------------------------------------------------
    // 3. Identidad por número completo
    // ------------------------------------------------------------------------------------------

    /**
     * Fichas duplicadas del mismo número, guardadas en formatos distintos, comparten el bloqueo: se ve
     * bloqueada la gemela, el webhook no crea nada, y desbloquear desde cualquiera libera a ambas.
     *
     * @return void
     */
    public function test_las_fichas_duplicadas_comparten_el_bloqueo()
    {
        $admin  = $this->crear_admin();
        $local  = $this->crear_lead('3416665544', 'Ficha en formato local');
        $e164   = $this->crear_lead('+5493416665544', 'Ficha en E.164');

        $this->cambiar($admin, $local, self::TELEFONO, true)->assertStatus(200);

        $this->consultar($admin, $e164)
            ->assertStatus(200)
            ->assertExactJson(['phone' => self::TELEFONO, 'blocked' => true]);

        $mensajes_antes = $this->total_de_mensajes();
        $leads_antes    = Lead::query()->count();
        $tareas_antes   = AdminTask::query()->count();

        $this->postear_webhook($this->payload_entrante('5493416665544', 'wamid.DUP1'))->assertStatus(200);

        $this->exigir_silencio($mensajes_antes, $leads_antes, $tareas_antes);

        // Desbloquear desde la otra ficha libera el número para las dos.
        $this->cambiar($admin, $e164, self::TELEFONO, false)->assertStatus(200);
        $this->consultar($admin, $local)->assertExactJson(['phone' => self::TELEFONO, 'blocked' => false]);

        $this->postear_webhook($this->payload_entrante('5493416665544', 'wamid.DUP2'))->assertStatus(200);
        $this->assertNotNull(LeadMessage::query()->where('whatsapp_message_id', 'wamid.DUP2')->first());
    }

    /**
     * El remitente llega en formatos distintos al guardado (con o sin `+`, con el 9 móvil o sin él): sigue
     * siendo el mismo número completo y se descarta.
     *
     * @return void
     */
    public function test_los_formatos_equivalentes_del_remitente_tambien_se_descartan()
    {
        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('3416665544');
        $this->cambiar($admin, $lead, self::TELEFONO, true)->assertStatus(200);

        $mensajes_antes = $this->total_de_mensajes();
        $leads_antes    = Lead::query()->count();
        $tareas_antes   = AdminTask::query()->count();

        // 5493416665544 (móvil con 9) y 543416665544 (sin el 9) son el mismo número completo para el normalizador.
        foreach (['5493416665544', '543416665544'] as $indice => $desde) {
            $this->postear_webhook($this->payload_entrante($desde, 'wamid.FORMATO' . $indice))->assertStatus(200);
        }

        $this->exigir_silencio($mensajes_antes, $leads_antes, $tareas_antes);
    }

    /** Las fichas argentinas antiguas con 15 también bloquean el remitente real de WhatsApp. */
    public function test_el_formato_argentino_con_15_no_deja_entrar_el_mensaje(): void
    {
        $admin = $this->crear_admin();
        $formatos = [
            '11 15 2345-6789' => '+5491123456789',
            '(0341) 15-512-3456' => '+5493415123456',
            '0354315567890' => '+5493543567890',
        ];

        foreach ($formatos as $guardado => $canonico) {
            $lead = $this->crear_lead((string) $guardado);
            $this->consultar($admin, $lead)->assertExactJson(['phone' => $canonico, 'blocked' => false]);
            $this->cambiar($admin, $lead, $canonico, true)->assertOk();
        }

        $mensajes_antes = $this->total_de_mensajes();
        $leads_antes = Lead::query()->count();
        $tareas_antes = AdminTask::query()->count();

        foreach ($formatos as $canonico) {
            $this->postear_webhook($this->payload_entrante(substr($canonico, 1), 'wamid.LEGACY-' . $canonico))
                ->assertOk();
        }

        $this->exigir_silencio($mensajes_antes, $leads_antes, $tareas_antes);
    }

    /**
     * Otro remitente con el mismo sufijo (los últimos dígitos) y distinto prefijo NO está bloqueado: sigue
     * entrando y se le crea su propio lead. Evita la comparación por sufijo.
     *
     * @return void
     */
    public function test_un_numero_con_el_mismo_sufijo_y_distinto_prefijo_sigue_entrando()
    {
        $admin = $this->crear_admin();
        $lead  = $this->crear_lead('5493416665544');
        $this->cambiar($admin, $lead, self::TELEFONO, true)->assertStatus(200);

        // Rosario (341) bloqueado; Córdoba (351) comparte los últimos 8 dígitos.
        $otro = $this->postear_webhook($this->payload_entrante('5493516665544', 'wamid.SUFIJO1'));
        $otro->assertStatus(200);

        $entrante = LeadMessage::query()->where('whatsapp_message_id', 'wamid.SUFIJO1')->first();
        $this->assertNotNull($entrante, 'El número con otro prefijo no estaba bloqueado: su mensaje tenía que guardarse.');
        $this->assertNotSame((int) $lead->id, (int) $entrante->lead_id, 'Se le crea su propio lead, no cae en la ficha bloqueada.');

        // Y la ficha del otro número ni siquiera ve el bloqueo.
        $ficha_del_otro = Lead::query()->find($entrante->lead_id);
        $this->consultar($admin, $ficha_del_otro)->assertJsonPath('blocked', false);
    }

    /**
     * Un teléfono internacional explícito conserva su país: no se reescribe como argentino ni se bloquea
     * un argentino que comparte sus últimos dígitos.
     *
     * @return void
     */
    public function test_un_telefono_internacional_explicito_conserva_su_pais()
    {
        $admin = $this->crear_admin();
        // España (+34, 11 dígitos): un normalizador sólo-argentino lo convertiría en +549… y lo confundiría.
        $lead  = $this->crear_lead('+34612345678');

        $this->consultar($admin, $lead)
            ->assertStatus(200)
            ->assertExactJson(['phone' => '+34612345678', 'blocked' => false]);

        $this->cambiar($admin, $lead, '+34612345678', true)
            ->assertStatus(200)
            ->assertExactJson(['phone' => '+34612345678', 'blocked' => true]);

        $mensajes_antes = $this->total_de_mensajes();
        $leads_antes    = Lead::query()->count();
        $tareas_antes   = AdminTask::query()->count();

        $this->postear_webhook($this->payload_entrante('34612345678', 'wamid.ESP1'))->assertStatus(200);

        $this->exigir_silencio($mensajes_antes, $leads_antes, $tareas_antes);

        // Un argentino (54 9 361 2345678) comparte los últimos 9 dígitos con el español, pero es otro número.
        $this->postear_webhook($this->payload_entrante('5493612345678', 'wamid.ARG1'))->assertStatus(200);

        $this->assertNotNull(
            LeadMessage::query()->where('whatsapp_message_id', 'wamid.ARG1')->first(),
            'Un número argentino que comparte el sufijo con el internacional bloqueado sigue entrando.'
        );
    }
}
