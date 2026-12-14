<?php

namespace Tests\Feature\AgentesIa;

use App\Models\AdminSetting;
use App\Models\AiPlan;
use App\Models\Client;
use App\Models\MensualidadPeriodo;
use App\Services\ClientMensualidadIaService;
use Database\Seeders\AiPlanMensualidadesArsSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Cobranzas\BaseDeCobranzas;

/**
 * Misión saldo-mensual-agentes (14/12/2026), plan §2.1 y criterios CA1-CA5: los paquetes de Agentes
 * (Inicial, Pro y Max) se cobran con una mensualidad FIJA en pesos (`ai_plans.precio_ars`) y no pesificando
 * dólares con un tipo de cambio general.
 *
 * Lo que fijan estas pruebas:
 *  1. Con `precio_ars > 0` el cargo es ese importe, con moneda 'ARS' y SIN pedir ninguna cotización: anda con
 *     DolarApi caído y sin cotización manual.
 *  2. Un paquete sólo en dólares (`precio_ars` null) sigue exactamente como antes (esquema compatible).
 *  3. Los snapshots no se reinterpretan: lo congelado en la fila del mes, la Factura C autorizada y las
 *     entradas viejas del historial (sin `precio_ars`) siguen valiendo lo que valían.
 *  4. El ABM guarda `precio_ars`, lo valida y registra la transición del mes al cambiarlo.
 *  5. El seeder standalone deja Inicial/Pro/Max con 25.000/51.000/102.000 y saldo de US$ 10/20/40, sin cupo
 *     diario ni de tokens, una sola vez (no pisa lo que se edite después) y sin tocar los otros paquetes.
 *
 * Nada sale a la red: DolarApi y las puertas del cliente van por `Http::fake()`. Las bases son de prueba.
 */
class MensualidadFijaEnPesosTest extends BaseDeCobranzas
{
    /** Base ERP de los clientes de estas pruebas. */
    const BASE = 50000;

    /** Mes anterior al corriente (HOY = 15/9/2026 en la base de cobranzas). */
    const MES_ANTERIOR = '2026-08';

    /**
     * Admin logueado y DolarApi CAÍDO: lo que no deba pedir cotización no se entera.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->admin_logueado('Admin de la mensualidad fija');
        Cache::flush();
        AdminSetting::flush_memo();

        $this->fakear_http([
            'dolarapi.com/*'          => Http::response([], 500),
            '*admin-sync/plan-ia*'    => Http::response(['ok' => true], 200),
            '*admin-sync/agentes-ia*' => Http::response(['ok' => true, 'activa' => true], 200),
        ]);
    }

    /**
     * Un paquete con nombre único.
     *
     * @param float      $precio_usd
     * @param float|null $precio_ars
     *
     * @return AiPlan
     */
    private function plan(float $precio_usd, $precio_ars = null): AiPlan
    {
        $this->assertTrue(Schema::hasColumn('ai_plans', 'precio_ars'), 'Falta la columna ai_plans.precio_ars.');

        return AiPlan::create([
            'nombre'                     => 'Paquete fijo ' . Str::random(8),
            'precio_usd'                 => $precio_usd,
            'precio_ars'                 => $precio_ars,
            'tope_gasto_usd_mensual'     => 20,
            'tope_tokens_mensual'        => null,
            'tope_interacciones_diarias' => null,
            'activo'                     => true,
            'orden'                      => 99,
        ]);
    }

    /**
     * Cliente con base 50.000, el paquete asignado y Agentes de IA confirmada (sin pasar por la red).
     *
     * @param AiPlan $plan
     *
     * @return Client
     */
    private function cliente_con(AiPlan $plan): Client
    {
        $client = $this->crear_cliente([
            'precio_plan'          => self::BASE,
            'precio_por_cuenta'    => 0,
            'cantidad_empleados'   => 0,
            'total_mensualidad'    => self::BASE,
            'afip_cuit'            => '30718863623',
            'ai_plan_id'           => $plan->id,
            'agentes_ia_confirmada' => true,
        ]);

        return Client::with('ai_plan')->findOrFail($client->id);
    }

