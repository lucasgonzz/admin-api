<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\ModelProperties\ClientProperties;
use App\Models\Admin;
use App\Models\Client;
use App\Models\ClientEmployee;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/**
 * De dónde sale el teléfono de los empleados y cómo se prende o apaga el asistente para ellos
 * (misión asistente-empleados, 3/12/2026).
 *
 * El número con el que el admin reconoce a un empleado sale del que tiene cargado en su usuario de
 * empresa. Hasta ahora lo copiaba el botón manual de la ficha; ahora lo copia el comando
 * `asistente:sincronizar-empleados`, programado cada hora.
 *
 * 🔴 **La marca `filtrado_por_dueno` es lo que hace seguro al sync automático.** Un `empresa-api` viejo
 * sobre una base COMPARTIDA devuelve los empleados de TODOS los comercios: aplicarlos contaminaría
 * `client_employees` (que también usa soporte) y le abriría el asistente de un negocio a empleados de
 * otro. Por eso el comando sólo escribe lo que viene con `filtrado_por_dueno === true`; el botón manual
 * no cambia.
 *
 * La casilla `asistente_empleados_activo` nace ENCENDIDA (decisión del Coordinador, P1): sirve para
 * apagar la funcionalidad en un negocio, no para activarla.
 */
class SincronizacionDeEmpleadosTest extends BaseDelCanal
{
    /**
     * Archivo de la migración que agrega la casilla por negocio (la nombra el plan, §3).
     */
    const MIGRACION = 'database/migrations/2026_12_03_100100_add_asistente_empleados_activo_to_clients_table.php';

    // ---------------------------------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------------------------------

    /**
     * Cliente con el canal prendido, su `empresa-api` en una URL propia y la clave cargada.
     *
     * `asistente_empleados_activo` NO se setea: el cliente nace con el default de la columna, que es
     * justamente lo que estas pruebas quieren medir.
     *
     * @param string $phone Teléfono de la ficha (distinto por cliente).
     * @param string $url   URL del `empresa-api`, distinta por cliente para fakear cada respuesta.
     *
     * @return Client
     */
    private function cliente_sincronizable(string $phone, string $url): Client
    {
        $client = $this->crear_cliente($phone, true, 'clave-' . md5($url));
        $this->crear_client_api($client, $url, 'shared_hosting');

        return $client->fresh();
    }

    /**
     * Respuesta de `admin-sync/employees` con la marca de filtrado.
     *
     * @param array<int, array<string, mixed>> $empleados Filas `{id, name, phone}`.
     * @param bool|null                        $marca     Valor de `filtrado_por_dueno`; null = no viaja (empresa viejo).
     *
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    private function respuesta_de_empleados(array $empleados, ?bool $marca)
    {
        $cuerpo = ['models' => $empleados];

        if ($marca !== null) {
            $cuerpo['filtrado_por_dueno'] = $marca;
        }

        return Http::response($cuerpo, 200);
    }

    /**
     * Cuántos GET a `admin-sync/employees` salieron hacia un host.
     *
     * @param string $host Fragmento de la URL (por ejemplo `api-a.test`).
     *
     * @return int
     */
    private function consultas_a(string $host): int
    {
        $cuenta = 0;

        foreach (Http::recorded() as $par) {
            $request = $par[0];

            if ($request->method() === 'GET'
                && strpos($request->url(), $host) !== false
                && strpos($request->url(), 'admin-sync/employees') !== false) {
                $cuenta++;
            }
        }

        return $cuenta;
    }

    /**
     * Admin operador, para los endpoints de la ficha.
     *
     * @return Admin
     */
    private function admin_logueado(): Admin
    {
        $admin           = new Admin();
        $admin->name     = 'Lucas';
        $admin->email    = 'lucas+' . uniqid() . '@comerciocity.com';
        $admin->password = bcrypt('secret');
        $admin->save();

        Sanctum::actingAs($admin);

        return $admin;
    }

