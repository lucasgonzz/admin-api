<?php

namespace Tests\Feature\Cuestionario;

use App\Models\AdminSetting;
use App\Models\LeadEventoMeta;
use App\Services\MetaConversionesService;
use App\Services\Prueba\PruebaSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Los eventos del píxel y de la API de Conversiones de Meta del cuestionario (misión formulario-calificacion-leads, criterios CA8 y CA9
 * del PLAN).
 *
 * Lo pedido por Lucas: el evento de conversión `Lead` SÓLO cuando el lead califica, y `Schedule` cuando reserva turno; nada de eventos de
 * conversión para el tibio ni el descalificado. El servidor devuelve a la página los `event_id` (`cc-lead-<id>-web-lead` y
 * `cc-lead-<id>-web-schedule`), que la página usa para el píxel del navegador y así Meta deduplica contra lo que manda el servidor.
 *
 * Con el correo del lead en la lista de ensayos (`prueba_ensayo_correos`) las filas quedan `omitido`, no sale nada a Meta y la respuesta
 * no devuelve ids (sin id, la página no dispara el píxel): así los ensayos no ensucian la campaña.
 *
 * Hoy están EN ROJO: la ruta no existe (404).
 */
class EventosMetaDelCuestionarioTest extends BaseDelCuestionario
{
    /**
     * CA8. Un calificado devuelve `meta_eventos = [{Lead, cc-lead-<id>-web-lead}]`, deja UNA fila `Lead` del canal `web` y manda a Meta el
     * evento con `action_source=website`, la URL de la página y la cookie del navegador. Un tibio y un descalificado devuelven la lista
     * vacía y no dejan ninguna fila ni mandan nada a Meta.
     *
     * @return void
     */
    public function test_lead_solo_para_calificado_web(): void
    {
        /* Calificado. */
        $calificado = $this->enviar_y_obtener('calificado');
        $lead       = $calificado['lead'];
        $this->assertNotNull($lead, 'Se creó el lead.');

        $this->assertSame(
            [['nombre' => 'Lead', 'event_id' => 'cc-lead-' . $lead->id . '-web-lead']],
            $calificado['respuesta']->json('meta_eventos'),
            'El calificado devuelve el id del evento Lead para que la página dispare el píxel.'
        );
        $this->assertFalse($calificado['respuesta']->json('ensayo'));

        /* La solicitud del diagnóstico (`SubmitApplication`, misión diagnostico-ajustes) se mira aparte: acá sólo las etapas del embudo. */
        $filas = LeadEventoMeta::query()->where('lead_id', $lead->id)->where('evento', '!=', 'SubmitApplication')->get();
        $this->assertSame(['Lead'], $filas->pluck('evento')->all(), 'Una sola fila de etapa, la del Lead: sin Schedule hasta que reserve.');
        $this->assertSame(LeadEventoMeta::CANAL_WEB, $filas[0]->canal);
        $this->assertSame(LeadEventoMeta::ESTADO_ENVIADO, $filas[0]->estado);

        $enviados = array_values(array_filter($this->eventos_enviados_a_meta(), function ($evento) {
            return $evento['event_name'] !== 'SubmitApplication';
        }));
        $this->assertCount(1, $enviados, 'Un solo evento de etapa salió a Meta.');
        $this->assertSame('Lead', $enviados[0]['event_name']);
        $this->assertSame('cc-lead-' . $lead->id . '-web-lead', $enviados[0]['event_id']);
        $this->assertSame('website', $enviados[0]['action_source']);
        $this->assertSame(self::URL_PAGINA, $enviados[0]['event_source_url'], 'La URL de la página, con sus UTM.');
        $this->assertSame(self::FBP, $enviados[0]['user_data']['fbp']);

        /* Tibio: ningún evento de etapa; sólo la solicitud del diagnóstico (SubmitApplication), que la página manda sola. */
        $tibio = $this->enviar_y_obtener('tibio');
        $this->assertSame([], $tibio['respuesta']->json('meta_eventos'), 'El tibio no dispara el evento de conversión.');
        $this->assertSame(
            ['SubmitApplication'],
            LeadEventoMeta::query()->where('lead_id', $tibio['lead']->id)->pluck('evento')->all(),
            'El tibio deja exactamente una fila: la solicitud del diagnóstico.'
        );

        /* Descalificado: ni filas ni pedidos (se mide alrededor del descalificado solo). */
        $pedidos_antes = $this->pedidos_a_meta();
        $filas_antes   = LeadEventoMeta::query()->count();

        $descalificado = $this->enviar_y_obtener('descalificado');
        $this->assertSame([], $descalificado['respuesta']->json('meta_eventos'), 'El descalificado no dispara ningún evento.');

        $this->assertSame($filas_antes, LeadEventoMeta::query()->count(), 'El descalificado no deja filas de Meta.');
        $this->assertSame($pedidos_antes, $this->pedidos_a_meta(), 'El descalificado no manda nada a Meta.');
    }

    /**
     * CA8. Un calificado cuyo correo está en la lista de ensayos: `ensayo: true`, `meta_eventos` vacío, la fila del Lead queda `omitido`
     * (motivo ensayo) y no sale ningún pedido a Meta.
     *
     * @return void
     */
    public function test_ensayo_omitido(): void
    {
        AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, 'ensayo-diagnostico@ejemplo.test');

        $enviado = $this->enviar_y_obtener('calificado', ['email' => 'ensayo-diagnostico@ejemplo.test']);
        $lead    = $enviado['lead'];

