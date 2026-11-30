<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Jobs\GenerateLeadAiSuggestionJob;
use App\Services\LeadAiSuggestionScheduler;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * Misión simulacion-embudo-perfiles, unidad U3 (criterios CA13 y CA14 del PLAN): escalar un tema NO silencia a Martín.
 *
 * El caso de origen (Omar, simulación del 28/11): Martín derivó UN tema (anuncios de Facebook) a una persona y se calló con
 * todo lo demás: 6 mensajes del lead sin respuesta, porque derivar apagaba `claude_auto_reply` y el scheduler corta toda
 * generación con ese flag apagado.
 *
 * Lo que se custodia:
 *  - CA13: derivar guarda `requiere_intervencion_humana` y el motivo (columna nueva `leads.intervencion_motivo`), crea la tarea
 *    `lead_alert` y deja `claude_auto_reply` PRENDIDO; el mensaje siguiente del lead vuelve a programar una respuesta.
 *  - CA14: el turno siguiente lleva «TEMA DERIVADO A UNA PERSONA» con el motivo, para que Martín no repita ni prometa plazos y
 *    siga contestando todo lo demás.
 *
 * Tests de aceptación EN ROJO: hoy escalar apaga al agente y no existe la columna del motivo.
 */
class EscaladaSinSilencioTest extends BaseDeLaSimulacionEmbudo
{
    /** Motivo de la derivación del caso de Omar. */
    private const MOTIVO = 'anuncios de Facebook';

    /**
     * Falla con un mensaje claro si la migración de U3 todavía no existe.
     *
     * @return void
     */
    private function exigir_la_columna_del_motivo(): void
    {
        $this->assertTrue(Schema::hasColumn('leads', 'intervencion_motivo'), 'Falta la columna leads.intervencion_motivo (migración de U3).');
    }

    /**
     * Paquete del agente que deriva UN tema a una persona (lo de Omar).
     *
     * @return array<string, mixed>
     */
    private function paquete_que_deriva_un_tema(): array
    {
        return $this->paquete_ia('Eso de los anuncios lo tiene que ver una persona del equipo. Mientras tanto, contame de tu negocio.', 'contactado', 'conversacional', [], [
            'requiere_intervencion_humana' => true,
            'motivo_intervencion'          => self::MOTIVO,
        ]);
    }

    /**
     * CA13 (Omar). Un paquete con `requiere_intervencion_humana` y `motivo_intervencion = "anuncios de Facebook"`: el lead queda
     * `requiere_intervencion_humana = 1` con `intervencion_motivo = "anuncios de Facebook"`, `claude_auto_reply = 1` y una
     * tarea `lead_alert`; el mensaje siguiente del lead («¿sos una persona o un bot?») programa una respuesta nueva.
     *
     * @return void
     */
    public function test_escalar_no_apaga_al_agente_y_guarda_el_motivo(): void
    {
        $this->exigir_la_columna_del_motivo();
        $lead = $this->lead_en_charla('contactado', 3);

        $this->turno($lead, $this->paquete_que_deriva_un_tema());

        $lead = $lead->fresh();
        $this->assertTrue((bool) $lead->requiere_intervencion_humana, 'El lead queda escalado.');
        $this->assertSame(self::MOTIVO, (string) $lead->intervencion_motivo, 'El motivo queda en el lead.');
        $this->assertTrue((bool) $lead->claude_auto_reply, 'Escalar un tema no apaga a Martín: el resto de la charla sigue.');
        $this->assertCount(1, $this->tareas_de($lead, 'lead_alert'), 'Una tarea de alerta para las personas.');

        /* El lead sigue escribiendo: el scheduler tiene que programar la respuesta (antes cortaba por claude_auto_reply apagado). */
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, '¿sos una persona o un bot?');
        Queue::assertNotPushed(GenerateLeadAiSuggestionJob::class);

        app(LeadAiSuggestionScheduler::class)->schedule_after_lead_inbound((int) $lead->id);

        Queue::assertPushed(GenerateLeadAiSuggestionJob::class);
    }

    /**
     * CA14. El pedido a la IA del turno siguiente de un lead escalado lleva «TEMA DERIVADO A UNA PERSONA» y el motivo.
     *
     * @return void
     */
    public function test_el_turno_siguiente_lleva_el_tema_derivado(): void
    {
        $this->exigir_la_columna_del_motivo();
        $lead = $this->lead_en_charla('contactado', 3);
        $this->turno($lead, $this->paquete_que_deriva_un_tema());
        $this->assertTrue((bool) $lead->fresh()->requiere_intervencion_humana, 'Precondición: el lead quedó escalado.');

        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'Bueno, y cuánto cuesta el sistema por mes?');
        $this->turno($lead, $this->paquete_ia('Te cuento, el plan Inicial arranca con una bonificación de bienvenida.', 'contactado'));

        $this->assertCount(1, $this->pedidos_a_la_ia, 'Precondición: el turno pidió una respuesta a la IA.');
        $this->assertStringContainsString('TEMA DERIVADO A UNA PERSONA', $this->pedidos_a_la_ia[0], 'El turno no le avisa a la IA que un tema ya está derivado.');
        $this->assertStringContainsString(self::MOTIVO, $this->pedidos_a_la_ia[0], 'Falta el motivo de la derivación en el pedido.');
    }
}
