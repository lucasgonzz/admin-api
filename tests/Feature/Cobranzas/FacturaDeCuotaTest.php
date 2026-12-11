<?php

namespace Tests\Feature\Cobranzas;

use App\Models\LicenciaCuota;
use App\Models\MensualidadInvoice;
use App\Models\Venta;

/**
 * Factura C por cada cuota de una venta (misión arca-cuotas-ventas, 9/12/2026): CA1, CA2, CA3 y CA5.
 *
 * Todo pasa por los endpoints reales con el falso de ARCA en el contenedor (`FalsoEmisorArca`):
 * nada sale a la red. Antes del cambio cada prueba falla en la PRIMERA llamada a la ruta
 * `POST client/{id}/licencias/{cuotaId}/factura`, que todavía no existe. Las pruebas de rechazo
 * (422/404) arrancan con una emisión de control válida, para que una ruta ausente (que también
 * responde 404) no las deje pasar en verde.
 */
class FacturaDeCuotaTest extends BaseDeFacturaDeCuota
{
    // ------------------------------------------------------------------------------------------
    // CA1: antes y después de cobrar
    // ------------------------------------------------------------------------------------------

    /**
     * @return void
     */
    public function test_una_cuota_pendiente_en_pesos_se_factura_por_su_total(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();

        $respuesta = $this->facturar($cuota, ['importe' => 100000, 'descripcion' => 'Licencia, cuota 1 de 1']);

        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('ok'));
        $this->assertFalse($respuesta->json('ya_facturado'));
        $this->assertFalse($respuesta->json('incierta'));
        $this->assertSame('autorizada', $respuesta->json('factura.estado'));
        $this->assertSame('71234567890123', $respuesta->json('factura.cae'));
        $this->assertEqualsWithDelta(100000.0, $respuesta->json('factura.importe_total'), 0.001);
        $this->assertSame('Licencia, cuota 1 de 1', $respuesta->json('factura.descripcion'));

        // Lo que se le mandó a ARCA: Factura C en pesos, cotización 1, el CUIT del cliente.
        $this->assertCount(1, $this->arca->solicitudes);
        $detalle = $this->detalle_enviado();
        $this->assertSame(11, $this->arca->solicitudes[0]['FeCAEReq']['FeCabReq']['CbteTipo']);
        $this->assertEqualsWithDelta(100000.0, $detalle['ImpTotal'], 0.001);
        $this->assertSame('PES', $detalle['MonId']);
        $this->assertEquals(1, $detalle['MonCotiz']);
        $this->assertSame(80, $detalle['DocTipo']);
        $this->assertSame('30718863623', (string) $detalle['DocNro']);

        // Queda guardada en la tabla propia, con la fecha realmente enviada.
        $filas = $this->facturas_de_cuota($cuota->id);
        $this->assertCount(1, $filas);
        $this->assertSame($detalle['CbteDesde'], (int) $filas[0]->cbte_numero);
        $this->assertSame(str_replace('-', '', (string) $filas[0]->fecha_comprobante), (string) $detalle['CbteFch']);

