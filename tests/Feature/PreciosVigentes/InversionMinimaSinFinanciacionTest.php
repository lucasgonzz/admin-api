<?php

namespace Tests\Feature\PreciosVigentes;

use App\Models\AdminSetting;
use App\Services\PreciosVigentesSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Martín habla de «inversión mínima» y no de financiación (misión diagnosticos-admin-y-campana, parte admin `diagnostico-ajustes`,
 * criterios CA8 y CA9 del PLAN).
 *
 * Lo pedido por Lucas (11/12/2026): «La financiación y las cuotas sólo se las ofrezco en llamada en caso de que lo necesiten, de momento
 * sólo quiero que se les diga que la inversión mínima es de 400 USD». Hasta hoy el bloque de precios de Martín decía «para arrancar alcanza
 * con $X», «ya podemos empezar a trabajar» y «el resto de la implementación se paga junto con la mensualidad siguiente a la entrega»:
 * insinúa un anticipo y un pago del resto en cuotas. Ahora la frase sigue a la fuente en dólares (`para_arrancar_usd`) con los pesos de hoy
 * entre paréntesis, y le prohíbe ofrecer cuotas, financiación o formas de pago (eso lo ve Lucas en la reunión).
 *
 * Hoy están EN ROJO: el bloque todavía dice «para arrancar alcanza con».
 */
class InversionMinimaSinFinanciacionTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave del interruptor del modo «prueba y reunión». */
    private const KEY_PYR = 'lead_whatsapp_prueba_y_reunion_activa';

    /**
     * Deja la base sin la fuente guardada y el modo PyR apagado (la guía de la rama «sin PyR» es la que se mira).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->delete();
        AdminSetting::set(self::KEY_PYR, '0');
        AdminSetting::flush_memo();
    }

    /**
     * Guarda la oferta con un monto fijo «para arrancar» de $628.400 por el servicio real (la misma validación que el PUT).
     *
     * @param array<string, mixed> $cambios Cambios sobre `implementaciones` (se mezclan a nivel de clave).
     *
     * @return void
     */
    private function guardar_la_oferta(array $cambios = []): void
    {
        $implementaciones = array_merge([
            'items' => [
                ['clave' => 'gestion', 'nombre' => 'Sistema de gestión', 'precio' => 1885200],
                ['clave' => 'tienda', 'nombre' => 'Tienda online', 'precio' => 628400],
                ['clave' => 'agentes', 'nombre' => 'Agente personal', 'precio' => 628400],
                ['clave' => 'agentes_full', 'nombre' => 'Agente de WhatsApp', 'precio' => 628400],
            ],
            'tres_juntos'   => ['descuento_porcentaje' => 0],
            'para_arrancar' => 628400,
        ], $cambios);

        PreciosVigentesSettings::persist_from_request(['implementaciones' => $implementaciones], null);
        AdminSetting::flush_memo();
    }

    /**
     * Separa el bloque en lo de antes de la guía de precios y la guía.
     *
     * @param string $bloque Bloque completo para Martín.
     *
     * @return array{0: string, 1: string} Parte de arriba y guía «CUANDO EL LEAD PREGUNTA PRECIOS».
     */
    private function partir_en_guia(string $bloque): array
    {
        $inicio = strpos($bloque, 'CUANDO EL LEAD PREGUNTA PRECIOS');
        $this->assertNotFalse($inicio, 'El bloque trae la guía de pregunta de precio.');

        return [substr($bloque, 0, (int) $inicio), substr($bloque, (int) $inicio)];
    }

    /**
     * Afirma que un texto contiene la aguja sin volcar el texto entero en la falla.
     *
     * @param string $aguja   Lo que tiene que estar.
     * @param string $texto   Texto largo.
     * @param string $mensaje Explicación de la falla.
     *
     * @return void
     */
    private function assertTextoContiene(string $aguja, string $texto, string $mensaje): void
    {
        $this->assertTrue(strpos($texto, $aguja) !== false, $mensaje . ' (falta «' . $aguja . '»)');
    }

    /**
     * Afirma que un texto NO contiene la aguja sin volcar el texto entero en la falla.
     *
     * @param string $aguja   Lo que no tiene que estar.
     * @param string $texto   Texto largo.
     * @param string $mensaje Explicación de la falla.
     *
     * @return void
     */
    private function assertTextoNoContiene(string $aguja, string $texto, string $mensaje): void
    {
        $this->assertTrue(strpos($texto, $aguja) === false, $mensaje . ' (sobra «' . $aguja . '»)');
    }

    /**
     * CA8. Con el «para arrancar» de $628.400 (y los USD 400 por defecto), el encabezado y el paso 2 de la guía dicen «inversión mínima es de
     * USD 400 (hoy $628.400)»; el bloque y el paso 5 prohíben ofrecer cuotas, financiación y formas de pago y mandan a Lucas, el dueño, en
     * la reunión; ya no están «ya podemos empezar a trabajar», «para arrancar alcanza», «mensualidad siguiente a la entrega» ni «El resto de
     * la implementación»; y la guía conserva sus seis pasos numerados (`"\n6. "`).
     *
     * @return void
     */
    public function test_bloque_y_guia_dicen_inversion_minima_sin_financiacion(): void
    {
        $this->guardar_la_oferta();

        $bloque = PreciosVigentesSettings::bloque_para_el_agente();
        list($arriba, $guia) = $this->partir_en_guia($bloque);

        $frase = 'inversión mínima es de USD 400 (hoy $628.400)';
        $this->assertTextoContiene($frase, $arriba, 'El encabezado de la implementación dice la inversión mínima.');
        $this->assertTextoContiene("\n2. Decile que la " . $frase . '.', $guia, 'El paso 2 de la guía dice la inversión mínima.');

        $this->assertTextoContiene('No ofrezcas cuotas, financiación ni formas de pago', $arriba, 'El bloque prohíbe ofrecer cuotas y financiación.');
        $this->assertTextoContiene('No ofrezcas cuotas, financiación ni formas de pago', $guia, 'El paso 5 de la guía también.');
        $this->assertTextoContiene('lo ve Lucas, el dueño, en la reunión', $arriba, 'Si el lead pregunta, eso lo ve Lucas en la reunión (bloque).');
        $this->assertTextoContiene('lo ve Lucas, el dueño, en la reunión', $guia, 'Si el lead pregunta, eso lo ve Lucas en la reunión (guía).');

        foreach (['ya podemos empezar a trabajar', 'para arrancar alcanza', 'mensualidad siguiente a la entrega', 'El resto de la implementación'] as $frase_vieja) {
            $this->assertTextoNoContiene($frase_vieja, $bloque, 'Ya no se insinúa un anticipo ni un pago del resto.');
        }

        $this->assertTextoContiene("\n6. ", $guia, 'La guía sigue teniendo seis pasos numerados.');
        $this->assertSame(6, preg_match_all('/\n[1-6]\. /', $guia), 'Seis pasos, ni más ni menos.');
    }

    /**
     * CA9. La frase sigue a la fuente en dólares: con `para_arrancar_usd` = 500 dice «USD 500 (hoy $628.400)»; con `para_arrancar_usd`
     * vacío (null) dice «inversión mínima es de $628.400» y no menciona dólares en esa frase.
     *
     * @return void
     */
    public function test_la_frase_sigue_a_la_fuente_en_dolares(): void
    {
        /* Con 500 dólares guardados. */
        $this->guardar_la_oferta(['para_arrancar_usd' => 500]);
        $con_500 = PreciosVigentesSettings::bloque_para_el_agente();
        $this->assertTextoContiene('inversión mínima es de USD 500 (hoy $628.400)', $con_500, 'Sigue a `para_arrancar_usd`.');
        $this->assertTextoNoContiene('inversión mínima es de USD 400', $con_500, 'Ya no queda el 400 de antes.');

        /* Sin monto en dólares: sólo los pesos. */
        $this->guardar_la_oferta(['para_arrancar_usd' => null]);
        $sin_usd = PreciosVigentesSettings::bloque_para_el_agente();
        $this->assertTextoContiene('inversión mínima es de $628.400', $sin_usd, 'Sin dólares, la frase lleva sólo los pesos.');
        $this->assertTextoNoContiene('inversión mínima es de USD', $sin_usd, 'Y no habla de dólares.');
    }
}
