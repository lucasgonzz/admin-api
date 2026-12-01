<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationStage;
use App\Services\ImplementationActionService;
use Illuminate\Support\Str;

/**
 * Respuestas 2 y 3 de Lucas (1/12/2026), CA23 y CA24: el flujo nuevo que arranca desde el REGISTRO de la prueba.
 *
 *  - CA23: la etapa 5 «Entrega» se ELIMINA del flujo y las etapas se bifurcan por `implementacion_contratada`. Con pago
 *    (`mitad|completa`) corren la 3, la 4, la 6 (y la 7): quedan omitidas la 1, la 2 y la 5. Sin pago (`no`) Martín guía la autocarga y
 *    queda sólo la 7. Lo decide UN marcador `data.flujo_desde_prueba.omitidas` en la etapa 1, escrito una sola vez al nacer, sólo si:
 *    hay corte (`AdminSetting implementacion_flujo_desde_prueba_desde`), la implementación nació DESPUÉS del corte, el cliente viene de
 *    la prueba (tiene `TrialInstance`) y su contratación es `no|mitad|completa` (`incluida` no se reinterpreta).
 *  - CA24: a quien viene de la prueba no se le manda el formulario: el contexto de Martín trae `form_link = null` y la acción
 *    `form_link` (por WhatsApp de Claude o por `ImplementationActionService`) da 422 `viene_de_la_prueba`. Con marcador, la entrega
 *    se da por hecha (el sistema está en manos del dueño desde el registro) y `sistema_url` viaja.
 *
 * Los controles (c, d, e, f de CA23 y el cliente sin prueba de CA24) NACEN verdes: protegen lo que no tiene que cambiar.
 */
class FlujoDesdeLaPruebaTest extends BaseDelEmpujeConContexto
{
    /** Un instante posterior al corte (2/12 a las 00:00 de Argentina). */
    const DESPUES_DEL_CORTE = '2026-12-10 09:00:00';

    /**
     * El marcador de la etapa 1 de una implementación (null si no tiene).
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<string, mixed>|null
     */
    private function marcador_de(Implementation $implementation)
    {
        $datos = $this->data_de_la_etapa_del_caso($implementation, 1);

        return isset($datos['flujo_desde_prueba']) && is_array($datos['flujo_desde_prueba']) ? $datos['flujo_desde_prueba'] : null;
    }

    /**
     * Las etapas omitidas del marcador, como enteros ordenados.
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<int, int>
     */
    private function omitidas_de(Implementation $implementation): array
    {
        $marcador = $this->marcador_de($implementation);
        $omitidas = $marcador !== null && isset($marcador['omitidas']) ? array_map('intval', (array) $marcador['omitidas']) : [];
        sort($omitidas);

        return $omitidas;
    }

    /**
     * El `status` de la etapa N de una implementación.
     *
     * @param Implementation $implementation La implementación.
     * @param int            $etapa          El número de etapa.
     *
     * @return string|null
     */
    private function status_de_la_etapa(Implementation $implementation, int $etapa)
    {
        return ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', $etapa)->value('status');
    }

    /**
     * La implementación de un cliente, fresca.
     *
     * @param Client $client El cliente.
     *
     * @return Implementation
     */
    private function implementacion_de(Client $client): Implementation
    {
        return Implementation::where('client_id', $client->id)->firstOrFail();
    }

    /**
     * CA23 (a). Con corte y un cliente que viene de la prueba y paga la mitad: nace con `omitidas = [1,2,5]` (1, 2 y 5 `skipped`, la 3
     * `in_progress`); `advance` de la 3 lleva a la 4; `advance` de la 4 salta a la **6**: la 5 nunca queda `completed` y la prueba NO se
     * reanuda por ahí (`prueba_reanudada_at` sigue null).
     *
     * @return void
     */
    public function test_con_pago_omite_1_2_y_5(): void
    {
        $this->fijar_el_corte();
        $this->clavar_el_instante(self::DESPUES_DEL_CORTE);
        [$client] = $this->cliente_que_viene_de_la_prueba('+5493415550611', 'prueba-31', 900411);

        $this->fijar_implementacion($client, 'mitad', ['gestion'])->assertStatus(200);
        $implementation = $this->implementacion_de($client);

        $this->assertSame([1, 2, 5], $this->omitidas_de($implementation), 'La implementación no nació con el marcador del flujo nuevo.');
        foreach ([1, 2, 5] as $etapa) {
            $this->assertSame('skipped', $this->status_de_la_etapa($implementation, $etapa), 'La etapa ' . $etapa . ' no quedó omitida.');
        }
        $this->assertSame('in_progress', $this->status_de_la_etapa($implementation, 3));

        $this->avanzar_la_implementacion($implementation, 3)->assertStatus(200);
        $this->assertSame(4, (int) $implementation->fresh()->current_stage);

        $this->avanzar_la_implementacion($implementation, 4)->assertStatus(200);
        $implementation = $implementation->fresh();
        $this->assertSame(6, (int) $implementation->current_stage, 'Después de la 4 tenía que seguir la 6 (la 5 se saltea).');
        $this->assertSame('skipped', $this->status_de_la_etapa($implementation, 5));
        $this->assertNull($client->fresh()->prueba_reanudada_at, 'La prueba se reanudó por la etapa 5 eliminada.');
    }

