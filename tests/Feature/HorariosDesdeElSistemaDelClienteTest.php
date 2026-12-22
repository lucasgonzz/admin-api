<?php

namespace Tests\Feature;

use App\Jobs\SyncClientScheduleJob;
use App\Models\Admin;
use App\Models\Client;
use App\Models\ClientScheduleDay;
use App\Models\ClientScheduleRange;
use App\Services\ClientScheduleSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Horarios que el negocio carga desde SU sistema y llegan al admin (misión
 * agente-empleados-horario-laboral, contratos C1 y C2 del plan; CA17 y CA18).
 *
 * La regla de conflicto es "gana la última edición humana". Lo que estas pruebas cuidan:
 *
 *  1. Que un horario viejo de empresa no pise uno más nuevo del admin, ni al revés.
 *  2. Que recibir el horario de empresa NO encole el push de vuelta (sería un eco sin fin).
 *  3. Que el cliente salga de la clave y nunca del body.
 *  4. Que la fecha de edición avance siempre, aun con un reloj adelantado del otro lado.
 *
 * El reloj va fijo: todas las comparaciones son al segundo.
 */
class HorariosDesdeElSistemaDelClienteTest extends TestCase
{
    use DatabaseTransactions;

    /** Ruta del contrato C2. */
    const RUTA = 'api/inbound/business-hours';

    /** "Ahora" de todos los tests, en la zona de la aplicación. */
    const AHORA = '2026-12-22 12:00:00';

    /** Clave de ingesta de las rutas claude/*. */
    const CLAVE_CLAUDE = 'clave-de-prueba-horarios-del-sistema';

    /** Mensaje que queda en el cliente cuando empresa rechaza el push con su 409. */
    const MENSAJE_MAS_NUEVO_EN_EL_SISTEMA = 'El negocio cargó desde su sistema un horario más nuevo: no se pisó. Llega al admin solo en unos minutos.';

    /**
     * Reloj fijo, clave de ingesta cargada y ningún pedido HTTP ni job real.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::AHORA, config('app.timezone')));

        config(['services.claude_task_ingest.key' => self::CLAVE_CLAUDE]);
    }

    /**
     * Devuelve el reloj.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Cliente activo con URL, api_key y clave inbound propia.
     *
     * @param bool $activo Si el cliente está activo.
     *
     * @return Client
     */
    private function crear_cliente(bool $activo = true): Client
    {
        $client                  = new Client();
        $client->name            = 'Cliente horarios del sistema ' . Str::random(6);
        $client->slug            = 'horarios-sistema-' . Str::random(10);
        $client->api_url         = 'https://api-cliente-horarios.test';
        $client->api_key         = 'clave-api-del-cliente';
        $client->inbound_api_key = 'inbound-' . Str::random(32);
        $client->is_active       = $activo;
        $client->save();

        return $client;
    }

    /**
     * Carga un día con sus rangos directamente en la base.
     *
     * @param Client                         $client  Cliente.
     * @param string                         $day_key Clave del día.
     * @param array<int, array<int, string>> $rangos  Pares [desde, hasta].
     *
     * @return ClientScheduleDay
     */
    private function cargar_dia(Client $client, string $day_key, array $rangos = []): ClientScheduleDay
    {
        $dia            = new ClientScheduleDay();
        $dia->client_id = $client->id;
        $dia->day_key   = $day_key;
        $dia->save();

        foreach ($rangos as $orden => $par) {
            $rango                         = new ClientScheduleRange();
            $rango->client_schedule_day_id = $dia->id;
            $rango->start_time             = $par[0];
            $rango->end_time               = $par[1];
            $rango->sort_order             = $orden;
            $rango->save();
        }

        return $dia;
    }

    /**
     * Horario guardado del cliente, como `dia => ['HH:MM-HH:MM', …]`.
     *
     * @param Client $client Cliente.
     *
     * @return array<string, array<int, string>>
     */
    private function horario_guardado(Client $client): array
    {
        $horario = [];

        $dias = ClientScheduleDay::with('schedule_ranges')->where('client_id', $client->id)->orderBy('id')->get();

        foreach ($dias as $dia) {
            $rangos = [];

            foreach ($dia->schedule_ranges as $rango) {
                $rangos[] = substr($rango->start_time, 0, 5) . '-' . substr($rango->end_time, 0, 5);
            }

            $horario[$dia->day_key] = $rangos;
        }

        return $horario;
    }

