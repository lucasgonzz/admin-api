<?php

namespace Tests\Feature\EntregaRealCompromisos;

use App\Models\AdminSetting;
use Illuminate\Support\Facades\DB;

/**
 * CA8 a CA11 de la misión entrega-real-compromisos: lo que Lucas apaga NO se salta.
 *
 * El mensaje de un compromiso sólo sale solo si TODAS estas condiciones se cumplen: el interruptor general
 * `lead_compromisos_envio_automatico` está prendido, la política de agenda (`AgendaDemoAutomaticaPolicy`) lo permite, el
 * compromiso no pidió `sin_envio_automatico` y no es de los que «escribe Lucas». El interruptor `lead_mensajes_sin_aprobacion`
 * ya NO decide nada en el motor de compromisos. En cualquier otro caso el mensaje queda SUGERIDO, con verificación, y el
 * compromiso espera (entrega `pendiente`). «Escribe Lucas» ni siquiera genera mensaje ni plantilla: deja una tarea.
 *
 * Hoy están EN ROJO: con el interruptor general en 0 y «sin aprobación» en 1 (la configuración de producción) el mensaje sale
 * igual, y no existe `escribe_lucas`.
 */
class InterruptoresQueNoSeSaltanTest extends BaseDeEntregaReal
{
    /**
     * Afirma que el compromiso dejó UN mensaje sugerido (con verificación), que no salió nada por WhatsApp y que el compromiso
     * espera con la entrega `pendiente`.
     *
     * @param \App\Models\Lead $lead
     * @param object           $fila   Fila del compromiso (para el id).
     * @param string           $motivo Qué se está probando (va en los mensajes de falla).
     *
     * @return void
     */
    private function afirmar_que_quedo_sugerido($lead, $fila, string $motivo): void
    {
        $mensajes = $this->mensajes_del_motor($lead);
        $this->assertCount(1, $mensajes, $motivo . ': dejó su mensaje.');
        $this->assertSame('sugerido', (string) $mensajes->first()->status, $motivo . ': tiene que quedar sugerido, no salir.');
        $this->assertTrue((bool) $mensajes->first()->requiere_verificacion, $motivo . ': pasa por la aprobación de una persona.');
        $this->assertSame([], $this->envios->textos, $motivo . ': no sale ningún texto.');
        $this->assertSame([], $this->envios->plantillas, $motivo . ': no sale ninguna plantilla.');

        $compromiso = $this->compromiso((int) $fila->id);
        $this->assertSame('esperando', $compromiso->status, $motivo . ': el compromiso espera la aprobación.');
        $this->assertSame('pendiente', $this->columna($compromiso, 'entrega'));
    }

    /**
     * CA8. Configuración de producción (general en 0, «sin aprobación» en 1), ventana abierta: el mensaje queda `sugerido` con
     * verificación, 0 envíos, compromiso `esperando` con entrega `pendiente`.
     *
     * @return void
     */
    public function test_interruptor_general_apagado_no_sale_aunque_sin_aprobacion_este_prendido(): void
    {
        AdminSetting::set('lead_compromisos_envio_automatico', '0');
        AdminSetting::set('lead_mensajes_sin_aprobacion', '1');
        list($lead, $fila) = $this->armar_un_escribir(true);
        $this->fakear_la_ia_de_compromisos([self::TEXTO_DE_MARTIN]);

        $this->llegar_la_hora();

        $this->afirmar_que_quedo_sugerido($lead, $fila, 'Con el interruptor general apagado');
    }

    /**
     * CA8. Lo mismo con la ventana cerrada y la plantilla aprobada: no se manda ninguna plantilla.
     *
     * @return void
     */
    public function test_interruptor_general_apagado_no_sale_la_plantilla(): void
    {
        AdminSetting::set('lead_compromisos_envio_automatico', '0');
        AdminSetting::set('lead_mensajes_sin_aprobacion', '1');
        $this->plantilla_de_compromiso();
        list($lead, $fila) = $this->armar_un_escribir(false);
        $this->fakear_la_ia_de_compromisos([]);

        $this->llegar_la_hora();

        $this->afirmar_que_quedo_sugerido($lead, $fila, 'Con el interruptor general apagado y la ventana cerrada');
    }

    /**
     * CA9. Interruptor general prendido pero la política de agenda activa y el lead en post-demo (`link_enviado` →
     * `post_demo_manual`): no sale, queda sugerido. Control: con la política APAGADA el mismo lead sí sale (apagada no frena).
     *
     * @return void
     */
    public function test_politica_post_demo_no_sale(): void
    {
        $this->prender_el_motor(['envio_automatico' => true]);
        AdminSetting::set('lead_agenda_demo_automatica_condicional', '1');
        list($lead, $fila) = $this->armar_un_escribir(true, [], ['status' => 'link_enviado']);
        $this->fakear_la_ia_de_compromisos([self::TEXTO_DE_MARTIN]);

        $this->llegar_la_hora();

        $this->afirmar_que_quedo_sugerido($lead, $fila, 'Con la política de agenda reteniendo al lead post-demo');
    }

