<?php

namespace Tests\Feature\OpportunityConversations;

use App\Models\LeadMessageAttachment;
use App\Models\SupportMessageAttachment;
use Illuminate\Support\Facades\DB;

/**
 * CA3 y CA4 — `GET pipeline-opportunities/{id}/conversaciones/{canal}`: los mensajes de cada canal con la forma exacta del
 * contrato (§9.1 E2), la resolución de teléfonos (549/54/15/sufijo) y el tope del `limite`.
 */
class MensajesPorCanalTest extends BaseDeConversaciones
{
    /**
     * Las cinco maneras en que puede estar escrito el teléfono del lead.
     *
     * @return array<string, array<int, string>>
     */
    public function formas_del_telefono(): array
    {
        return [
            'sin prefijo'                  => ['3517178716'],
            'con 54'                       => ['543517178716'],
            'con 549'                      => ['5493517178716'],
            'marcado local con el 15'      => ['0351 15 717-8716'],
            'formato libre con +54 9'      => ['+54 9 351 717 8716'],
        ];
    }

    /**
     * CA3 — Con el teléfono del lead en cualquiera de las cinco formas el canal personal resuelve el chat
     * `+5493517178716` (3 mensajes) y NUNCA mezcla el chat `+5493517170000`.
     *
     * @dataProvider formas_del_telefono
     *
     * @param string $telefono Cómo está guardado `lead.phone`.
     *
     * @return void
     */
    public function test_el_personal_resuelve_549_54_15_y_formato_libre(string $telefono): void
    {
        $this->admin_logueado();

        $lead = $this->crear_lead(['phone' => $telefono]);
        $op   = $this->oportunidad_de_leads($lead);

        $propios = [
            $this->sembrar_personal(['cuerpo' => 'Uno', 'sent_at' => $this->a_las('09:00')]),
            $this->sembrar_personal(['direccion' => 'out', 'estado' => 'enviado', 'cuerpo' => 'Dos', 'sent_at' => $this->a_las('09:05')]),
            $this->sembrar_personal(['cuerpo' => 'Tres', 'sent_at' => $this->a_las('09:10')]),
        ];
        $this->sembrar_personal(['chat_telefono' => self::CHAT_AJENO, 'cuerpo' => 'Ajeno 1', 'sent_at' => $this->a_las('09:01')]);
        $this->sembrar_personal(['chat_telefono' => self::CHAT_AJENO, 'cuerpo' => 'Ajeno 2', 'sent_at' => $this->a_las('09:02')]);

        $resumen = $this->pedir_resumen($op)->assertOk();
        $this->assertTrue($resumen->json('canales.2.disponible'));
        $this->assertSame(3, $resumen->json('canales.2.cantidad'));

        $r = $this->pedir_mensajes($op, 'personal')->assertOk();

        $this->assertSame(
            array_map(function ($id) {
                return 'personal:' . $id;
            }, $propios),
            array_column($r->json('mensajes'), 'id')
        );
        $this->assertStringNotContainsString('Ajeno', $r->getContent());
    }

