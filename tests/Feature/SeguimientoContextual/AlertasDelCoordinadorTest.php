<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\ImplementationFollowupEvent;

/**
 * Alcance 1 de la misión `seguimiento-implementacion-contextual` (CA8): el Coordinador es el dueño del seguimiento y de
 * VERIFICAR las alertas. Cada aviso a Lucas del seguimiento (los eventos con `data.aviso_a_lucas`: frenado, fallido,
 * pedido de Martín, envío incierto y los nuevos `entrega_fallida` y `entrega_revisar`) se lista en
 * `GET claude/implementation-followups/alertas` hasta que el Coordinador lo verifica con
 * `POST claude/implementation-followups/alertas/{evento}/verificar`.
 *
 * Forma esperada de la lista (PLAN §2.6; el PLAN no fija el nombre de la clave contenedora, se toma `alertas`):
 * `{alertas: [{evento_id, client_id, seguimiento_id, motivo, texto, ...}]}`. Los eventos del fixture se arman a mano
 * con la misma forma que deja `ImplementationFollowupService::avisar_a_lucas()`.
 *
 * Hoy fallan: las dos rutas no existen (404).
 */
class AlertasDelCoordinadorTest extends BaseDelSeguimientoContextual
{
    const RUTA = '/api/claude/implementation-followups/alertas';

    /**
     * Un evento del seguimiento con su aviso a Lucas, como lo deja `avisar_a_lucas()`.
     *
     * @param \App\Models\ImplementationFollowup $followup El seguimiento.
     * @param string                             $kind     El tipo de evento.
     * @param string                             $motivo   El motivo del aviso.
     * @param string                             $texto    El texto del evento.
     *
     * @return ImplementationFollowupEvent
     */
    private function evento_con_aviso($followup, string $kind, string $motivo, string $texto): ImplementationFollowupEvent
    {
        return ImplementationFollowupEvent::create([
            'implementation_followup_id' => $followup->id,
            'kind'                       => $kind,
            'source'                     => 'sistema',
            'detail'                     => $texto,
            'data'                       => ['motivo' => $motivo, 'aviso_a_lucas' => ['motivo' => $motivo, 'admin_ids' => [$this->admin->id], 'aceptados' => 1]],
        ]);
    }

    /**
     * CA8. Con un `frenado` con aviso y un `entrega_fallida`, el GET devuelve 2 alertas con cliente, seguimiento, motivo y
     * texto; verificar una (200, `data.verificacion.por = coordinador`) la saca de la lista; repetir la verificación no
     * duplica nada; un evento inexistente da 404.
     *
     * @return void
     */
    public function test_lista_y_verifica_alertas(): void
    {
        [$client, $implementation] = $this->escenario(3);
        $followup = $this->seguimiento($client, $implementation);
        $frenado  = $this->evento_con_aviso($followup, 'frenado', 'sin_respuesta', '2 seguimientos sin respuesta: Martín frenó.');
        $fallida  = $this->evento_con_aviso($followup, 'entrega_fallida', 'entrega_fallida', 'WhatsApp informó que el mensaje no le llegó al cliente.');

        $lista = $this->getJson(self::RUTA, $this->headers())->assertOk();
        $this->assertCount(2, $lista->json('alertas'));
        foreach ($lista->json('alertas') as $alerta) {
            $this->assertSame((int) $client->id, (int) $alerta['client_id']);
            $this->assertSame((int) $followup->id, (int) $alerta['seguimiento_id']);
            $this->assertNotEmpty($alerta['motivo']);
            $this->assertNotEmpty($alerta['texto']);
        }

        $this->postJson(self::RUTA . '/' . $frenado->id . '/verificar', ['nota' => 'visto'], $this->headers())->assertOk();
        $verificacion = $frenado->refresh()->data['verificacion'] ?? null;
        $this->assertNotNull($verificacion, 'No quedó data.verificacion.');
        $this->assertSame('coordinador', $verificacion['por']);
        $this->assertSame('visto', $verificacion['nota']);
        $this->assertNotEmpty($verificacion['at']);

        $this->assertCount(1, $this->getJson(self::RUTA, $this->headers())->assertOk()->json('alertas'));
        $this->assertSame((int) $fallida->id, (int) $this->getJson(self::RUTA, $this->headers())->json('alertas.0.evento_id'));

        /* Repetir no cambia nada. */
        $this->postJson(self::RUTA . '/' . $frenado->id . '/verificar', ['nota' => 'otra vez'], $this->headers())->assertOk();
        $this->assertSame($verificacion, $frenado->refresh()->data['verificacion'], 'Repetir la verificación la pisó.');

        $this->postJson(self::RUTA . '/999999999/verificar', ['nota' => 'x'], $this->headers())->assertStatus(404);
    }
}
