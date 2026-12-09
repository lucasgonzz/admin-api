<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\Lead;
use App\Models\LeadScheduledMessage;
use App\Services\LeadAiService;
use App\Services\LeadEmbudoSeguimientosService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/**
 * Misión simulacion-embudo-perfiles, ronda 7, puntos 4 a 6 (tercera simulación).
 *
 *  4. Seba mandó su `.xlsx` por el chat de ventas y Martín contestó «mandámela… ¿la tenés en Excel?»: el agente no veía el adjunto. El
 *     turno tiene que llevar el archivo como contexto.
 *  5. Omar, escalado con motivo, recibió el seguimiento de la demo con Juan (#2486): mientras el lead esté escalado con motivo, los
 *     seguimientos de venta no se programan y los pendientes se cancelan.
 *  6. «Perfecto, Vale. así lo ves con calma…» (#2476): al sacar una oración prometida no puede quedar un fragmento suelto ni una
 *     oración que empiece en minúscula.
 */
class AdjuntoEscaladoYFragmentosTest extends BaseDeLaSimulacionEmbudo
{
    /** Tipo MIME de un .xlsx. */
    private const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * La charla prendida, el disco público falso y un setter (la tarea del Excel necesita a quién asignarse).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
        Storage::fake('public');
        $this->crear_admin_con_roles('Lucas', ['es_setter' => true]);
    }

    /**
     * 4. Un `.xlsx` entrante por el webhook real aparece en el historial que lee el agente, con su nombre y la aclaración de que ya se
     * le pasó al equipo.
     *
     * @return void
     */
    public function test_el_agente_ve_el_adjunto_del_lead(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $archivo = 'stock mundo mascotas.xlsx';
        $body = json_encode([
            'event'        => 'whatsapp.message.received',
            'conversation' => ['phone_number' => (string) $lead->phone, 'contact_name' => 'Seba'],
            'message'      => [
                'id' => 'wamid.adjunto.1', 'from' => (string) $lead->phone, 'type' => 'document',
                'document' => ['id' => 'media-1', 'mime_type' => self::MIME_XLSX, 'link' => 'https://archivos.test/' . rawurlencode($archivo)],
                'timestamp' => (string) now()->getTimestamp(),
            ],
        ]);
        $this->call('POST', '/api/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_KAPSO_SIGNATURE' => hash_hmac('sha256', $body, self::$SECRETO_DEL_FLUJO),
        ], $body)->assertStatus(200);

        $historial = app(LeadAiService::class)->historial_de_la_conversacion(Lead::query()->with('messages')->find((int) $lead->id));

        $this->assertStringContainsString('El lead mandó un archivo', $historial, 'El agente tiene que enterarse de que llegó un archivo.');
        $this->assertStringContainsString('xlsx', $historial, 'Con su nombre.');
        $this->assertStringContainsString('ya se le pasó al equipo', $historial, 'Y de que ya está en manos del equipo.');
    }

    /**
     * 5. Lead escalado con motivo: no se programa el seguimiento y el que estaba pendiente se cancela con `escalado` sin mandar nada.
     *
     * @return void
     */
    public function test_un_lead_escalado_no_recibe_seguimientos_de_venta(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, 'Entiendo. ¿Y cuántos productos manejás más o menos?');
        LeadEmbudoSeguimientosService::programar_para_estado($lead->fresh());
        $paso = LeadScheduledMessage::query()->where('lead_id', (int) $lead->id)->where('status', LeadScheduledMessage::STATUS_PENDIENTE)->whereNotNull('paso_embudo')->first();
        $this->assertNotNull($paso, 'Precondición: hay un seguimiento programado.');

        $lead = $lead->fresh();
        $lead->requiere_intervencion_humana = true;
        $lead->intervencion_motivo          = 'Pidió hablar con una persona';
        $lead->save();

        Carbon::setTestNow(Carbon::instance($paso->scheduled_send_at)->addMinute());
        Artisan::call('leads:send-scheduled-messages');

        $this->assertSame(LeadScheduledMessage::STATUS_CANCELADO, (string) $paso->fresh()->status, 'El seguimiento se cancela.');
        $this->assertSame('escalado', (string) $paso->fresh()->canceled_reason);
        $this->assertSame([], $this->envios->textos, 'Y no sale nada por WhatsApp.');

        /* Y reprogramar no deja uno nuevo mientras siga escalado. */
        LeadEmbudoSeguimientosService::programar_para_estado($lead->fresh());
        $this->assertSame(0, LeadScheduledMessage::query()->where('lead_id', (int) $lead->id)->where('status', LeadScheduledMessage::STATUS_PENDIENTE)->whereNotNull('paso_embudo')->count());
    }

    /**
     * 6. Al sacar la promesa de Juan no queda un fragmento que dependía de ella ni una oración que empiece en minúscula.
     *
     * @return void
     */
    public function test_no_quedan_fragmentos_sueltos_al_sacar_la_promesa(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, '¿Te gustaría ver la plataforma en una demo con Juan?');
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'bueno que me llame pero despues de las 5 que cierro');

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia(
            "Perfecto, Vale. Juan te llama después de las 5. así lo ves con calma y sin cortar la atención del local.\n---\nYa tenés identificado lo que más te duele: la web vendiendo lo que en el local ya no tenés.",
            'acepto_probar',
            'conversacional',
            [],
            ['cita_del_si' => 'bueno que me llame pero despues de las 5 que cierro']
        ));

        $texto = (string) $mensaje->content;
        $this->assertStringContainsString('prepararte la demo', $texto, 'Precondición: pasó a Juan con el aviso.');
        $this->assertStringNotContainsString('así lo ves', $texto, 'El fragmento que dependía de la promesa se va: ' . $texto);
        foreach (preg_split('/\n---\n/u', $texto) as $segmento) {
            foreach (preg_split('/(?<=[.!?])\s+/u', trim($segmento)) as $oracion) {
                $this->assertDoesNotMatchRegularExpression('/^\p{Ll}/u', $oracion, 'Ninguna oración empieza en minúscula: «' . $oracion . '» en ' . $texto);
            }
        }
        $this->assertStringContainsString('Perfecto, Vale.', $texto);
    }

    /**
     * Manda un `.xlsx` por el webhook real.
     *
     * @param Lead $lead
     *
     * @return void
     */
    private function mandar_planilla(Lead $lead): void
    {
        $body = json_encode([
            'event'        => 'whatsapp.message.received',
            'conversation' => ['phone_number' => (string) $lead->phone, 'contact_name' => 'Seba'],
            'message'      => [
                'id' => 'wamid.planilla.' . $lead->id, 'from' => (string) $lead->phone, 'type' => 'document',
                'document' => ['id' => 'media-p', 'mime_type' => self::MIME_XLSX, 'link' => 'https://archivos.test/stock.xlsx'],
                'timestamp' => (string) now()->getTimestamp(),
            ],
        ]);
        $this->call('POST', '/api/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_KAPSO_SIGNATURE' => hash_hmac('sha256', $body, self::$SECRETO_DEL_FLUJO),
        ], $body)->assertStatus(200);
    }

    /**
     * Ronda 8, punto 8 (Seba #2548): el lead mandó una planilla, no tiene prueba y el mensaje no trae el link: se agrega el link de la
     * prueba (el que usa el flujo, no uno escrito a mano).
     *
     * @return void
     */
    public function test_la_planilla_sin_prueba_lleva_el_link(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mandar_planilla($lead);

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia('Gracias por la planilla, ya quedó en manos del equipo. ¿Cuántos proveedores tenés?', 'contactado'));

        $link = \App\Services\LeadOfertaDePruebaService::link();
        $this->assertSame(1, substr_count((string) $mensaje->content, $link), 'El link de la prueba sale una vez: ' . $mensaje->content);
    }

    /**
     * Punto 8. CONTROLES NEGATIVOS: sin planilla no se agrega el link, y si el mensaje ya lo trae no se repite.
     *
     * @return void
     */
    public function test_sin_planilla_o_con_el_link_ya_puesto_no_se_agrega(): void
    {
        $link = \App\Services\LeadOfertaDePruebaService::link();

        $sin_planilla = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $mensaje = $this->turno($sin_planilla->fresh(), $this->paquete_ia('Dale, contame cuántos proveedores tenés.', 'contactado'));
        $this->assertStringNotContainsString($link, (string) $mensaje->content, 'Sin planilla no hay link.');

        $con_planilla = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mandar_planilla($con_planilla);
        $mensaje = $this->turno($con_planilla->fresh(), $this->paquete_ia('Gracias por la planilla. Mientras tanto creá tu prueba: ' . $link, 'contactado'));
        $this->assertSame(1, substr_count((string) $mensaje->content, $link), 'Ya traía el link: no se repite.');
    }

    /**
     * Ronda 9, punto 2: el link por planilla sale UNA sola vez por lead; tres turnos seguidos lo llevan una vez.
     *
     * @return void
     */
    public function test_el_link_por_planilla_sale_una_sola_vez(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mandar_planilla($lead);
        $link = \App\Services\LeadOfertaDePruebaService::link();

        $total = 0;
        foreach (['Gracias por la planilla. ¿Cuántos proveedores tenés?', 'Dale, anotado. ¿Y cuántos productos?', 'Perfecto. ¿Usás balanza?'] as $texto) {
            $this->avanzar(60);
            $this->mensaje_del_lead($lead, 'seguimos');
            $total += substr_count((string) $this->turno($lead->fresh(), $this->paquete_ia($texto, 'contactado'))->content, $link);
        }

        $this->assertSame(1, $total, 'El link salió una vez en tres turnos.');
    }

    /**
     * Ronda 9, punto 2. CONTROLES NEGATIVOS: un cliente con reclamo de soporte (fuera del embudo) o un lead escalado con motivo no
     * reciben el link de la prueba por mandar una planilla.
     *
     * @return void
     */
    public function test_el_link_por_planilla_no_va_a_clientes_ni_a_escalados(): void
    {
        $link = \App\Services\LeadOfertaDePruebaService::link();

        $cliente = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mandar_planilla($cliente);
        $cliente->fuera_del_embudo_motivo = 'cliente_soporte';
        $cliente->save();
        $this->assertStringNotContainsString($link, (string) $this->turno($cliente->fresh(), $this->paquete_ia('Gracias, lo ve Soporte.', 'contactado'))->content);

        $escalado = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mandar_planilla($escalado);
        $escalado->requiere_intervencion_humana = true;
        $escalado->intervencion_motivo          = 'Pidió hablar con una persona';
        $escalado->save();
        $this->assertStringNotContainsString($link, (string) $this->turno($escalado->fresh(), $this->paquete_ia('Gracias por la planilla.', 'contactado'))->content);
    }
}
