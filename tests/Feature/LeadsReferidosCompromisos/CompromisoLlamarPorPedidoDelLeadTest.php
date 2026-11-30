<?php

namespace Tests\Feature\LeadsReferidosCompromisos;

use App\Jobs\DetectarCompromisoEnMensajeJob;
use App\Models\Lead;

/**
 * Misión simulacion-embudo-perfiles, ronda 5, punto 4 (segunda simulación): la clasificación del compromiso.
 *
 *  - Seba: «sí quiero probarlo pero recién el viernes, después de las 16» quedó `esperar` («el lead quedó en avisar») y el viernes
 *    no nació ninguna tarea de llamar. Quien acepta o pide que lo contacten en un día o franja es `llamar` (Juan lo llama ese día en
 *    la franja); `esperar` es sólo cuando el LEAD dice que él va a avisar o escribir. La regla vive en el prompt y TAMBIÉN en código,
 *    porque el prompt no alcanza: si el texto del lead pide el contacto (o acepta probar) y no dice que él avisa, y la IA devuelve
 *    `esperar`, se corrige a `llamar`.
 *  - Valeria: «llamame después de las 5» SIN fecha no creó compromiso (el horario quedó sólo en la ficha). Sin fecha el compromiso es
 *    para hoy, o para mañana si esa hora ya pasó.
 *
 * Los tests arman el caso por el webhook real y corren el job de detección con la IA de compromisos simulada.
 */
class CompromisoLlamarPorPedidoDelLeadTest extends BaseDeReferidosYCompromisos
{
    /** Teléfono del lead de los casos (formato de Kapso). */
    private const TELEFONO_DEL_LEAD = '+5493511230177';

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
     * El lead conversando escribe `$texto` por el webhook real y corre el job de detección con la IA simulada (`$respuesta`).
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
     * Seba. La IA devuelve `esperar` para «sí quiero probarlo pero recién el viernes, después de las 16»: el código lo corrige a
     * `llamar`, que vence el viernes a las 16:00 (no a las 16:30 de un `esperar`) y guarda la franja.
     *
     * @return void
     */
    public function test_aceptar_para_un_dia_y_franja_es_llamar_aunque_la_ia_diga_esperar(): void
    {
        $this->ir_a('2026-11-26 12:00:00');

        $lead = $this->lead_que_escribe_y_se_detecta('si quiero probarlo pero recien el viernes, despues de las 16', [
            'hay_compromiso' => true, 'fecha' => '2026-11-27', 'accion' => 'esperar', 'desde' => '16:00', 'cita' => 'recien el viernes, despues de las 16',
        ]);

        $compromisos = $this->compromisos_de($lead, 'vigente');
        $this->assertCount(1, $compromisos, 'Se creó el compromiso.');
        $this->assertSame('llamar', (string) $compromisos->first()->accion, 'Aceptó y pidió el viernes después de las 16: lo llama Juan, no «quedó en avisar».');
        $this->assertSame('2026-11-27 16:00:00', $this->fecha_ar($compromisos->first()->vence_at), 'Vence a las 16:00 (franja de un llamar), no a las 16:30.');
        $this->assertSame('16:00', $compromisos->first()->hora_desde ?? null);
    }

    /**
     * Pedir que lo llamen («llamame el viernes a la mañana») con `esperar` de la IA: también `llamar`.
     *
     * @return void
     */
    public function test_pedir_que_lo_llamen_es_llamar_aunque_la_ia_diga_esperar(): void
    {
        $this->ir_a('2026-11-26 12:00:00');

        $lead = $this->lead_que_escribe_y_se_detecta('Llamame el viernes a la mañana', [
            'hay_compromiso' => true, 'fecha' => '2026-11-27', 'accion' => 'esperar', 'cita' => 'Llamame el viernes a la mañana',
        ]);

        $compromisos = $this->compromisos_de($lead, 'vigente');
        $this->assertCount(1, $compromisos);
        $this->assertSame('llamar', (string) $compromisos->first()->accion);
    }

    /**
     * El control: si el LEAD dice que él avisa, `esperar` se respeta (la corrección no es indiscriminada).
     *
     * @return void
     */
    public function test_si_el_lead_dice_que_el_avisa_sigue_siendo_esperar(): void
    {
        $this->ir_a('2026-11-26 12:00:00');

        $lead = $this->lead_que_escribe_y_se_detecta('lo hablo con mi socio y el viernes después de las 16 te aviso yo', [
            'hay_compromiso' => true, 'fecha' => '2026-11-27', 'accion' => 'esperar', 'desde' => '16:00', 'cita' => 'el viernes después de las 16 te aviso yo',
        ]);

        $compromisos = $this->compromisos_de($lead, 'vigente');
        $this->assertCount(1, $compromisos);
        $this->assertSame('esperar', (string) $compromisos->first()->accion, 'Dijo que él avisa: sigue siendo esperar.');
    }

    /**
     * Valeria. «llamame después de las 5» sin fecha, a las 12:00: compromiso `llamar` para HOY a las 17:00.
     *
     * @return void
     */
    public function test_llamame_despues_de_las_5_sin_fecha_es_para_hoy(): void
    {
        $this->ir_a('2026-11-23 12:00:00');

        $lead = $this->lead_que_escribe_y_se_detecta('llamame después de las 5', [
            'hay_compromiso' => true, 'accion' => 'llamar', 'desde' => '17:00', 'cita' => 'llamame después de las 5',
        ]);

        $compromisos = $this->compromisos_de($lead, 'vigente');
        $this->assertCount(1, $compromisos, 'Sin fecha igual se crea el compromiso.');
        $this->assertSame('llamar', (string) $compromisos->first()->accion);
        $this->assertSame('2026-11-23 17:00:00', $this->fecha_ar($compromisos->first()->vence_at), 'Hoy a las 17:00.');
    }

    /**
     * Sin fecha y con la hora ya pasada («llamame después de las 5» a las 18:30): es para MAÑANA.
     *
     * @return void
     */
    public function test_sin_fecha_y_con_la_hora_ya_pasada_es_para_manana(): void
    {
        $this->ir_a('2026-11-23 18:30:00');

        $lead = $this->lead_que_escribe_y_se_detecta('llamame después de las 5', [
            'hay_compromiso' => true, 'accion' => 'llamar', 'desde' => '17:00', 'cita' => 'llamame después de las 5',
        ]);

        $compromisos = $this->compromisos_de($lead, 'vigente');
        $this->assertCount(1, $compromisos);
        $this->assertSame('2026-11-24 17:00:00', $this->fecha_ar($compromisos->first()->vence_at), 'Mañana a las 17:00.');
    }

    /**
     * Si la IA ni siquiera ve el compromiso («llamame después de las 5» sin día), el código lo arma: el pedido de que lo llamen más
     * una hora es un compromiso `llamar` para hoy.
     *
     * @return void
     */
    public function test_si_la_ia_no_lo_ve_el_pedido_explicito_de_llamada_igual_crea_el_compromiso(): void
    {
        $this->ir_a('2026-11-23 12:00:00');

        $lead = $this->lead_que_escribe_y_se_detecta('Llamame después de las 5 por favor', ['hay_compromiso' => false]);

        $compromisos = $this->compromisos_de($lead, 'vigente');
        $this->assertCount(1, $compromisos, 'El pedido explícito de llamada con hora es un compromiso aunque la IA no lo haya visto.');
        $this->assertSame('llamar', (string) $compromisos->first()->accion);
        $this->assertSame('2026-11-23 17:00:00', $this->fecha_ar($compromisos->first()->vence_at));
    }
}