    /**
     * Escribe la fecha de la última edición del horario, sin pasar por el modelo.
     *
     * @param Client      $client Cliente.
     * @param string|null $fecha  'Y-m-d H:i:s' en la zona de la app, o null.
     *
     * @return void
     */
    private function fijar_fecha_de_edicion(Client $client, $fecha)
    {
        DB::table('clients')->where('id', $client->id)->update(['schedule_edited_at' => $fecha]);
    }

    /**
     * Fecha de la última edición tal como está en la base.
     *
     * @param Client $client Cliente.
     *
     * @return string|null
     */
    private function fecha_de_edicion(Client $client)
    {
        return DB::table('clients')->where('id', $client->id)->value('schedule_edited_at');
    }

    /**
     * Fecha de la app ('Y-m-d H:i:s') como ISO 8601 con zona.
     *
     * @param string $fecha Fecha en la zona de la app.
     *
     * @return string
     */
    private function iso(string $fecha): string
    {
        return Carbon::parse($fecha, config('app.timezone'))->toIso8601String();
    }

    /**
     * Cuerpo de C2 tal como lo manda empresa-api.
     *
     * @param string            $editado_en ISO 8601 con zona.
     * @param array<int, mixed> $dias       Días con la forma del contrato.
     *
     * @return array<string, mixed>
     */
    private function cuerpo(string $editado_en, array $dias): array
    {
        return [
            'editado_en' => $editado_en,
            'timezone'   => 'America/Argentina/Buenos_Aires',
            'dias'       => $dias,
        ];
    }

    /**
     * Lunes con dos rangos: el horario "nuevo" que manda empresa.
     *
     * @return array<int, mixed>
     */
    private function dias_de_empresa(): array
    {
        return [
            ['dia' => 'lunes', 'rangos' => [['desde' => '08:00', 'hasta' => '13:00'], ['desde' => '16:00', 'hasta' => '20:00']]],
            ['dia' => 'domingo', 'rangos' => []],
        ];
    }

    /**
     * PUT del contrato C2 con la clave dada (null = sin header).
     *
     * @param string|null          $clave  Valor de X-Admin-Api-Key.
     * @param array<string, mixed> $cuerpo Body.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar($clave, array $cuerpo)
    {
        $headers = $clave === null ? [] : ['X-Admin-Api-Key' => $clave];

        return $this->putJson(self::RUTA, $cuerpo, $headers);
    }

    /**
     * Deja logueado un admin por Sanctum.
     *
     * @return void
     */
    private function loguear_admin()
    {
        $admin           = new Admin();
        $admin->name     = 'Admin de horarios';
        $admin->email    = 'horarios-sistema-' . Str::random(8) . '@test.local';
        $admin->password = bcrypt('secret');
        $admin->save();

        Sanctum::actingAs($admin);
    }

    /**
     * Guarda horarios desde la SPA del admin.
     *
     * @param Client            $client Cliente.
     * @param array<int, mixed> $dias   Días.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function guardar_desde_el_admin(Client $client, array $dias)
    {
        return $this->putJson('api/admin/client/' . $client->id . '/horarios', ['dias' => $dias]);
    }

    /**
     * Cuántos pushes hacia empresa quedaron encolados, todos en la conexión `database`.
     *
     * @return int
     */
    private function pushes_encolados(): int
    {
        $pushes = Queue::pushed(SyncClientScheduleJob::class);

        foreach ($pushes as $job) {
            $this->assertSame('database', $job->connection);
        }

        return $pushes->count();
    }

    // ---------------------------------------------------------------------
    // CA17: recepción de C2
    // ---------------------------------------------------------------------

