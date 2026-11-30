<?php

namespace Tests\Feature\OpportunityConversations;

use App\Models\AdminSetting;
use App\Services\LeadAiService;

/**
 * CA8 — El historial que lee Martín (`LeadAiService::historial_de_la_conversacion`) suma, intercalados por fecha, lo que
 * Lucas habló por su WhatsApp personal y lo que el lead charló en soporte, con tope por canal, recorte del texto e interruptor
 * `lead_historial_otros_canales`. Sin otros canales la salida es BYTE A BYTE la de hoy.
 */
class HistorialDeMartinConOtrosCanalesTest extends BaseDeConversaciones
{
    /** Líneas del hilo del lead tal como las arma hoy el método (sin otros canales). */
    const LINEAS_DEL_LEAD = "[27/11/2026 10:00] LEAD: Hola, quiero info del sistema\n"
        . "[27/11/2026 10:01] SISTEMA: Hola, soy Martin, que rubro tenes?\n"
        . "[27/11/2026 10:05] SETTER: Te llamo en un rato\n"
        . "[27/11/2026 10:10] LEAD (audio transcripto): te mando un audio con mi rubro\n"
        // Desde master, un archivo del lead suma una nota de sistema debajo del turno (LeadAiService, ronda 7).
        . "[27/11/2026 10:10] NOTA DE SISTEMA: [El lead mandó un archivo: audio.ogg]\n";

    /**
     * El historial del lead, con el árbol de relaciones cargado de cero.
     *
     * @param \App\Models\Lead $lead Lead.
     *
     * @return string
     */
    private function historial($lead): string
    {
        return app(LeadAiService::class)->historial_de_la_conversacion($lead->fresh());
    }

    /**
     * CA8 (a) — Personal y soporte entran intercalados por fecha con sus etiquetas, en el orden exacto del plan respecto de
     * las 10:00–10:10 del lead; el otro chat personal y los tickets del ERP no entran.
     *
     * @return void
     */
    public function test_intercala_personal_y_soporte_por_fecha(): void
    {
        $s = $this->sembrar_conversaciones(false);
        $this->sembrar_personal(['chat_telefono' => self::CHAT_AJENO, 'cuerpo' => 'Mensaje de otra persona', 'sent_at' => $this->a_las('10:02')]);
        $this->mensaje_de_soporte($this->ticket_de($s['client'], 'erp'), 'user', $this->a_las('10:03'), 'Consulta desde el ERP');

        $esperado = "[27/11/2026 09:00] LUCAS (WhatsApp personal): Hola, soy Lucas\n"
            . "[27/11/2026 09:30] LEAD (WhatsApp personal de Lucas): Hola Lucas, dale\n"
            . self::LINEAS_DEL_LEAD
            . "[27/11/2026 11:00] LEAD (soporte): Necesito ayuda con la facturacion\n"
            . "[27/11/2026 11:01] SOPORTE: Hola, te ayudo\n"
            . "[27/11/2026 11:15] LUCAS (audio transcripto, WhatsApp personal): te paso el presupuesto\n"
            . "[27/11/2026 11:30] LEAD (soporte): [imagen]\n";

        $this->assertSame($esperado, $this->historial($s['lead']));
    }

    /**
     * CA8 (a) — Un turno del personal que cae ENTRE dos del lead se intercala en su lugar, y uno sin texto lleva el marcador
     * que corresponde a su tipo.
     *
     * @return void
     */
    public function test_el_turno_extra_se_inserta_entre_los_del_lead_y_los_vacios_llevan_marcador(): void
    {
        $s = $this->sembrar_conversaciones(false);
        $this->sembrar_personal(['direccion' => 'in', 'tipo' => 'image', 'cuerpo' => null, 'sent_at' => $this->a_las('10:03')]);
        $this->sembrar_personal(['direccion' => 'out', 'estado' => 'enviado', 'tipo' => 'audio', 'cuerpo' => null, 'media_id' => 'M-1', 'sent_at' => $this->a_las('10:04')]);
        $this->sembrar_personal(['direccion' => 'out', 'estado' => 'enviado', 'tipo' => 'document', 'cuerpo' => null, 'media_id' => 'M-2', 'media_filename' => 'lista.pdf', 'sent_at' => $this->a_las('10:06')]);

        $historial = $this->historial($s['lead']);

        $this->assertStringContainsString(
            "[27/11/2026 10:01] SISTEMA: Hola, soy Martin, que rubro tenes?\n"
            . "[27/11/2026 10:03] LEAD (WhatsApp personal de Lucas): [imagen]\n"
            . "[27/11/2026 10:04] LUCAS (audio transcripto, WhatsApp personal): [audio sin transcripción]\n"
            . "[27/11/2026 10:05] SETTER: Te llamo en un rato\n"
            . "[27/11/2026 10:06] LUCAS (WhatsApp personal): [documento: lista.pdf]\n"
            . "[27/11/2026 10:10] LEAD (audio transcripto): te mando un audio con mi rubro\n",
            $historial
        );
    }

