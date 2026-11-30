<?php

namespace Tests\Feature\Prueba;

use App\Models\Admin;
use App\Models\Client;
use App\Models\Lead;
use App\Models\TrialInstance;
use App\Services\AdminSoloLeadsPolicy;
use App\Services\Prueba\PruebaCicloService;

/**
 * Misión ficha-lead-prueba: la ficha del lead en el tablero de pipelines muestra y edita los días y la fecha de fin de la
 * prueba, y guarda el link del sistema que el lead tiene instalado (`leads.installed_system_url`).
 *
 * Fixture: reloj 2026-11-03 15:00 ART, alta de prueba con 7 días, instancia `prueba-01`.
 */
class FichaDelLeadEnPruebaTest extends BaseDePruebaGratuita
{
    const MENSAJE_RANGO = 'La fecha de fin tiene que estar entre el 04/11/2026 y el 03/11/2027.';

    const MENSAJE_ESQUEMA = 'El link tiene que ser una dirección web completa que empiece con http:// o https://.';

    /**
     * Arma una prueba lista como `DiasDePruebaTest::prueba_lista()` (alta por la landing + instancia asignada).
     *
     * @return array{0: TrialInstance, 1: Lead, 2: Client}
     */
    private function prueba_lista(): array
    {
        $instancia = $this->crear_instancia_libre('prueba-01', 900100);
        $uuid      = $this->postear_alta()->json('uuid');
        $lead      = $this->lead_del_alta($uuid);
        $client    = Client::find($lead->promoted_client_id);
        $instancia->refresh();
        $instancia->update(['estado' => TrialInstance::ESTADO_ASIGNADA, 'etapa' => 'lista', 'progreso' => 100]);

        return [$instancia->fresh(), $lead, $client];
    }

    /**
     * Crea un lead suelto (sin cliente) en el estado indicado.
     *
     * @param string $status Estado del pipeline del lead.
     *
     * @return Lead
     */
    private function lead_suelto(string $status): Lead
    {
        return Lead::create(['contact_name' => 'Lead suelto', 'phone' => '549351' . random_int(1000000, 9999999), 'status' => $status]);
    }

    /**
     * Crea el admin del perfil «Sólo Leads» (Juan).
     *
     * @return Admin
     */
    private function crear_juan(): Admin
    {
        return Admin::create(['name' => 'Juan', 'email' => 'juan-ficha-' . uniqid() . '@test.local', 'password' => bcrypt('secret'), 'solo_leads' => true]);
    }

    /** CA1 */
    public function test_el_get_trae_las_fechas_en_dias_de_argentina(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/lead/' . $lead->id . '/prueba')
            ->assertStatus(200)
            ->assertJson([
                'en_prueba'            => true,
                'inicio_el'            => '2026-11-03',
                'vence_el'             => '2026-11-10',
                'vence_el_minimo'      => '2026-11-04',
                'vence_el_maximo'      => '2027-11-03',
                'haciendo_prueba'      => true,
                'installed_system_url' => null,
                'trial_days'           => 7,
                'url'                  => 'https://prueba-test.comerciocity.com',
            ])
            ->assertJsonPath('instancia.nombre', 'prueba-01');
    }

    /** CA2 */
    public function test_la_fecha_de_fin_recalcula_los_dias_y_avisa_al_erp(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/admin/lead/' . $lead->id . '/prueba', ['vence_el' => '2026-11-20'])
            ->assertStatus(200)
            ->assertJson([
                'trial_days'     => 17,
                'vence_el'       => '2026-11-20',
                'trial_ends_at'  => '2026-11-20T15:00:00-03:00',
                'dias_restantes' => 17,
            ]);

        $this->assertSame(17, (int) $client->fresh()->trial_days);
        $this->assertSame(17, (int) Lead::find($lead->id)->trial_days);
        $this->assertCount(1, $this->pedidos_al_erp_con('admin-sync/prueba/vencimiento'));
    }

