<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\LeadEventoMeta;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * U1 de la misión diagnostico-embudo-propio: el botón «Tuvo reunión» del diagnóstico (`PUT api/admin/cuestionarios/{id}/reunion-realizada`).
 * Criterio CA6 del PLAN.
 *
 * Dar una reunión por realizada guarda cuándo y quién, y hace que el lead alcance la etapa 1 del embudo de Meta POR EL CANAL DEL LEAD: `Schedule`
 * si es de la web, `QualifiedLead` si viene de un anuncio de WhatsApp (nunca los dos). Si ya tenía esa etapa no se crea nada; volver a
 * marcar no pisa la fecha; sacar la marca limpia la fecha pero no retracta lo que ya se le avisó a Meta.
 *
 * 🔴 Hoy están EN ROJO: la ruta no existe (404) y la columna `reunion_realizada_at` tampoco.
 */
class ReunionRealizadaTest extends BaseDelEmbudoPropio
{
    /**
     * Un tibio con su lead, sin ninguna etapa de Meta registrada (ni Lead ni Schedule), de origen landing y sin click id.
     *
     * @return array{uuid: string, telefono: string, lead: \App\Models\Lead, respuesta: \Illuminate\Testing\TestResponse, cuestionario: \App\Models\LeadCuestionario}
     */
    private function tibio_de_la_web(): array
    {
        $enviado = $this->diagnostico('tibio', Carbon::now()->subDays(2));
        $lead    = $enviado['lead'];
        $this->assertNotNull($lead, 'Precondición: el tibio tiene lead.');
        $this->assertSame('landing', (string) $lead->origen, 'Precondición: el lead es de la landing.');
        $this->assertSame('', trim((string) $lead->ctwa_clid), 'Precondición: sin click id de WhatsApp.');
        $this->assertCount(0, LeadEventoMeta::query()->where('lead_id', $lead->id)->whereIn('evento', ['Lead', 'Schedule', 'QualifiedLead', 'LeadSubmitted'])->get(), 'Precondición: ninguna etapa registrada.');

        return $enviado;
    }

    /**
     * CA6 (web). En un lead de la landing sin `ctwa_clid` y sin `Schedule`, «tuvo reunión» deja `reunion_realizada_at` y quién la puso, y crea la fila web
     * `Schedule` (`cc-lead-<id>-web-schedule`) `pendiente`; la respuesta trae el diagnóstico y el `meta`.
     *
     * @return void
     */
    public function test_schedule_web(): void
    {
        Queue::fake();
        $enviado = $this->tibio_de_la_web();
        $id      = (int) $enviado['cuestionario']->id;
        $lead_id = (int) $enviado['lead']->id;

        $respuesta = $this->marcar_reunion_realizada($id, true);
        $respuesta->assertStatus(200);
        $this->assertSame($id, $respuesta->json('cuestionario.id'), 'La respuesta trae el diagnóstico presentado.');
        $this->assertNotNull($respuesta->json('meta'));

        $columnas = $this->columnas_de_marca($id);
        $this->assertNotNull($columnas->reunion_realizada_at, 'Queda la fecha de la reunión realizada.');
        $this->assertSame((int) $this->lucas->id, (int) $columnas->reunion_realizada_por_admin_id);

        $filas = $this->filas_de_evento($lead_id, LeadEventoMeta::CANAL_WEB, 'Schedule');
        $this->assertCount(1, $filas, 'Una fila Schedule web.');
        $this->assertSame('cc-lead-' . $lead_id . '-web-schedule', $filas[0]->event_id);
        $this->assertSame(LeadEventoMeta::ESTADO_PENDIENTE, $filas[0]->estado);
        $this->assertCount(0, $this->filas_de_evento($lead_id, LeadEventoMeta::CANAL_WHATSAPP, 'QualifiedLead'), 'No se reporta en los dos canales.');
    }