    /**
     * Migración de la casilla, instanciada sea cual sea su estilo (clase con nombre o anónima).
     *
     * @return \Illuminate\Database\Migrations\Migration
     */
    private function migracion_de_la_casilla()
    {
        $ruta = base_path(self::MIGRACION);
        $this->assertFileExists($ruta, 'Falta la migración de asistente_empleados_activo (plan §3).');

        /* `require_once` devuelve el objeto sólo la primera vez que se carga una migración anónima; con una
         * clase con nombre devuelve 1 y hay que instanciarla por el nombre del archivo, como hace Laravel. */
        $cargada = require_once $ruta;
        if (is_object($cargada)) {
            return $cargada;
        }

        return app('migrator')->resolve(pathinfo($ruta, PATHINFO_FILENAME));
    }

    // ---------------------------------------------------------------------------------------------
    // CA13: el comando y la marca de filtrado
    // ---------------------------------------------------------------------------------------------

    /**
     * 🔴 CA13. El comando sincroniza sólo a los clientes con el canal y la casilla de empleados prendidos, y
     * sólo aplica lo que trae la marca `filtrado_por_dueno`.
     *
     *   - **A**: casilla por default (true); su empresa manda la marca → queda su empleado con teléfono.
     *   - **B**: casilla apagada → no se le hace ni un GET.
     *   - **C**: casilla por default; su empresa es vieja (no manda la marca) y trae dos empleados → no se
     *     toca nada de lo suyo y se cuenta como salteado.
     *
     * @return void
     */
    public function test_sincroniza_solo_clientes_con_la_casilla(): void
    {
        $a = $this->cliente_sincronizable('+5493415550001', 'https://api-a.test');
        $b = $this->cliente_sincronizable('+5493415550002', 'https://api-b.test');
        $c = $this->cliente_sincronizable('+5493415550003', 'https://api-c.test');

        $b->asistente_empleados_activo = false;
        $b->save();

        /* C ya tiene un empleado vinculado: el sync automático no puede ni cambiarle el nombre. */
        $viejo_de_c = new ClientEmployee();
        $viejo_de_c->client_id           = $c->id;
        $viejo_de_c->name                = 'Carlos';
        $viejo_de_c->phone               = '3410000000';
        $viejo_de_c->empresa_employee_id = 99;
        $viejo_de_c->save();

        $this->fakear_http([
            '*api-a.test*' => $this->respuesta_de_empleados([['id' => 15, 'name' => 'Ana', 'phone' => '3411234567']], true),
            '*api-b.test*' => $this->respuesta_de_empleados([['id' => 16, 'name' => 'Beto', 'phone' => '3411111111']], true),
            '*api-c.test*' => $this->respuesta_de_empleados([
                ['id' => 99, 'name' => 'Carlos CAMBIADO', 'phone' => '3419999999'],
                ['id' => 98, 'name' => 'Otro comercio', 'phone' => '3418888888'],
            ], null),
        ]);

        $codigo = Artisan::call('asistente:sincronizar-empleados');
        $salida = Artisan::output();

        $this->assertSame(0, $codigo);
        $this->assertSame(1, $this->consultas_a('api-a.test'), 'A tiene la casilla prendida: se le consulta.');
        $this->assertSame(0, $this->consultas_a('api-b.test'), 'B apagó la casilla: no se le consulta.');
        $this->assertSame(1, $this->consultas_a('api-c.test'), 'C tiene la casilla prendida: se le consulta, aunque no se aplique.');

        $de_a = ClientEmployee::where('client_id', $a->id)->get();
        $this->assertCount(1, $de_a);
        $this->assertSame(15, (int) $de_a[0]->empresa_employee_id);
        $this->assertSame('3411234567', $de_a[0]->phone);

        $this->assertSame(0, ClientEmployee::where('client_id', $b->id)->count());

        $de_c = ClientEmployee::where('client_id', $c->id)->get();
        $this->assertCount(1, $de_c, 'C no gana ningún empleado: su empresa no confirmó el filtro por dueño.');
        $viejo_de_c->refresh();
        $this->assertSame('Carlos', $viejo_de_c->name, 'Y no se le cambia el que ya tenía.');
        $this->assertSame('3410000000', $viejo_de_c->phone);

        $this->assertStringContainsString('sincronizados=1', $salida);
        $this->assertStringContainsString('salteados_sin_marca=1', $salida);
        $this->assertStringContainsString('errores=0', $salida);
    }

