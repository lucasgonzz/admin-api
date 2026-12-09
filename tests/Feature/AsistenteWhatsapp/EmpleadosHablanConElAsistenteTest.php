<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Jobs\EnviarMensajeAlAsistenteJob;
use App\Jobs\ReenviarReaccionAlAsistenteJob;
use App\Models\Client;
use App\Models\ClientAssistantMessage;
use App\Models\ClientEmployee;
use App\Models\Lead;
use App\Models\SupportMessage;
use App\Services\AsistenteAvisosService;
use App\Services\AsistenteWhatsappService;
use App\Services\AsistenteWhatsappSettings;
use App\Services\SystemErrorWhatsappService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * Los empleados también le hablan al asistente por WhatsApp (misión asistente-empleados, 3/12/2026).
 *
 * Hasta ahora el asistente era sólo del dueño: el empleado que escribía al número del asistente recibía
 * el texto de "remitente ajeno". Con esta misión el admin lo reconoce por el teléfono que tiene cargado
 * en `client_employees` (el que sale de su usuario en empresa), le abre un hilo propio y le manda el
 * mensaje a la ruta NUEVA `api/admin-sync/asistente/empleados/mensajes` con su `empresa_user_id`.
 *
 * Lo que estas pruebas cuidan, en orden de cuánto duele si se rompe:
 *
 *   1. **Un empleado nunca corre el turno como si fuera el dueño.** Si el sistema del cliente todavía no
 *      tiene la ruta nueva (404), el mensaje NO cae a `asistente/mensajes`: esa ruta lo atendería con los
 *      permisos del dueño (CA4).
 *   2. **No se adivina el negocio.** Un teléfono que es de empleados de dos clientes distintos no se
 *      atiende (CA1), y uno sin vínculo con un usuario de empresa tampoco (CA2).
 *   3. **El hilo del empleado no se mezcla con el del dueño**: ni por la cita, ni por los avisos que
 *      salen sin conversación, ni por las reacciones (CA12).
 *   4. **La ida del dueño no cambia** (CA3): ruta de siempre y sin `empresa_user_id`.
 *
 * Se le pega al webhook real, con firma HMAC y ruteo de verdad; el job se corre derecho con `Http::fake`.
 * Lo único falso es la red y el envío a Meta (el espía de `WhatsappSendService`).
 */
class EmpleadosHablanConElAsistenteTest extends BaseDelCanal
{
    /** Teléfono del dueño, tal cual lo manda Meta (sin `+`). */
    const TELEFONO_DUENO = '5493415550000';

    /** Teléfono del empleado, tal cual lo manda Meta (sin `+`). */
    const TELEFONO_EMPLEADO = '5493411234567';

    /** Teléfono del empleado como se carga en su ficha (sin código de país). */
    const TELEFONO_CARGADO = '3411234567';

    /** Id del usuario empleado en el `empresa-api`. */
    const EMPRESA_USER_ID = 15;

    /**
     * Número principal y número del asistente activos en todas, y sin rastros de otras pruebas en la caché
     * (idempotencia del webhook, topes de un texto cada seis horas, avisos de una vez por día).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->crear_config_whatsapp();
        $this->crear_config_asistente();
        Cache::flush();
    }

    // ---------------------------------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------------------------------

    /**
     * Empleado del cliente, con teléfono y vínculo con el usuario de empresa.
     *
     * No usa `crear_empleado()` de la base porque ese no setea `empresa_employee_id`, que es justo lo que
     * distingue a un empleado atendible (sincronizado desde empresa) de uno cargado a mano.
     *
     * @param Client   $client              Cliente dueño.
     * @param string   $phone               Teléfono cargado.
     * @param int|null $empresa_employee_id Id del `User` en empresa-api; null = cargado a mano en el admin.
     * @param string   $name                Nombre.
     *
     * @return ClientEmployee
     */
    private function empleado_de(Client $client, string $phone = self::TELEFONO_CARGADO, ?int $empresa_employee_id = self::EMPRESA_USER_ID, string $name = 'Ana'): ClientEmployee
    {
        $empleado                      = new ClientEmployee();
        $empleado->client_id           = $client->id;
        $empleado->name                = $name;
        $empleado->phone               = $phone;
        $empleado->empresa_employee_id = $empresa_employee_id;
        $empleado->save();

        return $empleado;
    }

    /**
     * Cliente con el canal prendido, el `empresa-api` resoluble y un empleado vinculado.
     *
     * @return array{0: Client, 1: ClientEmployee}
     */
    private function cliente_con_empleado(): array
    {
        $client = $this->crear_cliente('+' . self::TELEFONO_DUENO, true, 'clave-del-cliente');
        $this->crear_client_api($client);

        return [$client, $this->empleado_de($client)];
    }

