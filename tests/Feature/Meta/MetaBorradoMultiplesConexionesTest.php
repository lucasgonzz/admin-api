<?php

namespace Tests\Feature\Meta;

use App\Models\Client;
use App\Models\ClientApi;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ronda 2 de la misión meta-conexion-clientes: la misma persona de Meta puede haber conectado varios comercios,
 * y el borrado de datos / la desautorización tienen que alcanzar a TODAS sus conexiones vigentes, mandar al ERP el
 * `meta_user_id` que ese ERP guardó, y no dejar tokens temporales colgados.
 */
class MetaBorradoMultiplesConexionesTest extends TestCase
{
    use DatabaseTransactions;

    const SECRET = 'secreto-de-prueba-meta';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.meta_clientes.app_secret' => self::SECRET, 'services.meta_clientes.borrado_reintento_dias' => 7]);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Cliente de VPS con su clave de salida.
     *
     * @param  string  $api_key
     * @return array  [Client, host]
     */
    private function crear_cliente(string $api_key): array
    {
        $host = 'api-' . Str::lower(Str::random(8)) . '.meta-multi.ejemplo.test';

        $client                  = new Client();
        $client->name            = 'Cliente ' . Str::random(6);
        $client->company_name    = 'Empresa ' . Str::random(6);
        $client->slug            = 'c-' . Str::lower(Str::random(10));
        $client->api_url         = 'https://ejemplo.test';
        $client->api_key         = $api_key;
        $client->inbound_api_key = 'inbound-' . Str::random(8);
        $client->is_active       = true;
        $client->save();

        $api               = new ClientApi();
        $api->client_id    = $client->id;
        $api->url          = 'https://' . $host;
        $api->path         = 'ejemplo/' . Str::random(6);
        $api->hosting_type = 'vps';
        $api->save();

        return [$client, $host];
    }

    /**
     * @param  Client       $client
     * @param  string       $host
     * @param  string       $meta_user_id
     * @param  string       $estado
     * @param  string|null  $alterno
     * @param  bool         $con_token  Si guarda un token temporal cifrado y un ticket.
     * @param  mixed        $ticket_expira_at
     * @return int
     */
    private function crear_conexion(Client $client, string $host, string $meta_user_id, string $estado, ?string $alterno = null, bool $con_token = false, $ticket_expira_at = null): int
    {
        return DB::table('meta_conexiones')->insertGetId([
            'client_id'             => $client->id,
            'host'                  => $host,
            'meta_user_id'          => $meta_user_id,
            'meta_user_id_alterno'  => $alterno,
            'meta_user_name'        => 'Nombre guardado',
            'scopes'                => json_encode(['ads_read']),
            'tipo_token'            => 'SYSTEM_USER',
            'access_token_temporal' => $con_token ? Crypt::encryptString('EAAB-pendiente') : null,
            'ticket_hash'           => $con_token ? hash('sha256', Str::random(64)) : null,
            'ticket_expira_at'      => $ticket_expira_at,
            'estado'                => $estado,
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);
    }

    /**
     * @param  array   $payload
     * @param  string  $algoritmo
     * @return string
     */
    private function signed_request(array $payload, $algoritmo = 'HMAC-SHA256'): string
    {
        $payload['algorithm'] = $algoritmo;
        $codificado           = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
        $firma                = hash_hmac('sha256', $codificado, self::SECRET, true);

        return rtrim(strtr(base64_encode($firma), '+/', '-_'), '=') . '.' . $codificado;
    }

    /**
     * @param  string  $host
     * @return string
     */
    private function url_erp(string $host): string
    {
        return 'https://' . $host . '/api/admin-sync/meta/conexion';
    }

    /**
     * Dos comercios con la misma persona: dos DELETE, cada uno con SU clave y el meta_user_id que guardó esa conexión.
     *
     * @return void
     */
    public function test_dos_clientes_con_la_misma_persona_reciben_su_orden(): void
    {
        [$a, $host_a] = $this->crear_cliente('clave-a-' . Str::random(6));
        [$b, $host_b] = $this->crear_cliente('clave-b-' . Str::random(6));
        // A guardó el id del usuario del sistema "777" (la persona es "555"); B guardó directamente "555".
        $this->crear_conexion($a, $host_a, '777', 'activa', '555');
        $this->crear_conexion($b, $host_b, '555', 'activa');
        Http::fake([
            $this->url_erp($host_a) => Http::response(['ok' => true, 'borrada' => true], 200),
            $this->url_erp($host_b) => Http::response(['ok' => true, 'borrada' => true], 200),
        ]);

        $respuesta = $this->post('/api/meta/borrado-de-datos', ['signed_request' => $this->signed_request(['user_id' => '555'])]);
        $respuesta->assertStatus(200);
        $codigo = $respuesta->json('confirmation_code');

        Http::assertSentCount(2);
        Http::assertSent(function (Request $request) use ($host_a, $a) {
            return $request->method() === 'DELETE' && $request->url() === $this->url_erp($host_a)
                && $request->hasHeader('X-Admin-Api-Key', $a->api_key)
                && json_decode($request->body(), true) === ['meta_user_id' => '777', 'motivo' => 'borrado_de_datos'];
        });
        Http::assertSent(function (Request $request) use ($host_b, $b) {
            return $request->method() === 'DELETE' && $request->url() === $this->url_erp($host_b)
                && $request->hasHeader('X-Admin-Api-Key', $b->api_key)
                && json_decode($request->body(), true) === ['meta_user_id' => '555', 'motivo' => 'borrado_de_datos'];
        });

        $this->assertSame(2, DB::table('meta_borrados')->where('codigo', $codigo)->where('estado', 'hecho')->count());
        $this->getJson('/api/meta/borrado-de-datos/' . $codigo)->assertStatus(200)->assertJsonPath('estado', 'hecho');
        // El admin no conserva nombre ni permisos de esa persona.
        $this->assertNull(DB::table('meta_conexiones')->where('client_id', $a->id)->value('meta_user_name'));
        $this->assertNull(DB::table('meta_conexiones')->where('client_id', $b->id)->value('scopes'));
    }

    /**
     * Si un ERP falla, el estado agregado es `fallido` y el reintento sólo toca la orden pendiente.
     *
     * @return void
     */
    public function test_si_un_erp_falla_el_reintento_solo_toma_el_pendiente(): void
    {
        [$a, $host_a] = $this->crear_cliente('clave-a-' . Str::random(6));
        [$b, $host_b] = $this->crear_cliente('clave-b-' . Str::random(6));
        $this->crear_conexion($a, $host_a, '555', 'activa');
        $this->crear_conexion($b, $host_b, '555', 'activa');
        Http::fake([
            $this->url_erp($host_a) => Http::response(['ok' => true], 200),
            $this->url_erp($host_b) => Http::response(['message' => 'no'], 500),
        ]);

        $codigo = $this->post('/api/meta/borrado-de-datos', ['signed_request' => $this->signed_request(['user_id' => '555'])])->json('confirmation_code');
        $this->getJson('/api/meta/borrado-de-datos/' . $codigo)->assertJsonPath('estado', 'fallido');

        Http::swap(new \Tests\Fakes\HttpFactorySinSalida());
        Http::fake([$this->url_erp($host_b) => Http::response(['ok' => true], 200)]);
        Artisan::call('meta:reintentar-borrados');

        Http::assertSentCount(1);
        $this->getJson('/api/meta/borrado-de-datos/' . $codigo)->assertJsonPath('estado', 'hecho');
    }

    /**
     * A activa + B pendiente_canje: el DELETE sólo va a A y el token de B desaparece.
     *
     * @return void
     */
    public function test_pendiente_de_canje_se_invalida_sin_orden_al_erp(): void
    {
        [$a, $host_a] = $this->crear_cliente('clave-a-' . Str::random(6));
        [$b, $host_b] = $this->crear_cliente('clave-b-' . Str::random(6));
        $this->crear_conexion($a, $host_a, '555', 'activa');
        $id_b = $this->crear_conexion($b, $host_b, '555', 'pendiente_canje', null, true, now()->addMinutes(5));
        Http::fake([$this->url_erp($host_a) => Http::response(['ok' => true], 200)]);

        $this->post('/api/meta/borrado-de-datos', ['signed_request' => $this->signed_request(['user_id' => '555'])])->assertStatus(200);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($host_a) {
            return $request->url() === $this->url_erp($host_a);
        });
        $fila = DB::table('meta_conexiones')->where('id', $id_b)->first();
        $this->assertNull($fila->access_token_temporal);
        $this->assertNull($fila->ticket_hash);
        $this->assertSame('borrada', $fila->estado);
    }

