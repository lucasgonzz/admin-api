<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientApi;
use App\Services\ClientAdminSyncClaveService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fakes\EnvSshServiceFake;
use Tests\TestCase;

class ProvisionDeIdentidadDeImpresionTest extends TestCase
{
    use DatabaseTransactions;

    /** @var string URL pública canónica del Admin sintético, incluido el prefijo de shared. */
    private const ADMIN = 'https://api-admin.comerciocity.test/public';

    /** Copia la URL y clave faltantes, fija el frente y mantiene la exigencia anterior. */
    public function test_completa_el_env_hasta_en_un_frente_en_el_lugar(): void
    {
        [$client, $front, $env] = $this->scenario('ADMIN_SYNC_REQUIRE_API_KEY=false' . "\n");
        $service = new ClientAdminSyncClaveService($env);
        Http::fake();

        $service->provision_print_upgrade_front($client, $front);

        // La credencial se guarda antes de copiarse al .env y nunca queda sólo en el servidor remoto.
        $saved_key = $client->fresh()->inbound_api_key;
        $this->assertSame(40, strlen($saved_key));
        $this->assertSame([
            'ADMIN_SYNC_REQUIRE_API_KEY' => 'false',
            'ADMIN_API_URL' => self::ADMIN,
            'ADMIN_API_OUTBOUND_KEY' => $saved_key,
            'ADMIN_API_CLIENT_FRONT_ID' => (string) $front->id,
        ], $env->read_env_for($front));
        $this->assertSame([$front->id . ' backup', $front->id . ' escribir'], $env->operaciones);

        $service->provision_print_upgrade_front($client, $front);

        $this->assertCount(2, $env->operaciones, 'Un reintento con la misma configuración no reescribe el .env.');
        Http::assertNothingSent();
    }

    /** Reusa la credencial existente de Admin para un frente nuevo y preserva valores locales no vacíos. */
    public function test_reusa_la_clave_persistida_y_respeta_una_clave_distinta_cargada(): void
    {
        [$client, $front, $env] = $this->scenario('ADMIN_API_URL=' . self::ADMIN . "\nADMIN_API_OUTBOUND_KEY=otra-clave\n");
        $client->update(['inbound_api_key' => 'clave-persistida']);
        $service = new ClientAdminSyncClaveService($env);

        $service->provision_print_upgrade_front($client, $front);

        $this->assertSame('otra-clave', $env->read_env_for($front)['ADMIN_API_OUTBOUND_KEY']);
        $this->assertSame('clave-persistida', $client->fresh()->inbound_api_key);

        // Simula que el destino nuevo trae un marcador equivocado y todavía no tiene clave.
        $env->envs[$front->id] = "ADMIN_API_CLIENT_FRONT_ID=9\nADMIN_API_OUTBOUND_KEY=\n";
        $service->provision_print_upgrade_front($client, $front);

        $this->assertSame((string) $front->id, $env->read_env_for($front)['ADMIN_API_CLIENT_FRONT_ID']);
        $this->assertSame('clave-persistida', $env->read_env_for($front)['ADMIN_API_OUTBOUND_KEY']);
    }

    /** La preparación automática no envía una credencial a un Admin por HTTP o ajeno. */
    public function test_preserva_una_url_no_canonica_sin_agregarle_credenciales(): void
    {
        $raw = "ADMIN_API_URL=http://desconocido.test\nADMIN_API_OUTBOUND_KEY=\n";
        [$client, $front, $env] = $this->scenario($raw);

        (new ClientAdminSyncClaveService($env))->provision_print_upgrade_front($client, $front);

        $this->assertSame($raw, $env->envs[$front->id]);
        $this->assertSame([], $env->operaciones);
        $this->assertNull($client->fresh()->inbound_api_key);
    }

    /** Comprueba que el paso ordinario se enganchó antes del sync legado y las migraciones. */
    public function test_el_pre_cierre_aprovisiona_el_frente_en_la_etapa_de_env(): void
    {
        // El pipeline completo abriría SSH. El transporte se prueba arriba con el fake existente.
        $source = file_get_contents(app_path('Services/DeploymentService.php'));
        $start = strpos($source, "case 'sync_env_keys':");
        $end = strpos($source, "case 'sync_pusher_template':", $start);
        $env_step = substr($source, $start, $end - $start);

        $this->assertMatchesRegularExpression('/provision_print_agent_upgrade_front\(\);[\s\S]*step_sync_env_keys\(\);/', $env_step);
    }

    /** Arma un comercio que actualiza sobre su mismo frente y usa un .env en memoria. */
    private function scenario(string $raw_env): array
    {
        // Los registros son exclusivos de la prueba y se revierten con la transacción.
        config(['services.admin_api.public_url' => self::ADMIN]);
        $slug = 'prueba-impresion-' . Str::lower(Str::random(8));
        $client = Client::create(['name' => $slug, 'company_name' => $slug, 'slug' => $slug, 'is_active' => true]);
        $front = ClientApi::create([
            'client_id' => $client->id, 'hosting_type' => 'vps', 'url' => 'https://' . $slug . '.test',
            'path' => $slug . '/api', 'vps_path' => $slug,
        ]);
        $client->update(['active_client_api_id' => $front->id]);

        // El fake conserva la verificación y el formateo sin abrir una conexión real.
        $env = new EnvSshServiceFake();
        $env->envs[$front->id] = $raw_env;

        return [$client, $front, $env];
    }
}