        // La cuota lo muestra en su JSON.
        $this->assertSame($respuesta->json('factura.id'), $respuesta->json('cuota.factura.id'));
        $this->assertTrue($respuesta->json('cuota.facturable'));
    }

    /**
     * @return void
     */
    public function test_una_cuota_parcial_se_factura_por_el_total_de_la_cuota(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $this->postJson('/api/admin/client/' . $this->cliente->id . '/licencias/' . $cuota->id . '/pago', ['monto_pagado' => 40000])->assertStatus(200);

        $respuesta = $this->facturar($cuota, ['importe' => 100000]);

        $respuesta->assertStatus(200);
        $this->assertSame('autorizada', $respuesta->json('factura.estado'));
        $this->assertEqualsWithDelta(100000.0, $this->detalle_enviado()['ImpTotal'], 0.001, 'En una cuota parcial se factura el total, no lo cobrado.');
        $this->assertSame(LicenciaCuota::ESTADO_PARCIAL, $cuota->fresh()->estado);
    }

    /**
     * @return void
     */
    public function test_una_cuota_pagada_se_factura_por_el_importe_efectivo_registrado(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $this->postJson('/api/admin/client/' . $this->cliente->id . '/licencias/' . $cuota->id . '/pago', [
            'monto_pagado' => 80000,
            'completa'     => true,
        ])->assertStatus(200);

        // El nominal ya no es la autoridad: sale por lo que efectivamente se cobró.
        $respuesta = $this->facturar($cuota, ['importe' => 80000]);

        $respuesta->assertStatus(200);
        $this->assertEqualsWithDelta(80000.0, $this->detalle_enviado()['ImpTotal'], 0.001);
        $this->assertEqualsWithDelta(80000.0, $respuesta->json('factura.importe_total'), 0.001);
    }

    /**
     * @return void
     */
    public function test_una_cuota_pagada_sin_importe_registrado_se_factura_por_el_nominal(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        // Como las importadas de la planilla: pagada y sin monto cobrado.
        LicenciaCuota::where('id', $cuota->id)->update(['estado' => 'pagada', 'monto_pagado' => null]);

        $respuesta = $this->facturar($cuota, ['importe' => 100000]);

        $respuesta->assertStatus(200);
        $this->assertEqualsWithDelta(100000.0, $this->detalle_enviado()['ImpTotal'], 0.001);
    }

    /**
     * @return void
     */
    public function test_registrar_el_pago_despues_de_facturar_sigue_andando_y_no_toca_la_factura_ni_la_comision(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $venta_antes = Venta::find($cuota->venta_id);

        $this->facturar($cuota, ['importe' => 100000])->assertStatus(200);

        $pago = $this->postJson('/api/admin/client/' . $this->cliente->id . '/licencias/' . $cuota->id . '/pago', ['monto_pagado' => 100000, 'fecha_pago' => '2026-09-14']);

        $pago->assertStatus(200);
        $cuota = $cuota->fresh();
        $this->assertSame(LicenciaCuota::ESTADO_PAGADA, $cuota->estado);
        $this->assertSame('2026-09-14', $cuota->fecha_pago->toDateString(), 'La factura no altera la fecha del pago.');
        $this->assertCount(1, $this->facturas_de_cuota($cuota->id), 'El pago no genera ni borra comprobantes.');
        $this->assertSame((string) $venta_antes->comision_monto, (string) Venta::find($cuota->venta_id)->comision_monto);
    }

    /**
     * @return void
     */
    public function test_el_pago_hecho_antes_de_facturar_tampoco_cambia_con_la_factura(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $this->postJson('/api/admin/client/' . $this->cliente->id . '/licencias/' . $cuota->id . '/pago', ['monto_pagado' => 100000, 'fecha_pago' => '2026-09-10'])->assertStatus(200);
        $antes = $cuota->fresh();

        $this->facturar($cuota, ['importe' => 100000])->assertStatus(200);

        $despues = $cuota->fresh();
        $this->assertSame((string) $antes->monto_pagado, (string) $despues->monto_pagado);
        $this->assertSame($antes->estado, $despues->estado);
        $this->assertSame($antes->fecha_pago->toDateString(), $despues->fecha_pago->toDateString());
    }

    // ------------------------------------------------------------------------------------------
    // CA2: total, cotización y confirmación
    // ------------------------------------------------------------------------------------------

    /**
     * @return void
     */
    public function test_usd_500_a_1200_con_50_sale_a_600250_pesos_con_cotizacion_1(): void
    {
        $cuota = $this->venta_con_cuotas([500], 'USD')->first();

        $respuesta = $this->facturar($cuota, ['importe' => 600250, 'cotizacion' => 1200.5]);

        $respuesta->assertStatus(200);
        $detalle = $this->detalle_enviado();
        $this->assertEqualsWithDelta(600250.0, $detalle['ImpTotal'], 0.001);
        $this->assertSame('PES', $detalle['MonId']);
        $this->assertEquals(1, $detalle['MonCotiz'], 'Ante ARCA la cotización es siempre 1: el comprobante va en pesos.');
        $this->assertEqualsWithDelta(1200.5, $respuesta->json('factura.cotizacion'), 0.0001);
        $this->assertSame('USD', $respuesta->json('factura.moneda_cuota'));
        $this->assertEqualsWithDelta(600250.0, $respuesta->json('factura.importe_total'), 0.001);
    }

    /**
     * @return void
     */
    public function test_en_pesos_la_cotizacion_enviada_se_ignora(): void
    {
        $cuota = $this->venta_con_cuotas([100000], 'ARS')->first();

        $this->facturar($cuota, ['importe' => 100000, 'cotizacion' => 1500])->assertStatus(200);

        $this->assertEqualsWithDelta(100000.0, $this->detalle_enviado()['ImpTotal'], 0.001);
    }

    /**
     * @return void
     */
    public function test_usd_sin_cotizacion_o_con_cotizacion_invalida_es_422_sin_llamar_a_arca(): void
    {
        $control = $this->venta_con_cuotas([100], 'ARS')->first();
        $this->facturar($control, ['importe' => 100])->assertStatus(200);
        $emitidas = count($this->arca->solicitudes);

        $cuota = $this->venta_con_cuotas([500], 'USD')->first();

        $this->facturar($cuota, ['importe' => 600250])->assertStatus(422);
        $this->facturar($cuota, ['importe' => 600250, 'cotizacion' => 0])->assertStatus(422);
        $this->facturar($cuota, ['importe' => 600250, 'cotizacion' => -1200.5])->assertStatus(422);
        $this->facturar($cuota, ['importe' => 600250, 'cotizacion' => 'abc'])->assertStatus(422);

        $this->assertCount($emitidas, $this->arca->solicitudes, 'Ningún intento inválido llega a ARCA.');
        $this->assertCount(0, $this->facturas_de_cuota($cuota->id));
    }

    /**
     * @return void
     */
    public function test_si_el_importe_confirmado_no_coincide_con_el_total_recalculado_es_422(): void
    {
        $control = $this->venta_con_cuotas([100], 'ARS')->first();
        $this->facturar($control, ['importe' => 100])->assertStatus(200);
        $emitidas = count($this->arca->solicitudes);

        $cuota = $this->venta_con_cuotas([500], 'USD')->first();

        // La SPA vio 600250 (cotización vieja) pero la API recalcula con 1300.
        $this->facturar($cuota, ['importe' => 600250, 'cotizacion' => 1300])->assertStatus(422);
        // Sin importe de confirmación tampoco se emite: el importe nunca es opcional.
        $this->facturar($cuota, ['cotizacion' => 1200.5])->assertStatus(422);

        $this->assertCount($emitidas, $this->arca->solicitudes);
        $this->assertCount(0, $this->facturas_de_cuota($cuota->id));
    }

    /**
     * @return void
     */
    public function test_una_cuota_sin_importe_positivo_no_se_emite(): void
    {
        $control = $this->venta_con_cuotas([100], 'ARS')->first();
        $this->facturar($control, ['importe' => 100])->assertStatus(200);
        $emitidas = count($this->arca->solicitudes);

        $cuota = $this->venta_con_cuotas([100000])->first();
        LicenciaCuota::where('id', $cuota->id)->update(['monto' => 0]);

        $this->facturar($cuota, ['importe' => 0])->assertStatus(422);

        $this->assertCount($emitidas, $this->arca->solicitudes);
    }

    /**
     * @return void
     */
    public function test_la_descripcion_se_guarda_y_pasa_de_255_caracteres_es_422(): void
    {
        $cuota = $this->venta_con_cuotas([100000, 100000]);

        $this->facturar($cuota[1], ['importe' => 100000, 'descripcion' => str_repeat('a', 256)])->assertStatus(422);
        $this->assertCount(0, $this->arca->solicitudes);

        $exacta = $this->facturar($cuota[0], ['importe' => 100000, 'descripcion' => str_repeat('b', 255)]);
        $exacta->assertStatus(200);
        $this->assertSame(str_repeat('b', 255), $exacta->json('factura.descripcion'));
        $this->assertSame(str_repeat('b', 255), $this->facturas_de_cuota($cuota[0]->id)[0]->descripcion);
    }

    /**
     * @return void
     */
    public function test_un_rechazo_de_arca_no_deja_una_factura_autorizada(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $this->arca->modo = 'rechaza';

        $respuesta = $this->facturar($cuota, ['importe' => 100000]);

        $respuesta->assertStatus(200);
        $this->assertFalse($respuesta->json('ok'));
        $this->assertFalse($respuesta->json('incierta'));
        $this->assertNotEmpty($respuesta->json('error_message'));
        $this->assertCount(1, $this->arca->solicitudes, 'La ruta existe y llegó a pedir el CAE.');
        $this->assertNotContains('autorizada', array_map(function ($fila) {
            return $fila->estado;
        }, $this->facturas_de_cuota($cuota->id)->all()));
    }

    // ------------------------------------------------------------------------------------------
    // CA3: PDF
    // ------------------------------------------------------------------------------------------

    /**
     * @return void
     */
    public function test_el_pdf_se_descarga_autenticado_antes_y_despues_de_cobrar(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $factura_id = $this->facturar($cuota, ['importe' => 100000, 'descripcion' => 'Licencia Gestión, cuota 1'])->json('factura.id');
        $this->assertNotNull($factura_id, 'La emisión tiene que devolver la factura.');

        $antes = $this->get('/api/admin/client/' . $this->cliente->id . '/cuota-factura/' . $factura_id . '/pdf');
        $antes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $antes->headers->get('Content-Type'));
        $this->assertSame('%PDF', substr($antes->getContent(), 0, 4));

        $this->postJson('/api/admin/client/' . $this->cliente->id . '/licencias/' . $cuota->id . '/pago', ['monto_pagado' => 100000])->assertStatus(200);

        $despues = $this->get('/api/admin/client/' . $this->cliente->id . '/cuota-factura/' . $factura_id . '/pdf');
        $despues->assertStatus(200);
        $this->assertSame('%PDF', substr($despues->getContent(), 0, 4), 'Después de cobrar la cuota el PDF sigue disponible.');
    }

    /**
     * @return void
     */
    public function test_el_pdf_no_se_ve_desde_otro_cliente_ni_sin_sesion(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $factura_id = $this->facturar($cuota, ['importe' => 100000])->json('factura.id');
        $this->assertNotNull($factura_id);
        $otro = $this->crear_cliente(['afip_cuit' => '30-71886362-3']);

        $this->get('/api/admin/client/' . $otro->id . '/cuota-factura/' . $factura_id . '/pdf')->assertStatus(404);

        $this->app['auth']->forgetGuards();
        $this->get('/api/admin/client/' . $this->cliente->id . '/cuota-factura/' . $factura_id . '/pdf')->assertStatus(401);
    }

    // ------------------------------------------------------------------------------------------
    // CA5: sin cruces, permisos y pertenencia
    // ------------------------------------------------------------------------------------------

    /**
     * @return void
     */
    public function test_sin_sesion_no_se_puede_facturar(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/admin/client/' . $this->cliente->id . '/licencias/' . $cuota->id . '/factura', ['importe' => 100000])->assertStatus(401);

        $this->assertCount(0, $this->arca->solicitudes);
    }

    /**
     * @return void
     */
    public function test_una_cuota_de_otro_cliente_o_sin_venta_es_404_sin_llamar_a_arca(): void
    {
        $control = $this->venta_con_cuotas([100])->first();
        $this->facturar($control, ['importe' => 100])->assertStatus(200);
        $emitidas = count($this->arca->solicitudes);

        $otro = $this->crear_cliente(['afip_cuit' => '30-71886362-3']);
        $ajena = $this->venta_con_cuotas([100000], 'ARS', $otro)->first();
        $suelta = LicenciaCuota::create([
            'client_id' => $this->cliente->id, 'numero' => 1, 'periodo' => '2026-09',
            'monto' => 100000, 'moneda' => 'ARS', 'estado' => 'pendiente',
        ]);

        $this->facturar($ajena, ['importe' => 100000])->assertStatus(404);
        $this->facturar($suelta, ['importe' => 100000])->assertStatus(404);

        $this->assertCount($emitidas, $this->arca->solicitudes);
    }

    /**
     * @return void
     */
    public function test_facturar_una_cuota_no_toca_las_mensualidades(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();

        $this->facturar($cuota, ['importe' => 100000])->assertStatus(200);

        $this->assertSame(0, MensualidadInvoice::where('client_id', $this->cliente->id)->count());
    }

    /**
     * @return void
     */
    public function test_una_cuota_con_factura_no_se_borra_ni_cambia_de_monto_o_moneda(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $this->facturar($cuota, ['importe' => 100000])->assertStatus(200);

        $borrado = $this->deleteJson('/api/admin/client/' . $this->cliente->id . '/licencias/' . $cuota->id);
        $this->assertGreaterThanOrEqual(400, $borrado->getStatusCode());
        $this->assertNotNull(LicenciaCuota::find($cuota->id), 'La cuota con comprobante se conserva.');

        $cambio = $this->putJson('/api/admin/client/' . $this->cliente->id . '/licencias/' . $cuota->id, ['monto' => 5, 'moneda' => 'USD']);
        $this->assertGreaterThanOrEqual(400, $cambio->getStatusCode());
        $this->assertEqualsWithDelta(100000.0, (float) $cuota->fresh()->monto, 0.001);
        $this->assertSame('ARS', $cuota->fresh()->moneda);
    }

    /**
     * @return void
     */
    public function test_el_json_de_la_cuota_marca_la_factura_y_lo_facturable(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();

        $antes = $this->venta_de_la_lista($this->cliente, (int) $cuota->venta_id);
        $this->assertArrayHasKey('facturable', $antes['cuotas'][0]);
        $this->assertArrayHasKey('factura', $antes['cuotas'][0]);
        $this->assertTrue($antes['cuotas'][0]['facturable']);
        $this->assertNull($antes['cuotas'][0]['factura']);

        $this->facturar($cuota, ['importe' => 100000])->assertStatus(200);

        $despues = $this->venta_de_la_lista($this->cliente, (int) $cuota->venta_id);
        $factura = $despues['cuotas'][0]['factura'];
        $this->assertSame('autorizada', $factura['estado']);
        $this->assertSame(1, $factura['punto_venta']);
        $this->assertFalse($factura['afip_produccion']);
        foreach (['id', 'cbte_numero', 'importe_total', 'descripcion', 'cotizacion', 'moneda_cuota', 'cae', 'fecha_comprobante'] as $clave) {
            $this->assertArrayHasKey($clave, $factura);
        }
    }
}
