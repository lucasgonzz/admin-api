<?php

namespace Tests\Feature\Cuestionario;

use App\Jobs\EnviarEventoMetaJob;
use App\Models\AdminSetting;
use App\Models\Lead;
use App\Models\LeadEventoMeta;
use App\Services\MetaConversionesService;
use App\Services\Prueba\PruebaSettings;
use Illuminate\Support\Facades\Queue;

/**
 * La copia de servidor del evento `SubmitApplication` del diagnóstico (misión diagnosticos-admin-y-campana, parte admin
 * `diagnostico-ajustes`, criterios CA1 a CA7 del PLAN).
 *
 * La landing (`comerciocity.com/diagnostico`) dispara el evento `SubmitApplication` del píxel una vez por envío, con el `eventID`
 * `diag-<uuid>`. Para que Meta lo deduplique y no se pierda en iOS o con bloqueadores, el servidor manda la misma señal por la API de
 * Conversiones, con el mismo `event_name` y el mismo `event_id`, al conjunto de datos del píxel (canal `web`). Sale para el calificado y
 * para el tibio (los dos tienen lead); no sale para el descalificado ni en un ensayo. No es una etapa del embudo: no se devuelve en
 * `meta_eventos` (la página arma `diag-<uuid>` sola) y no decide el canal del lead.
 *
 * Hoy están EN ROJO: el servidor no registra ni manda `SubmitApplication`.
 */
class SolicitudDelDiagnosticoEnMetaTest extends BaseDelCuestionario
{
    /** Nombre del evento. */
    private const EVENTO = 'SubmitApplication';

    /** URL de la página del diagnóstico: la que se usa cuando el navegador no manda `event_source_url`. */
    private const URL_DEL_DIAGNOSTICO = 'https://comerciocity.com/diagnostico';

    /**
     * Las filas `SubmitApplication` de un lead.
     *
     * @param int $lead_id
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    private function filas_de_solicitud(int $lead_id)
    {
        return LeadEventoMeta::query()->where('lead_id', $lead_id)->where('evento', self::EVENTO)->orderBy('id')->get();
    }

    /**
     * Los eventos `SubmitApplication` que salieron a Meta (al conjunto de datos de la web).
     *
     * @return array<int, array<string, mixed>>
     */
    private function solicitudes_enviadas(): array
    {
        return array_values(array_filter($this->eventos_enviados_a_meta(), function ($evento) {
            return $evento['event_name'] === self::EVENTO;
        }));
    }

    /**
     * Las filas de `lead_eventos_meta` que sobran en todo el sistema sin importar el lead (para medir antes y después).
     *
     * @return int
     */
    private function cantidad_de_filas_de_meta(): int
    {
        return (int) LeadEventoMeta::query()->count();
    }

