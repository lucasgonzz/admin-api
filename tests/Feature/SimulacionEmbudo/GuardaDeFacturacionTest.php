<?php

namespace Tests\Feature\SimulacionEmbudo;

/**
 * Misión simulacion-embudo-perfiles, ronda 9, punto 5: la guarda de facturación reescrita. Trabaja por línea y por oración (conserva saltos
 * de línea, viñetas y la puntuación del resto), reemplaza sólo lo que junta «factur» con una marca de elección u omisión, pone la frase
 * fija UNA vez en el lugar de la primera oración reemplazada, convierte una pregunta con la marca en la frase (sin «?») y nunca deja el
 * mensaje vacío.
 */
class GuardaDeFacturacionTest extends BaseDeLaSimulacionEmbudo
{
    /** La frase fija que reemplaza a lo que sugiere no facturar. */
    private const FRASE = 'El sistema emite la factura electrónica (ARCA) de lo que vendés; cómo organizar tu facturación lo ves con tu contador.';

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
     * Un turno del agente con `$texto`, tras el mensaje `$del_lead`.
     *
     * @param string $texto    Lo que escribe el modelo.
     * @param string $del_lead Lo último que escribió el lead.
     *
     * @return string El contenido que quedó.
     */
    private function contestar(string $texto, string $del_lead = 'y con la facturación cómo es?'): string
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, $del_lead);

        return (string) $this->turno($lead->fresh(), $this->paquete_ia($texto, 'contactado'))->content;
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function oraciones_que_se_reemplazan(): array
    {
        return [
            'control interno'          => ['Lo que no facturás queda para control interno.', 'control interno'],
            'elegís qué ventas'        => ['Vos elegís qué ventas facturar.', 'elegís qué ventas'],
            'remito'                   => ['Si no querés facturar una venta, la cargás como remito.', 'remito'],
            'solo si querés'           => ['Cada venta la facturás sólo si querés hacerlo: si no le ponés punto de venta, la venta queda guardada igual.', 'sólo si querés'],
            'no tenés que facturar'    => ['Sobre facturar: no, no tenés que facturar todo.', 'no tenés que facturar'],
            'lo que vos decidas'       => ['El sistema factura lo que vos decidas, y la venta igual queda registrada.', 'lo que vos decidas'],
            'podés no facturar'        => ['Podés no facturar lo que no quieras.', 'no facturar'],
            'sin facturar'             => ['Podés vender sin facturar.', 'sin facturar'],
        ];
    }

    /**
     * Cada oración con la marca se reemplaza por la frase fija, una sola vez, y el resto del mensaje queda tal cual.
     *
     * @dataProvider oraciones_que_se_reemplazan
     *
     * @param string $oracion
     * @param string $rastro  Lo que no puede quedar en el texto.
     *
     * @return void
     */
    public function test_la_oracion_con_la_marca_se_reemplaza(string $oracion, string $rastro): void
    {
        $texto = $this->contestar('Sí, Omar. ' . $oracion . ' ¿Cuántos productos manejás?');

        $this->assertSame(1, substr_count($texto, self::FRASE), 'La frase fija sale una vez: ' . $texto);
        $this->assertStringNotContainsString($rastro, $texto);
        $this->assertStringContainsString('Sí, Omar.', $texto);
        $this->assertStringContainsString('¿Cuántos productos manejás?', $texto, 'Lo demás queda.');
    }

    /**
     * La paráfrasis de la pasada 5 (Diego #2604): las dos oraciones con la marca dan UNA frase, en el lugar de la primera.
     *
     * @return void
     */
    public function test_la_parafrasis_de_la_pasada_5_da_una_sola_frase(): void
    {
        $texto = $this->contestar('Sobre facturar: no, no tenés que facturar todo. El sistema factura lo que vos decidas, y la venta igual queda registrada con su stock y su caja. ¿Seguimos?');

        $this->assertSame(1, substr_count($texto, self::FRASE), $texto);
        $this->assertStringStartsWith(self::FRASE, $texto, 'En el lugar de la primera oración reemplazada.');
        $this->assertStringContainsString('¿Seguimos?', $texto);
        $this->assertStringNotContainsString('lo que vos decidas', $texto);
    }

    /**
     * «Eso lo manejás vos» como respuesta a una pregunta de facturación (Omar #2614) se reemplaza; con otra pregunta no se toca.
     *
     * @return void
     */
    public function test_eso_lo_manejas_vos_depende_de_la_pregunta(): void
    {
        $texto = $this->contestar('Eso lo manejás vos, Omar.', 'y si no quiero facturar todo?');
        $this->assertSame(self::FRASE, trim($texto));

        $texto = $this->contestar('Eso lo manejás vos, Omar.', 'y cuántos usuarios puedo tener?');
        $this->assertSame('Eso lo manejás vos, Omar.', trim($texto), 'Con otra pregunta no habla de facturar.');
    }

    /**
     * Una pregunta que contiene la marca se reemplaza por la frase, sin signo de pregunta.
     *
     * @return void
     */
    public function test_una_pregunta_con_la_marca_se_reemplaza_sin_signo(): void
    {
        $texto = $this->contestar('Dale. ¿Querés elegir qué ventas facturar?');

        $this->assertStringContainsString(self::FRASE, $texto);
        $this->assertStringNotContainsString('?', $texto);
        $this->assertStringNotContainsString('elegir', $texto);
    }

    /**
     * La lista con viñetas conserva los otros renglones, los saltos de línea y las viñetas.
     *
     * @return void
     */
    public function test_la_lista_conserva_los_otros_renglones(): void
    {
        $texto = $this->contestar("Con el sistema:\n- Factura con ARCA desde la venta\n- Lo que no facturás queda para control interno\n- Controla el stock y la caja");

        $this->assertStringContainsString("Con el sistema:\n- Factura con ARCA desde la venta\n", $texto);
        $this->assertStringContainsString("\n- Controla el stock y la caja", $texto);
        $this->assertSame(1, substr_count($texto, self::FRASE));
        $this->assertStringNotContainsString('control interno', $texto);
        $this->assertCount(4, explode("\n", $texto), 'Las cuatro líneas siguen: ' . $texto);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function oraciones_que_no_se_tocan(): array
    {
        return [
            'ninguna sin facturar' => ['No te queda ninguna venta sin facturar.'],
            'nada sin facturar'    => ['Nada queda sin facturar.'],
            'sale sola'            => ['La factura sale sola al vender.'],
            'A, B o C'             => ['Podés facturar A, B o C.'],
            'ARCA'                 => ['Sí, el sistema factura con ARCA y emite facturas electrónicas desde la misma venta.'],
            'remito a mano'        => ['Sí. El remito lo armás desde la venta en vez de hacerlo a mano en el talonario, y se imprime con tu logo.'],
            'remito en lugar de'   => ['Para el reparto, cada pedido sale con su remito en lugar de la planilla a mano. ¿Cuántos repartidores tenés?'],
        ];
    }

    /**
     * CONTROLES NEGATIVOS: lo que habla de facturar sin sugerir no hacerlo no se toca.
     *
     * @dataProvider oraciones_que_no_se_tocan
     *
     * @param string $oracion
     *
     * @return void
     */
    public function test_lo_que_no_sugiere_no_facturar_no_se_toca(string $oracion): void
    {
        $this->assertSame($oracion, trim($this->contestar($oracion)));
    }

    /**
     * Si todo el mensaje es la oración con la marca, queda la frase fija (nunca vacío).
     *
     * @return void
     */
    public function test_nunca_queda_el_mensaje_vacio(): void
    {
        $this->assertSame(self::FRASE, trim($this->contestar('Podés vender sin facturar.')));
    }
}
