<?php

namespace Tests\Feature\Calificados;

use App\Models\AdminSetting;
use App\Services\LeadEmbudoSeguimientosService;
use App\Services\LeadOfertaDePruebaService;
use App\Services\PreciosVigentesSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Los textos que ofrecían el link de la prueba (misión embudo-prueba-y-reunion-lucas, ronda 2; criterio CA15; §2.5).
 *
 * Con el modo PyR prendido Martín no pasa el link: el seguimiento de quien ya contó su dolor y el último paso de la guía de «¿cuánto sale?»
 * tienen que decir lo nuevo (el que cumple los tres criterios recibe el aviso de que lo contactamos; al que le falta un dato se le
 * pregunta). Con el modo apagado quedan como hoy.
 */
class SeguimientoYPrecioSinLinkTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDeCalificados;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_calificados(true, false);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    /**
     * Guarda la oferta con «para arrancar» (para que rija la guía de «¿cuánto sale?» con el paso 6).
     *
     * @return void
     */
    private function guardar_la_oferta(): void
    {
        PreciosVigentesSettings::persist_from_request(['implementaciones' => [
            'items' => [
                ['clave' => 'gestion', 'nombre' => 'Sistema de gestión', 'precio' => 1885200],
                ['clave' => 'tienda', 'nombre' => 'Tienda online', 'precio' => 628400],
                ['clave' => 'agentes', 'nombre' => 'Agentes (sin el agente de WhatsApp)', 'precio' => 628400],
                ['clave' => 'agentes_full', 'nombre' => 'Agentes Full (con el agente que contesta tu WhatsApp)', 'precio' => 628400],
            ],
            'tres_juntos'   => ['descuento_porcentaje' => 0],
            'para_arrancar' => 628400,
        ]], null);
        AdminSetting::flush_memo();
    }

    /**
     * El paso 6 de la guía de «¿cuánto sale?» (de «6. » hasta el final del bloque de la guía).
     *
     * @return string
     */
    private function paso_seis_de_la_guia(): string
    {
        $bloque = PreciosVigentesSettings::bloque_para_el_agente();
        $inicio = strpos($bloque, "\n6. ");
        $this->assertNotFalse($inicio, 'La guía trae el paso 6.');

        return substr($bloque, (int) $inicio);
    }

    /**
     * CA15. El seguimiento `conversando_22h` de quien ya contó su dolor, en el modo PyR, no ofrece el link ni nombra a Juan: retoma lo que
     * contó y lo invita a contar si quiere resolverlo en las próximas semanas.
     *
     * @return void
     */
    public function test_seguimiento_con_dolor_sin_link(): void
    {
        $lead                 = $this->lead_con_la_bienvenida('contactado');
        $lead->ficha_vendedor = ['dolor' => 'No controlo el stock'];
        $lead->save();

        $texto = LeadEmbudoSeguimientosService::texto_del_paso('conversando_22h', $lead->fresh());

        $this->assertStringContainsString('lo que me contaste', $texto, 'Retoma lo que contó.');
        $this->assertStringNotContainsString('link', mb_strtolower($texto), 'Sin ofrecer el link.');
        $this->assertStringNotContainsString(LeadOfertaDePruebaService::link(), $texto, 'Ni el link textual.');
        $this->assertStringNotContainsString('Juan', $texto, 'Ni a Juan.');
        $this->assertStringContainsString('próximas semanas', $texto, 'Pregunta por el plazo.');
    }

    /**
     * CA15. La guía de «¿cuánto sale?» con el modo PyR: el paso 6 no habla de link y manda a seguir el bloque PRUEBA Y REUNIÓN, con los tres
     * criterios (1 a 6 semanas).
     *
     * @return void
     */
    public function test_guia_para_arrancar_sin_link_en_pyr(): void
    {
        $this->guardar_la_oferta();

        $paso = $this->paso_seis_de_la_guia();

        $this->assertStringNotContainsString('link', mb_strtolower($paso), 'El paso 6 no menciona el link.');
        $this->assertStringContainsString('1 a 6 semanas', $paso, 'Dice el criterio del plazo.');
        $this->assertStringContainsString('PRUEBA Y REUNIÓN', $paso, 'Y manda a seguir el bloque del modo.');
    }

    /**
     * CA15 (regresión). Con el modo apagado el paso 6 queda como hoy: pasa el link de la prueba textual.
     *
     * @return void
     */
    public function test_guia_apagada_igual(): void
    {
        AdminSetting::set(self::$KEY_PYR, '0');
        AdminSetting::flush_memo();
        $this->guardar_la_oferta();

        $paso = $this->paso_seis_de_la_guia();

        $this->assertStringContainsString('pasale el link de la prueba textual', $paso, 'Apagado: igual que hoy.');
        $this->assertStringNotContainsString('1 a 6 semanas', $paso, 'Y sin los criterios nuevos.');
    }
}
