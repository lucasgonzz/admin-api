<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\SupportMessage;
use Carbon\Carbon;

/**
 * Alcance 1 de la misión `seguimiento-implementacion-contextual` (CA1 y CA2): antes de escribir, Martín lee la ficha, la
 * conversación (soporte E implementación), los acuerdos, el hito, el último contacto, las pausas y los roles; y el
 * reloj del seguimiento ve TODO el contacto del equipo (también el que se registra por la implementación) sin contar un
 * mensaje que WhatsApp devolvió como fallido.
 *
 * Hoy fallan: el claim no trae `context.lectura` (CA1), el reloj sólo mira `support_messages` y cuenta como contacto un
 * fallido (CA2 a y b) y el `send` no mira los mensajes de la implementación (CA2 c).
 */
class LecturaAntesDeEscribirTest extends BaseDelSeguimientoContextual
{
    /** Las ocho lecturas que el claim tiene que traer. */
    const LECTURAS = ['ficha', 'conversacion', 'acuerdos', 'hito', 'ultimo_contacto', 'pausas', 'roles', 'entregas'];

    /**
     * CA1. El claim trae `context.lectura` con las ocho claves y los roles; la conversación junta soporte e
     * implementación, del más nuevo al más viejo; las claves viejas del contexto siguen.
     *
     * @return void
     */
    public function test_el_claim_trae_las_ocho_lecturas_y_los_roles(): void
    {
        [$client, $implementation] = $this->escenario(3);

        /* Un ticket de soporte con dos mensajes (el entrante del cliente y la respuesta del equipo) y un saliente de la
           implementación de hace 3 días. */
        $ticket = $this->el_cliente_escribe($client, now()->subDays(4), 'closed', 'Hola, ¿cómo seguimos con los archivos?');
        $respuesta = SupportMessage::create([
            'support_ticket_id' => $ticket->id, 'sender_type' => 'admin', 'kind' => 'text', 'body' => 'Dale, te paso el modelo de Excel.',
        ]);
        $respuesta->created_at = now()->subDays(4)->addHour();
        $respuesta->save();
        $this->mensaje_de_implementacion($implementation, 'outbound', now()->subDays(3), 'Te dejé el formulario por WhatsApp Web.');

        $followup = $this->seguimiento($client, $implementation, ['last_client_contact_at' => now()->subDays(4)]);

        $contexto = $this->claim($followup)->assertOk()->json('context');

        $this->assertArrayHasKey('lectura', $contexto, 'El claim no trae context.lectura.');
        foreach (self::LECTURAS as $clave) {
            $this->assertArrayHasKey($clave, $contexto['lectura'], 'A la lectura le falta la clave ' . $clave . '.');
        }
        $this->assertSame(
            ['ejecutor' => 'martin', 'dueno_y_alertas' => 'coordinador', 'llamadas' => 'juan', 'comercial' => 'agente_de_leads'],
            $contexto['lectura']['roles']
        );

        $conversacion = $contexto['lectura']['conversacion'];
        $this->assertCount(3, $conversacion);
        $this->assertSame(['implementacion', 'soporte', 'soporte'], array_column($conversacion, 'canal'));
        $this->assertSame(['saliente', 'saliente', 'entrante'], array_column($conversacion, 'direccion'));

        /* Las claves de hoy no cambian. */
        foreach (['seguimiento', 'client', 'implementation', 'contacto', 'historial', 'martin_ocupado', 'ficha_cliente', 'indice_tickets'] as $clave) {
            $this->assertArrayHasKey($clave, $contexto);
        }
    }

    /**
     * CA2 (a). Un saliente de la implementación (el que registra `actions` con `canal=whatsapp_web`) de hace un día
     * hábil corre el vencimiento a 2 días hábiles desde ese mensaje, y la lectura lo muestra como contacto del equipo por
     * el canal `implementacion`.
     *
     * @return void
     */
    public function test_el_saliente_de_la_implementacion_corre_el_reloj(): void
    {
        [$client, $implementation] = $this->escenario(3);
        $followup = $this->seguimiento($client, $implementation);

        /* Lunes 30/11 a las 11:00: un día hábil antes de «ahora» (martes 1/12 11:00). */
        $this->mensaje_de_implementacion($implementation, 'outbound', Carbon::parse('2026-11-30 11:00:00', self::$ZONA_DEL_CASO), 'Registré el WhatsApp que te mandé por mi celular.');

        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);

        $this->assertSame('2026-12-02 10:00', $followup->refresh()->next_due_at->setTimezone(self::$ZONA_DEL_CASO)->format('Y-m-d H:i'),
            'El saliente de la implementación no corrió el vencimiento.');

        /* Al llegar el vencimiento corrido, el contexto lo muestra. */
        $this->clavar_el_instante('2026-12-02 11:00:00');
        $contexto = $this->claim($followup)->assertOk()->json('context');
        $this->assertSame('implementacion', $contexto['lectura']['ultimo_contacto']['equipo']['canal']);
    }

    /**
     * CA2 (b). Un mensaje del equipo que WhatsApp devolvió `fallido` NO es contacto: no le llegó al cliente, así que no
     * corre el vencimiento y el seguimiento vencido se ofrece en `pending`.
     *
     * @return void
     */
    public function test_un_fallido_no_cuenta_como_contacto(): void
    {
        [$client, $implementation] = $this->escenario(3);
        $followup = $this->seguimiento($client, $implementation);
        $vencia   = $followup->next_due_at->copy();

        $this->mensaje_del_equipo_en_soporte($client, now()->subMinutes(30), 'fallido');

        $ids = array_column($this->getJson('/api/claude/support-codex/implementation-followups/pending', $this->headers())->assertOk()->json('followups'), 'id');

        $this->assertSame([(int) $followup->id], $ids, 'Un mensaje fallido corrió el vencimiento: no se ofrece el seguimiento.');
        $this->assertTrue($followup->refresh()->next_due_at->equalTo($vencia));
    }

    /**
     * CA2 (c). Un entrante de la implementación posterior al claim frena el envío: 409 `cliente_escribio`, sin envío.
     *
     * @return void
     */
    public function test_el_entrante_de_la_implementacion_frena_el_envio(): void
    {
        [$client, $implementation] = $this->escenario(3);
        $followup = $this->seguimiento($client, $implementation);
        $claim    = $this->claim($followup)->assertOk();
        $token    = (string) $claim->json('lease_token');

        Carbon::setTestNow(now()->addMinutes(2));
        $this->mensaje_de_implementacion($implementation, 'inbound', now()->subSeconds(30), 'Ya subí los archivos, ¿los viste?');

        $this->mandar_el_seguimiento($followup, $token)->assertStatus(409)->assertJson(['error' => 'cliente_escribio']);

        $this->assertCount(0, $this->espia->plantillas);
        $this->assertCount(0, $this->espia->textos);
        $this->assertCount(0, $this->eventos_del_seguimiento($followup, 'enviado'));
    }
}
