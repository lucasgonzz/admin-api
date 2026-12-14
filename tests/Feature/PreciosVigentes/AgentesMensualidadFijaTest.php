<?php

namespace Tests\Feature\PreciosVigentes;

use App\Models\Admin;
use App\Models\AdminSetting;
use App\Services\PreciosVigentesSettings;
use Database\Seeders\PreciosAgentesMensualidadFijaSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Misión saldo-mensual-agentes (14/12/2026), plan §2.1.5 y CA6: en Precios Vigentes los paquetes de Agentes
 * (Inicial, Pro, Max) son una MENSUALIDAD FIJA EDITABLE en pesos con un saldo del mes en dólares
 * (`tokens_usd` = 10 / 20 / 40). La mensualidad deja de calcularse con `tokens_usd × cotización × ganancia`:
 * eso era usar un tipo de cambio general para aproximar el precio en pesos.
 *
 * Lo que fijan estas pruebas:
 *  1. Defaults: 10 → $25.000, 20 → $51.000, 40 → $102.000.
 *  2. Cambiar la cotización o la ganancia (que se conservan en el esquema por compatibilidad) NO mueve las
 *     mensualidades.
 *  3. `mensualidad` es un dato editable: 0, negativo o no numérico dan 422 por clave; un valor válido se guarda.
 *  4. Un payload viejo que no trae `mensualidad` conserva la guardada.
 *  5. El endpoint público y el bloque de Martín dicen $ 51.000 y «2 veces los tokens de Inicial» para Pro.
 *  6. El seeder standalone reemplaza los tres paquetes de un contrato guardado viejo una sola vez, sin tocar
 *     el resto, y una segunda corrida no pisa lo que se edite.
 */
class AgentesMensualidadFijaTest extends TestCase
{
    use DatabaseTransactions;

    /** Marca de «ya se aplicó» del seeder standalone. */
    const MARCA = 'precios_agentes_mensualidad_fija_aplicada';

    /**
     * Sin contrato ni marca guardados: la base de testing podría traer valores.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::query()->whereIn('key', [PreciosVigentesSettingsTest::CLAVE, self::MARCA])->delete();
        AdminSetting::flush_memo();

        $admin = Admin::create([
            'name'     => 'Editor de mensualidades fijas',
            'email'    => 'mensualidad-fija-' . uniqid() . '@test.local',
            'password' => bcrypt('secret'),
        ]);
        $this->actingAs($admin, 'sanctum');
    }

    /**
     * @return void
     */
    public function test_los_defaults_son_saldo_y_mensualidad_fija(): void
    {
        $r = $this->getJson(PreciosVigentesSettingsTest::RUTA)->assertStatus(200);

        $this->assertSame([10, 20, 40], array_column($r->json('agentes.paquetes'), 'tokens_usd'));
        $this->assertSame([25000, 51000, 102000], array_column($r->json('agentes.paquetes'), 'mensualidad'));
    }

    /**
     * @return void
     */
    public function test_cambiar_la_cotizacion_o_la_ganancia_no_mueve_las_mensualidades(): void
    {
        $cuerpo = PreciosVigentesSettingsTest::contrato_por_defecto();
        $cuerpo['agentes']['cotizacion_usd']['valor'] = 3000;
        $cuerpo['agentes']['ganancia_porcentaje']     = 50;

        $r = $this->putJson(PreciosVigentesSettingsTest::RUTA, $cuerpo)->assertStatus(200);

        $this->assertSame([25000, 51000, 102000], array_column($r->json('agentes.paquetes'), 'mensualidad'));
        $this->assertSame(3000, $r->json('agentes.cotizacion_usd.valor'), 'La cotización se conserva como dato de referencia.');
        $this->assertSame(50, $r->json('agentes.ganancia_porcentaje'));
    }

    /**
     * @return array<string, array>
     */
    public function mensualidades_invalidas(): array
    {
        return ['cero' => [0], 'negativa' => [-5], 'texto' => ['x'], 'nula' => [null], 'enorme' => [99999999999]];
    }

    /**
     * @dataProvider mensualidades_invalidas
     *
     * @param mixed $invalida
     *
     * @return void
     */
    public function test_una_mensualidad_invalida_da_422_por_clave_y_no_guarda($invalida): void
    {
        $cuerpo = PreciosVigentesSettingsTest::contrato_por_defecto();
        $cuerpo['agentes']['paquetes'][1]['mensualidad'] = $invalida;

        $r = $this->putJson(PreciosVigentesSettingsTest::RUTA, $cuerpo);

        $r->assertStatus(422);
        $this->assertArrayHasKey('agentes.paquetes.pro.mensualidad', $r->json('errors'), json_encode($r->json('errors')));
        $this->assertNull(AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->first());
    }

