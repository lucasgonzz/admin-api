<?php

namespace Tests\Feature\Cobranzas;

use App\Models\Client;

/**
 * Check «Bloquear sistema» de la mensualidad y empleados de sólo lectura (misión
 * cobranza-sincronia-y-bloqueo, 30/11/2026, CA14 y CA15).
 *
 * - La cantidad de empleados es un dato que viene del sistema del cliente: no se edita desde el
 *   admin. El PUT de la mensualidad ya no la exige y, si un SPA viejo en caché la manda, se ignora.
 * - `bloquear_sistema` se guarda con el criterio de `no_paga_mensualidad`: una clave ausente o null
 *   no lo apaga (un SPA anterior no manda la clave), y un valor que no es booleano es un 422.
 */
class BloquearSistemaEnLaMensualidadTest extends BaseDeCobranzas
{
    /**
     * Payload mínimo del PUT de mensualidad (los precios siguen siendo obligatorios). Lleva los 2
     * empleados del cliente por defecto (lo que manda un SPA anterior) para que los tests del bloqueo
     * midan el bloqueo y no la validación de empleados; `test_put_sin_empleados_es_valido` arma el suyo.
     *
     * @param array<string, mixed> $extra Claves que se suman o pisan.
     *
     * @return array<string, mixed>
     */
    private function payload(array $extra = []): array
    {
        return array_merge([
            'precio_plan'       => 10000,
            'precio_por_cuenta' => 1000,
            'cantidad_empleados' => 2,
        ], $extra);
    }

    /**
     * @param Client $client
     *
     * @return string URL del PUT / GET del estado de la mensualidad.
     */
    private function url(Client $client): string
    {
        return '/api/admin/client/' . $client->id . '/mensualidad';
    }

    /**
     * CA14 (H7): mandar `cantidad_empleados: 9` sobre un cliente con 3 no cambia nada: queda en 3
     * y el total sale con 3 (10.000 + 3 × 1.000 = 13.000), no con 9.
     *
     * @return void
     */
    public function test_empleados_no_se_editan_por_put(): void
    {
        $this->admin_logueado();
        $client = $this->crear_cliente(['cantidad_empleados' => 3, 'total_mensualidad' => 13000]);

        $response = $this->putJson($this->url($client), $this->payload(['cantidad_empleados' => 9]));

        $response->assertStatus(200);
        $this->assertSame(3, (int) $response->json('cantidad_empleados'));
        $this->assertEqualsWithDelta(13000.0, (float) $response->json('total_mensualidad'), 0.001);

        $client->refresh();
        $this->assertSame(3, (int) $client->cantidad_empleados, 'Los empleados vienen del sistema: el PUT no los cambia.');
        $this->assertEqualsWithDelta(13000.0, (float) $client->total_mensualidad, 0.001);
    }

    /**
     * CA14: el mismo PUT sin `cantidad_empleados` es válido (antes era un 422 «required»).
     *
     * @return void
     */
    public function test_put_sin_empleados_es_valido(): void
    {
        $this->admin_logueado();
        $client = $this->crear_cliente(['cantidad_empleados' => 3, 'total_mensualidad' => 13000]);

        $response = $this->putJson($this->url($client), ['precio_plan' => 10000, 'precio_por_cuenta' => 1000]);

        $response->assertStatus(200);
        $this->assertSame(3, (int) $response->json('cantidad_empleados'));
    }

    /**
     * CA15: `bloquear_sistema` se guarda con el PUT, en las dos direcciones, y `estado()` lo devuelve.
     *
     * @return void
     */
    public function test_bloquear_sistema_se_guarda(): void
    {
        $this->admin_logueado();
        $client = $this->crear_cliente();

        $prendido = $this->putJson($this->url($client), $this->payload(['bloquear_sistema' => true]));
        $prendido->assertStatus(200);
        $this->assertTrue($prendido->json('bloquear_sistema'));
        $this->assertTrue((bool) $client->fresh()->bloquear_sistema);
        $this->assertTrue($this->getJson($this->url($client))->json('bloquear_sistema'));

        $apagado = $this->putJson($this->url($client), $this->payload(['bloquear_sistema' => false]));
        $apagado->assertStatus(200);
        $this->assertFalse($apagado->json('bloquear_sistema'));
        $this->assertFalse((bool) $client->fresh()->bloquear_sistema);
    }

    /**
     * CA15: una clave ausente o null no apaga el bloqueo (un SPA anterior no manda la clave).
     *
     * @return void
     */
    public function test_clave_ausente_no_apaga(): void
    {
        $this->admin_logueado();
        $client = $this->crear_cliente();
        $this->putJson($this->url($client), $this->payload(['bloquear_sistema' => true]))->assertStatus(200);
        $this->assertTrue((bool) $client->fresh()->bloquear_sistema, 'Precondición: el bloqueo quedó guardado.');

        $sin_clave = $this->putJson($this->url($client), $this->payload());
        $sin_clave->assertStatus(200);
        $this->assertTrue($sin_clave->json('bloquear_sistema'), 'Sin la clave no se apaga.');

        $con_null = $this->putJson($this->url($client), $this->payload(['bloquear_sistema' => null]));
        $con_null->assertStatus(200);
        $this->assertTrue($con_null->json('bloquear_sistema'), 'Con null tampoco se apaga.');
        $this->assertTrue((bool) $client->fresh()->bloquear_sistema);
    }

    /**
     * CA15: un valor que no es booleano es un 422 y no cambia nada.
     *
     * @return void
     */
    public function test_valor_invalido_422(): void
    {
        $this->admin_logueado();
        $client = $this->crear_cliente();

        $response = $this->putJson($this->url($client), $this->payload(['bloquear_sistema' => 'abc']));

        $response->assertStatus(422);
        $this->assertArrayHasKey('bloquear_sistema', $response->json('errors'));
    }

    /**
     * CA15: el listado de Cobranzas trae el bloqueo por cliente (para el badge «bloqueado»).
     *
     * @return void
     */
    public function test_listado_de_cobranzas_trae_el_bloqueo(): void
    {
        $this->admin_logueado();
        $bloqueado = $this->crear_cliente();
        $normal = $this->crear_cliente();
        $this->putJson($this->url($bloqueado), $this->payload(['bloquear_sistema' => true]))->assertStatus(200);

        $response = $this->getJson('/api/admin/cobranzas/mensualidades?meses=2026-09');
        $response->assertStatus(200);

        $filas = [];
        foreach ($response->json('clientes') as $fila) {
            $filas[$fila['id']] = $fila;
        }

        $this->assertArrayHasKey($bloqueado->id, $filas);
        $this->assertArrayHasKey($normal->id, $filas);
        $this->assertTrue($filas[$bloqueado->id]['bloquear_sistema']);
        $this->assertFalse($filas[$normal->id]['bloquear_sistema']);
    }
}
