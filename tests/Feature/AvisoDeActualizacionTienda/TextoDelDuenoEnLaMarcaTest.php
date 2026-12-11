<?php

namespace Tests\Feature\AvisoDeActualizacionTienda;

use App\Models\ClientUpgradeMark;
use App\Models\EcommerceVersion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\PanelAgent\AgentePanelTestHelpers;
use Tests\TestCase;

/**
 * CA13: la API del texto para el dueño en las marcas de tienda (alta, PATCH y listado), con token de agente.
 */
class TextoDelDuenoEnLaMarcaTest extends TestCase
{
    use DatabaseTransactions;
    use AgentePanelTestHelpers;

    /** Ruta base del recurso en el panel. */
    private $ruta = '/api/admin/client-upgrade-marks';

    /** Texto válido para el dueño. */
    private $texto = [
        'owner_notice_title' => 'Carrito vacío después de comprar',
        'owner_notice_body'  => 'Cuando un cliente termina un pedido, el carrito queda vacío.',
    ];

    /**
     * @return array{0: int, 1: string} Id del cliente y token de un agente.
     */
    private function cliente_y_token(): array
    {
        $cliente = $this->crear_cliente(null, ['company_name' => 'Tienda con marcas']);

        return [(int) $cliente->id, $this->token_de($this->crear_agente())];
    }

    /**
     * @param string               $token
     * @param int                  $client_id
     * @param array<string, mixed> $extra
     *
     * @return int Id de la marca creada.
     */
    private function alta(string $token, int $client_id, array $extra = []): int
    {
        return (int) $this->pedir_como($token, 'POST', $this->ruta, $extra + [
            'client_id' => $client_id, 'title' => 'Carrito de la tienda', 'target' => 'tienda', 'kind' => 'bug',
        ])->assertStatus(201)->json('mark.id');
    }

    public function test_alta_y_patch_con_token_de_agente(): void
    {
        list($client_id, $token) = $this->cliente_y_token();

        $con_texto = $this->alta($token, $client_id, $this->texto);
        $this->assertSame($this->texto['owner_notice_body'], ClientUpgradeMark::findOrFail($con_texto)->owner_notice_body);

        $sin_texto = $this->alta($token, $client_id);
        $this->pedir_como($token, 'PATCH', $this->ruta . '/' . $sin_texto, $this->texto)->assertOk()
            ->assertJsonPath('mark.owner_notice_title', $this->texto['owner_notice_title'])
            ->assertJsonPath('mark.owner_notice_body', $this->texto['owner_notice_body'])
            ->assertJsonPath('mark.owner_notice_id', null);

        $this->pedir_como($token, 'PATCH', $this->ruta . '/' . $sin_texto,
            ['owner_notice_title' => null, 'owner_notice_body' => null])->assertOk()
            ->assertJsonPath('mark.owner_notice_title', null)
            ->assertJsonPath('mark.owner_notice_body', null);
    }

    public function test_validaciones_del_patch(): void
    {
        list($client_id, $token) = $this->cliente_y_token();
        $marca = $this->alta($token, $client_id);
        $url = $this->ruta . '/' . $marca;

        foreach ([
            'título corto' => ['owner_notice_title' => 'ab'] + $this->texto,
            'título largo' => ['owner_notice_title' => str_repeat('a', 121)] + $this->texto,
            'cuerpo largo' => ['owner_notice_body' => str_repeat('a', 601)] + $this->texto,
            'sólo el título' => ['owner_notice_title' => 'Un título', 'owner_notice_body' => null],
            'sólo el cuerpo' => ['owner_notice_title' => null, 'owner_notice_body' => 'Un cuerpo'],
            'falta una clave' => ['owner_notice_title' => 'Un título'],
            'vacío' => [],
            'título interno' => ['title' => 'Otro'] + $this->texto,
            'commits' => ['commits' => ['tienda-api' => str_repeat('a', 40)]] + $this->texto,
        ] as $caso => $cuerpo) {
            $respuesta = $this->pedir_como($token, 'PATCH', $url, $cuerpo);
            $this->assertSame(422, $respuesta->status(), 'Tenía que ser 422: ' . $caso);
        }
        $this->assertSame('Carrito de la tienda', ClientUpgradeMark::findOrFail($marca)->title);
        $this->assertNull(ClientUpgradeMark::findOrFail($marca)->owner_notice_title);

        $de_sistema = $this->alta($token, $client_id, ['target' => 'sistema']);
        $this->pedir_como($token, 'PATCH', $this->ruta . '/' . $de_sistema, $this->texto)->assertStatus(422);
        $this->pedir_como($token, 'POST', $this->ruta, $this->texto + ['client_id' => $client_id,
            'title' => 'De sistema con texto', 'target' => 'sistema'])->assertStatus(422);
        $this->pedir_como($token, 'POST', $this->ruta, ['client_id' => $client_id, 'title' => 'Sólo título',
            'target' => 'tienda', 'owner_notice_title' => 'Un título'])->assertStatus(422);

        DB::table('client_upgrade_marks')->where('id', $marca)->update(['owner_notice_id' => 999999]);
        $this->pedir_como($token, 'PATCH', $url, $this->texto)->assertStatus(422);

        DB::table('client_upgrade_marks')->where('id', $marca)->update(['owner_notice_id' => null, 'resolved_at' => now(),
            'resolved_reason' => 'manual']);
        $this->pedir_como($token, 'PATCH', $url, $this->texto)->assertStatus(422);
    }

    public function test_listado_expone_texto_y_version_de_tienda(): void
    {
        list($client_id, $token) = $this->cliente_y_token();
        $marca = $this->alta($token, $client_id, $this->texto);
        $version = EcommerceVersion::create(['version' => '91.2.3', 'title' => 'v', 'status' => 'published',
            'published_at' => now()]);
        DB::table('client_upgrade_marks')->where('id', $marca)->update(['resolved_at' => now(),
            'resolved_reason' => 'instalada', 'resolved_ecommerce_version_id' => $version->id]);

        $this->pedir_como($token, 'GET', $this->ruta, ['estado' => 'resueltas', 'client_id' => $client_id])->assertOk()
            ->assertJsonPath('clients.0.marks.0.owner_notice_title', $this->texto['owner_notice_title'])
            ->assertJsonPath('clients.0.marks.0.owner_notice_body', $this->texto['owner_notice_body'])
            ->assertJsonPath('clients.0.marks.0.owner_notice_id', null)
            ->assertJsonPath('clients.0.marks.0.resolved_version', '91.2.3');
    }
}
