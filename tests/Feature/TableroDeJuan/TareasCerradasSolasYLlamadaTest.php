<?php

namespace Tests\Feature\TableroDeJuan;

use App\Models\AdminTask;
use App\Models\Lead;

/**
 * Misión simulacion-embudo-perfiles, ronda 2 de revisión, punto 10 (menores): las tareas «Cerrada sola» y el registro de la llamada.
 *
 *  - Cuando el cambio de estado del lead cierra solas las tareas abiertas de Juan, tienen que quedar con `done_at` (antes quedaban en null).
 *  - Registrar una llamada adopta (le da el crédito a quien llamó) SÓLO las tareas cerradas solas en ESE registro de llamada, no cualquier
 *    tarea vieja con la nota «Cerrada sola» de otro momento.
 */
class TareasCerradasSolasYLlamadaTest extends BaseDelTableroDeJuan
{
    /** @var \App\Models\Admin Quien registra la llamada. */
    private $quien_llama;

    /**
     * El admin autenticado que llama.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->quien_llama = $this->crear_admin_del_tablero('Lucas');
        $this->loguear_a($this->quien_llama);
    }

    /**
     * Una tarea cerrada sola por el cambio de estado queda con `done_at`.
     *
     * @return void
     */
    public function test_cerrar_sola_deja_done_at(): void
    {
        $lead  = $this->crear_lead_del_tablero('contactado');
        $tarea = $this->crear_tarea(['lead_id' => (int) $lead->id, 'created_via' => 'embudo_acepto_probar', 'title' => 'Llamar a X']);

        $lead->status = 'en_pausa';
        $lead->save();

        $tarea = $tarea->fresh();
        $this->assertTrue((bool) $tarea->is_done);
        $this->assertNotNull($tarea->done_at, 'La tarea cerrada sola tiene su fecha de cierre.');
    }

    /**
     * La llamada adopta la tarea que se cerró sola en ESTE registro, pero no una tarea vieja «Cerrada sola» de hace días.
     *
     * @return void
     */
    public function test_la_llamada_adopta_solo_lo_cerrado_en_este_registro(): void
    {
        list($lead) = [$this->crear_lead_del_tablero('contactado')];
        $this->dar_de_alta_en($lead, 'interesados');

        $vieja = $this->crear_tarea(['lead_id' => (int) $lead->id, 'created_via' => 'embudo_acepto_probar', 'title' => 'Llamar a X (vieja)',
            'content' => "Datos.\n\nCerrada sola: el lead pasó a en_pausa.", 'is_done' => true]);
        AdminTask::query()->whereKey($vieja->id)->update(['done_at' => \Carbon\Carbon::now()->subDays(5)]);
        $abierta = $this->crear_tarea(['lead_id' => (int) $lead->id, 'created_via' => 'embudo_impl_pedida', 'title' => 'Llamar a X (abierta)']);

        $this->postJson('/api/admin/lead/' . $lead->id . '/llamadas', ['atendio' => true, 'resultado' => 'no_le_interesa', 'motivo' => 'No es el momento'])->assertStatus(201);

        $this->assertSame((int) $this->quien_llama->id, (int) $abierta->fresh()->done_by_admin_id, 'La abierta la cierra quien llamó.');
        $this->assertNull($vieja->fresh()->done_by_admin_id, 'Una tarea vieja «Cerrada sola» de otro momento no se adopta.');
    }
}