    /**
     * La desautorización invalida una pendiente_canje con ticket vigente: el ERP ya no la puede canjear.
     *
     * @return void
     */
    public function test_desautorizacion_invalida_el_ticket_vigente(): void
    {
        [$b, $host_b] = $this->crear_cliente('clave-b-' . Str::random(6));
        $ticket = Str::random(64);
        $id = $this->crear_conexion($b, $host_b, '555', 'pendiente_canje', null, true, now()->addMinutes(5));
        DB::table('meta_conexiones')->where('id', $id)->update(['ticket_hash' => hash('sha256', $ticket)]);
        Http::fake();

        $this->post('/api/meta/desautorizacion', ['signed_request' => $this->signed_request(['user_id' => '555'])])
            ->assertStatus(200)->assertExactJson(['ok' => true]);

        Http::assertNothingSent();
        $this->postJson('/api/inbound/meta/canje', ['ticket' => $ticket], ['X-Admin-Api-Key' => $b->inbound_api_key])
            ->assertStatus(404)->assertExactJson(['error' => 'ticket_invalido_o_vencido']);
        $this->assertNull(DB::table('meta_conexiones')->where('id', $id)->value('access_token_temporal'));
    }

    /**
     * El comando horario purga el token de las pendiente_canje con ticket vencido y deja las vigentes.
     *
     * @return void
     */
    public function test_el_comando_purga_los_tokens_vencidos(): void
    {
        [$a, $host] = $this->crear_cliente('clave-a-' . Str::random(6));
        $vencida = $this->crear_conexion($a, $host, '901', 'pendiente_canje', null, true, now()->subMinutes(1));
        $vigente = $this->crear_conexion($a, $host, '902', 'pendiente_canje', null, true, now()->addMinutes(5));

        Artisan::call('meta:reintentar-borrados');

        $fila = DB::table('meta_conexiones')->where('id', $vencida)->first();
        $this->assertNull($fila->access_token_temporal);
        $this->assertNull($fila->ticket_hash);
        $this->assertNotNull(DB::table('meta_conexiones')->where('id', $vigente)->value('access_token_temporal'));
    }

    /**
     * Un signed_request con `algorithm` o `user_id` que no son texto es un 400, no un 500.
     *
     * @return void
     */
    public function test_signed_request_con_tipos_raros_es_400(): void
    {
        Http::fake();

        $this->post('/api/meta/borrado-de-datos', ['signed_request' => $this->signed_request(['user_id' => '555'], ['HMAC-SHA256'])])
            ->assertStatus(400)->assertExactJson(['error' => 'signed_request_invalido']);
        $this->post('/api/meta/desautorizacion', ['signed_request' => $this->signed_request(['user_id' => ['555']])])
            ->assertStatus(400)->assertExactJson(['error' => 'signed_request_invalido']);
    }
}
