<?php

namespace Tests\Feature\LeadsReferidosCompromisos;

use App\Jobs\DetectarCompromisoEnMensajeJob;
use App\Models\Lead;

/**
 * Misión simulacion-embudo-perfiles, unidad U6 (criterios CA31 a CA34 del PLAN): el compromiso guarda la FRANJA horaria que pidió
 * el lead («después de las 16», «hasta la 1») y la tarea de «volver a llamar» nace ANTES de la hora, no a la hora.
 *
 * Los casos de la simulación del 28/11:
 *  - Seba pidió «llamame el viernes después de las 16» y el compromiso quedó a las 10:00 (la hora por defecto), sin la franja.
 *  - Alina pidió «llamame hoy hasta la 1» a las 10:01 y el compromiso, a las 10:00 de hoy, ya estaba vencido: se perdió.
 *  - La tarea de «Llamar a X: quedaron para hoy» nacía a la hora, cuando Juan ya tendría que estar llamando.
 *
 * Contrato (PLAN §2, U6): la IA de compromisos devuelve `desde` y/o `hasta` (HH:MM); el compromiso guarda `hora_desde` y
 * `hora_hasta`; sin hora explícita `vence_at` = fecha + `desde`, o fecha + (`hasta` − 60 min); `leads:compromisos` toma también los
 * `llamar` que vencen dentro de los próximos 60 minutos; `escribir` y `esperar` siguen a la hora.
 *
 * Tests de aceptación EN ROJO: hoy no existen `hora_desde`/`hora_hasta` ni la anticipación.
 */
class FranjaHorariaDelCompromisoTest extends BaseDeReferidosYCompromisos
{
    /** Teléfono del lead de los casos de detección (formato de Kapso). */
    private const TELEFONO_DEL_LEAD = '+5493511230099';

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
     * El lead (Ro) conversando, con un mensaje nuestro anterior, y el lead escribe `$texto` por el webhook real; después corre el
     * job de detección con la IA simulada devolviendo `$respuesta`.
     *
     * @param string               $texto     Lo que escribe el lead.
     * @param array<string, mixed> $respuesta Lo que contesta la IA de compromisos.
     *
     * @return Lead
     */
    private function lead_que_escribe_y_se_detecta(string $texto, array $respuesta): Lead
    {
        $lead = $this->lead_de_ro(['phone' => self::TELEFONO_DEL_LEAD]);
        $this->saliente_a_las($lead, 'Hola, ¿pudiste ver cómo funciona?', \Carbon\Carbon::now()->subHours(3)->format('Y-m-d H:i:s'));
        $this->fakear_la_ia_de_compromisos([$respuesta]);

        $this->postear_kapso(self::TELEFONO_DEL_LEAD, $texto)->assertStatus(200);

        $jobs = $this->jobs_encolados(DetectarCompromisoEnMensajeJob::class);
        $this->assertCount(1, $jobs, 'Precondición: el webhook despachó la detección.');
        $this->correr_job($jobs->last());

        return $lead;
    }

    /**
     * CA31 (Seba). La IA contesta `{fecha: viernes, accion: llamar, desde: "16:00"}`: el compromiso vence el viernes a las 16:00
     * y guarda `hora_desde = "16:00"`.
     *
     * @return void
     */
    public function test_despues_de_las_16(): void
    {
        $this->ir_a('2026-11-26 12:00:00');

        $lead = $this->lead_que_escribe_y_se_detecta('llamame el viernes después de las 16', [
            'hay_compromiso' => true, 'fecha' => '2026-11-27', 'accion' => 'llamar', 'desde' => '16:00', 'cita' => 'llamame el viernes después de las 16',
        ]);

        $compromisos = $this->compromisos_de($lead, 'vigente');
        $this->assertCount(1, $compromisos, 'Se creó el compromiso.');
        $this->assertSame('2026-11-27 16:00:00', $this->fecha_ar($compromisos->first()->vence_at), 'Vence a las 16:00 y no a la hora por defecto.');
        $this->assertSame('16:00', $compromisos->first()->hora_desde ?? null, 'Guarda la franja pedida por el lead.');
    }

