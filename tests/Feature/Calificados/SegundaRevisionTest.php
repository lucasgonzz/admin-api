<?php

namespace Tests\Feature\Calificados;

use App\Models\AdminSetting;
use App\Models\LeadScheduledMessage;
use App\Services\LeadEmbudoSeguimientosService;
use App\Services\LeadFlujoEntradaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Correcciones de la segunda revisión de la ronda 2 (misión embudo-prueba-y-reunion-lucas, 3/12/2026): H2 (los pasos `link_*` programados antes del
 * modo no se envían), H3 (`pidio_demo` solo sobre un lead ya calificado, incluso reclasificado sin plazo) y H4 (la frase de promesa de contacto es
 * precisa: no se toca «te va a llamar la atención»).
 *
 * Hoy están EN ROJO.
 */
class SegundaRevisionTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDeCalificados;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_calificados(true);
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
     * H2. Un paso `link_22h` pendiente, programado con el modo apagado (ronda 1), no se envía con el modo prendido: se cancela en el momento del
     * envío y no sale ningún mensaje.
     *
     * @return void
     */
    public function test_un_paso_del_link_programado_antes_del_modo_no_se_envia(): void
    {
        AdminSetting::set(self::$KEY_PYR, '0');
        AdminSetting::flush_memo();
        $lead = $this->lead_con_la_bienvenida('link_enviado');
        LeadEmbudoSeguimientosService::programar_para_estado($lead->fresh());
        $paso = $this->pasos_de($lead)->where('paso_embudo', 'link_22h')->where('status', LeadScheduledMessage::STATUS_PENDIENTE)->first();
        $this->assertNotNull($paso, 'Precondición: hay un link_22h pendiente.');

        AdminSetting::set(self::$KEY_PYR, '1');
        AdminSetting::flush_memo();
        $espia = $this->espiar_envios();
        $this->despachar_cuando_vence($paso);

        $paso = $paso->fresh();
        $this->assertSame(LeadScheduledMessage::STATUS_CANCELADO, $paso->status, 'El paso se cancela en el envío.');
        $this->assertNotEmpty($paso->canceled_reason, 'Con un motivo.');
        $this->assertSame([], $espia->textos, 'No sale ningún texto.');
        $this->assertSame([], $espia->plantillas, 'Ni plantilla.');
    }

    /**
     * H3. Un lead reclasificado (ficha sellada, sin plazo) que manda `{"pidio_demo": true}` solo: marca la demo, suma «Pidió demo.» a su tarjeta y
     * recibe el aviso de la demo una vez, sin volver a validar los tres criterios. La reclasificación guardó los empleados que sabía.
     *
     * @return void
     */
    public function test_pidio_demo_sobre_un_lead_reclasificado_sin_plazo(): void
    {
        $lead = $this->crear_lead_del_tablero('contactado', ['cantidad_empleados' => 3]);
        $this->correr_comando('embudo:reclasificar-calificados', ['--ids' => (string) $lead->id, '--aplicar' => true]);
        $this->assertSame(3, (int) ($this->ficha_de($lead)['empleados'] ?? -1), 'La reclasificación guarda los empleados que sabía.');
        $this->assertArrayNotHasKey('plazo_semanas', $this->ficha_de($lead), 'Y no inventa el plazo.');
        $tarjeta = $this->tarjetas_abiertas($lead)[0];

        $paquete = LeadFlujoEntradaService::completar_paquete(
            $lead->fresh(),
            $this->paquete_ia('Dale, anotado.', 'calificado', 'conversacional', [], ['calificado' => ['pidio_demo' => true]]),
            false
        );

        $this->assertStringNotContainsString('no cumple', (string) $paquete['razonamiento'], 'No se vuelven a validar los tres criterios.');
        $this->assertSame(1, $this->veces(self::$AVISO_DEMO, (string) $paquete['mensaje_sugerido']), 'El aviso de la demo sale una vez.');
        $this->assertTrue((bool) ($this->ficha_de($lead)['pidio_demo'] ?? false), 'La ficha marca la demo.');
        $this->assertSame(3, (int) ($this->ficha_de($lead)['empleados'] ?? -1), 'Y no pisa lo que ya sabía con vacíos.');
        $this->assertStringContainsString('Pidió demo.', $this->notas_de($tarjeta->fresh()));
    }

    /**
     * H4 (negativos). Frases que NO prometen contacto no se tocan.
     *
     * @return void
     */
    public function test_frases_que_no_son_promesa_no_se_tocan(): void
    {
        $frases = ['No te va a pasar que vendas algo que no tenés.', 'Te va a llamar la atención lo rápido que factura.', 'Te vamos a pasar el precio.'];

        foreach ($frases as $frase) {
            $lead = $this->lead_con_la_bienvenida('contactado');

            $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_ia("Dale, entiendo.\n---\n" . $frase, 'contactado'), false);

            $this->assertStringContainsString($frase, (string) $paquete['mensaje_sugerido'], "«{$frase}» no es una promesa de contacto.");
        }
    }

    /**
     * H4 (positivos). Frases que prometen contacto con sujeto y acción claros se sacan si el lead no está calificado.
     *
     * @return void
     */
    public function test_frases_de_promesa_se_sacan(): void
    {
        $frases = ['Eso lo ve Lucas cuando te contacte.', 'Lucas te escribe.', 'Te contactamos para el acceso.', 'Apenas te contactemos te pasamos todo.', 'Te escribimos mañana.', 'Lucas, el dueño de ComercioCity, te va a contactar.', 'Te va a contactar Lucas.', 'Una persona del equipo te va a contactar.', 'Te contacta Lucas en el día.', 'Te escribe Lucas mañana.', 'Lucas te va a llamar.'];

        foreach ($frases as $frase) {
            $lead = $this->lead_con_la_bienvenida('contactado');

            $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_ia("Dale, entiendo.\n---\n" . $frase, 'contactado'), false);

            $this->assertStringNotContainsString($frase, (string) $paquete['mensaje_sugerido'], "«{$frase}» se saca.");
            $this->assertStringContainsString('Dale, entiendo', (string) $paquete['mensaje_sugerido'], 'Y el resto queda.');
        }
    }
}
