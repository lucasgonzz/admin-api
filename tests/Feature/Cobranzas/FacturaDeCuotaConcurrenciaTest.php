<?php

namespace Tests\Feature\Cobranzas;

use App\Models\ComerciocityAfipConfig;

/**
 * Idempotencia, intento ambiguo (timeout) y reconciliación de la factura de cuota (misión
 * arca-cuotas-ventas, 9/12/2026): CA4.
 *
 * Con el falso de ARCA en el contenedor (`FalsoEmisorArca`); nada sale a la red. Antes del cambio
 * cada prueba falla en la primera llamada a `POST client/{id}/licencias/{cuotaId}/factura`, que
 * todavía no existe.
 */
class FacturaDeCuotaConcurrenciaTest extends BaseDeFacturaDeCuota
{
    /**
     * Una cuota ARS ya enviada a ARCA con timeout: el intento queda incierto.
     *
     * @param int $monto
     *
     * @return array{0: \App\Models\LicenciaCuota, 1: \Illuminate\Testing\TestResponse}
     */
    protected function cuota_con_timeout(int $monto = 100000): array
    {
        $cuota = $this->venta_con_cuotas([$monto])->first();
        $this->arca->modo = 'timeout';

        $respuesta = $this->facturar($cuota, ['importe' => $monto]);
        $respuesta->assertStatus(200);

        return [$cuota, $respuesta];
    }

    /**
     * @return void
     */
    public function test_el_doble_envio_devuelve_la_factura_original_sin_emitir_otra(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();

        $primera = $this->facturar($cuota, ['importe' => 100000]);
        $segunda = $this->facturar($cuota, ['importe' => 100000]);

        $primera->assertStatus(200);
        $segunda->assertStatus(200);
        $this->assertFalse($primera->json('ya_facturado'));
        $this->assertTrue($segunda->json('ya_facturado'));
        $this->assertSame($primera->json('factura.id'), $segunda->json('factura.id'));
        $this->assertSame($primera->json('factura.cbte_numero'), $segunda->json('factura.cbte_numero'));
        $this->assertCount(1, $this->arca->solicitudes, 'ARCA se consulta una sola vez.');
        $this->assertCount(1, $this->facturas_de_cuota($cuota->id));
    }

    /**
     * @return void
     */
    public function test_un_timeout_deja_el_intento_persistido_con_su_numero_y_antes_de_llamar_a_arca(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $persistidas_al_llamar = null;
        $this->arca->modo = 'timeout';
        $this->arca->al_solicitar = function () use (&$persistidas_al_llamar, $cuota) {
            $persistidas_al_llamar = $this->facturas_de_cuota($cuota->id)->count();
        };

        $respuesta = $this->facturar($cuota, ['importe' => 100000]);

        $respuesta->assertStatus(200);
        $this->assertSame(1, $persistidas_al_llamar, 'El intento se guarda ANTES de hablar con ARCA.');
        $this->assertFalse($respuesta->json('ok'));
        $this->assertTrue($respuesta->json('incierta'));
        $this->assertNotEmpty($respuesta->json('error_message'));
        $this->assertSame('incierta', $respuesta->json('factura.estado'));
        $this->assertSame(101, (int) $respuesta->json('factura.cbte_numero'), 'Número reservado: último autorizado + 1.');
        $this->assertNull($respuesta->json('factura.cae'));
        $this->assertSame('incierta', $respuesta->json('cuota.factura.estado'));

        // Sin filtrar internals: ni SOAP ni trazas en lo que ve el navegador.
        $this->assertStringNotContainsString('cURL error', (string) $respuesta->getContent());
        $this->assertStringNotContainsString('Illuminate', (string) $respuesta->getContent());
    }