    /**
     * CA4 — Canal del lead: orden ascendente, autores, audio con transcripción y URL firmada del adjunto; quedan
     * afuera el sugerido, el evento de estado y las reacciones.
     *
     * @return void
     */
    public function test_canal_lead_normalizado(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $r = $this->pedir_mensajes($s['op'], 'lead')->assertOk();

        $this->assertSame('lead', $r->json('canal'));
        $this->assertFalse($r->json('hay_mas'));
        $this->assertNull($r->json('antes_de'));

        $this->assertSame(
            array_map(function ($id) {
                return 'lead:' . $id;
            }, $s['ids']['lead']),
            array_column($r->json('mensajes'), 'id')
        );

        $m = $r->json('mensajes');

        $this->assertSame('lead', $m[0]['canal']);
        $this->assertSame('in', $m[0]['direccion']);
        $this->assertSame('contacto', $m[0]['autor']);
        $this->assertNull($m[0]['autor_nombre']);
        $this->assertNull($m[0]['origen']);
        $this->assertSame('text', $m[0]['tipo']);
        $this->assertSame('Hola, quiero info del sistema', $m[0]['texto']);
        $this->assertFalse($m[0]['transcripcion']);
        $this->assertNull($m[0]['media']);
        $this->assertSame('2026-11-27T10:00:00-03:00', $m[0]['enviado_at']);
        $this->assertSame('enviado', $m[0]['estado']);

        $this->assertSame('out', $m[1]['direccion']);
        $this->assertSame('martin', $m[1]['autor']);

        $this->assertSame('out', $m[2]['direccion']);
        $this->assertSame('setter', $m[2]['autor']);
        $this->assertSame('Setter Sofia', $m[2]['autor_nombre']);

        $adjunto = LeadMessageAttachment::query()->where('lead_message_id', $s['ids']['lead'][3])->firstOrFail();
        $this->assertSame('in', $m[3]['direccion']);
        $this->assertSame('contacto', $m[3]['autor']);
        $this->assertSame('audio', $m[3]['tipo']);
        $this->assertSame('te mando un audio con mi rubro', $m[3]['texto']);
        $this->assertTrue($m[3]['transcripcion']);
        $this->assertSame($adjunto->fresh()->public_url, $m[3]['media']['url']);
        $this->assertSame('audio/ogg', $m[3]['media']['mime']);
        $this->assertSame('audio.ogg', $m[3]['media']['nombre']);

        $this->assertStringNotContainsString('Sugerencia sin enviar', $r->getContent());
        $this->assertStringNotContainsString('Cambio de estado', $r->getContent());
    }

    /**
     * CA4 — Canal de soporte: sólo el ticket de WhatsApp, sin borradores de IA; el que escribe el cliente es `in` y el
     * operador es `soporte` con su nombre; la imagen trae su URL firmada.
     *
     * @return void
     */
    public function test_canal_soporte_normalizado(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $r = $this->pedir_mensajes($s['op'], 'soporte')->assertOk();

        $this->assertSame('soporte', $r->json('canal'));
        $this->assertSame(
            array_map(function ($id) {
                return 'soporte:' . $id;
            }, $s['ids']['soporte']),
            array_column($r->json('mensajes'), 'id')
        );

        $m = $r->json('mensajes');

        $this->assertSame('soporte', $m[0]['canal']);
        $this->assertSame('in', $m[0]['direccion']);
        $this->assertSame('contacto', $m[0]['autor']);
        $this->assertSame('Necesito ayuda con la facturacion', $m[0]['texto']);
        $this->assertSame('text', $m[0]['tipo']);
        $this->assertNull($m[0]['origen']);
        $this->assertNull($m[0]['estado']);
        $this->assertSame('2026-11-27T11:00:00-03:00', $m[0]['enviado_at']);

        $this->assertSame('out', $m[1]['direccion']);
        $this->assertSame('soporte', $m[1]['autor']);
        $this->assertSame('Soporte Sofi', $m[1]['autor_nombre']);

        $adjunto = SupportMessageAttachment::query()->where('support_message_id', $s['ids']['soporte'][2])->firstOrFail();
        $this->assertSame('image', $m[2]['tipo']);
        $this->assertSame($adjunto->fresh()->public_url, $m[2]['media']['url']);
        $this->assertSame('image/jpeg', $m[2]['media']['mime']);

        $this->assertStringNotContainsString('Borrador de la IA', $r->getContent());
        $this->assertStringNotContainsString('Consulta desde el ERP', $r->getContent());
    }

