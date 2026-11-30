<?php

namespace Tests\Feature\OpportunityConversations;

use App\Services\LeadContextoParaSoporteService;

/**
 * CA9 — El bloque del lead que lee el agente de soporte suma la clave `charla_por_whatsapp_personal` (los últimos 20
 * mensajes del WhatsApp personal del lead/cliente, en orden cronológico y con la forma de `charla_con_martin`) sin tocar
 * ninguna clave existente.
 */
class ContextoDeSoporteConPersonalTest extends BaseDeConversaciones
{
    /**
     * CA9 — Los 3 mensajes personales del sujeto, en orden, con `fecha`, `de` (`lucas`|`lead`) y `texto`; las claves de
     * siempre siguen; el otro chat no entra.
     *
     * @return void
     */
    public function test_bloque_suma_la_charla_personal(): void
    {
        $s = $this->sembrar_conversaciones(false);
        $this->sembrar_personal(['chat_telefono' => self::CHAT_AJENO, 'cuerpo' => 'Mensaje de otra persona', 'sent_at' => $this->a_las('10:00')]);

        $bloque = app(LeadContextoParaSoporteService::class)->bloque($s['client']);

        $this->assertIsArray($bloque);
        $this->assertSame(
            [
                ['fecha' => '2026-11-27 09:00:00', 'de' => 'lucas', 'texto' => 'Hola, soy Lucas'],
                ['fecha' => '2026-11-27 09:30:00', 'de' => 'lead', 'texto' => 'Hola Lucas, dale'],
                ['fecha' => '2026-11-27 11:15:00', 'de' => 'lucas', 'texto' => 'te paso el presupuesto'],
            ],
            $bloque['charla_por_whatsapp_personal']
        );

        // Aditivo: las claves previas siguen y valen lo de siempre.
        foreach (['lead_id', 'nombre', 'empresa', 'rubro', 'cantidad_empleados', 'notas', 'llamadas', 'charla_con_martin', 'resumen_demo'] as $clave) {
            $this->assertArrayHasKey($clave, $bloque);
        }
        $this->assertSame((int) $s['lead']->id, $bloque['lead_id']);
        $this->assertCount(3, $bloque['charla_con_martin'], 'Lead, Martín y el audio del lead (el setter no entra).');
        $this->assertSame('lead', $bloque['charla_con_martin'][0]['de']);
        $this->assertSame('martin', $bloque['charla_con_martin'][1]['de']);
    }

    /**
     * CA9 — Con 25 mensajes personales entran los 20 más nuevos, en orden cronológico, y el texto se corta a 500 caracteres.
     *
     * @return void
     */
    public function test_tope_20(): void
    {
        $s = $this->sembrar_conversaciones(false);

        for ($i = 1; $i <= 25; $i++) {
            $this->sembrar_personal([
                'cuerpo'  => sprintf('personal-masivo-%02d', $i),
                'sent_at' => $this->a_las('00:00')->addMinutes($i - 1),
            ]);
        }
        $this->sembrar_personal(['direccion' => 'out', 'estado' => 'enviado', 'cuerpo' => str_repeat('y', 900), 'sent_at' => $this->a_las('11:50')]);

        $charla = app(LeadContextoParaSoporteService::class)->bloque($s['client'])['charla_por_whatsapp_personal'];

        // 25 masivos + 3 sembrados + 1 largo = 29 mensajes: entran los 20 más nuevos (largo, 3 sembrados y masivos 10 a 25).
        $this->assertCount(20, $charla);
        $this->assertSame('personal-masivo-10', $charla[0]['texto']);
        $this->assertSame('personal-masivo-25', $charla[15]['texto']);
        $this->assertSame('Hola, soy Lucas', $charla[16]['texto']);
        $this->assertSame('te paso el presupuesto', $charla[18]['texto']);
        $this->assertSame(str_repeat('y', 500), $charla[19]['texto']);
        $this->assertSame('lucas', $charla[19]['de']);

        $fechas = array_column($charla, 'fecha');
        $ordenadas = $fechas;
        sort($ordenadas);
        $this->assertSame($ordenadas, $fechas, 'Orden cronológico ascendente.');
    }

    /**
     * CA9 — Un cliente cuyo lead no tiene chat personal recibe la clave con la lista vacía (no falta).
     *
     * @return void
     */
    public function test_sin_personal_la_clave_viene_vacia(): void
    {
        $lead   = $this->crear_lead(['phone' => '0351 15 999-0004']);
        $client = $this->crear_cliente(['phone' => '+54 9 351 999-0004']);
        $lead->promoted_client_id = (int) $client->id;
        $lead->save();

        $bloque = app(LeadContextoParaSoporteService::class)->bloque($client);

        $this->assertIsArray($bloque);
        $this->assertArrayHasKey('charla_por_whatsapp_personal', $bloque);
        $this->assertSame([], $bloque['charla_por_whatsapp_personal']);
    }
}
