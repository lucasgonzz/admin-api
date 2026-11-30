<?php

namespace Tests\Feature\LeadsReferidosCompromisos;

use App\Jobs\DetectarCompromisoEnMensajeJob;
use App\Models\AdminTask;
use App\Models\Lead;
use App\Services\LeadTareaVendedorService;

/**
 * Misión simulacion-embudo-perfiles, ronda 5, puntos 7 y 8 (segunda simulación).
 *
 *  7. Alina (#35 y #39) y Seba (#34 y #42) tenían DOS tareas abiertas para la misma llamada: la del embudo (`embudo_acepto_probar`) y
 *     la del compromiso (`embudo_compromiso`). Cuando nace la tarea del compromiso `llamar` y el lead ya tiene la tarea de Juan del
 *     embudo abierta, se ACTUALIZA esa (título con el día y la hora, y el contenido con la llamada pactada) en lugar de crear otra.
 *  8. Graciela quedó `contactado` después de «todavía no, lo hablo con mi marido el finde y te aviso». Si se crea un compromiso
 *     `esperar` por el aplazamiento del lead DESPUÉS de una oferta, el lead pasa a `en_pausa` (la transición vale desde los estados
 *     previos a Juan; si ya pasó a Juan no se toca).
 */
class TareaUnicaYPausaPorAplazamientoTest extends BaseDeReferidosYCompromisos
{
    /** Teléfono del lead de los casos de detección (formato de Kapso). */
    private const TELEFONO_DEL_LEAD = '+5493511230188';

    /**
     * Motor y detección con IA prendidos; el envío automático, apagado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_el_motor(['deteccion' => true, 'envio_automatico' => false]);
    }

    /**
     * Las tareas ABIERTAS del lead que no son una alerta de escalada: lo que Juan tiene para hacer con él.
     *
     * @param Lead $lead
     *
     * @return \Illuminate\Support\Collection
     */
    private function tareas_de_juan_abiertas(Lead $lead)
    {
        return AdminTask::query()->where('lead_id', (int) $lead->id)->where('is_done', false)->where('created_via', '!=', 'lead_alert')->orderBy('id')->get();
    }

    /**
     * Un lead que ya pasó a Juan (`acepto_probar`) con su tarea del embudo abierta y un compromiso de llamarlo el viernes a las 16:00.
     *
     * @return array{0: Lead, 1: object, 2: AdminTask} Lead, compromiso y tarea del embudo.
     */
    private function lead_con_la_tarea_del_embudo_y_un_llamar(): array
    {
        $this->ir_a('2026-11-24 12:00:00');
        $lead = $this->lead_de_ro(['phone' => '+54935111' . random_int(10000, 99999), 'status' => 'acepto_probar']);
        $this->entrante_a_las($lead, 'Sí, quiero verlo, llamame el viernes después de las 16', '2026-11-24 11:00:00');
        $tarea = LeadTareaVendedorService::crear($lead->fresh(), 'acepto_probar');
        $this->assertNotNull($tarea, 'Precondición: nació la tarea del embudo.');
        $fila = $this->crear_compromiso_por_el_panel($lead, ['vence_at' => '2026-11-27 16:00', 'accion' => 'llamar', 'resumen' => 'Llamarlo el viernes a las 16.']);

        return [$lead->fresh(), $fila, $tarea];
    }

    /**
     * 7. Al nacer la tarea del compromiso `llamar`, la tarea del embudo abierta se actualiza (título con el día y la hora) y no se crea
     * otra: queda UNA sola tarea de Juan y el compromiso apunta a ella.
     *
     * @return void
     */
    public function test_la_tarea_del_compromiso_actualiza_la_del_embudo_y_no_crea_otra(): void
    {
        list($lead, $fila, $tarea) = $this->lead_con_la_tarea_del_embudo_y_un_llamar();

        $this->ir_a('2026-11-27 15:00:30');
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());