    /**
     * CA23 (b). Alta en modo acompañamiento para un cliente de prueba SIN pago (`no`): `omitidas = [1,2,3,4,5,6]`, las seis `skipped` y
     * la implementación parada en la etapa 7 (ARCA, «según corresponda»).
     *
     * @return void
     */
    public function test_acompanamiento_sin_pago(): void
    {
        $this->fijar_el_corte();
        $this->clavar_el_instante(self::DESPUES_DEL_CORTE);
        [$client] = $this->cliente_que_viene_de_la_prueba('+5493415550612', 'prueba-32', 900412);

        $this->dar_de_alta_en_acompanamiento($client)->assertStatus(201);
        $implementation = $this->implementacion_de($client);

        $this->assertSame([1, 2, 3, 4, 5, 6], $this->omitidas_de($implementation), 'El acompañamiento sin pago no nació con las seis etapas omitidas.');
        foreach ([1, 2, 3, 4, 5, 6] as $etapa) {
            $this->assertSame('skipped', $this->status_de_la_etapa($implementation, $etapa), 'La etapa ' . $etapa . ' no quedó omitida.');
        }
        $this->assertSame(7, (int) $implementation->current_stage, 'Tenía que quedar en la etapa 7.');
    }

    /**
     * CA23 (c). Ese cliente `no` con marcador paga después (`fijar mitad`): `omitidas` pasa a `[1,2,5]` y las 3, 4 y 6 vuelven a `pending`,
     * con la 3 `in_progress` como etapa actual.
     *
     * @return void
     */
    public function test_sin_pago_que_paga(): void
    {
        $this->fijar_el_corte();
        $this->clavar_el_instante(self::DESPUES_DEL_CORTE);
        [$client] = $this->cliente_que_viene_de_la_prueba('+5493415550613', 'prueba-33', 900413);
        $this->dar_de_alta_en_acompanamiento($client)->assertStatus(201);

        $this->fijar_implementacion($client, 'mitad', ['gestion'])->assertStatus(200);
        $implementation = $this->implementacion_de($client);

        $this->assertSame([1, 2, 5], $this->omitidas_de($implementation), 'Al pagar no se recalcularon las etapas omitidas.');
        $this->assertSame('in_progress', $this->status_de_la_etapa($implementation, 3));
        $this->assertSame('pending', $this->status_de_la_etapa($implementation, 4));
        $this->assertSame('pending', $this->status_de_la_etapa($implementation, 6));
        $this->assertSame(3, (int) $implementation->current_stage);
    }

    /**
     * CA23 (d, control). Un cliente `incluida` (no se reinterpreta) o sin `TrialInstance` NO recibe marcador, aunque haya corte.
     *
     * @return void
     */
    public function test_incluida_o_sin_prueba_sin_marcador(): void
    {
        $this->fijar_el_corte();
        $this->clavar_el_instante(self::DESPUES_DEL_CORTE);

        /* Viene de la prueba pero es `incluida`: el alta en acompañamiento no le pone marcador. */
        [$incluida] = $this->cliente_que_viene_de_la_prueba('+5493415550614', 'prueba-34', 900414);
        Client::query()->whereKey($incluida->id)->update(['implementacion_contratada' => 'incluida']);
        $this->dar_de_alta_en_acompanamiento($incluida->fresh())->assertStatus(201);
        $this->assertNull($this->marcador_de($this->implementacion_de($incluida)), 'Un cliente incluida recibió el marcador.');

        /* Paga pero NO viene de la prueba (sin instancia). */
        [$sin_instancia] = $this->prueba_con_lead('+5493415550615');
        $this->fijar_implementacion($sin_instancia, 'mitad', ['gestion'])->assertStatus(200);
        $this->assertNull($this->marcador_de($this->implementacion_de($sin_instancia)), 'Un cliente sin prueba recibió el marcador.');
    }

    /**
     * CA23 (e, control). Una implementación creada ANTES del corte no tiene marcador y su `advance` va 4 → 5 como hoy.
     *
     * @return void
     */
    public function test_anterior_al_corte_igual_que_hoy(): void
    {
        $this->fijar_el_corte();
        [$client] = $this->cliente_que_viene_de_la_prueba('+5493415550616', 'prueba-36', 900416);

        /* Nace el 1/12 (antes del corte del 2/12). */
        $this->fijar_implementacion($client, 'mitad', ['gestion'])->assertStatus(200);
        $implementation = $this->implementacion_de($client);
        $this->assertNull($this->marcador_de($implementation));

        $this->clavar_el_instante(self::DESPUES_DEL_CORTE);
        $this->avanzar_la_implementacion($implementation, 3)->assertStatus(200);
        $this->avanzar_la_implementacion($implementation, 4)->assertStatus(200);

        $implementation = $implementation->fresh();
        $this->assertSame(5, (int) $implementation->current_stage, 'Una implementación anterior al corte tiene que pasar por la etapa 5.');
        $this->assertSame('in_progress', $this->status_de_la_etapa($implementation, 5));
    }

