<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminSetting;
use App\Models\AiPlan;
use App\Models\Client;
use App\Models\ClientAiTokenUsage;
use App\Models\ClientSerperUsage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\AsistenteWhatsapp\BaseDelCanal;

/**
 * Misión serper-cobro-por-negocio (9/12/2026), lado admin-api: cada consulta de Serper se cobra
 * dentro del paquete de IA del negocio (CA10 a CA14 del PLAN).
 *
 * Regla única de "consulta cobrada" (la misma que aplica empresa-api):
 *   SUM(CASE WHEN ok = 1 THEN COALESCE(credits, 1) ELSE 0 END)
 * - error del proveedor (ok = 0): no se cobra.
 * - credits = 0 (resolución de links): 0.
 * - ok = 1 sin créditos informados: 1 (techo, nunca gratis).
 *
 * Fixture común: hoy = 15/12/2026 12:00 (Argentina). El negocio A tiene en el mes 8 eventos ok con
 * 1 crédito, 1 ok sin créditos, 1 ok con 2 créditos, 3 fallidos y 1 resolución de links (0
 * créditos) = 11 consultas cobradas. Afuera del cálculo del mes: 2 eventos de noviembre del mismo
 * negocio. El negocio B suma 2 consultas del mes (por eso el global da 13).
 */
class SerperCobradoEnElConsumoDeIaTest extends BaseDelCanal
{
    /**
     * Fija la fecha de la prueba y limpia los eventos de Serper que hubiera en la base (la
     * transacción del test los recupera al terminar).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'America/Argentina/Buenos_Aires'));

        ClientSerperUsage::query()->delete();
        AdminSetting::where('key', 'serper_usd_por_consulta')->delete();
        AdminSetting::where('key', 'implementation_serper_api_key_default')->delete();
    }

    /**
     * Devuelve el reloj a la normalidad para no contaminar a las pruebas que siguen.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Admin logueado por Sanctum: las rutas viven bajo auth:sanctum.
     *
     * @return Admin
     */
    private function admin_logueado(): Admin
    {
        $admin           = new Admin();
        $admin->name     = 'Admin de Serper';
        $admin->email    = 'serper-' . Str::random(8) . '@test.local';
        $admin->password = bcrypt('secret');
        $admin->save();

        Sanctum::actingAs($admin);

        return $admin;
    }

