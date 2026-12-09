<?php

namespace Tests\Feature\Cobranzas;

use Illuminate\Support\Facades\Http;

/**
 * Ronda 2 de correcciones de la misión cobranza-sincronia-y-bloqueo (30/11/2026), tras la revisión
 * independiente:
 *
 *  - H-A (precio 0): el PUT de la mensualidad ya no exige los precios. Con la clave ausente o null NO se
 *    toca el valor guardado (antes, un cliente sin precio terminaba con precio 0 en el admin y, al
 *    enviar, también en el sistema del cliente). Con un valor se aplica como siempre (compat con un
 *    SPA viejo).
 *  - H-C (el pago bloquea solo): el aviso automático de «Registrar pago» no manda `bloquear_sistema`,
 *    así el pago no bloquea ni desbloquea. El envío manual sí lo manda.
 */
class PreciosNoSePisanYElPagoNoBloqueaTest extends BaseDeCobranzas
{
    /**
     * @return \App\Models\Client Cliente con API configurada y SIN precios cargados.
     */
    private function cliente_sin_precios()
    {
        return $this->crear_cliente([
            'api_url'           => 'https://api-precios-nulos.test',
            'api_key'           => 'clave-de-prueba',
            'precio_plan'       => null,
            'precio_por_cuenta' => null,
        ]);
    }

    /**
     * H-A: PUT sin precios sobre un cliente sin precio → 200 y siguen null.
     *
     * @return void
     */
    public function test_put_sin_precios_deja_null_al_cliente_sin_precio(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_sin_precios();

        $response = $this->putJson('/api/admin/client/' . $client->id . '/mensualidad', [
            'tiene_ecommerce' => false,
        ]);

        $response->assertStatus(200);
        $this->assertNull($response->json('precio_plan'));
        $this->assertNull($response->json('precio_por_cuenta'));

        $client->refresh();
        $this->assertNull($client->precio_plan);
        $this->assertNull($client->precio_por_cuenta);
    }

    /**
     * H-A: precio ausente o null explícito no pisa un precio ya guardado (ni los de módulo).
     *
     * @return void
     */
    public function test_precio_ausente_o_null_no_toca_el_guardado(): void
    {
        $this->admin_logueado();
        $client = $this->crear_cliente(['precio_ecommerce' => 3000]);

        $response = $this->putJson('/api/admin/client/' . $client->id . '/mensualidad', [
            'precio_plan'       => null,
            'precio_ecommerce'  => null,
            'tiene_ecommerce'   => false,
        ]);

        $response->assertStatus(200);
        $client->refresh();
        $this->assertEqualsWithDelta(10000.0, (float) $client->precio_plan, 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $client->precio_por_cuenta, 0.001);
        $this->assertEqualsWithDelta(3000.0, (float) $client->precio_ecommerce, 0.001);
    }

    /**
     * H-A (compat): un PUT con precio, como el de un SPA viejo, se sigue aplicando.
     *
     * @return void
     */
    public function test_put_con_precio_se_aplica(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_sin_precios();

        $response = $this->putJson('/api/admin/client/' . $client->id . '/mensualidad', [
            'precio_plan'       => 12345,
            'precio_por_cuenta' => 500,
        ]);

        $response->assertStatus(200);
        $client->refresh();
        $this->assertEqualsWithDelta(12345.0, (float) $client->precio_plan, 0.001);
        $this->assertEqualsWithDelta(500.0, (float) $client->precio_por_cuenta, 0.001);
        // Un valor inválido sigue siendo un 422.
        $this->putJson('/api/admin/client/' . $client->id . '/mensualidad', ['precio_plan' => 'abc'])->assertStatus(422);
    }

    /**
     * H-A punta a punta: PUT sin precios + «Enviar al sistema del cliente» NO manda precio 0.
     *
     * @return void
     */
    public function test_guardar_sin_precios_y_enviar_no_manda_precio_cero(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_sin_precios();

        $this->putJson('/api/admin/client/' . $client->id . '/mensualidad', ['tiene_ecommerce' => true])->assertStatus(200);

        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response(['ok' => true, 'total_mensualidad' => 0], 200)]);
        $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/actualizar-en-cliente')->assertStatus(200);

        Http::assertSent(function ($request) {
            $datos = $request->data();

            return strpos($request->url(), '/api/admin-sync/mensualidad-update') !== false
                && ! array_key_exists('precio_plan', $datos)
                && ! array_key_exists('precio_por_cuenta', $datos)
                && ($datos['tiene_ecommerce'] ?? null) === true;
        });
    }

    /**
     * H-C: tras un envío manual con bloqueo, un pago no cambia lo que «falta enviar» del bloqueo:
     * el aviso del pago no lo manda, pero tampoco lo olvida.
     *
     * @return void
     */
    public function test_el_pago_no_deja_el_bloqueo_como_pendiente_de_enviar(): void
    {
        $this->admin_logueado();
        $client = $this->crear_cliente([
            'api_url'            => 'https://api-precios-nulos.test',
            'api_key'            => 'clave-de-prueba',
            'payment_expired_at' => '2026-09-10',
        ]);
        $this->putJson('/api/admin/client/' . $client->id . '/mensualidad', [
            'precio_plan' => 10000, 'precio_por_cuenta' => 1000,
            'payment_expired_at' => '2026-09-10', 'bloquear_sistema' => true,
        ])->assertStatus(200);

        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response([
            'ok' => true, 'payment_expired_at' => '2026-09-10', 'total_mensualidad' => 12000,
            'bloqueo_aplicado' => true, 'marcas_de_cobro_aplicadas' => true,
        ], 200)]);
        $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/actualizar-en-cliente')->assertStatus(200);

        $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/pagos', [
            'periodo' => '2026-09', 'monto' => 12000, 'cerrar_periodo' => true,
        ])->assertStatus(200);

        $estado = $this->getJson('/api/admin/client/' . $client->id . '/mensualidad');
        $this->assertNotContains('bloquear_sistema', $estado->json('cambios_sin_enviar'));
        $this->assertTrue($estado->json('bloqueo_en_cliente'));
    }
}
