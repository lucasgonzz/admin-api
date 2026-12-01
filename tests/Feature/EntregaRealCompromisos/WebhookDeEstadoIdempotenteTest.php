<?php

namespace Tests\Feature\EntregaRealCompromisos;

use App\Models\AdminTask;

/**
 * CA3 de la misión entrega-real-compromisos: el webhook de estado es idempotente y tolera el orden inverso y la llegada
 * tardía. Los estados de un mensaje sólo suben (pendiente < enviado < entregado < leído); un `failed` no pisa un
 * `entregado`/`leído` y un evento repetido es una sola transición.
 *
 * Hoy están EN ROJO: la rama de leads del webhook pisa el estado con lo que llegue (un `delivered` tardío baja un `read`; un
 * `failed` tardío pisa un `delivered`) y no toca ningún compromiso.
 */
class WebhookDeEstadoIdempotenteTest extends BaseDeEntregaReal
{
    /**
     * CA3. Mismo wamid: `read`, `delivered` (tardío), `read` (repetido) y 3 horas después un `failed`. El mensaje queda `leido`,
     * el compromiso `ejecutado` con entrega `leido`, CERO tareas nuevas y el sello de entrega no se mueve.
     *
     * @return void
     */
    public function test_orden_inverso_repetido_y_tardio_no_retrocede(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(true);
        $wamid        = (string) $mensaje->whatsapp_message_id;
        $tareas_antes = AdminTask::query()->count();

        $this->leido($wamid);
        $sello_de_entrega = $mensaje->fresh()->whatsapp_delivered_at;
        $this->assertNotNull($sello_de_entrega, 'Un leído siempre fue entregado.');

        $this->avanzar(90);
        $this->entregado($wamid);
        $this->avanzar(90);
        $this->leido($wamid);
        $this->pasar_minutos_desde_el_envio(180);
        $this->fallido($wamid);

        $final = $mensaje->fresh();
        $this->assertSame('leido', (string) $final->whatsapp_delivery_status, 'Ni el delivered tardío ni el failed tardío bajan un leído.');
        $this->assertEquals($sello_de_entrega, $final->whatsapp_delivered_at, 'El sello de entrega no cambia después del primero.');

        $compromiso = $this->compromiso((int) $fila->id);
        $this->assertSame('ejecutado', $compromiso->status, 'Un fallo tardío no desarma un compromiso ya entregado.');
        $this->assertSame('leido', $this->columna($compromiso, 'entrega'));
        $this->assertSame($tareas_antes, AdminTask::query()->count(), 'Cero tareas nuevas.');
    }

    /**
     * CA3. Un `delivered` repetido tres veces es UNA sola transición: un solo `ejecutado_at` y un solo sello de entrega.
     *
     * @return void
     */
    public function test_entregado_repetido_una_sola_transicion(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(false);
        $wamid = (string) $mensaje->whatsapp_message_id;

        $this->entregado($wamid);
        $primer_sello      = $mensaje->fresh()->whatsapp_delivered_at;
        $primer_ejecutado  = $this->compromiso((int) $fila->id)->ejecutado_at;

        $this->avanzar(600);
        $this->entregado($wamid);
        $this->avanzar(600);
        $this->entregado($wamid);

        $this->assertEquals($primer_sello, $mensaje->fresh()->whatsapp_delivered_at, 'El sello de entrega se pone una sola vez.');
        $despues = $this->compromiso((int) $fila->id);
        $this->assertSame('ejecutado', $despues->status);
        $this->assertNotNull($primer_ejecutado, 'La primera transición ejecutó el compromiso.');
        $this->assertSame((string) $primer_ejecutado, (string) $despues->ejecutado_at, 'Un solo ejecutado_at.');
    }

    /**
     * La entrega real gana: un `failed` seguido de un `delivered` (llegaron en orden inverso) deja el mensaje `entregado` y el
     * compromiso `ejecutado`; el fallo previo no queda como la verdad.
     *
     * @return void
     */
    public function test_entregado_despues_de_un_fallido_gana(): void
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(true);
        $wamid = (string) $mensaje->whatsapp_message_id;

        $this->fallido($wamid);
        $this->assertSame('revisar', $this->compromiso((int) $fila->id)->status, 'Precondición: el fallo lo mandó a revisar.');

        $this->avanzar(60);
        $this->entregado($wamid);

        $this->assertSame('entregado', (string) $mensaje->fresh()->whatsapp_delivery_status);
        $this->assertSame('ejecutado', $this->compromiso((int) $fila->id)->status, 'Llegó la entrega real: el compromiso se ejecutó.');
    }
}
