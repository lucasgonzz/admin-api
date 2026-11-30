<?php

namespace Tests\Feature\PreciosVigentes;

use App\Models\AdminSetting;
use App\Services\PreciosVigentesSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Misión simulacion-embudo-perfiles, unidad U1 (criterios CA1 a CA5 del PLAN): el bloque «PRECIOS VIGENTES» que
 * Martín recibe en cada turno tiene que decir las integraciones, el IVA, el descuento de bienvenida y las condiciones
 * de la implementación (otra mitad y plazo), siempre con las cifras de la fuente del admin y no escritas a mano.
 *
 * Tests de aceptación EN ROJO: el bloque de hoy (`PreciosVigentesSettings::bloque_para_el_agente()`) no tiene esas
 * líneas.
 */
class IntegracionesYCondicionesEnElBloqueTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Deja la base sin la fuente guardada: rigen los valores por defecto del pedido.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::query()->where('key', PreciosVigentesSettings::KEY)->delete();
    }

    /**
     * La línea del bloque que empieza con el prefijo dado (o null si no hay).
     *
     * @param string $bloque  Bloque completo.
     * @param string $prefijo Prefijo de la línea, sin espacios al principio.
     *
     * @return string|null
     */
    private function linea_que_empieza_con(string $bloque, string $prefijo): ?string
    {
        foreach (explode("\n", $bloque) as $linea) {
            if (strpos(ltrim($linea), $prefijo) === 0) {
                return $linea;
            }
        }

        return null;
    }

    /**
     * CA1. Hay una línea «- Integración con Mercado Libre» con el precio de la implementación de gestión; si la
     * implementación se guarda en $700.000, la línea dice $700.000 (la cifra sale de la fuente).
     *
     * @return void
     */
    public function test_linea_de_mercado_libre_sigue_la_fuente(): void
    {
        $linea = $this->linea_que_empieza_con(PreciosVigentesSettings::bloque_para_el_agente(), '- Integración con Mercado Libre');
        $this->assertNotNull($linea, 'El bloque no tiene la línea «- Integración con Mercado Libre».');
        $this->assertStringContainsString('$628.400', $linea, 'Con los valores por defecto la línea dice la implementación de gestión.');

        /* Se cambia la implementación de gestión en la fuente guardada. */
        $contrato = PreciosVigentesSettings::to_array();
        foreach ($contrato['implementaciones']['items'] as $indice => $item) {
            if ($item['clave'] === 'gestion') {
                $contrato['implementaciones']['items'][$indice]['precio'] = 700000;
            }
        }
        AdminSetting::set(PreciosVigentesSettings::KEY, json_encode($contrato, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $linea = $this->linea_que_empieza_con(PreciosVigentesSettings::bloque_para_el_agente(), '- Integración con Mercado Libre');
        $this->assertNotNull($linea, 'La línea de Mercado Libre tiene que seguir existiendo.');
        $this->assertStringContainsString('$700.000', $linea, 'La cifra tiene que salir de la fuente y no estar escrita a mano.');
        $this->assertStringNotContainsString('$628.400', $linea);
    }

    /**
     * CA2. La línea de las integraciones con otras webs nombra WooCommerce y Shopify, dice «se cotiza aparte» y que
     * Juan la cotiza, y NO lleva ninguna cifra.
     *
     * @return void
     */
    public function test_integraciones_se_cotizan_aparte_sin_cifra(): void
    {
        $encontrada = null;
        foreach (explode("\n", PreciosVigentesSettings::bloque_para_el_agente()) as $linea) {
            if (strpos($linea, 'WooCommerce') !== false && strpos($linea, 'Shopify') !== false) {
                $encontrada = $linea;
            }
        }

        $this->assertNotNull($encontrada, 'El bloque no tiene una línea que nombre WooCommerce y Shopify.');
        $this->assertStringContainsString('se cotiza aparte', $encontrada);
        $this->assertStringContainsString('Juan', $encontrada);
        $this->assertStringNotContainsString('$', $encontrada, 'Martín no da un número de la integración: la línea no puede tener cifras.');
    }

    /**
     * CA3. El bloque dice que se factura con factura C y que no se suma IVA.
     *
     * @return void
     */
    public function test_iva_factura_c(): void
    {
        $bloque = PreciosVigentesSettings::bloque_para_el_agente();

        $this->assertStringContainsString('factura C', $bloque);
        $this->assertStringContainsString('no se suma IVA', $bloque);
    }

    /**
     * CA4. Con el descuento de bienvenida por defecto, el bloque dice el par «$A por mes los primeros N meses y después
     * $B» del primer plan (calculado de la fuente, no escrito a mano) y la orden de no presentar la cifra con
     * descuento sola.
     *
     * @return void
     */
    public function test_descuento_dicho_como_bienvenida_y_despues(): void
    {
        $this->assertTrue(PreciosVigentesSettings::hay_descuento_de_bienvenida(), 'Precondición: el default trae descuento de bienvenida.');

        $contrato = PreciosVigentesSettings::to_array();
        $primer_plan = $contrato['gestion']['planes'][0];
        $meses = (int) $contrato['gestion']['descuento_bienvenida']['meses'];
        $con_descuento = PreciosVigentesSettings::formato_pesos(PreciosVigentesSettings::abono_con_descuento((float) $primer_plan['abono']));
        $pleno = PreciosVigentesSettings::formato_pesos((float) $primer_plan['abono']);

        $esperada = $con_descuento . ' por mes los primeros ' . $meses . ' meses y después ' . $pleno;

        $bloque = PreciosVigentesSettings::bloque_para_el_agente();
        $this->assertStringContainsString($esperada, $bloque, 'Falta la frase «' . $esperada . '».');
        $this->assertStringContainsString('Nunca la presentes sola', $bloque);
    }

    /**
     * CA5. Con anticipo del 50 %, el bloque dice que la otra parte se paga con la mensualidad siguiente a la entrega y
     * que la entrega suele llevar 5 días hábiles.
     *
     * @return void
     */
    public function test_otra_mitad_y_plazo_de_entrega(): void
    {
        $this->assertSame(50.0, (float) PreciosVigentesSettings::to_array()['implementaciones']['anticipo_porcentaje'], 'Precondición: anticipo del 50 %.');

        $bloque = PreciosVigentesSettings::bloque_para_el_agente();

        $this->assertStringContainsString('mensualidad siguiente a la entrega', $bloque);
        $this->assertStringContainsString('5 días hábiles', $bloque);
    }
}
