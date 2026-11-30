<?php

namespace Tests\Feature\Cobranzas;

use Illuminate\Support\Facades\Http;

/**
 * «Traer datos del cliente» en la mensualidad (misión cobranza-sincronia-y-bloqueo, 30/11/2026, CA13).
 *
 * El admin DECIDE lo que se cobra (e-commerce, Mercado Libre, Tienda Nube) y el sistema del cliente
 * INFORMA lo que es suyo (empleados y qué módulos tiene funcionando). Traer nunca pisa una decisión
 * del admin: guarda los empleados (con la fecha en que se trajeron) y muestra lo que el cliente
 * tiene, marcando dónde difiere de lo que se cobra. Antes, el botón copiaba al formulario los tres
 * toggles según el conteo vivo y, si Lucas guardaba, Mercado Libre y Tienda Nube quedaban apagados.
 */
class TraerDatosNoPisaLosModulosTest extends BaseDeCobranzas
{
    /**
     * Cliente con API configurada y las decisiones de cobro de la ficha: e-commerce apagado,
     * Mercado Libre y Tienda Nube prendidos, con 3 empleados cargados.
     *
     * @return \App\Models\Client
     */
    private function cliente_con_decisiones_de_cobro()
    {
        return $this->crear_cliente([
            'api_url'             => 'https://api-traer-datos.test',
            'api_key'             => 'clave-de-prueba',
            'cantidad_empleados'  => 3,
            'tiene_ecommerce'     => false,
            'tiene_mercado_libre' => true,
            'tiene_tienda_nube'   => true,
            'total_mensualidad'   => 15000,
        ]);
    }

    /**
     * Responde el empresa-api con los conteos vivos indicados.
     *
     * @param int $empleados
     * @param int $ecommerce
     * @param int $mercado_libre
     * @param int $tienda_nube
     *
     * @return void
     */
    private function responder_con_conteos(int $empleados, int $ecommerce, int $mercado_libre, int $tienda_nube): void
    {
        $this->fakear_http([
            '*/api/admin-sync/mensualidad-info*' => Http::response([
                'conteos' => [
                    'empleados'     => $empleados,
                    'ecommerce'     => $ecommerce,
                    'mercado_libre' => $mercado_libre,
                    'tienda_nube'   => $tienda_nube,
                ],
            ], 200),
        ]);
    }

    /**
     * CA13 (H1): el botón guarda los empleados y la fecha en que se trajeron, y NO toca los tres
     * toggles que decidió el admin aunque el sistema del cliente tenga otra cosa.
     *
     * @return void
     */
    public function test_traer_guarda_empleados_y_no_toca_los_modulos(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_decisiones_de_cobro();
        $this->responder_con_conteos(5, 1, 0, 0);

        $response = $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/sincronizar-empleados');

        $response->assertStatus(200);
        $this->assertTrue($response->json('soportado'));
        $this->assertSame(5, $response->json('cantidad_empleados'));

        $client->refresh();
        $this->assertSame(5, (int) $client->cantidad_empleados);
        $this->assertNotNull($client->cantidad_empleados_traida_at, 'Tiene que quedar la fecha en que se trajeron los empleados.');
        $this->assertFalse((bool) $client->tiene_ecommerce, 'El e-commerce lo decide el admin: traer no lo prende.');
        $this->assertTrue((bool) $client->tiene_mercado_libre, 'Mercado Libre lo decide el admin: traer no lo apaga.');
        $this->assertTrue((bool) $client->tiene_tienda_nube, 'Tienda Nube lo decide el admin: traer no lo apaga.');

        // La respuesta trae el estado completo para que la pantalla se refresque sin otra llamada.
        $this->assertIsArray($response->json('estado'));
        $this->assertSame(5, $response->json('estado.cantidad_empleados'));
        $this->assertNotNull($response->json('estado.cantidad_empleados_traida_at'));
        $this->assertFalse($response->json('estado.tiene_ecommerce'));
        $this->assertTrue($response->json('estado.tiene_mercado_libre'));
        $this->assertTrue($response->json('estado.tiene_tienda_nube'));
    }

    /**
     * CA13: el snapshot informa qué tiene funcionando el sistema del cliente y dónde difiere de lo
     * que se cobra; nada de eso cambia los toggles.
     *
     * @return void
     */
    public function test_informa_lo_que_tiene_el_sistema_y_si_difiere(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_decisiones_de_cobro();
        $this->responder_con_conteos(5, 1, 0, 0);

        $response = $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/sincronizar-empleados');

        $response->assertStatus(200);
        $this->assertSame(
            ['ecommerce' => true, 'mercado_libre' => false, 'tienda_nube' => false],
            $response->json('snapshot.en_el_sistema_del_cliente')
        );
        // Cobra ML y TN que el sistema no tiene, y no cobra el e-commerce que sí tiene: difiere en los tres.
        $this->assertSame(
            ['ecommerce' => true, 'mercado_libre' => true, 'tienda_nube' => true],
            $response->json('snapshot.difiere_de_lo_cobrado')
        );

        // Lo mismo por el botón de sólo-lectura (no guarda nada).
        $solo_lectura = $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/traer-del-cliente');
        $solo_lectura->assertStatus(200);
        $this->assertSame(
            ['ecommerce' => true, 'mercado_libre' => false, 'tienda_nube' => false],
            $solo_lectura->json('en_el_sistema_del_cliente')
        );
        $this->assertSame(
            ['ecommerce' => true, 'mercado_libre' => true, 'tienda_nube' => true],
            $solo_lectura->json('difiere_de_lo_cobrado')
        );
    }

    /**
     * CA13: cuando lo que se cobra coincide con lo que tiene el sistema, no hay diferencia que avisar.
     *
     * @return void
     */
    public function test_sin_diferencia_cuando_coincide_lo_cobrado_con_lo_que_tiene(): void
    {
        $this->admin_logueado();
        $client = $this->crear_cliente([
            'api_url'             => 'https://api-traer-datos.test',
            'api_key'             => 'clave-de-prueba',
            'tiene_ecommerce'     => true,
            'tiene_mercado_libre' => false,
            'tiene_tienda_nube'   => false,
        ]);
        $this->responder_con_conteos(2, 1, 0, 0);

        $response = $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/sincronizar-empleados');

        $response->assertStatus(200);
        $this->assertSame(
            ['ecommerce' => false, 'mercado_libre' => false, 'tienda_nube' => false],
            $response->json('snapshot.difiere_de_lo_cobrado')
        );
    }
}
