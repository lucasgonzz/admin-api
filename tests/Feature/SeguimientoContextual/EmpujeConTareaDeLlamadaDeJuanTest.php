<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\AdminTask;
use App\Models\Lead;
use App\Models\LeadCompromiso;

/**
 * Ronda 2 (1/12/2026), hallazgo 2 (Bruzzone): el acuerdo «Juan llama primero» real no vive sólo en un compromiso `vigente`. Cuando el
 * compromiso `llamar` se ejecuta (`ejecutado`, «Tarea para llamar creada») el dato vivo es la TAREA DE LLAMADA de Juan en `admin_tasks`
 * (enlazada por `lead_compromisos.admin_task_id`, o la tarea del embudo con la línea «Llamada pactada: …»). La guarda tiene que frenar
 * el empujón con `acuerdo_vigente/juan_llama_primero` mientras esa tarea esté abierta, y volver a empujar cuando se cumple, se cancela
 * o se vence. Una tarea de otro lead, o una del embudo sin llamada pactada, no frena nada.
 */
class EmpujeConTareaDeLlamadaDeJuanTest extends BaseDelEmpujeConContexto
{
    /**
     * Una tarea de Juan abierta del lead.
     *
     * @param Lead                 $lead       El lead.
     * @param array<string, mixed> $atributos  Lo que se pisa.
     *
     * @return AdminTask
     */
    private function tarea_de_juan(Lead $lead, array $atributos = []): AdminTask
    {
        return AdminTask::create(array_merge([
            'created_by_admin_id' => 0, 'assigned_admin_id' => null, 'lead_id' => (int) $lead->id,
            'title' => 'Llamar a Bruzzone el 2/12 a las 10:00', 'content' => "Quedaron en hablar.\n\nLlamada pactada: Llamar el 2/12 a las 10:00",
            'todos' => null, 'is_done' => false, 'sort_order' => 0, 'created_via' => 'embudo_compromiso',
        ], $atributos));
    }

    /**
     * Compromiso `llamar` YA ejecutado (su tarea ya existe) enlazado a la tarea, con el motor de compromisos apagado como producción.
     *
     * @param Lead      $lead  El lead.
     * @param AdminTask $tarea La tarea de Juan.
     * @param array     $mas   Lo que se pisa.
     *
     * @return LeadCompromiso
     */
    private function compromiso_ejecutado(Lead $lead, AdminTask $tarea, array $mas = []): LeadCompromiso
    {
        return $this->compromiso_del_lead($lead, array_merge(['status' => LeadCompromiso::STATUS_EJECUTADO, 'admin_task_id' => $tarea->id], $mas));
    }

    /**
     * Con la tarea de llamada de Juan abierta (y el compromiso ya ejecutado) ⇒ 0 envíos y una omisión `acuerdo_vigente/juan_llama_primero`
     * con la tarea en `fuentes`.
     *
     * @return void
     */
    public function test_tarea_de_llamada_abierta_frena_el_empujon(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $tarea = $this->tarea_de_juan($lead);
        $this->compromiso_ejecutado($lead, $tarea);

        $resultado = $this->empujar_hoy($client, $lead);

        $this->assertSame('acuerdo_vigente', $resultado['estado'], 'Con la tarea de llamada de Juan abierta salió el empujón: ' . $resultado['estado']);
        $this->assertSame([], $this->pasos_enviados());
        $omisiones = $this->omisiones_del_cliente($client);
        $this->assertSame('juan_llama_primero', $omisiones[0]['submotivo'] ?? null);
        $this->assertSame((int) $tarea->id, (int) ($omisiones[0]['fuentes']['admin_task_id'] ?? 0));
    }

    /**
     * La tarea del embudo de Juan con la línea «Llamada pactada: …» (sin compromiso enlazado) también frena.
     *
     * @return void
     */
    public function test_tarea_del_embudo_con_llamada_pactada_frena(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $this->tarea_de_juan($lead, ['created_via' => 'embudo_prueba_creada']);

        $this->assertSame('acuerdo_vigente', $this->empujar_hoy($client, $lead)['estado']);
        $this->assertSame([], $this->pasos_enviados());
    }

    /**
     * Control (falsos positivos): tarea del embudo SIN llamada pactada, tarea de otro lead y tarea de otro tipo no frenan.
     *
     * @return void
     */
    public function test_tareas_ajenas_o_sin_llamada_no_frenan(): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $this->tarea_de_juan($lead, ['created_via' => 'embudo_prueba_creada', 'content' => 'Creó su prueba, miralo.']);
        $otro = Lead::create(['contact_name' => 'Otro', 'company_name' => 'Otro SRL', 'phone' => '+5493415550111', 'status' => 'prueba_activa']);
        $this->tarea_de_juan($otro);
        $this->tarea_de_juan($lead, ['created_via' => 'admin', 'content' => 'Llamada pactada: algo']);

        $this->assertNotSame('acuerdo_vigente', $this->empujar_hoy($client, $lead)['estado']);
        $this->assertSame(['cc_prueba_paso_importo_v2'], $this->pasos_enviados(), 'Una tarea ajena frenó el empujón.');
    }

    /**
     * Formas de levantar el acuerdo.
     *
     * @return array<string, array<int, string>>
     */
    public function formas_de_cerrar_la_tarea(): array
    {
        return [
            'tarea cumplida'           => ['cumplida'],
            'compromiso cancelado'     => ['cancelado'],
            'llamada vencida sin hacer' => ['vencida'],
        ];
    }

    /**
     * Cumplida (`is_done`), cancelada (el compromiso quedó `cancelado`) o vencida (la llamada pactada pasó hace más de 2 días y nadie la
     * hizo) ⇒ vuelve a empujar.
     *
     * @param string $forma Cómo se cierra.
     *
     * @dataProvider formas_de_cerrar_la_tarea
     *
     * @return void
     */
    public function test_tarea_cumplida_cancelada_o_vencida_vuelve_a_empujar(string $forma): void
    {
        [$client, $lead] = $this->negocio_en_prueba();
        $this->instancia_dice(['ingreso']);
        $tarea = $this->tarea_de_juan($lead);
        $this->compromiso_ejecutado($lead, $tarea, $forma === 'vencida' ? ['vence_at' => now()] : []);
        $this->assertSame('acuerdo_vigente', $this->empujar_hoy($client, $lead)['estado'], 'Con la tarea abierta tenía que frenar.');

        if ($forma === 'cumplida') {
            $tarea->is_done = true;
            $tarea->save();
        } elseif ($forma === 'cancelado') {
            LeadCompromiso::query()->where('lead_id', $lead->id)->update(['status' => LeadCompromiso::STATUS_CANCELADO]);
        }

        /* La vencida se prueba tres días después de la llamada pactada (pasó la gracia de 2 días); el resto, al día siguiente. */
        $this->clavar_el_instante($forma === 'vencida' ? '2026-12-05 11:00:00' : '2026-12-02 11:00:00');
        $this->empujar_hoy($client, $lead);

        $this->assertSame(['cc_prueba_paso_importo_v2'], $this->pasos_enviados(), 'Levantado el acuerdo (' . $forma . ') no volvió a salir el paso.');
    }
}
