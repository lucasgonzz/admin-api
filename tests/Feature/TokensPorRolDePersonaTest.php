<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Client;
use App\Models\ClientAiTokenUsagePerson;
use App\Services\ClientAiTokensSyncService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\AsistenteWhatsapp\BaseDelCanal;

/**
 * El rol (dueño o empleado) de cada persona en el consumo de tokens de IA (misión asistente-empleados,
 * segunda enmienda, 3/12/2026).
 *
 * Lucas pidió poder ver, desde el admin, cuántos tokens gastó cada negocio y cuánto cada usuario de ese
 * negocio, ahora que los empleados también le hablan al asistente. Casi todo eso ya existía (`personas` y
 * `personas_modelos` del `consumo-ia`, el espejo y la tabla "Por persona" con costo). Lo que se agrega es
 * el campo `rol` de cada persona, de punta a punta:
 *
 *   empresa `consumo-ia` → `ClientAiTokensSyncService` (espeja `rol`) → `ClientAiTokenUsagePerson`
 *   → `GET client/{id}/tokens` (`por_persona[].rol`) → admin-spa.
 *
 * 🔴 **Es un campo opcional y aditivo, y la compatibilidad vale en las dos direcciones.** Un `empresa-api`
 * viejo no lo manda: se espeja igual, con `rol` en null, y el total del negocio no puede cambiar. Un valor
 * que no sea `dueno` ni `empleado` se guarda null: el admin no inventa roles.
 *
 * Hereda de `BaseDelCanal` por su `fakear_http()` (hace `Http::swap()` antes del `fake`, porque
 * `Http::fake()` acumula y gana el primero que matchea).
 */
class TokensPorRolDePersonaTest extends BaseDelCanal
{
    /** Id del dueño en la base del cliente. */
    const DUENO_ID = 3;

    /** Id del empleado en la base del cliente. */
    const EMPLEADO_ID = 7;

    /**
     * Admin logueado por Sanctum: las rutas de lectura viven bajo auth:sanctum.
     *
     * @return Admin
     */
    private function admin_logueado(): Admin
    {
        $admin           = new Admin();
        $admin->name     = 'Admin de tokens';
        $admin->email    = 'tokens-' . Str::random(8) . '@test.local';
        $admin->password = bcrypt('secret');
        $admin->save();

        Sanctum::actingAs($admin);

        return $admin;
    }

    /**
     * Cliente listo para que le pidan el consumo: con ClientApi activa y api_key.
     *
     * @param string $phone Teléfono de la ficha (distinto por cliente cuando hay dos en la misma prueba).
     * @param string $url   URL de su `empresa-api`.
     *
     * @return Client
     */
    private function cliente_consultable(string $phone, string $url): Client
    {
        $client = $this->crear_cliente($phone);
        $this->crear_client_api($client, $url, 'shared_hosting');

        return $client->fresh();
    }

    /**
     * Una fila de `personas` o de `personas_modelos`, con las claves EXACTAS del contrato.
     *
     * 🔴 Los nombres se escriben a mano y no se derivan de ninguna constante del admin: si alguien renombra
     * una clave de un lado, este test se pone en rojo. El `rol` va sólo si se pide (`$rol` distinto de
     * `false`): `false` es "empresa viejo, la clave ni viaja", que no es lo mismo que `null`
     * ("proceso automático, no hubo persona").
     *
     * @param int|null         $auth_user_id Usuario de la base del cliente; null = procesos automáticos.
     * @param string|null      $nombre       Nombre resuelto por el cliente.
     * @param mixed            $rol          'dueno' | 'empleado' | null | cualquier otro valor | false (no viaja).
     * @param array<string, mixed> $extra    Claves a sumar (por ejemplo `proveedor` y `modelo`).
     * @param int              $llamadas     Llamadas.
     * @param int              $input        Tokens de entrada.
     *
     * @return array<string, mixed>
     */
    private function fila_de_persona($auth_user_id, $nombre, $rol, array $extra = [], int $llamadas = 10, int $input = 1000000): array
    {
        $fila = array_merge([
            'fecha'                       => '2026-09-16',
            'auth_user_id'                => $auth_user_id,
            'nombre'                      => $nombre,
            'llamadas'                    => $llamadas,
            'input_tokens'                => $input,
            'output_tokens'               => 0,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
        ], $extra);

        if ($rol !== false) {
            $fila['rol'] = $rol;
        }

        return $fila;
    }

