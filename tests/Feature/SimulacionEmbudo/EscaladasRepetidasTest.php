<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\Admin;
use App\Models\AdminTask;
use App\Models\Lead;
use App\Services\EscalationPushNotificationService;

/**
 * Misión simulacion-embudo-perfiles, ronda 2 de revisión, punto 6: escalar ya no apaga al agente, así que un lead escalado sigue
 * generando turnos escalados. Cada uno creaba otra tarea `lead_alert`, otro push y otro WhatsApp a las personas.
 *
 * Mientras el lead siga escalado (`requiere_intervencion_humana = 1`) y tenga una tarea `lead_alert` abierta: no se crea otra tarea ni
 * se manda otro aviso; el motivo nuevo se suma al contenido de la tarea abierta y `intervencion_motivo` queda con el último.
 */
class EscaladasRepetidasTest extends BaseDeLaSimulacionEmbudo
{
    /** @var object Espía del push de escalado (cuenta las llamadas y manda al admin por WhatsApp). */
    private $push;

    /** @var Admin Admin con teléfono que recibe el WhatsApp de respaldo. */
    private $admin_con_telefono;

    /**
     * Un admin con teléfono y el push espiado: cada aviso de escalado cuenta una llamada y deja al admin «sin device» (va por WhatsApp).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
        $this->admin_con_telefono = $this->crear_admin_del_tablero('Lucas');
        $this->admin_con_telefono->phone_number = '+5493415550101';
        $this->admin_con_telefono->save();

        $id_admin   = (int) $this->admin_con_telefono->id;
        $this->push = new class($id_admin) extends EscalationPushNotificationService {
            /** @var int Veces que se pidió el aviso de un lead escalado. */
            public $llamadas = 0;

            /** @var int Admin que queda «sin device». */
            private $id_admin;

            public function __construct(int $id_admin)
            {
                $this->id_admin = $id_admin;
            }

            public function notificar_lead(Lead $lead, string $motivo): array
            {
                $this->llamadas++;

                return ['sin_device' => [$this->id_admin]];
            }
        };
        $this->app->instance(EscalationPushNotificationService::class, $this->push);
    }

    /**
     * Paquete que escala el lead con `$motivo`.
     *
     * @param string $motivo
     *
     * @return array<string, mixed>
     */
    private function paquete_que_escala(string $motivo): array
    {
        return $this->paquete_ia('Eso lo ve una persona del equipo. Mientras tanto, seguimos.', 'contactado', 'conversacional', [], [
            'requiere_intervencion_humana' => true,
            'motivo_intervencion'          => $motivo,
        ]);
    }

    /**
     * Un turno más del lead escalado: llega un mensaje suyo y el agente escala de nuevo con `$motivo`.
     *
     * @param Lead   $lead
     * @param string $motivo
     *
     * @return void
     */
    private function otro_turno_escalado(Lead $lead, string $motivo): void
    {
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'y además quiero saber otra cosa (' . $motivo . ')');
        $this->turno($lead, $this->paquete_que_escala($motivo));
    }

    /**
     * Dos turnos escalados: UNA tarea `lead_alert`, UN push y UN WhatsApp. El motivo nuevo se suma al contenido y queda en el lead.
     *
     * @return void
     */
    public function test_dos_turnos_escalados_son_una_tarea_un_push_y_un_whatsapp(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);

        $this->turno($lead, $this->paquete_que_escala('anuncios de Facebook'));
        $this->assertCount(1, $this->tareas_de($lead, 'lead_alert'), 'Precondición: la primera escalada crea su tarea.');
        $this->assertSame(1, $this->push->llamadas, 'Un push.');
        $this->assertCount(1, $this->envios->plantillas, 'Un WhatsApp.');

        $this->otro_turno_escalado($lead, 'factura electrónica');

        $tareas = $this->tareas_de($lead, 'lead_alert');
        $this->assertCount(1, $tareas, 'La segunda escalada no crea otra tarea.');
        $this->assertSame(1, $this->push->llamadas, 'Ni otro push.');
        $this->assertCount(1, $this->envios->plantillas, 'Ni otro WhatsApp.');
        $this->assertStringContainsString('anuncios de Facebook', (string) $tareas[0]->content);
        $this->assertStringContainsString('factura electrónica', (string) $tareas[0]->content, 'El motivo nuevo se suma a la tarea abierta.');
        $this->assertSame('factura electrónica', (string) $lead->fresh()->intervencion_motivo, 'intervencion_motivo queda con el último.');

        /* El mismo motivo otra vez no se duplica en el contenido. */
        $this->otro_turno_escalado($lead, 'factura electrónica');
        $this->assertSame(1, substr_count((string) $this->tareas_de($lead, 'lead_alert')[0]->content, 'factura electrónica'));
        $this->assertSame(1, $this->push->llamadas);
    }

    /**
     * Si la tarea abierta se cerró y el lead dejó de estar escalado, una escalada nueva SÍ crea tarea y avisa.
     *
     * @return void
     */
    public function test_una_escalada_nueva_despues_de_resuelta_vuelve_a_avisar(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $this->turno($lead, $this->paquete_que_escala('anuncios de Facebook'));

        AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'lead_alert')->update(['is_done' => true]);
        Lead::query()->whereKey((int) $lead->id)->update(['requiere_intervencion_humana' => false, 'intervencion_motivo' => null]);

        $this->otro_turno_escalado($lead, 'un reclamo');

        $this->assertCount(2, $this->tareas_de($lead, 'lead_alert'), 'Resuelta la primera, la nueva escalada abre otra tarea.');
        $this->assertSame(2, $this->push->llamadas);
        $this->assertCount(2, $this->envios->plantillas);
    }
}