    /**
     * @return void
     */
    public function test_reintentar_tras_un_timeout_no_elige_otro_numero_ni_otro_payload(): void
    {
        list($cuota, $primera) = $this->cuota_con_timeout();

        $this->arca->modo = 'autoriza';
        $segunda = $this->facturar($cuota, ['importe' => 100000]);

        $segunda->assertStatus(200);
        $this->assertFalse($segunda->json('ok'), 'Mientras no se verifique el intento original no se emite de nuevo.');
        $this->assertTrue($segunda->json('incierta'));
        $this->assertCount(1, $this->arca->solicitudes);
        $this->assertSame($primera->json('factura.id'), $segunda->json('factura.id'));
        $this->assertSame(101, (int) $segunda->json('factura.cbte_numero'));
        $this->assertCount(1, $this->facturas_de_cuota($cuota->id));
    }

    /**
     * @return void
     */
    public function test_un_intento_ambiguo_bloquea_a_otra_cuota_de_la_misma_serie(): void
    {
        list($cuota) = $this->cuota_con_timeout();
        $otra = $this->venta_con_cuotas([50000])->first();
        $this->arca->modo = 'autoriza';

        $respuesta = $this->facturar($otra, ['importe' => 50000]);

        $this->assertLessThan(500, $respuesta->getStatusCode());
        $this->assertNotTrue($respuesta->json('ok'));
        $this->assertNotEmpty($respuesta->json('error_message'), 'El mensaje explica que hay un intento por verificar.');
        $this->assertCount(1, $this->arca->solicitudes, 'La serie queda trabada hasta verificar el intento original.');
        $this->assertCount(0, $this->facturas_de_cuota($otra->id)->where('estado', 'autorizada'));
    }