    /**
     * Pega al webhook del número del ASISTENTE, firmado con su secreto.
     *
     * @param string      $desde Quien escribe, tal cual lo manda Meta.
     * @param string      $texto Cuerpo.
     * @param string      $wamid ID del mensaje.
     * @param string|null $cita  wamid citado, si cita alguno.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function escribe_al_asistente(string $desde, string $texto = 'Hola', string $wamid = 'wamid.EMP1', ?string $cita = null)
    {
        return $this->postear_webhook(
            $this->payload_de_texto($desde, $texto, $wamid, $cita, self::PHONE_NUMBER_ID_ASISTENTE),
            self::SECRETO_DEL_ASISTENTE
        );
    }

    /**
     * Fila entrante de un empleado, como la deja el webhook.
     *
     * @param Client         $client   Cliente dueño del hilo.
     * @param ClientEmployee $empleado Quien escribió.
     * @param string         $wamid    wamid del mensaje.
     * @param string         $texto    Lo que escribió.
     *
     * @return ClientAssistantMessage
     */
    private function entrante_del_empleado(Client $client, ClientEmployee $empleado, string $wamid = 'wamid.EMP-ENTRANTE1', string $texto = 'Cuánto vendí hoy?'): ClientAssistantMessage
    {
        $fila                       = new ClientAssistantMessage();
        $fila->client_id            = $client->id;
        $fila->client_employee_id   = $empleado->id;
        $fila->telefono             = '+' . self::TELEFONO_EMPLEADO;
        $fila->direccion            = ClientAssistantMessage::DIRECCION_ENTRANTE;
        $fila->whatsapp_message_id  = $wamid;
        $fila->tipo                 = 'text';
        $fila->texto                = $texto;
        $fila->estado               = ClientAssistantMessage::ESTADO_RECIBIDO;
        $fila->save();

        return $fila;
    }

    /**
     * Fila entrante del dueño, como la deja el webhook.
     *
     * @param Client $client Cliente dueño del hilo.
     * @param string $wamid  wamid del mensaje.
     *
     * @return ClientAssistantMessage
     */
    private function entrante_del_dueno(Client $client, string $wamid = 'wamid.DUENO-ENTRANTE1'): ClientAssistantMessage
    {
        $fila                      = new ClientAssistantMessage();
        $fila->client_id           = $client->id;
        $fila->telefono            = '+' . self::TELEFONO_DUENO;
        $fila->direccion           = ClientAssistantMessage::DIRECCION_ENTRANTE;
        $fila->whatsapp_message_id = $wamid;
        $fila->tipo                = 'text';
        $fila->texto               = 'Cuánto vendí hoy?';
        $fila->estado              = ClientAssistantMessage::ESTADO_RECIBIDO;
        $fila->save();

        return $fila;
    }

    /**
     * Los POST multipart que salieron hacia el asistente de un `empresa-api`, con sus partes por nombre.
     *
     * @return array<int, array{url: string, header_clave: array<int, string>, partes: array<string, string>}>
     */
    private function posts_de_la_ida(): array
    {
        $posts = [];

        foreach (Http::recorded() as $par) {
            $request = $par[0];
            $url     = $request->url();

            /* Sólo las dos rutas de la ida: la del dueño termina en `/asistente/mensajes` y la del empleado en
             * `/asistente/empleados/mensajes`. El polling es un GET y las reacciones/avisos no terminan así. */
            $es_ida = substr($url, -strlen('/asistente/mensajes')) === '/asistente/mensajes'
                || substr($url, -strlen('/asistente/empleados/mensajes')) === '/asistente/empleados/mensajes';

            if ($request->method() !== 'POST' || ! $es_ida) {
                continue;
            }

            $partes = [];
            foreach ((array) $request->data() as $parte) {
                if (is_array($parte) && isset($parte['name'])) {
                    $partes[(string) $parte['name']] = (string) $parte['contents'];
                }
            }

            $posts[] = [
                'url'          => $url,
                'header_clave' => $request->header('X-Admin-Api-Key'),
                'partes'       => $partes,
            ];
        }

        return $posts;
    }

