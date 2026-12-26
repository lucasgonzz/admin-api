<?php

namespace Tests\Feature\RecapAnual;

use App\Jobs\SyncClientRecapJob;
use App\Models\Admin;
use App\Models\Client;
use App\Models\ClientRecap;
use App\Services\ClientRecapService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Publicar, reemplazar, dar de baja y listar el recap anual de un cliente (misión cruzada recap-anual-link, contrato C1).
 *
 * Cubre CA1, CA2, CA3 y CA9 del PLAN: `POST claude/clients/{client_id}/recaps/{year}`, `GET claude/recaps` y
 * `DELETE claude/clients/{client_id}/recaps/{year}`. Todo con datos inventados (nombres y un texto centinela): ningún
 * HTML ni dato de un cliente real entra a estos tests.
 */
class PublicacionDelRecapTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave de ingesta usada en las requests del test. */
    const CLAVE = 'clave-de-prueba-recap-publicacion';

    /**
     * Setea la clave de ingesta (el middleware `claude.task.key` es fail-closed), aísla el disco y la cola.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.claude_task_ingest.key' => self::CLAVE]);

        // El archivo del recap va al disco local privado: en el test, a un directorio temporal.
        Storage::fake('local');

        // Publicar encola el push al sistema del cliente: acá no se ejecuta, sólo se mira.
        Queue::fake();
    }

    /**
     * Headers con la clave de ingesta.
     *
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'X-Claude-Task-Key' => self::CLAVE,
            'Accept'            => 'application/json',
        ];
    }

    /**
     * Cliente del admin con un `user_id` propio.
     *
     * @param string   $nombre  Nombre del negocio (inventado).
     * @param int|null $user_id Id del dueño en el sistema del cliente.
     *
     * @return Client
     */
    private function crear_cliente(string $nombre, $user_id): Client
    {
        $client                  = new Client();
        $client->name            = $nombre;
        $client->company_name    = 'Empresa ' . $nombre;
        $client->slug            = Str::slug($nombre) . '-' . Str::random(8);
        $client->api_url         = 'https://ejemplo.test';
        $client->api_key         = 'clave-api-de-prueba';
        $client->inbound_api_key = 'clave-inbound';
        $client->is_active       = true;
        $client->user_id         = $user_id;
        $client->save();

        return $client;
    }

    /**
     * HTML mínimo de un recap, con título "{nombre} {año}: tu año" como el que arma el generador real.
     *
     * @param string $nombre     Nombre del negocio (se escapa en el título).
     * @param int    $year       Año del recap.
     * @param string $centinela  Texto que identifica este contenido.
     *
     * @return string
     */
    private function html_de_prueba(string $nombre, int $year, string $centinela): string
    {
        $titulo = htmlspecialchars($nombre . ' ' . $year . ': tu año', ENT_QUOTES, 'UTF-8');

        return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>' . $titulo . '</title>'
            . '<style>body{margin:0}</style></head><body><p>' . $centinela . '</p></body></html>';
    }

    /**
     * Publica un recap por la ruta de C1.
     *
     * @param int         $client_id Cliente del admin.
     * @param int         $year      Año.
     * @param string      $html      Contenido del archivo.
     * @param array       $campos    Campos del formulario (nombre, user_id, reiniciar_visto).
     * @param array|null  $headers   Headers (por defecto, con clave).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function publicar(int $client_id, int $year, string $html, array $campos, $headers = null)
    {
        $campos['archivo'] = UploadedFile::fake()->createWithContent('recap.html', $html);

        return $this->post(
            '/api/claude/clients/' . $client_id . '/recaps/' . $year,
            $campos,
            $headers === null ? $this->headers() : $headers
        );
    }

    /**
     * Cantidad de archivos que hay en el directorio de recaps del disco privado.
     *
     * @return int
     */
    private function archivos_guardados(): int
    {
        return count(Storage::disk('local')->allFiles('recaps'));
    }

    /**
     * Código (token) de la última parte de la URL del recap.
     *
     * @param string $url URL pública.
     *
     * @return string
     */
    private function token_de(string $url): string
    {
        return substr($url, strrpos($url, '/') + 1);
    }

    /* ------------------------------------------------------------------------------------------
     | CA1 — publicar
     |----------------------------------------------------------------------------------------- */

    /**
     * Publicar un HTML válido da 201 y un link con código de 24 caracteres; el archivo no lleva el código en el nombre.
     *
     * @return void
     */
    public function test_publica_y_devuelve_el_link(): void
    {
        $client = $this->crear_cliente('Ferreteria Aurora', 4100);
        $html   = $this->html_de_prueba('Ferreteria Aurora', 2026, 'CENTINELA-PUB-1');

        $respuesta = $this->publicar($client->id, 2026, $html, ['nombre' => 'Ferreteria Aurora', 'user_id' => 4100]);

        $respuesta->assertStatus(201);
        $recap = $respuesta->json('recap');

        $this->assertSame($client->id, $recap['client_id']);
        $this->assertSame(4100, $recap['user_id']);
        $this->assertSame('Ferreteria Aurora', $recap['nombre']);
        $this->assertSame(2026, $recap['year']);
        $this->assertTrue($recap['publicado']);
        $this->assertSame(strlen($html), $recap['bytes']);
        $this->assertFalse($recap['visto']);
        $this->assertNull($recap['visto_at']);
        $this->assertSame(0, $recap['vistas']);
        $this->assertSame('pendiente', $recap['sistema']['estado']);
        $this->assertFalse($recap['sistema']['al_dia']);

        // La URL tiene la forma exacta del contrato y la de prueba es la misma con ?prueba=1.
        $this->assertMatchesRegularExpression('~^https?://[^/]+/recap/[A-Za-z0-9]{24}$~', $recap['url']);
        $this->assertSame($recap['url'] . '?prueba=1', $recap['url_de_prueba']);

        // El archivo quedó en el disco privado y su nombre no contiene el código.
        $archivos = Storage::disk('local')->allFiles('recaps');
        $this->assertCount(1, $archivos);
        $this->assertStringNotContainsString($this->token_de($recap['url']), $archivos[0]);
        $this->assertSame($html, Storage::disk('local')->get($archivos[0]));

        // Publicar encola un push (el sistema del cliente se entera del link).
        Queue::assertPushed(SyncClientRecapJob::class, 1);
    }

    /* ------------------------------------------------------------------------------------------
     | CA2 — reemplazar
     |----------------------------------------------------------------------------------------- */

    /**
     * Publicar de nuevo el mismo cliente y año da 200, la misma URL, el contenido nuevo, y borra el archivo viejo.
     *
     * @return void
     */
    public function test_reemplaza_sin_cambiar_el_link(): void
    {
        $client = $this->crear_cliente('Libreria Delta', 4200);
        $campos = ['nombre' => 'Libreria Delta', 'user_id' => 4200];

        $primera = $this->publicar($client->id, 2026, $this->html_de_prueba('Libreria Delta', 2026, 'CENTINELA-VIEJO'), $campos);
        $primera->assertStatus(201);
        $url = $primera->json('recap.url');

        // Una vista previa antes del reemplazo: tiene que sobrevivir.
        $this->post('/recap/' . $this->token_de($url) . '/visto');
        $fila = DB::table('client_recaps')->where('client_id', $client->id)->first();
        $this->assertNotNull($fila->first_viewed_at);

        $segunda = $this->publicar($client->id, 2026, $this->html_de_prueba('Libreria Delta', 2026, 'CENTINELA-NUEVO'), $campos);
        $segunda->assertStatus(200);

        $this->assertSame($url, $segunda->json('recap.url'));
        $this->assertTrue($segunda->json('recap.visto'), 'Reemplazar no tiene que borrar el visto.');
        $this->assertSame(1, $this->archivos_guardados(), 'El archivo viejo tiene que borrarse.');

        $contenido = $this->get('/recap/' . $this->token_de($url) . '?prueba=1')->getContent();
        $this->assertStringContainsString('CENTINELA-NUEVO', $contenido);
        $this->assertStringNotContainsString('CENTINELA-VIEJO', $contenido);

        // Una sola fila por cliente y año.
        $this->assertSame(1, DB::table('client_recaps')->where('client_id', $client->id)->count());
    }

    /**
     * Con reiniciar_visto=1 vuelve a "no visto" (se borran las fechas, se conserva el contador).
     *
     * @return void
     */
    public function test_reiniciar_visto(): void
    {
        $client = $this->crear_cliente('Kiosco Epsilon', 4300);
        $campos = ['nombre' => 'Kiosco Epsilon', 'user_id' => 4300];
        $html   = $this->html_de_prueba('Kiosco Epsilon', 2026, 'CENTINELA-REINICIO');

        $url = $this->publicar($client->id, 2026, $html, $campos)->json('recap.url');
        $this->post('/recap/' . $this->token_de($url) . '/visto');

        $reinicio = $this->publicar($client->id, 2026, $html, $campos + ['reiniciar_visto' => '1']);

        $reinicio->assertStatus(200);
        $this->assertFalse($reinicio->json('recap.visto'));
        $this->assertNull($reinicio->json('recap.visto_at'));
        $this->assertNull($reinicio->json('recap.ultima_vista_at'));
        $this->assertSame(1, $reinicio->json('recap.vistas'), 'El contador de vistas se conserva.');
        $this->assertSame($url, $reinicio->json('recap.url'));
    }

    /**
     * Publicar de nuevo después de una baja da 201 (publicación nueva) y un código distinto.
     *
     * @return void
     */
    public function test_publicar_tras_una_baja_da_201_y_otro_codigo(): void
    {
        $client = $this->crear_cliente('Panaderia Zeta', 4400);
        $campos = ['nombre' => 'Panaderia Zeta', 'user_id' => 4400];
        $html   = $this->html_de_prueba('Panaderia Zeta', 2026, 'CENTINELA-BAJA');

        $url_vieja = $this->publicar($client->id, 2026, $html, $campos)->json('recap.url');

        $baja = $this->deleteJson('/api/claude/clients/' . $client->id . '/recaps/2026', [], $this->headers());
        $baja->assertStatus(200);
        $this->assertFalse($baja->json('recap.publicado'));
        $this->assertNull($baja->json('recap.url'));
        $this->assertNull($baja->json('recap.url_de_prueba'));
        $this->assertNull($baja->json('recap.bytes'));
        $this->assertSame(0, $this->archivos_guardados(), 'La baja borra el archivo.');

        $de_nuevo = $this->publicar($client->id, 2026, $html, $campos);
        $de_nuevo->assertStatus(201);
        $this->assertNotSame($url_vieja, $de_nuevo->json('recap.url'));
        $this->assertSame(1, DB::table('client_recaps')->where('client_id', $client->id)->count());
    }

    /**
     * La baja es idempotente (otra baja da 200 y no encola otro push) y sin recap previo da 404 recap_no_encontrado.
     *
     * @return void
     */
    public function test_la_baja_es_idempotente_y_sin_recap_da_404(): void
    {
        $client = $this->crear_cliente('Verduleria Eta', 4500);

        $this->deleteJson('/api/claude/clients/' . $client->id . '/recaps/2026', [], $this->headers())
            ->assertStatus(404)
            ->assertJsonPath('error', 'recap_no_encontrado');

        $this->publicar($client->id, 2026, $this->html_de_prueba('Verduleria Eta', 2026, 'CENTINELA-IDEM'), ['nombre' => 'Verduleria Eta', 'user_id' => 4500]);

        $this->deleteJson('/api/claude/clients/' . $client->id . '/recaps/2026', [], $this->headers())->assertStatus(200);
        Queue::fake();
        $this->deleteJson('/api/claude/clients/' . $client->id . '/recaps/2026', [], $this->headers())
            ->assertStatus(200)
            ->assertJsonPath('recap.publicado', false);

        Queue::assertNothingPushed();
    }

    /* ------------------------------------------------------------------------------------------
     | CA3 — rechazos sin escribir nada
     |----------------------------------------------------------------------------------------- */

    /**
     * Un user_id de otro negocio da 422 negocio_no_coincide y no escribe nada (el caso 34 con 188 de la base compartida).
     *
     * @return void
     */
    public function test_rechaza_otro_negocio(): void
    {
        $client = $this->crear_cliente('Ferreteria Aurora', 4600);
        $html   = $this->html_de_prueba('Ferreteria Aurora', 2026, 'CENTINELA-OTRO');

        $this->publicar($client->id, 2026, $html, ['nombre' => 'Ferreteria Aurora', 'user_id' => 188])
            ->assertStatus(422)
            ->assertJsonPath('error', 'negocio_no_coincide');

        // Un cliente sin user_id cargado en el admin tampoco coincide con nadie.
        $sin_user = $this->crear_cliente('Sin Dueño Cargado', null);
        $this->publicar($sin_user->id, 2026, $this->html_de_prueba('Sin Dueño Cargado', 2026, 'X'), ['nombre' => 'Sin Dueño Cargado', 'user_id' => 4600])
            ->assertStatus(422)
            ->assertJsonPath('error', 'negocio_no_coincide');

        $this->assertSame(0, DB::table('client_recaps')->count());
        $this->assertSame(0, $this->archivos_guardados());
        Queue::assertNothingPushed();
    }

    /**
     * Un HTML cuyo título es de otro negocio o de otro año da 422 titulo_no_coincide y no escribe nada.
     *
     * @return void
     */
    public function test_rechaza_titulo_de_otro(): void
    {
        $client = $this->crear_cliente('Ferreteria Aurora', 4700);
        $campos = ['nombre' => 'Ferreteria Aurora', 'user_id' => 4700];

        // Título de otro negocio.
        $this->publicar($client->id, 2026, $this->html_de_prueba('Libreria Delta', 2026, 'X'), $campos)
            ->assertStatus(422)
            ->assertJsonPath('error', 'titulo_no_coincide');

        // Título de otro año.
        $this->publicar($client->id, 2026, $this->html_de_prueba('Ferreteria Aurora', 2025, 'X'), $campos)
            ->assertStatus(422)
            ->assertJsonPath('error', 'titulo_no_coincide');

        // Sin <title>.
        $sin_titulo = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>Ferreteria Aurora 2026</body></html>';
        $this->publicar($client->id, 2026, $sin_titulo, $campos)
            ->assertStatus(422)
            ->assertJsonPath('error', 'titulo_no_coincide');

        $this->assertSame(0, DB::table('client_recaps')->count());
        $this->assertSame(0, $this->archivos_guardados());
    }

    /**
     * Archivo inválido (más de 12 MB, sin </body>, sin <meta charset> arriba, no UTF-8, año fuera de rango, sin archivo): 422.
     *
     * @return void
     */
    public function test_rechaza_archivo_invalido(): void
    {
        $client = $this->crear_cliente('Ferreteria Aurora', 4800);
        $campos = ['nombre' => 'Ferreteria Aurora', 'user_id' => 4800];
        $valido = $this->html_de_prueba('Ferreteria Aurora', 2026, 'CENTINELA-INV');

        // Más de 12 MB (12582912 bytes): un byte de más ya es rechazo.
        $enorme = str_replace('</body>', str_repeat('a', 12582912 - strlen($valido) + 8) . '</body>', $valido);
        $this->assertGreaterThan(12582912, strlen($enorme));
        $this->publicar($client->id, 2026, $enorme, $campos)->assertStatus(422)->assertJsonPath('error', 'validacion');

        // Sin </body>.
        $this->publicar($client->id, 2026, str_replace('</body>', '', $valido), $campos)->assertStatus(422)->assertJsonPath('error', 'validacion');

        // <meta charset fuera de los primeros 2048 bytes.
        $tarde = str_replace('<meta charset="utf-8">', '<!-- ' . str_repeat('x', 2100) . ' --><meta charset="utf-8">', $valido);
        $this->publicar($client->id, 2026, $tarde, $campos)->assertStatus(422)->assertJsonPath('error', 'validacion');

        // No UTF-8 (un byte suelto 0xE9 es Latin-1).
        $latin1 = str_replace('CENTINELA-INV', "caf\xE9", $valido);
        $this->publicar($client->id, 2026, $latin1, $campos)->assertStatus(422)->assertJsonPath('error', 'validacion');

        // Año fuera de 2020..2100.
        $this->publicar($client->id, 2019, $this->html_de_prueba('Ferreteria Aurora', 2019, 'X'), $campos)->assertStatus(422)->assertJsonPath('error', 'validacion');

        // Sin archivo.
        $this->post('/api/claude/clients/' . $client->id . '/recaps/2026', $campos, $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('error', 'validacion');

        // Sin nombre.
        $this->publicar($client->id, 2026, $valido, ['user_id' => 4800])->assertStatus(422)->assertJsonPath('error', 'validacion');

        $this->assertSame(0, DB::table('client_recaps')->count());
        $this->assertSame(0, $this->archivos_guardados());
    }

    /**
     * Cliente inexistente: 404 cliente_no_encontrado.
     *
     * @return void
     */
    public function test_cliente_inexistente_da_404(): void
    {
        $this->publicar(99999999, 2026, $this->html_de_prueba('Nadie', 2026, 'X'), ['nombre' => 'Nadie', 'user_id' => 1])
            ->assertStatus(404)
            ->assertJsonPath('error', 'cliente_no_encontrado');
    }

    /**
     * Sin la clave de ingesta, las tres rutas dan 401 y no se escribe nada.
     *
     * @return void
     */
    public function test_sin_clave_401(): void
    {
        $client = $this->crear_cliente('Ferreteria Aurora', 4900);
        $html   = $this->html_de_prueba('Ferreteria Aurora', 2026, 'CENTINELA-SC');
        $sin    = ['Accept' => 'application/json'];

        $this->publicar($client->id, 2026, $html, ['nombre' => 'Ferreteria Aurora', 'user_id' => 4900], $sin)->assertStatus(401);
        $this->getJson('/api/claude/recaps', $sin)->assertStatus(401);
        $this->deleteJson('/api/claude/clients/' . $client->id . '/recaps/2026', [], $sin)->assertStatus(401);

        $this->assertSame(0, DB::table('client_recaps')->count());
        $this->assertSame(0, $this->archivos_guardados());
    }

    /* ------------------------------------------------------------------------------------------
     | Ronda 2 — cada cambio sube la versión y encola un push
     |----------------------------------------------------------------------------------------- */

    /**
     * Versión del estado de la fila de un cliente y año.
     *
     * @param int $client_id Cliente.
     * @param int $year      Año.
     *
     * @return int
     */
    private function version_del_estado(int $client_id, int $year = 2026): int
    {
        return (int) DB::table('client_recaps')->where('client_id', $client_id)->where('year', $year)->value('state_version');
    }

    /**
     * Publicar, reemplazar, reiniciar el visto y dar de baja suben `state_version` en 1 y encolan UN push cada uno; una baja repetida, ninguno.
     *
     * @return void
     */
    public function test_cada_cambio_sube_la_version_y_encola_un_push(): void
    {
        $client = $this->crear_cliente('Ferreteria Aurora', 5300);
        $campos = ['nombre' => 'Ferreteria Aurora', 'user_id' => 5300];
        $html   = $this->html_de_prueba('Ferreteria Aurora', 2026, 'CENTINELA-VERSION');

        // Publicación nueva.
        $this->publicar($client->id, 2026, $html, $campos)->assertStatus(201);
        $this->assertSame(1, $this->version_del_estado($client->id));
        Queue::assertPushed(SyncClientRecapJob::class, 1);

        // Reemplazo.
        Queue::fake();
        $this->publicar($client->id, 2026, $html, $campos)->assertStatus(200);
        $this->assertSame(2, $this->version_del_estado($client->id));
        Queue::assertPushed(SyncClientRecapJob::class, 1);

        // Reemplazo con reinicio del visto.
        Queue::fake();
        $this->publicar($client->id, 2026, $html, $campos + ['reiniciar_visto' => '1'])->assertStatus(200);
        $this->assertSame(3, $this->version_del_estado($client->id));
        Queue::assertPushed(SyncClientRecapJob::class, 1);

        // Baja.
        Queue::fake();
        $this->deleteJson('/api/claude/clients/' . $client->id . '/recaps/2026', [], $this->headers())->assertStatus(200);
        $this->assertSame(4, $this->version_del_estado($client->id));
        Queue::assertPushed(SyncClientRecapJob::class, 1);
        Queue::assertPushed(SyncClientRecapJob::class, function ($job) {
            return $job->connection === 'database';
        });

        // Baja repetida: nada cambia, nada se encola.
        Queue::fake();
        $this->deleteJson('/api/claude/clients/' . $client->id . '/recaps/2026', [], $this->headers())->assertStatus(200);
        $this->assertSame(4, $this->version_del_estado($client->id));
        Queue::assertNothingPushed();

        // Publicar después de la baja.
        Queue::fake();
        $this->publicar($client->id, 2026, $html, $campos)->assertStatus(201);
        $this->assertSame(5, $this->version_del_estado($client->id));
        Queue::assertPushed(SyncClientRecapJob::class, 1);
    }

    /**
     * Si el guardado falla (nombre más largo que la columna) no cambia NADA: ni la fila, ni la versión, ni el archivo viejo; el archivo nuevo se borra y no se encola nada.
     *
     * @return void
     */
    public function test_si_el_guardado_falla_no_queda_nada_a_medias(): void
    {
        $client   = $this->crear_cliente('Ferreteria Aurora', 5400);
        $servicio = app(ClientRecapService::class);

        // Publicación nueva que falla: sin fila y sin archivos.
        try {
            $servicio->publish($client, 2026, str_repeat('N', 300), $this->html_de_prueba('Ferreteria Aurora', 2026, 'X'));
            $this->fail('Tenía que fallar el guardado.');
        } catch (\Illuminate\Database\QueryException $error) {
            $this->assertSame(0, DB::table('client_recaps')->count());
            $this->assertSame(0, $this->archivos_guardados());
            Queue::assertNothingPushed();
        }

        // Reemplazo que falla: todo igual que antes.
        $servicio->publish($client, 2026, 'Ferreteria Aurora', $this->html_de_prueba('Ferreteria Aurora', 2026, 'VIEJO'));
        $antes   = DB::table('client_recaps')->where('client_id', $client->id)->first();
        Queue::fake();

        try {
            $servicio->publish($client, 2026, str_repeat('N', 300), $this->html_de_prueba('Ferreteria Aurora', 2026, 'NUEVO'));
            $this->fail('Tenía que fallar el guardado.');
        } catch (\Illuminate\Database\QueryException $error) {
            $despues = DB::table('client_recaps')->where('client_id', $client->id)->first();
            $this->assertEquals($antes, $despues);
            $this->assertSame(1, $this->archivos_guardados(), 'El archivo viejo sigue y el nuevo se borró.');
            $this->assertStringContainsString('VIEJO', Storage::disk('local')->get($antes->file_path));
            Queue::assertNothingPushed();
        }
    }

    /* ------------------------------------------------------------------------------------------
     | Ronda 2 — identidad del negocio cuando dos clientes comparten user_id
     |----------------------------------------------------------------------------------------- */

    /**
     * Dos clientes con el mismo user_id (caso real 62 y 68): sin `cliente` es 422 negocio_ambiguo; con `cliente` tiene que ser el de la URL.
     *
     * @return void
     */
    public function test_con_user_id_repetido_el_campo_cliente_decide(): void
    {
        $kiosco = $this->crear_cliente('Kiosco Verde', 5500);
        $feito  = $this->crear_cliente('Feitoamao', 5501);

        // El admin no deja repetir el user_id por Eloquent: el repetido nace como en producción, directo en la tabla.
        DB::table('clients')->where('id', $feito->id)->update(['user_id' => 5500]);

        $html_kiosco = $this->html_de_prueba('Kiosco Verde', 2026, 'CENTINELA-KIOSCO');
        $campos      = ['nombre' => 'Kiosco Verde', 'user_id' => 5500];

        // Sin `cliente`: ambiguo, y no se escribe nada.
        $this->publicar($kiosco->id, 2026, $html_kiosco, $campos)
            ->assertStatus(422)
            ->assertJsonPath('error', 'negocio_ambiguo');
        $this->assertSame(0, DB::table('client_recaps')->count());
        $this->assertSame(0, $this->archivos_guardados());

        // Con el `cliente` del OTRO negocio: no coincide.
        $this->publicar($kiosco->id, 2026, $html_kiosco, $campos + ['cliente' => 'Feitoamao'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'negocio_no_coincide');
        $this->assertSame(0, DB::table('client_recaps')->count());
        $this->assertSame(0, $this->archivos_guardados());

        // Con el suyo, sin distinguir mayúsculas ni espacios de más: publica.
        $this->publicar($kiosco->id, 2026, $html_kiosco, $campos + ['cliente' => '  KIOSCO   verde '])->assertStatus(201);

        // El otro cliente, con su propio nombre.
        $this->publicar($feito->id, 2026, $this->html_de_prueba('Feitoamao', 2026, 'X'), ['nombre' => 'Feitoamao', 'user_id' => 5500, 'cliente' => 'feitoamao'])->assertStatus(201);
        $this->assertSame(2, DB::table('client_recaps')->count());
    }

    /**
     * `cliente` puede ser el name, el company_name o el slug, sin distinguir tildes; y vale también cuando el user_id es único (si no coincide, 422).
     *
     * @return void
     */
    public function test_cliente_acepta_name_company_name_o_slug_sin_tildes(): void
    {
        $client               = $this->crear_cliente('Panadería Ñandú', 5600);
        $client->company_name = 'Ñandú Alimentos S.R.L.';
        $client->slug         = 'panaderia-nandu';
        $client->save();

        $html   = $this->html_de_prueba('Panadería Ñandú', 2026, 'CENTINELA-TILDES');
        $campos = ['nombre' => 'Panadería Ñandú', 'user_id' => 5600];

        foreach (['panaderia nandu', 'ÑANDÚ ALIMENTOS s.r.l.', 'Panaderia-Nandu'] as $indice => $cliente) {
            $this->publicar($client->id, 2026, $html, $campos + ['cliente' => $cliente])
                ->assertStatus($indice === 0 ? 201 : 200);
        }

        // Un texto que no es ninguno de los tres (aunque lo contenga) no sirve.
        $this->publicar($client->id, 2026, $html, $campos + ['cliente' => 'Panaderia'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'negocio_no_coincide');
    }

    /* ------------------------------------------------------------------------------------------
     | Ronda 2 — las rutas genéricas del panel no llegan a client_recaps
     |----------------------------------------------------------------------------------------- */

    /**
     * `search`, `search-from-modal`, `mass-update` y `meta` dan 404 para ClientRecap con cualquier escritura del nombre,
     * aunque la clase ya esté cargada; no devuelven filas ni cambian `token` ni `file_path`.
     *
     * @return void
     */
    public function test_las_rutas_genericas_no_resuelven_client_recap(): void
    {
        $admin           = new Admin();
        $admin->name     = 'Admin de recaps';
        $admin->email    = 'recaps-' . Str::random(8) . '@test.local';
        $admin->password = bcrypt('secret');
        $admin->save();
        Sanctum::actingAs($admin);

        $client = $this->crear_cliente('Ferreteria Aurora', 5700);
        $url    = $this->publicar($client->id, 2026, $this->html_de_prueba('Ferreteria Aurora', 2026, 'CENTINELA-GEN'), ['nombre' => 'Ferreteria Aurora', 'user_id' => 5700])->json('recap.url');
        $fila   = DB::table('client_recaps')->where('client_id', $client->id)->first();

        // La clase ya cargada en memoria (el caso que una reja por class_exists no cubre).
        $this->assertTrue(class_exists(ClientRecap::class));
        $this->assertSame($fila->id, ClientRecap::first()->id);

        $nombres = ['client_recap', 'client-recap', 'ClientRecap', 'clientrecap', 'CLIENT_RECAP', '%5CClientRecap', 'ClientRecap%5C', 'App%5CModels%5CClientRecap', 'Client%5CRecap'];

        foreach ($nombres as $nombre) {
            $respuesta = $this->postJson('/api/admin/search/' . $nombre . '/null/1', ['filters' => []]);
            $this->assertSame(404, $respuesta->getStatusCode(), 'search/' . $nombre);
            $this->assertStringNotContainsString(substr($url, -24), (string) $respuesta->getContent());

            $respuesta = $this->postJson('/api/admin/search-from-modal/' . $nombre, ['query_value' => 'a', 'props_to_filter' => ['token']]);
            $this->assertSame(404, $respuesta->getStatusCode(), 'search-from-modal/' . $nombre);
            $this->assertStringNotContainsString(substr($url, -24), (string) $respuesta->getContent());

            $this->assertSame(404, $this->getJson('/api/admin/meta/' . $nombre)->getStatusCode(), 'meta/' . $nombre);

            $this->assertSame(404, $this->postJson('/api/admin/mass-update/' . $nombre, [
                'models_id'   => [$fila->id],
                'update_form' => [
                    ['type' => 'text', 'key' => 'token', 'value' => 'AAAAAAAAAAAAAAAAAAAAAAAA'],
                    ['type' => 'text', 'key' => 'file_path', 'value' => 'otro/secreto.txt'],
                ],
            ])->getStatusCode(), 'mass-update/' . $nombre);
        }

        $despues = DB::table('client_recaps')->where('id', $fila->id)->first();
        $this->assertSame($fila->token, $despues->token);
        $this->assertSame($fila->file_path, $despues->file_path);
    }

    /**
     * `column-preferences/{modelo}` (GET y PUT) con las mismas variantes de nombre que el test de rutas genéricas: sólo
     * lee y guarda preferencias de columnas por nombre; no devuelve el código del link, `file_path` ni dato alguno del
     * recap (nombre centinela incluido) y la fila de `client_recaps` queda idéntica, atributo por atributo.
     *
     * @return void
     */
    public function test_column_preferences_no_expone_ni_toca_client_recap(): void
    {
        $admin           = new Admin();
        $admin->name     = 'Admin de recaps';
        $admin->email    = 'recaps-' . Str::random(8) . '@test.local';
        $admin->password = bcrypt('secret');
        $admin->save();
        Sanctum::actingAs($admin);

        $centinela = 'CENTINELA-COLPREF-NOMBRE';
        $client    = $this->crear_cliente($centinela, 5800);
        $url       = $this->publicar($client->id, 2026, $this->html_de_prueba($centinela, 2026, 'CENTINELA-COLPREF'), ['nombre' => $centinela, 'user_id' => 5800])->json('recap.url');

        // Fila cruda antes: todos los atributos tal cual están en la base.
        $antes = (array) DB::table('client_recaps')->where('client_id', $client->id)->first();
        $this->assertNotEmpty($antes);
        $this->assertNotEmpty($antes['token']);
        $this->assertNotEmpty($antes['file_path']);

        // Cosas que jamás deben aparecer en una respuesta de preferencias de columnas.
        $prohibidos = [substr($url, -24), $antes['token'], $antes['file_path'], $centinela, 'CENTINELA-COLPREF'];

        // Las mismas variantes de nombre que `test_las_rutas_genericas_no_resuelven_client_recap`.
        $nombres = ['client_recap', 'client-recap', 'ClientRecap', 'clientrecap', 'CLIENT_RECAP', '%5CClientRecap', 'ClientRecap%5C', 'App%5CModels%5CClientRecap', 'Client%5CRecap'];

        // Control positivo: cuántos pedidos dieron el 200 esperado (la ruta existe y responde; no es un 404/405 por ruta mal escrita).
        $respondidos = 0;

        // Primero todas las lecturas: aún no hay preferencias guardadas, así que cada GET devuelve 200 con `properties` vacío
        // (la colación de la base ignora mayúsculas, por eso las escrituras van después y no se mezclan con las lecturas).
        foreach ($nombres as $nombre) {
            $lectura = $this->getJson('/api/admin/column-preferences/' . $nombre);
            $this->assertSame(200, $lectura->getStatusCode(), 'GET column-preferences/' . $nombre);
            $this->assertSame([], $lectura->json('properties'), 'GET column-preferences/' . $nombre);
            foreach ($prohibidos as $texto) {
                $this->assertStringNotContainsString($texto, (string) $lectura->getContent(), 'GET ' . $nombre . ' filtra ' . $texto);
            }
            $respondidos++;
        }

        // Después las escrituras: el PUT guarda lo que se le manda en admin_column_preferences y lo devuelve.
        foreach ($nombres as $nombre) {
            $escritura = $this->putJson('/api/admin/column-preferences/' . $nombre, ['properties' => ['ancho' => 120]]);
            $this->assertSame(200, $escritura->getStatusCode(), 'PUT column-preferences/' . $nombre);
            $this->assertSame(['ancho' => 120], $escritura->json('properties'), 'PUT column-preferences/' . $nombre);
            foreach ($prohibidos as $texto) {
                $this->assertStringNotContainsString($texto, (string) $escritura->getContent(), 'PUT ' . $nombre . ' filtra ' . $texto);
            }
            $respondidos++;
        }

        // Una lectura posterior devuelve lo guardado: el PUT fue real y su alcance es la tabla de preferencias.
        $this->assertSame(['ancho' => 120], $this->getJson('/api/admin/column-preferences/ClientRecap')->json('properties'));
        $this->assertSame(count($nombres) * 2, $respondidos);

        // La fila de client_recaps quedó idéntica, con todos sus atributos crudos.
        $despues = (array) DB::table('client_recaps')->where('client_id', $client->id)->first();
        $this->assertSame($antes, $despues);
        $this->assertSame(1, DB::table('client_recaps')->where('client_id', $client->id)->count());
    }

    /* ------------------------------------------------------------------------------------------
     | CA9 — listado
     |----------------------------------------------------------------------------------------- */

    /**
     * `GET claude/recaps` filtra por cliente y año y devuelve la forma de C1, ordenado por año desc.
     *
     * @return void
     */
    public function test_lista_y_filtra(): void
    {
        $uno  = $this->crear_cliente('Ferreteria Aurora', 5100);
        $dos  = $this->crear_cliente('Libreria Delta', 5200);

        $this->publicar($uno->id, 2025, $this->html_de_prueba('Ferreteria Aurora', 2025, 'A'), ['nombre' => 'Ferreteria Aurora', 'user_id' => 5100]);
        $this->publicar($uno->id, 2026, $this->html_de_prueba('Ferreteria Aurora', 2026, 'B'), ['nombre' => 'Ferreteria Aurora', 'user_id' => 5100]);
        $this->publicar($dos->id, 2026, $this->html_de_prueba('Libreria Delta', 2026, 'C'), ['nombre' => 'Libreria Delta', 'user_id' => 5200]);

        // Sin filtros: los tres, por año descendente.
        $todos = $this->getJson('/api/claude/recaps', $this->headers());
        $todos->assertStatus(200);
        $anios = array_map(function ($recap) {
            return $recap['year'];
        }, $todos->json('recaps'));
        $this->assertSame([2026, 2026, 2025], $anios);

        // Por cliente.
        $por_cliente = $this->getJson('/api/claude/recaps?client_id=' . $uno->id, $this->headers());
        $this->assertCount(2, $por_cliente->json('recaps'));

        // Por año.
        $por_anio = $this->getJson('/api/claude/recaps?year=2025', $this->headers());
        $this->assertCount(1, $por_anio->json('recaps'));
        $this->assertSame($uno->id, $por_anio->json('recaps.0.client_id'));

        // Por los dos.
        $uno_2026 = $this->getJson('/api/claude/recaps?client_id=' . $dos->id . '&year=2026', $this->headers());
        $this->assertCount(1, $uno_2026->json('recaps'));

        // La forma de C1: todas las claves del contrato.
        $claves = ['client_id', 'user_id', 'nombre', 'year', 'publicado', 'url', 'url_de_prueba', 'bytes', 'publicado_at',
            'visto', 'visto_at', 'ultima_vista_at', 'vistas', 'sistema'];
        $recap = $uno_2026->json('recaps.0');
        foreach ($claves as $clave) {
            $this->assertArrayHasKey($clave, $recap, 'Falta la clave ' . $clave . ' del contrato C1.');
        }
        $this->assertSame(['estado', 'al_dia', 'mensaje', 'sincronizado_at'], array_keys($recap['sistema']));

        // Sin coincidencias: lista vacía.
        $this->assertSame([], $this->getJson('/api/claude/recaps?client_id=' . $dos->id . '&year=2024', $this->headers())->json('recaps'));
    }

    /**
     * Las tres rutas están descriptas en el catálogo `claude/*` (la reja completa la corre CatalogoDeEndpointsDeClaudeTest).
     *
     * @return void
     */
    public function test_las_tres_rutas_estan_en_el_catalogo(): void
    {
        $catalogo = config('claude_catalog.endpoints');
        $this->assertIsArray($catalogo);

        foreach (['POST api/claude/clients/{client_id}/recaps/{year}', 'GET api/claude/recaps', 'DELETE api/claude/clients/{client_id}/recaps/{year}'] as $clave) {
            $this->assertArrayHasKey($clave, $catalogo, 'Falta describir ' . $clave . ' en config/claude_catalog.php.');
        }
    }
}
