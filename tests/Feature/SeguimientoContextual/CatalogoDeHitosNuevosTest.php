<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadDemoHito;
use App\Models\TrialInstance;
use App\Services\Prueba\PruebaHitosService;
use App\Services\PruebaDelClienteService;
use App\Services\PruebaPlantillasService;
use App\Services\PruebaWhatsappService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\PruebaGratuita\BaseDeLaPrueba;

/**
 * Respuestas 2 y 3 de Lucas (1/12/2026), CA29: el catálogo de hitos del ADMIN conoce el séptimo hito, `prueba.agente_trabajo`
 * («Hizo trabajar a su agente»), y los títulos nuevos de `agente` y `pago_cc`. Es la punta admin del contrato con empresa-api
 * (CA30–CA33): el admin queda listo para leer `agente_trabajo`, `canal` y `estado_real` ANTES de que ninguna instancia los mande.
 *
 * Contrato que fijan los tests (el PLAN §2.15 lo da en prosa):
 *  - `PruebaHitosService::CATALOGO['prueba.agente_trabajo'] = ['agente_tra', 'Hizo trabajar a su agente']` (el `clip_id` es el mismo que el canal
 *    ya le daba al tipo desconocido: un evento anterior al deploy cae en el mismo hito);
 *  - `PruebaDelClienteService::HITOS` (13) y `HITOS_NUEVOS` lo tienen, `RECORRIDO` lo pone justo después de `agente`;
 *  - constante `HITOS_SIN_PASO = ['agente_trabajo']` (sin plantilla ni correo: el empujón nunca lo pide) y
 *    `VERSION_MINIMA_POR_HITO = ['articulo_actualizado' => '4.3.52', 'venta_cc' => '4.3.52', 'agente_trabajo' => null]`;
 *  - `hitos()` trae `estado_real` (`{articulos: int}`) cuando C3 lo informa.
 */
class CatalogoDeHitosNuevosTest extends BaseDeLaPrueba
{
    /**
     * Un negocio en prueba con su lead, sin red real.
     *
     * @return array{0: Client, 1: Lead}
     */
    private function negocio(): array
    {
        Mail::fake();
        $client = $this->cliente_en_prueba();

        return [$client, $this->lead_en_prueba($client)];
    }

    /**
     * El cuerpo de C3 de una instancia que informa todos los hitos del catálogo MENOS `agente_trabajo` (una instancia vieja).
     *
     * @param array<int, string>        $hechos El resto de los hitos hechos.
     * @param array<string, mixed>|null $extra  Claves de más a nivel raíz (`estado_real`).
     *
     * @return array<string, mixed>
     */
    private function c3_sin_agente_trabajo(array $hechos = ['ingreso'], ?array $extra = null): array
    {
        $cuerpo = $this->estado_de_la_instancia($hechos);
        unset($cuerpo['hitos']['agente_trabajo']);

        return $extra !== null ? array_merge($cuerpo, $extra) : $cuerpo;
    }

    /**
     * CA29 (a). El catálogo y los títulos: `agente_trabajo` en `CATALOGO` con su `clip_id`, los títulos nuevos de `agente` y `pago_cc`
     * (también en `HITOS`), 13 hitos, y el recorrido con `agente_trabajo` justo después de `agente`.
     *
     * @return void
     */
    public function test_catalogo_y_titulos(): void
    {
        $this->assertArrayHasKey('prueba.agente_trabajo', PruebaHitosService::CATALOGO, 'El catálogo no conoce prueba.agente_trabajo.');
        $this->assertSame(['agente_tra', 'Hizo trabajar a su agente'], PruebaHitosService::CATALOGO['prueba.agente_trabajo']);
        $this->assertSame('Consultó a su agente personal', PruebaHitosService::CATALOGO['prueba.agente'][1]);
        $this->assertSame('Cobró a un cliente en cuenta corriente', PruebaHitosService::CATALOGO['prueba.pago_cc'][1]);

        $this->assertCount(13, PruebaDelClienteService::HITOS);
        $this->assertArrayHasKey('agente_trabajo', PruebaDelClienteService::HITOS);
        $this->assertSame('Hizo trabajar a su agente', PruebaDelClienteService::HITOS['agente_trabajo']);
        $this->assertSame('Consultó a su agente personal', PruebaDelClienteService::HITOS['agente']);
        $this->assertSame('Cobró a un cliente en cuenta corriente', PruebaDelClienteService::HITOS['pago_cc']);
        $this->assertContains('agente_trabajo', PruebaDelClienteService::HITOS_NUEVOS);

        $recorrido = PruebaDelClienteService::RECORRIDO;
        $this->assertContains('agente_trabajo', $recorrido);
        $this->assertSame(array_search('agente', $recorrido, true) + 1, array_search('agente_trabajo', $recorrido, true), 'agente_trabajo tiene que ir justo después de agente en el recorrido.');
    }

