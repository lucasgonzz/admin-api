<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Services\AgendaDemoAutomaticaPolicy;
use App\Services\LeadAiService;

/**
 * Misión simulacion-embudo-perfiles, ronda 8, punto 1: Juan se entera de una acción de agenda descartada SÓLO si el paquete traía
 * `agendar_demo` o `cancelar_demo`. La política dice «no» en casi todo (post-demo, escudo, escalado…): sin acción no hay nada que avisar
 * y cada turno de un lead `acepto_probar` no puede dejar «pidió cambiar la demo» ni líneas falsas.
 */
class AvisoDeAgendaSoloConAccionTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * La charla prendida y la política de agenda en '1', como producción.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
        AdminSetting::set(AgendaDemoAutomaticaPolicy::KEY_ACTIVA, '1');
    }

    /**
     * Cuántas tareas del lead hablan de un pedido de agenda (por `created_via` o por el contenido).
     *
     * @param int $lead_id
     *
     * @return int
     */
    private function pedidos_de_agenda(int $lead_id): int
    {
        return AdminTask::query()->where('lead_id', $lead_id)
            ->where(function ($consulta) {
                $consulta->where('created_via', 'embudo_pedido_agenda')->orWhere('content', 'like', '%Pedido de agenda%');
            })->count();
    }

    /**
     * CONTROL NEGATIVO. Lead `acepto_probar` con la política en '1' y un paquete SIN acción de agenda: 0 tareas de pedido de agenda y
     * ninguna línea nueva en las tareas que ya tenga.
     *
     * @return void
     */
    public function test_un_turno_sin_accion_de_agenda_no_avisa_nada(): void
    {
        $lead = $this->lead_en_charla('acepto_probar', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'y cuanto sale el plan basico?');

        $this->turno($lead->fresh(), $this->paquete_ia('El plan básico arranca con una bonificación de bienvenida.', 'acepto_probar'));

        $this->assertSame(0, $this->pedidos_de_agenda((int) $lead->id), 'Sin acción de agenda no se avisa a Juan.');
        $this->assertSame(0, AdminTask::query()->where('lead_id', (int) $lead->id)->where('content', 'like', '%y cuanto sale el plan basico%')->count(), 'Ni se suma el mensaje del lead a una tarea.');
    }

    /**
     * Lo mismo con el lead escalado y su `lead_alert` abierta: el contenido de la alerta no cambia.
     *
     * @return void
     */
    public function test_un_lead_escalado_sin_accion_no_ensucia_la_alerta(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $lead->requiere_intervencion_humana = true;
        $lead->intervencion_motivo          = 'Pidió hablar con una persona';
        $lead->save();
        $alerta = AdminTask::create([
            'created_by_admin_id' => 0, 'assigned_admin_id' => null, 'lead_id' => (int) $lead->id, 'title' => 'Alerta', 'content' => 'Pidió una persona.',
            'todos' => null, 'is_done' => false, 'sort_order' => 0, 'created_via' => 'lead_alert',
        ]);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'y cuanto sale el plan basico?');

        $this->turno($lead->fresh(), $this->paquete_ia('El plan básico arranca con una bonificación de bienvenida.', 'contactado'));

        $this->assertSame('Pidió una persona.', (string) $alerta->fresh()->content);
        $this->assertSame(0, $this->pedidos_de_agenda((int) $lead->id));
    }

    /**
     * CON acción: como hoy, un `agendar_demo` descartado deja UNA tarea para Juan con el pedido.
     *
     * @return void
     */
    public function test_con_la_accion_descartada_sigue_avisando(): void
    {
        $lead = $this->lead_en_charla('acepto_probar', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'Dale, mañana a las 10 me viene bien');

        $metodo = new \ReflectionMethod(LeadAiService::class, 'create_message_and_update_lead');
        $metodo->setAccessible(true);
        $metodo->invoke(new LeadAiService(), $lead->fresh(), [
            'mensaje_sugerido' => 'Listo, te reservé la demo para mañana a las 10:00.', 'estado_sugerido' => 'demo_agendada', 'razonamiento' => 'x',
            'tipo_respuesta' => 'conversacional', 'fuentes_kb' => [], 'agendar_demo' => ['ahora' => false, 'dia' => 'mañana', 'hora' => '10:00'],
        ], false, null);

        $this->assertSame(1, AdminTask::query()->where('lead_id', (int) $lead->id)->where('content', 'like', '%Dale, mañana a las 10 me viene bien%')->count());
    }
}