    /**
     * CA1. Un calificado (no ensayo) deja una fila `SubmitApplication` del canal `web` con `event_id` `diag-<uuid>` en estado `enviado`, y a
     * Meta sale un evento con el mismo nombre e id, `action_source=website`, la URL de la página, `custom_data` con `content_name` y
     * `resultado`, y los datos de usuario (teléfono en dos variantes, correo, `external_id`, cookie, user-agent e IP). El `Lead` y su envío
     * siguen igual y `meta_eventos` de la respuesta sigue siendo sólo el del `Lead`.
     *
     * @return void
     */
    public function test_calificado_manda_submit_application(): void
    {
        $enviado = $this->enviar_y_obtener('calificado');
        $lead    = $enviado['lead'];
        $uuid    = $enviado['uuid'];

        $filas = $this->filas_de_solicitud((int) $lead->id);
        $this->assertCount(1, $filas, 'Queda una fila SubmitApplication del calificado.');
        $this->assertSame(LeadEventoMeta::CANAL_WEB, $filas[0]->canal);
        $this->assertSame('diag-' . $uuid, $filas[0]->event_id, 'El event_id es el que arma la página: diag-<uuid>.');
        $this->assertSame(LeadEventoMeta::ESTADO_ENVIADO, $filas[0]->estado);

        $enviadas = $this->solicitudes_enviadas();
        $this->assertCount(1, $enviadas, 'Un SubmitApplication salió a Meta.');
        $evento = $enviadas[0];
        $this->assertSame('diag-' . $uuid, $evento['event_id']);
        $this->assertSame('website', $evento['action_source']);
        $this->assertSame(self::URL_PAGINA, $evento['event_source_url'], 'La URL de la página, con sus UTM.');
        $this->assertSame(['content_name' => 'diagnostico', 'resultado' => 'calificado'], $evento['custom_data'], 'Las mismas claves que manda la landing.');

        $usuario = $evento['user_data'];
        $this->assertCount(2, $usuario['ph'], 'El teléfono, en sus dos variantes.');
        $this->assertNotEmpty($usuario['em'], 'El correo hasheado.');
        $this->assertSame([hash('sha256', 'cc-lead-' . $lead->id)], $usuario['external_id']);
        $this->assertSame(self::FBP, $usuario['fbp'], 'La cookie del navegador.');
        $this->assertSame(self::USER_AGENT, $usuario['client_user_agent'], 'El user-agent del pedido.');
        $this->assertNotEmpty($usuario['client_ip_address'], 'La IP del pedido.');

        /* Lo de siempre no cambia: el Lead sigue saliendo y la respuesta sólo lo devuelve a él. */
        $this->assertSame(
            [['nombre' => 'Lead', 'event_id' => 'cc-lead-' . $lead->id . '-web-lead']],
            $enviado['respuesta']->json('meta_eventos'),
            'meta_eventos no cambia: la página arma diag-<uuid> sola.'
        );
        $fila_lead = LeadEventoMeta::query()->where('lead_id', $lead->id)->where('evento', 'Lead')->first();
        $this->assertNotNull($fila_lead, 'El Lead sigue registrándose.');
        $this->assertSame(LeadEventoMeta::ESTADO_ENVIADO, $fila_lead->estado);
        $nombres = array_column($this->eventos_enviados_a_meta(), 'event_name');
        sort($nombres);
        $this->assertSame(['Lead', self::EVENTO], $nombres, 'A Meta salieron los dos: el Lead y la solicitud.');
    }

    /**
     * Ronda 2 (R2-3): si el diagnóstico se eliminó (borrado lógico) antes de que salga el `SubmitApplication`, el evento igual lleva el `resultado`.
     *
     * @return void
     */
    public function test_submit_application_con_diagnostico_eliminado_conserva_el_resultado(): void
    {
        $enviado = $this->enviar_y_obtener('calificado');
        $lead    = $enviado['lead'];
        $antes   = count($this->solicitudes_enviadas());

        $fila = $this->filas_de_solicitud((int) $lead->id)->first();
        $this->assertNotNull($fila);
        \App\Models\LeadCuestionario::query()->where('uuid', $enviado['uuid'])->delete();
        $fila->forceFill(['estado' => LeadEventoMeta::ESTADO_PENDIENTE])->save();

        app(MetaConversionesService::class)->enviar($fila->fresh());

        $enviadas = $this->solicitudes_enviadas();
        $this->assertCount($antes + 1, $enviadas, 'Precondición: el evento salió de nuevo.');
        $this->assertSame(['content_name' => 'diagnostico', 'resultado' => 'calificado'], end($enviadas)['custom_data']);
    }

    /**
     * CA2. Un tibio (no ensayo) queda en `nuevo`, deja una única fila `SubmitApplication` enviada con `resultado: tibio`, ninguna fila
     * `Lead` ni `Schedule`, y `meta_eventos` vacío.
     *
     * @return void
     */
    public function test_tibio_manda_submit_application_sin_lead_ni_schedule(): void
    {
        $enviado = $this->enviar_y_obtener('tibio');
        $lead    = $enviado['lead'];

        $this->assertSame('nuevo', (string) $lead->status, 'El tibio sigue en `nuevo`.');
        $this->assertSame([], $enviado['respuesta']->json('meta_eventos'), 'El tibio no devuelve eventos de etapa.');

        $filas = LeadEventoMeta::query()->where('lead_id', $lead->id)->get();
        $this->assertSame([self::EVENTO], $filas->pluck('evento')->all(), 'Una única fila, y es la solicitud: ni Lead ni Schedule.');
        $this->assertSame(LeadEventoMeta::ESTADO_ENVIADO, $filas[0]->estado);
        $this->assertSame('diag-' . $enviado['uuid'], $filas[0]->event_id);

        $enviadas = $this->solicitudes_enviadas();
        $this->assertCount(1, $enviadas, 'Sale el SubmitApplication del tibio.');
        $this->assertSame('tibio', $enviadas[0]['custom_data']['resultado']);
        $this->assertCount(1, $this->eventos_enviados_a_meta(), 'Y nada más sale a Meta.');
    }

