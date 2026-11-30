<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminTask;
use App\Models\Lead;
use App\Services\LeadTareaVendedorService;

/**
 * Misión simulacion-embudo-perfiles, unidad U5 (criterios CA26 a CA30 del PLAN): la tarea de Juan trae lo que el lead dijo y lo
 * que Martín cotizó y prometió, hay UNA por lead con UN motivo correcto, y se cierra sola si el lead dice que no.
 *
 * Los casos de la simulación del 28/11:
 *  - Alina: pidió que la llamaran «hoy hasta las 13», contó su dolor y Martín le cotizó y le prometió algo; Juan recibió la tarea sin
 *    nada de eso, y al pasar por dos estados recibió DOS tareas.
 *  - Hugo: pidió una llamada y la tarea decía «aceptó probar la plataforma».
 *  - Graciela: dijo que no y la tarea de Juan quedó abierta.
 *
 * El agente manda la clave opcional `ficha_para_juan` (`dolor`, `horario_pedido`, `cotizado`, `prometido`) y `motivo_interes`
 * (`demo`, `llamada`, `implementacion`); el servidor las guarda en `leads.ficha_vendedor` (json) y las vuelca a la tarea.
 *
 * Tests de aceptación EN ROJO: hoy la tarea sólo trae teléfono, rubro y link, y nada la cierra.
 */
class TareaDeJuanConFichaTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * La charla prendida (con Juan creado por la base).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
    }

    /**
     * Lleva al lead por un sí explícito: oferta de Martín, «dale, sí» del lead y el turno con `acepto_probar` y la cita.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $extra Claves del paquete que se suman (`ficha_para_juan`, `motivo_interes`…).
     *
     * @return void
     */
    private function aceptar_con_un_si(Lead $lead, array $extra = []): void
    {
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, '¿Te gustaría ver la plataforma en una demo con Juan?');
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'dale, sí');

        $this->turno($lead, $this->paquete_ia('Genial, anotado.', 'acepto_probar', 'conversacional', [], array_merge(['cita_del_si' => 'dale, sí'], $extra)));
    }

    /**
     * Las tareas del embudo (`embudo_%`) abiertas del lead.
     *
     * @param Lead $lead
     *
     * @return \Illuminate\Support\Collection
     */
    private function tareas_abiertas_del_embudo(Lead $lead)
    {
        return AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'like', 'embudo\\_%')
            ->where('created_via', '!=', 'embudo_compromiso')->where('is_done', false)->orderBy('id')->get();
    }

    /**
     * CA26 (Alina). Un sí válido con `ficha_para_juan` (horario, dolor, cotizado, prometido): la tarea tiene las cuatro líneas y
     * `leads.ficha_vendedor` las guarda.
     *
     * @return void
     */
    public function test_la_tarea_trae_la_ficha(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->aceptar_con_un_si($lead, [
            'motivo_interes'  => 'demo',
            'ficha_para_juan' => [
                'horario_pedido' => 'hoy hasta las 13',
                'dolor'          => 'no sabe el stock de los dos locales',
                'cotizado'       => 'Empresa $91.350 los primeros 3 meses',
                'prometido'      => 'que Juan la llama antes de la 1',
            ],
        ]);

        $tareas = $this->tareas_abiertas_del_embudo($lead);
        $this->assertCount(1, $tareas, 'Una sola tarea para Juan.');
        $contenido = (string) $tareas[0]->content;
        $this->assertStringContainsString('Horario pedido: hoy hasta las 13', $contenido);
        $this->assertStringContainsString('Dolor: no sabe el stock de los dos locales', $contenido);
        $this->assertStringContainsString('Cotizado por Martín: Empresa $91.350 los primeros 3 meses', $contenido);
        $this->assertStringContainsString('Prometido por Martín: que Juan la llama antes de la 1', $contenido);
        $this->assertStringEndsWith(': quiere ver la demo', (string) $tareas[0]->title, 'Con motivo_interes demo el título dice que quiere ver la demo.');

        $ficha = $lead->fresh()->ficha_vendedor;
        $this->assertIsArray($ficha, 'La ficha queda guardada en el lead como arreglo.');
        $this->assertSame('hoy hasta las 13', $ficha['horario_pedido']);
        $this->assertSame('no sabe el stock de los dos locales', $ficha['dolor']);
        $this->assertSame('Empresa $91.350 los primeros 3 meses', $ficha['cotizado']);
        $this->assertSame('que Juan la llama antes de la 1', $ficha['prometido']);
    }

    /**
     * CA27. El mismo lead pasa después a `implementacion_pedida` (con un sí válido): sigue habiendo UNA sola tarea abierta del
     * embudo y su título dice «…: pidió la implementación».
     *
     * @return void
     */
    public function test_un_solo_motivo_sin_duplicada(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->aceptar_con_un_si($lead, ['motivo_interes' => 'demo']);
        $this->assertCount(1, $this->tareas_abiertas_del_embudo($lead), 'Precondición: una tarea después del primer sí.');

        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, 'Si querés, también te cargamos todo nosotros. ¿Lo hacemos?');
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'sí, quiero que me lo carguen ustedes');
        $this->turno($lead, $this->paquete_ia('Perfecto, lo dejamos armado con Juan.', 'implementacion_pedida', 'conversacional', [], [
            'cita_del_si'    => 'sí, quiero que me lo carguen ustedes',
            'motivo_interes' => 'implementacion',
        ]));

        $this->assertSame('implementacion_pedida', (string) $lead->fresh()->status, 'Precondición: el segundo sí se aplicó.');
        $tareas = $this->tareas_abiertas_del_embudo($lead);
        $this->assertCount(1, $tareas, 'Pasar por dos estados no duplica la tarea de Juan.');
        $this->assertStringEndsWith(': pidió la implementación', (string) $tareas[0]->title);
    }

    /**
     * CA28 (Hugo). `motivo_interes: "llamada"`: el título dice «…: pidió que lo llamen» y no «aceptó probar».
     *
     * @return void
     */
    public function test_llamada_pedida_se_titula_asi(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->aceptar_con_un_si($lead, ['motivo_interes' => 'llamada']);

        $tareas = $this->tareas_abiertas_del_embudo($lead);
        $this->assertCount(1, $tareas);
        $this->assertStringEndsWith(': pidió que lo llamen', (string) $tareas[0]->title);
        $this->assertStringNotContainsString('aceptó probar', (string) $tareas[0]->title);
    }

    /**
     * CA29 (Graciela). Un lead con la tarea del embudo abierta pasa a `en_pausa`: la tarea queda cerrada con la nota «Cerrada sola:
     * el lead pasó a …»; ídem `cerrado_perdido`; una `embudo_compromiso` abierta NO se cierra.
     *
     * @return void
     */
    public function test_en_pausa_y_perdido_cierran_la_tarea(): void
    {
        foreach (['en_pausa', 'cerrado_perdido'] as $estado) {
            $lead = $this->crear_lead_del_tablero('contactado');
            $tarea = LeadTareaVendedorService::crear($lead, 'acepto_probar');
            $this->assertNotNull($tarea, 'Precondición: la tarea del embudo existe.');
            $compromiso = $this->crear_tarea(['lead_id' => (int) $lead->id, 'created_via' => 'embudo_compromiso', 'title' => 'Llamar: quedaron para hoy']);

            $lead->status = $estado;
            $lead->save();

            $tarea = $tarea->fresh();
            $this->assertTrue((bool) $tarea->is_done, 'La tarea de Juan se cierra sola al pasar a «' . $estado . '».');
            $this->assertStringContainsString('Cerrada sola: el lead pasó a', (string) $tarea->content, 'Deja la nota de por qué se cerró.');
            $this->assertFalse((bool) $compromiso->fresh()->is_done, 'La tarea de un compromiso (algo acordado con el lead) no se cierra sola.');
        }
    }

    /**
     * CA30. Una ficha nueva en un turno posterior, con la tarea abierta, actualiza el contenido de la tarea (y conserva lo ya
     * cargado).
     *
     * @return void
     */
    public function test_la_ficha_nueva_refresca_la_tarea(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->aceptar_con_un_si($lead, ['ficha_para_juan' => ['dolor' => 'se le pisan los precios entre los dos locales']]);
        $tarea = $this->tareas_abiertas_del_embudo($lead)->first();
        $this->assertNotNull($tarea, 'Precondición: la tarea existe.');
        $this->assertStringNotContainsString('Horario pedido', (string) $tarea->content);

        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'a la tarde después de las 16 me viene bien');
        $this->turno($lead, $this->paquete_ia('Perfecto, se lo paso a Juan.', 'acepto_probar', 'conversacional', [], [
            'ficha_para_juan' => ['horario_pedido' => 'después de las 16'],
        ]));

        $tareas = $this->tareas_abiertas_del_embudo($lead);
        $this->assertCount(1, $tareas, 'Sigue siendo una sola tarea.');
        $contenido = (string) $tareas[0]->content;
        $this->assertStringContainsString('Horario pedido: después de las 16', $contenido, 'La ficha nueva llega a la tarea abierta.');
        $this->assertStringContainsString('Dolor: se le pisan los precios entre los dos locales', $contenido, 'Y lo que ya estaba se conserva.');
    }
}
