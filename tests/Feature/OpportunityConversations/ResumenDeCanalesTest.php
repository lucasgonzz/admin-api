<?php

namespace Tests\Feature\OpportunityConversations;

/**
 * CA1 y CA2 — `GET pipeline-opportunities/{id}/conversaciones`: el resumen de los tres canales de WhatsApp del sujeto
 * de una oportunidad (lead o cliente).
 */
class ResumenDeCanalesTest extends BaseDeConversaciones
{
    /**
     * CA1 — Oportunidad de lead con los tres canales: cantidades, último mensaje y total; lo que no cuenta (sugerido,
     * evento de estado, reacciones, borrador de IA, ticket del ERP, otro chat) queda afuera.
     *
     * @return void
     */
    public function test_resumen_de_oportunidad_de_lead_con_los_tres_canales(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $r = $this->pedir_resumen($s['op'])->assertOk();

        $this->assertSame('lead', $r->json('sujeto.tipo'));
        $this->assertSame((int) $s['lead']->id, $r->json('sujeto.lead_id'));
        $this->assertSame((int) $s['client']->id, $r->json('sujeto.client_id'));

        $this->assertSame(['lead', 'soporte', 'personal'], array_column($r->json('canales'), 'canal'));

        $lead = $r->json('canales.0');
        $this->assertTrue($lead['disponible']);
        $this->assertSame(4, $lead['cantidad']);
        $this->assertSame('2026-11-27T10:10:00-03:00', $lead['ultimo_at']);
        $this->assertSame('in', $lead['ultimo_direccion']);
        $this->assertSame((int) $s['lead']->id, $lead['lead_id']);

        $soporte = $r->json('canales.1');
        $this->assertTrue($soporte['disponible']);
        $this->assertSame(3, $soporte['cantidad']);
        $this->assertSame('2026-11-27T11:30:00-03:00', $soporte['ultimo_at']);
        $this->assertSame((int) $s['t1']->id, $soporte['ticket_id']);

        $personal = $r->json('canales.2');
        $this->assertTrue($personal['disponible']);
        $this->assertSame(3, $personal['cantidad']);
        $this->assertSame('2026-11-27T11:15:00-03:00', $personal['ultimo_at']);
        $this->assertSame('te paso el presupuesto', $personal['ultimo_texto']);
        $this->assertSame('out', $personal['ultimo_direccion']);

        $this->assertSame(10, $r->json('total'));
    }

    /**
     * CA1 — Un lead sin promover y sin chat personal deja soporte y personal como no disponibles, con la forma completa
     * del contrato (los tres canales siempre vienen, en orden).
     *
     * @return void
     */
    public function test_lead_sin_promover_ni_personal_muestra_canales_no_disponibles(): void
    {
        $this->admin_logueado();

        $lead = $this->crear_lead(['phone' => '0351 15 999-0001']);
        $this->mensaje_de_lead($lead, 'lead', $this->a_las('10:00'), 'Hola');
        $op = $this->oportunidad_de_leads($lead);

        $r = $this->pedir_resumen($op)->assertOk();

        $this->assertSame('lead', $r->json('sujeto.tipo'));
        $this->assertSame((int) $lead->id, $r->json('sujeto.lead_id'));
        $this->assertNull($r->json('sujeto.client_id'));
        $this->assertSame(['lead', 'soporte', 'personal'], array_column($r->json('canales'), 'canal'));

        $this->assertTrue($r->json('canales.0.disponible'));
        $this->assertSame(1, $r->json('canales.0.cantidad'));

        foreach (['canales.1', 'canales.2'] as $canal) {
            $this->assertFalse($r->json($canal . '.disponible'));
            $this->assertSame(0, $r->json($canal . '.cantidad'));
            $this->assertNull($r->json($canal . '.ultimo_at'));
            $this->assertNull($r->json($canal . '.ultimo_texto'));
            $this->assertNull($r->json($canal . '.ultimo_direccion'));
        }
        $this->assertNull($r->json('canales.1.ticket_id'));
        $this->assertSame(1, $r->json('total'));
    }

    /**
     * CA2 — La oportunidad de un CLIENTE (sin `lead_id`) resuelve el lead por `promoted_client_id` y da el mismo resumen.
     *
     * @return void
     */
    public function test_resumen_de_oportunidad_de_cliente_resuelve_el_lead_promovido(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $op_cliente = $this->oportunidad_en_otro_pipeline($s['client']);
        $this->assertNull($op_cliente->lead_id, 'La tarjeta de la prueba es de un cliente, sin lead.');

        $r = $this->pedir_resumen($op_cliente)->assertOk();

        $this->assertSame('client', $r->json('sujeto.tipo'));
        $this->assertSame((int) $s['lead']->id, $r->json('sujeto.lead_id'));
        $this->assertSame((int) $s['client']->id, $r->json('sujeto.client_id'));
        $this->assertSame(4, $r->json('canales.0.cantidad'));
        $this->assertSame(3, $r->json('canales.1.cantidad'));
        $this->assertSame((int) $s['t1']->id, $r->json('canales.1.ticket_id'));
        $this->assertSame(3, $r->json('canales.2.cantidad'));
        $this->assertSame(10, $r->json('total'));
    }

    /**
     * CA2 — Un cliente sin lead cuyo chat personal se encuentra por `asistente_phone` (marcado local con «15») ve sólo
     * ese canal.
     *
     * @return void
     */
    public function test_cliente_sin_lead_encuentra_el_personal_por_asistente_phone(): void
    {
        $this->admin_logueado();

        $cliente = $this->crear_cliente(['phone' => '3414000000', 'asistente_phone' => '0341 15 512-3456']);
        $this->sembrar_personal(['chat_telefono' => '+5493415123456', 'cuerpo' => 'Primero', 'sent_at' => $this->a_las('09:00')]);
        $this->sembrar_personal(['chat_telefono' => '+5493415123456', 'direccion' => 'out', 'estado' => 'enviado', 'cuerpo' => 'Segundo', 'sent_at' => $this->a_las('09:05')]);
        $this->sembrar_personal(['chat_telefono' => self::CHAT_AJENO, 'cuerpo' => 'De otra persona', 'sent_at' => $this->a_las('09:10')]);

        $op = $this->oportunidad_en_otro_pipeline($cliente);

        $r = $this->pedir_resumen($op)->assertOk();

        $this->assertSame('client', $r->json('sujeto.tipo'));
        $this->assertNull($r->json('sujeto.lead_id'));
        $this->assertSame((int) $cliente->id, $r->json('sujeto.client_id'));

        $this->assertFalse($r->json('canales.0.disponible'));
        $this->assertFalse($r->json('canales.1.disponible'));
        $this->assertTrue($r->json('canales.2.disponible'));
        $this->assertSame(2, $r->json('canales.2.cantidad'));
        $this->assertSame(2, $r->json('total'));
    }
}
