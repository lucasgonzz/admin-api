<?php

namespace Tests\Feature\Meta;

use App\Models\Client;
use App\Models\ClientApi;
use App\Models\Demo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\TestCase;

/**
 * Conexión de Facebook e Instagram de los clientes: tramo del admin que arma el diálogo de Meta y
 * recibe el callback (misión cruzada meta-conexion-clientes, 10/12/2026, contrato C2).
 *
 * Qué fija (criterios CA1, CA2 y CA3 del plan):
 *  - `GET /api/meta/conectar?state=<64>_<host>` redirige al diálogo de Login for Business con la
 *    configuración del admin (app, config_id, redirect_uri), y sólo si el host está registrado en
 *    `client_apis` (nunca en `demos`: no tienen `inbound_api_key` con la que canjear).
 *  - `GET /api/meta/callback` canjea el `code` con el secret (que vive SÓLO en el admin), guarda el token
 *    CIFRADO con un ticket de un solo uso y devuelve el navegador al ERP del cliente con `state` y `ticket`.
 *  - Nada sensible (code, token, secret) llega al log ni a la URL de retorno.
 *
 * Ningún test sale a Meta: todo pedido a Graph va con Http::fake (y el TestCase base frena cualquiera que no).
 */
class MetaConexionOAuthTest extends TestCase
{
    use DatabaseTransactions;

    /** Ruta pública que arma el diálogo de Meta (contrato C2). */
    const RUTA_CONECTAR = '/api/meta/conectar';

    /** Ruta pública a la que vuelve Meta con el code (contrato C2). */
    const RUTA_CALLBACK = '/api/meta/callback';

    /** Ruta WEB del ERP a la que el admin devuelve al navegador (contrato C3). */
    const RUTA_ERP = '/platform-connector/meta/callback';

    /** Token que devuelve el canje de prueba. */
    const TOKEN = 'EAAB-prueba-token';

    /** Secret de la app de prueba (nunca debe aparecer en log ni en la URL de retorno). */
    const SECRET = 'secreto-de-prueba-meta';

    /**
     * Configuración de Meta del admin para los tests (misma que usa el criterio CA1).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_clientes.app_id'          => '111',
            'services.meta_clientes.app_secret'      => self::SECRET,
            'services.meta_clientes.login_config_id' => '222',
            'services.meta_clientes.redirect_uri'    => 'https://api-admin.test/api/meta/callback',
            'services.meta_clientes.graph_version'   => 'v24.0',
        ]);
    }

    /**
     * Cliente con una ClientApi de un hosting dado.
     *
     * @param  string       $host              Host de la API (sin esquema).
     * @param  string       $hosting_type      'shared_hosting' | 'vps'
     * @param  string|null  $inbound_api_key   Clave con la que el ERP le habla al admin (null = sin credencial).
     * @return ClientApi
     */
    private function crear_api(string $host, string $hosting_type, ?string $inbound_api_key = 'clave-inbound'): ClientApi
    {
        $client                  = new Client();
        $client->name            = 'Cliente ' . Str::random(6);
        $client->company_name    = 'Empresa ' . Str::random(6);
        $client->slug            = 'c-' . Str::lower(Str::random(10));
        $client->api_url         = 'https://ejemplo.test';
        $client->api_key         = 'clave-api';
        $client->inbound_api_key = $inbound_api_key;
        $client->is_active       = true;
        $client->save();

        $api               = new ClientApi();
        $api->client_id    = $client->id;
        $api->url          = 'https://' . $host;
        $api->path         = 'ejemplo/' . Str::random(6);
        $api->hosting_type = $hosting_type;
        $api->save();

        return $api;
    }

    /**
     * Demo cuya API vive en el host dado (no es un cliente: el flujo no la acepta).
     *
     * @param  string  $erp_api_url
     * @return Demo
     */
    private function crear_demo(string $erp_api_url): Demo
    {
        $demo                    = new Demo();
        $demo->uuid              = (string) Str::uuid();
        $demo->erp_spa_url       = 'https://spa-' . Str::lower(Str::random(6)) . '.ejemplo.test';
        $demo->erp_api_url       = $erp_api_url;
        $demo->ecommerce_spa_url = 'https://tienda-' . Str::lower(Str::random(6)) . '.ejemplo.test';
        $demo->ecommerce_api_url = 'https://api-tienda-' . Str::lower(Str::random(6)) . '.ejemplo.test';
        $demo->erp_hosting_type  = 'shared_hosting';
        $demo->save();

        return $demo;
    }

