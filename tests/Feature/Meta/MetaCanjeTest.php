<?php

namespace Tests\Feature\Meta;

use App\Models\Client;
use App\Models\ClientApi;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Canje del ticket de Meta: el ERP del cliente retira, una sola vez, el token que el admin guardó
 * (misión cruzada meta-conexion-clientes, 10/12/2026, contrato C4, criterio CA4).
 *
 * `POST /api/inbound/meta/canje {"ticket": T}` va por el middleware `admin.inbound.strict`: la clave
 * `X-Admin-Api-Key` dice QUÉ cliente es, y el ticket sólo sirve para el cliente que inició la conexión.
 * Doble atadura: sin la clave el ticket no sirve, y la clave de otro comercio no lo canjea.
 *
 * Ningún test sale a Meta: el canje es sólo base de datos.
 */
class MetaCanjeTest extends TestCase
{
    use DatabaseTransactions;

    /** Ruta del canje (contrato C4). */
    const RUTA = '/api/inbound/meta/canje';

    /** Token de prueba guardado cifrado por el callback. */
    const TOKEN = 'EAAB-prueba-token';

    /**
     * Configuración de Meta del admin y reloj normal (los tests de vencimiento lo adelantan).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.meta_clientes.graph_version' => 'v24.0']);
    }

    /**
     * Devuelve el reloj a la hora real, aunque un test lo haya adelantado.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Cliente activo con su clave de entrada (la que el ERP manda en X-Admin-Api-Key).
     *
     * @param  string  $inbound_api_key
     * @return Client
     */
    private function crear_cliente(string $inbound_api_key): Client
    {
        $client                  = new Client();
        $client->name            = 'Cliente ' . Str::random(6);
        $client->company_name    = 'Empresa ' . Str::random(6);
        $client->slug            = 'c-' . Str::lower(Str::random(10));
        $client->api_url         = 'https://ejemplo.test';
        $client->api_key         = 'clave-api-' . Str::random(6);
        $client->inbound_api_key = $inbound_api_key;
        $client->is_active       = true;
        $client->save();

        $api               = new ClientApi();
        $api->client_id    = $client->id;
        $api->url          = 'https://api-' . Str::lower(Str::random(8)) . '.meta-canje.ejemplo.test';
        $api->path         = 'ejemplo/' . Str::random(6);
        $api->hosting_type = 'vps';
        $api->save();

        return $client;
    }

