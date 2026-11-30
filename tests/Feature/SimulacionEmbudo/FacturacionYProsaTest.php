<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Services\LeadAiService;

/**
 * Misión simulacion-embudo-perfiles, ronda 8 (cuarta simulación), puntos 5 y 6.
 *
 *  5. Omar #2556: el modelo ignoró la regla del prompt y escribió «Cada venta la facturás sólo si querés hacerlo…». Guarda de código: toda
 *     oración que sugiera vender sin facturar o elegir qué facturar se reemplaza por la frase fija sobre ARCA y el contador.
 *  6. Valeria #2524: el modelo contestó bien en prosa, sin JSON, y el reintento tampoco trajo JSON; salió «Dame un momento…» y escaló. Si
 *     hay prosa utilizable (sin llaves, no vacía, de largo razonable, sin precios) se usa como mensaje, sin acciones y con el estado
 *     sin cambio; si no, sigue el error de siempre.
 */
class FacturacionYProsaTest extends BaseDeLaSimulacionEmbudo
{
    /** La frase fija que reemplaza a lo que sugiere no facturar. */
    private const FRASE_FACTURACION = 'El sistema emite la factura electrónica (ARCA) de lo que vendés; cómo organizar tu facturación lo ves con tu contador.';

    /**
     * La charla prendida y el espía de WhatsApp.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function frases_de_vender_sin_facturar(): array
    {
        return [
            'solo si querés'        => ['Cada venta la facturás sólo si querés hacerlo: si no le ponés punto de venta, la venta queda guardada igual.'],
            'podés no facturar'     => ['Podés no facturar lo que no quieras.'],
            'qué facturás'          => ['Vos decidís qué facturás y qué no.'],
            'no hace falta'         => ['No hace falta facturar todo.'],
            'sin facturar'          => ['Podés vender sin facturar.'],
            'solo si queres'        => ['Facturás solo si queres facturar.'],
            'punto de venta'        => ['Si no le ponés punto de venta, la venta queda guardada igual.'],
        ];
    }

    /**
     * 5. Cada frase se reemplaza por la fija, una sola vez, y el resto del mensaje queda.
     *
     * @dataProvider frases_de_vender_sin_facturar
     *
     * @param string $frase
     *
     * @return void
     */
    public function test_vender_sin_facturar_se_reemplaza_por_la_frase_fija(string $frase): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'y si no quiero facturar todo?');

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia('Se puede, Omar. ' . $frase . ' ¿Cuántos productos manejás?', 'contactado'));

        $texto = (string) $mensaje->content;
        $this->assertSame(1, substr_count($texto, self::FRASE_FACTURACION), 'La frase fija sale una vez: ' . $texto);
        $this->assertStringNotContainsString($frase, $texto);
        $this->assertStringContainsString('¿Cuántos productos manejás?', $texto, 'Lo demás queda.');
    }

    /**
     * 5. CONTROL NEGATIVO: un texto normal sobre ARCA no se toca.
     *
     * @return void
     */
    public function test_un_texto_normal_sobre_arca_no_se_toca(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'facturan con ARCA?');
        $original = 'Sí, el sistema factura con ARCA y emite facturas electrónicas desde la misma venta.';

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia($original, 'contactado'));

        $this->assertSame($original, trim((string) $mensaje->content));
    }

    /**
     * 6. Dos respuestas en prosa, sin JSON: el mensaje es la prosa, el estado no cambia y el lead no se escala.
     *
     * @return void
     */
    public function test_la_prosa_utilizable_se_usa_como_mensaje(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $prosa = 'Sí, se puede integrar con WooCommerce: el stock queda uno solo para el mostrador y para la web. Eso lo ve Juan con vos en la demo.';
        $this->fakear_la_ia_de_compromisos([$prosa, $prosa]);

        $mensaje = app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);

        $this->assertSame(2, $this->llamadas_a_la_ia(), 'El reintento ocurrió.');
        $this->assertStringContainsString('se puede integrar con WooCommerce', (string) $mensaje->content);
        $this->assertNotSame(LeadAiService::MENSAJE_DE_ESPERA_SIN_RESPALDO, (string) $mensaje->content);
        $this->assertSame('contactado', (string) $lead->fresh()->status, 'Estado sin cambio.');
        $this->assertFalse((bool) $lead->fresh()->requiere_intervencion_humana, 'Sin escalada.');
    }

    /**
     * 6. La prosa pasa por las guardas de texto: si habla de no facturar, se reemplaza.
     *
     * @return void
     */
    public function test_la_prosa_pasa_por_las_guardas_de_texto(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $prosa = 'Claro que sí. Podés vender sin facturar si no le ponés punto de venta a la venta. Contame cuántos productos manejás.';
        $this->fakear_la_ia_de_compromisos([$prosa, $prosa]);

        $mensaje = app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);

        $this->assertStringContainsString(self::FRASE_FACTURACION, (string) $mensaje->content);
        $this->assertStringNotContainsString('sin facturar', (string) $mensaje->content);
    }

    /**
     * 6. CONTROLES NEGATIVOS: prosa corta, con llaves o con precios no se usa: sigue el error de siempre tras exactamente 2 pedidos.
     *
     * @return void
     */
    public function test_la_prosa_inutilizable_sigue_fallando(): void
    {
        foreach (['tampoco es json', 'Mirá {esto no cierra y es largo como para parecer una respuesta de verdad al lead', 'El plan Inicial sale $55.900 por mes los primeros meses y después sube.'] as $texto) {
            $lead = $this->lead_en_charla('contactado', 2);
            $this->fakear_la_ia_de_compromisos([$texto, $texto]);

            try {
                app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);
                $this->fail('Con prosa inutilizable tiene que subir el error de siempre: ' . $texto);
            } catch (\RuntimeException $e) {
                $this->assertSame(2, $this->llamadas_a_la_ia());
            }
        }
    }
}
