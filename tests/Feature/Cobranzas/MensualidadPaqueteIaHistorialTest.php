<?php

namespace Tests\Feature\Cobranzas;

use App\Models\AiPlan;
use App\Models\Client;
use App\Models\MensualidadPeriodo;
use App\Services\ClientMensualidadIaService;
use App\Services\CobranzasMensualidadService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Historial mensual del paquete de IA (misión mensualidad-paquete-ia, cierre del hallazgo del 1° del mes):
 * la mensualidad de un mes pasado sin pagar ni facturar conserva el paquete que correspondía ese mes.
 *
 * Recorrido: septiembre activo con USD 40, octubre cambia a USD 60, cotización manual 1.500.
 */
class MensualidadPaqueteIaHistorialTest extends BaseDeCobranzas
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->admin_logueado('Admin del historial del paquete de IA');
        Cache::flush();
        $this->fakear_http(['dolarapi.com/*' => Http::response([], 500)]);
        app(ClientMensualidadIaService::class)->guardar_manual(1500);
    }

    /**
     * @param string $nombre
     * @param float  $usd
     *
     * @return AiPlan
     */
    protected function plan(string $nombre, float $usd): AiPlan
    {
        return AiPlan::create([
            'nombre' => $nombre, 'precio_usd' => $usd, 'tope_tokens_mensual' => 1000000,
            'tope_interacciones_diarias' => 20, 'activo' => true, 'orden' => 99,
        ]);
    }

    /**
     * Cliente con base 50.000 y el paquete asignado y confirmado activo en septiembre (15/9/2026).
     *
     * @param AiPlan $plan
     *
     * @return Client
     */
    protected function cliente_activo_en_septiembre(AiPlan $plan): Client
    {
        $client = $this->crear_cliente(['precio_plan' => 50000, 'precio_por_cuenta' => 0, 'cantidad_empleados' => 0, 'total_mensualidad' => 50000]);

        $client->ai_plan_id = $plan->id;
        $client->save();
        app(ClientMensualidadIaService::class)->registrar_confirmacion($client, true);

        return $client->fresh();
    }

    /**
     * @param string $fecha 'YYYY-MM-DD'.
     *
     * @return void
     */
    protected function viajar_a(string $fecha): void
    {
        Carbon::setTestNow(Carbon::parse($fecha . ' 10:00:00', 'America/Argentina/Buenos_Aires'));
    }

    /**
     * @param Client $client
     * @param string $periodo
     *
     * @return array
     */
    protected function estado(Client $client, string $periodo): array
    {
        return app(CobranzasMensualidadService::class)->estado_del_mes($client->fresh(), $periodo);
    }

    public function test_septiembre_conserva_usd_40_en_octubre_que_cambia_a_usd_60_y_agosto_queda_base(): void
    {
        $client = $this->cliente_activo_en_septiembre($this->plan('Paquete 40', 40));

        $this->assertEquals(['2026-09' => ['nombre' => 'Paquete 40', 'precio_usd' => 40]], $client->ai_paquete_historial);

        $this->viajar_a('2026-10-05');
        $client->ai_plan_id = $this->plan('Paquete 60', 60)->id;
        $client->save();

        $client = $client->fresh();
        $this->assertSame(['2026-09', '2026-10'], array_keys($client->ai_paquete_historial));

        // Septiembre (ya pasado, sin pagos ni factura) sigue en USD 40 al cambio de hoy; octubre en USD 60; agosto, base.
        $septiembre = $this->estado($client, '2026-09');
        $this->assertEquals(110000, $septiembre['monto_esperado']);
        $this->assertSame('Paquete 40', $septiembre['paquete_ia']['nombre']);
        $this->assertEquals(60000, $septiembre['paquete_ia']['importe']);

        $this->assertEquals(140000, $this->estado($client, '2026-10')['monto_esperado']);

        $agosto = $this->estado($client, '2026-08');
        $this->assertEquals(50000, $agosto['monto_esperado']);
        $this->assertNull($agosto['paquete_ia']);

        // Un cambio de cotización se aplica al cobrar el viejo pendiente.
        app(ClientMensualidadIaService::class)->guardar_manual(2000);
        $this->assertEquals(130000, $this->estado($client, '2026-09')['monto_esperado']);
    }

    public function test_la_factura_de_un_mes_pasado_pendiente_usa_el_paquete_que_correspondia(): void
    {
        $client = $this->cliente_activo_en_septiembre($this->plan('Paquete 40', 40));
        $this->viajar_a('2026-10-05');
        $client->ai_plan_id = $this->plan('Paquete 60', 60)->id;
        $client->save();
        $client = $client->fresh();

        $septiembre = app(ClientMensualidadIaService::class)->importe_a_facturar($client, '2026-09');
        $this->assertEquals(110000, $septiembre['total']);
        $this->assertSame('Paquete 40', $septiembre['detalle']['paquete_ia']['nombre']);
        $this->assertNull($septiembre['error']);

        $this->assertEquals(140000, app(ClientMensualidadIaService::class)->importe_a_facturar($client, '2026-10')['total']);
        $this->assertEquals(50000, app(ClientMensualidadIaService::class)->importe_a_facturar($client, '2026-08')['total']);
    }

    public function test_quitar_el_paquete_o_desactivar_cierra_desde_el_mes_actual_y_preserva_los_pasados(): void
    {
        $client = $this->cliente_activo_en_septiembre($this->plan('Paquete 40', 40));

        $this->viajar_a('2026-10-05');
        app(ClientMensualidadIaService::class)->registrar_confirmacion($client, false);
        $client = $client->fresh();

        $this->assertNull($client->ai_paquete_historial['2026-10']);
        $this->assertEquals(110000, $this->estado($client, '2026-09')['monto_esperado']);
        $this->assertEquals(50000, $this->estado($client, '2026-10')['monto_esperado']);

        // Noviembre: se vuelve a activar y octubre (pasado) sigue sin paquete.
        $this->viajar_a('2026-11-03');
        app(ClientMensualidadIaService::class)->registrar_confirmacion($client, true);
        $client = $client->fresh();

        $this->assertEquals(110000, $this->estado($client, '2026-09')['monto_esperado']);
        $this->assertEquals(50000, $this->estado($client, '2026-10')['monto_esperado']);
        $this->assertEquals(110000, $this->estado($client, '2026-11')['monto_esperado']);

        // Quitar el paquete (ai_plan_id null) en diciembre cierra desde diciembre.
        $this->viajar_a('2026-12-02');
        $client->ai_plan_id = null;
        $client->save();
        $client = $client->fresh();

        $this->assertNull($client->ai_paquete_historial['2026-12']);
        $this->assertEquals(110000, $this->estado($client, '2026-11')['monto_esperado']);
        $this->assertEquals(50000, $this->estado($client, '2026-12')['monto_esperado']);
    }

    public function test_el_historial_registra_solo_transiciones_y_actualiza_la_clave_del_mes(): void
    {
        $paquete = ['nombre' => 'P', 'precio_usd' => 40.0];

        // Nunca un null inicial.
        $this->assertSame([], ClientMensualidadIaService::aplicar_transicion([], '2026-09', null));

        // Inicio, repetición idéntica en otro mes (no se anota) y cambio dentro del mismo mes (misma clave).
        $h = ClientMensualidadIaService::aplicar_transicion([], '2026-09', $paquete);
        $this->assertSame(['2026-09' => $paquete], $h);
        $this->assertSame($h, ClientMensualidadIaService::aplicar_transicion($h, '2026-10', $paquete));
        $h = ClientMensualidadIaService::aplicar_transicion($h, '2026-10', ['nombre' => 'P', 'precio_usd' => 60.0]);
        $this->assertSame(['2026-09', '2026-10'], array_keys($h));
        $h = ClientMensualidadIaService::aplicar_transicion($h, '2026-10', ['nombre' => 'P', 'precio_usd' => 70.0]);
        $this->assertSame(70.0, $h['2026-10']['precio_usd']);

        // Volver al estado anterior dentro del mes borra la transición del mes.
        $h = ClientMensualidadIaService::aplicar_transicion($h, '2026-10', $paquete);
        $this->assertSame(['2026-09' => $paquete], $h);
    }

    public function test_cliente_ya_asignado_sin_historial_no_retrocobra_y_arranca_con_su_primera_observacion(): void
    {
        $plan = $this->plan('Paquete 40', 40);
        $client = $this->crear_cliente(['precio_plan' => 50000, 'precio_por_cuenta' => 0, 'cantidad_empleados' => 0, 'total_mensualidad' => 50000]);
        Client::where('id', $client->id)->update(['ai_plan_id' => $plan->id, 'agentes_ia_confirmada' => true]);

        $this->viajar_a('2026-10-05');
        $client = $client->fresh();

        $this->assertNull($client->ai_paquete_historial);
        $this->assertEquals(50000, $this->estado($client, '2026-09')['monto_esperado']);
        $this->assertEquals(110000, $this->estado($client, '2026-10')['monto_esperado']);

        app(ClientMensualidadIaService::class)->registrar_confirmacion($client, true);
        $this->assertSame(['2026-10'], array_keys($client->fresh()->ai_paquete_historial));
    }

    public function test_al_borrar_el_pago_el_mes_pendiente_suelta_el_paquete_congelado_y_conserva_un_importe_manual(): void
    {
        $client = $this->cliente_activo_en_septiembre($this->plan('Paquete 40', 40));
        $servicio = app(CobranzasMensualidadService::class);

        // Pago parcial: congela 110.000 con el desglose; después cambia el paquete a USD 60.
        $servicio->registrar_pago($client, ['periodo' => '2026-09', 'monto' => 20000, 'cerrar_periodo' => false]);
        $fila = MensualidadPeriodo::where('client_id', $client->id)->where('periodo', '2026-09')->first();
        $this->assertEquals(110000, $fila->monto_esperado);
        $this->assertNotNull($fila->detalle);

        $client->ai_plan_id = $this->plan('Paquete 60', 60)->id;
        $client->save();

        $pago = \App\Models\MensualidadPago::where('client_id', $client->id)->first();
        $servicio->eliminar_pago($client->fresh(), $pago);

        $fila = $fila->fresh();
        $this->assertSame(MensualidadPeriodo::ESTADO_PENDIENTE, $fila->estado);
        $this->assertNull($fila->monto_esperado);
        $this->assertNull($fila->detalle);

        // Tabla y factura coinciden con el paquete vigente.
        $this->assertEquals(140000, $this->estado($client, '2026-09')['monto_esperado']);
        $this->assertEquals(140000, app(ClientMensualidadIaService::class)->importe_a_facturar($client->fresh(), '2026-09')['total']);

        // Un importe puesto a mano se conserva al borrar el pago.
        $servicio->marcar_periodo($client->fresh(), '2026-08', MensualidadPeriodo::ESTADO_PENDIENTE, null, 77777);
        $servicio->registrar_pago($client->fresh(), ['periodo' => '2026-08', 'monto' => 1000, 'cerrar_periodo' => false]);
        $servicio->eliminar_pago($client->fresh(), \App\Models\MensualidadPago::where('client_id', $client->id)->where('periodo', '2026-08')->first());

        $this->assertEquals(77777, MensualidadPeriodo::where('client_id', $client->id)->where('periodo', '2026-08')->first()->monto_esperado);
    }

    public function test_un_pendiente_con_desglose_congelado_se_factura_por_lo_que_muestra_la_tabla(): void
    {
        $client = $this->cliente_activo_en_septiembre($this->plan('Paquete 40', 40));
        $this->sembrar_periodo($client, '2026-09', MensualidadPeriodo::ESTADO_PENDIENTE, 90000);
        MensualidadPeriodo::where('client_id', $client->id)->update([
            'detalle' => json_encode(['paquete_ia' => ['nombre' => 'Viejo', 'precio_usd' => 30, 'cotizacion' => 1333.33, 'importe' => 40000]]),
        ]);

        $calculo = app(ClientMensualidadIaService::class)->importe_a_facturar($client->fresh(), '2026-09');

        $this->assertEquals(90000, $calculo['total']);
        $this->assertSame('Viejo', $calculo['detalle']['paquete_ia']['nombre']);
        $this->assertEquals(90000, $this->estado($client, '2026-09')['monto_esperado']);
    }

    public function test_editar_precio_o_nombre_del_plan_conserva_el_precio_del_mes_impago_al_pasar_a_pasado(): void
    {
        $plan = $this->plan('Paquete 40', 40);
        $client = $this->cliente_activo_en_septiembre($plan);

        // Octubre: el plan sube a USD 60 y octubre queda impago (precio vivo).
        $this->viajar_a('2026-10-05');
        $this->putJson('/api/admin/ai-plan/' . $plan->id, ['nombre' => 'Paquete Pro', 'precio_usd' => 60])->assertOk();

        $historial = $client->fresh()->ai_paquete_historial;
        $this->assertSame(['2026-09', '2026-10'], array_keys($historial));
        $this->assertEquals(60, $historial['2026-10']['precio_usd']);
        $this->assertEquals(140000, $this->estado($client, '2026-10')['monto_esperado']);

        // Al entrar noviembre octubre es pasado: sigue en USD 60 con el nombre nuevo; septiembre queda en USD 40.
        $this->viajar_a('2026-11-02');
        $octubre = $this->estado($client, '2026-10');
        $this->assertEquals(140000, $octubre['monto_esperado']);
        $this->assertSame('Paquete Pro', $octubre['paquete_ia']['nombre']);
        $this->assertEquals(110000, $this->estado($client, '2026-09')['monto_esperado']);

        // Un cambio de tope no escribe en el historial.
        $antes = $client->fresh()->ai_paquete_historial;
        $this->putJson('/api/admin/ai-plan/' . $plan->id, ['nombre' => 'Paquete Pro', 'precio_usd' => 60, 'tope_tokens_mensual' => 5])->assertOk();
        $this->assertEquals($antes, $client->fresh()->ai_paquete_historial);
    }

    public function test_reabrir_a_pendiente_sin_pagos_suelta_el_paquete_congelado_y_preserva_manual_importado_y_pagos(): void
    {
        $client = $this->cliente_activo_en_septiembre($this->plan('Paquete 40', 40));
        $servicio = app(CobranzasMensualidadService::class);

        // Se afirma pagado: congela 110.000 con desglose. Después sube el paquete y se reabre sin pagos.
        $servicio->marcar_periodo($client, '2026-09', MensualidadPeriodo::ESTADO_PAGADO);
        $fila = MensualidadPeriodo::where('client_id', $client->id)->where('periodo', '2026-09')->first();
        $this->assertEquals(110000, $fila->monto_esperado);
        $this->assertNotNull($fila->detalle);

        $client->ai_plan_id = $this->plan('Paquete 60', 60)->id;
        $client->save();

        $servicio->marcar_periodo($client->fresh(), '2026-09', MensualidadPeriodo::ESTADO_PENDIENTE);
        $fila = $fila->fresh();
        $this->assertNull($fila->monto_esperado);
        $this->assertNull($fila->detalle);
        $this->assertEquals(140000, $this->estado($client, '2026-09')['monto_esperado']);

        // Un importe manual se conserva.
        $servicio->marcar_periodo($client->fresh(), '2026-08', MensualidadPeriodo::ESTADO_PENDIENTE, null, 77777);
        $servicio->marcar_periodo($client->fresh(), '2026-08', MensualidadPeriodo::ESTADO_PENDIENTE);
        $this->assertEquals(77777, MensualidadPeriodo::where('client_id', $client->id)->where('periodo', '2026-08')->first()->monto_esperado);

        // Un mes con pagos conserva el congelado al reabrirse.
        $servicio->registrar_pago($client->fresh(), ['periodo' => '2026-07', 'monto' => 1000, 'cerrar_periodo' => false]);
        $con_pagos = MensualidadPeriodo::where('client_id', $client->id)->where('periodo', '2026-07')->first();
        $esperado = $con_pagos->monto_esperado;
        $servicio->marcar_periodo($client->fresh(), '2026-07', MensualidadPeriodo::ESTADO_PENDIENTE);
        $this->assertEquals($esperado, $con_pagos->fresh()->monto_esperado);

        // Una fila importada (legacy) no se toca.
        $this->sembrar_periodo($client, '2026-06', MensualidadPeriodo::ESTADO_PAGADO, 90000);
        MensualidadPeriodo::where('client_id', $client->id)->where('periodo', '2026-06')->update([
            'importado' => true,
            'detalle'   => json_encode(['paquete_ia' => ['nombre' => 'Viejo', 'precio_usd' => 30, 'cotizacion' => 1333.33, 'importe' => 40000]]),
        ]);
        $servicio->marcar_periodo($client->fresh(), '2026-06', MensualidadPeriodo::ESTADO_PENDIENTE);
        $this->assertEquals(90000, MensualidadPeriodo::where('client_id', $client->id)->where('periodo', '2026-06')->first()->monto_esperado);
    }
}
