<?php

namespace Tests\Feature\TextosDelEmbudo;

use App\Models\AdminSetting;
use App\Models\FollowupTemplate;
use App\Models\TrialInstance;
use App\Services\Prueba\PruebaSettings;
use App\Services\PruebaPlantillasService;
use Illuminate\Support\Str;
use Tests\Feature\PruebaGratuita\BaseDeLaPrueba;

/**
 * Ronda 2 de retirar-implementacion-gratis: ninguna prueba recibe una plantilla que prometa cargar «sin costo» ni «subí tu Excel vos
 * mismo». La implementación sólo se contrata (la hacemos nosotros, pago único).
 *
 *  - Las bienvenidas v1, v2 y v3 ya no son elegibles ({@see PruebaPlantillasService::BIENVENIDAS_RETIRADAS}): si Meta no aprobó ninguna
 *    limpia, el envío queda en cola y se avisa en el log.
 *  - Hay versiones nuevas limpias (v6, v7 y `cc_prueba_paso_importo_v3`) que reemplazan a las v4/v5/importo_v2 cuando Meta las aprueba.
 */
class BienvenidasLimpiasSinCargaGratisTest extends BaseDeLaPrueba
{
    /** Lo que ninguna plantilla elegible puede decir. */
    const PROHIBIDO = '/sin costo|te cargamos|carguemos|vos mismo|por tu cuenta|tu Excel|gratis/iu';

    /**
     * Registra una plantilla como aprobada o pendiente, con el texto de acá.
     *
     * @param string $nombre
     * @param bool   $aprobada
     *
     * @return void
     */
    private function registrar(string $nombre, bool $aprobada): void
    {
        FollowupTemplate::query()->where('template_name', $nombre)->delete();
        FollowupTemplate::create([
            'template_name' => $nombre, 'estado' => PruebaPlantillasService::ESTADO, 'dia_numero' => 1,
            'body_template' => PruebaPlantillasService::cuerpo_de($nombre) !== '' ? PruebaPlantillasService::cuerpo_de($nombre) : 'Hola {{1}}', 'language_code' => 'es_AR',
            'activa' => $aprobada, 'meta_status' => $aprobada ? 'APPROVED' : 'PENDING', 'meta_category' => 'UTILITY', 'uso' => 'test',
            'solo_si_ingreso_confirmado' => false, 'no_marca_error_de_entrega' => false,
        ]);
    }

    /**
     * Un cliente en prueba con dirección del sistema (así las versiones con dirección se pueden armar).
     *
     * @param bool $con_lead true = devuelve [cliente, lead].
     *
     * @return \App\Models\Client|array
     */
    private function cliente_con_url(bool $con_lead = false)
    {
        AdminSetting::set(PruebaSettings::KEY_NOVEDADES_ALCANCE, 'todos');
        $client = $this->cliente_en_prueba();
        $client->email = 'alta@test.local';
        $client->save();
        $lead = $this->lead_en_prueba($client);
        TrialInstance::create([
            'nombre' => 'prueba-' . Str::random(8), 'estado' => TrialInstance::ESTADO_ASIGNADA,
            'erp_vps_path' => '/home/prueba/erp', 'ecommerce_vps_path' => '/home/prueba/tienda',
            'client_id' => (int) $client->id, 'lead_id' => (int) $lead->id, 'user_id' => (int) $client->user_id,
            'alias_slug' => 'ferreteria-limpia',
        ]);

        return $con_lead ? [$client->fresh(), $lead] : $client->fresh();
    }

