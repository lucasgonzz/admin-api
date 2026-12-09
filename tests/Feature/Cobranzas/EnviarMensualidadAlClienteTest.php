<?php

namespace Tests\Feature\Cobranzas;

use App\Models\Client;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * «Enviar al sistema del cliente» de la mensualidad (misión cobranza-sincronia-y-bloqueo,
 * 30/11/2026, CA16 a CA19).
 *
 * El envío manda TODAS las decisiones del admin (fecha, módulos que se cobran, bloqueo y precios) y
 * devuelve qué quedó aplicado. Lo que esta clase protege:
 *
 *  1. El payload: toggles y bloqueo van siempre; la fecha y los precios que el admin NO tiene se
 *     omiten (antes se cortaba el envío por la fecha y se mandaba 0 como precio, pisando el real).
 *  2. La confirmación: si el sistema del cliente es viejo no confirma el bloqueo, y el admin no puede
 *     dar por bloqueado a un cliente que no lo está.
 *  3. Los motivos de falla (H2/H3/H8): con `retries = 2` (el valor de producción) Laravel 8.83 lanza
 *     una excepción ante cualquier respuesta no-2xx, así que el 404 «versión anterior» nunca se
 *     detectaba y un 422 se reintentaba inútilmente. Un 4xx se pide UNA sola vez.
 *  4. El estado: qué cambios guardados todavía no se enviaron, y que un intento fallido no pise lo
 *     último que sí se aplicó.
 */
class EnviarMensualidadAlClienteTest extends BaseDeCobranzas
{
    /** Respuesta de un empresa-api con el contrato nuevo (versión 2) que aplicó todo. */
    private function respuesta_de_empresa_nueva(array $extra = []): array
    {
        return array_merge([
            'ok'                           => true,
            'payment_expired_at'           => '2026-10-10',
            'total_mensualidad'            => 16000,
            'version_contrato_mensualidad' => 2,
            'bloqueo_aplicado'             => true,
            'marcas_de_cobro_aplicadas'    => true,
            'cobro'                        => ['empleados' => 2, 'tiene_ecommerce' => true, 'tiene_mercado_libre' => true, 'tiene_tienda_nube' => false],
        ], $extra);
    }

    /**
     * Cliente con empresa-api configurada, fecha de próximo pago y los módulos que se cobran.
     *
     * @param array<string, mixed> $atributos
     *
     * @return Client
     */
    private function cliente_con_api(array $atributos = []): Client
    {
        return $this->crear_cliente(array_merge([
            'api_url'             => 'https://api-enviar-mensualidad.test',
            'api_key'             => 'clave-de-prueba',
            'payment_expired_at'  => '2026-10-10',
            'tiene_ecommerce'     => true,
            'tiene_mercado_libre' => true,
            'tiene_tienda_nube'   => false,
        ], $atributos));
    }