    /**
     * Host único para que nada de la base de testing se cruce con el del test.
     *
     * @return string
     */
    private function host_unico(): string
    {
        return 'api-' . Str::lower(Str::random(8)) . '.meta.ejemplo.test';
    }

    /**
     * 64 alfanuméricos, como el state que guarda OauthState en el ERP.
     *
     * @return string
     */
    private function aleatorio(): string
    {
        return Str::random(64);
    }

    /**
     * Parte la URL de `Location` en [base sin query, query parseada].
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return array
     */
    private function destino($respuesta): array
    {
        $location = $respuesta->headers->get('Location');
        $this->assertNotNull($location, 'Se esperaba una redirección con Location.');

        $partes = explode('?', $location, 2);
        parse_str(isset($partes[1]) ? $partes[1] : '', $query);

        return [$partes[0], $query];
    }

    /**
     * Cabeceras que lleva TODA respuesta de las rutas públicas de Meta (contrato C2).
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return void
     */
    private function assert_cabeceras_privadas($respuesta): void
    {
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-referrer', (string) $respuesta->headers->get('Referrer-Policy'));
    }

    /**
     * Un 422 HTML sin redirección: la forma de todo rechazo por state u host inválido.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return void
     */
    private function assert_rechazo($respuesta): void
    {
        $respuesta->assertStatus(422);
        $this->assertNull($respuesta->headers->get('Location'), 'Un rechazo no puede traer Location.');
        $this->assertStringContainsString('text/html', (string) $respuesta->headers->get('Content-Type'));
        $this->assert_cabeceras_privadas($respuesta);
    }

    /**
     * Falsea los tres pedidos a Graph del canje (token, debug_token y /me) con los valores del plan.
     *
     * @return void
     */
    private function fake_graph_canje_ok(): void
    {
        Http::fake([
            'graph.facebook.com/v24.0/oauth/access_token*' => Http::response(['access_token' => self::TOKEN, 'token_type' => 'bearer'], 200),
            'graph.facebook.com/v24.0/debug_token*'        => Http::response(['data' => ['type' => 'SYSTEM_USER', 'expires_at' => 0, 'scopes' => ['pages_show_list', 'ads_read']]], 200),
            'graph.facebook.com/v24.0/me*'                 => Http::response(['id' => '777', 'name' => 'Usuario de sistema'], 200),
        ]);
    }

    /**
     * Cantidad de filas de `meta_conexiones` de un cliente.
     *
     * @param  int  $client_id
     * @return int
     */
    private function filas_de(int $client_id): int
    {
        return DB::table('meta_conexiones')->where('client_id', $client_id)->count();
    }

    /**
     * CA1: el diálogo de Meta sale con la configuración exacta del admin y el state tal cual vino.
     *
     * @return void
     */
    public function test_conectar_redirige_al_dialogo_con_la_configuracion(): void
    {
        $host = $this->host_unico();
        $this->crear_api($host, 'vps');
        $state = $this->aleatorio() . '_' . $host;

        $respuesta = $this->get(self::RUTA_CONECTAR . '?' . http_build_query(['state' => $state]));

        $respuesta->assertStatus(302);
        [$base, $query] = $this->destino($respuesta);
        $this->assertSame('https://www.facebook.com/v24.0/dialog/oauth', $base);
        $this->assertEquals([
            'client_id'                    => '111',
            'config_id'                    => '222',
            'redirect_uri'                 => 'https://api-admin.test/api/meta/callback',
            'state'                        => $state,
            'response_type'                => 'code',
            'override_default_response_type' => 'true',
        ], $query);
        $this->assert_cabeceras_privadas($respuesta);
        $this->assertStringNotContainsString(self::SECRET, (string) $respuesta->headers->get('Location'));
    }

