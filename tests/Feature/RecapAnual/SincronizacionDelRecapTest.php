<?php

namespace Tests\Feature\RecapAnual;

use App\Jobs\SyncClientRecapJob;
use App\Models\Client;
use App\Services\ClientEmpresaApiUrlResolver;
use App\Services\ClientRecapSyncService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

/**
 * El push del recap al sistema del cliente (misión cruzada recap-anual-link, contrato C2).
 *
 * Cubre CA8 del PLAN: `PUT {base}/api/admin-sync/recap-anual` con la clave del cliente, un caso por desenlace, la conexión de
 * la cola, el cambio de estado durante el envío y el comando `recaps:sincronizar`. Todo con `Http::fake`: ningún sistema real.
 */
class SincronizacionDelRecapTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave de ingesta para leer el estado por la ruta de C1. */
    const CLAVE = 'clave-de-prueba-recap-sync';

    /** Clave del cliente (la que viaja en X-Admin-Api-Key): no puede aparecer jamás en un log ni en un mensaje. */
    const CLAVE_DEL_CLIENTE = 'clave-secreta-del-cliente-QW81';

    /** Origen público de los links en estos tests. */
    const ORIGEN = 'https://api-admin.ejemplo.test';

    /**
     * Fija el origen del link y la clave de ingesta.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.claude_task_ingest.key' => self::CLAVE]);
        config(['services.recap.public_url' => self::ORIGEN]);
    }

    /**
     * Cliente del admin listo para recibir el push.
     *
     * @param array $cambios Columnas a pisar (api_key, api_url, user_id, is_active…).
     *
     * @return Client
     */
    private function crear_cliente(array $cambios = []): Client
    {
        $client                  = new Client();
        $client->name            = 'Ferreteria Aurora';
        $client->company_name    = 'Empresa Ferreteria Aurora';
        $client->slug            = 'ferreteria-aurora-' . Str::random(8);
        $client->api_url         = 'https://ejemplo.test';
        $client->api_key         = self::CLAVE_DEL_CLIENTE;
        $client->inbound_api_key = 'clave-inbound';
        $client->is_active       = true;
        $client->user_id         = 7100;
        foreach ($cambios as $columna => $valor) {
            $client->{$columna} = $valor;
        }
        $client->save();

        return $client;
    }

    /**
     * Inserta una fila de recap directo en la base (independiente de la ruta de publicación).
     *
     * @param Client $client  Cliente dueño.
     * @param array  $cambios Columnas a pisar.
     *
     * @return int Id de la fila.
     */
    private function crear_recap(Client $client, array $cambios = []): int
    {
        $fila = array_merge([
            'client_id'        => $client->id,
            'year'             => 2026,
            'display_name'     => 'Ferreteria Aurora',
            'token'            => Str::random(24),
            'file_path'        => 'recaps/' . Str::random(40) . '.html',
            'file_bytes'       => 1234,
            'published_at'     => '2026-12-27 09:00:00',
            'first_viewed_at'  => null,
            'last_viewed_at'   => null,
            'views_count'      => 0,
            'state_version'    => 3,
            'synced_version'   => 0,
            'created_at'       => '2026-12-27 09:00:00',
            'updated_at'       => '2026-12-27 09:00:00',
        ], $cambios);

        return (int) DB::table('client_recaps')->insertGetId($fila);
    }

    /**
     * La fila de recap actual.
     *
     * @param int $id Id de la fila.
     *
     * @return object
     */
    private function fila(int $id)
    {
        return DB::table('client_recaps')->where('id', $id)->first();
    }

    /**
     * Corre el job como lo haría el worker: con el servicio inyectado.
     *
     * @param int $id Id de la fila de recap.
     *
     * @return void
     */
    private function correr_el_job(int $id): void
    {
        (new SyncClientRecapJob($id))->handle(app(ClientRecapSyncService::class));
    }

    /**
     * URL del empresa-api del cliente para el push, resuelta como la resuelve el admin.
     *
     * @param Client $client Cliente.
     *
     * @return string
     */
    private function url_del_push(Client $client): string
    {
        return (new ClientEmpresaApiUrlResolver())->admin_sync_url($client, 'api/admin-sync/recap-anual');
    }

    /* ------------------------------------------------------------------------------------------
     | El cuerpo exacto de C2
     |----------------------------------------------------------------------------------------- */

    /**
     * 200: manda exactamente el cuerpo de C2 por PUT, con la clave del cliente, y deja el recap al día.
     *
     * @return void
     */
    public function test_el_push_manda_el_cuerpo_de_c2_y_queda_al_dia(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'applied' => true], 200)]);
        $client = $this->crear_cliente();
        $token  = Str::random(24);
        $id     = $this->crear_recap($client, ['token' => $token, 'first_viewed_at' => '2026-12-28 10:15:00', 'state_version' => 3]);

        $this->correr_el_job($id);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($client, $token) {
            $this->assertSame('PUT', $request->method());
            $this->assertSame($this->url_del_push($client), $request->url());
            $this->assertStringEndsWith('/api/admin-sync/recap-anual', $request->url());
            $this->assertSame(self::CLAVE_DEL_CLIENTE, $request->header('X-Admin-Api-Key')[0]);
            $this->assertEquals([
                'owner_user_id' => 7100,
                'year'          => 2026,
                'url'           => self::ORIGEN . '/recap/' . $token,
                'viewed_at'     => '2026-12-28T10:15:00-03:00',
                'state_version' => 3,
            ], $request->data());

            return true;
        });

        $fila = $this->fila($id);
        $this->assertSame('success', $fila->sync_status);
        $this->assertSame(3, (int) $fila->synced_version);
        $this->assertNotNull($fila->synced_at);

        // El estado que ve Claude: al día.
        $sistema = $this->getJson('/api/claude/recaps?client_id=' . $client->id, ['X-Claude-Task-Key' => self::CLAVE])->json('recaps.0.sistema');
        $this->assertSame('success', $sistema['estado']);
        $this->assertTrue($sistema['al_dia']);
        $this->assertNotNull($sistema['sincronizado_at']);
    }

    /**
     * Un recap dado de baja viaja con url null y sin fecha de visto cuando no la hubo.
     *
     * @return void
     */
    public function test_la_baja_viaja_con_url_null(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'applied' => true], 200)]);
        $client = $this->crear_client_y_recap_de_baja($id);

        $this->correr_el_job($id);

        Http::assertSent(function (Request $request) {
            $this->assertEquals([
                'owner_user_id' => 7100,
                'year'          => 2026,
                'url'           => null,
                'viewed_at'     => null,
                'state_version' => 4,
            ], $request->data());

            return true;
        });
    }

    /**
     * Crea un cliente con un recap dado de baja (sin código ni archivo) en la versión 4.
     *
     * @param int|null $id Recibe el id de la fila.
     *
     * @return Client
     */
    private function crear_client_y_recap_de_baja(&$id): Client
    {
        $client = $this->crear_cliente();
        $id     = $this->crear_recap($client, ['token' => null, 'file_path' => null, 'file_bytes' => 0, 'state_version' => 4]);

        return $client;
    }

    /* ------------------------------------------------------------------------------------------
     | Un caso por desenlace
     |----------------------------------------------------------------------------------------- */

    /**
     * 404 y 405: el sistema del cliente es de una versión vieja → `version_vieja`, sin quedar al día.
     *
     * @return void
     */
    public function test_404_y_405_son_version_vieja(): void
    {
        $client = $this->crear_cliente();

        // Un solo fake con la respuesta en una variable: `Http::fake()` repetido no reemplaza al anterior.
        $respuesta_actual = null;
        Http::fake(function () use (&$respuesta_actual) {
            return $respuesta_actual;
        });

        // Pedidos acumulados: un solo fake registra todos; cada job tiene que hacer exactamente uno (sin reintento).
        $pedidos = 0;
        foreach ([404, 405] as $codigo) {
            $respuesta_actual = Http::response(['message' => 'no existe'], $codigo);
            $id = $this->crear_recap($client, ['year' => 2000 + $codigo % 100]);

            $this->correr_el_job($id);

            $fila = $this->fila($id);
            $this->assertSame('version_vieja', $fila->sync_status, 'HTTP ' . $codigo);
            $this->assertSame(0, (int) $fila->synced_version);
            $this->assertNotEmpty($fila->sync_message);
            Http::assertSentCount(++$pedidos);
        }
    }

    /**
     * 500 y caída de conexión: `failed`, sin reintento HTTP (un solo pedido) y sin lanzar nunca.
     *
     * @return void
     */
    public function test_500_y_caida_son_failed_sin_reintento(): void
    {
        $client = $this->crear_cliente();

        // Un solo fake que ejecuta la acción vigente: `Http::fake()` repetido no reemplaza al anterior.
        $accion = null;
        Http::fake(function () use (&$accion) {
            return $accion();
        });

        $accion = function () {
            return Http::response('error interno', 500);
        };
        $id = $this->crear_recap($client);
        $this->correr_el_job($id);
        $this->assertSame('failed', $this->fila($id)->sync_status);
        $this->assertSame(0, (int) $this->fila($id)->synced_version);
        Http::assertSentCount(1);

        $accion = function () {
            throw new ConnectionException('cURL error 28: timeout');
        };
        $otro = $this->crear_recap($client, ['year' => 2025]);
        $this->correr_el_job($otro);
        $this->assertSame('failed', $this->fila($otro)->sync_status);
        $this->assertSame(0, (int) $this->fila($otro)->synced_version);
    }

    /**
     * Sin api_key, sin user_id o sin dirección del sistema del cliente: `falta_configurar`, y no se llama a nadie.
     *
     * @return void
     */
    public function test_sin_configuracion_es_falta_configurar(): void
    {
        Http::fake();

        foreach ([['api_key' => null], ['api_key' => ''], ['user_id' => null], ['api_url' => null]] as $indice => $roto) {
            // Cada cliente lleva su propio user_id (el admin no deja repetirlos), salvo el caso que justamente no lo tiene.
            $client = $this->crear_cliente($roto + ['user_id' => 7200 + $indice]);
            $id     = $this->crear_recap($client);

            $this->correr_el_job($id);

            $this->assertSame('falta_configurar', $this->fila($id)->sync_status, json_encode($roto));
            $this->assertNotEmpty($this->fila($id)->sync_message);
        }

        Http::assertNothingSent();
    }

    /**
     * Un cliente inactivo: `inactivo`, y no se llama a nadie.
     *
     * @return void
     */
    public function test_cliente_inactivo(): void
    {
        Http::fake();
        $client = $this->crear_cliente(['is_active' => false]);
        $id     = $this->crear_recap($client);

        $this->correr_el_job($id);

        $this->assertSame('inactivo', $this->fila($id)->sync_status);
        Http::assertNothingSent();
    }

    /* ------------------------------------------------------------------------------------------
     | Nunca lanza, nunca filtra, siempre la versión enviada
     |----------------------------------------------------------------------------------------- */

    /**
     * El job no lanza nunca: ni con la fila borrada ni con una excepción rara adentro del cliente HTTP.
     *
     * @return void
     */
    public function test_el_job_no_lanza_nunca(): void
    {
        // La fila ya no existe.
        $this->correr_el_job(99999999);

        // Una excepción que no es de conexión.
        Http::fake(function () {
            throw new \RuntimeException('algo imprevisto');
        });
        $client = $this->crear_cliente();
        $id     = $this->crear_recap($client);
        $this->correr_el_job($id);

        $this->assertSame('failed', $this->fila($id)->sync_status);
        $this->assertSame(1, (new SyncClientRecapJob($id))->tries, 'Sin reintentos de cola: el comando horario es el reintento.');
    }

    /**
     * Ni los logs ni el mensaje guardado llevan la clave del cliente ni el link, en ningún desenlace.
     *
     * @return void
     */
    public function test_no_loguea_claves_ni_el_link(): void
    {
        $manejador = new TestHandler();
        Log::getLogger()->pushHandler($manejador);

        $client = $this->crear_cliente();
        $token  = Str::random(24);
        $ids    = [];

        $desenlaces = [
            function () { return Http::response('boom ' . self::CLAVE_DEL_CLIENTE, 500); },
            function () { return Http::response(['message' => 'no existe'], 404); },
            function () { throw new ConnectionException('fallo con ' . self::CLAVE_DEL_CLIENTE); },
        ];
        foreach ($desenlaces as $indice => $respuesta) {
            Http::fake($respuesta);
            $ids[] = $id = $this->crear_recap($client, ['year' => 2030 + $indice, 'token' => $token . $indice]);
            $this->correr_el_job($id);
        }

        foreach ($manejador->getRecords() as $registro) {
            $texto = $registro['message'] . json_encode($registro['context']);
            $this->assertStringNotContainsString(self::CLAVE_DEL_CLIENTE, $texto);
            $this->assertStringNotContainsString('/recap/' . $token, $texto);
        }
        foreach ($ids as $id) {
            $mensaje = (string) $this->fila($id)->sync_message;
            $this->assertStringNotContainsString(self::CLAVE_DEL_CLIENTE, $mensaje);
            $this->assertStringNotContainsString('/recap/', $mensaje);
        }
    }

    /**
     * El job lee el estado al correr (no el del despacho): manda la versión y el visto vigentes.
     *
     * @return void
     */
    public function test_lee_el_estado_al_correr(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'applied' => true], 200)]);
        $client = $this->crear_cliente();
        $id     = $this->crear_recap($client, ['state_version' => 3]);
        $job    = new SyncClientRecapJob($id);

        // Entre el despacho y la ejecución el cliente lo vio.
        DB::table('client_recaps')->where('id', $id)->update(['state_version' => 5, 'first_viewed_at' => '2026-12-29 18:30:00']);

        $job->handle(app(ClientRecapSyncService::class));

        Http::assertSent(function (Request $request) {
            return $request->data()['state_version'] === 5 && $request->data()['viewed_at'] === '2026-12-29T18:30:00-03:00';
        });
        $this->assertSame(5, (int) $this->fila($id)->synced_version);
    }

    /**
     * Si el estado cambió durante el envío, `synced_version` queda en la versión ENVIADA y el recap sigue pendiente.
     *
     * @return void
     */
    public function test_cambio_durante_el_envio_queda_pendiente(): void
    {
        $client = $this->crear_cliente();
        $id     = $this->crear_recap($client, ['state_version' => 3]);

        Http::fake(function () use ($id) {
            // Mientras el pedido está en vuelo, alguien da de baja el recap (sube la versión).
            DB::table('client_recaps')->where('id', $id)->increment('state_version');

            return Http::response(['ok' => true, 'applied' => true], 200);
        });

        $this->correr_el_job($id);

        $fila = $this->fila($id);
        $this->assertSame(3, (int) $fila->synced_version, 'Se marca la versión que se mandó, no la que hay ahora.');
        $this->assertSame(4, (int) $fila->state_version);

        $sistema = $this->getJson('/api/claude/recaps?client_id=' . $client->id, ['X-Claude-Task-Key' => self::CLAVE])->json('recaps.0.sistema');
        $this->assertFalse($sistema['al_dia']);
    }

    /* ------------------------------------------------------------------------------------------
     | Ronda 2: un 2xx no confirma nada si el cuerpo no lo dice
     |----------------------------------------------------------------------------------------- */

    /**
     * 401, 409 y 422 del sistema del cliente terminan en `failed` y el recap queda pendiente (nunca "al día").
     *
     * @return void
     */
    public function test_401_409_y_422_son_failed_y_quedan_pendientes(): void
    {
        $client = $this->crear_cliente();

        // Un solo fake con la respuesta en una variable: `Http::fake()` repetido NO reemplaza al anterior (gana el primero).
        $respuesta_actual = null;
        Http::fake(function () use (&$respuesta_actual) {
            return $respuesta_actual;
        });

        foreach ([401 => 2001, 409 => 2002, 422 => 2003] as $codigo => $year) {
            $respuesta_actual = Http::response(['error' => 'dueno_no_coincide'], $codigo);
            $id = $this->crear_recap($client, ['year' => $year]);

            $this->correr_el_job($id);

            $fila = $this->fila($id);
            $this->assertSame('failed', $fila->sync_status, 'HTTP ' . $codigo);
            $this->assertSame(0, (int) $fila->synced_version, 'HTTP ' . $codigo . ' no puede dejar el recap al día.');
            $this->assertNull($fila->synced_at);
            $this->assertStringContainsString((string) $codigo, (string) $fila->sync_message);
        }
    }

    /**
     * Un 200 que no confirma (la página genérica del hosting saturado, JSON sin ok/applied o con ok=false) es `failed` y queda pendiente.
     *
     * @return void
     */
    public function test_un_200_sin_confirmacion_es_failed_y_queda_pendiente(): void
    {
        $client = $this->crear_cliente();

        $respuestas = [
            'html del hosting' => Http::response('<html><body>Service Unavailable</body></html>', 200, ['Content-Type' => 'text/html']),
            'cuerpo vacío'     => Http::response('', 200),
            'json sin ok'      => Http::response(['mensaje' => 'hola'], 200),
            'ok sin applied'   => Http::response(['ok' => true], 200),
            'ok falso'         => Http::response(['ok' => false, 'applied' => true], 200),
            'applied como texto' => Http::response(['ok' => true, 'applied' => 'true'], 200),
        ];

        $respuesta_actual = null;
        Http::fake(function () use (&$respuesta_actual) {
            return $respuesta_actual;
        });

        $year = 2010;
        foreach ($respuestas as $caso => $respuesta) {
            $respuesta_actual = $respuesta;
            $id = $this->crear_recap($client, ['year' => $year++]);

            $this->correr_el_job($id);

            $fila = $this->fila($id);
            $this->assertSame('failed', $fila->sync_status, $caso);
            $this->assertSame(0, (int) $fila->synced_version, $caso . ': no puede quedar al día.');
            $this->assertNull($fila->synced_at, $caso);
        }
    }

    /**
     * `applied:false` con la versión enviada todavía vigente: `failed` con un mensaje claro y `synced_version` intacto.
     *
     * @return void
     */
    public function test_applied_false_con_la_version_vigente_es_failed(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'applied' => false], 200)]);
        $client = $this->crear_cliente();
        $id     = $this->crear_recap($client, ['state_version' => 3, 'synced_version' => 1]);

        $this->correr_el_job($id);

        $fila = $this->fila($id);
        $this->assertSame('failed', $fila->sync_status);
        $this->assertSame(1, (int) $fila->synced_version, 'No se toca synced_version.');
        $this->assertStringContainsString('versión más nueva', (string) $fila->sync_message);
    }

    /**
     * `applied:false` cuando el admin ya tiene una versión más nueva: no se pisa lo que dejó el push nuevo.
     *
     * @return void
     */
    public function test_applied_false_con_una_version_mas_nueva_en_el_admin_no_pisa_el_estado(): void
    {
        $client = $this->crear_cliente();
        $id     = $this->crear_recap($client, ['state_version' => 3, 'synced_version' => 0]);

        Http::fake(function () use ($id) {
            // Mientras este pedido está en vuelo, el push de la versión 4 termina y deja su estado.
            DB::table('client_recaps')->where('id', $id)->update([
                'state_version' => 4, 'synced_version' => 4, 'sync_status' => 'success', 'sync_message' => null, 'synced_at' => '2026-12-29 10:00:00',
            ]);

            return Http::response(['ok' => true, 'applied' => false], 200);
        });

        $this->correr_el_job($id);

        $fila = $this->fila($id);
        $this->assertSame('success', $fila->sync_status, 'El resultado del push más nuevo no se pisa.');
        $this->assertSame(4, (int) $fila->synced_version);
        $this->assertNull($fila->sync_message);
    }

    /* ------------------------------------------------------------------------------------------
     | El comando horario
     |----------------------------------------------------------------------------------------- */

    /**
     * `recaps:sincronizar` encola un job por cada fila pendiente, en la conexión `database`, y ninguno por las que están al día.
     *
     * @return void
     */
    public function test_el_comando_encola_solo_los_pendientes(): void
    {
        Queue::fake();
        $client = $this->crear_cliente();

        $this->crear_recap($client, ['year' => 2024, 'state_version' => 2, 'synced_version' => 2]);  // al día
        $this->crear_recap($client, ['year' => 2025, 'state_version' => 3, 'synced_version' => 1]);  // pendiente
        $this->crear_recap($client, ['year' => 2026, 'state_version' => 1, 'synced_version' => 0]);  // pendiente

        $this->assertSame(0, Artisan::call('recaps:sincronizar'));

        Queue::assertPushed(SyncClientRecapJob::class, 2);
        Queue::assertPushed(SyncClientRecapJob::class, function ($job) {
            return $job->connection === 'database';
        });
    }

    /**
     * El comando corre cada hora en el scheduler.
     *
     * @return void
     */
    public function test_el_comando_esta_programado_cada_hora(): void
    {
        $eventos = array_values(array_filter($this->app->make(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'recaps:sincronizar') !== false;
        }));

        $this->assertCount(1, $eventos, 'Tiene que haber exactamente un recaps:sincronizar programado.');
        $this->assertSame('0 * * * *', $eventos[0]->expression);
    }
}