    /**
     * Guarda en el admin (PUT de la mensualidad) lo que el cliente ya tiene, más lo que se pida pisar.
     * Es el camino real del botón «Guardar» y evita escribir columnas nuevas a mano.
     *
     * @param Client               $client
     * @param array<string, mixed> $extra Claves que se suman o pisan en el payload.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function guardar_en_admin(Client $client, array $extra = [])
    {
        $client->refresh();

        $payload = [
            'precio_plan'         => (float) $client->precio_plan,
            'precio_por_cuenta'   => (float) $client->precio_por_cuenta,
            // Un SPA anterior todavía manda los empleados: el PUT los ignora y no tiene que romperse por eso.
            'cantidad_empleados'  => (int) $client->cantidad_empleados,
            'tiene_ecommerce'     => (bool) $client->tiene_ecommerce,
            'tiene_mercado_libre' => (bool) $client->tiene_mercado_libre,
            'tiene_tienda_nube'   => (bool) $client->tiene_tienda_nube,
            'payment_expired_at'  => $client->payment_expired_at ? $client->payment_expired_at->toDateString() : null,
        ];

        $response = $this->putJson('/api/admin/client/' . $client->id . '/mensualidad', array_merge($payload, $extra));
        $response->assertStatus(200);

        return $response;
    }

    /**
     * @param Client $client
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar(Client $client)
    {
        return $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/actualizar-en-cliente');
    }

    /**
     * CA16 (H4): el envío manda los tres toggles y el bloqueo con los valores guardados en el admin.
     *
     * @return void
     */
    public function test_manda_modulos_y_bloqueo(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_api();
        $this->guardar_en_admin($client, ['bloquear_sistema' => true]);
        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response($this->respuesta_de_empresa_nueva(), 200)]);

        $this->enviar($client)->assertStatus(200);

        Http::assertSent(function ($request) {
            $datos = $request->data();

            return strpos($request->url(), '/api/admin-sync/mensualidad-update') !== false
                && $request->method() === 'PUT'
                && ($datos['tiene_ecommerce'] ?? null) === true
                && ($datos['tiene_mercado_libre'] ?? null) === true
                && ($datos['tiene_tienda_nube'] ?? null) === false
                && ($datos['bloquear_sistema'] ?? null) === true
                && ($datos['payment_expired_at'] ?? null) === '2026-10-10';
        });
    }

    /**
     * CA16 (H4): sin precios cargados en el admin NO se manda el precio (antes se mandaba 0 y se le
     * pisaba al cliente el precio real).
     *
     * @return void
     */
    public function test_no_manda_cero_si_no_hay_precio(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_api(['precio_plan' => null, 'precio_por_cuenta' => null]);
        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response($this->respuesta_de_empresa_nueva(), 200)]);

        $this->enviar($client)->assertStatus(200);

        Http::assertSent(function ($request) {
            $datos = $request->data();

            return strpos($request->url(), '/api/admin-sync/mensualidad-update') !== false
                && ! array_key_exists('precio_plan', $datos)
                && ! array_key_exists('precio_por_cuenta', $datos);
        });
    }

    /**
     * CA16: sin fecha de próximo pago en el admin el envío NO se corta: va igual, sin esa clave.
     *
     * @return void
     */
    public function test_envia_sin_fecha(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_api(['payment_expired_at' => null]);
        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response($this->respuesta_de_empresa_nueva(), 200)]);

        $response = $this->enviar($client);

        $response->assertStatus(200);
        $this->assertTrue($response->json('soportado'), 'Sin fecha igual se manda lo demás.');

        Http::assertSent(function ($request) {
            $datos = $request->data();

            return strpos($request->url(), '/api/admin-sync/mensualidad-update') !== false
                && ! array_key_exists('payment_expired_at', $datos)
                && ($datos['tiene_ecommerce'] ?? null) === true;
        });
    }

    /**
     * CA16: el aviso automático de «Registrar pago» (adelanto de la fecha) manda fecha, precios y
     * módulos, pero NO toca el bloqueo: el pago no bloquea ni desbloquea (P4). Cambio de especificación
     * decidido por el Coordinador tras la revisión independiente: antes la aserción exigía el bloqueo.
     *
     * @return void
     */
    public function test_registrar_pago_manda_modulos_pero_no_toca_el_bloqueo(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_api(['payment_expired_at' => '2026-09-10']);
        $this->guardar_en_admin($client, ['bloquear_sistema' => true]);
        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response($this->respuesta_de_empresa_nueva(['payment_expired_at' => '2026-10-10']), 200)]);

        $response = $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/pagos', [
            'periodo'        => '2026-09',
            'monto'          => 12000,
            'cerrar_periodo' => true,
        ]);

        $response->assertStatus(200);
        $this->assertTrue($response->json('periodo.vencimiento_avanzado.sincronizado'));

        Http::assertSent(function ($request) {
            $datos = $request->data();

            return strpos($request->url(), '/api/admin-sync/mensualidad-update') !== false
                && ($datos['tiene_ecommerce'] ?? null) === true
                && ($datos['tiene_mercado_libre'] ?? null) === true
                && ! array_key_exists('bloquear_sistema', $datos);
        });
    }

    /**
     * CA17 (H6): con la respuesta nueva de empresa, el envío devuelve qué quedó aplicado y lo asienta
     * como último envío aplicado (el estado lo muestra y no hay cambios pendientes).
     *
     * @return void
     */
    public function test_confirmacion_de_empresa_nueva(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_api();
        $this->guardar_en_admin($client, ['bloquear_sistema' => true]);
        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response($this->respuesta_de_empresa_nueva(), 200)]);

        $response = $this->enviar($client);

        $response->assertStatus(200);
        $this->assertTrue($response->json('soportado'));
        $this->assertTrue($response->json('aplicado.bloqueo'));
        $this->assertTrue($response->json('aplicado.marcas_de_cobro'));
        $this->assertEqualsWithDelta(16000.0, (float) $response->json('aplicado.total_mensualidad'), 0.001);
        $this->assertSame([], $response->json('avisos'));
        $this->assertNotNull($response->json('enviado_at'));
        $this->assertTrue($response->json('enviado.bloquear_sistema'));

        $this->assertNotNull($client->fresh()->mensualidad_enviado, 'Un envío aplicado queda asentado.');

        $this->assertTrue($response->json('estado.bloqueo_en_cliente'));
        $this->assertFalse($response->json('estado.nunca_se_envio'));
        $this->assertSame([], $response->json('estado.cambios_sin_enviar'));
    }

    /**
     * CA17 (R4, matriz de compatibilidad): un empresa-api viejo no conoce el bloqueo y contesta sin
     * `bloqueo_aplicado`. El envío es «soportado» (la fecha y los precios sí se aplicaron) pero el
     * admin NO puede afirmar que el cliente quedó bloqueado: lo avisa.
     *
     * @return void
     */
    public function test_empresa_vieja_no_confirma_bloqueo(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_api();
        $this->guardar_en_admin($client, ['bloquear_sistema' => true]);
        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response([
            'ok'                 => true,
            'payment_expired_at' => '2026-10-10',
            'total_mensualidad'  => 13000,
        ], 200)]);

        $response = $this->enviar($client);

        $response->assertStatus(200);
        $this->assertTrue($response->json('soportado'));
        $this->assertNull($response->json('aplicado.bloqueo'), 'Sin confirmación no se dice ni true ni false.');
        $this->assertNull($response->json('aplicado.marcas_de_cobro'));
        $this->assertNotEmpty($response->json('avisos'));
        $this->assertStringContainsStringIgnoringCase('bloqueo', implode(' ', $response->json('avisos')));
        $this->assertNull($response->json('estado.bloqueo_en_cliente'));
    }

    /**
     * CA18 (H2/H3/H8): con los reintentos de producción (`retries = 2`), cada falla sale con su
     * motivo, en «traer» y en «enviar».
     *
     * @return void
     */
    public function test_motivos_con_reintentos_de_produccion(): void
    {
        config(['services.client_api.retries' => 2]);
        $this->admin_logueado();

        $casos = [
            'traer'  => ['url' => 'mensualidad/traer-del-cliente', 'ruta' => '*/api/admin-sync/mensualidad-info*'],
            'enviar' => ['url' => 'mensualidad/actualizar-en-cliente', 'ruta' => '*/api/admin-sync/mensualidad-update*'],
        ];

        foreach ($casos as $nombre => $caso) {
            $client = $this->cliente_con_api();
            $url = '/api/admin/client/' . $client->id . '/' . $caso['url'];

            // 404: la versión del cliente todavía no tiene el endpoint.
            $this->fakear_http([$caso['ruta'] => Http::response(['message' => 'Not Found'], 404)]);
            $respuesta = $this->postJson($url);
            $this->assertFalse($respuesta->json('soportado'), $nombre . ' 404');
            $this->assertSame('version_anterior', $respuesta->json('motivo'), $nombre . ' 404');
            $this->assertFalse($respuesta->json('reintentable'), $nombre . ' 404');
            $this->assertStringNotContainsString('HTTP request returned', (string) $respuesta->json('error'), $nombre . ' 404');

            // 401: la clave del cliente no coincide.
            $this->fakear_http([$caso['ruta'] => Http::response(['error' => 'unauthorized'], 401)]);
            $respuesta = $this->postJson($url);
            $this->assertFalse($respuesta->json('soportado'), $nombre . ' 401');
            $this->assertSame('clave_invalida', $respuesta->json('motivo'), $nombre . ' 401');
            $this->assertFalse($respuesta->json('reintentable'), $nombre . ' 401');

            // 422: el cliente rechazó un dato; el mensaje nombra el campo.
            $this->fakear_http([$caso['ruta'] => Http::response([
                'message' => 'The given data was invalid.',
                'errors'  => ['precio_plan' => ['The precio plan must be a number.']],
            ], 422)]);
            $respuesta = $this->postJson($url);
            $this->assertFalse($respuesta->json('soportado'), $nombre . ' 422');
            $this->assertSame('datos_invalidos', $respuesta->json('motivo'), $nombre . ' 422');
            $this->assertFalse($respuesta->json('reintentable'), $nombre . ' 422');
            $this->assertStringContainsStringIgnoringCase('precio del plan', (string) $respuesta->json('error'), $nombre . ' 422');

            // 500: falla del cliente, se puede volver a intentar.
            $this->fakear_http([$caso['ruta'] => Http::response(['message' => 'Server Error'], 500)]);
            $respuesta = $this->postJson($url);
            $this->assertFalse($respuesta->json('soportado'), $nombre . ' 500');
            $this->assertSame('error_del_cliente', $respuesta->json('motivo'), $nombre . ' 500');
            $this->assertTrue($respuesta->json('reintentable'), $nombre . ' 500');

            // Sin conexión (timeout, DNS): también reintentable.
            $this->fakear_http([$caso['ruta'] => function () {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }]);
            $respuesta = $this->postJson($url);
            $this->assertFalse($respuesta->json('soportado'), $nombre . ' conexión');
            $this->assertSame('sin_conexion', $respuesta->json('motivo'), $nombre . ' conexión');
            $this->assertTrue($respuesta->json('reintentable'), $nombre . ' conexión');
        }
    }

    /**
     * CA18 (H8): un 4xx es una respuesta definitiva del cliente: se pide UNA sola vez, sin reintentos,
     * en «traer» y en «enviar».
     *
     * @return void
     */
    public function test_422_no_se_reintenta(): void
    {
        config(['services.client_api.retries' => 2]);
        $this->admin_logueado();
        $client = $this->cliente_con_api();

        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response([
            'message' => 'The given data was invalid.',
            'errors'  => ['payment_expired_at' => ['The payment expired at is not a valid date.']],
        ], 422)]);
        $this->enviar($client)->assertStatus(200);
        Http::assertSentCount(1);

        $this->fakear_http(['*/api/admin-sync/mensualidad-info*' => Http::response([
            'message' => 'The given data was invalid.',
            'errors'  => ['user_id' => ['invalid']],
        ], 422)]);
        $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/traer-del-cliente')->assertStatus(200);
        Http::assertSentCount(1);
    }

    /**
     * CA19 (H5 backend): después de un envío aplicado, un cambio guardado en el admin queda marcado
     * como «guardado sin enviar»; antes de cualquier envío, «nunca se envió».
     *
     * @return void
     */
    public function test_cambios_sin_enviar(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_api();
        $url_estado = '/api/admin/client/' . $client->id . '/mensualidad';

        $antes = $this->getJson($url_estado);
        $this->assertTrue($antes->json('nunca_se_envio'));
        $this->assertSame([], $antes->json('cambios_sin_enviar'), 'Sin envíos no hay contra qué comparar.');

        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response($this->respuesta_de_empresa_nueva(), 200)]);
        $this->enviar($client)->assertStatus(200);

        $enviado = $this->getJson($url_estado);
        $this->assertFalse($enviado->json('nunca_se_envio'));
        $this->assertSame([], $enviado->json('cambios_sin_enviar'));

        $cambiado = $this->guardar_en_admin($client, ['payment_expired_at' => '2026-11-10']);
        $this->assertSame(['payment_expired_at'], $cambiado->json('cambios_sin_enviar'));
        $this->assertSame(['payment_expired_at'], $this->getJson($url_estado)->json('cambios_sin_enviar'));
    }

    /**
     * CA19: un intento fallido queda registrado como último envío pero NO pisa lo último que sí se
     * aplicó (de eso depende «qué falta enviar» y si el cliente está bloqueado).
     *
     * @return void
     */
    public function test_intento_fallido_no_pisa_lo_enviado(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_api();
        $this->guardar_en_admin($client, ['bloquear_sistema' => true]);

        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response($this->respuesta_de_empresa_nueva(), 200)]);
        $this->enviar($client)->assertStatus(200);
        $enviado_antes = $client->fresh()->mensualidad_enviado;
        $this->assertNotNull($enviado_antes);

        $this->fakear_http(['*/api/admin-sync/mensualidad-update*' => Http::response(['message' => 'Server Error'], 500)]);
        $fallido = $this->enviar($client);
        $fallido->assertStatus(200);
        $this->assertFalse($fallido->json('soportado'));

        $this->assertEquals($enviado_antes, $client->fresh()->mensualidad_enviado, 'Lo último aplicado no se pisa con un intento fallido.');

        $estado = $this->getJson('/api/admin/client/' . $client->id . '/mensualidad');
        $this->assertFalse($estado->json('ultimo_envio.soportado'));
        $this->assertSame('error_del_cliente', $estado->json('ultimo_envio.motivo'));
        $this->assertTrue($estado->json('bloqueo_en_cliente'), 'El bloqueo confirmado antes sigue siendo lo último que se sabe.');
        $this->assertSame([], $estado->json('cambios_sin_enviar'));
    }
}
