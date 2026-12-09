<?php

namespace Tests\Feature\PruebaYReunion;

use App\Services\LeadFlujoEntradaService;
use App\Services\LeadOfertaDePruebaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * El bloque que lee Martín en el modo «prueba y reunión» (misión embudo-prueba-y-reunion-lucas, criterio CA6 del PLAN; §2.2).
 *
 * Lo pedido por Lucas: una vez que el lead que escribe por WhatsApp está cualificado (distribuidoras, ferreterías y supermercados),
 * el agente le ofrece la prueba de 7 días con el link; si le gusta, se coordina una reunión con Lucas. Nada de charla previa, nada de
 * demo y nada de «te llama Juan».
 *
 * Los bloques se leen del contexto real del turno (`build_user_content`) y de `LeadFlujoEntradaService::bloque_para_el_agente()`.
 * Con la charla prendida en su clave ('1'): el modo PyR la reemplaza igual.
 *
 * Hoy están EN ROJO los que describen lo nuevo (el contexto trae «CHARLA ANTES DE LA DEMO»); `test_acepto_probar_sigue_esperando_a_juan`
 * es de no-regresión (D5: los leads viejos que esperan a Juan no se tocan) y pasa ya.
 */
class BloqueDePruebaYReunionTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_pyr(true);
        $this->sellar_el_flujo_un_dia_atras();
        $this->espiar_whatsapp();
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
     * CA6 (ronda 2: ajustado a los tres criterios). Un lead `contactado` (los cuatro mensajes ya salieron) recibe el bloque «PRUEBA Y
     * REUNIÓN» con los tres criterios de un lead calificado y SIN el link de la prueba. No trae «CHARLA ANTES DE LA DEMO» ni «ESPERANDO A
     * JUAN», y el bloque no nombra a Juan. Lo mismo para `nuevo`, `calificado` y `en_pausa`.
     *
     * @return void
     */
    public function test_contactado_recibe_el_bloque_sin_charla_ni_juan(): void
    {
        foreach (['contactado', 'nuevo', 'calificado', 'en_pausa'] as $estado) {
            $lead     = $this->lead_con_la_bienvenida($estado);
            $contexto = $this->contexto_del_turno($lead);
            $bloque   = LeadFlujoEntradaService::bloque_para_el_agente($lead);

            $this->assertTextoContiene('PRUEBA Y REUNIÓN', $contexto, "El contexto de un lead «{$estado}» trae el bloque PRUEBA Y REUNIÓN.");
            $this->assertTextoNoContiene('CHARLA ANTES DE LA DEMO', $contexto, "«{$estado}»: el modo PyR reemplaza a la charla aunque su clave siga en '1'.");
            $this->assertTextoNoContiene('ESPERANDO A JUAN', $contexto, "«{$estado}»: no espera a Juan.");
            $this->assertTextoNoContiene('Juan', $bloque, "«{$estado}»: el bloque no nombra a Juan (ni «te llama», ni tarea de Juan).");
        }

        $lead   = $this->lead_con_la_bienvenida('contactado');
        $bloque = LeadFlujoEntradaService::bloque_para_el_agente($lead);

        /* Ronda 2 (3/12/2026): Martín ya no pasa el link ni propone la reunión; cualifica con los tres criterios de Lucas. */
        $this->assertTextoContieneSinMayusculas('al menos 1 empleado', $bloque, 'El bloque dice los tres criterios de un lead calificado (empleados).');
        $this->assertTextoContieneSinMayusculas('1 a 6 semanas', $bloque, 'Y el plazo.');
        $this->assertTextoContieneSinMayusculas('7 días', $bloque, 'La prueba que se avisa es la de 7 días.');
        $this->assertTextoNoContiene(LeadOfertaDePruebaService::link(), $bloque, 'El bloque ya no trae el link textual de la prueba.');
        $this->assertTextoNoContiene('reunion_lucas', $bloque, 'Ni la clave de la reunión.');
        $this->assertTextoNoContiene('te llamamos', $bloque, 'Nunca «te llamamos».');
    }

    /**
     * CA6 (ronda 2). Un lead en `link_enviado` (recibió el link antes) recibe su variante: «no se lo reenvíes», sin la reunión. Sin charla
     * ni Juan.
     *
     * @return void
     */
    public function test_link_enviado(): void
    {
        $lead = $this->lead_con_la_bienvenida('link_enviado');

        $contexto = $this->contexto_del_turno($lead);
        $bloque   = LeadFlujoEntradaService::bloque_para_el_agente($lead);

        $this->assertTextoNoContiene('CHARLA ANTES DE LA DEMO', $contexto);
        $this->assertTextoContieneSinMayusculas('no se lo reenvíes', $bloque, 'Ya recibió el link antes: no se lo reenvía.');
        $this->assertTextoNoContiene('REUNIÓN CON', $bloque, 'Ronda 2: Martín ya no propone la reunión.');
        $this->assertTextoNoContiene('Juan', $bloque, 'Sin Juan.');
    }

    /**
     * CA6 (no-regresión, D5). Un lead que ya está en `acepto_probar` (de la charla, esperando a Juan) sigue recibiendo el bloque
     * «ESPERANDO A JUAN»: sus leads y su tarea no se tocan. Pasa ya.
     *
     * @return void
     */
    public function test_acepto_probar_sigue_esperando_a_juan(): void
    {
        $lead = $this->lead_con_la_bienvenida('acepto_probar');

        $contexto = $this->contexto_del_turno($lead);

        $this->assertTextoContiene('ESPERANDO A JUAN', $contexto, 'Los leads de la charla que esperan a Juan siguen con su bloque.');
        $this->assertTextoNoContiene(LeadOfertaDePruebaService::link(), $contexto, 'Y no se les manda el link.');
    }

    /**
     * CA6 (ronda 2). Sin lugar en el pool de pruebas el bloque no cambia: Martín no da accesos (los pasa Lucas), así que no pasa ningún link
     * y en ningún lado aparece Juan.
     *
     * @return void
     */
    public function test_sin_lugar_en_el_pool(): void
    {
        $this->dejar_el_pool_sin_lugar();
        $lead = $this->lead_con_la_bienvenida('contactado');

        $bloque = LeadFlujoEntradaService::bloque_para_el_agente($lead);

        $this->assertTextoContiene('PRUEBA Y REUNIÓN', $this->contexto_del_turno($lead), 'Sin lugar sigue siendo el bloque PyR.');
        $this->assertTextoNoContiene(LeadOfertaDePruebaService::link(), $bloque, 'Sin lugar no se pasa el link.');
        $this->assertTextoNoContiene('Juan', $bloque, 'Sin lugar tampoco se nombra a Juan.');
    }
}