        $this->assertTrue($enviado['respuesta']->json('ensayo'), 'La respuesta marca que es un ensayo.');
        $this->assertSame([], $enviado['respuesta']->json('meta_eventos'), 'Sin ids: la página no dispara el píxel en un ensayo.');
        $this->assertTrue((bool) $this->fila_del_cuestionario($enviado['uuid'])->ensayo, 'La fila del cuestionario queda marcada como ensayo.');

        $filas = LeadEventoMeta::query()->where('lead_id', $lead->id)->get();
        $this->assertSame(['Lead'], $filas->pluck('evento')->all());
        $this->assertSame(LeadEventoMeta::ESTADO_OMITIDO, $filas[0]->estado);
        $this->assertSame(LeadEventoMeta::MOTIVO_ENSAYO, $filas[0]->ultimo_error);
        $this->assertSame([], $this->eventos_enviados_a_meta(), 'Nada sale a Meta en un ensayo.');
    }

    /**
     * CA9. Reservar un turno devuelve `meta_eventos = [{Schedule, cc-lead-<id>-web-schedule}]`, deja `leads.reunion_web_agendada_at` y
     * una fila `Schedule` del canal web (sin duplicar el Lead), y manda a Meta el Schedule con `action_source=website`. Sin calendario
     * conectado (modo franjas) también cuenta: el lead pidió su turno.
     *
     * @return void
     */
    public function test_schedule_al_reservar(): void
    {
        $this->crear_a_lucas_para_la_reunion(false);
        $enviado = $this->enviar_y_obtener('calificado');
        $lead    = $enviado['lead'];
        $this->assertNull(DB::table('leads')->where('id', $lead->id)->value('reunion_web_agendada_at'), 'Antes de reservar no hay marca de reunión.');

        $reserva = $this->reservar_turno($enviado['uuid'], [
            'dia' => '2026-12-03', 'franja' => 'tarde', 'fbp' => self::FBP, 'event_source_url' => self::URL_PAGINA,
        ]);
        $reserva->assertStatus(201);

        $this->assertSame(
            [['nombre' => 'Schedule', 'event_id' => 'cc-lead-' . $lead->id . '-web-schedule']],
            $reserva->json('meta_eventos'),
            'Al reservar se devuelve el id del evento Schedule.'
        );
        $this->assertNotNull(DB::table('leads')->where('id', $lead->id)->value('reunion_web_agendada_at'), 'Queda la marca de que reservó desde la web.');

        $filas = LeadEventoMeta::query()->where('lead_id', $lead->id)->where('evento', '!=', 'SubmitApplication')->orderBy('id')->get();
        $this->assertSame(['Lead', 'Schedule'], $filas->pluck('evento')->all(), 'Un Lead y un Schedule, sin repetidos.');
        $this->assertSame([LeadEventoMeta::CANAL_WEB, LeadEventoMeta::CANAL_WEB], $filas->pluck('canal')->all());

        /* Sin la solicitud del diagnóstico (SubmitApplication), que tiene su propio test. */
        $enviados = array_values(array_filter($this->eventos_enviados_a_meta(), function ($evento) {
            return $evento['event_name'] !== 'SubmitApplication';
        }));
        $nombres = array_column($enviados, 'event_name');
        $this->assertSame(['Lead', 'Schedule'], $nombres, 'A Meta salieron los dos, en orden.');
        $schedule = $enviados[array_search('Schedule', $nombres, true)];
        $this->assertSame('cc-lead-' . $lead->id . '-web-schedule', $schedule['event_id']);
        $this->assertSame('website', $schedule['action_source']);
    }

    /**
     * CA9. La reunión desde la web sólo cuenta en el canal `web`: un lead de anuncio Click-to-WhatsApp (con `ctwa_clid`) que tenga la marca
     * `reunion_web_agendada_at` NO alcanza `QualifiedLead` por eso, y un lead web con la marca sí alcanza `Schedule`, aunque su estado
     * siga en `nuevo`. (Es un cálculo del servicio: la marca se pone en memoria, sin guardar.)
     *
     * @return void
     */
    public function test_canal_whatsapp_no_alcanza_por_reunion_web(): void
    {
        $servicio = app(MetaConversionesService::class);

        /* Lead web (origen landing, sin ctwa_clid) con la marca: alcanza el Schedule. */
        $web = $this->crear_lead_del_tablero('nuevo', ['origen' => 'landing']);
        $web->reunion_web_agendada_at = Carbon::now();
        $this->assertContains(
            'Schedule',
            $servicio->eventos_alcanzados($web, LeadEventoMeta::CANAL_WEB),
            'En el canal web, haber reservado un turno desde la página alcanza el Schedule.'
        );

        /* Lead de anuncio de WhatsApp (con ctwa_clid) con la marca: no alcanza QualifiedLead por eso. */
        $whatsapp = $this->crear_lead_del_tablero('nuevo', ['origen' => 'anuncio_whatsapp', 'ctwa_clid' => 'ctwa-de-prueba-123']);
        $whatsapp->reunion_web_agendada_at = Carbon::now();
        $this->assertNotContains(
            'QualifiedLead',
            $servicio->eventos_alcanzados($whatsapp, LeadEventoMeta::CANAL_WHATSAPP),
            'El canal WhatsApp no cambia: la reunión desde la web no lo hace alcanzar QualifiedLead.'
        );
        $this->assertSame([], $servicio->eventos_alcanzados($whatsapp, LeadEventoMeta::CANAL_WHATSAPP), 'Un lead nuevo de WhatsApp no alcanza ningún evento.');
    }
}
