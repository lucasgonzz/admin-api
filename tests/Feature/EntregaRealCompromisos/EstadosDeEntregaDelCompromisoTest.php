<?php

namespace Tests\Feature\EntregaRealCompromisos;

/**
 * CA1, CA2 y CA4 de la misión entrega-real-compromisos: «aceptado por la API» NO es «entregado».
 *
 * Un compromiso `escribir` vencido, con el motor y el envío automático prendidos, manda su mensaje. Cuando la API de
 * WhatsApp lo acepta (hay wamid) el compromiso NO está ejecutado: queda `esperando` (con la entrega en `enviado`) hasta que
 * Meta confirme `delivered` o `read`. Recién ahí pasa a `ejecutado`. Si Meta no dice nada en 4 horas, el compromiso va a
 * `revisar` con una tarea para Juan (y si el estado llega después, igual se corrige solo, sin otra tarea).
 *
 * Hoy están EN ROJO: la API acepta y el compromiso queda `ejecutado` en el acto (`LeadCompromisoService::dejar_el_mensaje`).
 */
class EstadosDeEntregaDelCompromisoTest extends BaseDeEntregaReal
{
    /**
     * CA1. Ventana abierta, la API acepta el texto: el compromiso queda `esperando` con la entrega `enviado`, sin
     * `ejecutado_at`, con `esperando_desde`; el mensaje del hilo queda `enviado`.
     *
     * @return void
     */
    public function test_aceptado_por_la_api_queda_esperando_y_no_ejecutado(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(true);

        $this->assertNotNull($mensaje, 'El motor dejó su mensaje en el hilo.');
        $this->assertSame('enviado', (string) $mensaje->status, 'La API lo aceptó: el mensaje quedó enviado.');
        $this->assertCount(1, $this->envios->textos, 'Salió un solo texto.');

        $this->assertSame('esperando', $fila->status, 'Aceptado por la API NO es ejecutado: falta que Meta confirme la entrega.');
        $this->assertSame('enviado', $this->columna($fila, 'entrega'));
        $this->assertNull($fila->ejecutado_at, 'Todavía no se ejecutó.');
        $this->assertNotNull($this->columna($fila, 'esperando_desde'), 'Se anota desde cuándo se espera la confirmación.');
        $this->assertCount(0, $this->tareas_del_motor($lead), 'Esperar la entrega no genera tareas.');
    }

    /**
     * CA1. Ventana cerrada y plantilla aprobada: igual, queda `esperando` con la entrega `enviado`.
     *
     * @return void
     */
    public function test_plantilla_aceptada_queda_esperando(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(false);

        $this->assertNotNull($mensaje);
        $this->assertCount(1, $this->envios->plantillas, 'Salió la plantilla, una vez.');
        $this->assertSame('enviado', (string) $mensaje->status);

        $this->assertSame('esperando', $fila->status, 'Plantilla aceptada por la API: falta la confirmación de Meta.');
        $this->assertSame('enviado', $this->columna($fila, 'entrega'));
        $this->assertNull($fila->ejecutado_at);
    }

    /**
     * CA2. Sobre el compromiso `esperando`, el webhook `delivered` (firmado) lo pasa a `ejecutado`, con la entrega
     * `entregado` y `ejecutado_at`.
     *
     * @return void
     */
    public function test_entregado_ejecuta_el_compromiso(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(true);
        $this->assertSame('esperando', $fila->status, 'Precondición: antes del webhook el compromiso espera.');

        $this->entregado((string) $mensaje->whatsapp_message_id);

        $despues = $this->compromiso((int) $fila->id);
        $this->assertSame('ejecutado', $despues->status, 'Meta confirmó la entrega: ahora sí está ejecutado.');
        $this->assertSame('entregado', $this->columna($despues, 'entrega'));
        $this->assertNotNull($despues->ejecutado_at);
        $this->assertSame('entregado', (string) $mensaje->fresh()->whatsapp_delivery_status);
    }

    /**
     * CA2. Un `read` que llega sin `delivered` previo también ejecuta el compromiso (la lectura implica la entrega).
     *
     * @return void
     */
    public function test_leido_sin_entregado_ejecuta(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(false);
        $this->assertSame('esperando', $fila->status, 'Precondición: antes del webhook el compromiso espera.');

        $this->leido((string) $mensaje->whatsapp_message_id);

        $despues = $this->compromiso((int) $fila->id);
        $this->assertSame('ejecutado', $despues->status);
        $this->assertSame('leido', $this->columna($despues, 'entrega'));
        $this->assertNotNull($despues->ejecutado_at);
    }

