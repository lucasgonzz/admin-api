<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Jobs\GenerateLeadAiSuggestionJob;
use App\Models\LeadMessage;
use App\Services\LeadAiService;
use App\Services\LeadAiSuggestionScheduler;

/**
 * Misión simulacion-embudo-perfiles, unidad U3 (criterio CA17 del PLAN): cuando el modelo devuelve algo que no es JSON válido,
 * Martín reintenta UNA vez con el mismo pedido antes de rendirse (en la simulación, un JSON inválido dejaba al lead sin
 * respuesta: `generar_paquete_verificado()` no atrapaba el error y el job no reintenta).
 *
 * Lo que se custodia:
 *  - Primera respuesta «no es json», segunda válida: se crea el mensaje y hubo EXACTAMENTE 2 pedidos a la IA.
 *  - Dos respuestas inválidas: no hay mensaje, el error queda en el hilo de la conversación y hubo exactamente 2 pedidos (no 1
 *    ni 3).
 *
 * Tests de aceptación EN ROJO: hoy la primera respuesta inválida tira la excepción y no hay reintento.
 */
class ReintentoPorJsonInvalidoTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * CA17. Primera respuesta inválida y segunda válida: se crea el mensaje con exactamente 2 pedidos a la IA.
     *
     * @return void
     */
    public function test_un_json_invalido_se_reintenta_una_vez(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->fakear_la_ia_de_compromisos(['esto no es json', $this->paquete_ia('Dale, contame cuántos son en el equipo.', 'contactado')]);

        $mensaje = app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);

        $this->assertSame(2, $this->llamadas_a_la_ia(), 'Tiene que haber exactamente un reintento: 2 pedidos a la IA.');
        $this->assertSame('Dale, contame cuántos son en el equipo.', trim((string) $mensaje->content), 'El mensaje sale de la segunda respuesta.');
    }

    /**
     * CA17. Dos respuestas inválidas: no se crea ningún mensaje del agente, el error queda en el hilo (lo asienta el job) y los
     * pedidos son exactamente 2.
     *
     * @return void
     */
    public function test_dos_invalidos_no_crean_mensaje(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->fakear_la_ia_de_compromisos(['esto no es json', 'tampoco es json']);

        /* Por el camino real: el mensaje nuevo del lead programa el job y el job genera la sugerencia. */
        app(LeadAiSuggestionScheduler::class)->schedule_after_lead_inbound((int) $lead->id);
        $trabajos = $this->jobs_encolados(GenerateLeadAiSuggestionJob::class);
        $this->assertCount(1, $trabajos, 'Precondición: el scheduler encoló la generación.');
        $this->correr_job($trabajos->first());

        $this->assertSame(2, $this->llamadas_a_la_ia(), 'Dos respuestas inválidas: exactamente 2 pedidos (uno y su reintento).');

        $del_agente = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'sistema')
            ->where('is_status_event', false)->where('system_message_kind', null)->count();
        $this->assertSame(0, $del_agente, 'No se crea ningún mensaje del agente.');

        $errores = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('is_status_event', true)->where('is_error', true)
            ->where('content', 'like', '%No se pudo generar la sugerencia%')->count();
        $this->assertSame(1, $errores, 'El error queda asentado en el hilo de la conversación.');
    }
}
