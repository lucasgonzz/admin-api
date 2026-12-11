<?php

namespace Tests\Feature\Cuestionario;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\PanelAgent\AgentePanelTestHelpers;
use Tests\TestCase;

/**
 * Quién puede leer el listado de cuestionarios del diagnóstico web (misión diagnosticos-admin, criterio CA9 del PLAN §6;
 * `GET api/admin/cuestionarios`).
 *
 * Reglas (decisión D2): todo Admin autenticado y el token de agente (en sólo lectura, auditado) lo leen; sin autenticar es 401; el perfil
 * «Sólo Leads» recibe 403 con `code: solo_leads` (el listado expone a no-leads y las cifras de la campaña).
 *
 * Es una clase aparte de `ListadoDeCuestionariosTest` porque ésa extiende `BaseDelCuestionario`, que ya autentica con `Sanctum::actingAs`,
 * y el caso del token de agente necesita pedir sin esa sesión.
 *
 * 🔴 Hoy están EN ROJO: la ruta no existe (404 en lugar de 200/401/403).
 */
class AccesoAlListadoDeCuestionariosTest extends TestCase
{
    use DatabaseTransactions;
    use AgentePanelTestHelpers;

    /**
     * Crea un admin humano con o sin el perfil «Sólo Leads».
     *
     * @param bool $solo_leads Si tiene el perfil.
     *
     * @return Admin
     */
    private function admin_con_perfil(bool $solo_leads): Admin
    {
        return Admin::create([
            'name'       => 'Admin de prueba',
            'email'      => 'acceso-' . strtolower(Str::random(10)) . '@test.local',
            'password'   => bcrypt('secret'),
            'solo_leads' => $solo_leads,
        ]);
    }

    /**
     * Sin autenticar el listado es un 401.
     *
     * @return void
     */
    public function test_sin_autenticar_401(): void
    {
        $this->getJson('/api/admin/cuestionarios')->assertStatus(401);
    }

    /**
     * El perfil «Sólo Leads» recibe 403 con el código `solo_leads`.
     *
     * @return void
     */
    public function test_perfil_solo_leads_403(): void
    {
        Auth::forgetGuards();
        Sanctum::actingAs($this->admin_con_perfil(true));

        $respuesta = $this->getJson('/api/admin/cuestionarios');

        $respuesta->assertStatus(403);
        $this->assertSame('solo_leads', $respuesta->json('code'));
    }

    /**
     * Un admin humano lo lee: 200 con la lista, el paginado y el resumen.
     *
     * @return void
     */
    public function test_admin_humano_200(): void
    {
        Auth::forgetGuards();
        Sanctum::actingAs($this->admin_con_perfil(false));

        $respuesta = $this->getJson('/api/admin/cuestionarios');

        $respuesta->assertStatus(200);
        $this->assertIsArray($respuesta->json('cuestionarios'));
        $this->assertArrayHasKey('resumen', $respuesta->json());
        $this->assertArrayHasKey('total', $respuesta->json());
    }

    /**
     * El token de un agente (Claude Code / OpenClaw por el MCP) lo lee, y el catálogo de operaciones lo clasifica como lectura.
     *
     * @return void
     */
    public function test_token_de_agente_lee_y_el_catalogo_dice_lectura(): void
    {
        $token = $this->token_de($this->crear_agente());

        $respuesta = $this->pedir_como($token, 'GET', '/api/admin/cuestionarios');
        $respuesta->assertStatus(200);
        $this->assertIsArray($respuesta->json('cuestionarios'));

        $catalogo = $this->pedir_como($token, 'GET', '/api/admin/agente/operaciones', ['buscar' => 'cuestionarios']);
        $catalogo->assertStatus(200);

        $encontrada = null;
        foreach ((array) $catalogo->json('operaciones') as $operacion) {
            if ($operacion['metodo'] === 'GET' && $operacion['ruta'] === 'cuestionarios') {
                $encontrada = $operacion;
            }
        }
        $this->assertNotNull($encontrada, 'El catálogo del agente tiene que listar GET cuestionarios.');
        $this->assertSame('lectura', $encontrada['categoria']);
    }
}