    /**
     * CA29 (b). `POST api/demo-eventos` con `prueba.agente_trabajo` crea UN hito `clip_id = 'agente_tra'` con el título nuevo; repetirlo
     * deja uno solo.
     *
     * @return void
     */
    public function test_evento_agente_trabajo_un_solo_hito(): void
    {
        [, $lead] = $this->negocio();

        $this->evento($lead, 'prueba.agente_trabajo', ['fuente' => 'accion', 'id' => 91, 'tipo' => 'compra', 'canal' => 'sistema'])->assertStatus(200);
        $this->evento($lead, 'prueba.agente_trabajo', ['fuente' => 'escaneo', 'id' => 92, 'canal' => 'whatsapp'])->assertStatus(200);

        $hitos = LeadDemoHito::query()->where('lead_id', $lead->id)->where('tipo', PruebaHitosService::TIPO_HITO)->where('clip_id', 'agente_tra')->get();
        $this->assertCount(1, $hitos, 'El hito agente_trabajo no quedó una sola vez.');
        $this->assertSame('Hizo trabajar a su agente', (string) $hitos[0]->titulo);
    }

    /**
     * CA29 (c). Sin soporte y versión mínima: con C3 que NO informa la clave, `agente_trabajo` figura en `sin_soporte` (no se pide ni se
     * muestra pendiente); sin C3 y con la versión 4.3.60, `VERSION_MINIMA_POR_HITO` lo deja sin soporte mientras no haya llegado el
     * evento, y con soporte cuando ya llegó; `articulo_actualizado` y `venta_cc` (mínima 4.3.52) sí tienen soporte con 4.3.60.
     *
     * @return void
     */
    public function test_sin_soporte_y_version_minima(): void
    {
        $this->assertTrue(defined(PruebaDelClienteService::class . '::VERSION_MINIMA_POR_HITO'), 'Falta PruebaDelClienteService::VERSION_MINIMA_POR_HITO.');
        $this->assertSame(
            ['articulo_actualizado' => '4.3.52', 'venta_cc' => '4.3.52', 'agente_trabajo' => null],
            constant(PruebaDelClienteService::class . '::VERSION_MINIMA_POR_HITO')
        );

        [$client, $lead] = $this->negocio();
        $servicio = app(PruebaDelClienteService::class);

        /* Con la instancia consultable: no informa la clave, queda sin soporte. */
        $this->fakear_http(['*/admin-sync/prueba/estado' => Http::response($this->c3_sin_agente_trabajo(), 200)]);
        $this->assertContains('agente_trabajo', $servicio->hitos($client, $lead, true, true)['sin_soporte'], 'Con C3 sin la clave, agente_trabajo tiene que figurar sin soporte.');

        /* Sin C3 (404) y la versión 4.3.60. */
        TrialInstance::create([
            'nombre' => 'prueba-81', 'estado' => TrialInstance::ESTADO_ASIGNADA, 'client_id' => $client->id, 'user_id' => 900481,
            'erp_vps_path' => 'prueba-81', 'ecommerce_vps_path' => 'tienda-prueba-81', 'version' => '4.3.60', 'ecommerce_version' => '1.9.99', 'etapa' => 'lista', 'progreso' => 100,
        ]);
        $this->fakear_http(['*/admin-sync/prueba/estado' => Http::response([], 404)]);

        $sin_soporte = $servicio->hitos($client->fresh(), $lead, true, true)['sin_soporte'];
        $this->assertContains('agente_trabajo', $sin_soporte, 'Sin release que lo informe y sin el evento, agente_trabajo no tiene soporte.');
        $this->assertNotContains('articulo_actualizado', $sin_soporte, 'Con 4.3.60 articulo_actualizado sí tiene soporte.');
        $this->assertNotContains('venta_cc', $sin_soporte, 'Con 4.3.60 venta_cc sí tiene soporte.');

        /* Ya llegó el evento: con soporte. */
        $this->evento($lead, 'prueba.agente_trabajo', ['fuente' => 'accion', 'id' => 93, 'canal' => 'sistema'])->assertStatus(200);
        $this->assertNotContains('agente_trabajo', $servicio->hitos($client->fresh(), $lead->fresh(), true, true)['sin_soporte'], 'Con el evento ya llegado, agente_trabajo tiene soporte.');
    }