    /**
     * CA3. Un descalificado no deja filas nuevas ni manda pedidos a Meta; un ensayo (correo en `prueba_ensayo_correos`), sea calificado o
     * tibio, no deja ninguna fila `SubmitApplication` ni manda ningún `SubmitApplication`.
     *
     * @return void
     */
    public function test_descalificado_y_ensayos_sin_submit_application(): void
    {
        /* Descalificado: ni filas ni pedidos. */
        $filas_antes   = $this->cantidad_de_filas_de_meta();
        $pedidos_antes = $this->pedidos_a_meta();
        $this->enviar_y_obtener('descalificado');
        $this->assertSame($filas_antes, $this->cantidad_de_filas_de_meta(), 'El descalificado no deja filas de Meta.');
        $this->assertSame($pedidos_antes, $this->pedidos_a_meta(), 'El descalificado no manda nada a Meta.');

        /* Ensayos: calificado y tibio, cada uno con su correo en la lista de ensayos. */
        foreach (['calificado', 'tibio'] as $resultado) {
            $correo  = $resultado . '-ensayo-diagnostico@ejemplo.test';
            AdminSetting::set(PruebaSettings::KEY_ENSAYO_CORREOS, $correo);
            $enviado = $this->enviar_y_obtener($resultado, ['email' => $correo]);
            $this->assertTrue((bool) $enviado['respuesta']->json('ensayo'), 'Precondición: el ' . $resultado . ' es un ensayo.');
            $this->assertCount(0, $this->filas_de_solicitud((int) $enviado['lead']->id), 'Un ensayo ' . $resultado . ' no deja fila SubmitApplication.');
        }
        $this->assertSame([], $this->solicitudes_enviadas(), 'Ningún SubmitApplication salió a Meta.');
    }

    /**
     * CA4. Es idempotente: volver a registrar la solicitud del mismo lead y uuid devuelve null y no suma filas; y mandar la fila que ya
     * está `enviado` no hace ningún pedido HTTP nuevo.
     *
     * @return void
     */
    public function test_registrar_y_enviar_dos_veces_no_duplica(): void
    {
        $enviado = $this->enviar_y_obtener('calificado');
        $lead    = $enviado['lead'];
        $filas   = $this->filas_de_solicitud((int) $lead->id);
        $this->assertCount(1, $filas, 'Precondición: el envío del diagnóstico dejó la fila.');

        $servicio = app(MetaConversionesService::class);
        $this->assertTrue(method_exists($servicio, 'registrar_solicitud_del_diagnostico'), 'Falta MetaConversionesService::registrar_solicitud_del_diagnostico().');

        $contexto = ['client_ip_address' => '203.0.113.9', 'client_user_agent' => self::USER_AGENT, 'fbp' => self::FBP, 'event_source_url' => self::URL_PAGINA];
        $otra     = $servicio->registrar_solicitud_del_diagnostico($lead, $enviado['uuid'], $contexto);
        $this->assertNull($otra, 'La segunda vez no devuelve fila.');
        $this->assertCount(1, $this->filas_de_solicitud((int) $lead->id), 'Y no suma filas.');

        $pedidos_antes = $this->pedidos_a_meta();
        $this->assertSame(LeadEventoMeta::ESTADO_ENVIADO, $servicio->enviar($filas[0]->fresh()), 'Mandar lo ya enviado dice «enviado».');
        $this->assertSame($pedidos_antes, $this->pedidos_a_meta(), 'Sin ningún pedido HTTP nuevo.');
    }

