<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\LeadEventoMeta;
use App\Services\MetaConversionesService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;

/**
 * El conciliador borra el contexto del navegador (IP, user agent) de la `SubmitApplication` ya enviada cuando pasó la ventana de 7 días en la que un
 * `LeadBueno` todavía puede heredarlo (misión diagnostico-embudo-propio, U1).
 */
class LimpiezaDelContextoDeLaSolicitudTest extends BaseDelEmbudoPropio
{
    /**
     * Un diagnóstico tibio con su `SubmitApplication` enviada y el contexto vuelto a poner, creada hace `$dias` días.
     *
     * @param int $dias Antigüedad de la solicitud.
     *
     * @return LeadEventoMeta La fila de la solicitud.
     */
    private function solicitud_de_hace(int $dias): LeadEventoMeta
    {
        $enviado   = $this->diagnostico('tibio', Carbon::now()->subDays($dias));
        $solicitud = LeadEventoMeta::query()->where('lead_id', $enviado['lead']->id)->where('evento', 'SubmitApplication')->firstOrFail();
        $solicitud->event_time   = Carbon::now()->subDays($dias);
        $solicitud->contexto_web = ['client_user_agent' => 'UA', 'event_source_url' => self::URL_PAGINA];
        $solicitud->save();

        return $solicitud->fresh();
    }

    public function test_se_conserva_a_los_6_dias_y_se_borra_a_los_8(): void
    {
        Queue::fake();
        $reciente = $this->solicitud_de_hace(6);
        $vieja    = $this->solicitud_de_hace(8);
        $this->assertSame(LeadEventoMeta::ESTADO_ENVIADO, $reciente->estado, 'Precondición: la solicitud ya salió.');

        app(MetaConversionesService::class)->conciliar();

        $this->assertNotEmpty($reciente->fresh()->contexto_web, 'A los 6 días el LeadBueno todavía puede heredarlo.');
        $this->assertNull($vieja->fresh()->contexto_web, 'A los 8 días ya no sirve y se borra.');
    }

    public function test_un_lead_bueno_pendiente_dentro_de_ventana_no_pierde_su_contexto(): void
    {
        Queue::fake();
        $solicitud = $this->solicitud_de_hace(5);
        $lead_id   = (int) $solicitud->lead_id;
        $fila      = LeadEventoMeta::create([
            'lead_id'      => $lead_id,
            'canal'        => LeadEventoMeta::CANAL_WEB,
            'evento'       => self::EVENTO_LEAD_BUENO,
            'estado'       => LeadEventoMeta::ESTADO_PENDIENTE,
            'event_id'     => 'cc-lead-' . $lead_id . '-web-leadbueno',
            'event_time'   => Carbon::now(),
            'intentos'     => 0,
            'contexto_web' => ['client_user_agent' => 'UA', 'event_source_url' => self::URL_PAGINA],
        ]);

        app(MetaConversionesService::class)->conciliar();

        $this->assertNotEmpty($fila->fresh()->contexto_web, 'El LeadBueno pendiente conserva su contexto.');
        $this->assertNotEmpty($solicitud->fresh()->contexto_web, 'Y la solicitud de 5 días también.');
    }
}