    /**
     * CA23 (f, control). Con el corte vacío, ninguna implementación recibe marcador.
     *
     * @return void
     */
    public function test_corte_vacio_apagado(): void
    {
        $this->fijar_el_corte('');
        $this->clavar_el_instante(self::DESPUES_DEL_CORTE);
        [$client] = $this->cliente_que_viene_de_la_prueba('+5493415550617', 'prueba-37', 900417);

        $this->fijar_implementacion($client, 'mitad', ['gestion'])->assertStatus(200);

        $this->assertNull($this->marcador_de($this->implementacion_de($client)), 'Con el corte vacío se escribió el marcador.');
    }

    /**
     * CA24 (a). A quien viene de la prueba no se le manda el formulario: el contexto de Martín trae `form_link = null` (y el control —un
     * cliente SIN prueba— lo sigue trayendo); `POST claude/implementations/{id}/whatsapp {accion: form_link}` da 422 `viene_de_la_prueba`
     * sin ningún envío; y la acción `form_link` de `ImplementationActionService` da el mismo error.
     *
     * @return void
     */
    public function test_sin_form_link_si_viene_de_la_prueba(): void
    {
        /* Sin la URL base del formulario el accesor `form_link` es null para todos. */
        \App\Models\AdminSetting::set('implementation_form_url', 'https://admin.ejemplo.test/configuracion');
        \App\Models\AdminSetting::flush_memo();

        /* El control: sin prueba, el contexto sigue trayendo el link. */
        [$sin_prueba] = $this->prueba_con_lead('+5493415550621');
        $this->implementacion_sintetica($sin_prueba, 3, 'manual');
        $control = $this->contexto_de_soporte($sin_prueba)->assertOk()->json('ticket.implementation.sistema.form_link');
        $this->assertNotEmpty($control, 'El control (sin prueba) no trae el form_link: el path del contexto es otro.');

        /* El que viene de la prueba. */
        [$client] = $this->cliente_que_viene_de_la_prueba('+5493415550622', 'prueba-41', 900421);
        $implementation = $this->implementacion_sintetica($client, 3, 'manual');
        /* Soporte de Codex prendido: así el único motivo para rechazar el form_link es que viene de la prueba. */
        $this->preparar_el_soporte_del_seguimiento($this->lucas);

        $respuesta = $this->postJson('/api/claude/implementations/' . $implementation->id . '/whatsapp', [
            'accion' => 'form_link', 'texto' => 'Completá este formulario: https://formulario.test/x', 'dry_run' => false,
            'operation_id' => (string) Str::uuid(), 'confirm_client_name' => (string) $client->name,
        ], $this->headers_de_claude());
        $respuesta->assertStatus(422);
        $this->assertCodigoDeError($respuesta, 'viene_de_la_prueba');
        $this->assertCount(0, $this->espia->textos, 'Salió un texto con el form_link.');
        $this->assertCount(0, $this->espia->plantillas, 'Salió una plantilla con el form_link.');

        $resultado = app(ImplementationActionService::class)->execute($implementation->fresh(), 'form_link');
        $this->assertFalse((bool) ($resultado['ok'] ?? true), 'La acción form_link del servicio salió para quien viene de la prueba.');
        $this->assertStringContainsString('viene_de_la_prueba', (string) json_encode($resultado, JSON_UNESCAPED_UNICODE));

        /* El contexto de Martín (se arma al final: abre un ticket con un entrante del dueño, que frenaría el envío de arriba). */
        $contexto = $this->contexto_de_soporte($client)->assertOk();
        $this->assertNull($contexto->json('ticket.implementation.sistema.form_link'), 'A quien viene de la prueba se le sigue entregando el form_link.');
    }

    /**
     * CA24 (b). Con marcador (flujo nuevo), `entrega_hecha` es true y `sistema_url` viaja en el contexto de Martín desde el principio:
     * el sistema ya está en manos del dueño.
     *
     * @return void
     */
    public function test_entrega_hecha_con_marcador(): void
    {
        $this->fijar_el_corte();
        $this->clavar_el_instante(self::DESPUES_DEL_CORTE);
        [$client] = $this->cliente_que_viene_de_la_prueba('+5493415550623', 'prueba-42', 900422);
        $this->fijar_implementacion($client, 'mitad', ['gestion'])->assertStatus(200);

        $sistema = $this->contexto_de_soporte($client)->assertOk()->json('ticket.implementation.sistema');

        $this->assertNotNull($sistema, 'El contexto no trae el bloque del sistema.');
        $this->assertTrue((bool) ($sistema['entrega_hecha'] ?? false), 'Con el flujo nuevo la entrega tiene que darse por hecha.');
        $this->assertNotEmpty($sistema['sistema_url'] ?? null, 'Con el flujo nuevo Martín tiene que ver la URL del sistema.');
    }
}
