<?php

namespace Tests\Feature\PruebaYReunion;

use App\Models\AdminSetting;
use App\Models\FollowupTemplate;
use App\Services\PruebaPlantillasService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Las bienvenidas de la prueba sin Juan (misión embudo-prueba-y-reunion-lucas, criterio CA13 del PLAN; §2.3).
 *
 * Las bienvenidas v6 y v7 terminan en «Decime y te llama Juan». Lucas sacó las llamadas de Juan: se agregan las plantillas v8 (= v6) y v9
 * (= v7), con y sin asistente (cuatro), cuyo cierre ofrece la reunión con Lucas. `bienvenida_vigente()` las prefiere en el modo PyR
 * cuando Meta las aprobó (v9 > v8 > v7 > v6 > v5 > v4); sin aprobar siguen las de hoy, y con PyR apagado nunca se eligen.
 *
 * 🔴 Los nombres de las plantillas nuevas van como literales siguiendo el patrón de las existentes (`cc_prueba_bienvenida_v8`,
 * `cc_prueba_bienvenida_asistente_v8`, `…_v9`): si la implementación los nombra distinto, el test lo marca. No se editan las v1–v7 (ya
 * existen en Meta).
 *
 * Hoy están EN ROJO: las plantillas v8/v9 no existen.
 */
class BienvenidasSinJuanTest extends TestCase
{
    use DatabaseTransactions;