    /**
     * Con las v1, v2 y v3 aprobadas y ninguna limpia, `bienvenida_vigente` no devuelve ninguna de las retiradas.
     *
     * @return void
     */
    public function test_las_bienvenidas_que_prometen_gratis_nunca_son_elegibles(): void
    {
        $client = $this->cliente_con_url();
        $plantillas = app(PruebaPlantillasService::class);
        foreach (PruebaPlantillasService::BIENVENIDAS_RETIRADAS as $nombre) {
            $this->registrar($nombre, true);
        }

        foreach ([false, true] as $con_asistente) {
            foreach ([$client, null] as $cliente) {
                $elegida = $plantillas->bienvenida_vigente($con_asistente, $cliente);
                $this->assertNotContains($elegida, PruebaPlantillasService::BIENVENIDAS_RETIRADAS);
                $this->assertSame(0, preg_match(self::PROHIBIDO, PruebaPlantillasService::cuerpo_de($elegida)), $elegida . ' promete gratis.');
            }
        }

        /* Alcance apagado y setting en v1 (los caminos que antes caían a la v1): tampoco. */
        AdminSetting::set(PruebaSettings::KEY_BIENVENIDA_VERSION, 'v1');
        $this->assertNotContains($plantillas->bienvenida_vigente(false, $client), PruebaPlantillasService::BIENVENIDAS_RETIRADAS);
        $this->assertNotContains($plantillas->bienvenida_vigente(true, $client), PruebaPlantillasService::BIENVENIDAS_RETIRADAS);
    }

    /**
     * Sin ninguna limpia aprobada no sale nada por WhatsApp: el envío queda en cola con la limpia pendiente.
     *
     * @return void
     */
    public function test_sin_ninguna_limpia_aprobada_no_se_manda_plantilla_y_queda_en_cola(): void
    {
        $espia = $this->espiar_sender();
        $this->crear_config_whatsapp();
        $this->admin();
        [$client, $lead] = $this->cliente_con_url(true);
        foreach (PruebaPlantillasService::BIENVENIDAS_RETIRADAS as $nombre) {
            $this->registrar($nombre, true);
        }
        $this->fakear_http(['*/admin-sync/prueba/estado' => \Illuminate\Support\Facades\Http::response([], 404)]);

        $resultado = app(\App\Services\PruebaWhatsappService::class)->enviar_bienvenida($lead, $client);

        $this->assertSame('en_cola', $resultado['estado']);
        $this->assertCount(0, $espia->plantillas, 'No se manda ninguna plantilla que prometa gratis.');
        $this->assertCount(0, $espia->textos);
    }

    /**
     * El orden entre las limpias: v7 > v6 > v5 > v4 (las v5/v7 sólo con dirección del sistema), y las nuevas reemplazan a las anteriores
     * recién cuando Meta las aprueba.
     *
     * @return void
     */
    public function test_las_nuevas_reemplazan_a_las_v4_y_v5_cuando_meta_las_aprueba(): void
    {
        $client = $this->cliente_con_url();
        $plantillas = app(PruebaPlantillasService::class);
        $todas = ['cc_prueba_bienvenida_v4', 'cc_prueba_bienvenida_v5', 'cc_prueba_bienvenida_v6', 'cc_prueba_bienvenida_v7'];

        /* Hasta que Meta aprueba las nuevas, siguen la v5 y la v4 (no se corta el embudo). */
        foreach ($todas as $nombre) {
            $this->registrar($nombre, in_array($nombre, ['cc_prueba_bienvenida_v4', 'cc_prueba_bienvenida_v5'], true));
        }
        $this->assertSame('cc_prueba_bienvenida_v5', $plantillas->bienvenida_vigente(false, $client));

        /* Aprobada la v6: reemplaza a la v5 (es más nueva). */
        $this->registrar('cc_prueba_bienvenida_v6', true);
        $this->assertSame('cc_prueba_bienvenida_v6', $plantillas->bienvenida_vigente(false, $client));

        $this->registrar('cc_prueba_bienvenida_v7', true);
        $this->assertSame('cc_prueba_bienvenida_v7', $plantillas->bienvenida_vigente(false, $client));

        /* Sin dirección disponible (setting en v1), la v7 no corresponde: va la v6. */
        AdminSetting::set(PruebaSettings::KEY_BIENVENIDA_VERSION, 'v1');
        $this->assertSame('cc_prueba_bienvenida_v6', $plantillas->bienvenida_vigente(false, $client));
    }