    /**
     * 🔴 CA13. Sin la marca `filtrado_por_dueno === true`, el sync automático no escribe NADA y lo dice.
     *
     * Se prueba por el servicio (`sync($client, true)`) y por el comando con `--client`: el servicio
     * devuelve un `error` que nombra la marca y no crea empleados; el comando sale con 0 y cuenta el
     * cliente como `salteados_sin_marca`. Una marca que viene pero en false (empresa nuevo sin dueño
     * resuelto) tampoco alcanza: el chequeo es estricto.
     *
     * @return void
     */
    public function test_sin_marca_filtrado_por_dueno_no_toca_client_employees(): void
    {
        $client = $this->cliente_sincronizable('+5493415550004', 'https://api-sinmarca.test');

        $dos_empleados = [
            ['id' => 21, 'name' => 'Uno', 'phone' => '3412000001'],
            ['id' => 22, 'name' => 'Dos', 'phone' => '3412000002'],
        ];

        /* Respuesta sin la marca (empresa viejo). */
        $this->fakear_http(['*api-sinmarca.test*' => $this->respuesta_de_empleados($dos_empleados, null)]);

        $resultado = app(\App\Services\SyncClientEmployeesFromEmpresaService::class)->sync($client, true);

        $this->assertNotNull($resultado['error'], 'Sin la marca el sync automático tiene que devolver un error.');
        $this->assertStringContainsString('filtrado_por_dueno', (string) $resultado['error']);
        $this->assertSame(0, $resultado['created']);
        $this->assertSame(0, ClientEmployee::where('client_id', $client->id)->count(), 'No se escribió ningún empleado.');

        /* Marca presente pero en false: tampoco. */
        $this->fakear_http(['*api-sinmarca.test*' => $this->respuesta_de_empleados($dos_empleados, false)]);

        $resultado = app(\App\Services\SyncClientEmployeesFromEmpresaService::class)->sync($client, true);

        $this->assertNotNull($resultado['error']);
        $this->assertSame(0, ClientEmployee::where('client_id', $client->id)->count());

        /* Por el comando, forzando a un cliente. */
        $this->fakear_http(['*api-sinmarca.test*' => $this->respuesta_de_empleados($dos_empleados, null)]);

        $codigo = Artisan::call('asistente:sincronizar-empleados', ['--client' => $client->id]);

        $this->assertSame(0, $codigo);
        $this->assertSame(0, ClientEmployee::where('client_id', $client->id)->count());
        $this->assertStringContainsString('salteados_sin_marca=1', Artisan::output());
    }

    /**
     * CA13. El botón manual de la ficha contra una respuesta SIN la marca sigue sincronizando como hoy:
     * 200 y crea los empleados. El parámetro de exigencia es opcional y el botón no lo manda.
     *
     * Es comportamiento que ya existe y que debe quedar igual: está en verde antes de la implementación y
     * avisa si la exigencia de la marca se filtra al botón.
     *
     * @return void
     */
    public function test_boton_manual_sin_marca_sigue_igual(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_sincronizable('+5493415550005', 'https://api-manual.test');

        $this->fakear_http(['*api-manual.test*' => $this->respuesta_de_empleados([
            ['id' => 31, 'name' => 'Manual Uno', 'phone' => '3413000001'],
            ['id' => 32, 'name' => 'Manual Dos', 'phone' => '3413000002'],
        ], null)]);

        $respuesta = $this->postJson('/api/admin/client/' . $client->id . '/employees/sync-from-empresa');

        $respuesta->assertStatus(200);
        $this->assertSame(2, $respuesta->json('created'));
        $this->assertSame(2, ClientEmployee::where('client_id', $client->id)->count());
    }