    /**
     * @return void
     */
    public function test_verificar_adopta_el_comprobante_autorizado_que_coincide_con_el_intento(): void
    {
        list($cuota, $primera) = $this->cuota_con_timeout();
        $this->arca->consulta = 'coincide';

        $respuesta = $this->postJson('/api/admin/client/' . $this->cliente->id . '/cuota-factura/' . $primera->json('factura.id') . '/reconciliar');

        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('ok'));
        $this->assertFalse($respuesta->json('incierta'));
        $this->assertSame('autorizada', $respuesta->json('factura.estado'));
        $this->assertSame('71234567890123', $respuesta->json('factura.cae'));
        $this->assertSame(101, (int) $respuesta->json('factura.cbte_numero'));
        $this->assertSame('autorizada', $respuesta->json('cuota.factura.estado'));
        $this->assertCount(1, $this->arca->solicitudes, 'Reconciliar consulta, no vuelve a emitir.');
        $this->assertSame(1, $this->arca->consultas);
    }

    /**
     * @return void
     */
    public function test_verificar_sin_respuesta_de_arca_conserva_el_intento_pendiente(): void
    {
        list($cuota, $primera) = $this->cuota_con_timeout();
        $this->arca->consulta = 'sin_respuesta';

        $respuesta = $this->postJson('/api/admin/client/' . $this->cliente->id . '/cuota-factura/' . $primera->json('factura.id') . '/reconciliar');

        $respuesta->assertStatus(200);
        $this->assertFalse($respuesta->json('ok'));
        $this->assertTrue($respuesta->json('incierta'));
        $this->assertNotEmpty($respuesta->json('error_message'));
        $this->assertSame('incierta', $respuesta->json('factura.estado'));
        $this->assertSame(1, $this->arca->consultas);
    }

    /**
     * @return void
     */
    public function test_verificar_con_un_comprobante_que_no_coincide_no_lo_adopta(): void
    {
        list($cuota, $primera) = $this->cuota_con_timeout();
        $this->arca->consulta = 'otro_monto';

        $respuesta = $this->postJson('/api/admin/client/' . $this->cliente->id . '/cuota-factura/' . $primera->json('factura.id') . '/reconciliar');

        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('incierta'));
        $this->assertSame('incierta', $respuesta->json('factura.estado'));
        $this->assertNull($respuesta->json('factura.cae'));
        $this->assertNotEmpty($respuesta->json('error_message'));
    }

    /**
     * @return void
     */
    public function test_si_arca_dice_que_no_existe_se_puede_reenviar_el_mismo_payload_y_numero(): void
    {
        list($cuota, $primera) = $this->cuota_con_timeout();
        $this->arca->consulta = 'inexistente';

        $this->postJson('/api/admin/client/' . $this->cliente->id . '/cuota-factura/' . $primera->json('factura.id') . '/reconciliar')->assertStatus(200);

        $this->arca->modo = 'autoriza';
        $reenvio = $this->facturar($cuota, ['importe' => 100000]);

        $reenvio->assertStatus(200);
        $this->assertTrue($reenvio->json('ok'));
        $this->assertSame('autorizada', $reenvio->json('factura.estado'));
        $this->assertCount(2, $this->arca->solicitudes);
        $this->assertSame($this->detalle_enviado(0)['CbteDesde'], $this->detalle_enviado(1)['CbteDesde']);
        $this->assertEquals($this->detalle_enviado(0)['ImpTotal'], $this->detalle_enviado(1)['ImpTotal']);
        $this->assertEquals($this->detalle_enviado(0)['CbteFch'], $this->detalle_enviado(1)['CbteFch'], 'No cambia la fecha del payload original.');
        $this->assertCount(1, $this->facturas_de_cuota($cuota->id), 'Sigue habiendo una sola fila por cuota y ambiente.');
    }

    /**
     * @return void
     */
    public function test_reconciliar_una_factura_ya_autorizada_es_idempotente(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();
        $factura_id = $this->facturar($cuota, ['importe' => 100000])->json('factura.id');
        $this->assertNotNull($factura_id);

        $respuesta = $this->postJson('/api/admin/client/' . $this->cliente->id . '/cuota-factura/' . $factura_id . '/reconciliar');

        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('ya_facturado'));
        $this->assertSame('autorizada', $respuesta->json('factura.estado'));
        $this->assertCount(1, $this->arca->solicitudes);
    }

    /**
     * @return void
     */
    public function test_reconciliar_la_factura_de_otro_cliente_o_inexistente_es_404(): void
    {
        list($cuota, $primera) = $this->cuota_con_timeout();
        $this->assertSame('incierta', $primera->json('factura.estado'), 'Control: la emisión de la ruta nueva tiene que existir.');
        $otro = $this->crear_cliente(['afip_cuit' => '30-71886362-3']);
        $this->arca->consulta = 'coincide';

        $this->postJson('/api/admin/client/' . $otro->id . '/cuota-factura/' . $primera->json('factura.id') . '/reconciliar')->assertStatus(404);
        $this->postJson('/api/admin/client/' . $this->cliente->id . '/cuota-factura/99999999/reconciliar')->assertStatus(404);

        $this->assertSame(0, $this->arca->consultas);
    }

    /**
     * @return void
     */
    public function test_si_la_serie_cambia_mientras_se_espera_el_lock_no_se_llega_al_emisor(): void
    {
        $cuota = $this->venta_con_cuotas([100000])->first();

        // El lock se adquiere con la serie original; justo antes de correr el trabajo otro proceso
        // cambia el punto de venta fiscal.
        $this->app->bind(\App\Services\Afip\AfipEmisionLock::class, function () {
            return new class extends \App\Services\Afip\AfipEmisionLock {
                public function con_lock(string $nombre, callable $trabajo, int $espera = null): array
                {
                    return parent::con_lock($nombre, function () use ($trabajo) {
                        $config = ComerciocityAfipConfig::current();
                        $config->punto_venta = 2;
                        $config->save();

                        return $trabajo();
                    }, $espera);
                }
            };
        });

        $respuesta = $this->facturar($cuota, ['importe' => 100000]);

        $this->assertNotTrue($respuesta->json('ok'));
        $this->assertStringContainsString('cambió mientras se esperaba el turno de emisión', (string) $respuesta->json('error_message'));
        $this->assertCount(0, $this->arca->solicitudes, 'No se pide el CAE bajo la serie anterior.');
        $this->assertSame(0, $this->arca->consultas);
        $this->assertCount(0, $this->facturas_de_cuota($cuota->id), 'No se reserva ningún número.');
    }
}
