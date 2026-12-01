<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\ImplementationFollowup;
use App\Models\ImplementationFollowupEvent;

/**
 * Alcance 5 de la misión `seguimiento-implementacion-contextual` (CA7): nada del seguimiento se da por cumplido sin
 * entrega real. El envío que la API aceptó queda `enviado_pendiente_entrega`; el estado que informa el webhook
 * (`support_messages.whatsapp_delivery_status`) lo confirma (`entregado`/`leido`) o lo desmiente (`fallido`: descuenta el
 * sin-respuesta, corre el reloj, avisa y NUNCA reenvía); sin estado a las 24 horas pasa a revisar.
 *
 * El webhook se simula como lo deja él: escribiendo el estado en el mensaje de soporte que creó el envío. El vocabulario
 * (`enviado_pendiente_entrega`, `entregado`, `leido`, `fallido`, `revisar`) viene de `ContratoDeEntregaRealCompromisos`.
 *
 * Hoy fallan por aserción: el evento `enviado` no lleva `data.entrega`, no existen los eventos `entregado`,
 * `entrega_fallida` ni `entrega_revisar` y `lectura.entregas` no está.
 */
class EntregaRealDelSeguimientoTest extends BaseDelSeguimientoContextual
{
    /**
     * Un seguimiento reclamado y enviado: [client, implementation, followup, mensaje de soporte id, evento enviado].
     *
     * @return array
     */
    private function seguimiento_enviado(): array
    {
        [$client, $implementation] = $this->escenario(3);
        $followup = $this->seguimiento($client, $implementation);
        $token    = (string) $this->claim($followup)->assertOk()->json('lease_token');

        $respuesta = $this->mandar_el_seguimiento($followup, $token)->assertOk();
        $this->assertSame('sent', $respuesta->json('status'));

        $enviado = $this->eventos_del_seguimiento($followup, ImplementationFollowupEvent::KIND_ENVIADO)->first();

        return [$client, $implementation, $followup, (int) $respuesta->json('message_id'), $enviado];
    }

    /**
     * La entrega que la lectura de un seguimiento reclamado muestra para el último envío (`lectura.entregas[0]`).
     *
     * @param ImplementationFollowup $followup El seguimiento.
     *
     * @return array<string, mixed>
     */
    private function entrega_leida(ImplementationFollowup $followup): array
    {
        $contexto = $this->claim($followup)->assertOk()->json('context');

        $this->assertArrayHasKey('lectura', $contexto);
        $this->assertNotEmpty($contexto['lectura']['entregas'], 'La lectura no trae entregas.');

        return $contexto['lectura']['entregas'][0];
    }

    /**
     * CA7 (a). Envío aceptado: `data.entrega = enviado_pendiente_entrega` y `unanswered_count = 1`. Con `leido` y la corrida
     * del comando: UN evento `entregado`, el `enviado` pasa a `leido` y el sin-respuesta sigue en 1; repetir la corrida no
     * duplica nada.
     *
     * @return void
     */
    public function test_leido_confirma(): void
    {
        [, , $followup, $mensaje_id, $enviado] = $this->seguimiento_enviado();

        $this->assertSame(ContratoDeEntregaRealCompromisos::ENVIADO_PENDIENTE_ENTREGA, $enviado->data['entrega'] ?? null, 'El evento enviado no lleva data.entrega.');
        $this->assertSame(1, (int) $followup->refresh()->unanswered_count);

        $this->informar_entrega($mensaje_id, ContratoDeEntregaRealCompromisos::LEIDO);
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);

        $this->assertCount(1, $this->eventos_del_seguimiento($followup, 'entregado'));
        $this->assertSame(ContratoDeEntregaRealCompromisos::LEIDO, $enviado->refresh()->data['entrega'] ?? null);
        $this->assertSame(1, (int) $followup->refresh()->unanswered_count);

        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertCount(1, $this->eventos_del_seguimiento($followup, 'entregado'), 'Duplicó el evento entregado.');