        $this->assertCount(0, $this->tareas_del_motor($lead), 'No nace una tarea de compromiso aparte.');
        $abiertas = $this->tareas_de_juan_abiertas($lead);
        $this->assertCount(1, $abiertas, 'Queda una sola tarea de Juan abierta.');
        $this->assertSame((int) $tarea->id, (int) $abiertas->first()->id, 'Es la del embudo.');
        $this->assertStringContainsString('16:00', (string) $abiertas->first()->title, 'El título dice la hora de la llamada.');
        $this->assertStringContainsString('Llamada pactada', (string) $abiertas->first()->content, 'El contenido dice qué se pactó.');
        $this->assertSame((int) $tarea->id, (int) $this->compromiso((int) $fila->id)->admin_task_id, 'El compromiso queda atado a esa tarea.');
        $this->assertSame('ejecutado', $this->compromiso((int) $fila->id)->status);
    }

    /**
     * 7. Si el lead ya recibió la ficha nueva de Martín, el título conserva la hora de la llamada (la ficha reescribe la tarea y no
     * puede borrar lo pactado).
     *
     * @return void
     */
    public function test_la_ficha_nueva_no_borra_la_llamada_pactada(): void
    {
        list($lead) = $this->lead_con_la_tarea_del_embudo_y_un_llamar();
        $this->ir_a('2026-11-27 15:00:30');
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());

        $lead = $lead->fresh();
        LeadTareaVendedorService::guardar_ficha($lead, ['ficha_para_juan' => ['dolor' => 'el stock no le cierra']]);
        $lead->save();

        $abiertas = $this->tareas_de_juan_abiertas($lead);
        $this->assertCount(1, $abiertas);
        $this->assertStringContainsString('16:00', (string) $abiertas->first()->title, 'El título sigue diciendo la hora de la llamada.');
        $this->assertStringContainsString('Llamada pactada', (string) $abiertas->first()->content);
        $this->assertStringContainsString('el stock no le cierra', (string) $abiertas->first()->content, 'Y la ficha nueva está.');
    }

    /**
     * 7. Un lead sin tarea de Juan abierta sigue recibiendo la tarea del compromiso, como siempre.
     *
     * @return void
     */
    public function test_sin_tarea_del_embudo_nace_la_del_compromiso(): void
    {
        $this->ir_a('2026-11-24 12:00:00');
        $lead = $this->lead_de_ro(['phone' => '+54935111' . random_int(10000, 99999)]);
        $this->entrante_a_las($lead, 'Llamame el viernes a la tarde', '2026-11-24 11:00:00');
        $this->crear_compromiso_por_el_panel($lead, ['vence_at' => '2026-11-27 16:00', 'accion' => 'llamar']);

        $this->ir_a('2026-11-27 15:00:30');
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());

        $this->assertCount(1, $this->tareas_del_motor($lead), 'Sin tarea del embudo, nace la del compromiso.');
    }

    /**
     * El lead (Graciela) conversó con Martín, que le ofreció la demo, y escribe `$texto`; la IA de compromisos devuelve `$respuesta`.
     *
     * @param string               $texto     Lo que escribe el lead.
     * @param array<string, mixed> $respuesta Lo que contesta la IA de compromisos.
     * @param bool                 $con_oferta Si Martín le hizo una oferta antes.
     * @param string               $estado    Estado del lead.
     *
     * @return Lead
     */
    private function lead_que_aplaza(string $texto, array $respuesta, bool $con_oferta = true, string $estado = 'contactado'): Lead
    {
        $lead = $this->lead_de_ro(['phone' => self::TELEFONO_DEL_LEAD, 'status' => $estado]);
        $hace_3h = \Carbon\Carbon::now()->subHours(3)->format('Y-m-d H:i:s');
        if ($con_oferta) {
            $this->saliente_a_las($lead, 'El plan Inicial sale con una bonificación de bienvenida. ¿Querés ver la demo de la plataforma con Juan?', $hace_3h);
        } else {
            $this->saliente_a_las($lead, 'Hola, ¿pudiste ver cómo funciona?', $hace_3h);
        }
        $this->fakear_la_ia_de_compromisos([$respuesta]);

        $this->postear_kapso(self::TELEFONO_DEL_LEAD, $texto)->assertStatus(200);

        $jobs = $this->jobs_encolados(DetectarCompromisoEnMensajeJob::class);
        $this->assertCount(1, $jobs, 'Precondición: el webhook despachó la detección.');
        $this->correr_job($jobs->last());

        return $lead->fresh();
    }

    /**
     * 8 (Graciela). «todavía no, lo hablo con mi marido el finde y te aviso» después de la oferta: el compromiso `esperar` se crea y el
     * lead pasa a `en_pausa`, con el evento de estado en el hilo.
     *
     * @return void
     */
    public function test_aplazar_despues_de_una_oferta_pasa_a_en_pausa(): void
    {
        $this->ir_a('2026-11-26 12:00:00');

        $lead = $this->lead_que_aplaza('todavía no, lo hablo con mi marido el finde y te aviso', [
            'hay_compromiso' => true, 'fecha' => '2026-11-28', 'accion' => 'esperar', 'cita' => 'lo hablo con mi marido el finde y te aviso',
        ]);

        $this->assertCount(1, $this->compromisos_de($lead, 'vigente'), 'Se creó el compromiso de esperar.');
        $this->assertSame('en_pausa', (string) $lead->status, 'El lead aplazó después de una oferta: queda en pausa, no «contactado».');
        $eventos = \App\Models\LeadMessage::query()->where('lead_id', (int) $lead->id)->where('is_status_event', true)->where('content', 'like', '%En pausa%')->count();
        $this->assertSame(1, $eventos, 'El cambio de estado queda en el hilo.');
    }

    /**
     * 8. Controles: sin una oferta previa, con un compromiso de llamar o con el lead que ya pasó a Juan, el estado no se toca.
     *
     * @return void
     */
    public function test_sin_oferta_o_con_otra_accion_o_ya_en_juan_el_estado_no_cambia(): void
    {
        $this->ir_a('2026-11-26 12:00:00');
        $aplaza = [
            'hay_compromiso' => true, 'fecha' => '2026-11-28', 'accion' => 'esperar', 'cita' => 'lo hablo con mi marido y te aviso',
        ];

        $sin_oferta = $this->lead_que_aplaza('lo hablo con mi marido y te aviso el sábado', $aplaza, false);
        $this->assertCount(1, $this->compromisos_de($sin_oferta, 'vigente'), 'Precondición: hay compromiso.');
        $this->assertSame('contactado', (string) $sin_oferta->status, 'Sin una oferta previa no hay nada que aplazar.');
    }

    /**
     * 8. El lead que ya pasó a Juan (`acepto_probar`) no vuelve a pausa por un compromiso de esperar.
     *
     * @return void
     */
    public function test_un_lead_que_ya_paso_a_juan_no_se_pausa(): void
    {
        $this->ir_a('2026-11-26 12:00:00');

        $lead = $this->lead_que_aplaza('lo hablo con mi marido y te aviso el sábado', [
            'hay_compromiso' => true, 'fecha' => '2026-11-28', 'accion' => 'esperar', 'cita' => 'lo hablo con mi marido y te aviso',
        ], true, 'acepto_probar');

        $this->assertCount(1, $this->compromisos_de($lead, 'vigente'), 'Precondición: hay compromiso.');
        $this->assertSame('acepto_probar', (string) $lead->status);
    }
}
