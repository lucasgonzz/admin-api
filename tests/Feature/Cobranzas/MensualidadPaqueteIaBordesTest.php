<?php

namespace Tests\Feature\Cobranzas;

use App\Models\AiPlan;
use App\Models\Client;
use App\Models\MensualidadPeriodo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Bordes del paquete de IA en la mensualidad (misión mensualidad-paquete-ia, ronda de correcciones):
 * cotización manual que redondea a 0, cierre del mes sin cotización y total de la fila con paquete.
 */
class MensualidadPaqueteIaBordesTest extends BaseDeCobranzas
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->admin_logueado('Admin de bordes del paquete de IA');
        Cache::flush();
        $this->fakear_http(['dolarapi.com/*' => Http::response([], 500)]);
    }

    /**
     * @return Client
     */
    protected function cliente_con_paquete(): Client
    {
        $plan = AiPlan::create([
            'nombre' => 'Paquete bordes', 'precio_usd' => 40, 'tope_tokens_mensual' => 1000000,
            'tope_interacciones_diarias' => 20, 'activo' => true, 'orden' => 99,
        ]);

        $client = $this->crear_cliente(['precio_plan' => 50000, 'precio_por_cuenta' => 0, 'cantidad_empleados' => 0, 'total_mensualidad' => 50000]);
        Client::where('id', $client->id)->update(['ai_plan_id' => $plan->id, 'agentes_ia_confirmada' => true]);

        return $client->fresh();
    }

    public function test_cotizacion_manual_que_redondea_a_cero_se_rechaza(): void
    {
        $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => 0.001])->assertStatus(422);
        $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => 0.004])->assertStatus(422);
        $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => 0.01])->assertStatus(200)->assertJsonPath('cotizacion_ia.valor', 0.01);
    }

    public function test_sin_cotizacion_no_se_cierra_el_mes_pero_si_se_registra_un_pago_parcial(): void
    {
        $client = $this->cliente_con_paquete();
        $periodo = self::MES_CORRIENTE;

        $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/pagos', ['periodo' => $periodo, 'monto' => 50000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cerrar_periodo');
        $this->assertSame(0, MensualidadPeriodo::where('client_id', $client->id)->count());

        $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/pagos', ['periodo' => $periodo, 'monto' => 20000, 'cerrar_periodo' => false])
            ->assertStatus(200)
            ->assertJsonPath('periodo.estado', MensualidadPeriodo::ESTADO_PARCIAL)
            ->assertJsonPath('periodo.monto_esperado', null);
    }

    public function test_la_factura_autorizada_del_mes_expone_su_importe_total_como_float(): void
    {
        $client = $this->cliente_con_paquete();
        $this->sembrar_factura($client, self::MES_CORRIENTE);

        $respuesta = $this->getJson('/api/admin/cobranzas/mensualidades?meses=' . self::MES_CORRIENTE);
        $respuesta->assertStatus(200);

        $celda = json_encode($respuesta->json());
        $this->assertStringContainsString('"importe_total":12000', $celda);
        $this->assertStringContainsString('"cbte_numero":123', $celda);
    }

    public function test_el_total_de_la_fila_con_paquete_congelado_es_el_esperado_del_mes(): void
    {
        $client = $this->cliente_con_paquete();
        $this->sembrar_periodo($client, self::MES_CORRIENTE, MensualidadPeriodo::ESTADO_PARCIAL, 110000);
        MensualidadPeriodo::where('client_id', $client->id)->update([
            'detalle' => json_encode(['paquete_ia' => ['nombre' => 'Paquete bordes', 'precio_usd' => 40, 'cotizacion' => 1500, 'importe' => 60000]]),
        ]);
        Client::where('id', $client->id)->update(['total_mensualidad' => 70000]);

        $respuesta = $this->getJson('/api/admin/cobranzas/mensualidades?meses=' . self::MES_CORRIENTE);
        $respuesta->assertStatus(200);

        foreach ($respuesta->json('clientes') as $fila) {
            if ((int) $fila['id'] === (int) $client->id) {
                $this->assertEquals(110000, $fila['total_mensualidad']);
                return;
            }
        }
        $this->fail('El cliente no aparece en la tabla.');
    }
}