        /* (d) La lectura lo refleja (dos días hábiles después, cuando el seguimiento vuelve a vencer). */
        $this->clavar_el_instante('2026-12-04 11:00:00');
        $entrega = $this->entrega_leida($followup);
        $this->assertSame(ContratoDeEntregaRealCompromisos::LEIDO, $entrega['estado']);
        $this->assertSame((int) $enviado->id, (int) $entrega['evento_id']);
    }

    /**
     * CA7 (b). Con `fallido`: UN evento `entrega_fallida`, el sin-respuesta vuelve a 0, el próximo vencimiento corre +2 días
     * hábiles desde el momento de la reconciliación, UN aviso y ningún reenvío (el espía queda en un único envío).
     *
     * @return void
     */
    public function test_fallido_descuenta_y_avisa_sin_reenviar(): void
    {
        [, , $followup, $mensaje_id] = $this->seguimiento_enviado();
        $this->assertSame(1, (int) $followup->refresh()->unanswered_count);

        /* Al día siguiente WhatsApp informa que no le llegó. */
        $this->clavar_el_instante('2026-12-02 11:00:00');
        $this->informar_entrega($mensaje_id, ContratoDeEntregaRealCompromisos::FALLIDO);
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);

        $this->assertCount(1, $this->eventos_del_seguimiento($followup, 'entrega_fallida'));
        $followup->refresh();
        $this->assertSame(0, (int) $followup->unanswered_count, 'Un mensaje que no llegó sigue contando como sin respuesta.');
        $this->assertSame('2026-12-04 10:00', $followup->next_due_at->setTimezone(self::$ZONA_DEL_CASO)->format('Y-m-d H:i'));
        $this->assertSame(['entrega_fallida'], array_values(array_filter($this->motivos_de_los_avisos($this->push))), 'Tiene que haber un único aviso: entrega_fallida.');
        $this->assertCount(1, $this->espia->plantillas, 'Se reenvió el mensaje que falló.');
        $this->assertCount(0, $this->espia->textos);

        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertCount(1, $this->eventos_del_seguimiento($followup, 'entrega_fallida'), 'Duplicó la falla de entrega.');
        $this->assertCount(1, $this->espia->plantillas);

        /* (d) La lectura lo refleja. */
        $this->clavar_el_instante('2026-12-04 11:00:00');
        $this->assertSame(ContratoDeEntregaRealCompromisos::FALLIDO, $this->entrega_leida($followup)['estado']);
    }

    /**
     * CA7 (b). Dos entregas fallidas seguidas frenan el seguimiento (`frenado`, con aviso): Martín no le sigue escribiendo
     * a un teléfono al que no llega nada.
     *
     * @return void
     */
    public function test_dos_fallidos_frenan(): void
    {
        [, , $followup, $mensaje_id] = $this->seguimiento_enviado();

        $this->clavar_el_instante('2026-12-02 11:00:00');
        $this->informar_entrega($mensaje_id, ContratoDeEntregaRealCompromisos::FALLIDO);
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertCount(1, $this->eventos_del_seguimiento($followup, 'entrega_fallida'));

        /* Vuelve a vencer el viernes 4/12; Martín manda el segundo y tampoco llega. */
        $this->clavar_el_instante('2026-12-04 11:00:00');
        $token     = (string) $this->claim($followup)->assertOk()->json('lease_token');
        $respuesta = $this->mandar_el_seguimiento($followup, $token, 'Hola Ana, ¿pudiste ver el mensaje anterior? Cualquier duda lo vemos por acá.')->assertOk();
        $this->informar_entrega((int) $respuesta->json('message_id'), ContratoDeEntregaRealCompromisos::FALLIDO);
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);

        $this->assertCount(2, $this->eventos_del_seguimiento($followup, 'entrega_fallida'));
        $this->assertSame(ImplementationFollowup::STATUS_FRENADO, $followup->refresh()->status, 'Dos entregas fallidas seguidas no frenaron el seguimiento.');
        $this->assertContains('entrega_fallida', $this->motivos_de_los_avisos($this->push));
    }

    /**
     * CA7 (c). Sin estado de entrega a las 24 horas: UN evento `entrega_revisar` y UN aviso (a las 2 horas todavía no); una
     * corrida más no los repite.
     *
     * @return void
     */
    public function test_sin_estado_a_las_24h_va_a_revisar(): void
    {
        [, , $followup] = $this->seguimiento_enviado();

        /* A las 2 horas todavía es pronto. */
        $this->clavar_el_instante('2026-12-01 13:00:00');
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertCount(0, $this->eventos_del_seguimiento($followup, 'entrega_revisar'));

        /* A las 25 horas, sí. */
        $this->clavar_el_instante('2026-12-02 12:00:00');
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertCount(1, $this->eventos_del_seguimiento($followup, 'entrega_revisar'), 'No quedó marcada para revisar a las 25 horas.');
        $this->assertSame(['entrega_revisar'], array_values(array_filter($this->motivos_de_los_avisos($this->push))));

        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertCount(1, $this->eventos_del_seguimiento($followup, 'entrega_revisar'), 'Repitió el evento a revisar.');
        $this->assertSame(['entrega_revisar'], array_values(array_filter($this->motivos_de_los_avisos($this->push))));

        /* (d) La lectura lo refleja. */
        $this->clavar_el_instante('2026-12-04 11:00:00');
        $this->assertSame(ContratoDeEntregaRealCompromisos::REVISAR, $this->entrega_leida($followup)['estado']);
    }
}
