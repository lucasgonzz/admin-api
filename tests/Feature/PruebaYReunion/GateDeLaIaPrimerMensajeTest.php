<?php

namespace Tests\Feature\PruebaYReunion;

use App\Jobs\GenerateLeadAiSuggestionJob;
use App\Models\Lead;
use App\Services\LeadAiSuggestionScheduler;
use App\Services\LeadPruebaYReunionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * El corte de «sin mensajes sin responder» de la IA frente al primer mensaje con pregunta (misión embudo-prueba-y-reunion-lucas).
 *
 * Las cuatro burbujas de la bienvenida cuentan como respuesta al primer mensaje del lead; con el modo «prueba y reunión» prendido la IA igual
 * tiene que contestar la pregunta, pero sólo una vez y sólo con ese caso. Con el modo apagado el corte queda como siempre.
 */
class GateDeLaIaPrimerMensajeTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->sellar_el_flujo_un_dia_atras();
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
     * Lead nuevo con una pregunta como único mensaje y las cuatro burbujas ya entregadas.
     *
     * @return Lead
     */
    private function lead_con_pregunta_y_las_cuatro(): Lead
    {
        $lead = $this->crear_lead_de_flujo('nuevo');
        $this->mensaje_del_lead($lead, '¿Cuánto sale el sistema?');
        $this->avanzar(20);
        $this->dejar_entregados_los_cuatro($lead);

        return $lead->fresh();
    }

    /**
     * Cuántos jobs de generación quedan encolados después de pedir el agendado.
     *
     * @param Lead $lead
     *
     * @return int
     */
    private function agendar_y_contar(Lead $lead): int
    {
        (new LeadAiSuggestionScheduler())->schedule_after_lead_inbound((int) $lead->id);

        return $this->jobs_encolados(GenerateLeadAiSuggestionJob::class)->count();
    }

    /**
     * Con el modo apagado el corte sigue igual: las burbujas cuentan como respuesta y no se agenda nada.
     *
     * @return void
     */
    public function test_apagado_el_corte_sigue_igual(): void
    {
        $this->preparar_pyr(false);
        $this->sellar_el_flujo_un_dia_atras();
        $lead = $this->lead_con_pregunta_y_las_cuatro();

        $this->assertFalse(LeadPruebaYReunionService::la_ia_debe_contestar_el_primer_mensaje($lead));
        $this->assertSame(0, $this->agendar_y_contar($lead), 'Apagado: no se agenda la IA.');
    }

    /**
     * Prendido se agenda una vez; si el agente ya contestó (o el lead escribió de nuevo) no se vuelve a agendar por esta vía.
     *
     * @return void
     */
    public function test_prendido_se_agenda_y_no_se_duplica_si_ya_contesto(): void
    {
        $this->preparar_pyr(true);
        $this->sellar_el_flujo_un_dia_atras();
        $lead = $this->lead_con_pregunta_y_las_cuatro();

        $this->assertTrue(LeadPruebaYReunionService::la_ia_debe_contestar_el_primer_mensaje($lead));
        $this->assertSame(1, $this->agendar_y_contar($lead), 'Prendido: se agenda la IA.');

        /* El agente contestó: un mensaje del sistema que no es automático. */
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, 'El sistema de gestión tiene planes desde $55.900 por mes.');
        $this->assertFalse(LeadPruebaYReunionService::la_ia_debe_contestar_el_primer_mensaje($lead->fresh()), 'Ya contestó: no hay nada que contestar.');
        $this->assertSame(1, $this->agendar_y_contar($lead->fresh()), 'No se agenda otra generación.');
    }

    /**
     * Con dos mensajes del lead la excepción no aplica (rige el corte de siempre).
     *
     * @return void
     */
    public function test_con_dos_mensajes_no_aplica(): void
    {
        $this->preparar_pyr(true);
        $this->sellar_el_flujo_un_dia_atras();
        $lead = $this->lead_con_pregunta_y_las_cuatro();
        $this->avanzar(30);
        $this->mensaje_del_lead($lead, 'Hola?');

        $this->assertFalse(LeadPruebaYReunionService::la_ia_debe_contestar_el_primer_mensaje($lead->fresh()));
    }
}