    /**
     * CA9 (control). La misma situación con la política APAGADA: el mensaje sale (y el compromiso espera la entrega).
     *
     * @return void
     */
    public function test_politica_apagada_no_frena(): void
    {
        $this->prender_el_motor(['envio_automatico' => true]);
        AdminSetting::set('lead_agenda_demo_automatica_condicional', '0');
        list($lead, $fila) = $this->armar_un_escribir(true, [], ['status' => 'link_enviado']);
        $this->fakear_la_ia_de_compromisos([self::TEXTO_DE_MARTIN]);

        $this->llegar_la_hora();

        $this->assertCount(1, $this->envios->textos, 'Control: con la política apagada sale.');
        $this->assertSame('enviado', (string) $this->mensajes_del_motor($lead)->first()->status);
        $this->assertSame('esperando', $this->compromiso((int) $fila->id)->status, 'Y espera la confirmación de entrega.');
    }

    /**
     * CA10. El compromiso marcado `sin_envio_automatico` (lo pidió una persona) no sale aunque el interruptor general esté
     * prendido: queda sugerido.
     *
     * @return void
     */
    public function test_sin_envio_automatico_del_compromiso_no_sale(): void
    {
        $this->prender_el_motor(['envio_automatico' => true]);
        list($lead, $fila) = $this->armar_un_escribir(true);
        DB::table('lead_compromisos')->where('id', (int) $fila->id)->update(['sin_envio_automatico' => 1]);
        $this->fakear_la_ia_de_compromisos([self::TEXTO_DE_MARTIN]);

        $this->llegar_la_hora();

        $this->afirmar_que_quedo_sugerido($lead, $fila, 'Con sin_envio_automatico en el compromiso');
    }

    /**
     * Crea un compromiso `escribir` por la ruta de Claude (`POST claude/leads/{id}/compromisos`, `dry_run=false`) y devuelve la
     * fila.
     *
     * @param \App\Models\Lead     $lead
     * @param array<string, mixed> $cuerpo Pisa el cuerpo.
     *
     * @return object
     */
    private function crear_por_claude($lead, array $cuerpo): object
    {
        $respuesta = $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/leads/' . $lead->id . '/compromisos', array_merge([
            'vence_at' => self::VIERNES, 'accion' => 'escribir', 'dry_run' => false,
        ], $cuerpo));
        $respuesta->assertStatus(201);

        return $this->compromiso((int) $respuesta->json('model.id'));
    }

    /**
     * CA11. «Escribe Lucas» se detecta solo del resumen real («retomar hoy desde el WhatsApp personal de Lucas»); un resumen
     * neutro («Martín le escribe el martes») no lo marca.
     *
     * @return void
     */
    public function test_escribe_lucas_detectado_por_el_resumen(): void
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_prueba();

        $de_lucas = $this->crear_por_claude($lead, ['resumen' => 'Retomar hoy desde el WhatsApp personal de Lucas.']);
        $this->assertSame(1, (int) $this->columna($de_lucas, 'escribe_lucas'), 'El resumen dice que escribe Lucas: queda marcado.');

        $otro = $this->lead_de_prueba();
        $de_martin = $this->crear_por_claude($otro, ['resumen' => 'Martín le escribe el martes para retomar lo del local.']);
        $this->assertNotNull($this->columna($de_martin, 'escribe_lucas'), 'La columna existe (0 por defecto).');
        $this->assertSame(0, (int) $this->columna($de_martin, 'escribe_lucas'), 'Un mensaje de Martín no es «escribe Lucas».');
    }

    /**
     * CA11. El parámetro `escribe_lucas=true` de la ruta de Claude marca el compromiso aunque el resumen sea neutro.
     *
     * @return void
     */
    public function test_escribe_lucas_explicito(): void
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_prueba();

        $fila = $this->crear_por_claude($lead, ['resumen' => 'Retomar lo del local y la carga doble.', 'escribe_lucas' => true]);

        $this->assertSame(1, (int) $this->columna($fila, 'escribe_lucas'), 'El parámetro explícito marca el compromiso.');
    }

    /**
     * CA11. A la hora de un compromiso «escribe Lucas» (ventana cerrada, plantilla aprobada, TODOS los interruptores prendidos):
     * no sale ninguna plantilla ni texto, no hay ningún mensaje del motor, queda UNA tarea «Lucas quedó en escribirle…» y el
     * compromiso `ejecutado` (la ejecución es la tarea) sin entrega.
     *
     * @return void
     */
    public function test_escribe_lucas_no_dispara_plantilla_ni_texto(): void
    {
        $this->prender_el_motor(['envio_automatico' => true]);
        AdminSetting::set('lead_mensajes_sin_aprobacion', '1');
        $this->plantilla_de_compromiso();
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_prueba();
        $this->entrante_a_las($lead, 'Dale, hablamos mañana.', '2026-11-24 11:00:00');
        $fila = $this->crear_por_claude($lead, ['resumen' => 'Retomar hoy desde el WhatsApp personal de Lucas.']);
        $this->fakear_la_ia_de_compromisos([]);

        $this->llegar_la_hora();

        $this->assertCount(0, $this->mensajes_del_motor($lead), 'El motor no deja ningún mensaje.');
        $this->assertSame([], $this->envios->plantillas, 'Ninguna plantilla.');
        $this->assertSame([], $this->envios->textos, 'Ningún texto.');

        $tareas = $this->tareas_del_motor($lead);
        $this->assertCount(1, $tareas, 'Una tarea para confirmar con Lucas.');
        $this->assertStringContainsString('Lucas quedó en escribirle', (string) $tareas->first()->title . ' ' . (string) $tareas->first()->content);

        $despues = $this->compromiso((int) $fila->id);
        $this->assertSame('ejecutado', $despues->status, 'La ejecución es la tarea.');
        $this->assertNull($this->columna($despues, 'entrega'), 'No dejó ningún mensaje: no hay entrega.');
    }
}
