<?php

namespace Tests\Feature\Meta;

use App\Models\Client;
use App\Models\ClientApi;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\TestCase;

/**
 * Callbacks de Meta al admin: borrado de datos y desautorización (misión cruzada meta-conexion-clientes,
 * 10/12/2026, contratos C5 y C6, criterios CA5, CA6 y CA7).
 *
 * Meta manda un `signed_request` firmado con el secret de la app (HMAC-SHA256). El admin lo verifica, busca
 * la conexión por `meta_user_id`, registra `meta_borrados` y ORDENA al ERP del cliente que borre su copia:
 * `DELETE <base ERP>/api/admin-sync/meta/conexion` con `X-Admin-Api-Key: clients.api_key`.
 *
 * El ERP se falsea con Http::fake: ningún test sale a Meta ni a un ERP real. Con `QUEUE_CONNECTION=sync`
 * la orden al ERP corre después de responder (`dispatchAfterResponse`): el kernel de pruebas la dispara al terminar.
 */
class MetaBorradoDeDatosTest extends TestCase
{
    use DatabaseTransactions;

    /** Ruta a la que pega Meta (contrato C5). */
    const RUTA_BORRADO = '/api/meta/borrado-de-datos';

    /** Ruta de desautorización (contrato C5). */
    const RUTA_DESAUTORIZACION = '/api/meta/desautorizacion';

    /** Secret de la app de prueba con el que se firma el signed_request. */
    const SECRET = 'secreto-de-prueba-meta';