    /**
     * 🔴 CA13. Un error de un cliente (500) no corta el resto: el comando sigue con el próximo cliente y
     * sale con código 0. El resumen cuenta el error.
     *
     * El cliente que falla se crea primero, así que se procesa antes que el sano.
     *
     * @return void
     */
    public function test_un_error_no_corta(): void
    {
        $roto = $this->cliente_sincronizable('+5493415550006', 'https://api-roto.test');
        $sano = $this->cliente_sincronizable('+5493415550007', 'https://api-sano.test');

        $this->fakear_http([
            '*api-roto.test*' => Http::response(['message' => 'Server Error'], 500),
            '*api-sano.test*' => $this->respuesta_de_empleados([['id' => 41, 'name' => 'Sana', 'phone' => '3414000001']], true),
        ]);

        $codigo = Artisan::call('asistente:sincronizar-empleados');
        $salida = Artisan::output();

        $this->assertSame(0, $codigo, 'Un cliente caído no puede hacer fallar el comando.');
        $this->assertSame(0, ClientEmployee::where('client_id', $roto->id)->count());
        $this->assertSame(1, ClientEmployee::where('client_id', $sano->id)->count(), 'El sano se sincronizó igual.');
        $this->assertStringContainsString('errores=1', $salida);
        $this->assertStringContainsString('sincronizados=1', $salida);
    }

    /**
     * 🔴 CA13. El comando está programado cada hora, sin superponerse, en segundo plano y sin heredar el
     * candado del cron (el molde de `asistente:enviar-avisos`).
     *
     * @return void
     */
    public function test_esta_programado_cada_hora(): void
    {
        $eventos = array_values(array_filter(app(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'asistente:sincronizar-empleados') !== false;
        }));

        $this->assertCount(1, $eventos, 'Tiene que haber exactamente una sincronización de empleados agendada.');