    /**
     * Con fecha más nueva se reemplazan los días, se guarda la fecha, queda sincronizado y NO se
     * encola el push de vuelta. El cliente sale de la clave, no del body.
     *
     * @return void
     */
    public function test_recepcion_y_conflicto()
    {
        Queue::fake();
        Http::fake();

        $client = $this->crear_cliente();
        $otro   = $this->crear_cliente();
        $this->cargar_dia($client, 'todos', [['09:00', '18:00']]);
        $this->cargar_dia($otro, 'todos', [['09:00', '18:00']]);
        DB::table('clients')->where('id', $client->id)->update([
            'schedule_sync_status'  => 'failed',
            'schedule_sync_message' => 'un fallo anterior',
        ]);
        $this->fijar_fecha_de_edicion($client, '2026-12-20 10:00:00');

        $cuerpo              = $this->cuerpo($this->iso('2026-12-22 11:59:00'), $this->dias_de_empresa());
        $cuerpo['client_id'] = $otro->id;
        $cuerpo['client_uuid'] = $otro->uuid;

        $respuesta = $this->enviar($client->inbound_api_key, $cuerpo);

        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('ok'));
        $this->assertTrue(Carbon::parse($respuesta->json('editado_en'))->equalTo(Carbon::parse($this->iso('2026-12-22 11:59:00'))));

        $this->assertSame(
            ['lunes' => ['08:00-13:00', '16:00-20:00'], 'domingo' => []],
            $this->horario_guardado($client)
        );
        $this->assertSame(['todos' => ['09:00-18:00']], $this->horario_guardado($otro), 'El body no puede elegir el cliente.');
        $this->assertSame('2026-12-22 11:59:00', $this->fecha_de_edicion($client));

        $guardado = DB::table('clients')->where('id', $client->id)->first();
        $this->assertSame('success', $guardado->schedule_sync_status);
        $this->assertNull($guardado->schedule_sync_message);
        $this->assertSame(self::AHORA, $guardado->schedule_synced_at);