    /**
     * CA4 — Canal personal: lo que Lucas escribe desde su WhatsApp Web es `lucas` con su origen, el contacto lleva el
     * nombre del chat y el audio trae la transcripción y una URL firmada de la ruta propia (no de `whatsapp-personal`).
     *
     * @return void
     */
    public function test_canal_personal_normalizado(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $r = $this->pedir_mensajes($s['op'], 'personal')->assertOk();

        $this->assertSame('personal', $r->json('canal'));
        $this->assertSame(
            array_map(function ($id) {
                return 'personal:' . $id;
            }, $s['ids']['personal']),
            array_column($r->json('mensajes'), 'id')
        );

        $m = $r->json('mensajes');

        $this->assertSame('personal', $m[0]['canal']);
        $this->assertSame('out', $m[0]['direccion']);
        $this->assertSame('lucas', $m[0]['autor']);
        $this->assertSame('business_app', $m[0]['origen']);
        $this->assertSame('Hola, soy Lucas', $m[0]['texto']);
        $this->assertSame('text', $m[0]['tipo']);
        $this->assertFalse($m[0]['transcripcion']);
        $this->assertNull($m[0]['media']);
        $this->assertSame('enviado', $m[0]['estado']);
        $this->assertSame('2026-11-27T09:00:00-03:00', $m[0]['enviado_at']);

        $this->assertSame('in', $m[1]['direccion']);
        $this->assertSame('contacto', $m[1]['autor']);
        $this->assertSame('Cliente Prueba', $m[1]['autor_nombre']);
        $this->assertSame('cloud_api', $m[1]['origen']);
        $this->assertSame('recibido', $m[1]['estado']);

        $audio_id = $s['ids']['personal'][2];
        $this->assertSame('audio', $m[2]['tipo']);
        $this->assertSame('te paso el presupuesto', $m[2]['texto']);
        $this->assertTrue($m[2]['transcripcion']);
        $this->assertSame('audio/ogg', $m[2]['media']['mime']);
        $this->assertSame('audio.ogg', $m[2]['media']['nombre']);
        $this->assertStringContainsString('/api/admin/conversation-personal-media/' . $audio_id . '/file', $m[2]['media']['url']);
        $this->assertStringContainsString('signature=', $m[2]['media']['url']);
        $this->assertStringNotContainsString('whatsapp-personal', $m[2]['media']['url']);

        // Ni la reacción ni el otro chat entran.
        $this->assertStringNotContainsString('Mensaje de otra persona', $r->getContent());
        $this->assertStringNotContainsString('Respuesta a otra persona', $r->getContent());
        $this->assertCount(3, $m);
    }

    /**
     * CA4 — Un canal que no existe es 404, pero uno válido de la misma oportunidad responde 200 (así el 404 no puede ser
     * el de una ruta que falta).
     *
     * @return void
     */
    public function test_canal_invalido_404(): void
    {
        $this->admin_logueado();
        $s = $this->sembrar_conversaciones();

        $this->pedir_mensajes($s['op'], 'lead')->assertOk();
        $this->pedir_mensajes($s['op'], 'foo')->assertStatus(404);
        $this->pedir_mensajes($s['op'], 'Lead')->assertStatus(404);
    }

    /**
     * CA4 — `limite` se acota a 1..100: con 105 mensajes y `limite=500` vuelven 100 con `hay_mas`; con `limite=0` vuelve 1.
     *
     * @return void
     */
    public function test_limite_maximo_100(): void
    {
        $this->admin_logueado();

        $lead = $this->crear_lead(['phone' => '0351 15 999-0002']);
        $op   = $this->oportunidad_de_leads($lead);

        $base = $this->a_las('06:00');
        $filas = [];
        for ($i = 0; $i < 105; $i++) {
            $momento = $base->copy()->addSeconds($i * 10)->toDateTimeString();
            $filas[] = [
                'lead_id' => (int) $lead->id, 'sender' => 'lead', 'status' => 'enviado', 'content' => 'Mensaje ' . $i,
                'kind' => 'text', 'sent_at' => $momento, 'created_at' => $momento, 'updated_at' => $momento,
            ];
        }
        DB::table('lead_messages')->insert($filas);

        $r = $this->pedir_mensajes($op, 'lead', ['limite' => 500])->assertOk();
        $this->assertCount(100, $r->json('mensajes'));
        $this->assertTrue($r->json('hay_mas'));
        $this->assertNotNull($r->json('antes_de'));
        // Los 100 más nuevos, en orden ascendente: el último es el 104.
        $this->assertSame('Mensaje 104', $r->json('mensajes.99.texto'));
        $this->assertSame('Mensaje 5', $r->json('mensajes.0.texto'));

        $uno = $this->pedir_mensajes($op, 'lead', ['limite' => 0])->assertOk();
        $this->assertCount(1, $uno->json('mensajes'));
        $this->assertSame('Mensaje 104', $uno->json('mensajes.0.texto'));

        $por_defecto = $this->pedir_mensajes($op, 'lead')->assertOk();
        $this->assertCount(50, $por_defecto->json('mensajes'));
    }
}