    /**
     * Payload del `consumo-ia` con un dueño, un empleado y los procesos automáticos.
     *
     * El empleado gastó 1.000.000 de tokens de entrada de claude-sonnet-5 → 2,00 USD con la tabla de
     * precios del 17/9/2026 (`config/ia_precios.php`, 2,00 por millón de entrada). El dueño, lo mismo con
     * claude-haiku-4-5 (1,00 por millón). Los procesos automáticos no tienen corte por modelo con precio
     * propio: sólo van en `personas`.
     *
     * @param mixed $rol_dueno    Rol del dueño en el payload.
     * @param mixed $rol_empleado Rol del empleado en el payload.
     * @param mixed $rol_auto     Rol de la fila sin persona.
     *
     * @return array<string, mixed>
     */
    private function payload_de_consumo($rol_dueno, $rol_empleado, $rol_auto): array
    {
        return [
            'user_id'  => 500,
            'desde'    => '2026-09-15',
            'hasta'    => '2026-09-17',
            'dias'     => [[
                'fecha'                       => '2026-09-16',
                'proceso'                     => 'chat_mensaje',
                'proveedor'                   => 'anthropic',
                'modelo'                      => 'claude-sonnet-5',
                'llamadas'                    => 22,
                'input_tokens'                => 2000000,
                'output_tokens'               => 0,
                'cache_creation_input_tokens' => 0,
                'cache_read_input_tokens'     => 0,
            ]],
            'personas' => [
                $this->fila_de_persona(self::DUENO_ID, 'Marta Dueña', $rol_dueno, [], 10, 1000000),
                $this->fila_de_persona(self::EMPLEADO_ID, 'Ana Empleada', $rol_empleado, [], 10, 1000000),
                $this->fila_de_persona(null, null, $rol_auto, [], 2, 50000),
            ],
            'personas_modelos' => [
                $this->fila_de_persona(self::DUENO_ID, 'Marta Dueña', $rol_dueno, ['proveedor' => 'anthropic', 'modelo' => 'claude-haiku-4-5'], 10, 1000000),
                $this->fila_de_persona(self::EMPLEADO_ID, 'Ana Empleada', $rol_empleado, ['proveedor' => 'anthropic', 'modelo' => 'claude-sonnet-5'], 10, 1000000),
            ],
        ];
    }

    /**
     * Pide la pestaña de tokens de un cliente y devuelve `por_persona` indexado por nombre.
     *
     * @param Client $client Cliente.
     *
     * @return array<string, array<string, mixed>>
     */
    private function por_persona_de(Client $client): array
    {
        $respuesta = $this->getJson('/api/admin/client/' . $client->id . '/tokens?desde=2026-09-15&hasta=2026-09-17');

        $respuesta->assertStatus(200);

        $indexado = [];
        foreach ($respuesta->json('por_persona') as $fila) {
            $indexado[$fila['nombre']] = $fila;
        }

        return $indexado;
    }

    /**
     * 🔴 CA19. Con `rol` en el payload, el espejo lo guarda (`dueno`, `empleado` y null para la fila sin
     * persona) y `GET client/{id}/tokens` lo devuelve en cada fila de `por_persona`. El automático va con
     * `rol = null` y `es_automatico = true`; el costo del empleado sigue siendo el de siempre, calculado
     * sobre su corte por modelo.
     *
     * @return void
     */
    public function test_espeja_el_rol_y_lo_devuelve(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_consultable('+5493411230001', 'https://api-con-rol.test');

        $this->fakear_http([
            '*api-con-rol.test*' => Http::response($this->payload_de_consumo('dueno', 'empleado', null), 200),
        ]);

        $resultado = app(ClientAiTokensSyncService::class)->traer_del_cliente($client, '2026-09-15', '2026-09-17');

        $this->assertSame(ClientAiTokensSyncService::ESTADO_SUCCESS, $resultado['estado']);

        /* El espejo: una fila por persona y día, con su rol. */
        $roles = ClientAiTokenUsagePerson::where('client_id', $client->id)
            ->pluck('rol', 'auth_user_id')
            ->all();

        $this->assertSame('dueno', $roles[self::DUENO_ID], 'El rol del dueño se espeja.');
        $this->assertSame('empleado', $roles[self::EMPLEADO_ID], 'El rol del empleado se espeja.');
        $this->assertNull($roles[ClientAiTokenUsagePerson::AUTOMATICO], 'La fila sin persona queda con rol null.');

        /* La lectura: `por_persona[].rol`. */
        $personas = $this->por_persona_de($client);

        $this->assertCount(3, $personas);
        $this->assertSame('dueno', $personas['Marta Dueña']['rol']);
        $this->assertSame('empleado', $personas['Ana Empleada']['rol']);

        $automatico = $personas[ClientAiTokenUsagePerson::ETIQUETA_AUTOMATICO];
        $this->assertArrayHasKey('rol', $automatico);
        $this->assertNull($automatico['rol'], 'Los procesos automáticos no tienen rol.');
        $this->assertTrue($automatico['es_automatico']);

        /* El costo del empleado no cambió: 1.000.000 de entrada de claude-sonnet-5 = 2,00 USD. */
        $this->assertEqualsWithDelta(2.00, $personas['Ana Empleada']['costo_usd'], 0.0001);
        $this->assertSame(10, $personas['Ana Empleada']['llamadas']);
    }