    /**
     * CA1: host sin registrar, host que sólo existe en `demos` o state mal formado → 422 HTML sin Location.
     *
     * @return void
     */
    public function test_conectar_rechaza_host_no_registrado_o_demo(): void
    {
        $host_cliente = $this->host_unico();
        $this->crear_api($host_cliente, 'vps');
        $host_demo = $this->host_unico();
        $this->crear_demo('https://' . $host_demo . '/public');
        $random = $this->aleatorio();

        // Host que no está en la base.
        $this->assert_rechazo($this->get(self::RUTA_CONECTAR . '?' . http_build_query(['state' => $random . '_otro-' . $host_cliente])));
        // Host que sólo es de una demo: las demos no tienen inbound_api_key.
        $this->assert_rechazo($this->get(self::RUTA_CONECTAR . '?' . http_build_query(['state' => $random . '_' . $host_demo])));
        // Host de ataque pegado al de un cliente registrado.
        $this->assert_rechazo($this->get(self::RUTA_CONECTAR . '?' . http_build_query(['state' => $random . '_' . $host_cliente . '@evil.com'])));
        // Sin sufijo de host.
        $this->assert_rechazo($this->get(self::RUTA_CONECTAR . '?' . http_build_query(['state' => $random])));
        // Aleatorio de largo incorrecto.
        $this->assert_rechazo($this->get(self::RUTA_CONECTAR . '?' . http_build_query(['state' => substr($random, 0, 63) . '_' . $host_cliente])));
        // Sin state.
        $this->assert_rechazo($this->get(self::RUTA_CONECTAR));
    }

    /**
     * CA1: si falta app_id, config_id o secret el admin responde 503 HTML y no redirige a ningún lado.
     *
     * @return void
     */
    public function test_conectar_sin_configuracion_responde_503(): void
    {
        $host = $this->host_unico();
        $this->crear_api($host, 'vps');
        $state = $this->aleatorio() . '_' . $host;

        foreach (['app_id', 'login_config_id', 'app_secret'] as $clave) {
            config(['services.meta_clientes.' . $clave => null]);

            $respuesta = $this->get(self::RUTA_CONECTAR . '?' . http_build_query(['state' => $state]));

            $respuesta->assertStatus(503);
            $this->assertNull($respuesta->headers->get('Location'), 'Sin ' . $clave . ' no se redirige.');
            $this->assertStringContainsString('text/html', (string) $respuesta->headers->get('Content-Type'));

            // Se restituye lo que se anuló para probar la siguiente clave por separado.
            $this->restituir_configuracion_meta();
        }
    }

    /**
     * Restituye la configuración de Meta del admin (la usa el test que anula las claves de a una).
     *
     * @return void
     */
    private function restituir_configuracion_meta(): void
    {
        config([
            'services.meta_clientes.app_id'          => '111',
            'services.meta_clientes.app_secret'      => self::SECRET,
            'services.meta_clientes.login_config_id' => '222',
        ]);
    }