    /**
     * CA5. Es retomable: con el token de la web vacío al mandar el diagnóstico la fila nace `sin_configurar` y no sale nada; con la
     * configuración restaurada, el conciliador la reencola (`sin_configurar_reenviados` >= 1 y el job con el id de la fila).
     *
     * @return void
     */
    public function test_sin_configurar_lo_retoma_el_conciliador(): void
    {
        config(['services.meta_capi.web_token' => '']);
        $enviado = $this->enviar_y_obtener('tibio');
        $lead    = $enviado['lead'];

        $filas = $this->filas_de_solicitud((int) $lead->id);
        $this->assertCount(1, $filas, 'Nace la fila aunque falte la configuración.');
        $this->assertSame(LeadEventoMeta::ESTADO_SIN_CONFIGURAR, $filas[0]->estado);
        $this->assertSame([], $this->eventos_enviados_a_meta(), 'Sin configuración no sale nada.');

        config(['services.meta_capi.web_token' => 'token-web-de-prueba']);
        Queue::fake();
        $resumen = app(MetaConversionesService::class)->conciliar();

        $this->assertGreaterThanOrEqual(1, $resumen['sin_configurar_reenviados'], 'El conciliador retoma la fila.');
        $id_de_la_fila = (int) $filas[0]->id;
        Queue::assertPushed(EnviarEventoMetaJob::class, function (EnviarEventoMetaJob $job) use ($id_de_la_fila) {
            $propiedad = new \ReflectionProperty(EnviarEventoMetaJob::class, 'lead_evento_meta_id');
            $propiedad->setAccessible(true);

            return (int) $propiedad->getValue($job) === $id_de_la_fila;
        });
    }

    /**
     * CA6. No decide el canal: un lead existente de anuncio de WhatsApp (con `ctwa_clid`), sin filas y en `nuevo`, que completa un tibio
     * manda su `SubmitApplication` por la web (`enviado`) y `canal_del_lead()` sigue devolviendo `whatsapp`.
     *
     * @return void
     */
    public function test_lead_de_whatsapp_no_queda_pegado_a_la_web(): void
    {
        $cuerpo = $this->cuerpo('tibio');
        $lead   = $this->crear_lead_del_tablero('nuevo', [
            'origen'    => 'anuncio_whatsapp',
            'ctwa_clid' => 'ctwa-de-prueba-diagnostico',
            'phone'     => $this->telefono_normalizado,
        ]);
        $this->assertSame(LeadEventoMeta::CANAL_WHATSAPP, MetaConversionesService::canal_del_lead($lead), 'Precondición: el lead es de WhatsApp.');
        $this->assertSame(0, LeadEventoMeta::query()->where('lead_id', $lead->id)->count(), 'Precondición: sin filas.');

        $respuesta = $this->enviar($cuerpo);
        $respuesta->assertStatus(201);
        $this->assertSame('tibio', $respuesta->json('resultado'));

        $filas = $this->filas_de_solicitud((int) $lead->id);
        $this->assertCount(1, $filas, 'El lead existente también deja su SubmitApplication.');
        $this->assertSame(LeadEventoMeta::CANAL_WEB, $filas[0]->canal);
        $this->assertSame(LeadEventoMeta::ESTADO_ENVIADO, $filas[0]->estado, 'Sale por el píxel aunque el lead sea de WhatsApp.');
        $this->assertSame(
            LeadEventoMeta::CANAL_WHATSAPP,
            MetaConversionesService::canal_del_lead(Lead::query()->find($lead->id)),
            'La solicitud no decide el canal: sus próximas etapas siguen por WhatsApp.'
        );
    }

    /**
     * CA7. Sin `event_source_url` en el pedido, el `SubmitApplication` sale con la URL de la página del diagnóstico y `action_source=website`.
     *
     * @return void
     */
    public function test_sin_url_usa_la_del_diagnostico(): void
    {
        $this->enviar_y_obtener('calificado', ['event_source_url' => '']);

        $enviadas = $this->solicitudes_enviadas();
        $this->assertCount(1, $enviadas, 'Sale el SubmitApplication aunque el navegador no mande la URL.');
        $this->assertSame(self::URL_DEL_DIAGNOSTICO, $enviadas[0]['event_source_url'], 'Se completa con la URL del diagnóstico.');
        $this->assertSame('website', $enviadas[0]['action_source']);
    }
}