    /**
     * CA29 (d). El empujón nunca elige `agente_trabajo` (`HITOS_SIN_PASO`), aunque sea el único que falta: ni dentro ni fuera del alcance
     * de las novedades devuelve ese paso (queda `sin_hito_faltante`: no hay plantilla ni correo para él).
     *
     * @return void
     */
    public function test_el_empuje_no_pide_agente_trabajo(): void
    {
        $this->assertTrue(defined(PruebaDelClienteService::class . '::HITOS_SIN_PASO'), 'Falta PruebaDelClienteService::HITOS_SIN_PASO.');
        $this->assertSame(['agente_trabajo'], constant(PruebaDelClienteService::class . '::HITOS_SIN_PASO'));

        $this->crear_config_whatsapp();
        $this->plantillas_de_la_prueba(true);
        [$client] = $this->negocio();

        $mapa = [];
        foreach (array_keys(PruebaDelClienteService::HITOS) as $tipo) {
            $mapa[$tipo] = $tipo === 'agente_trabajo' ? null : '2026-12-01T10:00:00-03:00';
        }

        foreach (['ensayo', 'todos'] as $alcance) {
            \App\Models\AdminSetting::set(\App\Services\Prueba\PruebaSettings::KEY_NOVEDADES_ALCANCE, $alcance);
            \App\Models\AdminSetting::flush_memo();

            $eleccion = app(PruebaWhatsappService::class)->elegir_paso($client->fresh(), ['hitos' => $mapa, 'sin_soporte' => []]);

            $this->assertNull($eleccion['paso'], 'Con alcance ' . $alcance . ' el empujón eligió el paso ' . $eleccion['paso'] . '.');
            $this->assertSame('sin_hito_faltante', $eleccion['estado'], 'Con alcance ' . $alcance . ' el estado es ' . $eleccion['estado'] . '.');
        }
    }

    /**
     * CA29 (e). Cuando C3 trae `estado_real`, `hitos()` lo parsea (`estado_real.articulos`); cuando no, queda ausente (null).
     *
     * @return void
     */
    public function test_estado_real_se_parsea(): void
    {
        [$client, $lead] = $this->negocio();
        $servicio = app(PruebaDelClienteService::class);

        $this->fakear_http(['*/admin-sync/prueba/estado' => Http::response($this->c3_sin_agente_trabajo(['ingreso'], ['estado_real' => ['articulos' => 7]]), 200)]);
        $con = $servicio->hitos($client, $lead, true, true);
        $this->assertArrayHasKey('estado_real', $con, 'hitos() no parsea estado_real.');
        $this->assertSame(7, (int) ($con['estado_real']['articulos'] ?? -1));

        $this->fakear_http(['*/admin-sync/prueba/estado' => Http::response($this->c3_sin_agente_trabajo(), 200)]);
        $sin = $servicio->hitos($client, $lead, true, true);
        $this->assertArrayHasKey('estado_real', $sin, 'hitos() tiene que traer la clave estado_real aunque la instancia no la informe.');
        $this->assertNull($sin['estado_real']);
    }
}
