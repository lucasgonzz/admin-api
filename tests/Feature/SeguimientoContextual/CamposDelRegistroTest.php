<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Respuestas 2 y 3 de Lucas (1/12/2026), CA28: SIN segundo formulario para quien viene de la prueba.
 *
 * Los 20 campos del formulario tradicional se cruzan con lo que el registro de la prueba ya aporta (matriz del informe
 * `20261201-flujo-implementacion-desde-prueba-y-hitos.md`). NINGÚN campo se descarta sin consentimiento de Lucas: lo que no se pide
 * ahora queda marcado `no_se_pide_ahora`, lo que se reúne de a poco `progresivo`, lo que fijó el dueño en su instancia viva
 * `en_la_instancia` (NUNCA se reaplica el user setup sobre ella), lo que sólo corre con pago `solo_con_pago` y lo que ya está `ya_esta`.
 *
 * Contrato que fija el test: `GET claude/implementations/{id}/plan` trae `campos`, una lista de `{campo, estado, fuente, ...}`:
 *  - estado ∈ {ya_esta, en_la_instancia, progresivo, solo_con_pago, no_se_pide_ahora} (jamás `descartado`);
 *  - `company_name` y `email`: `ya_esta` con `tiene_valor` real; `doc_number`: `progresivo` con fuente `arca`; `employees`: `progresivo`
 *    con fuente `conversacion`; `migration_responsible`: `solo_con_pago` con `default` «dueño»; redes, logo y dirección:
 *    `no_se_pide_ahora`; los 11 de configuración operativa: `en_la_instancia`.
 *
 * Decisión declarada: el PLAN (CA28) llama a la dirección `no_se_pide_ahora` y al «domicilio» `progresivo` por ARCA; de los 20 campos del
 * formulario sólo existe `address_company`, así que se fija `no_se_pide_ahora` (literal de CA28); el domicilio de ARCA no es un campo del
 * formulario y no se afirma acá.
 */
class CamposDelRegistroTest extends BaseDelSeguimientoContextual
{
    /** Los 20 campos del formulario tradicional con el estado esperado. */
    const MATRIZ = [
        'doc_number'               => 'progresivo',
        'address_company'          => 'no_se_pide_ahora',
        'logo_url'                 => 'no_se_pide_ahora',
        'facebook'                 => 'no_se_pide_ahora',
        'instagram'                => 'no_se_pide_ahora',
        'price_mode'               => 'en_la_instancia',
        'price_lists'              => 'en_la_instancia',
        'costos_en_dolares'        => 'en_la_instancia',
        'cotizar_precios_en_dolares' => 'en_la_instancia',
        'ventas_en_dolares'        => 'en_la_instancia',
        'stock_mode'               => 'en_la_instancia',
        'deposit_names'            => 'en_la_instancia',
        'apply_iva'                => 'en_la_instancia',
        'ask_quantity'             => 'en_la_instancia',
        'default_cuenta_corriente' => 'en_la_instancia',
        'payment_discounts'        => 'en_la_instancia',
        'employees'                => 'progresivo',
        'migration_responsible'    => 'solo_con_pago',
        'company_name'             => 'ya_esta',
        'email'                    => 'ya_esta',
    ];

    /**
     * Un cliente que viene del registro (con empresa y correo) y su implementación.
     *
     * @return array{0: Client, 1: \App\Models\Implementation}
     */
    private function cliente_del_registro(): array
    {
        $client = $this->crear_cliente('Registro Sintético');
        Client::query()->whereKey($client->id)->update(['company_name' => 'Negocio de Registro Sintético', 'email' => 'registro.sintetico@ejemplo.test']);

        return [$client->fresh(), $this->implementacion_sintetica($client->fresh(), 3, 'acompanamiento')];
    }

    /**
     * Los `campos` del plan indexados por su nombre.
     *
     * @param \App\Models\Implementation $implementation La implementación.
     *
     * @return array<string, array<string, mixed>>
     */
    private function campos_del_plan($implementation): array
    {
        $respuesta = $this->getJson('/api/claude/implementations/' . $implementation->id . '/plan', $this->headers())->assertStatus(200);
        $campos    = [];
        foreach ((array) $respuesta->json('campos') as $campo) {
            $campos[(string) ($campo['campo'] ?? '')] = $campo;
        }

        return $campos;
    }

    /**
     * CA28 (a). El plan trae los 20 campos del formulario tradicional, cada uno con su estado y su fuente, sin ninguno `descartado`.
     *
     * @return void
     */
    public function test_matriz_de_veinte_campos_sin_descartar(): void
    {
        [, $implementation] = $this->cliente_del_registro();

        $campos = $this->campos_del_plan($implementation);

        $this->assertSame(array_keys(self::MATRIZ), array_keys($campos), 'El plan no trae exactamente los 20 campos del formulario tradicional.');
        foreach (self::MATRIZ as $nombre => $estado) {
            $this->assertSame($estado, $campos[$nombre]['estado'] ?? null, 'El estado de ' . $nombre . ' no es ' . $estado . '.');
            $this->assertNotEmpty($campos[$nombre]['fuente'] ?? null, 'El campo ' . $nombre . ' no dice de dónde sale.');
            $this->assertNotSame('descartado', $campos[$nombre]['estado'], 'Se descartó ' . $nombre . ' sin consentimiento de Lucas.');
        }

        $this->assertSame('arca', $campos['doc_number']['fuente']);
        $this->assertSame('conversacion', $campos['employees']['fuente']);
        $this->assertSame('dueño', $campos['migration_responsible']['default'] ?? null);
        $this->assertTrue((bool) ($campos['company_name']['tiene_valor'] ?? false), 'company_name existe en el alta y tiene que figurar con valor.');
        $this->assertTrue((bool) ($campos['email']['tiene_valor'] ?? false), 'email existe en el alta y tiene que figurar con valor.');
    }

    /**
     * CA28 (b). Leer el plan NO escribe nada (la fila del cliente queda idéntica) y NO hay una ruta nueva de user setup: las únicas son
     * las que ya existían (`claude/implementations/{id}/user-setup` y la corrida de user setup del lead).
     *
     * @return void
     */
    public function test_no_escribe(): void
    {
        [$client, $implementation] = $this->cliente_del_registro();
        $antes = (array) DB::table('clients')->where('id', $client->id)->first();

        $this->campos_del_plan($implementation);

        $this->assertSame($antes, (array) DB::table('clients')->where('id', $client->id)->first(), 'Leer el plan escribió en el cliente.');

        $rutas = [];
        foreach (Route::getRoutes() as $ruta) {
            if (preg_match('/user[-_]setup/', $ruta->uri()) === 1) {
                $rutas[] = $ruta->uri();
            }
        }
        foreach ($rutas as $uri) {
            $this->assertTrue(
                preg_match('#^api/claude/implementations/\{id\}/user-setup$#', $uri) === 1 || preg_match('#run-user-setup$#', $uri) === 1,
                'Hay una ruta nueva de user setup: ' . $uri
            );
        }
    }
}