    /** CA3 */
    public function test_los_bordes_de_la_fecha_y_el_mensaje_claro(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();
        $ruta = '/api/admin/lead/' . $lead->id . '/prueba';

        $this->actingAs($this->admin, 'sanctum')->putJson($ruta, ['vence_el' => '2027-11-03'])
            ->assertStatus(200)->assertJson(['trial_days' => 365]);
        $this->assertSame(365, (int) $client->fresh()->trial_days);

        /* `refresh()` antes: el modelo quedó viejo (7) y Eloquent no escribe lo que cree que no cambió. */
        $client->refresh()->update(['trial_days' => 7]);
        $antes = count($this->pedidos_al_erp_con('admin-sync/prueba/vencimiento'));

        foreach (['2026-11-03', '2027-11-04'] as $fuera) {
            $this->actingAs($this->admin, 'sanctum')->putJson($ruta, ['vence_el' => $fuera])
                ->assertStatus(422)
                ->assertJsonPath('errors.vence_el.0', self::MENSAJE_RANGO)
                ->assertJsonPath('message', self::MENSAJE_RANGO);
        }
        $this->assertSame(7, (int) $client->fresh()->trial_days, 'Una fecha fuera de rango no cambia nada.');
        $this->assertCount($antes, $this->pedidos_al_erp_con('admin-sync/prueba/vencimiento'), 'Ni avisa al ERP.');

        /* El mensaje de trial_days no cambia. */
        $this->actingAs($this->admin, 'sanctum')->putJson($ruta, ['trial_days' => 0])
            ->assertStatus(422)->assertJsonPath('errors.trial_days.0', 'Los días de prueba van de 1 a 365.');
    }

    /** CA4 */
    public function test_cargar_el_link_del_sistema_lo_guarda_y_lo_devuelven_las_dos_rutas(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();
        $antes = count($this->pedidos_al_erp);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/lead/' . $lead->id . '/prueba/link', ['installed_system_url' => '  https://ferreteria-raul.com.ar/  '])
            ->assertStatus(200)->assertJson(['installed_system_url' => 'https://ferreteria-raul.com.ar/']);

        $this->assertSame('https://ferreteria-raul.com.ar/', Lead::find($lead->id)->installed_system_url);

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/lead/' . $lead->id . '/prueba')
            ->assertStatus(200)->assertJson(['installed_system_url' => 'https://ferreteria-raul.com.ar/', 'trial_days' => 7, 'url' => 'https://prueba-test.comerciocity.com']);
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/client/' . $client->id . '/prueba')
            ->assertStatus(200)->assertJson(['installed_system_url' => 'https://ferreteria-raul.com.ar/', 'url' => 'https://prueba-test.comerciocity.com']);

        $this->assertSame(7, (int) $client->fresh()->trial_days);
        $this->assertCount($antes, $this->pedidos_al_erp, 'Cargar el link no le avisa al ERP.');
    }

    /** CA5 */
    public function test_un_link_invalido_da_422_y_no_guarda(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();
        $ruta = '/api/admin/lead/' . $lead->id . '/prueba/link';

        foreach (['ferreteria.com', 'ftp://x.com', 'javascript:alert(1)', 'https://'] as $malo) {
            $this->actingAs($this->admin, 'sanctum')->putJson($ruta, ['installed_system_url' => $malo])
                ->assertStatus(422)->assertJsonPath('errors.installed_system_url.0', self::MENSAJE_ESQUEMA);
        }

        $this->actingAs($this->admin, 'sanctum')->putJson($ruta, ['installed_system_url' => 'https://' . str_repeat('a', 250) . '.com'])
            ->assertStatus(422)->assertJsonPath('errors.installed_system_url.0', 'El link puede tener hasta 255 caracteres.');

        $this->assertNull(Lead::find($lead->id)->installed_system_url);
    }

    /** CA6 */
    public function test_quitar_el_link(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();
        $ruta = '/api/admin/lead/' . $lead->id . '/prueba/link';

        foreach ([null, '', '   '] as $vacio) {
            $this->actingAs($this->admin, 'sanctum')->putJson($ruta, ['installed_system_url' => 'https://mi-sistema.com'])->assertStatus(200);
            $this->assertSame('https://mi-sistema.com', Lead::find($lead->id)->installed_system_url);

            $this->actingAs($this->admin, 'sanctum')->putJson($ruta, ['installed_system_url' => $vacio])
                ->assertStatus(200)->assertJson(['installed_system_url' => null]);
            $this->assertNull(Lead::find($lead->id)->installed_system_url);
        }
    }