    /**
     * La respuesta de la tabla de Mensualidades.
     *
     * @param array<int, string> $meses
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function tabla(array $meses = [self::MES_ANTERIOR, self::MES_CORRIENTE])
    {
        $respuesta = $this->getJson('/api/admin/cobranzas/mensualidades?meses=' . implode(',', $meses));
        $respuesta->assertStatus(200);

        return $respuesta;
    }

    /**
     * La fila de un cliente en la tabla de Mensualidades.
     *
     * @param Client $client
     *
     * @return array<string, mixed>
     */
    private function fila(Client $client): array
    {
        foreach ($this->tabla()->json('clientes') as $fila) {
            if ((int) $fila['id'] === (int) $client->id) {
                return $fila;
            }
        }

        $this->fail('El cliente ' . $client->id . ' no aparece en la tabla de Mensualidades.');
    }

    /**
     * Cuántos pedidos salieron a una URL que contiene el fragmento.
     *
     * @param string $fragmento
     *
     * @return int
     */
    private function pedidos_a(string $fragmento): int
    {
        $cuenta = 0;

        foreach (Http::recorded() as $par) {
            if (Str::contains($par[0]->url(), $fragmento)) {
                $cuenta++;
            }
        }

        return $cuenta;
    }

    /**
     * El servicio real.
     *
     * @return ClientMensualidadIaService
     */
    private function servicio(): ClientMensualidadIaService
    {
        return app(ClientMensualidadIaService::class);
    }

    /**
     * CA1. Pro con `precio_ars` 51.000 y `precio_usd` 0: el cargo es fijo, sin cotización y sin pedir DolarApi.
     * El esperado vivo es base + 51.000 y la factura se arma sin error.
     *
     * @return void
     */
    public function test_el_paquete_en_pesos_se_cobra_fijo_sin_cotizacion(): void
    {
        $client = $this->cliente_con($this->plan(0, 51000));

        $cargo = $this->servicio()->cargo_de($client);

        $this->assertNotNull($cargo);
        $this->assertSame('ARS', $cargo['moneda']);
        $this->assertSame(51000.0, (float) $cargo['importe']);
        $this->assertSame(51000.0, (float) $cargo['precio_ars']);
        $this->assertNull($cargo['cotizacion']);

        $vivo = $this->servicio()->esperado_vivo($client, self::MES_CORRIENTE, self::MES_CORRIENTE);
        $this->assertSame(101000.0, (float) $vivo['monto']);
        $this->assertSame('ARS', $vivo['detalle']['paquete_ia']['moneda']);

        $factura = $this->servicio()->importe_a_facturar($client, self::MES_CORRIENTE);
        $this->assertNull($factura['error']);
        $this->assertSame(101000.0, (float) $factura['total']);

        $this->assertSame(0, $this->pedidos_a('dolarapi'), 'Un paquete en pesos no pide ninguna cotización.');
    }

    /**
     * CA1 (tabla). La tabla de Mensualidades suma el paquete fijo aunque no haya cotización.
     *
     * @return void
     */
    public function test_la_tabla_de_mensualidades_suma_el_fijo_con_el_dolar_caido(): void
    {
        $client = $this->cliente_con($this->plan(0, 102000));

        $fila = $this->fila($client);

        // La tabla igual consulta la cotización para su caja informativa «Dólar del paquete de IA» (con DolarApi caído
        // queda sin valor): lo que se fija es que el MONTO del paquete fijo no depende de ella.
        $this->assertEquals(152000, $fila['meses'][self::MES_CORRIENTE]['monto_esperado']);
    }