    /**
     * Inserta un evento de Serper tal como lo deja la ingesta: ocurrido en UTC.
     *
     * @param Client     $client    Negocio dueño del evento.
     * @param string     $utc       Fecha y hora UTC (Y-m-d H:i:s).
     * @param bool       $ok        Si Serper respondió bien.
     * @param float|null $credits   Créditos informados (null si no los informó).
     * @param string     $proceso   Proceso que hizo la consulta.
     *
     * @return void
     */
    private function evento(Client $client, string $utc, bool $ok, $credits, string $proceso = 'descripcion_articulo'): void
    {
        DB::table('client_serper_usages')->insert([
            'client_id'   => $client->id,
            'event_uuid'  => (string) Str::uuid(),
            'occurred_at' => $utc,
            'process'     => $proceso,
            'endpoint'    => 'search',
            'ok'          => $ok ? 1 : 0,
            'credits'     => $credits,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    /**
     * Siembra el fixture del PLAN: 11 consultas cobradas para el negocio A en diciembre, 2 del mes
     * anterior que quedan afuera y 2 del negocio B.
     *
     * @param Client $a Negocio A.
     * @param Client $b Negocio B.
     *
     * @return void
     */
    private function sembrar_fixture(Client $a, Client $b): void
    {
        for ($i = 0; $i < 8; $i++) {
            // Mezcla de procesos: el cobro no depende de quién hizo la consulta.
            $this->evento($a, '2026-12-10 15:00:00', true, 1, $i % 2 === 0 ? 'descripcion_articulo' : 'imagenes');
        }
        $this->evento($a, '2026-12-11 15:00:00', true, null);
        $this->evento($a, '2026-12-11 16:00:00', true, 2);

        // Fallidas: Serper no las cobra (se les pone créditos a propósito para probar que no cuentan).
        $this->evento($a, '2026-12-12 15:00:00', false, null);
        $this->evento($a, '2026-12-12 15:01:00', false, 1);
        $this->evento($a, '2026-12-12 15:02:00', false, 1);

        // Resolución de links: gratis (0 créditos).
        $this->evento($a, '2026-12-12 17:00:00', true, 0, 'serper_link_resolver');

        // Noviembre: fuera del mes y fuera del rango del resumen.
        $this->evento($a, '2026-11-20 15:00:00', true, 1);
        $this->evento($a, '2026-11-20 15:05:00', true, 1);

        // Otro negocio, mismo mes.
        $this->evento($b, '2026-12-10 15:00:00', true, 1);
        $this->evento($b, '2026-12-10 15:01:00', true, 1);
    }

    /**
     * Deja una fila de consumo de tokens del mes: 1 millón de entrada de Sonnet 5 = US$ 2,00.
     *
     * @param Client $client Negocio.
     *
     * @return void
     */
    private function sembrar_tokens_por_dos_dolares(Client $client): void
    {
        $fila                              = new ClientAiTokenUsage();
        $fila->client_id                   = $client->id;
        $fila->fecha                       = '2026-12-02';
        $fila->proceso                     = 'chat_mensaje';
        $fila->proveedor                   = 'anthropic';
        $fila->modelo                      = 'claude-sonnet-5';
        $fila->llamadas                    = 1;
        $fila->input_tokens                = 1000000;
        $fila->output_tokens               = 0;
        $fila->cache_creation_input_tokens = 0;
        $fila->cache_read_input_tokens     = 0;
        $fila->save();
    }

    /**
     * El cuerpo del único PUT del plan que salió en esta prueba.
     *
     * @return array<string, mixed>
     */
    private function cuerpo_del_put(): array
    {
        $puts = Http::recorded(function ($request) {
            return $request->method() === 'PUT' && Str::contains($request->url(), 'admin-sync/plan-ia');
        });

        $this->assertCount(1, $puts);

        return $puts->values()->first()[0]->data();
    }

    /**
     * CA10: sin nada cargado el precio es el de config (US$ 1 cada 1.000); se guarda, se lee y null
     * vuelve al defecto.
     *
     * @return void
     */
    public function test_el_precio_por_consulta_se_lee_y_se_guarda(): void
    {
        $this->admin_logueado();

        $inicial = $this->getJson('/api/admin/settings/serper-precio');
        $inicial->assertStatus(200);
        $this->assertEqualsWithDelta(0.001, $inicial->json('usd_por_consulta'), 0.0000001);
        $this->assertEqualsWithDelta(0.001, $inicial->json('por_defecto'), 0.0000001);
        $this->assertTrue($inicial->json('es_por_defecto'));

        $guardado = $this->putJson('/api/admin/settings/serper-precio', ['usd_por_consulta' => 0.0008]);
        $guardado->assertStatus(200);
        $this->assertEqualsWithDelta(0.0008, $guardado->json('usd_por_consulta'), 0.0000001);

        $leido = $this->getJson('/api/admin/settings/serper-precio');
        $this->assertEqualsWithDelta(0.0008, $leido->json('usd_por_consulta'), 0.0000001);
        $this->assertEqualsWithDelta(0.001, $leido->json('por_defecto'), 0.0000001);
        $this->assertFalse($leido->json('es_por_defecto'));

        $this->putJson('/api/admin/settings/serper-precio', ['usd_por_consulta' => null])->assertStatus(200);

        $vuelto = $this->getJson('/api/admin/settings/serper-precio');
        $this->assertEqualsWithDelta(0.001, $vuelto->json('usd_por_consulta'), 0.0000001);
        $this->assertTrue($vuelto->json('es_por_defecto'));
    }

    /**
     * CA10: un precio fuera de rango o no numérico da 422 y no cambia nada.
     *
     * @return void
     */
    public function test_precio_invalido_422(): void
    {
        $this->admin_logueado();

        $this->putJson('/api/admin/settings/serper-precio', ['usd_por_consulta' => 0.0008])->assertStatus(200);

        foreach ([-1, 2, 'x'] as $invalido) {
            $this->putJson('/api/admin/settings/serper-precio', ['usd_por_consulta' => $invalido])->assertStatus(422);
        }

        $this->assertEqualsWithDelta(0.0008, $this->getJson('/api/admin/settings/serper-precio')->json('usd_por_consulta'), 0.0000001);
    }

    /**
     * CA10: sin sesión no se lee ni se escribe el precio.
     *
     * @return void
     */
    public function test_sin_login_401(): void
    {
        $this->getJson('/api/admin/settings/serper-precio')->assertStatus(401);
        $this->putJson('/api/admin/settings/serper-precio', ['usd_por_consulta' => 0.5])->assertStatus(401);
    }

    /**
     * CA11: el PUT del plan lleva el precio (float) y la clave de Configuración, con y sin paquete.
     * Sin precio cargado viaja el defecto 0.001.
     *
     * @return void
     */
    public function test_el_push_lleva_precio_y_clave_con_y_sin_paquete(): void
    {
        $this->admin_logueado();

        $clave = Str::random(40);
        AdminSetting::set('implementation_serper_api_key_default', $clave);

        // Sin precio cargado: viaja el defecto.
        $this->fakear_http(['*admin-sync/plan-ia*' => Http::response(['ok' => true], 200)]);
        $client = $this->crear_cliente('+5493411110001');
        $plan   = AiPlan::create([
            'nombre' => 'Con Serper', 'precio_usd' => 6.41, 'tope_tokens_mensual' => 1000000,
            'tope_gasto_usd_mensual' => 10, 'tope_interacciones_diarias' => 100, 'activo' => true, 'orden' => 1,
        ]);

        $this->postJson('/api/admin/client/' . $client->id . '/ai-plan', ['ai_plan_id' => $plan->id])->assertStatus(200);
        $cuerpo = $this->cuerpo_del_put();
        $this->assertEqualsWithDelta(0.001, $cuerpo['serper_usd_por_consulta'], 0.0000001);

        // Con precio cargado, con paquete.
        $this->putJson('/api/admin/settings/serper-precio', ['usd_por_consulta' => 0.0008])->assertStatus(200);
        $this->fakear_http(['*admin-sync/plan-ia*' => Http::response(['ok' => true], 200)]);

        $this->postJson('/api/admin/client/' . $client->id . '/ai-plan', ['ai_plan_id' => $plan->id])->assertStatus(200);
        $cuerpo = $this->cuerpo_del_put();

        // Las seis claves de siempre siguen.
        foreach (['nombre', 'tope_tokens_mensual', 'tope_interacciones_diarias', 'tope_busquedas_web_diarias', 'tope_gasto_usd_mensual', 'precios_ia'] as $existente) {
            $this->assertArrayHasKey($existente, $cuerpo);
        }
        $this->assertSame('Con Serper', $cuerpo['nombre']);
        $this->assertIsFloat($cuerpo['serper_usd_por_consulta']);
        $this->assertEqualsWithDelta(0.0008, $cuerpo['serper_usd_por_consulta'], 0.0000001);
        $this->assertSame($clave, $cuerpo['serper_api_key_comerciocity']);

        // Desasignar: las dos claves nuevas viajan igual.
        $this->fakear_http(['*admin-sync/plan-ia*' => Http::response(['ok' => true], 200)]);

        $this->postJson('/api/admin/client/' . $client->id . '/ai-plan', ['ai_plan_id' => null])->assertStatus(200);
        $cuerpo = $this->cuerpo_del_put();

        $this->assertNull($cuerpo['nombre']);
        $this->assertEqualsWithDelta(0.0008, $cuerpo['serper_usd_por_consulta'], 0.0000001);
        $this->assertSame($clave, $cuerpo['serper_api_key_comerciocity']);
    }

    /**
     * CA11: con la clave vacía en el admin viaja null (no una cadena vacía), con y sin paquete.
     *
     * @return void
     */
    public function test_clave_vacia_viaja_null(): void
    {
        $this->admin_logueado();

        $client = $this->crear_cliente('+5493411110002');
        $plan   = AiPlan::create([
            'nombre' => 'Sin clave', 'precio_usd' => 6.41, 'tope_tokens_mensual' => 1000000,
            'tope_interacciones_diarias' => 100, 'activo' => true, 'orden' => 1,
        ]);

        $this->fakear_http(['*admin-sync/plan-ia*' => Http::response(['ok' => true], 200)]);
        $this->postJson('/api/admin/client/' . $client->id . '/ai-plan', ['ai_plan_id' => $plan->id])->assertStatus(200);
        $cuerpo = $this->cuerpo_del_put();
        $this->assertArrayHasKey('serper_api_key_comerciocity', $cuerpo);
        $this->assertNull($cuerpo['serper_api_key_comerciocity']);

        $this->fakear_http(['*admin-sync/plan-ia*' => Http::response(['ok' => true], 200)]);
        $this->postJson('/api/admin/client/' . $client->id . '/ai-plan', ['ai_plan_id' => null])->assertStatus(200);
        $cuerpo = $this->cuerpo_del_put();
        $this->assertArrayHasKey('serper_api_key_comerciocity', $cuerpo);
        $this->assertNull($cuerpo['serper_api_key_comerciocity']);
    }

    /**
     * CA12: la solapa Tokens suma las consultas cobradas del mes al gasto: 11 consultas a 0,001 más
     * US$ 2,00 de tokens = 2,011.
     *
     * @return void
     */
    public function test_la_solapa_tokens_suma_serper_al_gasto_del_mes(): void
    {
        $this->admin_logueado();

        $a = $this->crear_cliente('+5493411110003');
        $b = $this->crear_cliente('+5493411110004');
        $this->sembrar_fixture($a, $b);
        $this->sembrar_tokens_por_dos_dolares($a);

        $response = $this->getJson('/api/admin/client/' . $a->id . '/tokens');
        $response->assertStatus(200);

        $this->assertEquals(11, $response->json('gasto_del_mes.serper.consultas'));
        $this->assertEqualsWithDelta(0.011, $response->json('gasto_del_mes.serper.costo_usd'), 0.000001);
        $this->assertEqualsWithDelta(0.001, $response->json('gasto_del_mes.serper.usd_por_consulta'), 0.0000001);
        $this->assertEqualsWithDelta(2.00, $response->json('gasto_del_mes.costo_tokens_usd'), 0.000001);
        $this->assertEqualsWithDelta(2.011, $response->json('gasto_del_mes.costo_usd'), 0.000001);
        $this->assertSame('2026-12-01', $response->json('gasto_del_mes.desde'));
    }

    /**
     * CA12: un negocio sin consumo da costo 0.0 (no null) y cero consultas.
     *
     * @return void
     */
    public function test_sin_consumo_da_cero(): void
    {
        $this->admin_logueado();

        $client = $this->crear_cliente('+5493411110005');

        $response = $this->getJson('/api/admin/client/' . $client->id . '/tokens');
        $response->assertStatus(200);

        $this->assertNotNull($response->json('gasto_del_mes.costo_usd'));
        $this->assertEqualsWithDelta(0.0, $response->json('gasto_del_mes.costo_usd'), 0.000001);
        // Que el bloque exista (no alcanza con que null "valga" cero).
        $this->assertNotNull($response->json('gasto_del_mes.serper'));
        $this->assertSame(0, (int) $response->json('gasto_del_mes.serper.consultas'));
        $this->assertNotNull($response->json('gasto_del_mes.serper.consultas'));
        $this->assertEqualsWithDelta(0.0, $response->json('gasto_del_mes.serper.costo_usd'), 0.000001);
        $this->assertNotNull($response->json('gasto_del_mes.serper.costo_usd'));
    }

    /**
     * CA13: el resumen global de tokens trae el bloque serper (13 consultas, A primero con 11) y
     * deja los totales de tokens iguales.
     *
     * @return void
     */
    public function test_el_resumen_global_trae_serper_por_cliente(): void
    {
        $this->admin_logueado();

        $a = $this->crear_cliente('+5493411110006');
        $b = $this->crear_cliente('+5493411110007');

        $this->sembrar_tokens_por_dos_dolares($a);
        $sin_serper = $this->getJson('/api/admin/tokens/resumen?desde=2026-12-01&hasta=2026-12-15');
        $sin_serper->assertStatus(200);

        $this->sembrar_fixture($a, $b);
        $response = $this->getJson('/api/admin/tokens/resumen?desde=2026-12-01&hasta=2026-12-15');
        $response->assertStatus(200);

        $this->assertEquals(13, $response->json('serper.consultas'));
        $this->assertEquals(16, $response->json('serper.intentos'));
        $this->assertEqualsWithDelta(0.013, $response->json('serper.costo_usd'), 0.000001);
        $this->assertEqualsWithDelta(0.001, $response->json('serper.usd_por_consulta'), 0.0000001);

        $primero = $response->json('serper.por_cliente.0');
        $this->assertSame((int) $a->id, (int) $primero['client_id']);
        $this->assertEquals(11, $primero['consultas']);
        $this->assertEqualsWithDelta(0.011, $primero['costo_usd'], 0.000001);
        $this->assertArrayHasKey('nombre', $primero);
        $this->assertCount(2, $response->json('serper.por_cliente'));

        // Los totales de tokens no se mueven por haber eventos de Serper.
        $this->assertEquals($sin_serper->json('totales'), $response->json('totales'));
    }

    /**
     * CA14: el resumen de Serper trae consultas cobradas y plata, por fila y arriba.
     *
     * @return void
     */
    public function test_el_resumen_de_serper_trae_el_costo(): void
    {
        $this->admin_logueado();

        $a = $this->crear_cliente('+5493411110008');
        $b = $this->crear_cliente('+5493411110009');
        $this->sembrar_fixture($a, $b);

        $response = $this->getJson('/api/admin/serper/resumen?desde=2026-12-01&hasta=2026-12-15');
        $response->assertStatus(200);

        $this->assertEquals(13, $response->json('totales.billed'));
        $this->assertEqualsWithDelta(0.013, $response->json('cost_usd'), 0.000001);
        $this->assertEqualsWithDelta(0.001, $response->json('usd_por_consulta'), 0.0000001);

        $fila_a = null;
        foreach ($response->json('por_cliente') as $fila) {
            if ((int) $fila['client_id'] === (int) $a->id) {
                $fila_a = $fila;
            }
        }
        $this->assertNotNull($fila_a);
        $this->assertEquals(11, $fila_a['billed']);
        $this->assertEqualsWithDelta(0.011, $fila_a['cost_usd'], 0.000001);

        // Un negocio sin telemetría no se presenta como costo cero.
        $nuevo = $this->crear_cliente('+5493411110010');
        $this->getJson('/api/admin/client/' . $nuevo->id . '/serper')->assertStatus(200)->assertJsonPath('cost_usd', null);
    }

    /**
     * CA14: con el filtro "fallidas" las consultas cobradas son cero y el costo 0.0.
     *
     * @return void
     */
    public function test_fallidas_no_cuestan(): void
    {
        $this->admin_logueado();

        $a = $this->crear_cliente('+5493411110011');
        $b = $this->crear_cliente('+5493411110012');
        $this->sembrar_fixture($a, $b);

        $response = $this->getJson('/api/admin/serper/resumen?desde=2026-12-01&hasta=2026-12-15&result=failed');
        $response->assertStatus(200);

        $this->assertEquals(3, $response->json('totales.failed'));
        $this->assertEquals(0, $response->json('totales.billed'));
        $this->assertNotNull($response->json('cost_usd'));
        $this->assertEqualsWithDelta(0.0, $response->json('cost_usd'), 0.000001);
    }

    /**
     * Un precio guardado fuera de rango por un camino lateral (edición directa de admin_settings,
     * propuesta de cambiar_setting) no viaja: empresa lo rechazaría con 422 y se perdería el plan
     * entero. Se usa el precio por defecto, en la lectura y en el push.
     *
     * @return void
     */
    public function test_un_precio_guardado_fuera_de_rango_cae_al_defecto(): void
    {
        $this->admin_logueado();

        foreach (['5', '-1', 'abc'] as $guardado) {
            AdminSetting::set('serper_usd_por_consulta', $guardado);

            $leido = $this->getJson('/api/admin/settings/serper-precio');
            $leido->assertStatus(200);
            $this->assertEqualsWithDelta(0.001, $leido->json('usd_por_consulta'), 0.0000001);
            $this->assertTrue($leido->json('es_por_defecto'));

            $this->fakear_http(['*admin-sync/plan-ia*' => Http::response(['ok' => true], 200)]);
            $client = $this->crear_cliente('+54934111' . random_int(10000, 99999));
            $this->postJson('/api/admin/client/' . $client->id . '/ai-plan', ['ai_plan_id' => null])->assertStatus(200);

            $this->assertEqualsWithDelta(0.001, $this->cuerpo_del_put()['serper_usd_por_consulta'], 0.0000001);
        }
    }
}
