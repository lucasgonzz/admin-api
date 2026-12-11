<?php

namespace Tests\Feature;

use App\Jobs\EnviarAvisoDeActualizacionDeTiendaJob;
use App\Jobs\RunEcommerceInstallationJob;
use App\Models\Client;
use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use App\Models\Demo;
use App\Models\EcommerceVersion;
use App\Services\SupportStoreUpgradeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Las tiendas que viven en el VPS dentro del admin (misión `tiendas-vps-aviso-config`, 11/12/2026).
 *
 * El admin NO despliega una tienda VPS (eso lo hace el carril B del repo de conocimiento): es el
 * registro de la tienda, el árbitro de "hay una corrida en curso" y el que dispara el aviso al
 * dueño. Lo que se protege acá:
 *
 *  1. Que una tienda VPS nazca ya como VPS (nunca existe una fila shared actualizable para ella).
 *  2. Que el listado diga por qué carril se actualiza cada tienda, sin cambiar lo que ya publicaba.
 *  3. Que registrar una corrida VPS no encole ningún pipeline, y que cerrarla actualice la versión
 *     instalada y dispare el aviso UNA sola vez.
 */
class TiendasVpsEnElAdminTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave de ingesta usada en las requests del test. */
    const CLAVE = 'clave-de-prueba-claude-tiendas-vps';

    /**
     * Setea la clave de ingesta (el middleware es fail-closed) y evita que se despache nada de verdad.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.claude_task_ingest.key' => self::CLAVE]);
        Queue::fake();
    }

    /* ==============================================================================================
     | CA1 — alta de una tienda VPS
     |============================================================================================= */

    public function test_alta_vps_en_simulacro_no_escribe(): void
    {
        $this->version('1.6.7');
        $cliente = $this->crear_cliente('Pesca Simulacro');
        $antes   = ClientEcommerce::query()->count();

        $this->postJson('/api/claude/ecommerce/stores', $this->cuerpo_alta_vps($cliente), $this->headers())
            ->assertStatus(200)
            ->assertJsonPath('dry_run', true)
            ->assertJsonPath('se_crearia.status', 'active')
            ->assertJsonPath('se_crearia.ecommerce_setup_data.hosting_type', 'vps')
            ->assertJsonPath('se_crearia.ecommerce_setup_data.vps.ficha', 'pescamayorista');

        $this->assertSame($antes, ClientEcommerce::query()->count(), 'El simulacro escribió una tienda.');
    }

    public function test_alta_vps_nace_activa_con_version_y_ficha(): void
    {
        $version = $this->version('1.6.7');
        $cliente = $this->crear_cliente('Pesca Alta');

        $this->postJson('/api/claude/ecommerce/stores', $this->cuerpo_alta_vps($cliente, ['dry_run' => false]), $this->headers())
            ->assertStatus(201);

        $tienda = ClientEcommerce::query()->where('client_id', $cliente->id)->firstOrFail();
        $this->assertSame('active', $tienda->status);
        $this->assertSame((int) $version->id, (int) $tienda->ecommerce_version_id);

        $datos = $tienda->ecommerce_setup_data;
        $this->assertSame(['hosting_type', 'vps'], array_keys($datos));
        $this->assertSame('vps', $datos['hosting_type']);
        $this->assertSame('pescamayorista', $datos['vps']['ficha']);
        $this->assertSame('claude', $datos['vps']['registrada_por']);
        $this->assertNotEmpty($datos['vps']['registrada_en']);

        $fila = $this->fila_del_listado($cliente);
        $this->assertSame('tienda_vps', $fila['carril']);
        $this->assertSame('pescamayorista', $fila['vps_ficha']);
        $this->assertFalse($fila['puede_actualizarse']);
    }

    /**
     * @dataProvider altas_vps_invalidas
     */
    public function test_alta_vps_invalida_no_escribe(array $cambios): void
    {
        $this->version('1.6.7');
        $this->version('1.6.9', EcommerceVersion::STATUS_DRAFT);
        $cliente = $this->crear_cliente('Alta VPS Mala');

        $cuerpo = $this->cuerpo_alta_vps($cliente, ['dry_run' => false]);
        foreach ($cambios as $clave => $valor) {
            if ($valor === null) {
                unset($cuerpo[$clave]);
            } else {
                $cuerpo[$clave] = $valor;
            }
        }

        $this->postJson('/api/claude/ecommerce/stores', $cuerpo, $this->headers())->assertStatus(422);

        $this->assertSame(0, ClientEcommerce::query()->where('client_id', $cliente->id)->count());
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    public function altas_vps_invalidas(): array
    {
        return [
            'ficha inválida'                  => [['vps_ficha' => 'Pesca_1']],
            'ficha faltante'                  => [['vps_ficha' => null]],
            'versión no publicada'            => [['version_instalada' => '1.6.9']],
            'versión que no existe'           => [['version_instalada' => '7.7.7']],
            'versión faltante'                => [['version_instalada' => null]],
            'hosting shared'                  => [['hosting_type' => 'shared']],
            'ficha sin pedir alta VPS'        => [['hosting_type' => null]],
        ];
    }

    public function test_alta_sin_hosting_type_queda_como_siempre(): void
    {
        $cliente = $this->crear_cliente('Alta Shared');

        $this->postJson('/api/claude/ecommerce/stores', [
            'client_id'           => $cliente->id,
            'confirm_client_name' => $cliente->name,
            'domain'              => 'altashared.com.ar',
            'dry_run'             => false,
        ], $this->headers())->assertStatus(201);

        $tienda = ClientEcommerce::query()->where('client_id', $cliente->id)->firstOrFail();
        $this->assertSame('pending', $tienda->status);
        $this->assertNull($tienda->ecommerce_setup_data);
        $this->assertNull($tienda->ecommerce_version_id);
    }

    /* ==============================================================================================
     | CA2 — vincular la ficha a una tienda VPS que ya existe
     |============================================================================================= */

    public function test_vincular_ficha_conserva_lo_que_habia(): void
    {
        $version = $this->version('1.3.1');
        $cliente = $this->crear_cliente('Unicas Migrada');
        $tienda  = $this->crear_tienda($cliente, ['hosting_type' => 'vps', 'vps' => ['sitio' => 'x']]);

        $this->postJson('/api/claude/ecommerce/stores/' . $tienda->id . '/vps-ficha', [
            'confirm_client_name' => $cliente->name,
            'ficha'               => 'unicas',
            'version_instalada'   => '1.3.1',
            'dry_run'             => false,
        ], $this->headers())->assertStatus(200);

        $tienda = $tienda->fresh();
        $this->assertSame('vps', $tienda->ecommerce_setup_data['hosting_type']);
        $this->assertSame('x', $tienda->ecommerce_setup_data['vps']['sitio']);
        $this->assertSame('unicas', $tienda->ecommerce_setup_data['vps']['ficha']);
        $this->assertSame('claude', $tienda->ecommerce_setup_data['vps']['registrada_por']);
        $this->assertSame((int) $version->id, (int) $tienda->ecommerce_version_id);
    }

    public function test_vincular_ficha_no_pisa_la_version_cargada_y_simula_por_defecto(): void
    {
        $cargada = $this->version('1.3.1');
        $this->version('1.6.13');
        $cliente = $this->crear_cliente('Unicas Con Version');
        $tienda  = $this->crear_tienda($cliente, ['hosting_type' => 'vps'], $cargada);
        $antes   = $tienda->fresh()->getAttributes();

        $cuerpo = [
            'confirm_client_name' => $cliente->name,
            'ficha'               => 'unicas',
            'version_instalada'   => '1.6.13',
        ];
        $ruta = '/api/claude/ecommerce/stores/' . $tienda->id . '/vps-ficha';

        $this->postJson($ruta, $cuerpo, $this->headers())->assertStatus(200)->assertJsonPath('dry_run', true);
        $this->assertSame($antes, $tienda->fresh()->getAttributes(), 'El simulacro escribió.');

        $this->postJson($ruta, $cuerpo + ['dry_run' => false], $this->headers())->assertStatus(200);
        $this->assertSame((int) $cargada->id, (int) $tienda->fresh()->ecommerce_version_id);
    }

    public function test_vincular_ficha_rechaza_shared_prueba_demo_y_nombre_equivocado(): void
    {
        $shared = $this->crear_cliente('Ficha Shared');
        $prueba = $this->crear_cliente('Ficha Prueba');
        $nombre = $this->crear_cliente('Ficha Nombre');

        $casos = [
            'shared' => [$this->crear_tienda($shared), $shared->name],
            'prueba' => [$this->crear_tienda($prueba, ['hosting_type' => 'vps', 'prueba' => true]), $prueba->name],
            'nombre' => [$this->crear_tienda($nombre, ['hosting_type' => 'vps']), 'Otro Nombre'],
        ];

        $demo = Demo::query()->first();
        if ($demo !== null) {
            $de_demo          = new ClientEcommerce();
            $de_demo->demo_id = $demo->id;
            $de_demo->domain  = 'ficha-demo.com.ar';
            $de_demo->status  = 'active';
            $de_demo->ecommerce_setup_data = ['hosting_type' => 'vps'];
            $de_demo->save();
            $casos['demo'] = [$de_demo, 'Cualquiera'];
        }

        foreach ($casos as $caso => $datos) {
            list($tienda, $confirmacion) = $datos;
            $antes = $tienda->fresh()->getAttributes();

            $this->postJson('/api/claude/ecommerce/stores/' . $tienda->id . '/vps-ficha', [
                'confirm_client_name' => $confirmacion,
                'ficha'               => 'unicas',
                'dry_run'             => false,
            ], $this->headers())->assertStatus(422);

            $this->assertSame($antes, $tienda->fresh()->getAttributes(), 'El caso ' . $caso . ' escribió.');
        }
    }

    /* ==============================================================================================
     | CA3 — el carril en el listado
     |============================================================================================= */

    public function test_el_listado_dice_el_carril_de_cada_tienda(): void
    {
        $casos = [
            'admin'         => [null, null],
            'tienda_vps'    => [['hosting_type' => 'vps', 'vps' => ['ficha' => 'masquito']], 'masquito'],
            'prueba'        => [['hosting_type' => 'vps', 'prueba' => true, 'instancia' => 'x'], null],
            'vps_sin_ficha' => [['hosting_type' => 'vps'], null],
        ];

        foreach ($casos as $carril => $datos) {
            $cliente = $this->crear_cliente('Carril ' . $carril);
            $this->crear_tienda($cliente, $datos[0]);

            $fila = $this->fila_del_listado($cliente);

            $this->assertSame($carril, $fila['carril']);
            $this->assertSame($datos[1], $fila['vps_ficha']);
            if ($carril === 'admin') {
                $this->assertNotSame(ClientEcommerce::CLIENTE_VPS_NO_SOPORTADO, $fila['motivo']);
                $this->assertSame($fila['motivo'] === null, $fila['puede_actualizarse']);
            } else {
                $this->assertSame(ClientEcommerce::CLIENTE_VPS_NO_SOPORTADO, $fila['motivo']);
                $this->assertFalse($fila['puede_actualizarse']);
            }
        }
    }

    /* ==============================================================================================
     | CA4 — inicio de una corrida del carril
     |============================================================================================= */

    public function test_iniciar_una_corrida_vps_no_encola_el_pipeline(): void
    {
        list($cliente, $tienda, $desde, $hacia) = $this->tienda_lista();

        $respuesta = $this->postJson('/api/claude/ecommerce/vps-runs', $this->cuerpo_corrida($cliente), $this->headers())
            ->assertStatus(201)
            ->assertJsonPath('ecommerce_version.version', '1.6.13')
            ->assertJsonPath('desde_version.version', '1.6.7');

        $corridas = ClientEcommerceInstallation::query()->where('client_ecommerce_id', $tienda->id)->get();
        $this->assertCount(1, $corridas);
        $corrida = $corridas->first();
        $this->assertSame((int) $corrida->id, $respuesta->json('installation_id'));
        $this->assertSame($corrida->uuid, $respuesta->json('uuid'));
        $this->assertSame('update', $corrida->mode);
        $this->assertSame('instalando', $corrida->status);
        $this->assertSame('tienda_vps', $corrida->created_via);
        $this->assertSame((int) $hacia->id, (int) $corrida->ecommerce_version_id);
        $this->assertNotNull($corrida->started_at);
        $this->assertSame((int) $desde->id, (int) $tienda->fresh()->ecommerce_version_id);

        $log = $corrida->logs()->first();
        $this->assertSame('tienda_vps', $log->step);
        $this->assertStringContainsString('20261211T010000', $log->line);

        Queue::assertNotPushed(RunEcommerceInstallationJob::class);
    }

    /**
     * @dataProvider corridas_rechazadas
     */
    public function test_inicio_rechazado_no_crea_corrida(string $caso, int $codigo): void
    {
        list($cliente, $tienda, $desde, $hacia) = $this->tienda_lista();
        $cuerpo = $this->cuerpo_corrida($cliente);

        switch ($caso) {
            case 'shared':
                $tienda->update(['ecommerce_setup_data' => null]);
                break;
            case 'prueba':
                $tienda->update(['ecommerce_setup_data' => ['hosting_type' => 'vps', 'prueba' => true]]);
                break;
            case 'sin_ficha':
                $tienda->update(['ecommerce_setup_data' => ['hosting_type' => 'vps']]);
                break;
            case 'otra_ficha':
                $cuerpo['ficha'] = 'masquito';
                break;
            case 'sin_publicar':
                $this->version('1.6.14', EcommerceVersion::STATUS_DRAFT);
                $cuerpo['version'] = '1.6.14';
                break;
            case 'ya_en_la_version':
                $tienda->update(['ecommerce_version_id' => $hacia->id]);
                break;
            case 'instalando':
            case 'pendiente':
                ClientEcommerceInstallation::create([
                    'client_ecommerce_id' => $tienda->id,
                    'mode'                => 'update',
                    'status'              => $caso,
                ]);
                break;
            case 'nombre':
                $cuerpo['confirm_client_name'] = 'Otro Nombre';
                break;
            case 'de_mas':
                $cuerpo['force'] = true;
                break;
        }

        $antes = ClientEcommerceInstallation::query()->count();

        $this->postJson('/api/claude/ecommerce/vps-runs', $cuerpo, $this->headers())->assertStatus($codigo);

        $this->assertSame($antes, ClientEcommerceInstallation::query()->count(), 'El caso ' . $caso . ' creó una corrida.');
    }

    /** @return array<string, array<int, mixed>> */
    public function corridas_rechazadas(): array
    {
        return [
            'tienda shared'        => ['shared', 422],
            'tienda de prueba'     => ['prueba', 422],
            'vps sin ficha'        => ['sin_ficha', 422],
            'ficha distinta'       => ['otra_ficha', 422],
            'versión no publicada' => ['sin_publicar', 422],
            'ya en esa versión'    => ['ya_en_la_version', 409],
            'corrida instalando'   => ['instalando', 409],
            'corrida pendiente'    => ['pendiente', 409],
            'nombre equivocado'    => ['nombre', 422],
            'parámetro de más'     => ['de_mas', 422],
        ];
    }

    /* ==============================================================================================
     | CA5 y CA6 — fin de la corrida
     |============================================================================================= */

    public function test_fin_completada_actualiza_la_tienda_y_avisa_una_sola_vez(): void
    {
        list($cliente, $tienda, $desde, $hacia) = $this->tienda_lista();
        $id   = $this->iniciar($cliente);
        $ruta = '/api/claude/ecommerce/vps-runs/' . $id . '/finish';

        $this->postJson($ruta, ['resultado' => 'completada', 'version_servida' => '1.6.12'], $this->headers())
            ->assertStatus(422);
        $this->assertSame('instalando', ClientEcommerceInstallation::find($id)->status);
        $this->assertSame((int) $desde->id, (int) $tienda->fresh()->ecommerce_version_id);
        Queue::assertNotPushed(EnviarAvisoDeActualizacionDeTiendaJob::class);

        $this->postJson($ruta, [
            'resultado'       => 'completada',
            'version_servida' => '1.6.13',
            'resumen'         => 'tres anchos sin errores',
        ], $this->headers())
            ->assertStatus(200)
            ->assertJsonPath('installation_id', $id)
            ->assertJsonPath('status', 'completada')
            ->assertJsonPath('aviso_encolado', true);

        $corrida = ClientEcommerceInstallation::find($id);
        $this->assertSame('completada', $corrida->status);
        $this->assertNotNull($corrida->finished_at);
        $this->assertSame((int) $desde->id, (int) $corrida->from_ecommerce_version_id);
        $this->assertSame((int) $hacia->id, (int) $tienda->fresh()->ecommerce_version_id);

        $this->postJson($ruta, ['resultado' => 'completada', 'version_servida' => '1.6.13'], $this->headers())
            ->assertStatus(409);

        Queue::assertPushed(EnviarAvisoDeActualizacionDeTiendaJob::class, 1);
        Queue::assertPushed(EnviarAvisoDeActualizacionDeTiendaJob::class, function ($job) use ($id) {
            return $job->installation_id() === $id;
        });
    }

    public function test_fin_fallida_no_toca_la_tienda_y_deja_reintentar(): void
    {
        list($cliente, $tienda, $desde) = $this->tienda_lista();
        $id   = $this->iniciar($cliente);
        $ruta = '/api/claude/ecommerce/vps-runs/' . $id . '/finish';

        $this->postJson($ruta, ['resultado' => 'fallida'], $this->headers())->assertStatus(422);

        $this->postJson($ruta, [
            'resultado'      => 'fallida',
            'failure_reason' => 'El corte no se confirmó',
        ], $this->headers())->assertStatus(200)->assertJsonPath('aviso_encolado', false);

        $corrida = ClientEcommerceInstallation::find($id);
        $this->assertSame('fallida', $corrida->status);
        $this->assertSame('El corte no se confirmó', $corrida->failure_reason);
        $this->assertNotNull($corrida->finished_at);
        $this->assertSame((int) $desde->id, (int) $tienda->fresh()->ecommerce_version_id);
        Queue::assertNotPushed(EnviarAvisoDeActualizacionDeTiendaJob::class);

        $this->postJson('/api/claude/ecommerce/vps-runs', $this->cuerpo_corrida($cliente), $this->headers())
            ->assertStatus(201);
    }

    public function test_fin_no_cierra_corridas_de_otro_origen(): void
    {
        list(, $tienda, , $hacia) = $this->tienda_lista();
        $corrida = ClientEcommerceInstallation::create([
            'client_ecommerce_id'  => $tienda->id,
            'mode'                 => 'update',
            'status'               => 'instalando',
            'created_via'          => ClientEcommerceInstallation::CREATED_VIA_CLAUDE,
            'ecommerce_version_id' => $hacia->id,
        ]);

        $this->postJson('/api/claude/ecommerce/vps-runs/' . $corrida->id . '/finish', [
            'resultado'      => 'fallida',
            'failure_reason' => 'no es del carril',
        ], $this->headers())->assertStatus(409);

        $this->assertSame('instalando', $corrida->fresh()->status);
    }

    /* ==============================================================================================
     | CA7 — la comprobación de versión que usa el aviso
     |============================================================================================= */

    public function test_la_tienda_vps_se_comprueba_sin_public(): void
    {
        Http::fake([
            'https://api.t.com.ar/public/api/commerce/*' => Http::response('no', 404),
            'https://api.t.com.ar/api/commerce/*'        => Http::response(['commerce' => ['id' => 1]], 200),
            'https://t.com.ar/version.json'              => Http::response(['version' => '1.6.13'], 200),
            'https://t.com.ar/'                          => Http::response('<div id="app"></div>', 200),
        ]);

        $cliente = $this->crear_cliente('Salud VPS');
        $tienda  = $this->crear_tienda($cliente, ['hosting_type' => 'vps'], null, 't.com.ar');

        $this->assertTrue(app(SupportStoreUpgradeService::class)->store_serves_version($tienda, '1.6.13'));

        $tienda->ecommerce_setup_data = null;
        $tienda->save();
        $this->assertFalse(
            app(SupportStoreUpgradeService::class)->store_serves_version($tienda->fresh(), '1.6.13'),
            'Una tienda shared se sigue comprobando con /public.'
        );
    }

    /* ==============================================================================================
     | CA8 — contrato publicado
     |============================================================================================= */

    public function test_las_rutas_nuevas_estan_en_el_catalogo_y_piden_clave(): void
    {
        $catalogo = (array) config('claude_catalog.endpoints');
        $rutas    = [
            'POST api/claude/ecommerce/stores/{id}/vps-ficha',
            'POST api/claude/ecommerce/vps-runs',
            'POST api/claude/ecommerce/vps-runs/{id}/finish',
        ];

        foreach ($rutas as $ruta) {
            $this->assertArrayHasKey($ruta, $catalogo);
            $this->assertTrue($catalogo[$ruta]['escribe']);
            $this->assertSame('media', $catalogo[$ruta]['peligrosidad']);
            $this->assertNotEmpty($catalogo[$ruta]['frenos']);
            $this->assertNotEmpty($catalogo[$ruta]['parametros']);

            $url = '/' . str_replace('{id}', '1', substr($ruta, strlen('POST ')));
            $this->postJson($url, [])->assertStatus(401);
        }
    }

    /* ==============================================================================================
     | Helpers
     |============================================================================================= */

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'X-Claude-Task-Key' => self::CLAVE,
            'Accept'            => 'application/json',
        ];
    }

    /**
     * Versión de ecommerce con el código y el estado pedidos (la crea si la base no la tiene).
     */
    private function version(string $codigo, string $status = EcommerceVersion::STATUS_PUBLISHED): EcommerceVersion
    {
        $version = EcommerceVersion::query()->firstOrNew(['version' => $codigo]);
        $version->status       = $status;
        $version->published_at = $status === EcommerceVersion::STATUS_PUBLISHED ? now() : null;
        $version->save();

        return $version;
    }

    private function crear_cliente(string $nombre): Client
    {
        $client                  = new Client();
        $client->name            = $nombre;
        $client->company_name    = 'Empresa ' . $nombre;
        $client->slug            = Str::slug($nombre) . '-' . Str::random(8);
        $client->api_url         = 'https://ejemplo.test';
        $client->api_key         = 'clave-api';
        $client->inbound_api_key = 'clave-inbound';
        /* El id de comercio es único entre clientes (UserIdUnicoService): uno distinto por cliente. */
        $client->user_id         = random_int(700000000, 799999999);
        $client->is_active       = true;
        $client->save();

        return $client;
    }

    /**
     * Tienda activa de un cliente, con la metadata y la versión que pida el caso.
     */
    private function crear_tienda(Client $client, ?array $datos = null, ?EcommerceVersion $version = null, ?string $dominio = null): ClientEcommerce
    {
        $dominio = $dominio === null ? 'tienda-' . $client->id . '.com.ar' : $dominio;

        $tienda                       = new ClientEcommerce();
        $tienda->client_id            = $client->id;
        $tienda->domain               = $dominio;
        $tienda->spa_url              = 'https://' . $dominio;
        $tienda->api_url              = 'https://api.' . $dominio;
        $tienda->status               = 'active';
        $tienda->ecommerce_setup_data = $datos;
        $tienda->ecommerce_version_id = $version === null ? null : $version->id;
        $tienda->save();

        return $tienda;
    }

    /**
     * Tienda VPS con ficha en 1.6.7 y la 1.6.13 publicada.
     *
     * @return array{0: Client, 1: ClientEcommerce, 2: EcommerceVersion, 3: EcommerceVersion}
     */
    private function tienda_lista(): array
    {
        $desde   = $this->version('1.6.7');
        $hacia   = $this->version('1.6.13');
        $cliente = $this->crear_cliente('Corrida VPS');
        $tienda  = $this->crear_tienda($cliente, ['hosting_type' => 'vps', 'vps' => ['ficha' => 'pescamayorista']], $desde);

        return [$cliente, $tienda, $desde, $hacia];
    }

    /** @return array<string, mixed> */
    private function cuerpo_alta_vps(Client $cliente, array $extra = []): array
    {
        return array_merge([
            'client_id'           => $cliente->id,
            'confirm_client_name' => $cliente->name,
            'domain'              => Str::slug($cliente->name) . '.com.ar',
            'hosting_type'        => 'vps',
            'vps_ficha'           => 'pescamayorista',
            'version_instalada'   => '1.6.7',
        ], $extra);
    }

    /** @return array<string, mixed> */
    private function cuerpo_corrida(Client $cliente): array
    {
        return [
            'client_id'           => $cliente->id,
            'confirm_client_name' => $cliente->name,
            'version'             => '1.6.13',
            'ficha'               => 'pescamayorista',
            'operacion'           => '20261211T010000',
        ];
    }

    /** Inicia una corrida por el endpoint y devuelve su id. */
    private function iniciar(Client $cliente): int
    {
        return (int) $this->postJson('/api/claude/ecommerce/vps-runs', $this->cuerpo_corrida($cliente), $this->headers())
            ->assertStatus(201)
            ->json('installation_id');
    }

    /** @return array<string, mixed> Fila del cliente en GET claude/ecommerce/stores. */
    private function fila_del_listado(Client $cliente): array
    {
        $filas = $this->getJson('/api/claude/ecommerce/stores?client_id=' . $cliente->id, $this->headers())
            ->assertStatus(200)
            ->json('data');

        $this->assertCount(1, $filas);

        return $filas[0];
    }
}