    /**
     * Inserta una conexión de Meta tal como la deja el callback: token cifrado y ticket guardado sólo como hash.
     *
     * @param  Client  $client
     * @param  string  $ticket  El ticket en claro (se guarda su sha256).
     * @param  string  $estado  Estado inicial de la fila.
     * @return int  id de la fila.
     */
    private function crear_conexion(Client $client, string $ticket, string $estado = 'pendiente_canje'): int
    {
        return DB::table('meta_conexiones')->insertGetId([
            'client_id'              => $client->id,
            'host'                   => 'api-' . Str::lower(Str::random(8)) . '.meta-canje.ejemplo.test',
            'meta_user_id'           => '777',
            'meta_user_name'         => 'Usuario de sistema',
            'tipo_token'             => 'SYSTEM_USER',
            'token_expira_at'        => null,
            'scopes'                 => json_encode(['pages_show_list', 'ads_read']),
            'access_token_temporal'  => Crypt::encryptString(self::TOKEN),
            'ticket_hash'            => hash('sha256', $ticket),
            'ticket_expira_at'       => now()->addMinutes(10),
            'estado'                 => $estado,
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);
    }

    /**
     * Pega al canje como lo haría el ERP.
     *
     * @param  array        $cuerpo
     * @param  string|null  $clave  Valor de X-Admin-Api-Key (null = sin cabecera).
     * @return \Illuminate\Testing\TestResponse
     */
    private function canjear(array $cuerpo, ?string $clave)
    {
        $cabeceras = ['Accept' => 'application/json'];
        if ($clave !== null) {
            $cabeceras['X-Admin-Api-Key'] = $clave;
        }

        return $this->postJson(self::RUTA, $cuerpo, $cabeceras);
    }

    /**
     * CA4: el canje devuelve el token con el contrato exacto, lo borra del admin y sólo funciona una vez.
     *
     * @return void
     */
    public function test_canje_devuelve_el_token_una_sola_vez(): void
    {
        $client = $this->crear_cliente('clave-canje-' . Str::random(10));
        $ticket = Str::random(64);
        $id     = $this->crear_conexion($client, $ticket);

        $this->canjear(['ticket' => $ticket], $client->inbound_api_key)
            ->assertStatus(200)
            ->assertExactJson([
                'ok'            => true,
                'access_token'  => self::TOKEN,
                'token_type'    => 'SYSTEM_USER',
                'expires_at'    => null,
                'meta_user_id'  => '777',
                'meta_user_name' => 'Usuario de sistema',
                'scopes'        => ['pages_show_list', 'ads_read'],
                'graph_version' => 'v24.0',
            ]);

        // El admin no se queda con el token: queda activa, con la hora del canje.
        $fila = DB::table('meta_conexiones')->where('id', $id)->first();
        $this->assertNull($fila->access_token_temporal);
        $this->assertSame('activa', $fila->estado);
        $this->assertNotNull($fila->canjeada_at);

        // Segundo canje con el mismo ticket y la clave correcta: ya no existe.
        $this->canjear(['ticket' => $ticket], $client->inbound_api_key)
            ->assertStatus(404)
            ->assertExactJson(['error' => 'ticket_invalido_o_vencido']);
    }

    /**
     * CA4: la clave de OTRO cliente no canjea el ticket ni lo consume: el dueño lo sigue pudiendo canjear.
     *
     * @return void
     */
    public function test_canje_con_clave_de_otro_cliente_no_consume(): void
    {
        $dueno  = $this->crear_cliente('clave-dueno-' . Str::random(10));
        $otro   = $this->crear_cliente('clave-otro-' . Str::random(10));
        $ticket = Str::random(64);
        $id     = $this->crear_conexion($dueno, $ticket);

        $this->canjear(['ticket' => $ticket], $otro->inbound_api_key)
            ->assertStatus(404)
            ->assertExactJson(['error' => 'ticket_invalido_o_vencido']);

        $fila = DB::table('meta_conexiones')->where('id', $id)->first();
        $this->assertSame('pendiente_canje', $fila->estado, 'Un canje ajeno no consume el ticket.');
        $this->assertNotNull($fila->access_token_temporal);

        $this->canjear(['ticket' => $ticket], $dueno->inbound_api_key)
            ->assertStatus(200)
            ->assertJsonPath('access_token', self::TOKEN);
    }

    /**
     * CA4: a los 11 minutos el ticket ya no sirve (vence a los 10) y la fila no entrega nada.
     *
     * @return void
     */
    public function test_canje_vencido(): void
    {
        $client = $this->crear_cliente('clave-vence-' . Str::random(10));
        $ticket = Str::random(64);
        $id     = $this->crear_conexion($client, $ticket);

        Carbon::setTestNow(now()->addMinutes(11));

        $this->canjear(['ticket' => $ticket], $client->inbound_api_key)
            ->assertStatus(404)
            ->assertExactJson(['error' => 'ticket_invalido_o_vencido']);

        $this->assertSame('pendiente_canje', DB::table('meta_conexiones')->where('id', $id)->value('estado'));
    }

    /**
     * CA4: sin clave 401; con clave válida pero ticket mal formado 422 `ticket_invalido`.
     *
     * @return void
     */
    public function test_canje_sin_clave_401(): void
    {
        $client = $this->crear_cliente('clave-sin-' . Str::random(10));
        $ticket = Str::random(64);
        $this->crear_conexion($client, $ticket);

        // Sin cabecera.
        $this->canjear(['ticket' => $ticket], null)->assertStatus(401);
        // Con una clave que no es de ningún cliente.
        $this->canjear(['ticket' => $ticket], 'clave-inexistente-' . Str::random(8))->assertStatus(401);

        // Con la clave correcta pero un ticket que no tiene 64 alfanuméricos.
        $this->canjear(['ticket' => 'abc'], $client->inbound_api_key)
            ->assertStatus(422)
            ->assertExactJson(['error' => 'ticket_invalido']);
        $this->canjear([], $client->inbound_api_key)
            ->assertStatus(422)
            ->assertExactJson(['error' => 'ticket_invalido']);
    }

    /**
     * CA4: al canjear, la conexión activa anterior del MISMO cliente pasa a `reemplazada`; la de otro cliente no se toca.
     *
     * @return void
     */
    public function test_canje_reemplaza_la_activa_anterior(): void
    {
        $client = $this->crear_cliente('clave-reemplaza-' . Str::random(10));
        $ajeno  = $this->crear_cliente('clave-ajeno-' . Str::random(10));

        $id_anterior = $this->crear_conexion($client, Str::random(64), 'activa');
        DB::table('meta_conexiones')->where('id', $id_anterior)->update(['access_token_temporal' => null]);
        $id_ajena = $this->crear_conexion($ajeno, Str::random(64), 'activa');

        $ticket = Str::random(64);
        $id_nueva = $this->crear_conexion($client, $ticket);

        $this->canjear(['ticket' => $ticket], $client->inbound_api_key)->assertStatus(200);

        $this->assertSame('reemplazada', DB::table('meta_conexiones')->where('id', $id_anterior)->value('estado'));
        $this->assertSame('activa', DB::table('meta_conexiones')->where('id', $id_nueva)->value('estado'));
        $this->assertSame('activa', DB::table('meta_conexiones')->where('id', $id_ajena)->value('estado'), 'La conexión de otro cliente no se toca.');
    }
}