    /**
     * Los textos aceptables de un mensaje con `{negocio}`: con el nombre comercial o con el nombre de ficha.
     *
     * El plan fija que el texto lleva "el nombre del negocio" pero no cuál de los dos campos; la prueba
     * acepta cualquiera de los dos y exige que el marcador haya desaparecido.
     *
     * @param string $texto  Constante del servicio (con el marcador `{negocio}`).
     * @param Client $client Cliente.
     *
     * @return array<int, string>
     */
    private function textos_posibles(string $texto, Client $client): array
    {
        return [
            str_replace('{negocio}', (string) $client->company_name, $texto),
            str_replace('{negocio}', (string) $client->name, $texto),
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // CA1: identificación
    // ---------------------------------------------------------------------------------------------

    /**
     * 🔴 CA1. El empleado vinculado que le escribe al número del asistente entra al asistente: queda su fila
     * (con su `client_employee_id`) y se despacha el job. No es soporte ni es un lead.
     *
     * No se setea `asistente_empleados_activo`: el test usa el default de la columna (true), así que cubre
     * también que nace encendido (decisión P1 del Coordinador).
     *
     * @return void
     */
    public function test_el_empleado_vinculado_entra_al_asistente(): void
    {
        Queue::fake();
        $espia = $this->espiar_sender();
        [$client, $empleado] = $this->cliente_con_empleado();
        $leads_antes    = Lead::count();
        $soporte_antes  = SupportMessage::query()->count();

        $this->escribe_al_asistente(self::TELEFONO_EMPLEADO, 'Cuánto vendí hoy?')->assertStatus(200);

        $this->assertSame(
            1,
            ClientAssistantMessage::where('client_id', $client->id)->count(),
            'El mensaje del empleado tiene que quedar como una fila del hilo del cliente.'
        );

        $fila = ClientAssistantMessage::where('client_id', $client->id)->first();
        $this->assertSame((int) $empleado->id, (int) $fila->client_employee_id, 'La fila lleva al empleado que escribió.');
        $this->assertSame(ClientAssistantMessage::DIRECCION_ENTRANTE, $fila->direccion);
        $this->assertSame(ClientAssistantMessage::ESTADO_RECIBIDO, $fila->estado);

        Queue::assertPushed(EnviarMensajeAlAsistenteJob::class, 1);

        $this->assertCount(0, $espia->textos, 'No se le manda ningún texto: se lo atiende.');
        $this->assertSame($soporte_antes, SupportMessage::query()->count(), 'No es un mensaje de soporte.');
        $this->assertSame($leads_antes, Lead::count(), 'No se crea un lead.');
    }

    /**
     * 🔴 CA1. Con la casilla del negocio apagada (`asistente_empleados_activo = 0`), el empleado no entra:
     * no hay fila, no hay job, y recibe el texto de "remitente ajeno" de siempre. La casilla sirve para
     * APAGARLO en un negocio puntual.
     *
     * @return void
     */
    public function test_con_la_casilla_apagada_recibe_el_texto_ajeno(): void
    {
        Queue::fake();
        $espia = $this->espiar_sender();
        [$client] = $this->cliente_con_empleado();

        $client->asistente_empleados_activo = false;
        $client->save();

        $this->escribe_al_asistente(self::TELEFONO_EMPLEADO, 'Hola')->assertStatus(200);

        $this->assertSame(0, ClientAssistantMessage::where('client_id', $client->id)->count());
        Queue::assertNotPushed(EnviarMensajeAlAsistenteJob::class);
        $this->assertCount(1, $espia->textos);
        $this->assertSame(
            AsistenteWhatsappSettings::texto_para_remitente_ajeno(),
            $espia->textos[0]['body'],
            'Con la casilla apagada recibe el texto ajeno de siempre: no se le dice que el negocio existe.'
        );
    }

    /**
     * 🔴 CA1. El mismo teléfono cargado como empleado en DOS clientes distintos no se atiende: no se adivina
     * el negocio. No hay fila en ninguno de los dos, no hay job, recibe el texto ajeno y queda logueado
     * como `asistente-empleado-ambiguo`.
     *
     * Lo observable por WhatsApp (sin fila, sin job, texto ajeno) ya es el comportamiento de hoy; lo que
     * esta prueba agrega, y lo que la pone en rojo, es la marca del log: es lo único que distingue "no es
     * de nadie" de "es de dos negocios y no se eligió ninguno", que es lo que hay que poder leer el día
     * que un empleado diga que el asistente no le contesta.
     *
     * @return void
     */
    public function test_telefono_ambiguo_no_se_atiende(): void
    {
        Queue::fake();
        $espia = $this->espiar_sender();

        $uno  = $this->crear_cliente('+' . self::TELEFONO_DUENO, true, 'clave-uno');
        $otro = $this->crear_cliente('+5493415551111', true, 'clave-otro');
        $this->empleado_de($uno, self::TELEFONO_CARGADO, 15, 'Ana');
        $this->empleado_de($otro, self::TELEFONO_CARGADO, 31, 'Ana en otro negocio');

        /* El canal diario se espía sin tocar los demás: `partialMock()` deja pasar a los métodos reales. */
        $canal = \Mockery::spy();
        Log::partialMock()->shouldReceive('channel')->andReturn($canal);

        $this->escribe_al_asistente(self::TELEFONO_EMPLEADO, 'Hola')->assertStatus(200);

        $this->assertSame(0, ClientAssistantMessage::whereIn('client_id', [$uno->id, $otro->id])->count());
        Queue::assertNotPushed(EnviarMensajeAlAsistenteJob::class);
        $this->assertCount(1, $espia->textos);
        $this->assertSame(AsistenteWhatsappSettings::texto_para_remitente_ajeno(), $espia->textos[0]['body']);

        $canal->shouldHaveReceived('info', [
            \Mockery::any(),
            \Mockery::on(function ($contexto) {
                return is_array($contexto) && isset($contexto['route']) && $contexto['route'] === 'asistente-empleado-ambiguo';
            }),
        ]);
    }

    // ---------------------------------------------------------------------------------------------
    // CA2: empleado sin vínculo
    // ---------------------------------------------------------------------------------------------

    /**
     * 🔴 CA2. Un empleado cargado a mano en el admin (sin `empresa_employee_id`) no se atiende: no hay fila ni
     * job, y recibe `TEXTO_EMPLEADO_SIN_VINCULO` con el nombre del negocio, por el número del asistente.
     * Un segundo mensaje dentro de las seis horas no manda nada (el mismo tope que el texto ajeno).
     *
     * @return void
     */
    public function test_empleado_sin_vinculo_recibe_el_aviso_una_vez(): void
    {
        Queue::fake();
        $espia  = $this->espiar_sender();
        $client = $this->crear_cliente('+' . self::TELEFONO_DUENO, true);
        $this->empleado_de($client, self::TELEFONO_CARGADO, null, 'Cargado a mano');

        $this->escribe_al_asistente(self::TELEFONO_EMPLEADO, 'Hola', 'wamid.EMP-SV1')->assertStatus(200);

        $this->assertSame(0, ClientAssistantMessage::where('client_id', $client->id)->count());
        Queue::assertNotPushed(EnviarMensajeAlAsistenteJob::class);
        $this->assertCount(1, $espia->textos, 'Recibe exactamente un texto: el del vínculo.');
        $this->assertSame([self::PHONE_NUMBER_ID_ASISTENTE], $espia->destinos, 'Sale por el número del asistente.');

        $this->assertContains(
            $espia->textos[0]['body'],
            $this->textos_posibles(AsistenteWhatsappService::TEXTO_EMPLEADO_SIN_VINCULO, $client),
            'El texto es TEXTO_EMPLEADO_SIN_VINCULO con el nombre del negocio en lugar de {negocio}.'
        );

        /* Un segundo mensaje, otro wamid, dentro de las seis horas: silencio. */
        $this->escribe_al_asistente(self::TELEFONO_EMPLEADO, 'Hola?', 'wamid.EMP-SV2')->assertStatus(200);

        $this->assertCount(1, $espia->textos, 'No se repite el texto dentro de las seis horas.');
        $this->assertSame(0, ClientAssistantMessage::where('client_id', $client->id)->count());
    }

    // ---------------------------------------------------------------------------------------------
    // CA3: el contrato de ida
    // ---------------------------------------------------------------------------------------------

    /**
     * 🔴 CA3. Para una fila de empleado, el job hace `POST api/admin-sync/asistente/empleados/mensajes` con
     * `empresa_user_id` (el de su usuario en empresa) más los campos de siempre, y con la clave del cliente.
     *
     * @return void
     */
    public function test_la_ida_del_empleado_usa_la_ruta_nueva_con_empresa_user_id(): void
    {
        $espia = $this->espiar_sender();
        [$client, $empleado] = $this->cliente_con_empleado();
        $fila = $this->entrante_del_empleado($client, $empleado, 'wamid.EMP-IDA1', 'Cuánto vendí hoy?');

        $this->fakear_http([
            '*/asistente/empleados/mensajes' => Http::response([
                'ai_conversation_id' => 77,
                'ai_message_id'      => 305,
                'estado'             => 'pendiente',
                'admite_avisos'      => true,
                'empresa_user_id'    => self::EMPRESA_USER_ID,
            ], 202),
        ]);

        $this->correr_job(new EnviarMensajeAlAsistenteJob((int) $fila->id), $espia);

        $posts = $this->posts_de_la_ida();

        $this->assertCount(1, $posts, 'Sale exactamente un POST de ida.');
        $this->assertStringEndsWith(
            '/api/admin-sync/asistente/empleados/mensajes',
            $posts[0]['url'],
            'La ida del empleado va por la ruta NUEVA, nunca por asistente/mensajes (la correría como el dueño).'
        );
        $this->assertSame(['clave-del-cliente'], $posts[0]['header_clave']);
        $this->assertSame((string) self::EMPRESA_USER_ID, $posts[0]['partes']['empresa_user_id'] ?? null);
        $this->assertSame('Cuánto vendí hoy?', $posts[0]['partes']['texto'] ?? null);
        $this->assertSame('wamid.EMP-IDA1', $posts[0]['partes']['whatsapp_message_id'] ?? null);

        $fila->refresh();
        $this->assertSame(ClientAssistantMessage::ESTADO_ENVIADO, $fila->estado);
        $this->assertSame(305, (int) $fila->ai_message_id);
        $this->assertSame(77, (int) $fila->ai_conversation_id);
    }

    /**
     * CA3. Para una fila del dueño, la ida sigue por `asistente/mensajes` y SIN `empresa_user_id`.
     *
     * Es comportamiento que ya existe y que debe quedar igual: está en verde antes de la implementación y
     * es la red que avisa si la rama del empleado le cambia algo a la del dueño.
     *
     * @return void
     */
    public function test_la_ida_del_dueno_no_cambia(): void
    {
        $espia  = $this->espiar_sender();
        $client = $this->crear_cliente('+' . self::TELEFONO_DUENO, true, 'clave-del-cliente');
        $this->crear_client_api($client);
        $fila = $this->entrante_del_dueno($client, 'wamid.DUENO-IDA1');

        $this->fakear_http([
            '*/asistente/mensajes' => Http::response([
                'ai_conversation_id' => 91,
                'ai_message_id'      => 305,
                'estado'             => 'pendiente',
            ], 202),
        ]);

        $this->correr_job(new EnviarMensajeAlAsistenteJob((int) $fila->id), $espia);

        $posts = $this->posts_de_la_ida();

        $this->assertCount(1, $posts);
        $this->assertStringEndsWith('/api/admin-sync/asistente/mensajes', $posts[0]['url']);
        $this->assertStringNotContainsString('/empleados/', $posts[0]['url']);
        $this->assertArrayNotHasKey('empresa_user_id', $posts[0]['partes'], 'La ida del dueño no lleva empresa_user_id.');
        $this->assertSame(['clave-del-cliente'], $posts[0]['header_clave']);
        $this->assertSame('wamid.DUENO-IDA1', $posts[0]['partes']['whatsapp_message_id'] ?? null);
    }

    // ---------------------------------------------------------------------------------------------
    // CA4: empresa sin soporte de empleados, o empleado inválido
    // ---------------------------------------------------------------------------------------------

    /**
     * 🔴 CA4. 404 en la ruta de empleados (el `empresa-api` es de una versión vieja): la fila queda
     * `degradado`, el empleado recibe `TEXTO_EMPLEADO_SIN_ACTUALIZACION`, y el mensaje NUNCA cae a
     * `asistente/mensajes` —esa ruta lo atendería como el dueño, con todos sus permisos—.
     *
     * Tampoco se llama al aviso del dueño (`avisar_cliente_sin_endpoint`, clave de caché propia): el
     * aviso de empleados tiene la suya, para no pisarlo.
     *
     * @return void
     */
    public function test_404_degrada_sin_caer_a_la_ruta_del_dueno(): void
    {
        $espia = $this->espiar_sender();
        [$client, $empleado] = $this->cliente_con_empleado();
        $fila = $this->entrante_del_empleado($client, $empleado, 'wamid.EMP-404');

        $this->mock(SystemErrorWhatsappService::class, function ($mock) {
            $mock->shouldReceive('notify_send_error')->once();
        });

        /* La ruta del dueño SÍ existe y contesta 202: si el job cae a ella, el POST queda registrado. */
        $this->fakear_http([
            '*/asistente/empleados/mensajes' => Http::response(['message' => 'Not Found'], 404),
            '*/asistente/mensajes'           => Http::response(['ai_conversation_id' => 1, 'ai_message_id' => 2, 'estado' => 'pendiente'], 202),
        ]);

        $this->correr_job(new EnviarMensajeAlAsistenteJob((int) $fila->id), $espia);

        $fila->refresh();
        $this->assertSame(ClientAssistantMessage::ESTADO_DEGRADADO, $fila->estado);

        $this->assertCount(1, $espia->textos);
        $this->assertContains(
            $espia->textos[0]['body'],
            $this->textos_posibles(AsistenteWhatsappService::TEXTO_EMPLEADO_SIN_ACTUALIZACION, $client),
            'El empleado recibe TEXTO_EMPLEADO_SIN_ACTUALIZACION con el nombre del negocio.'
        );

        $posts = $this->posts_de_la_ida();
        $this->assertCount(1, $posts, 'Un solo POST: el de la ruta de empleados.');
        $this->assertStringEndsWith('/asistente/empleados/mensajes', $posts[0]['url'], 'Nunca cae a la ruta del dueño.');

        $clave_del_dueno = AsistenteWhatsappService::CACHE_AVISO_404 . ':' . $client->id . ':' . now()->toDateString();
        $this->assertFalse(Cache::has($clave_del_dueno), 'No se usa el aviso del dueño (avisar_cliente_sin_endpoint).');

        $clave_de_empleados = AsistenteWhatsappService::CACHE_AVISO_404_EMPLEADOS . ':' . $client->id . ':' . now()->toDateString();
        $this->assertTrue(Cache::has($clave_de_empleados), 'El aviso a los admins sale con la clave propia de empleados.');
    }

    /**
     * 🔴 CA4. Dos mensajes de empleados en el mismo día contra un sistema sin la ruta: los dos empleados
     * reciben su texto, pero los admins reciben UN solo aviso (por cliente y por día).
     *
     * El aviso lo manda `SystemErrorWhatsappService::notify_send_error`, que se espía con `once()`: con dos
     * avisos fallaría al cerrar la prueba.
     *
     * @return void
     */
    public function test_404_avisa_a_admins_una_vez_por_dia(): void
    {
        $espia = $this->espiar_sender();
        [$client, $empleado] = $this->cliente_con_empleado();
        $primera = $this->entrante_del_empleado($client, $empleado, 'wamid.EMP-404-A');
        $segunda = $this->entrante_del_empleado($client, $empleado, 'wamid.EMP-404-B', 'Y ahora?');

        $this->mock(SystemErrorWhatsappService::class, function ($mock) {
            $mock->shouldReceive('notify_send_error')
                ->once()
                ->withArgs(function ($contexto, $detalle) {
                    return strpos((string) $detalle, 'empleado') !== false;
                });
        });

        $this->fakear_http(['*/asistente/empleados/mensajes' => Http::response(['message' => 'Not Found'], 404)]);

        $this->correr_job(new EnviarMensajeAlAsistenteJob((int) $primera->id), $espia);
        $this->correr_job(new EnviarMensajeAlAsistenteJob((int) $segunda->id), $espia);

        $this->assertSame(ClientAssistantMessage::ESTADO_DEGRADADO, $primera->fresh()->estado);
        $this->assertSame(ClientAssistantMessage::ESTADO_DEGRADADO, $segunda->fresh()->estado);
        $this->assertCount(2, $espia->textos, 'Cada mensaje del empleado recibe su texto.');
    }

    /**
     * 🔴 CA4. 422 `empleado_invalido` (lo borraron en empresa, o ya no es de este dueño): la fila queda
     * `error`, el empleado recibe `TEXTO_EMPLEADO_NO_HABILITADO` y NO hay aviso a los admins. La autoridad
     * es siempre empresa; el admin no decide permisos.
     *
     * @return void
     */
    public function test_422_empleado_invalido(): void
    {
        $espia = $this->espiar_sender();
        [$client, $empleado] = $this->cliente_con_empleado();
        $fila = $this->entrante_del_empleado($client, $empleado, 'wamid.EMP-422');

        $this->mock(SystemErrorWhatsappService::class, function ($mock) {
            $mock->shouldNotReceive('notify_send_error');
        });

        $this->fakear_http([
            '*/asistente/empleados/mensajes' => Http::response([
                'code'    => 'empleado_invalido',
                'message' => 'El usuario no es un empleado de este comercio.',
            ], 422),
        ]);

        $this->correr_job(new EnviarMensajeAlAsistenteJob((int) $fila->id), $espia);

        $fila->refresh();
        $this->assertSame(ClientAssistantMessage::ESTADO_ERROR, $fila->estado);

        $this->assertCount(1, $espia->textos);
        $this->assertContains(
            $espia->textos[0]['body'],
            $this->textos_posibles(AsistenteWhatsappService::TEXTO_EMPLEADO_NO_HABILITADO, $client),
            'El empleado recibe TEXTO_EMPLEADO_NO_HABILITADO, no la disculpa genérica.'
        );
        $this->assertNotSame(AsistenteWhatsappService::TEXTO_DE_DISCULPA, $espia->textos[0]['body']);
    }

    // ---------------------------------------------------------------------------------------------
    // CA12: hilo propio, avisos y reacciones
    // ---------------------------------------------------------------------------------------------

    /**
     * 🔴 CA12. La respuesta al empleado queda como saliente CON su `client_employee_id`; si el empleado cita
     * esa respuesta, la fila nueva toma su conversación; si el DUEÑO cita un wamid del empleado, no la toma
     * (ni el empleado una del dueño): cada uno tiene su hilo.
     *
     * Primero corre el viaje completo del empleado con el job (ida + polling) para que la saliente la deje
     * el código real y no una fila armada a mano; después se escriben las tres citas por el webhook.
     *
     * @return void
     */
    public function test_cita_por_empleado(): void
    {
        $espia = $this->espiar_sender();
        [$client, $empleado] = $this->cliente_con_empleado();
        $entrante = $this->entrante_del_empleado($client, $empleado, 'wamid.EMP-HILO1');

        $this->fakear_http([
            '*/asistente/empleados/mensajes' => Http::response(['ai_conversation_id' => 77, 'ai_message_id' => 305, 'estado' => 'pendiente'], 202),
            '*/asistente/mensajes/305'       => Http::response(['estado' => 'listo', 'contenido' => 'Hoy vendiste $1.000.', 'ai_conversation_id' => 77], 200),
        ]);

        $job = new EnviarMensajeAlAsistenteJob((int) $entrante->id);
        $this->correr_job($job, $espia); // la ida
        $this->correr_job($job, $espia); // el polling trae la respuesta

        $saliente = ClientAssistantMessage::query()
            ->where('client_id', $client->id)
            ->where('direccion', ClientAssistantMessage::DIRECCION_SALIENTE)
            ->first();

        $this->assertNotNull($saliente, 'La respuesta al empleado deja su fila saliente.');
        $this->assertSame((int) $empleado->id, (int) $saliente->client_employee_id, 'La saliente hereda al empleado de la entrante.');
        $this->assertSame(77, (int) $saliente->ai_conversation_id);
        $this->assertNotNull($saliente->whatsapp_message_id, 'Sin el wamid de la saliente no hay cita posible.');

        /* Una respuesta del dueño, con otra conversación, para citarla desde el empleado. */
        $del_dueno = ClientAssistantMessage::create([
            'client_id'           => $client->id,
            'telefono'            => '+' . self::TELEFONO_DUENO,
            'direccion'           => ClientAssistantMessage::DIRECCION_SALIENTE,
            'whatsapp_message_id' => 'wamid.SAL-DUENO',
            'ai_conversation_id'  => 88,
            'tipo'                => 'text',
            'texto'               => 'Vendiste $5.000 ayer.',
            'estado'              => ClientAssistantMessage::ESTADO_RESPONDIDO,
        ]);

        Queue::fake();

        /* 1. El empleado cita la respuesta del empleado: sigue esa conversación. */
        $this->escribe_al_asistente(self::TELEFONO_EMPLEADO, 'Y de ayer?', 'wamid.EMP-CITA1', $saliente->whatsapp_message_id)->assertStatus(200);
        $cita_del_empleado = ClientAssistantMessage::where('whatsapp_message_id', 'wamid.EMP-CITA1')->first();
        $this->assertNotNull($cita_del_empleado);
        $this->assertSame((int) $empleado->id, (int) $cita_del_empleado->client_employee_id);
        $this->assertSame(77, (int) $cita_del_empleado->ai_conversation_id, 'El empleado que cita su respuesta sigue su conversación.');

        /* 2. El dueño cita la respuesta del empleado: NO toma la conversación del empleado. */
        $this->escribe_al_asistente(self::TELEFONO_DUENO, 'Qué es eso?', 'wamid.DUENO-CITA1', $saliente->whatsapp_message_id)->assertStatus(200);
        $cita_del_dueno = ClientAssistantMessage::where('whatsapp_message_id', 'wamid.DUENO-CITA1')->first();
        $this->assertNotNull($cita_del_dueno);
        $this->assertNull($cita_del_dueno->client_employee_id, 'La fila del dueño no lleva empleado.');
        $this->assertNull($cita_del_dueno->ai_conversation_id, 'El dueño no se engancha a la conversación de un empleado.');

        /* 3. El empleado cita la respuesta del dueño: tampoco toma la conversación del dueño. */
        $this->escribe_al_asistente(self::TELEFONO_EMPLEADO, 'Y eso?', 'wamid.EMP-CITA2', $del_dueno->whatsapp_message_id)->assertStatus(200);
        $cruzada = ClientAssistantMessage::where('whatsapp_message_id', 'wamid.EMP-CITA2')->first();
        $this->assertNotNull($cruzada);
        $this->assertNull($cruzada->ai_conversation_id, 'El empleado no se engancha a la conversación del dueño.');
    }

    /**
     * 🔴 CA12. Un aviso que llega SIN conversación (no sabe de qué hilo viene) sale al teléfono del dueño
     * —su última entrante—, no al del empleado, aunque el empleado haya sido el último en escribir.
     *
     * Con el comportamiento de hoy el aviso iría a la última entrante del cliente a secas, y un aviso del
     * negocio le llegaría a quien menos tiene que verlo.
     *
     * @return void
     */
    public function test_aviso_sin_conversacion_va_al_dueno(): void
    {
        $espia  = $this->espiar_sender();
        $client = $this->crear_cliente('+' . self::TELEFONO_DUENO, true, 'clave-del-cliente');
        $this->crear_client_api($client);
        $empleado = $this->empleado_de($client);

        /* El dueño escribió hace dos horas; el empleado, ahora (es la última entrante del cliente). Los dos
         * por el número principal, así la ventana de 24 hs está abierta para los dos teléfonos. */
        $del_dueno = $this->entrante_del_dueno($client, 'wamid.DUENO-AVISO1');
        $del_dueno->phone_number_id = self::PHONE_NUMBER_ID_PRINCIPAL;
        $del_dueno->created_at      = now()->subHours(2);
        $del_dueno->save();

        $del_empleado = $this->entrante_del_empleado($client, $empleado, 'wamid.EMP-AVISO1');
        $del_empleado->phone_number_id = self::PHONE_NUMBER_ID_PRINCIPAL;
        $del_empleado->save();

        $this->fakear_http([
            '*/asistente/avisos-pendientes*' => Http::response(['avisos' => [[
                'id'                 => 'escaneo_factura:9b2c4f1e-7a3d-4c55-9e0b-2f6d8a1c3e70',
                'tipo'               => 'escaneo_factura',
                'ai_conversation_id' => null,
                'texto'              => 'Terminé de leer la factura.',
                'ruta'               => '/proveedores/compras?compra=40',
                'url'                => 'https://ferreteria.comerciocity.com/proveedores/compras?compra=40',
            ]]], 200),
            '*/asistente/avisos/avisado' => Http::response(['ok' => true], 200),
        ]);

        app(AsistenteAvisosService::class)->enviar_a($client);

        $this->assertCount(1, $espia->textos);
        $this->assertSame(
            '+' . self::TELEFONO_DUENO,
            $espia->textos[0]['to'],
            'Un aviso sin conversación es del negocio: va al dueño, no a quien escribió último.'
        );
    }

    /**
     * 🔴 CA12. La reacción de un empleado a una respuesta suya no se reenvía al `empresa-api`
     * (`ReenviarReaccionAlAsistenteJob` no se despacha): las reacciones de empleados quedan fuera de
     * alcance y no tienen que valorar nada en nombre del dueño.
     *
     * Como control, la reacción del dueño a una respuesta del dueño SÍ se reenvía: prueba que el camino
     * funciona y que lo que corta al empleado es la marca de la fila, no un fixture roto.
     *
     * @return void
     */
    public function test_reaccion_del_empleado_no_se_reenvia(): void
    {
        Queue::fake();
        [$client, $empleado] = $this->cliente_con_empleado();

        ClientAssistantMessage::create([
            'client_id'           => $client->id,
            'telefono'            => '+' . self::TELEFONO_DUENO,
            'direccion'           => ClientAssistantMessage::DIRECCION_SALIENTE,
            'whatsapp_message_id' => 'wamid.SAL-DUENO-R',
            'ai_message_id'       => 701,
            'tipo'                => 'text',
            'texto'               => 'Vendiste $1.000 ayer',
            'estado'              => ClientAssistantMessage::ESTADO_ENVIADO,
        ]);

        ClientAssistantMessage::create([
            'client_id'           => $client->id,
            'client_employee_id'  => $empleado->id,
            'telefono'            => '+' . self::TELEFONO_EMPLEADO,
            'direccion'           => ClientAssistantMessage::DIRECCION_SALIENTE,
            'whatsapp_message_id' => 'wamid.SAL-EMP-R',
            'ai_message_id'       => 702,
            'tipo'                => 'text',
            'texto'               => 'Hoy vendiste $2.000',
            'estado'              => ClientAssistantMessage::ESTADO_ENVIADO,
        ]);

        /* Control: la reacción del dueño a su respuesta se reenvía. */
        $this->postear_webhook(
            $this->payload_de_reaccion('😡', 'wamid.SAL-DUENO-R', self::TELEFONO_DUENO, 'wamid.REACT-DUENO'),
            self::SECRETO_DEL_ASISTENTE
        )->assertStatus(200);
        Queue::assertPushed(ReenviarReaccionAlAsistenteJob::class, 1);

        /* La del empleado a la suya, no. */
        $this->postear_webhook(
            $this->payload_de_reaccion('😡', 'wamid.SAL-EMP-R', self::TELEFONO_EMPLEADO, 'wamid.REACT-EMP'),
            self::SECRETO_DEL_ASISTENTE
        )->assertStatus(200);
        Queue::assertPushed(ReenviarReaccionAlAsistenteJob::class, 1);
    }

    /**
     * Payload de Kapso de una reacción nativa que entra por el número del asistente.
     *
     * @param string $emoji         Emoji de la reacción.
     * @param string $objetivo      wamid del mensaje reaccionado.
     * @param string $telefono      Quien reacciona.
     * @param string $id_del_evento wamid del evento de reacción.
     *
     * @return array<string, mixed>
     */
    private function payload_de_reaccion(string $emoji, string $objetivo, string $telefono, string $id_del_evento): array
    {
        return [
            'event'           => 'whatsapp.message.received',
            'phone_number_id' => self::PHONE_NUMBER_ID_ASISTENTE,
            'conversation'    => ['phone_number' => '+' . $telefono],
            'message'         => [
                'id'        => $id_del_evento,
                'from'      => $telefono,
                'timestamp' => '1763790000',
                'type'      => 'reaction',
                'reaction'  => ['message_id' => $objetivo, 'emoji' => $emoji],
            ],
        ];
    }
}
