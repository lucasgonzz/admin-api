<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminTask;
use App\Models\Lead;

/**
 * Misión simulacion-embudo-perfiles, ronda 3: «ya estaba escalado» (para no repetir tarea y avisos) exige también `intervencion_motivo`
 * no nulo, coherente con el punto 7: una marca vieja sin motivo con una tarea abierta de hace meses no cuenta; la escalada nueva crea
 * su tarea.
 */
class EscaladaConMarcaViejaTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * Lead con la marca vieja (sin motivo) y una tarea `lead_alert` abierta: una escalada nueva crea tarea nueva.
     *
     * @return void
     */
    public function test_una_marca_vieja_sin_motivo_no_cuenta_como_ya_escalado(): void
    {
        $this->prender_la_charla();
        $lead = $this->lead_en_charla('contactado', 3);
        Lead::query()->whereKey($lead->id)->update(['requiere_intervencion_humana' => true, 'intervencion_motivo' => null]);
        $this->crear_tarea(['lead_id' => (int) $lead->id, 'created_via' => 'lead_alert', 'title' => 'Revisar conversación vieja']);

        $this->turno($lead, $this->paquete_ia('Eso lo ve una persona del equipo.', 'contactado', 'conversacional', [], [
            'requiere_intervencion_humana' => true, 'motivo_intervencion' => 'anuncios de Facebook',
        ]));

        $this->assertCount(2, AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'lead_alert')->get(), 'La escalada nueva crea su propia tarea.');
        $this->assertSame('anuncios de Facebook', (string) $lead->fresh()->intervencion_motivo);
    }
}