    /**
     * CA32 (Alina). A las 10:01 del lunes, `{fecha: hoy, accion: llamar, hasta: "13:00"}`: vence el lunes a las 12:00 (una hora
     * antes del tope) y guarda `hora_hasta = "13:00"`.
     *
     * @return void
     */
    public function test_hasta_la_una(): void
    {
        $this->ir_a('2026-11-23 10:01:00');

        $lead = $this->lead_que_escribe_y_se_detecta('llamame hoy hasta la 1', [
            'hay_compromiso' => true, 'fecha' => '2026-11-23', 'accion' => 'llamar', 'hasta' => '13:00', 'cita' => 'llamame hoy hasta la 1',
        ]);

        $compromisos = $this->compromisos_de($lead, 'vigente');
        $this->assertCount(1, $compromisos, 'Se creó el compromiso (hoy todavía no venció).');
        $this->assertSame('2026-11-23 12:00:00', $this->fecha_ar($compromisos->first()->vence_at), 'Vence una hora antes del tope pedido.');
        $this->assertSame('13:00', $compromisos->first()->hora_hasta ?? null, 'Guarda el tope pedido por el lead.');
    }

    /**
     * CA33. Un compromiso `llamar` a las 16:00: a las 14:59 `leads:compromisos` no crea la tarea; a las 15:00 crea una, con
     * «16:00» en el título.
     *
     * @return void
     */
    public function test_la_tarea_de_llamar_nace_una_hora_antes(): void
    {
        $this->ir_a('2026-11-24 12:00:00');
        $lead = $this->lead_de_ro(['phone' => '+54935111' . random_int(10000, 99999)]);
        $this->entrante_a_las($lead, 'Llamame el viernes a la tarde', '2026-11-24 11:00:00');
        $this->crear_compromiso_por_el_panel($lead, ['vence_at' => '2026-11-27 16:00', 'accion' => 'llamar', 'resumen' => 'Llamarlo el viernes a las 16.']);

        $this->ir_a('2026-11-27 14:59:00');
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());
        $this->assertCount(0, $this->tareas_del_motor($lead), 'A las 14:59 todavía falta más de una hora.');

        $this->ir_a('2026-11-27 15:00:30');
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());
        $tareas = $this->tareas_del_motor($lead);
        $this->assertCount(1, $tareas, 'A las 15:00 la tarea ya existe: nace una hora antes.');
        $this->assertStringContainsString('16:00', (string) $tareas->first()->title, 'El título dice la hora acordada.');
    }

    /**
     * CA34. Un compromiso `escribir` a las 16:00 NO se ejecuta a las 15:30: la anticipación es sólo de `llamar` (la tarea es para
     * Juan; un mensaje al lead sale a su hora). Con un `llamar` de la misma hora como control: ése sí nació.
     *
     * @return void
     */
    public function test_escribir_no_se_adelanta(): void
    {
        $this->ir_a('2026-11-24 12:00:00');
        $control = $this->lead_de_ro(['phone' => '+54935111' . random_int(10000, 99999)]);
        $this->entrante_a_las($control, 'Llamame el viernes a la tarde', '2026-11-24 11:00:00');
        $this->crear_compromiso_por_el_panel($control, ['vence_at' => '2026-11-27 16:00', 'accion' => 'llamar']);

        $lead = $this->lead_de_ro(['phone' => '+54935111' . random_int(10000, 99999)]);
        $this->entrante_a_las($lead, 'Escribime el viernes a la tarde', '2026-11-24 11:30:00');
        $fila = $this->crear_compromiso_por_el_panel($lead, ['vence_at' => '2026-11-27 16:00', 'accion' => 'escribir', 'resumen' => 'Retomar lo del local.']);
        $this->fakear_la_ia_de_compromisos([$this->texto_valido_de_martin()]);

        $this->ir_a('2026-11-27 15:30:00');
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());

        $this->assertCount(1, $this->tareas_del_motor($control), 'Control: el compromiso de llamar sí se adelantó una hora.');
        $this->assertSame('vigente', $this->compromiso((int) $fila->id)->status, 'El de escribir sigue vigente: sale a su hora.');
        $this->assertCount(0, $this->mensajes_del_motor($lead), 'No se escribió antes de la hora.');
        $this->assertSame([], $this->envios->textos);
    }
}