    /** CA7 */
    public function test_el_link_solo_si_esta_haciendo_la_prueba(): void
    {
        /* (a) Lead contactado sin cliente: no está haciendo la prueba. */
        $contactado = $this->lead_suelto('contactado');
        $this->actingAs($this->admin, 'sanctum')->putJson('/api/admin/lead/' . $contactado->id . '/prueba/link', ['installed_system_url' => 'https://mi-sistema.com'])
            ->assertStatus(422)->assertJsonPath('errors.installed_system_url.0', 'El lead no está haciendo la prueba: no se le puede cargar el link del sistema.');
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/lead/' . $contactado->id . '/prueba')
            ->assertStatus(200)->assertJson(['haciendo_prueba' => false, 'en_prueba' => false]);

        /* (b) Lead en prueba_activa sin cliente: sí. */
        $activo = $this->lead_suelto('prueba_activa');
        $this->actingAs($this->admin, 'sanctum')->putJson('/api/admin/lead/' . $activo->id . '/prueba/link', ['installed_system_url' => 'https://mi-sistema.com'])
            ->assertStatus(200);
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/lead/' . $activo->id . '/prueba')
            ->assertStatus(200)->assertJson(['en_prueba' => false, 'haciendo_prueba' => true, 'installed_system_url' => 'https://mi-sistema.com']);

        /* (c) y (d) El cliente de la prueba: vencida sigue haciendo la prueba, contratado (activo) no. */
        [$instancia, $lead, $client] = $this->prueba_lista();
        $ruta = '/api/admin/lead/' . $lead->id . '/prueba';

        $client->update(['estado' => PruebaCicloService::CLIENTE_PRUEBA_VENCIDA]);
        $this->actingAs($this->admin, 'sanctum')->getJson($ruta)->assertJson(['haciendo_prueba' => true]);

        $client->update(['estado' => 'activo']);
        $this->actingAs($this->admin, 'sanctum')->getJson($ruta)->assertJson(['haciendo_prueba' => false]);

        /* (e) Lead inexistente. */
        $this->actingAs($this->admin, 'sanctum')->putJson('/api/admin/lead/99999999/prueba/link', ['installed_system_url' => 'https://mi-sistema.com'])
            ->assertStatus(404)->assertJson(['message' => 'Lead inexistente.']);
    }

    /** CA8 */
    public function test_el_perfil_solo_leads_ve_y_carga_el_link_pero_no_cambia_la_fecha(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();
        $juan = $this->crear_juan();
        $antes = count($this->pedidos_al_erp);

        $ver = $this->actingAs($juan, 'sanctum')->getJson('/api/admin/lead/' . $lead->id . '/prueba');
        $ver->assertStatus(200)->assertJson(['vence_el' => '2026-11-10', 'trial_days' => 7, 'installed_system_url' => null]);
        $this->assertArrayNotHasKey('instancia', $ver->json(), 'El filtro de Sólo Leads saca la instancia.');

        $this->actingAs($juan, 'sanctum')->putJson('/api/admin/lead/' . $lead->id . '/prueba/link', ['installed_system_url' => 'https://ferreteria.com.ar'])
            ->assertStatus(200);
        $this->assertSame('https://ferreteria.com.ar', Lead::find($lead->id)->installed_system_url);

        $this->actingAs($juan, 'sanctum')->putJson('/api/admin/lead/' . $lead->id . '/prueba', ['vence_el' => '2026-11-20'])
            ->assertStatus(403)->assertJson(['code' => 'solo_leads']);
        $this->assertSame(7, (int) $client->fresh()->trial_days);
        $this->assertCount($antes, $this->pedidos_al_erp, 'Sin pedidos al ERP.');

        $this->actingAs($juan, 'sanctum')->getJson('/api/admin/client/' . $client->id . '/prueba')->assertStatus(403);

        $this->assertCount(23, AdminSoloLeadsPolicy::RUTAS_PERMITIDAS);
        $this->assertSame(['GET api/admin/lead/{leadId}/prueba', 'PUT api/admin/lead/{leadId}/prueba/link'], AdminSoloLeadsPolicy::RUTAS_DE_PRUEBA);
    }
}
