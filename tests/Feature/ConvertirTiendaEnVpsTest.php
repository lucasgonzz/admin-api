<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientEcommerce;
use App\Models\ClientEcommerceInstallation;
use App\Models\EcommerceVersion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Una tienda cargada como de hosting compartido que se MUDA al VPS (misión `tiendas-vps-aviso-config`, ronda 2).
 *
 * Sin una puerta para marcarla, la tienda migrada queda en el carril `admin`: el pipeline la "actualizaría" en el
 * hosting viejo. `POST claude/ecommerce/stores/{id}/vps-ficha` con `hosting_type=vps` la convierte.
 */
class ConvertirTiendaEnVpsTest extends TestCase
{
    use DatabaseTransactions;

    const CLAVE = 'clave-de-prueba-claude-convertir-vps';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.claude_task_ingest.key' => self::CLAVE]);
        Queue::fake();
    }

    public function test_convierte_una_tienda_shared_y_la_pasa_al_carril(): void
    {
        $version = $this->version('1.6.7');
        list($cliente, $tienda) = $this->tienda_shared($version);

        $this->vincular($tienda, $cliente, ['hosting_type' => 'vps', 'dry_run' => true])->assertStatus(200);
        $this->assertSame('admin', $tienda->fresh()->carril(), 'El simulacro escribió.');

        $this->vincular($tienda, $cliente, ['hosting_type' => 'vps', 'dry_run' => false])->assertStatus(200);

        $tienda = $tienda->fresh();
        $this->assertSame('tienda_vps', $tienda->carril());
        $this->assertSame('vps', $tienda->ecommerce_setup_data['hosting_type']);
        $this->assertSame('conservada', $tienda->ecommerce_setup_data['otra']);
        $this->assertSame('mitienda', $tienda->ecommerce_setup_data['vps']['ficha']);
        $this->assertSame((int) $version->id, (int) $tienda->ecommerce_version_id);
    }

    public function test_sin_pedirlo_una_tienda_shared_sigue_rechazada(): void
    {
        list($cliente, $tienda) = $this->tienda_shared($this->version('1.6.7'));

        $this->vincular($tienda, $cliente, ['dry_run' => false])->assertStatus(422);
        $this->vincular($tienda, $cliente, ['hosting_type' => 'shared', 'dry_run' => false])->assertStatus(422);

        $this->assertSame('admin', $tienda->fresh()->carril());
    }

    public function test_no_convierte_con_una_corrida_del_pipeline_abierta(): void
    {
        list($cliente, $tienda) = $this->tienda_shared($this->version('1.6.7'));
        ClientEcommerceInstallation::create([
            'client_ecommerce_id' => $tienda->id,
            'mode'                => 'update',
            'status'              => 'instalando',
        ]);

        $this->vincular($tienda, $cliente, ['hosting_type' => 'vps', 'dry_run' => false])->assertStatus(409);

        $this->assertSame('admin', $tienda->fresh()->carril());
    }

    public function test_al_convertir_saca_public_de_la_api(): void
    {
        list($cliente, $tienda) = $this->tienda_shared($this->version('1.6.7'));
        $tienda->api_url = 'https://api.' . $tienda->domain . '/public';
        $tienda->save();

        $this->vincular($tienda, $cliente, ['hosting_type' => 'vps', 'dry_run' => false])->assertStatus(200);

        $this->assertSame('https://api.' . $tienda->domain, $tienda->fresh()->api_url);
    }

    private function vincular(ClientEcommerce $tienda, Client $cliente, array $extra)
    {
        return $this->postJson('/api/claude/ecommerce/stores/' . $tienda->id . '/vps-ficha', array_merge([
            'confirm_client_name' => $cliente->name,
            'ficha'               => 'mitienda',
        ], $extra), ['X-Claude-Task-Key' => self::CLAVE, 'Accept' => 'application/json']);
    }

    private function version(string $codigo): EcommerceVersion
    {
        $version = EcommerceVersion::query()->firstOrNew(['version' => $codigo]);
        $version->status       = EcommerceVersion::STATUS_PUBLISHED;
        $version->published_at = now();
        $version->save();

        return $version;
    }

    /** @return array{0: Client, 1: ClientEcommerce} */
    private function tienda_shared(EcommerceVersion $version): array
    {
        $client                  = new Client();
        $client->name            = 'Mudanza ' . Str::random(6);
        $client->company_name    = 'Empresa Mudanza';
        $client->slug            = 'mudanza-' . Str::random(8);
        $client->api_url         = 'https://ejemplo.test';
        $client->api_key         = 'clave-api';
        $client->inbound_api_key = 'clave-inbound';
        $client->user_id         = random_int(600000000, 699999999);
        $client->is_active       = true;
        $client->save();

        $tienda                       = new ClientEcommerce();
        $tienda->client_id            = $client->id;
        $tienda->domain               = 'mudanza-' . $client->id . '.com.ar';
        $tienda->spa_url              = 'https://' . $tienda->domain;
        $tienda->api_url              = 'https://api.' . $tienda->domain;
        $tienda->status               = 'active';
        $tienda->ecommerce_setup_data = ['otra' => 'conservada'];
        $tienda->ecommerce_version_id = $version->id;
        $tienda->save();

        return [$client, $tienda];
    }
}