    /**
     * CA2: el callback canjea el code, guarda el token cifrado con su ticket y devuelve al navegador al ERP.
     *
     * @return void
     */
    public function test_callback_canjea_y_redirige_al_erp_con_ticket(): void
    {
        $host = $this->host_unico();
        $api  = $this->crear_api($host, 'vps');
        $random = $this->aleatorio();
        $this->fake_graph_canje_ok();

        $respuesta = $this->get(self::RUTA_CALLBACK . '?' . http_build_query(['code' => 'CODE', 'state' => $random . '_' . $host]));

        $respuesta->assertStatus(302);
        [$base, $query] = $this->destino($respuesta);
        $this->assertSame('https://' . $host . self::RUTA_ERP, $base);
        $this->assertSame(['state', 'ticket'], array_keys($query), 'Sólo viajan state y ticket al ERP.');
        $this->assertSame($random, $query['state']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{64}$/', $query['ticket']);
        $this->assert_cabeceras_privadas($respuesta);

        // Lo que viaja en la URL de retorno no incluye ni el token, ni el code ni el secret.
        $location = (string) $respuesta->headers->get('Location');
        $this->assertStringNotContainsString(self::TOKEN, $location);
        $this->assertStringNotContainsString('code=', $location);
        $this->assertStringNotContainsString(self::SECRET, $location);

        // La fila: una sola, pendiente de canje, con el ticket guardado sólo como hash.
        $this->assertSame(1, $this->filas_de($api->client_id));
        $fila = DB::table('meta_conexiones')->where('client_id', $api->client_id)->first();
        $this->assertSame('pendiente_canje', $fila->estado);
        $this->assertSame('777', $fila->meta_user_id);
        $this->assertSame('SYSTEM_USER', $fila->tipo_token);
        $this->assertNull($fila->token_expira_at);
        $this->assertSame(hash('sha256', $query['ticket']), $fila->ticket_hash);
        $this->assertSame(['pages_show_list', 'ads_read'], json_decode($fila->scopes, true));

        // El token se guarda cifrado: la columna cruda no lo contiene y el modelo lo desencripta.
        $this->assertStringNotContainsString(self::TOKEN, (string) $fila->access_token_temporal);
        $this->assertNotEmpty($fila->access_token_temporal);
        $modelo = \App\Models\MetaConexion::find($fila->id);
        $this->assertSame(self::TOKEN, $modelo->access_token_temporal);

        // El canje de code lleva el secret y el code; viaja por el pedido a Graph, nunca por el navegador.
        Http::assertSent(function (Request $request) {
            if (strpos($request->url(), 'graph.facebook.com/v24.0/oauth/access_token') === false) {
                return false;
            }

            $contenido = $request->url() . ' ' . $request->body();

            return strpos($contenido, self::SECRET) !== false && strpos($contenido, 'CODE') !== false;
        });
    }

    /**
     * CA2: un cliente de shared hosting vuelve al ERP por `/public`.
     *
     * @return void
     */
    public function test_callback_en_shared_vuelve_al_erp_por_public(): void
    {
        $host = $this->host_unico();
        $this->crear_api($host, 'shared_hosting');
        $random = $this->aleatorio();
        $this->fake_graph_canje_ok();

        $respuesta = $this->get(self::RUTA_CALLBACK . '?' . http_build_query(['code' => 'CODE', 'state' => $random . '_' . $host]));

        $respuesta->assertStatus(302);
        [$base] = $this->destino($respuesta);
        $this->assertSame('https://' . $host . '/public' . self::RUTA_ERP, $base);
    }

    /**
     * CA2: ni el code, ni el token, ni el secret quedan en el log del admin, ni en un éxito ni en un fallo.
     *
     * @return void
     */
    public function test_callback_no_loguea_code_token_ni_secret(): void
    {
        $registros = [];
        Event::listen(MessageLogged::class, function (MessageLogged $evento) use (&$registros) {
            $registros[] = $evento->level . ' ' . $evento->message . ' ' . json_encode($evento->context);
        });

        $host = $this->host_unico();
        $this->crear_api($host, 'vps');
        $random = $this->aleatorio();
        $code   = 'CODE-SECRETO-' . Str::random(20);
        $this->fake_graph_canje_ok();

        // Éxito.
        $this->get(self::RUTA_CALLBACK . '?' . http_build_query(['code' => $code, 'state' => $random . '_' . $host]))->assertStatus(302);
        // Host no registrado.
        $this->get(self::RUTA_CALLBACK . '?' . http_build_query(['code' => $code, 'state' => $random . '_otro-' . $host]))->assertStatus(422);

        // Canje fallido (Graph rechaza el code).
        Http::swap(new HttpFactorySinSalida());
        Http::fake(['graph.facebook.com/v24.0/oauth/access_token*' => Http::response(['error' => ['message' => 'Invalid code ' . $code . ' ' . self::TOKEN, 'code' => 100]], 400)]);
        $this->get(self::RUTA_CALLBACK . '?' . http_build_query(['code' => $code, 'state' => $this->aleatorio() . '_' . $host]))->assertStatus(302);

        $todo = implode("\n", $registros);
        $this->assertStringNotContainsString($code, $todo, 'El code no puede estar en el log.');
        $this->assertStringNotContainsString('CODE-SECRETO', $todo);
        $this->assertStringNotContainsString(self::TOKEN, $todo, 'El token no puede estar en el log.');
        $this->assertStringNotContainsString(self::SECRET, $todo, 'El secret no puede estar en el log.');
    }

    /**
     * C2: state de formato inválido o host desconocido en el callback → 422 HTML, sin redirigir ni llamar a Graph.
     *
     * @return void
     */
    public function test_callback_con_state_invalido_responde_422_sin_redirigir(): void
    {
        $host = $this->host_unico();
        $this->crear_api($host, 'vps');

        $this->assert_rechazo($this->get(self::RUTA_CALLBACK . '?' . http_build_query(['code' => 'CODE', 'state' => $this->aleatorio() . '_otro-' . $host])));
        $this->assert_rechazo($this->get(self::RUTA_CALLBACK . '?' . http_build_query(['code' => 'CODE', 'state' => 'corto'])));

        Http::assertNothingSent();
    }

    /**
     * CA3: si el dueño cancela en Meta, el error vuelve al ERP con el mismo state, sin fila y sin tocar Graph.
     *
     * @return void
     */
    public function test_callback_reenvia_access_denied(): void
    {
        $host = $this->host_unico();
        $api  = $this->crear_api($host, 'vps');
        $random = $this->aleatorio();
        Http::fake();

        $respuesta = $this->get(self::RUTA_CALLBACK . '?' . http_build_query([
            'error' => 'access_denied',
            'state' => $random . '_' . $host,
        ]));

        $respuesta->assertStatus(302);
        [$base, $query] = $this->destino($respuesta);
        $this->assertSame('https://' . $host . self::RUTA_ERP, $base);
        $this->assertSame($random, $query['state']);
        $this->assertSame('access_denied', $query['error']);
        $this->assertArrayNotHasKey('ticket', $query);
        $this->assertSame(0, $this->filas_de($api->client_id));
        Http::assertNothingSent();
    }

    /**
     * CA3: si Graph rechaza el canje del code, el ERP recibe `error=canje_fallido` y no queda fila.
     *
     * @return void
     */
    public function test_callback_canje_fallido(): void
    {
        $host = $this->host_unico();
        $api  = $this->crear_api($host, 'vps');
        $random = $this->aleatorio();
        Http::fake([
            'graph.facebook.com/v24.0/oauth/access_token*' => Http::response(['error' => ['message' => 'code vencido', 'code' => 100]], 400),
        ]);

        $respuesta = $this->get(self::RUTA_CALLBACK . '?' . http_build_query(['code' => 'CODE', 'state' => $random . '_' . $host]));

        $respuesta->assertStatus(302);
        [$base, $query] = $this->destino($respuesta);
        $this->assertSame('https://' . $host . self::RUTA_ERP, $base);
        $this->assertSame($random, $query['state']);
        $this->assertSame('canje_fallido', $query['error']);
        $this->assertArrayNotHasKey('ticket', $query);
        $this->assertSame(0, $this->filas_de($api->client_id));
    }

    /**
     * CA3: un cliente sin `inbound_api_key` no puede canjear el ticket después: se corta antes y sin llamar a Graph.
     *
     * @return void
     */
    public function test_callback_cliente_sin_credencial(): void
    {
        $host = $this->host_unico();
        $api  = $this->crear_api($host, 'vps', null);
        $random = $this->aleatorio();
        $this->fake_graph_canje_ok();

        $respuesta = $this->get(self::RUTA_CALLBACK . '?' . http_build_query(['code' => 'CODE', 'state' => $random . '_' . $host]));

        $respuesta->assertStatus(302);
        [$base, $query] = $this->destino($respuesta);
        $this->assertSame('https://' . $host . self::RUTA_ERP, $base);
        $this->assertSame($random, $query['state']);
        $this->assertSame('cliente_sin_credencial', $query['error']);
        $this->assertSame(0, $this->filas_de($api->client_id));
        Http::assertNothingSent();
    }
}