    /**
     * Configuración de Meta del admin para los tests.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_clientes.app_secret'             => self::SECRET,
            'services.meta_clientes.borrado_reintento_dias' => 7,
        ]);
    }

    /**
     * Devuelve el reloj a la hora real.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Cliente de VPS (su base es `https://<host>`, sin /public) con su clave de salida `api_key`.
     *
     * @param  string  $api_key  La clave que el admin manda al ERP en X-Admin-Api-Key.
     * @return array  [Client, string host]
     */
    private function crear_cliente(string $api_key): array
    {
        $host = 'api-' . Str::lower(Str::random(8)) . '.meta-borrado.ejemplo.test';

        $client                  = new Client();
        $client->name            = 'Cliente ' . Str::random(6);
        $client->company_name    = 'Empresa ' . Str::random(6);
        $client->slug            = 'c-' . Str::lower(Str::random(10));
        $client->api_url         = 'https://ejemplo.test';
        $client->api_key         = $api_key;
        $client->inbound_api_key = 'clave-inbound-' . Str::random(6);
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
     * Inserta una conexión de Meta del cliente.
     *
     * @param  Client       $client
     * @param  string       $host
     * @param  string       $meta_user_id
     * @param  string       $estado
     * @param  string|null  $alterno  meta_user_id_alterno (R1 del plan).
     * @return int  id de la fila.
     */
    private function crear_conexion(Client $client, string $host, string $meta_user_id, string $estado = 'activa', ?string $alterno = null): int
    {
        return DB::table('meta_conexiones')->insertGetId([
            'client_id'            => $client->id,
            'host'                 => $host,
            'meta_user_id'         => $meta_user_id,
            'meta_user_id_alterno' => $alterno,
            'tipo_token'           => 'SYSTEM_USER',
            'estado'               => $estado,
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);
    }

    /**
     * Arma un `signed_request` de Meta: `base64url(firma).base64url(payload)`, con la firma sobre el payload codificado.
     *
     * @param  array   $payload  Contenido (sin `algorithm`: se agrega acá).
     * @param  string  $secret   Secret con el que se firma.
     * @param  string  $algoritmo  Valor del campo `algorithm` del payload.
     * @return string
     */
    private function signed_request(array $payload, string $secret = self::SECRET, string $algoritmo = 'HMAC-SHA256'): string
    {
        $payload['algorithm'] = $algoritmo;
        $payload_codificado   = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
        $firma                = hash_hmac('sha256', $payload_codificado, $secret, true);

        return rtrim(strtr(base64_encode($firma), '+/', '-_'), '=') . '.' . $payload_codificado;
    }

    /**
     * Url exacta de la orden de borrado al ERP del cliente (contrato C6).
     *
     * @param  string  $host
     * @return string
     */
    private function url_del_erp(string $host): string
    {
        return 'https://' . $host . '/api/admin-sync/meta/conexion';
    }

    /**
     * Falsea la respuesta del ERP a la orden de borrado.
     *
     * @param  string  $host
     * @param  int     $status
     * @param  array   $cuerpo
     * @return void
     */
    private function fake_erp(string $host, int $status, array $cuerpo): void
    {
        Http::fake([$this->url_del_erp($host) => Http::response($cuerpo, $status)]);
    }

    /**
     * Cantidad de filas de `meta_borrados`.
     *
     * @return int
     */
    private function borrados(): int
    {
        return DB::table('meta_borrados')->count();
    }

    /**
     * CA5: un borrado válido registra, ordena al ERP con el contrato exacto y queda `hecho`.
     *
     * @return void
     */
    public function test_borrado_valido_registra_y_ordena_al_erp(): void
    {
        [$client, $host] = $this->crear_cliente('clave-api-del-comercio');
        $id_conexion = $this->crear_conexion($client, $host, '777');
        $this->fake_erp($host, 200, ['ok' => true, 'borrada' => true, 'publicaciones_canceladas' => 0]);

        $respuesta = $this->post(self::RUTA_BORRADO, ['signed_request' => $this->signed_request(['user_id' => '777'])]);

        $respuesta->assertStatus(200);
        $codigo = $respuesta->json('confirmation_code');
        $this->assertNotEmpty($codigo);
        $this->assertSame(rtrim(config('app.url'), '/') . '/api/meta/borrado-de-datos/' . $codigo, $respuesta->json('url'));
        $this->assertSame(['url', 'confirmation_code'], array_keys($respuesta->json()));

        // El registro: motivo, usuario, conexión y estado final.
        $fila = DB::table('meta_borrados')->where('codigo', $codigo)->first();
        $this->assertNotNull($fila);
        $this->assertSame('borrado_de_datos', $fila->motivo);
        $this->assertSame('777', $fila->meta_user_id);
        $this->assertEquals($id_conexion, $fila->meta_conexion_id);
        $this->assertSame('hecho', $fila->estado);

        // La orden al ERP: método, URL, clave del comercio y cuerpo exactos.
        $url_esperada = $this->url_del_erp($host);
        Http::assertSent(function (Request $request) use ($url_esperada) {
            return $request->method() === 'DELETE'
                && $request->url() === $url_esperada
                && $request->hasHeader('X-Admin-Api-Key', 'clave-api-del-comercio')
                && json_decode($request->body(), true) === ['meta_user_id' => '777', 'motivo' => 'borrado_de_datos'];
        });
        Http::assertSentCount(1);
    }

    /**
     * R1: si el borrado trae el id de la persona (alterno) y no el del usuario del sistema, también encuentra la conexión.
     *
     * @return void
     */
    public function test_borrado_encuentra_la_conexion_por_el_id_alterno(): void
    {
        [$client, $host] = $this->crear_cliente('clave-api-alterna');
        $this->crear_conexion($client, $host, '777', 'activa', '555');
        $this->fake_erp($host, 200, ['ok' => true, 'borrada' => true, 'publicaciones_canceladas' => 0]);

        $respuesta = $this->post(self::RUTA_BORRADO, ['signed_request' => $this->signed_request(['user_id' => '555'])]);

        $respuesta->assertStatus(200);
        $this->assertSame('hecho', DB::table('meta_borrados')->where('codigo', $respuesta->json('confirmation_code'))->value('estado'));
        Http::assertSent(function (Request $request) use ($host) {
            return $request->method() === 'DELETE' && $request->url() === $this->url_del_erp($host);
        });
    }

    /**
     * CA5: firma inválida, `algorithm` distinto o basura → 400, sin fila y sin pedido al ERP.
     *
     * @return void
     */
    public function test_firma_invalida_400(): void
    {
        [$client, $host] = $this->crear_cliente('clave-api-firma');
        $this->crear_conexion($client, $host, '777');
        Http::fake();
        $antes = $this->borrados();

        $invalidos = [
            'firmado con otro secret' => $this->signed_request(['user_id' => '777'], 'otro-secret'),
            'algorithm distinto'      => $this->signed_request(['user_id' => '777'], self::SECRET, 'HMAC-SHA1'),
            'sin punto'               => 'basura-sin-punto',
            'payload que no es json'  => 'abc.def',
        ];

        foreach ($invalidos as $motivo => $signed_request) {
            $this->post(self::RUTA_BORRADO, ['signed_request' => $signed_request])
                ->assertStatus(400)
                ->assertExactJson(['error' => 'signed_request_invalido']);
        }

        // Sin el campo.
        $this->post(self::RUTA_BORRADO, [])->assertStatus(400)->assertExactJson(['error' => 'signed_request_invalido']);

        $this->assertSame($antes, $this->borrados(), 'Un pedido inválido no registra nada.');
        Http::assertNothingSent();
    }

    /**
     * CA5: un `user_id` sin conexión devuelve igual el código a Meta, queda `sin_conexion` y no se molesta al ERP.
     *
     * @return void
     */
    public function test_usuario_sin_conexion(): void
    {
        Http::fake();

        $respuesta = $this->post(self::RUTA_BORRADO, ['signed_request' => $this->signed_request(['user_id' => '888-sin-conexion'])]);

        $respuesta->assertStatus(200);
        $codigo = $respuesta->json('confirmation_code');
        $this->assertNotEmpty($codigo);
        $fila = DB::table('meta_borrados')->where('codigo', $codigo)->first();
        $this->assertNotNull($fila);
        $this->assertSame('sin_conexion', $fila->estado);
        $this->assertSame('888-sin-conexion', $fila->meta_user_id);
        Http::assertNothingSent();
    }

    /**
     * CA5: la página de estado muestra lo que pasó con el pedido, y un código desconocido da 404.
     *
     * @return void
     */
    public function test_estado_del_borrado(): void
    {
        [$client, $host] = $this->crear_cliente('clave-api-estado');
        $this->crear_conexion($client, $host, '777');
        $this->fake_erp($host, 200, ['ok' => true, 'borrada' => true, 'publicaciones_canceladas' => 0]);

        $codigo = $this->post(self::RUTA_BORRADO, ['signed_request' => $this->signed_request(['user_id' => '777'])])
            ->assertStatus(200)
            ->json('confirmation_code');

        $respuesta = $this->getJson(self::RUTA_BORRADO . '/' . $codigo);

        $respuesta->assertStatus(200)
            ->assertJsonPath('confirmation_code', $codigo)
            ->assertJsonPath('estado', 'hecho')
            ->assertJsonStructure(['confirmation_code', 'estado', 'actualizado_at']);

        $this->getJson(self::RUTA_BORRADO . '/' . Str::random(40))->assertStatus(404);
    }

    /**
     * CA6: la desautorización marca la conexión y ordena al ERP con motivo `desautorizacion`.
     *
     * @return void
     */
    public function test_desautorizacion_marca_y_ordena_al_erp(): void
    {
        [$client, $host] = $this->crear_cliente('clave-api-desautoriza');
        $id_conexion = $this->crear_conexion($client, $host, '777');
        $this->fake_erp($host, 200, ['ok' => true, 'borrada' => true, 'publicaciones_canceladas' => 0]);

        $this->post(self::RUTA_DESAUTORIZACION, ['signed_request' => $this->signed_request(['user_id' => '777'])])
            ->assertStatus(200)
            ->assertExactJson(['ok' => true]);

        $this->assertSame('desautorizada', DB::table('meta_conexiones')->where('id', $id_conexion)->value('estado'));

        $url_esperada = $this->url_del_erp($host);
        Http::assertSent(function (Request $request) use ($url_esperada) {
            return $request->method() === 'DELETE'
                && $request->url() === $url_esperada
                && $request->hasHeader('X-Admin-Api-Key', 'clave-api-desautoriza')
                && json_decode($request->body(), true) === ['meta_user_id' => '777', 'motivo' => 'desautorizacion'];
        });

        // Firma inválida: 400 y la conexión no se toca.
        $this->post(self::RUTA_DESAUTORIZACION, ['signed_request' => $this->signed_request(['user_id' => '777'], 'otro-secret')])
            ->assertStatus(400)
            ->assertExactJson(['error' => 'signed_request_invalido']);
    }

    /**
     * CA7: si el ERP responde 404 queda `fallido` (intentos 1); el comando reintenta y lo deja `hecho` (intentos 2);
     * lo que lleva más de 7 días no se reintenta; y el comando está agendado cada hora.
     *
     * @return void
     */
    public function test_fallido_se_reintenta_por_comando_hasta_7_dias(): void
    {
        [$client, $host] = $this->crear_cliente('clave-api-reintento');
        $this->crear_conexion($client, $host, '777');
        $this->fake_erp($host, 404, ['message' => 'Not Found']);

        $codigo = $this->post(self::RUTA_BORRADO, ['signed_request' => $this->signed_request(['user_id' => '777'])])
            ->assertStatus(200)
            ->json('confirmation_code');

        $fila = DB::table('meta_borrados')->where('codigo', $codigo)->first();
        $this->assertSame('fallido', $fila->estado);
        $this->assertEquals(1, $fila->intentos);

        // Un borrado fallido de hace 8 días, de otro cliente: fuera de la ventana, no se reintenta.
        [$viejo_client, $viejo_host] = $this->crear_cliente('clave-api-viejo');
        $id_viejo_conexion = $this->crear_conexion($viejo_client, $viejo_host, '999');
        $id_viejo = DB::table('meta_borrados')->insertGetId([
            'codigo'           => Str::random(40),
            'motivo'           => 'borrado_de_datos',
            'meta_user_id'     => '999',
            'meta_conexion_id' => $id_viejo_conexion,
            'estado'           => 'fallido',
            'intentos'         => 1,
            'created_at'       => now()->subDays(8),
            'updated_at'       => now()->subDays(8),
        ]);

        // El ERP ya responde bien: se reinician los fakes (los stubs se acumulan y gana el primero).
        Http::swap(new HttpFactorySinSalida());
        Http::fake([
            $this->url_del_erp($host)       => Http::response(['ok' => true, 'borrada' => true, 'publicaciones_canceladas' => 0], 200),
            $this->url_del_erp($viejo_host) => Http::response(['ok' => true, 'borrada' => true, 'publicaciones_canceladas' => 0], 200),
        ]);

        $this->assertSame(0, Artisan::call('meta:reintentar-borrados'));

        $fila = DB::table('meta_borrados')->where('codigo', $codigo)->first();
        $this->assertSame('hecho', $fila->estado);
        $this->assertEquals(2, $fila->intentos);

        $url_reintentada = $this->url_del_erp($host);
        Http::assertSent(function (Request $request) use ($url_reintentada) {
            return $request->method() === 'DELETE'
                && $request->url() === $url_reintentada
                && json_decode($request->body(), true) === ['meta_user_id' => '777', 'motivo' => 'borrado_de_datos'];
        });

        // El de hace 8 días queda como estaba y no recibió ningún pedido.
        $viejo = DB::table('meta_borrados')->where('id', $id_viejo)->first();
        $this->assertSame('fallido', $viejo->estado);
        $this->assertEquals(1, $viejo->intentos);
        $url_vieja = $this->url_del_erp($viejo_host);
        Http::assertNotSent(function (Request $request) use ($url_vieja) {
            return $request->url() === $url_vieja;
        });

        // El Kernel agenda el comando cada hora.
        $eventos = app(\Illuminate\Console\Scheduling\Schedule::class)->events();
        $agendados = array_values(array_filter($eventos, function ($evento) {
            return strpos((string) $evento->command, 'meta:reintentar-borrados') !== false;
        }));
        $this->assertCount(1, $agendados, 'meta:reintentar-borrados tiene que estar agendado una vez.');
        $this->assertSame('0 * * * *', $agendados[0]->expression);
    }
}
