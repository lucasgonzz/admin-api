<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Services\LeadAiService;

/**
 * Misión simulacion-embudo-perfiles, ronda 9, punto 1: la respuesta en PROSA (sin JSON) NUNCA sale al lead.
 *
 * La ronda 8 la usaba como mensaje (Valeria #2524), pero así se saltaba el respaldo documental (KnowledgeGroundingGate) y dejaba pasar
 * razonamiento interno («I should answer the lead…»), pseudo-JSON y datos inventados. Se vuelve a lo que exige `ReintentoPorJsonInvalidoTest`:
 * tras el reintento, sin JSON, sube el error de siempre y no se crea ningún mensaje. (La guarda de facturación vive en `GuardaDeFacturacionTest`.)
 */
class FacturacionYProsaTest extends BaseDeLaSimulacionEmbudo
{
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
     * Ninguna prosa sale: ni la que parece una buena respuesta, ni el razonamiento interno del modelo, ni el pseudo-JSON. Siempre exactamente
     * 2 pedidos a la IA, el error de siempre y ningún mensaje del agente.
     *
     * @return void
     */
    public function test_la_prosa_sin_json_no_sale(): void
    {
        foreach ([
            'Sí, se puede integrar con WooCommerce: el stock queda uno solo para el mostrador y para la web. Eso lo ve Juan con vos en la demo.',
            'I should answer the lead about WooCommerce and tell them Juan will call them tomorrow at nine.',
            'mensaje_sugerido: te confirmo la demo para mañana a las diez, estado_sugerido: demo_agendada',
        ] as $prosa) {
            $lead = $this->lead_en_charla('contactado', 2);
            $this->fakear_la_ia_de_compromisos([$prosa, $prosa]);

            try {
                app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);
                $this->fail('La prosa no puede salir como mensaje: ' . $prosa);
            } catch (\RuntimeException $e) {
                $this->assertSame(2, $this->llamadas_a_la_ia(), 'Exactamente 2 pedidos.');
            }

            $del_agente = \App\Models\LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'sistema')->where('is_status_event', false)
                ->where('system_message_kind', null)->count();
            $this->assertSame(0, $del_agente, 'No se creó ningún mensaje del agente.');
        }
    }
}