    /** Las cuatro plantillas nuevas. */
    private const NUEVAS = [
        'cc_prueba_bienvenida_v8', 'cc_prueba_bienvenida_asistente_v8',
        'cc_prueba_bienvenida_v9', 'cc_prueba_bienvenida_asistente_v9',
    ];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        /* Sin cliente, la bienvenida vigente sólo depende de la versión de la bienvenida: la v2 (default) es la que habilita v5/v7/v9. */
        AdminSetting::set('prueba_bienvenida_version', 'v2');
        FollowupTemplate::query()->where('template_name', 'like', 'cc_prueba_bienvenida%')->delete();
    }

    /**
     * Registra las bienvenidas de la prueba en la tabla: las de hoy aprobadas (v4 a v7) y las nuevas (v8, v9) aprobadas o no.
     *
     * @param array<int, string> $aprobadas_nuevas Nombres de las nuevas que Meta ya aprobó.
     *
     * @return void
     */
    private function registrar_bienvenidas(array $aprobadas_nuevas): void
    {
        $de_hoy = [
            PruebaPlantillasService::BIENVENIDA_V4, PruebaPlantillasService::BIENVENIDA_CON_ASISTENTE_V4,
            PruebaPlantillasService::BIENVENIDA_V5, PruebaPlantillasService::BIENVENIDA_CON_ASISTENTE_V5,
            PruebaPlantillasService::BIENVENIDA_V6, PruebaPlantillasService::BIENVENIDA_CON_ASISTENTE_V6,
            PruebaPlantillasService::BIENVENIDA_V7, PruebaPlantillasService::BIENVENIDA_CON_ASISTENTE_V7,
        ];

        foreach ($de_hoy as $nombre) {
            $this->registrar_plantilla($nombre, true);
        }
        foreach (self::NUEVAS as $nombre) {
            $this->registrar_plantilla($nombre, in_array($nombre, $aprobadas_nuevas, true));
        }
    }

    /**
     * Una fila de `followup_templates` para una plantilla de la prueba.
     *
     * @param string $nombre
     * @param bool   $aprobada
     *
     * @return void
     */
    private function registrar_plantilla(string $nombre, bool $aprobada): void
    {
        $cuerpo = PruebaPlantillasService::cuerpo_de($nombre);

        FollowupTemplate::create([
            'template_name' => $nombre, 'estado' => PruebaPlantillasService::ESTADO, 'dia_numero' => 1,
            'body_template' => $cuerpo !== '' ? $cuerpo : 'Hola {{1}}, plantilla de prueba.', 'language_code' => 'es_AR',
            'activa' => $aprobada, 'meta_status' => $aprobada ? 'APPROVED' : 'PENDING', 'meta_category' => 'UTILITY',
            'uso' => 'Prueba gratuita: bienvenida (test).', 'solo_si_ingreso_confirmado' => false, 'no_marca_error_de_entrega' => false,
        ]);
    }

    /**
     * CA13. Las cuatro plantillas nuevas existen en el código de creación (`todas_para_crear`), ninguna nombra a Juan, todas ofrecen «una
     * reunión con Lucas» y llevan el nombre en `{{1}}`.
     *
     * @return void
     */
    public function test_v8_v9_sin_juan(): void
    {
        $todas = PruebaPlantillasService::todas_para_crear();

        foreach (self::NUEVAS as $nombre) {
            $this->assertArrayHasKey($nombre, $todas, "Falta la plantilla {$nombre} en `prueba:crear-plantillas`.");

            $cuerpo = PruebaPlantillasService::cuerpo_de($nombre);
            $this->assertNotSame('', $cuerpo, "{$nombre}: el cuerpo no puede estar vacío.");
            $this->assertStringNotContainsString('Juan', $cuerpo, "{$nombre}: no nombra a Juan.");
            $this->assertStringContainsString('reunión con Lucas', $cuerpo, "{$nombre}: ofrece la reunión con Lucas.");
            $this->assertStringContainsString('{{1}}', $cuerpo, "{$nombre}: lleva el nombre del dueño.");
        }
    }

    /**
     * CA13. En PyR `bienvenida_vigente()` prefiere v9 si Meta la aprobó, si no v8, si no la de hoy (v7), con y sin asistente.
     *
     * @return void
     */
    public function test_orden_de_eleccion_en_pyr(): void
    {
        AdminSetting::set('lead_whatsapp_prueba_y_reunion_activa', '1');
        $servicio = app(PruebaPlantillasService::class);

        /* Ninguna nueva aprobada: siguen las de hoy (v7). */
        $this->registrar_bienvenidas([]);
        $this->assertSame('cc_prueba_bienvenida_v7', $servicio->bienvenida_vigente(false), 'Sin v8/v9 aprobadas rige la v7 de hoy.');
        $this->assertSame('cc_prueba_bienvenida_asistente_v7', $servicio->bienvenida_vigente(true), 'Con asistente, la v7 con asistente.');

        /* v8 aprobada: v8. */
        FollowupTemplate::query()->whereIn('template_name', ['cc_prueba_bienvenida_v8', 'cc_prueba_bienvenida_asistente_v8'])->update(['activa' => true, 'meta_status' => 'APPROVED']);
        $this->assertSame('cc_prueba_bienvenida_v8', $servicio->bienvenida_vigente(false), 'Con la v8 aprobada, la v8.');
        $this->assertSame('cc_prueba_bienvenida_asistente_v8', $servicio->bienvenida_vigente(true), 'Con asistente, la v8 con asistente.');

        /* v9 aprobada: v9 (le gana a la v8). */
        FollowupTemplate::query()->whereIn('template_name', ['cc_prueba_bienvenida_v9', 'cc_prueba_bienvenida_asistente_v9'])->update(['activa' => true, 'meta_status' => 'APPROVED']);
        $this->assertSame('cc_prueba_bienvenida_v9', $servicio->bienvenida_vigente(false), 'Con la v9 aprobada, la v9.');
        $this->assertSame('cc_prueba_bienvenida_asistente_v9', $servicio->bienvenida_vigente(true), 'Con asistente, la v9 con asistente.');
    }

    /**
     * CA13. Con PyR apagado `bienvenida_vigente()` nunca devuelve v8 ni v9, aunque Meta las tenga aprobadas: rige la v7 (la de hoy).
     *
     * @return void
     */
    public function test_apagado_no_elige_v8_v9(): void
    {
        AdminSetting::set('lead_whatsapp_prueba_y_reunion_activa', '0');
        $this->registrar_bienvenidas(self::NUEVAS);
        $servicio = app(PruebaPlantillasService::class);

        $this->assertSame('cc_prueba_bienvenida_v7', $servicio->bienvenida_vigente(false), 'Apagado: nunca la v8 ni la v9.');
        $this->assertSame('cc_prueba_bienvenida_asistente_v7', $servicio->bienvenida_vigente(true));
    }
}