    /**
     * @return void
     */
    public function test_una_mensualidad_valida_se_guarda_y_la_leen_el_publico_y_martin(): void
    {
        $cuerpo = PreciosVigentesSettingsTest::contrato_por_defecto();
        $cuerpo['agentes']['paquetes'][0]['mensualidad'] = 26500;

        $this->putJson(PreciosVigentesSettingsTest::RUTA, $cuerpo)->assertStatus(200);

        $guardado = json_decode((string) AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->value('value'), true);
        $this->assertSame([26500, 51000, 102000], array_column($guardado['agentes']['paquetes'], 'mensualidad'));

        $this->app['auth']->forgetGuards();
        $publico = $this->getJson('/api/landing/precios')->assertStatus(200);
        $this->assertSame([26500, 51000, 102000], array_column($publico->json('agentes.paquetes'), 'mensualidad'));
    }

    /**
     * Un SPA viejo manda el contrato sin `mensualidad` en los paquetes: lo guardado se conserva.
     *
     * @return void
     */
    public function test_un_payload_viejo_sin_mensualidad_conserva_la_guardada(): void
    {
        $cuerpo = PreciosVigentesSettingsTest::contrato_por_defecto();
        $cuerpo['agentes']['paquetes'][2]['mensualidad'] = 110000;
        $this->putJson(PreciosVigentesSettingsTest::RUTA, $cuerpo)->assertStatus(200);

        $viejo = PreciosVigentesSettingsTest::contrato_por_defecto();
        foreach ($viejo['agentes']['paquetes'] as $i => $paquete) {
            unset($viejo['agentes']['paquetes'][$i]['mensualidad']);
        }
        $viejo['tienda']['mensualidad'] = 25900;

        $r = $this->putJson(PreciosVigentesSettingsTest::RUTA, $viejo)->assertStatus(200);

        $this->assertSame([25000, 51000, 110000], array_column($r->json('agentes.paquetes'), 'mensualidad'));
        $this->assertSame(25900, $r->json('tienda.mensualidad'));
    }

    /**
     * El bloque de Martín: $ 51.000 y «2 veces» para Pro (20 sobre 10), «4 veces» para Max; nunca los USD.
     *
     * @return void
     */
    public function test_el_bloque_de_martin_dice_la_mensualidad_fija_y_las_veces(): void
    {
        $bloque = PreciosVigentesSettings::bloque_para_el_agente();

        $this->assertStringContainsString('Inicial: $25.000 por mes.', $bloque);
        $this->assertStringContainsString('Pro: $51.000 por mes (2 veces los tokens de Inicial).', $bloque);
        $this->assertStringContainsString('Max: $102.000 por mes (4 veces los tokens de Inicial).', $bloque);
        $this->assertStringNotContainsString('USD 20', $bloque);
    }

    /**
     * @return void
     */
    public function test_el_seeder_reemplaza_los_tres_paquetes_del_contrato_viejo_una_sola_vez(): void
    {
        $viejo = PreciosVigentesSettingsTest::contrato_por_defecto();
        $viejo['agentes']['paquetes'] = [
            ['clave' => 'inicial', 'nombre' => 'Inicial', 'tokens_usd' => 10, 'mensualidad' => 20100],
            ['clave' => 'pro', 'nombre' => 'Pro Renombrado', 'tokens_usd' => 30, 'mensualidad' => 60300],
            ['clave' => 'max', 'nombre' => 'Max', 'tokens_usd' => 70, 'mensualidad' => 140700],
        ];
        $viejo['tienda']['mensualidad'] = 31000;
        AdminSetting::set(PreciosVigentesSettingsTest::CLAVE, json_encode($viejo, JSON_UNESCAPED_UNICODE));
        AdminSetting::flush_memo();

        (new PreciosAgentesMensualidadFijaSeeder())->run();
        AdminSetting::flush_memo();

        $guardado = json_decode((string) AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->value('value'), true);
        $this->assertSame([10, 20, 40], array_column($guardado['agentes']['paquetes'], 'tokens_usd'));
        $this->assertSame([25000, 51000, 102000], array_column($guardado['agentes']['paquetes'], 'mensualidad'));
        $this->assertSame('Pro Renombrado', $guardado['agentes']['paquetes'][1]['nombre'], 'El nombre editado se conserva.');
        $this->assertSame(31000, $guardado['tienda']['mensualidad'], 'Lo que no es de Agentes no se toca.');

        // Segunda corrida tras editar: no pisa nada.
        $cuerpo = $this->getJson(PreciosVigentesSettingsTest::RUTA)->json();
        $cuerpo['agentes']['paquetes'][1]['mensualidad'] = 52000;
        $this->putJson(PreciosVigentesSettingsTest::RUTA, $cuerpo)->assertStatus(200);

        (new PreciosAgentesMensualidadFijaSeeder())->run();
        AdminSetting::flush_memo();

        $this->assertSame(52000, $this->getJson(PreciosVigentesSettingsTest::RUTA)->json('agentes.paquetes.1.mensualidad'));
    }

