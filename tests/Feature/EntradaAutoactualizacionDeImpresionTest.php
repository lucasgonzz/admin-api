<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientApi;
use App\Models\ClientVersionUpgrade;
use App\Models\Version;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class EntradaAutoactualizacionDeImpresionTest extends TestCase
{
    use DatabaseTransactions;

    /** @var string Versión del sistema que corre en los frentes sintéticos. */
    private const VERSION = '9.237.1';

    /** @var string Ruta que consulta empresa para recuperar un cierre confirmado. */
    private const PATH = '/api/inbound/print-agent/upgrade';

    /** Desactiva trabajos externos mientras se crean actualizaciones de prueba. */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /** Un despliegue corre o quedó pendiente de configurar, aunque coincida la versión. */
    public function test_solo_ofrece_un_upgrade_cerrado_y_configurado_en_el_frente_activo(): void
    {
        // Un comercio con dos frentes, como una instalación principal y su frente anterior.
        [$client, $active, $old] = $this->client_with_fronts('shared_hosting');
        $upgrade = $this->upgrade($client, $active, ['deployment_status' => 'running', 'status' => 'pendiente']);

        $this->query($client, $active)->assertOk()->assertExactJson(['upgrade_id' => null]);

        $upgrade->update(['deployment_status' => 'completed', 'status' => 'terminada', 'default_version_sync_status' => 'manual_required']);
        $this->query($client, $active)->assertOk()->assertExactJson(['upgrade_id' => null]);

        $upgrade->update(['default_version_sync_status' => 'success', 'sistema_configurado_at' => now()]);
        $this->query($client, $old)->assertOk()->assertExactJson(['upgrade_id' => null]);
        $this->query($client, $active, '9.237.0')->assertOk()->assertExactJson(['upgrade_id' => null]);
        $this->query($client, $active)->assertOk()->assertExactJson(['upgrade_id' => $upgrade->uuid]);

        // Un pendiente que nunca arrancó no invalida el último cierre comprobable.
        $this->upgrade($client, $old, ['deployment_started_at' => null, 'deployment_status' => null, 'status' => 'pendiente']);
        $this->query($client, $active)->assertOk()->assertExactJson(['upgrade_id' => $upgrade->uuid]);

        // Si arrancó y falló, no resucita la señal de un cierre anterior aunque siga la versión.
        $last_attempt = $this->upgrade($client, $old, ['deployment_status' => 'paused_post_tasks', 'status' => 'pendiente']);
        $this->query($client, $active)->assertOk()->assertExactJson(['upgrade_id' => null]);

        $last_attempt->update(['deployment_status' => 'failed']);
        $this->query($client, $active)->assertOk()->assertExactJson(['upgrade_id' => null]);
    }

    /** Las credenciales de un comercio no leen la actualización de otro. */
    public function test_identifica_al_negocio_solo_por_su_credencial_entrante(): void
    {
        // Los dos negocios tienen la misma versión, pero cada uno tiene sus frentes y su clave.
        [$first, $first_api] = $this->client_with_fronts();
        [$second, $second_api] = $this->client_with_fronts();
        $first_upgrade = $this->upgrade($first, $first_api);
        $second_upgrade = $this->upgrade($second, $second_api);

        $this->getJson(self::PATH)->assertStatus(401);
        $this->query($first, $second_api)->assertOk()->assertExactJson(['upgrade_id' => null]);
        $this->query($first, $first_api)->assertOk()->assertExactJson(['upgrade_id' => $first_upgrade->uuid]);
        $this->query($second, $second_api)->assertOk()->assertExactJson(['upgrade_id' => $second_upgrade->uuid]);
    }

    /** Obtiene dos frentes separados para un comercio con clave de sincronización propia. */
    private function client_with_fronts(string $hosting_type = 'vps'): array
    {
        // La misma versión se reutiliza en todas las instancias de una prueba.
        $version = Version::firstOrCreate(['version' => self::VERSION], [
            'title' => 'Versión prueba de impresión', 'status' => 'published', 'published_at' => now(),
        ]);

        // El slug diferencia las URLs y las credenciales de este cliente sintético.
        $slug = 'impresion-' . Str::lower(Str::random(10));
        $client = Client::create([
            'name' => 'Prueba impresión', 'company_name' => 'Empresa prueba', 'slug' => $slug,
            'api_url' => 'https://api-' . $slug . '.comerciocity.com', 'is_active' => true,
            'inbound_api_key' => Str::random(40), 'current_version_id' => $version->id,
        ]);

        // El frente activo y el anterior se mantienen equipados por separado.
        $active = ClientApi::create([
            'client_id' => $client->id, 'hosting_type' => $hosting_type,
            'url' => $client->api_url, 'path' => $slug . '/api',
        ]);
        $old = ClientApi::create([
            'client_id' => $client->id, 'hosting_type' => $hosting_type,
            'url' => 'https://api-anterior-' . $slug . '.comerciocity.com', 'path' => $slug . '/anterior',
        ]);
        $client->update(['active_client_api_id' => $active->id]);

        return [$client, $active, $old];
    }

    /** Registra un upgrade admisible por defecto y permite simular etapas previas. */
    private function upgrade(Client $client, ClientApi $api, array $overrides = []): ClientVersionUpgrade
    {
        return ClientVersionUpgrade::create($overrides + [
            'client_id' => $client->id, 'from_version_id' => $client->current_version_id,
            'to_version_id' => $client->current_version_id, 'target_client_api_id' => $api->id,
            'deployment_started_at' => now(),
            'status' => 'terminada', 'deployment_status' => 'completed',
            'default_version_sync_status' => 'success', 'sistema_configurado_at' => now(), 'finished_at' => now(),
        ]);
    }

    /** Simula la consulta que hace ERP con su propia clave de sincronización. */
    private function query(Client $client, ClientApi $api, string $version = self::VERSION)
    {
        return $this->getJson(self::PATH . '?' . http_build_query(['front_id' => $api->id, 'version' => $version]), [
            'X-Admin-Api-Key' => $client->inbound_api_key,
        ]);
    }
}