        $this->assertSame(0, $this->pushes_encolados(), 'Aplicar lo de empresa no puede devolverle el push.');
        Http::assertNothingSent();
    }

    /**
     * Con fecha igual, o sin fecha previa en el admin, también se aplica; `dias: []` borra todo.
     *
     * @return void
     */
    public function test_el_empate_y_la_primera_vez_los_gana_empresa()
    {
        Queue::fake();

        // Admin sin ninguna fecha de edición.
        $client = $this->crear_cliente();

        $this->enviar($client->inbound_api_key, $this->cuerpo($this->iso('2026-12-01 09:00:00'), $this->dias_de_empresa()))
            ->assertStatus(200);
        $this->assertSame('2026-12-01 09:00:00', $this->fecha_de_edicion($client));
        $this->assertCount(2, $this->horario_guardado($client));

        // Mismo segundo: gana empresa.
        $this->enviar($client->inbound_api_key, $this->cuerpo(
            $this->iso('2026-12-01 09:00:00'),
            [['dia' => 'sabado', 'rangos' => [['desde' => '08:00', 'hasta' => '13:00']]]]
        ))->assertStatus(200);
        $this->assertSame(['sabado' => ['08:00-13:00']], $this->horario_guardado($client));

        // Sin horarios cargados: se borran todos los días.
        $this->enviar($client->inbound_api_key, $this->cuerpo($this->iso('2026-12-02 09:00:00'), []))
            ->assertStatus(200);
        $this->assertSame([], $this->horario_guardado($client));
        $this->assertSame('2026-12-02 09:00:00', $this->fecha_de_edicion($client));

        $this->assertSame(0, $this->pushes_encolados());
    }

    /**
     * Una fecha ISO en otra zona se convierte a la de la app antes de comparar y de guardar.
     *
     * @return void
     */
    public function test_la_fecha_en_otra_zona_se_guarda_como_el_mismo_instante()
    {
        Queue::fake();

        $client = $this->crear_cliente();
        $this->fijar_fecha_de_edicion($client, '2026-12-22 10:30:00');

        // 14:00 UTC son las 11:00 de Buenos Aires: más nuevo que las 10:30.
        $this->enviar($client->inbound_api_key, $this->cuerpo('2026-12-22T14:00:00+00:00', $this->dias_de_empresa()))
            ->assertStatus(200);
        $this->assertSame('2026-12-22 11:00:00', $this->fecha_de_edicion($client));

        // 13:00 UTC son las 10:00: más viejo, aunque el número de la hora sea mayor.
        $this->enviar($client->inbound_api_key, $this->cuerpo('2026-12-22T13:00:00+00:00', []))
            ->assertStatus(409);
        $this->assertSame('2026-12-22 11:00:00', $this->fecha_de_edicion($client));
    }

    /**
     * Con fecha anterior a la del admin es 409, no se toca nada y el admin encola SU push para que
     * empresa reciba el horario más nuevo.
     *
     * @return void
     */
    public function test_una_fecha_anterior_es_409_y_encola_el_push_del_admin()
    {
        Queue::fake();
        Http::fake();

        $client = $this->crear_cliente();
        $this->cargar_dia($client, 'todos', [['09:00', '18:00']]);
        $this->fijar_fecha_de_edicion($client, '2026-12-22 10:00:00');

        $respuesta = $this->enviar(
            $client->inbound_api_key,
            $this->cuerpo($this->iso('2026-12-22 09:59:59'), $this->dias_de_empresa())
        );

        $respuesta->assertStatus(409);
        $this->assertSame('horario_mas_nuevo_en_el_admin', $respuesta->json('error'));
        $this->assertNotEmpty($respuesta->json('message'));
        $this->assertTrue(Carbon::parse($respuesta->json('editado_en'))->equalTo(Carbon::parse($this->iso('2026-12-22 10:00:00'))));

        $this->assertSame(['todos' => ['09:00-18:00']], $this->horario_guardado($client));
        $this->assertSame('2026-12-22 10:00:00', $this->fecha_de_edicion($client));
        $this->assertSame(1, $this->pushes_encolados());
        Http::assertNothingSent();
    }

    /**
     * Sin clave, con clave inválida o de un cliente inactivo: 401 y nada escrito.
     *
     * @return void
     */
    public function test_sin_clave_valida_es_401_y_no_escribe()
    {
        Queue::fake();

        $client   = $this->crear_cliente();
        $inactivo = $this->crear_cliente(false);
        $this->cargar_dia($client, 'todos', [['09:00', '18:00']]);

        $cuerpo = $this->cuerpo($this->iso(self::AHORA), $this->dias_de_empresa());
        // El uuid en el body no reemplaza a la clave.
        $cuerpo['client_uuid'] = $client->uuid;

        $this->enviar(null, $cuerpo)->assertStatus(401);
        $this->enviar('clave-que-no-es-de-nadie', $cuerpo)->assertStatus(401);
        $this->enviar($inactivo->inbound_api_key, $cuerpo)->assertStatus(401);

        $this->assertSame(['todos' => ['09:00-18:00']], $this->horario_guardado($client));
        $this->assertSame([], $this->horario_guardado($inactivo));
        $this->assertNull($this->fecha_de_edicion($client));
        $this->assertSame(0, $this->pushes_encolados());
    }

    /**
     * Un cuerpo inválido es 422 sin escribir nada: ni días, ni fecha, ni estado, ni job.
     *
     * @return void
     */
    public function test_un_cuerpo_invalido_es_422_sin_escribir()
    {
        Queue::fake();

        $client = $this->crear_cliente();
        $this->cargar_dia($client, 'todos', [['09:00', '18:00']]);
        $this->fijar_fecha_de_edicion($client, '2026-12-01 10:00:00');

        $fecha = $this->iso(self::AHORA);
        $rango = function ($desde, $hasta) {
            return ['desde' => $desde, 'hasta' => $hasta];
        };
        $lunes = function (array $rangos) {
            return [['dia' => 'lunes', 'rangos' => $rangos]];
        };

        $invalidos = [
            'sin dias'              => ['editado_en' => $fecha],
            'sin editado_en'        => ['dias' => $this->dias_de_empresa()],
            'editado_en ilegible'   => $this->cuerpo('ayer a la tarde, creo', $this->dias_de_empresa()),
            'día inexistente'       => $this->cuerpo($fecha, [['dia' => 'feriado', 'rangos' => []]]),
            'día repetido'          => $this->cuerpo($fecha, array_merge($lunes([]), $lunes([]))),
            'hora inválida'         => $this->cuerpo($fecha, $lunes([$rango('25:00', '26:00')])),
            'cierre antes de abrir' => $this->cuerpo($fecha, $lunes([$rango('18:00', '09:00')])),
            'rangos solapados'      => $this->cuerpo($fecha, $lunes([$rango('09:00', '13:00'), $rango('12:00', '16:00')])),
        ];

        foreach ($invalidos as $nombre => $cuerpo) {
            $respuesta = $this->enviar($client->inbound_api_key, $cuerpo);

            $this->assertSame(422, $respuesta->getStatusCode(), 'Caso: ' . $nombre);
            $this->assertSame(['todos' => ['09:00-18:00']], $this->horario_guardado($client), 'Caso: ' . $nombre);
            $this->assertSame('2026-12-01 10:00:00', $this->fecha_de_edicion($client), 'Caso: ' . $nombre);
        }

        $this->assertNull(DB::table('clients')->where('id', $client->id)->value('schedule_sync_status'));
        $this->assertSame(0, $this->pushes_encolados());
    }

    // ---------------------------------------------------------------------
    // CA18: edición en el admin, payload de C1, 409 y migración
    // ---------------------------------------------------------------------

    /**
     * Cada edición en el admin guarda max(ahora, anterior + 1 s), por la SPA y por claude/*, y el
     * payload de C1 lleva esa fecha en `editado_en`.
     *
     * @return void
     */
    public function test_edicion_push_y_migracion()
    {
        Queue::fake();
        $this->loguear_admin();

        $client = $this->crear_cliente();
        $dias   = [['dia' => 'todos', 'rangos' => [['desde' => '09:00', 'hasta' => '18:00']]]];

        // Nunca editado: el payload lo dice con null.
        $payload = app(ClientScheduleSyncService::class)->build_payload(Client::find($client->id));
        $this->assertArrayHasKey('editado_en', $payload);
        $this->assertNull($payload['editado_en']);

        // Primera edición: ahora.
        $this->guardar_desde_el_admin($client, $dias)->assertStatus(200);
        $this->assertSame(self::AHORA, $this->fecha_de_edicion($client));

        // Segunda edición en el mismo segundo: un segundo después.
        $this->guardar_desde_el_admin($client, $dias)->assertStatus(200);
        $this->assertSame('2026-12-22 12:00:01', $this->fecha_de_edicion($client));

        // Una fecha en el futuro (reloj adelantado del otro lado) no traba la edición siguiente.
        $this->fijar_fecha_de_edicion($client, '2027-03-01 10:00:00');
        $this->guardar_desde_el_admin($client, $dias)->assertStatus(200);
        $this->assertSame('2027-03-01 10:00:01', $this->fecha_de_edicion($client));

        $payload = app(ClientScheduleSyncService::class)->build_payload(Client::find($client->id));
        $this->assertMatchesRegularExpression('/^2027-03-01T10:00:01[+-]\d{2}:\d{2}$/', $payload['editado_en']);
        $this->assertTrue(Carbon::parse($payload['editado_en'])->equalTo(Carbon::parse($this->iso('2027-03-01 10:00:01'))));
        // `actualizado_en` sigue siendo la fecha del envío, no la de la edición.
        $this->assertTrue(Carbon::parse($payload['actualizado_en'])->equalTo(Carbon::parse($this->iso(self::AHORA))));

        // Por claude/*: el dry-run no mueve la fecha y el guardado real sí.
        $headers = ['X-Claude-Task-Key' => self::CLAVE_CLAUDE];
        $ruta    = 'api/claude/clients/' . $client->id . '/schedule';

        $this->putJson($ruta, ['dias' => $dias], $headers)->assertStatus(200);
        $this->assertSame('2027-03-01 10:00:01', $this->fecha_de_edicion($client));

        $this->putJson($ruta, [
            'dias'                => $dias,
            'dry_run'             => false,
            'confirm_client_name' => $client->name,
        ], $headers)->assertStatus(200);
        $this->assertSame('2027-03-01 10:00:02', $this->fecha_de_edicion($client));

        // Un guardado rechazado no cuenta como edición.
        $this->guardar_desde_el_admin($client, [['dia' => 'feriado', 'rangos' => []]])->assertStatus(422);
        $this->assertSame('2027-03-01 10:00:02', $this->fecha_de_edicion($client));
    }

    /**
     * El 409 `horario_mas_nuevo_en_el_sistema` de empresa queda `manual_required` con su motivo y
     * sin tocar la fecha del último envío exitoso.
     *
     * @return void
     */
    public function test_el_409_de_empresa_queda_manual_required_sin_tocar_la_fecha_de_envio()
    {
        Http::fake([
            '*' => Http::response([
                'error'      => 'horario_mas_nuevo_en_el_sistema',
                'message'    => 'El negocio cargó desde su sistema un horario más nuevo. No se pisó.',
                'editado_en' => $this->iso('2026-12-22 11:00:00'),
            ], 409),
        ]);

        $client = $this->crear_cliente();
        $this->cargar_dia($client, 'todos', [['09:00', '18:00']]);
        DB::table('clients')->where('id', $client->id)->update(['schedule_synced_at' => '2026-12-01 08:00:00']);

        $resultado = app(ClientScheduleSyncService::class)->sync(Client::find($client->id));

        $this->assertSame(ClientScheduleSyncService::ESTADO_MANUAL_REQUIRED, $resultado['status']);
        $this->assertSame(self::MENSAJE_MAS_NUEVO_EN_EL_SISTEMA, $resultado['message']);

        $guardado = DB::table('clients')->where('id', $client->id)->first();
        $this->assertSame('manual_required', $guardado->schedule_sync_status);
        $this->assertSame(self::MENSAJE_MAS_NUEVO_EN_EL_SISTEMA, $guardado->schedule_sync_message);
        $this->assertSame('2026-12-01 08:00:00', $guardado->schedule_synced_at);
    }

    /**
     * Cualquier otro 409 sigue siendo `failed` (comportamiento que ya existe y tiene que quedar).
     *
     * @return void
     */
    public function test_otro_409_sigue_siendo_failed()
    {
        Http::fake(['*' => Http::response(['error' => 'otra_cosa'], 409)]);

        $client = $this->crear_cliente();
        $this->cargar_dia($client, 'todos', [['09:00', '18:00']]);

        $resultado = app(ClientScheduleSyncService::class)->sync(Client::find($client->id));

        $this->assertSame(ClientScheduleSyncService::ESTADO_FAILED, $resultado['status']);
        $this->assertNull(DB::table('clients')->where('id', $client->id)->value('schedule_synced_at'));
    }

    /**
     * La migración completa `schedule_edited_at` con la fecha más nueva de los días de cada cliente
     * y deja null a los que no tienen horarios.
     *
     * Se corre `down()` y `up()` de verdad. El DDL de MySQL cierra la transacción del test, así que
     * se confirma a mano antes y se borra lo creado al final.
     *
     * @return void
     */
    public function test_la_migracion_completa_la_fecha_de_los_clientes_con_horarios()
    {
        $archivos = glob(database_path('migrations/*_add_schedule_edited_at_to_clients_table.php'));
        $this->assertCount(1, $archivos, 'Falta la migración que agrega clients.schedule_edited_at.');
        require_once $archivos[0];
        $migracion = new \AddScheduleEditedAtToClientsTable();

        // Cierra la transacción del test: el rollback del final queda sin nada que deshacer.
        DB::commit();

        $con_horarios = null;
        $sin_horarios = null;

        try {
            $con_horarios = $this->crear_cliente();
            $sin_horarios = $this->crear_cliente();
            $lunes        = $this->cargar_dia($con_horarios, 'lunes', [['09:00', '18:00']]);
            $martes       = $this->cargar_dia($con_horarios, 'martes', []);
            DB::table('client_schedule_days')->where('id', $lunes->id)
                ->update(['created_at' => '2026-10-15 18:30:00', 'updated_at' => '2026-10-15 18:30:00']);
            DB::table('client_schedule_days')->where('id', $martes->id)
                ->update(['created_at' => '2026-09-02 10:00:00', 'updated_at' => '2026-09-02 10:00:00']);

            $migracion->down();
            $this->assertFalse(Schema::hasColumn('clients', 'schedule_edited_at'));
            $migracion->up();

            $this->assertSame('2026-10-15 18:30:00', $this->fecha_de_edicion($con_horarios));
            $this->assertNull($this->fecha_de_edicion($sin_horarios));
        } finally {
            if (! Schema::hasColumn('clients', 'schedule_edited_at')) {
                $migracion->up();
            }

            foreach ([$con_horarios, $sin_horarios] as $client) {
                if ($client !== null) {
                    // La FK en cascada se lleva días y rangos.
                    DB::table('clients')->where('id', $client->id)->delete();
                }
            }
        }
    }
}