    /**
     * 🔴 CA19. Un `empresa-api` viejo no manda `rol`: se espeja igual, con `rol` null, y el total del negocio
     * es IDÉNTICO al de la misma carga con `rol` (el campo no toca ningún contador). La respuesta es 200 y
     * cada fila de `por_persona` trae la clave `rol` en null, para que admin-spa no tenga que distinguir
     * "ausente" de "sin rol".
     *
     * Dos clientes con los mismos números, uno con el payload nuevo y otro con el viejo.
     *
     * @return void
     */
    public function test_empresa_viejo_sin_rol_mismo_total(): void
    {
        $this->admin_logueado();
        $con_rol = $this->cliente_consultable('+5493411230002', 'https://api-nuevo.test');
        $sin_rol = $this->cliente_consultable('+5493411230003', 'https://api-viejo.test');

        $this->fakear_http([
            '*api-nuevo.test*' => Http::response($this->payload_de_consumo('dueno', 'empleado', null), 200),
            /* `false` = la clave `rol` ni viaja, como en una versión anterior de empresa. */
            '*api-viejo.test*' => Http::response($this->payload_de_consumo(false, false, false), 200),
        ]);

        $servicio = app(ClientAiTokensSyncService::class);
        $this->assertSame(ClientAiTokensSyncService::ESTADO_SUCCESS, $servicio->traer_del_cliente($con_rol, '2026-09-15', '2026-09-17')['estado']);
        $this->assertSame(ClientAiTokensSyncService::ESTADO_SUCCESS, $servicio->traer_del_cliente($sin_rol, '2026-09-15', '2026-09-17')['estado']);

        $total_con_rol = $this->getJson('/api/admin/client/' . $con_rol->id . '/tokens?desde=2026-09-15&hasta=2026-09-17');
        $total_sin_rol = $this->getJson('/api/admin/client/' . $sin_rol->id . '/tokens?desde=2026-09-15&hasta=2026-09-17');

        $total_con_rol->assertStatus(200);
        $total_sin_rol->assertStatus(200);

        $this->assertSame(
            $total_con_rol->json('totales'),
            $total_sin_rol->json('totales'),
            'El rol no puede mover ni un token del total del negocio.'
        );

        /* Se espejó igual, con rol null en las tres filas. */
        $this->assertSame(3, ClientAiTokenUsagePerson::where('client_id', $sin_rol->id)->count());
        $this->assertSame(
            0,
            ClientAiTokenUsagePerson::where('client_id', $sin_rol->id)->whereNotNull('rol')->count(),
            'Sin `rol` en el payload ninguna fila queda con rol.'
        );

        foreach ($total_sin_rol->json('por_persona') as $fila) {
            $this->assertArrayHasKey('rol', $fila, 'Cada fila de por_persona trae la clave rol, aunque sea null.');
            $this->assertNull($fila['rol']);
        }
    }

    /**
     * 🔴 CA19. Un `rol` desconocido (cualquier cosa que no sea `dueno` o `empleado`) se guarda null: el admin
     * no inventa roles. Vale para un texto cualquiera (`x`, `jefe`), para uno vacío y para un valor que ni
     * siquiera es un texto (un entero).
     *
     * @return void
     */
    public function test_rol_desconocido_se_guarda_null(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_consultable('+5493411230004', 'https://api-raro.test');

        $payload = $this->payload_de_consumo('x', 'jefe', 7);
        /* Una cuarta persona con rol vacío. */
        $payload['personas'][] = $this->fila_de_persona(9, 'Sin rol claro', '', [], 1, 1000);

        $this->fakear_http(['*api-raro.test*' => Http::response($payload, 200)]);

        $resultado = app(ClientAiTokensSyncService::class)->traer_del_cliente($client, '2026-09-15', '2026-09-17');

        $this->assertSame(ClientAiTokensSyncService::ESTADO_SUCCESS, $resultado['estado'], 'Un rol raro no tumba la recolección.');

        $filas = ClientAiTokenUsagePerson::where('client_id', $client->id)->get();
        $this->assertCount(4, $filas);

        foreach ($filas as $fila) {
            $this->assertArrayHasKey('rol', $fila->getAttributes(), 'La tabla tiene que tener la columna rol.');
            $this->assertNull($fila->rol, 'El auth_user_id ' . $fila->auth_user_id . ' trae un rol que no es dueno ni empleado: se guarda null.');
        }

        foreach ($this->por_persona_de($client) as $fila) {
            $this->assertArrayHasKey('rol', $fila, 'por_persona tiene que traer la clave rol en cada fila.');
            $this->assertNull($fila['rol']);
        }
    }
}