    /**
     * CA2. Un paquete sólo en dólares sigue pesificado como siempre (100 × 1.500 = 150.000) y, sin cotización,
     * el importe es null y la factura da error.
     *
     * @return void
     */
    public function test_el_paquete_en_dolares_sigue_igual_que_antes(): void
    {
        $client = $this->cliente_con($this->plan(100, null));

        $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => 1500])->assertStatus(200);
        AdminSetting::flush_memo();

        $cargo = $this->servicio()->cargo_de($client);
        $this->assertSame(150000.0, (float) $cargo['importe']);
        $this->assertSame(1500.0, (float) $cargo['cotizacion']);
        $this->assertSame(100.0, (float) $cargo['precio_usd']);

        $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => null])->assertStatus(200);
        AdminSetting::flush_memo();
        Cache::flush();

        $sin = $this->servicio()->cargo_de($client);
        $this->assertNull($sin['importe']);
        $factura = $this->servicio()->importe_a_facturar($client, self::MES_CORRIENTE);
        $this->assertNull($factura['total']);
        $this->assertNotNull($factura['error']);
    }

    /**
     * CA3 (a). Un mes pagado con `monto_esperado` 120.000 y detalle en USD sigue valiendo 120.000 después de
     * pasar el paquete a pesos.
     *
     * @return void
     */
    public function test_un_mes_congelado_no_se_reinterpreta_al_pasar_a_pesos(): void
    {
        $plan   = $this->plan(40, null);
        $client = $this->cliente_con($plan);

        $fila = $this->sembrar_periodo($client, self::MES_ANTERIOR, MensualidadPeriodo::ESTADO_PAGADO, 120000);
        $fila->detalle = ['paquete_ia' => ['nombre' => $plan->nombre, 'precio_usd' => 40, 'cotizacion' => 1750, 'importe' => 70000]];
        $fila->save();

        $plan->update(['precio_usd' => 0, 'precio_ars' => 51000]);
        $client = Client::with('ai_plan')->findOrFail($client->id);

        $esperado = $this->servicio()->esperado_del_mes($client, self::MES_ANTERIOR, self::MES_CORRIENTE, $fila->fresh(), null);
        $this->assertSame(120000.0, (float) $esperado['monto']);
        $this->assertSame(70000.0, (float) $esperado['detalle']['paquete_ia']['importe']);

        $facturar = $this->servicio()->importe_a_facturar($client, self::MES_ANTERIOR);
        $this->assertSame(120000.0, (float) $facturar['total']);
    }

    /**
     * CA3 (b). La Factura C autorizada de un mes manda sobre el cálculo vivo, también con el paquete en pesos.
     *
     * @return void
     */
    public function test_la_factura_autorizada_manda_sobre_el_paquete_en_pesos(): void
    {
        $client = $this->cliente_con($this->plan(0, 51000));

        $factura = $this->sembrar_factura($client, self::MES_ANTERIOR);
        $factura->importe_total = 118000;
        $factura->imp_neto      = 118000;
        $factura->save();

        $esperado = $this->servicio()->esperado_del_mes($client, self::MES_ANTERIOR, self::MES_CORRIENTE, null, $factura->fresh());

        $this->assertSame(118000.0, (float) $esperado['monto']);
    }

    /**
     * CA3 (c). Historial viejo `{nombre, precio_usd}` sin `precio_ars`: los meses pasados se pesifican como
     * siempre (400 × cotización) y el mes corriente toma el fijo, anotado con `precio_ars` en el historial.
     * El seeder de mensualidades en pesos es el que dispara la transición.
     *
     * @return void
     */
    public function test_el_historial_viejo_conserva_su_precio_y_el_mes_corriente_toma_el_fijo(): void
    {
        $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => 1500])->assertStatus(200);
        AdminSetting::flush_memo();
        AdminSetting::query()->where('key', 'ai_plans_mensualidad_ars_aplicada')->delete();

        $pro = AiPlan::firstOrCreate(['nombre' => 'Pro'], ['precio_usd' => 400, 'activo' => true, 'orden' => 3]);
        $pro->update(['precio_usd' => 400, 'precio_ars' => null]);

        $client = $this->cliente_con($pro);
        $client->ai_paquete_historial = ['2026-06' => ['nombre' => 'Pro', 'precio_usd' => 400]];
        $client->save();

        (new AiPlanMensualidadesArsSeeder())->run();
        AdminSetting::flush_memo();

        $client = Client::with('ai_plan')->findOrFail($client->id);

        $viejo = $this->servicio()->cargo_del_mes($client, self::MES_ANTERIOR, self::MES_CORRIENTE);
        $this->assertSame(600000.0, (float) $viejo['importe'], 'Un mes pasado conserva su snapshot en dólares: 400 × 1.500.');

        $actual = $this->servicio()->cargo_del_mes($client, self::MES_CORRIENTE, self::MES_CORRIENTE);
        $this->assertSame(51000.0, (float) $actual['importe']);
        $this->assertSame('ARS', $actual['moneda']);

        $historial = $client->ai_paquete_historial;
        $this->assertEquals(51000, $historial[self::MES_CORRIENTE]['precio_ars']);
        $this->assertArrayNotHasKey('precio_ars', $historial['2026-06']);
    }

    /**
     * CA3 (d). Una entrada del historial CON `precio_ars` de un mes pasado se cobra fija, sin cotización.
     *
     * @return void
     */
    public function test_una_entrada_del_historial_en_pesos_de_un_mes_pasado_es_fija(): void
    {
        $client = $this->cliente_con($this->plan(0, 51000));
        $client->ai_paquete_historial = ['2026-06' => ['nombre' => 'Pro', 'precio_usd' => 0, 'precio_ars' => 48000]];
        $client->save();

        $cargo = $this->servicio()->cargo_del_mes(Client::with('ai_plan')->findOrFail($client->id), self::MES_ANTERIOR, self::MES_CORRIENTE);

        $this->assertSame(48000.0, (float) $cargo['importe']);
        $this->assertSame('ARS', $cargo['moneda']);
        $this->assertSame(0, $this->pedidos_a('dolarapi'));
    }

    /**
     * CA4. El ABM guarda `precio_ars`, lo rechaza negativo, no lo toca si no viene y registra la transición
     * del mes cuando es lo único que cambia.
     *
     * @return void
     */
    public function test_el_abm_guarda_valida_y_registra_la_transicion_del_precio_en_pesos(): void
    {
        $plan   = $this->plan(0, null);
        $client = $this->cliente_con($plan);

        $base = ['nombre' => $plan->nombre, 'precio_usd' => 0, 'activo' => true];

        $this->putJson('/api/admin/ai-plan/' . $plan->id, $base + ['precio_ars' => 51000])->assertStatus(200);
        $this->assertEquals(51000, $plan->fresh()->precio_ars);
        $this->assertEquals(51000, Client::findOrFail($client->id)->ai_paquete_historial[self::MES_CORRIENTE]['precio_ars']);

        $this->putJson('/api/admin/ai-plan/' . $plan->id, $base + ['precio_ars' => -1])->assertStatus(422);
        $this->assertEquals(51000, $plan->fresh()->precio_ars);

        $this->putJson('/api/admin/ai-plan/' . $plan->id, $base)->assertStatus(200);
        $this->assertEquals(51000, $plan->fresh()->precio_ars, 'Sin la clave, un SPA viejo no borra el precio en pesos.');

        $this->putJson('/api/admin/ai-plan/' . $plan->id, $base + ['precio_ars' => 52000])->assertStatus(200);
        $this->assertEquals(52000, Client::findOrFail($client->id)->ai_paquete_historial[self::MES_CORRIENTE]['precio_ars']);
    }

    /**
     * CA5. El seeder deja Inicial/Pro/Max con su mensualidad y su saldo, sin cupos diarios; Básico intacto,
     * `precio_usd` de Pro intacto; una segunda corrida no pisa lo editado.
     *
     * @return void
     */
    public function test_el_seeder_deja_los_tres_paquetes_y_no_pisa_una_segunda_vez(): void
    {
        AdminSetting::query()->where('key', 'ai_plans_mensualidad_ars_aplicada')->delete();
        AdminSetting::flush_memo();

        AiPlan::query()->whereIn('nombre', ['Inicial', 'Max'])->delete();
        $basico = AiPlan::firstOrCreate(['nombre' => 'Básico'], ['precio_usd' => 100, 'tope_interacciones_diarias' => 20, 'tope_tokens_mensual' => 20000000, 'activo' => true, 'orden' => 1]);
        $pro    = AiPlan::firstOrCreate(['nombre' => 'Pro'], ['precio_usd' => 400, 'activo' => true, 'orden' => 3]);
        $pro->update(['precio_usd' => 400, 'precio_ars' => null, 'tope_interacciones_diarias' => 150, 'tope_tokens_mensual' => 200000000, 'tope_gasto_usd_mensual' => null]);
        $basico_antes = $basico->fresh()->only(['precio_usd', 'precio_ars', 'tope_interacciones_diarias', 'tope_tokens_mensual']);

        (new AiPlanMensualidadesArsSeeder())->run();
        AdminSetting::flush_memo();

        $esperado = ['Inicial' => [25000, 10], 'Pro' => [51000, 20], 'Max' => [102000, 40]];
        foreach ($esperado as $nombre => $valores) {
            $plan = AiPlan::where('nombre', $nombre)->firstOrFail();
            $this->assertEquals($valores[0], $plan->precio_ars, $nombre);
            $this->assertEquals($valores[1], $plan->tope_gasto_usd_mensual, $nombre);
            $this->assertNull($plan->tope_interacciones_diarias, $nombre);
            $this->assertNull($plan->tope_tokens_mensual, $nombre);
            $this->assertTrue((bool) $plan->activo, $nombre);
        }
        $this->assertEquals(400, AiPlan::where('nombre', 'Pro')->value('precio_usd'));
        $this->assertEquals(0, AiPlan::where('nombre', 'Inicial')->value('precio_usd'));
        $this->assertEquals($basico_antes, $basico->fresh()->only(['precio_usd', 'precio_ars', 'tope_interacciones_diarias', 'tope_tokens_mensual']), 'Básico no se toca.');

        AiPlan::where('nombre', 'Pro')->update(['precio_ars' => 52000]);
        (new AiPlanMensualidadesArsSeeder())->run();
        $this->assertEquals(52000, AiPlan::where('nombre', 'Pro')->value('precio_ars'), 'Una segunda corrida no pisa lo editado en el ABM.');
    }

    /**
     * CA5 (push). El push del plan de un cliente con Pro lleva interacciones y tokens null y el gasto 20.0:
     * la forma del contrato `plan-ia` no cambia.
     *
     * @return void
     */
    public function test_el_push_del_plan_lleva_los_topes_nuevos_sin_cupo_diario(): void
    {
        AdminSetting::query()->where('key', 'ai_plans_mensualidad_ars_aplicada')->delete();
        $pro = AiPlan::firstOrCreate(['nombre' => 'Pro'], ['precio_usd' => 400, 'activo' => true, 'orden' => 3]);
        $pro->update(['precio_ars' => null, 'tope_interacciones_diarias' => 150, 'tope_tokens_mensual' => 200000000]);
        (new AiPlanMensualidadesArsSeeder())->run();

        $client = $this->crear_cliente([
            'api_url' => 'https://api-fija-de-prueba.test', 'api_key' => 'clave-del-cliente',
        ]);

        $this->postJson('/api/admin/client/' . $client->id . '/ai-plan', ['ai_plan_id' => $pro->id])->assertStatus(200);

        $puts = Http::recorded(function ($request) {
            return $request->method() === 'PUT' && Str::contains($request->url(), 'admin-sync/plan-ia');
        });
        $this->assertNotEmpty($puts);
        $cuerpo = $puts->last()[0]->data();

        $this->assertNull($cuerpo['tope_interacciones_diarias']);
        $this->assertNull($cuerpo['tope_tokens_mensual']);
        $this->assertEquals(20.0, (float) $cuerpo['tope_gasto_usd_mensual']);
    }
}