        $evento = $eventos[0];
        $this->assertSame('0 * * * *', $evento->expression, 'Cada hora, en punto.');
        $this->assertTrue($evento->withoutOverlapping, 'Dos corridas a la vez pisarían los mismos empleados.');
        $this->assertTrue($evento->runInBackground, 'En primer plano clava el scheduler mientras espera a los clientes.');
        $this->assertStringStartsWith('exec 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&-; ', $evento->command);
    }

    // ---------------------------------------------------------------------------------------------
    // CA14: la casilla en la ficha del cliente
    // ---------------------------------------------------------------------------------------------

    /**
     * 🔴 CA14. La casilla «Sus empleados también hablan con el asistente» está declarada, es checkbox y nace
     * ENCENDIDA; y un cliente creado sin el campo la tiene en true.
     *
     * Cuidado con la diferencia con `asistente_whatsapp_activo`, que nace apagada: acá el default es true
     * (decisión P1). No lleva `only_show` ni `exclude_on_update` ni `not_persisted_on_model`: cualquiera de
     * los tres la sacaría del formulario o del guardado sin que la pantalla lo muestre.
     *
     * @return void
     */
    public function test_casilla_en_la_ficha_encendida_por_defecto(): void
    {
        $casilla = null;
        foreach (Client::properties() as $propiedad) {
            if (isset($propiedad['key']) && $propiedad['key'] === 'asistente_empleados_activo') {
                $casilla = $propiedad;
                break;
            }
        }

        $this->assertNotNull($casilla, 'La ficha del cliente tiene que declarar la casilla de empleados.');
        $this->assertSame('checkbox', $casilla['type']);
        $this->assertTrue($casilla['value'], 'La casilla nace encendida: sirve para apagar el asistente en un negocio.');
        $this->assertSame('Sus empleados también hablan con el asistente', $casilla['text']);
        $this->assertArrayNotHasKey('only_show', $casilla);
        $this->assertArrayNotHasKey('exclude_on_update', $casilla);
        $this->assertArrayNotHasKey('not_persisted_on_model', $casilla);

        /* También está en lo que declara ClientProperties directamente. */
        $claves = array_map(function (array $propiedad) {
            return isset($propiedad['key']) ? $propiedad['key'] : null;
        }, ClientProperties::all());
        $this->assertContains('asistente_empleados_activo', $claves);

        /* Un cliente creado SIN el campo la tiene encendida (default de la columna + cast boolean). */
        $client = $this->crear_cliente('+5493415550008')->fresh();
        $this->assertNotNull($client->asistente_empleados_activo, 'La columna no existe o no tiene default.');
        $this->assertTrue($client->asistente_empleados_activo);
    }

    /**
     * 🔴 CA14. La columna nace con `DEFAULT 1`, y la migración, vuelta a correr sobre una base con clientes,
     * los deja encendidos (los existentes también, no sólo los nuevos).
     *
     * `down()` seguido de `up()` con un cliente creado en el medio es la forma de comprobar que el default
     * completa las filas que ya estaban.
     *
     * 🔴 El DDL de MySQL confirma la transacción de la prueba, así que el cliente de en medio queda
     * escrito de verdad: se borra a mano en el `finally`, y el `finally` también deja la columna puesta
     * pase lo que pase, porque una prueba que deja la base sin ella rompe a todas las demás.
     *
     * @return void
     */
    public function test_default_de_la_columna_es_1(): void
    {
        $columna = DB::select("SHOW COLUMNS FROM clients LIKE 'asistente_empleados_activo'");

        $this->assertCount(1, $columna, 'La tabla clients no tiene la columna asistente_empleados_activo.');
        $this->assertSame('1', (string) $columna[0]->Default, 'El default de la columna tiene que ser 1 (encendido).');

        $migracion = $this->migracion_de_la_casilla();
        $creado_id = null;

        try {
            $migracion->down();
            $this->assertCount(0, DB::select("SHOW COLUMNS FROM clients LIKE 'asistente_empleados_activo'"), 'down() tiene que sacar la columna.');

            /* Cliente que ya existía cuando se agrega la columna. */
            $existente = $this->crear_cliente('+5493415550009');
            $creado_id = $existente->id;

            $migracion->up();

            $this->assertTrue(
                (bool) $existente->fresh()->asistente_empleados_activo,
                'Los clientes existentes quedan con la casilla encendida al correr la migración.'
            );

            /* up() sobre una base que ya la tiene no revienta (idempotente, con hasColumn). */
            $migracion->up();
        } finally {
            if (count(DB::select("SHOW COLUMNS FROM clients LIKE 'asistente_empleados_activo'")) === 0) {
                $migracion->up();
            }

            if ($creado_id !== null) {
                DB::table('clients')->where('id', $creado_id)->delete();
            }
        }
    }

    /**
     * 🔴 CA14. Desde la ficha del cliente (el ABM) se apaga la casilla y se vuelve a prender, y queda
     * persistido en las dos direcciones.
     *
     * Se compara con `assertSame(false, ...)` y no con `assertFalse((bool) ...)`: un campo que no llega a
     * la columna devuelve null, y `(bool) null` también es false.
     *
     * @return void
     */
    public function test_apagar_y_prender_desde_el_abm(): void
    {
        $this->admin_logueado();
        $client = $this->crear_cliente('+5493415550010');

        $this->putJson('/api/admin/client/' . $client->id, ['asistente_empleados_activo' => false])->assertStatus(200);
        $this->assertSame(false, $client->fresh()->asistente_empleados_activo, 'Apagar la casilla desde la ficha se persiste.');

        $this->putJson('/api/admin/client/' . $client->id, ['asistente_empleados_activo' => true])->assertStatus(200);
        $this->assertSame(true, $client->fresh()->asistente_empleados_activo, 'Y volver a prenderla también.');
    }
}
