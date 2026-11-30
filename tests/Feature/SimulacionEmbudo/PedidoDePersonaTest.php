<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\Lead;

/**
 * Misión simulacion-embudo-perfiles, unidad U3 (criterio CA15 del PLAN): si el lead pide hablar con una persona, Martín lo
 * escala a Lucas y le dice que ahora le pide a una persona que revise el chat (pedido literal de Lucas, 29/11/2026).
 *
 * Dos vías, las dos con el mismo resultado:
 *  - el detector determinista de frases (`App\Services\LeadPidePersonaDetector::pide_persona`), que no depende del modelo;
 *  - la clave opcional `pide_persona` del paquete del agente.
 * Y un negativo: «¿sos un bot?» NO es pedir una persona (Martín contesta que es el asistente virtual) y no escala.
 *
 * Tests de aceptación EN ROJO: hoy no existe el detector ni la frase.
 */
class PedidoDePersonaTest extends BaseDeLaSimulacionEmbudo
{
    /** La frase que Martín agrega al final cuando escala por un pedido de persona (PLAN §2, U3). */
    private const FRASE_PERSONA = 'Ahora le pido a una persona del equipo que revise el chat.';

    /**
     * Lead charlando cuyo ÚLTIMO mensaje es el texto dado.
     *
     * @param string $ultimo Último mensaje del lead.
     *
     * @return Lead
     */
    private function lead_cuyo_ultimo_mensaje_es(string $ultimo): Lead
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, $ultimo);

        return $lead->fresh();
    }

    /**
     * CA15. «quiero hablar con una persona» con un paquete SIN `pide_persona`: escala (tarea `lead_alert`, motivo «Pidió hablar
     * con una persona») y el mensaje enviado termina con la frase de la persona.
     *
     * @return void
     */
    public function test_pedir_persona_escala_y_agrega_la_frase(): void
    {
        $lead = $this->lead_cuyo_ultimo_mensaje_es('quiero hablar con una persona');

        $mensaje = $this->turno($lead, $this->paquete_ia('Dale, contame qué necesitás y lo vemos.', 'contactado'));

        $lead = $lead->fresh();
        $this->assertTrue((bool) $lead->requiere_intervencion_humana, 'El pedido de una persona escala al lead.');
        $this->assertSame('Pidió hablar con una persona', (string) $lead->intervencion_motivo);
        $this->assertCount(1, $this->tareas_de($lead, 'lead_alert'), 'Una tarea de alerta para Lucas.');
        $this->assertStringEndsWith(self::FRASE_PERSONA, trim((string) $mensaje->content), 'El mensaje tiene que cerrar diciendo que una persona revisa el chat.');
        $this->assertTrue((bool) $lead->claude_auto_reply, 'Y Martín no se calla.');
    }

    /**
     * CA15. Con `pide_persona: true` en el paquete y un último mensaje que el detector no reconoce, escala igual y agrega la frase.
     *
     * @return void
     */
    public function test_la_clave_pide_persona_escala(): void
    {
        $lead = $this->lead_cuyo_ultimo_mensaje_es('Preferiría que sea Lucas quien me responda esto');

        $mensaje = $this->turno($lead, $this->paquete_ia('Claro, te ayudo con lo que necesites.', 'contactado', 'conversacional', [], ['pide_persona' => true]));

        $lead = $lead->fresh();
        $this->assertTrue((bool) $lead->requiere_intervencion_humana, 'La clave pide_persona escala.');
        $this->assertCount(1, $this->tareas_de($lead, 'lead_alert'));
        $this->assertStringEndsWith(self::FRASE_PERSONA, trim((string) $mensaje->content));
    }

    /**
     * CA15. «¿sos un bot?» solo NO escala: el detector no lo toma por un pedido de persona y no hay tarea de alerta.
     *
     * @return void
     */
    public function test_sos_un_bot_no_escala(): void
    {
        $this->exigir_clase('App\\Services\\LeadPidePersonaDetector', 'CA15/CA16: el detector de pedido de persona');
        $this->assertFalse(\App\Services\LeadPidePersonaDetector::pide_persona('¿sos un bot?'), 'El detector no puede tomar «¿sos un bot?» por pedir una persona.');

        $lead = $this->lead_cuyo_ultimo_mensaje_es('¿sos un bot?');

        $mensaje = $this->turno($lead, $this->paquete_ia('Soy el asistente virtual de ComercioCity, una IA. Si preferís, te paso con una persona.', 'contactado'));

        $lead = $lead->fresh();
        $this->assertFalse((bool) $lead->requiere_intervencion_humana, '«¿sos un bot?» no escala.');
        $this->assertCount(0, $this->tareas_de($lead, 'lead_alert'));
        $this->assertStringNotContainsString(self::FRASE_PERSONA, (string) $mensaje->content);
    }
}