    /**
     * CA6 (WhatsApp). En un lead de anuncio de WhatsApp (con `ctwa_clid`) la misma etapa sale como `QualifiedLead` por el canal `whatsapp` y no como `Schedule`
     * web.
     *
     * @return void
     */
    public function test_qualifiedlead_whatsapp(): void
    {
        Queue::fake();
        config([
            'services.meta_capi.token'      => 'token-whatsapp-de-prueba',
            'services.meta_capi.dataset_id' => '999000111333',
            'services.meta_capi.waba_id'    => '123456789',
        ]);
        $enviado = $this->tibio_de_la_web();
        $id      = (int) $enviado['cuestionario']->id;
        $lead_id = (int) $enviado['lead']->id;
        DB::table('leads')->where('id', $lead_id)->update(['ctwa_clid' => 'ctwa-de-prueba-456', 'origen' => 'anuncio_whatsapp']);

        $this->marcar_reunion_realizada($id, true)->assertStatus(200);

        $filas = $this->filas_de_evento($lead_id, LeadEventoMeta::CANAL_WHATSAPP, 'QualifiedLead');
        $this->assertCount(1, $filas, 'La etapa 1 sale por el canal del lead: QualifiedLead por WhatsApp.');
        $this->assertSame('cc-lead-' . $lead_id . '-qualifiedlead', $filas[0]->event_id);
        $this->assertSame(LeadEventoMeta::ESTADO_PENDIENTE, $filas[0]->estado);
        $this->assertCount(0, $this->filas_de_evento($lead_id, LeadEventoMeta::CANAL_WEB, 'Schedule'), 'No se manda también el Schedule web.');
        $this->assertNotNull($this->columnas_de_marca($id)->reunion_realizada_at);
    }

    /**
     * CA6 (idempotencia). Si el lead ya tenía la etapa no se crean filas nuevas; marcar de nuevo no pisa la fecha; `{realizada: false}` limpia la fecha y la
     * columna de quién, pero no borra ninguna fila de Meta (lo que se le avisó a Meta no se retracta). Un diagnóstico inexistente es 404.
     *
     * @return void
     */
    public function test_no_duplica_ni_retracta(): void
    {
        Queue::fake();
        $enviado = $this->tibio_de_la_web();
        $id      = (int) $enviado['cuestionario']->id;
        $lead_id = (int) $enviado['lead']->id;

        /* El lead ya tenía su Schedule (por ejemplo, reservó desde la landing): marcar no suma nada. */
        LeadEventoMeta::create([
            'lead_id'    => $lead_id,
            'canal'      => LeadEventoMeta::CANAL_WEB,
            'evento'     => 'Schedule',
            'estado'     => LeadEventoMeta::ESTADO_ENVIADO,
            'event_id'   => 'cc-lead-' . $lead_id . '-web-schedule',
            'event_time' => Carbon::now()->subDay(),
            'intentos'   => 1,
        ]);
        $antes = $this->cantidad_de_filas_de_meta();

        $this->marcar_reunion_realizada($id, true)->assertStatus(200);
        $this->assertSame($antes, $this->cantidad_de_filas_de_meta(), 'Ya tenía la etapa: no se crea ninguna fila.');
        $primera_vez = $this->columnas_de_marca($id)->reunion_realizada_at;
        $this->assertNotNull($primera_vez);

        /* Otro día: marcar de nuevo no pisa la fecha original. */
        Carbon::setTestNow(Carbon::now()->addDay());
        $this->marcar_reunion_realizada($id, true)->assertStatus(200);
        $this->assertSame($primera_vez, $this->columnas_de_marca($id)->reunion_realizada_at, 'Volver a marcar no pisa la fecha.');
        $this->assertSame($antes, $this->cantidad_de_filas_de_meta());

        /* Sacar la marca: limpia la fecha y quién, pero deja las filas de Meta como están. */
        $limpiada = $this->marcar_reunion_realizada($id, false);
        $limpiada->assertStatus(200);
        $columnas = $this->columnas_de_marca($id);
        $this->assertNull($columnas->reunion_realizada_at);
        $this->assertNull($columnas->reunion_realizada_por_admin_id);
        $this->assertSame($antes, $this->cantidad_de_filas_de_meta(), 'No se retracta nada de lo que se le avisó a Meta.');
        $this->assertCount(1, $this->filas_de_evento($lead_id, LeadEventoMeta::CANAL_WEB, 'Schedule'));

        /* Inexistente: 404. */
        $this->marcar_reunion_realizada(987654321, true)->assertStatus(404);
    }
}
