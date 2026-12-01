<?php

namespace Tests\Feature\EntregaRealCompromisos;

/**
 * CA5 y CA6 de la misión entrega-real-compromisos: un mensaje que Meta NO entregó conserva el compromiso para revisar,
 * guarda el motivo de Meta y avisa a Juan con UNA tarea. Nunca reenvía.
 *
 * El motivo viaja en `message.kapso.statuses[*].errors[0]` (medido en el log real: `statuses[0].errors[0]` con `code`,
 * `title` y un `href` que lleva el id del negocio de Meta). Hoy `extract_delivery_failure_reason()` no mira ahí y
 * `whatsapp_send_error` queda en null.
 *
 * Hoy están EN ROJO: el motivo no se guarda y el compromiso queda `ejecutado`.
 */
class FalloDeEntregaDelCompromisoTest extends BaseDeEntregaReal
{
    /**
     * CA5. `failed` 131042 con la forma real de Kapso: el mensaje guarda «Código 131042 — Business eligibility payment issue»
     * (sin el `href` ni el id del negocio), el compromiso va a `revisar` con entrega `fallido`, código y reintentable, y hay
     * UNA tarea para Juan con el código. Repetir el `failed` dos veces más no duplica la tarea ni el registro del fallo.
     * Y no se reenvía nada.
     *
     * @return void
     */
    public function test_fallido_131042_guarda_el_motivo_y_va_a_revisar_con_tarea(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(false);
        $wamid       = (string) $mensaje->whatsapp_message_id;
        $envios_antes = $this->total_de_envios();

        $this->fallido($wamid);

        $guardado = (string) $mensaje->fresh()->whatsapp_send_error;
        $this->assertStringStartsWith('Código 131042 — Business eligibility payment issue', $guardado, 'Se guarda el código y el título que manda Meta.');
        $this->assertStringNotContainsString('business_id', $guardado, 'El href de Meta no se guarda.');
        $this->assertStringNotContainsString('999', $guardado);
        $this->assertStringNotContainsString('href', $guardado);
        $this->assertSame('fallido', (string) $mensaje->fresh()->whatsapp_delivery_status);

        $compromiso = $this->compromiso((int) $fila->id);
        $this->assertSame('revisar', $compromiso->status, 'Un fallo de Meta deja el compromiso para revisar, no ejecutado.');
        $this->assertSame('fallido', $this->columna($compromiso, 'entrega'));
        $this->assertSame(131042, (int) $this->columna($compromiso, 'entrega_codigo'));
        $this->assertSame(1, (int) $this->columna($compromiso, 'entrega_reintentable'), '131042 es un problema de sistema: se puede reintentar con OK humano.');

        $tareas = $this->tareas_del_motor($lead);
        $this->assertCount(1, $tareas, 'Una tarea para Juan.');
        $this->assertStringContainsString('131042', (string) $tareas->first()->title . ' ' . (string) $tareas->first()->content);
        $this->assertContains((int) $this->juan->id, $this->asignados_de($tareas->first()));

        $this->fallido($wamid);
        $this->fallido($wamid);
        $this->assertCount(1, $this->tareas_del_motor($lead), 'El mismo failed repetido no crea otra tarea.');
        $this->assertSame(1, $this->fallos_registrados(['mensaje_id' => (int) $mensaje->id]), 'Ni otro registro de fallo.');
        $this->assertSame($envios_antes, $this->total_de_envios(), 'No se reenvía nada.');
    }

    /**
     * CA5. Con la forma de la documentación (`statuses[0]` = sent sin errores, `statuses[1]` = failed con 131047) el motivo se
     * toma del ÚLTIMO status que trae errores.
     *
     * @return void
     */
    public function test_forma_de_la_doc_toma_el_ultimo_status_con_error(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(true);

        $this->fallido((string) $mensaje->whatsapp_message_id, 131047, 'doc');

        $guardado = (string) $mensaje->fresh()->whatsapp_send_error;
        $this->assertStringStartsWith('Código 131047 — Re-engagement message', $guardado);
        $this->assertSame(131047, (int) $this->columna($this->compromiso((int) $fila->id), 'entrega_codigo'));
        $this->assertSame('revisar', $this->compromiso((int) $fila->id)->status);
    }

    /**
     * CA5. El `failed` repetido (Kapso reintenta sus webhooks) no duplica la tarea aunque se mande muchas veces, y el mensaje
     * y el compromiso quedan como el primero los dejó.
     *
     * @return void
     */
    public function test_fallido_repetido_no_duplica_tarea(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(false);
        $wamid = (string) $mensaje->whatsapp_message_id;

        for ($vez = 0; $vez < 4; $vez++) {
            $this->fallido($wamid);
            $this->avanzar(30);
        }

        $this->assertSame('revisar', $this->compromiso((int) $fila->id)->status, 'Precondición: el fallo lo mandó a revisar.');
        $this->assertCount(1, $this->tareas_del_motor($lead), 'Una sola tarea por compromiso.');
        $this->assertSame(1, $this->fallos_registrados(['mensaje_id' => (int) $mensaje->id]), 'Un solo registro de fallo por mensaje.');
    }

    /**
     * CA6. La API RECHAZA la plantilla en el momento (sin wamid, `last_send_error` = «HTTP 422 …»): el compromiso va a `revisar`
     * con entrega `fallido`, guarda ese texto como motivo y deja una tarea; nunca queda `ejecutado`.
     *
     * @return void
     */
    public function test_rechazo_sincronico_va_a_revisar(): void
    {
        $this->envios->rechazar_con = 'HTTP 422: la plantilla no se pudo enviar (error sintético de prueba)';
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(false);

        $this->assertCount(1, $this->envios->plantillas, 'Se intentó la plantilla, una vez.');

        $compromiso = $this->compromiso((int) $fila->id);
        $this->assertSame('revisar', $compromiso->status, 'Un rechazo de la API deja el compromiso para revisar.');
        $this->assertNotSame('ejecutado', $compromiso->status);
        $this->assertSame('fallido', $this->columna($compromiso, 'entrega'));
        $this->assertStringContainsString('HTTP 422', (string) $this->columna($compromiso, 'entrega_error'));
        $this->assertCount(1, $this->tareas_del_motor($lead), 'Una tarea para Juan.');

        $this->assertSame(0, $this->correr_el_comando_de_compromisos());
        $this->assertCount(1, $this->envios->plantillas, 'El comando no reintenta solo.');
    }
}
