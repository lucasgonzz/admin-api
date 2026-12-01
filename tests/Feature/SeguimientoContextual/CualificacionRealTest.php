<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Lead;
use App\Models\LeadCompromiso;
use App\Models\LeadMessage;

/**
 * Alcance 4 de la misión `seguimiento-implementacion-contextual` (CA13): cualificación REAL, no un solo saludo.
 *
 * Definición operativa de Lucas (1/12/2026): cualificado = negocio o necesidad + interés explícito o acuerdo de retomar.
 * Un saludo único NO cualifica y un referido sin interés NO cualifica. `GET claude/leads/{id}/cualificacion` sólo LEE: no
 * manda nada, no escribe mensajes y no cambia el estado del lead.
 *
 * Caso de aceptación «Ro» (lead 697, sintético): sus mensajes manuales del 1/12 10:09 y 10:10 quedan registrados como una
 * corrección del compromiso (acuerdo de retomar): cualificado, hay que consultar antes de vender y NO se reenvía nada.
 * La forma de esa corrección depende de `entrega-real-compromisos` (ver `ContratoDeEntregaRealCompromisos`).
 *
 * Hoy fallan: la ruta no existe (404).
 */
class CualificacionRealTest extends BaseDelSeguimientoContextual
{
    /**
     * Un lead neutro (estado `nuevo`, que no es de interés explícito) con lo que se pida pisar.
     *
     * @param array<string, mixed> $atributos Atributos del lead.
     *
     * @return Lead
     */
    private function lead_neutro(array $atributos = []): Lead
    {
        return $this->crear_lead(array_merge(['status' => 'nuevo', 'company_name' => null], $atributos));
    }

    /**
     * Un entrante del lead.
     *
     * @param Lead   $lead  El lead.
     * @param string $texto Lo que escribió.
     *
     * @return void
     */
    private function entrante_del_lead(Lead $lead, string $texto): void
    {
        LeadMessage::create([
            'lead_id' => $lead->id, 'sender' => 'lead', 'kind' => 'text', 'content' => $texto,
            'status' => 'enviado', 'is_followup' => false, 'sent_at' => now()->subDay(),
        ]);
    }

    /**
     * Pide la cualificación y comprueba lo que NUNCA puede pasar: ningún mensaje nuevo, ningún envío, el estado intacto.
     *
     * @param Lead $lead El lead.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function cualificar(Lead $lead)
    {
        $mensajes = LeadMessage::where('lead_id', $lead->id)->count();
        $estado   = (string) $lead->status;

        $respuesta = $this->getJson('/api/claude/leads/' . $lead->id . '/cualificacion', $this->headers());
        $respuesta->assertStatus(200);

        $this->assertSame($mensajes, LeadMessage::where('lead_id', $lead->id)->count(), 'La cualificación escribió mensajes del lead.');
        $this->assertSame($estado, (string) Lead::find($lead->id)->status, 'La cualificación cambió el estado del lead.');
        $this->assertCount(0, $this->espia->plantillas);
        $this->assertCount(0, $this->espia->textos);

        return $respuesta;
    }

    /**
     * CA13 (a). Un único entrante «Hola» no cualifica: descarte `saludo_unico`.
     *
     * @return void
     */
    public function test_saludo_unico(): void
    {
        $lead = $this->lead_neutro(['business_type' => null]);
        $this->entrante_del_lead($lead, 'Hola');

        $respuesta = $this->cualificar($lead);

        $this->assertFalse((bool) $respuesta->json('cualificado'));
        $this->assertSame('saludo_unico', $respuesta->json('descarte'));
    }

    /**
     * CA13 (b). Un referido con rubro pero sin interés ni compromiso no cualifica: `referido_sin_interes`.
     *
     * @return void
     */
    public function test_referido_sin_interes(): void
    {
        $referente = $this->crear_cliente('Cliente Que Refiere');
        $lead      = $this->lead_neutro(['business_type' => 'ferretería', 'referido_por_client_id' => $referente->id]);

        $respuesta = $this->cualificar($lead);

        $this->assertFalse((bool) $respuesta->json('cualificado'));
        $this->assertSame('referido_sin_interes', $respuesta->json('descarte'));
        $this->assertTrue((bool) $respuesta->json('criterios.negocio_o_necesidad'));
        $this->assertFalse((bool) $respuesta->json('criterios.interes_explicito'));
    }

    /**
     * CA13 (c). Rubro más motivo de interés explícito: cualificado, sin descarte.
     *
     * @return void
     */
    public function test_negocio_e_interes(): void
    {
        $lead = $this->lead_neutro([
            'business_type'  => 'ferretería',
            'ficha_vendedor' => ['motivo_interes' => 'Quiere dejar de facturar a mano y controlar el stock.'],
        ]);

        $respuesta = $this->cualificar($lead);

        $this->assertTrue((bool) $respuesta->json('cualificado'));
        $this->assertNull($respuesta->json('descarte'));
        $this->assertTrue((bool) $respuesta->json('criterios.negocio_o_necesidad'));
        $this->assertTrue((bool) $respuesta->json('criterios.interes_explicito'));
    }

    /**
     * CA13 (d). El caso «Ro» (lead 697, sintético): necesidad concreta, un compromiso de escribir en revisión y la
     * corrección «retomado por Lucas por WhatsApp personal 10:09/10:10». Cualificado por el acuerdo de retomar; hay que
     * consultar antes de vender; NO se reenvía nada; el acuerdo viaja en `acuerdos`.
     *
     * @return void
     */
    public function test_ro_acuerdo_no_reenviar(): void
    {
        $lead = $this->lead_neutro([
            'business_type'  => 'estudio contable',
            'ficha_vendedor' => ['dolor' => 'factura con SIAP que deja de andar en febrero'],
        ]);
        $compromiso = LeadCompromiso::create([
            'lead_id' => $lead->id, 'vence_at' => now()->addDay(), 'accion' => LeadCompromiso::ACCION_ESCRIBIR,
            'origen' => LeadCompromiso::ORIGEN_MANUAL, 'status' => LeadCompromiso::STATUS_REVISAR, 'resumen' => 'Retomar con Ro después de su semana de descanso.',
        ]);
        ContratoDeEntregaRealCompromisos::corregir_un_compromiso($compromiso, 'contacto retomado por Lucas por WhatsApp personal 10:09/10:10');

        $respuesta = $this->cualificar($lead);

        $this->assertTrue((bool) $respuesta->json('cualificado'));
        $this->assertTrue((bool) $respuesta->json('criterios.acuerdo_de_retomar'));
        $this->assertTrue((bool) $respuesta->json('consultar_antes_de_vender'));
        $this->assertTrue((bool) $respuesta->json('no_reenviar'));
        $this->assertNotEmpty($respuesta->json('acuerdos'));
        $this->assertStringContainsString('WhatsApp personal', (string) json_encode($respuesta->json('acuerdos'), JSON_UNESCAPED_UNICODE));
    }

    /**
     * CA13 (e). Sólo el rubro, sin interés ni acuerdo: no cualifica (`sin_interes`).
     *
     * @return void
     */
    public function test_solo_negocio(): void
    {
        $lead = $this->lead_neutro(['business_type' => 'kiosco']);

        $respuesta = $this->cualificar($lead);

        $this->assertFalse((bool) $respuesta->json('cualificado'));
        $this->assertSame('sin_interes', $respuesta->json('descarte'));
    }
}
