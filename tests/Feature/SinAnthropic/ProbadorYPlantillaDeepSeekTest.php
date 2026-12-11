<?php

namespace Tests\Feature\SinAnthropic;

use App\Models\Admin;
use App\Models\Client;
use App\Models\ClientApi;
use App\Models\EnvTemplate;
use App\Services\EnvSshService;
use App\Services\ProbadorDeClaves;
use Database\Seeders\EnvTemplateDeepSeekSeeder;
use Database\Seeders\EnvTemplateSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fakes\EnvSshServiceFake;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\TestCase;

/**
 * CA3 (h) e (i) de `producto-sin-anthropic`: el probador de claves de la plantilla `.env` prueba
 * `DEEPSEEK_API_KEY` (y ya no `ANTHROPIC_API_KEY`), y la plantilla de los clientes siembra `DEEPSEEK_API_KEY`.
 *
 * - `GET {deepseek}/models` con `Authorization: Bearer` (no consume tokens); 200 válida, 401/403 rechazada,
 *   cualquier otra cosa no concluyente. La clave nunca aparece en la respuesta ni en un mensaje.
 * - `ANTHROPIC_API_KEY` pasa a "no soportada": no hay prueba y no sale ningún pedido a nadie.
 * - `EnvTemplateSeeder` siembra `DEEPSEEK_API_KEY` y ya no `ANTHROPIC_API_KEY`; `EnvTemplateDeepSeekSeeder`
 *   (standalone, para producción) agrega la fila si falta, es idempotente y no toca la de Anthropic.
 */
class ProbadorYPlantillaDeepSeekTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave falsa. */
    private const CLAVE = 'sk-ds-test-0123456789ABCDEF';

    /** URL de modelos de DeepSeek (no consume tokens). */
    private const URL_MODELOS = 'https://api.deepseek.com/models';

    /**
     * @var EnvSshServiceFake
     */
    private $ssh_fake;

    /**
     * Qué contesta DeepSeek simulado (una función que devuelve la respuesta o lanza la excepción).
     *
     * @var callable
     */
    private $deepseek;

    /**
     * Hermético: sin filas ajenas de `env_templates` y con DeepSeek simulado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        EnvTemplate::query()->delete();

        $this->ssh_fake = new EnvSshServiceFake();
        $this->app->instance(EnvSshService::class, $this->ssh_fake);

        $this->responder(200, ['data' => [['id' => 'deepseek-flash']]]);

        Http::fake(function () {
            return call_user_func($this->deepseek);
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // El probador (servicio)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Soporta `DEEPSEEK_API_KEY` y no `ANTHROPIC_API_KEY`.
     *
     * @return void
     */
    public function test_el_probador_soporta_deepseek_y_ya_no_anthropic(): void
    {
        $probador = new ProbadorDeClaves();

        $this->assertTrue($probador->es_soportada('DEEPSEEK_API_KEY'));
        $this->assertTrue($probador->es_soportada('deepseek_api_key'));
        $this->assertFalse($probador->es_soportada('ANTHROPIC_API_KEY'));
    }

    /**
     * Una clave aceptada: GET a /models con Bearer, nada en el body, y un solo pedido.
     *
     * @return void
     */
    public function test_la_clave_de_deepseek_se_prueba_con_get_models_y_bearer(): void
    {
        $resultado = (new ProbadorDeClaves())->probar('DEEPSEEK_API_KEY', self::CLAVE . " \t");

        $this->assertSame(ProbadorDeClaves::VALIDA, $resultado['estado']);
        $this->assertSame(200, $resultado['http']);

        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET'
                && $request->url() === self::URL_MODELOS
                && $request->header('Authorization') === ['Bearer ' . self::CLAVE]
                && ! $request->hasHeader('x-api-key')
                && ! $request->hasHeader('anthropic-version');
        });
        Http::assertSentCount(1);
        $this->assertStringNotContainsString('0123456789ABCDEF', json_encode($resultado));
    }

    /**
     * 401/403 rechazada; red caída, timeout, 429 y 5xx no concluyentes. La clave no vuelve en el mensaje.
     *
     * @return void
     */
    public function test_los_estados_de_la_prueba_de_deepseek(): void
    {
        $probador = new ProbadorDeClaves();

        foreach ([401, 403] as $codigo) {
            $this->responder($codigo, ['error' => ['message' => 'Authentication Fails'], 'echo' => self::CLAVE]);
            $resultado = $probador->probar('DEEPSEEK_API_KEY', self::CLAVE);
            $this->assertSame(ProbadorDeClaves::RECHAZADA, $resultado['estado'], "HTTP {$codigo}");
            $this->assertSame($codigo, $resultado['http']);
            $this->assertStringNotContainsString('0123456789ABCDEF', json_encode($resultado));
        }

        foreach ([429, 500, 503] as $codigo) {
            $this->responder($codigo, []);
            $this->assertSame(ProbadorDeClaves::NO_CONCLUYENTE, $probador->probar('DEEPSEEK_API_KEY', self::CLAVE)['estado'], "HTTP {$codigo}");
        }

        $this->deepseek = function () {
            throw new ConnectionException('cURL error 28: Operation timed out Authorization: Bearer ' . self::CLAVE);
        };
        $resultado = $probador->probar('DEEPSEEK_API_KEY', self::CLAVE);
        $this->assertSame(ProbadorDeClaves::NO_CONCLUYENTE, $resultado['estado']);
        $this->assertNull($resultado['http']);
        $this->assertStringNotContainsString('0123456789ABCDEF', json_encode($resultado));
    }

    /**
     * Sin valor no se prueba; y `ANTHROPIC_API_KEY` no se prueba contra nadie: no soportada y cero pedidos.
     *
     * @return void
     */
    public function test_anthropic_no_se_prueba_y_no_sale_ningun_pedido(): void
    {
        $probador = new ProbadorDeClaves();

        $this->assertSame(ProbadorDeClaves::SIN_VALOR, $probador->probar('DEEPSEEK_API_KEY', '  ')['estado']);
        $this->assertSame(ProbadorDeClaves::SIN_VALOR, $probador->probar('DEEPSEEK_API_KEY', null)['estado']);

        $resultado = $probador->probar('ANTHROPIC_API_KEY', 'sk-ant-test-0123456789ABCDEF');
        $this->assertSame(ProbadorDeClaves::NO_SOPORTADA, $resultado['estado']);

        try {
            $frenados = HttpFactorySinSalida::frenados();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        Http::assertNothingSent();
        $this->assertSame([], $frenados);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Los endpoints que lo usan
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * POST env-template/probar-clave prueba la clave GUARDADA en la plantilla contra DeepSeek.
     *
     * @return void
     */
    public function test_el_boton_probar_de_la_plantilla_prueba_deepseek(): void
    {
        $admin = $this->crear_admin('probar-deepseek@test.local');
        $this->crear_plantilla('DEEPSEEK_API_KEY', self::CLAVE);

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/env-template/probar-clave', ['key' => 'DEEPSEEK_API_KEY', 'scope' => 'empresa']);

        $response->assertStatus(200);
        $this->assertSame('valida', $response->json('estado'));
        $this->assertStringNotContainsString('0123456789ABCDEF', $response->getContent());

        Http::assertSent(function (Request $request) {
            return $request->url() === self::URL_MODELOS && $request->header('Authorization') === ['Bearer ' . self::CLAVE];
        });

        /* ANTHROPIC_API_KEY ya no tiene prueba. */
        $this->crear_plantilla('ANTHROPIC_API_KEY', 'sk-ant-test-0123456789ABCDEF');
        $otra = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/env-template/probar-clave', ['key' => 'ANTHROPIC_API_KEY', 'scope' => 'empresa']);
        $this->assertSame('no_soportada', $otra->json('estado'));
        Http::assertSentCount(1);
    }

    /**
     * La vista previa de env-bulk con `plantilla` prueba `DEEPSEEK_API_KEY` y, si el proveedor la rechaza, no crea lote.
     *
     * @return void
     */
    public function test_la_vista_previa_de_env_bulk_prueba_deepseek(): void
    {
        $admin  = $this->crear_admin('bulk-deepseek@test.local');
        $client = $this->crear_cliente("DEEPSEEK_API_KEY=sk-ds-test-VIEJA-clave-0000\n");
        $this->crear_plantilla('DEEPSEEK_API_KEY', self::CLAVE);

        $preview = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/env-bulk/preview', [
            'alcance'   => 'seleccion',
            'clients'   => [$client->id],
            'plantilla' => ['keys' => ['DEEPSEEK_API_KEY']],
        ]);

        $preview->assertStatus(200);
        $this->assertSame('valida', $preview->json('verificaciones.DEEPSEEK_API_KEY.estado'));
        $this->assertStringNotContainsString('0123456789ABCDEF', $preview->getContent());
        Http::assertSentCount(1);

        /* Rechazada por el proveedor: 422 y ninguna escritura. */
        $this->responder(401, ['error' => ['message' => 'Authentication Fails']]);
        $rechazada = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/env-bulk/preview', [
            'alcance'   => 'seleccion',
            'clients'   => [$client->id],
            'plantilla' => ['keys' => ['DEEPSEEK_API_KEY']],
        ]);
        $rechazada->assertStatus(422);
        $this->assertSame('rechazada', $rechazada->json('verificaciones.DEEPSEEK_API_KEY.estado'));
        $this->assertSame([], $this->ssh_fake->escrituras);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // La plantilla .env de los clientes
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * La plantilla base siembra `DEEPSEEK_API_KEY` (sin valor, común, en el grupo de IA) y ya no `ANTHROPIC_API_KEY`.
     *
     * @return void
     */
    public function test_la_plantilla_siembra_deepseek_y_no_anthropic(): void
    {
        $claves = array_column(EnvTemplateSeeder::rows(), 'key');

        $this->assertContains('DEEPSEEK_API_KEY', $claves);
        $this->assertNotContains('ANTHROPIC_API_KEY', $claves);

        $fila = null;
        foreach (EnvTemplateSeeder::rows() as $candidata) {
            if ($candidata['key'] === 'DEEPSEEK_API_KEY') {
                $fila = $candidata;
            }
        }
        $this->assertNull($fila['value'], 'El valor lo carga Lucas desde el panel: el seeder no lleva secretos.');
        $this->assertTrue($fila['is_common']);

        (new EnvTemplateSeeder())->run();

        $this->assertSame(1, EnvTemplate::where('scope', 'empresa')->where('key', 'DEEPSEEK_API_KEY')->count());
        $this->assertSame(0, EnvTemplate::where('scope', 'empresa')->where('key', 'ANTHROPIC_API_KEY')->count());
    }

    /**
     * El seeder standalone de producción: agrega `DEEPSEEK_API_KEY` si falta, no pisa un valor ya cargado, no
     * duplica al correr dos veces y NO borra la fila vieja de Anthropic (borrar secretos es otra tarea, con OK).
     *
     * @return void
     */
    public function test_el_seeder_standalone_es_idempotente_y_no_borra_lo_viejo(): void
    {
        $this->crear_plantilla('ANTHROPIC_API_KEY', 'sk-ant-vieja-0123456789ABCDEF');

        (new EnvTemplateDeepSeekSeeder())->run();
        (new EnvTemplateDeepSeekSeeder())->run();

        $filas = EnvTemplate::where('scope', 'empresa')->where('key', 'DEEPSEEK_API_KEY')->get();
        $this->assertCount(1, $filas, 'Idempotente: una sola fila aunque corra dos veces.');
        $this->assertNull($filas->first()->value);
        $this->assertSame(1, EnvTemplate::where('scope', 'empresa')->where('key', 'ANTHROPIC_API_KEY')->count(), 'No se borra la fila de Anthropic.');

        /* Con la clave ya cargada desde el panel, volver a correr el seeder NO la pisa. */
        $filas->first()->update(['value' => self::CLAVE]);
        (new EnvTemplateDeepSeekSeeder())->run();

        $this->assertSame(self::CLAVE, EnvTemplate::where('scope', 'empresa')->where('key', 'DEEPSEEK_API_KEY')->first()->value);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ayudas
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Hace que el DeepSeek simulado conteste con ese código y ese cuerpo.
     *
     * @param int                  $codigo Código HTTP.
     * @param array<string, mixed> $cuerpo Cuerpo JSON.
     *
     * @return void
     */
    private function responder(int $codigo, array $cuerpo): void
    {
        $this->deepseek = function () use ($codigo, $cuerpo) {
            return Http::response($cuerpo, $codigo);
        };
    }

    /**
     * Crea una variable de la plantilla por el modelo.
     *
     * @param string $key   Nombre de la variable.
     * @param string $value Valor en claro.
     *
     * @return EnvTemplate
     */
    private function crear_plantilla(string $key, string $value): EnvTemplate
    {
        return EnvTemplate::create([
            'key' => $key, 'value' => $value, 'group' => 'ia', 'scope' => 'empresa',
            'is_common' => false, 'is_manual_on_create' => false, 'sort_order' => 1,
        ]);
    }

    /**
     * Crea un cliente con su API activa y le carga un `.env` en el servicio SSH falso.
     *
     * @param string $contenido_env Contenido del `.env`.
     *
     * @return Client
     */
    private function crear_cliente(string $contenido_env): Client
    {
        $sufijo = Str::random(8);

        $client                  = new Client();
        $client->name            = 'Cliente deepseek ' . $sufijo;
        $client->slug            = 'deepseek-' . $sufijo;
        $client->api_url         = 'https://api-' . $sufijo . '.comerciocity.com';
        $client->api_key         = Str::random(20);
        $client->inbound_api_key = Str::random(20);
        $client->save();

        $api               = new ClientApi();
        $api->client_id    = $client->id;
        $api->url          = 'https://api-' . $sufijo . '.comerciocity.com';
        $api->path         = $sufijo . '/api';
        $api->hosting_type = 'shared_hosting';
        $api->save();

        $client->active_client_api_id = $api->id;
        $client->save();

        $this->ssh_fake->envs[$api->id] = $contenido_env;

        return $client->fresh('active_client_api');
    }

    /**
     * Crea un admin para autenticar las requests.
     *
     * @param string $email Email.
     *
     * @return Admin
     */
    private function crear_admin(string $email): Admin
    {
        $admin           = new Admin();
        $admin->name     = 'Admin de prueba';
        $admin->email    = $email;
        $admin->password = bcrypt('secret');
        $admin->save();

        return $admin;
    }
}
