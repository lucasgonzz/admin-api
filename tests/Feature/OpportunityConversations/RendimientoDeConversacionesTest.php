<?php

namespace Tests\Feature\OpportunityConversations;

use Illuminate\Support\Facades\DB;

/**
 * CA11 — Sin N+1: la cantidad de consultas de `…/conversaciones` y de `…/conversaciones/todo?limite=100` es la MISMA con 5
 * que con 40 mensajes por canal (todos con adjunto) y no pasa de 15.
 */
class RendimientoDeConversacionesTest extends BaseDeConversaciones
{
    /** Tope de consultas por pedido que fija el plan. */
    const TOPE_DE_CONSULTAS = 15;

    /**
     * Agrega mensajes con adjunto a los tres canales.
     *
     * @param \App\Models\Lead          $lead   Lead.
     * @param \App\Models\SupportTicket $ticket Ticket de WhatsApp.
     * @param int                       $desde  Primer número de serie (0-based).
     * @param int                       $hasta  Último (exclusivo).
     *
     * @return void
     */
    private function agregar_mensajes_con_adjunto($lead, $ticket, int $desde, int $hasta): void
    {
        for ($i = $desde; $i < $hasta; $i++) {
            $cuando = $this->a_las('00:00')->addMinutes($i * 3);

            $audio = $this->mensaje_de_lead($lead, 'lead', $cuando, 'Audio del lead ' . $i, ['kind' => 'audio']);
            $this->adjunto_de_lead($audio, 'audio/ogg', 'audio-' . $i . '.ogg');

            $imagen = $this->mensaje_de_soporte($ticket, 'user', $cuando->copy()->addMinute(), null, ['kind' => 'image']);
            $this->adjunto_de_soporte($imagen, 'image/jpeg', 'foto-' . $i . '.jpg');

            $this->sembrar_personal([
                'direccion' => 'out', 'estado' => 'enviado', 'tipo' => 'audio', 'cuerpo' => 'Audio personal ' . $i,
                'media_id' => 'MEDIA-' . $i, 'media_mime' => 'audio/ogg', 'media_filename' => 'p-' . $i . '.ogg',
                'sent_at' => $cuando->copy()->addMinutes(2),
            ]);
        }
    }

    /**
     * Cantidad de consultas que hace UN pedido (se descarta un pedido previo de calentamiento: memos, config, etc.).
     *
     * @param callable $pedido Función que hace el pedido y lo devuelve.
     *
     * @return int
     */
    private function consultas_de(callable $pedido): int
    {
        $pedido()->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $respuesta = $pedido();
        $consultas = count(DB::getQueryLog());
        DB::disableQueryLog();

        $respuesta->assertOk();

        return $consultas;
    }

    /**
     * CA11 — Resumen y «todo junto» (limite=100) hacen las mismas consultas con 5 que con 40 mensajes por canal, y ≤ 15.
     *
     * @return void
     */
    public function test_consultas_constantes_en_resumen_y_todo(): void
    {
        $this->admin_logueado();

        $lead   = $this->crear_lead(['phone' => '0351 15 717-8716']);
        $client = $this->crear_cliente(['phone' => '+54 9 351 717-8716']);
        $lead->promoted_client_id = (int) $client->id;
        $lead->save();
        $lead   = $lead->fresh();
        $ticket = $this->ticket_de($client, 'whatsapp');
        $op     = $this->oportunidad_de_leads($lead);

        $resumen = function () use ($op) {
            return $this->pedir_resumen($op);
        };
        $todo = function () use ($op) {
            return $this->pedir_mensajes($op, 'todo', ['limite' => 100]);
        };

        $this->agregar_mensajes_con_adjunto($lead, $ticket, 0, 5);
        $this->assertSame(15, $this->pedir_resumen($op)->assertOk()->json('total'));
        $resumen_con_5 = $this->consultas_de($resumen);
        $todo_con_5    = $this->consultas_de($todo);
        $this->assertCount(15, $this->pedir_mensajes($op, 'todo', ['limite' => 100])->json('mensajes'));

        $this->agregar_mensajes_con_adjunto($lead, $ticket, 5, 40);
        $this->assertSame(120, $this->pedir_resumen($op)->assertOk()->json('total'));
        $resumen_con_40 = $this->consultas_de($resumen);
        $todo_con_40    = $this->consultas_de($todo);
        $this->assertCount(100, $this->pedir_mensajes($op, 'todo', ['limite' => 100])->json('mensajes'));

        $this->assertSame($resumen_con_5, $resumen_con_40, 'El resumen no puede hacer una consulta por mensaje.');
        $this->assertSame($todo_con_5, $todo_con_40, '«Todo junto» no puede hacer una consulta por mensaje ni por adjunto.');

        $this->assertLessThanOrEqual(self::TOPE_DE_CONSULTAS, $resumen_con_40, 'Consultas del resumen.');
        $this->assertLessThanOrEqual(self::TOPE_DE_CONSULTAS, $todo_con_40, 'Consultas de «todo junto».');
    }
}