    /**
     * Referencia acordada por Lucas: ganancia 50 % sobre un costo de $1700/USD. Es informativa (no mueve las
     * mensualidades) y la fecha de la cotización no se toca.
     *
     * @return void
     */
    public function test_los_defaults_traen_la_referencia_de_ganancia_50_sobre_1700(): void
    {
        $r = $this->getJson(PreciosVigentesSettingsTest::RUTA)->assertStatus(200);

        $this->assertSame(1700, $r->json('agentes.cotizacion_usd.valor'));
        $this->assertSame(50, $r->json('agentes.ganancia_porcentaje'));
        $this->assertSame('2026-11-20', $r->json('agentes.cotizacion_usd.fecha'), 'La fecha de la cotización no cambia.');
        $this->assertSame([25000, 51000, 102000], array_column($r->json('agentes.paquetes'), 'mensualidad'));
    }

    /**
     * El seeder lleva la referencia sólo si era el default obsoleto (1675 / 20); lo personalizado se respeta y la
     * fecha queda como estaba.
     *
     * @return void
     */
    public function test_el_seeder_actualiza_la_referencia_obsoleta_y_respeta_la_personalizada(): void
    {
        $obsoleto = PreciosVigentesSettingsTest::contrato_por_defecto();
        $obsoleto['agentes']['cotizacion_usd']['valor'] = 1675;
        $obsoleto['agentes']['ganancia_porcentaje']     = 20;
        AdminSetting::set(PreciosVigentesSettingsTest::CLAVE, json_encode($obsoleto, JSON_UNESCAPED_UNICODE));
        AdminSetting::flush_memo();

        (new PreciosAgentesMensualidadFijaSeeder())->run();
        AdminSetting::flush_memo();

        $guardado = json_decode((string) AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->value('value'), true);
        $this->assertSame(1700, $guardado['agentes']['cotizacion_usd']['valor']);
        $this->assertSame(50, $guardado['agentes']['ganancia_porcentaje']);
        $this->assertSame('2026-11-20', $guardado['agentes']['cotizacion_usd']['fecha']);

        // Personalizada: se respeta.
        AdminSetting::query()->where('key', self::MARCA)->delete();
        $propio = PreciosVigentesSettingsTest::contrato_por_defecto();
        $propio['agentes']['cotizacion_usd']['valor'] = 1800;
        $propio['agentes']['ganancia_porcentaje']     = 35;
        AdminSetting::set(PreciosVigentesSettingsTest::CLAVE, json_encode($propio, JSON_UNESCAPED_UNICODE));
        AdminSetting::flush_memo();

        (new PreciosAgentesMensualidadFijaSeeder())->run();
        AdminSetting::flush_memo();

        $guardado = json_decode((string) AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->value('value'), true);
        $this->assertSame(1800, $guardado['agentes']['cotizacion_usd']['valor']);
        $this->assertSame(35, $guardado['agentes']['ganancia_porcentaje']);
    }

    /**
     * El texto de Martín conserva «incluye Agente de WhatsApp» y deja claro que la implementación es aparte del
     * saldo mensual.
     *
     * @return void
     */
    public function test_el_bloque_de_martin_separa_implementacion_y_saldo(): void
    {
        $bloque = PreciosVigentesSettings::bloque_para_el_agente();

        $this->assertStringContainsString('incluye: agente de WhatsApp', $bloque);
        $this->assertStringContainsString('La implementación del Agente personal o del Agente de WhatsApp se paga aparte', $bloque);
        $this->assertStringContainsString('la mensualidad es el saldo del mes', $bloque);
    }

    /**
     * Sin contrato guardado el seeder no inventa uno: rigen los defaults (ya son los nuevos).
     *
     * @return void
     */
    public function test_el_seeder_sin_contrato_guardado_no_escribe_nada(): void
    {
        (new PreciosAgentesMensualidadFijaSeeder())->run();

        $this->assertNull(AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->first());
    }
}