    /**
     * El paso `importo`: hasta que Meta aprueba la v3 sigue la v2; aprobada la v3, va la v3. Nunca la vieja.
     *
     * @return void
     */
    public function test_el_paso_importo_prefiere_la_v3_aprobada_y_sigue_con_la_v2_mientras_tanto(): void
    {
        $plantillas = app(PruebaPlantillasService::class);
        $this->registrar('cc_prueba_paso_importo_v2', true);
        $this->registrar('cc_prueba_paso_importo_v3', false);

        $this->assertSame('cc_prueba_paso_importo_v2', $plantillas->plantilla_del_paso_vigente('importo'));

        $this->registrar('cc_prueba_paso_importo_v3', true);
        $this->assertSame('cc_prueba_paso_importo_v3', $plantillas->plantilla_del_paso_vigente('importo'));
        $this->assertNotSame('cc_prueba_paso_importo', $plantillas->plantilla_del_paso_vigente('importo'));
    }

    /**
     * Los textos nuevos: la implementación la hacemos nosotros, pago único; nada de gratis ni auto-carga; con sus variables y reglas de Meta.
     *
     * @return void
     */
    public function test_los_textos_limpios_ofrecen_solo_la_implementacion(): void
    {
        $this->assertSame(
            ['cc_prueba_bienvenida_v6', 'cc_prueba_bienvenida_asistente_v6', 'cc_prueba_bienvenida_v7', 'cc_prueba_bienvenida_asistente_v7', 'cc_prueba_paso_importo_v3'],
            array_keys(PruebaPlantillasService::PLANTILLAS_LIMPIAS)
        );

        foreach (PruebaPlantillasService::PLANTILLAS_LIMPIAS as $nombre => $definicion) {
            $cuerpo = $definicion['body'];
            $this->assertSame(0, preg_match(self::PROHIBIDO, $cuerpo), $nombre . ' no puede prometer carga gratis ni auto-carga.');
            $this->assertStringContainsString('servicio de implementación, con pago único: lo hacemos nosotros', $cuerpo, $nombre);
            $this->assertStringContainsString('{{1}}', $cuerpo, $nombre);
            $this->assertStringStartsNotWith('{{', $cuerpo, $nombre);
            $this->assertStringEndsNotWith('}}', $cuerpo, $nombre);
            $this->assertLessThanOrEqual(1024, mb_strlen($cuerpo), $nombre);
            $this->assertSame($cuerpo, PruebaPlantillasService::cuerpo_de($nombre), 'Las crea prueba:crear-plantillas.');
        }

        $this->assertStringNotContainsString('{{2}}', PruebaPlantillasService::cuerpo_de('cc_prueba_bienvenida_v6'));
        $this->assertStringContainsString('{{2}}', PruebaPlantillasService::cuerpo_de('cc_prueba_bienvenida_asistente_v6'));
        $this->assertStringContainsString('{{2}}', PruebaPlantillasService::cuerpo_de('cc_prueba_bienvenida_v7'));
        $this->assertStringContainsString('{{3}}', PruebaPlantillasService::cuerpo_de('cc_prueba_bienvenida_asistente_v7'));

        /* Registradas con los demás nombres, y reconocidas como bienvenidas para el historial. */
        foreach (['cc_prueba_bienvenida_v6', 'cc_prueba_bienvenida_asistente_v6', 'cc_prueba_bienvenida_v7', 'cc_prueba_bienvenida_asistente_v7'] as $nombre) {
            $this->assertContains($nombre, PruebaPlantillasService::BIENVENIDAS);
        }
        $this->assertArrayHasKey('cc_prueba_paso_importo_v3', PruebaPlantillasService::todas_para_crear());
    }
}