    /**
     * CA4. Sin ningún estado de Meta: a los 239 minutos sigue `esperando`; a los 241 el comando lo pasa a `revisar`
     * con UNA tarea («WhatsApp no confirmó la entrega») para Juan.
     *
     * @return void
     */
    public function test_sin_estado_a_las_4_horas_va_a_revisar(): void
    {
        list($lead, $fila) = $this->dejar_salir_el_compromiso(true);
        $this->assertSame('esperando', $fila->status, 'Precondición.');

        $this->pasar_minutos_desde_el_envio(239);
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());
        $this->assertSame('esperando', $this->compromiso((int) $fila->id)->status, 'A los 239 minutos todavía se espera.');
        $this->assertCount(0, $this->tareas_del_motor($lead));

        $this->pasar_minutos_desde_el_envio(241);
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());

        $this->assertSame('revisar', $this->compromiso((int) $fila->id)->status, 'A las 4 horas sin confirmación va a revisar.');
        $tareas = $this->tareas_del_motor($lead);
        $this->assertCount(1, $tareas, 'Una tarea para Juan.');
        $this->assertStringContainsString('no confirmó la entrega', (string) $tareas->first()->title . ' ' . (string) $tareas->first()->content);
        $this->assertContains((int) $this->juan->id, $this->asignados_de($tareas->first()));

        $this->assertSame(0, $this->correr_el_comando_de_compromisos());
        $this->assertCount(1, $this->tareas_del_motor($lead), 'Otra corrida no duplica la tarea.');
    }

    /**
     * CA4. Pasado el timeout (compromiso en `revisar`), un `delivered` que llega tarde lo lleva a `ejecutado` sin crear otra
     * tarea.
     *
     * @return void
     */
    public function test_entregado_tardio_despues_del_timeout(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(true);
        $this->pasar_minutos_desde_el_envio(241);
        $this->correr_el_comando_de_compromisos();
        $this->assertSame('revisar', $this->compromiso((int) $fila->id)->status, 'Precondición: venció el plazo.');
        $this->assertCount(1, $this->tareas_del_motor($lead), 'Precondición: una tarea.');

        $this->pasar_minutos_desde_el_envio(300);
        $this->entregado((string) $mensaje->whatsapp_message_id);

        $despues = $this->compromiso((int) $fila->id);
        $this->assertSame('ejecutado', $despues->status, 'La entrega real gana aunque llegue tarde.');
        $this->assertSame('entregado', $this->columna($despues, 'entrega'));
        $this->assertCount(1, $this->tareas_del_motor($lead), 'No se crea otra tarea.');
    }

    /**
     * CA4. Un mensaje que quedó SUGERIDO (envío automático apagado) y que nadie aprobó: el compromiso queda `esperando` con la
     * entrega `pendiente` y a las 4 horas va a `revisar` con una tarea «quedó sin aprobar».
     *
     * @return void
     */
    public function test_sugerido_sin_aprobar_va_a_revisar(): void
    {
        $this->prender_el_motor(['envio_automatico' => false]);
        list($lead, $fila) = $this->armar_un_escribir(true);
        $this->fakear_la_ia_de_compromisos([self::TEXTO_DE_MARTIN]);
        $this->llegar_la_hora();

        $this->assertSame('sugerido', (string) $this->mensajes_del_motor($lead)->first()->status, 'Precondición: quedó sugerido.');
        $this->assertSame([], $this->envios->textos, 'No salió nada.');
        $espera = $this->compromiso((int) $fila->id);
        $this->assertSame('esperando', $espera->status, 'Sugerido y sin aprobar tampoco es ejecutado.');
        $this->assertSame('pendiente', $this->columna($espera, 'entrega'));

        $this->pasar_minutos_desde_el_envio(241);
        $this->correr_el_comando_de_compromisos();

        $this->assertSame('revisar', $this->compromiso((int) $fila->id)->status);
        $tareas = $this->tareas_del_motor($lead);
        $this->assertCount(1, $tareas);
        $this->assertStringContainsString('sin aprobar', (string) $tareas->first()->title . ' ' . (string) $tareas->first()->content);
    }

    /**
     * CA4. El barrido de los vencidos corre aunque el motor esté APAGADO: sólo toca filas `esperando`, que sólo existen si
     * el motor estuvo prendido.
     *
     * @return void
     */
    public function test_el_barrido_corre_con_el_motor_apagado(): void
    {
        list($lead, $fila) = $this->dejar_salir_el_compromiso(true);
        $this->assertSame('esperando', $fila->status, 'Precondición.');

        $this->motor_de_compromisos(false);
        $this->pasar_minutos_desde_el_envio(241);
        $this->correr_el_comando_de_compromisos();

        $this->assertSame('revisar', $this->compromiso((int) $fila->id)->status, 'El barrido no depende del interruptor del motor.');
        $this->assertCount(1, $this->tareas_del_motor($lead));
    }
}