    /**
     * CA8 (b) — Un lead sin chat personal ni cliente promovido: salida idéntica, byte a byte, a la de hoy.
     *
     * @return void
     */
    public function test_sin_otros_canales_es_identico(): void
    {
        $lead = $this->crear_lead(['phone' => '0351 15 999-0003']);
        $this->mensaje_de_lead($lead, 'lead', $this->a_las('10:00'), 'Hola, quiero info del sistema');
        $this->mensaje_de_lead($lead, 'sistema', $this->a_las('10:01'), 'Hola, soy Martin, que rubro tenes?');
        $this->mensaje_de_lead($lead, 'setter', $this->a_las('10:05'), 'Te llamo en un rato');
        $audio = $this->mensaje_de_lead($lead, 'lead', $this->a_las('10:10'), 'te mando un audio con mi rubro', ['kind' => 'audio']);
        $this->adjunto_de_lead($audio);

        // Hay personal y soporte en la base, pero de OTRA persona: no pueden filtrarse.
        $this->sembrar_personal(['chat_telefono' => self::CHAT_AJENO, 'cuerpo' => 'Mensaje de otra persona', 'sent_at' => $this->a_las('09:00')]);
        $otro = $this->crear_cliente(['phone' => '+54 9 351 555-0000']);
        $this->mensaje_de_soporte($this->ticket_de($otro, 'whatsapp'), 'user', $this->a_las('09:30'), 'Soporte de otro cliente');

        $this->assertSame(self::LINEAS_DEL_LEAD, $this->historial($lead));
    }

    /**
     * CA8 (c) — Con 45 mensajes personales y 35 de soporte sólo entran los 30 más nuevos de cada canal, y un texto de 3000
     * caracteres entra cortado a 1000.
     *
     * @return void
     */
    public function test_tope_30_por_canal_y_1000_caracteres(): void
    {
        $s = $this->sembrar_conversaciones(false);

        // 45 personales muy anteriores a los sembrados (de 00:00 a 00:44) y uno larguísimo, el más nuevo de todos los extras.
        for ($i = 1; $i <= 45; $i++) {
            $this->sembrar_personal([
                'cuerpo' => sprintf('personal-masivo-%02d', $i),
                'sent_at' => $this->a_las('00:00')->addMinutes($i - 1),
            ]);
        }
        $this->sembrar_personal(['direccion' => 'out', 'estado' => 'enviado', 'cuerpo' => str_repeat('x', 3000), 'sent_at' => $this->a_las('11:50')]);

        // 35 de soporte, también anteriores (01:00 a 01:34).
        for ($i = 1; $i <= 35; $i++) {
            $this->mensaje_de_soporte($s['t1'], 'user', $this->a_las('01:00')->addMinutes($i - 1), sprintf('soporte-masivo-%02d', $i));
        }

        $historial = $this->historial($s['lead']);

        // Personal: de los 45 + 3 sembrados + 1 largo = 49 mensajes personales; entran los 30 más nuevos:
        // el largo, los 3 sembrados (09:00, 09:30, 11:15) y los 26 últimos de los masivos (20 a 45).
        $this->assertStringContainsString('personal-masivo-45', $historial);
        $this->assertStringContainsString('personal-masivo-20', $historial);
        $this->assertStringNotContainsString('personal-masivo-19', $historial);
        $this->assertStringNotContainsString('personal-masivo-01', $historial);
        $this->assertSame(30, substr_count($historial, 'WhatsApp personal'), 'Exactamente 30 turnos del personal.');

        // Soporte: 35 + 3 sembrados = 38; entran 30. Los 3 sembrados son los más nuevos (11:xx): quedan 27 masivos (09 a 35).
        $this->assertStringContainsString('soporte-masivo-35', $historial);
        $this->assertStringContainsString('soporte-masivo-09', $historial);
        $this->assertStringNotContainsString('soporte-masivo-08', $historial);
        $this->assertStringNotContainsString('soporte-masivo-01', $historial);
        $this->assertSame(30, substr_count($historial, '(soporte)') + substr_count($historial, 'SOPORTE:'), 'Exactamente 30 turnos de soporte.');

        // El texto largo entra cortado a 1000 caracteres, ni uno más.
        $this->assertStringContainsString('LUCAS (WhatsApp personal): ' . str_repeat('x', 1000) . "\n", $historial);
        $this->assertStringNotContainsString(str_repeat('x', 1001), $historial);
    }

    /**
     * CA8 (d) — Con `lead_historial_otros_canales = '0'` la salida es la de hoy aunque haya personal y soporte; con '1' (y por
     * defecto) entran. El interruptor se lee en cada llamada: no hace falta deploy.
     *
     * @return void
     */
    public function test_interruptor_apagado(): void
    {
        $s = $this->sembrar_conversaciones(false);

        $this->assertStringContainsString('WhatsApp personal', $this->historial($s['lead']), 'Por defecto los otros canales entran.');

        AdminSetting::set('lead_historial_otros_canales', '0');
        $this->assertSame(self::LINEAS_DEL_LEAD, $this->historial($s['lead']));

        AdminSetting::set('lead_historial_otros_canales', '1');
        $this->assertStringContainsString('WhatsApp personal', $this->historial($s['lead']));
        $this->assertStringContainsString('LEAD (soporte)', $this->historial($s['lead']));
    }
}
