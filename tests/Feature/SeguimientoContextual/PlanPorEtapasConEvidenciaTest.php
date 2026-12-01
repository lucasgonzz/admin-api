<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Implementation;
use App\Models\ImplementationStage;

/**
 * Alcance 6 de la misión `seguimiento-implementacion-contextual` (CA9, CA10 y CA11): el plan por etapas. Las siete etapas
 * de siempre más los hitos `prueba`, `validacion`, `migracion_definitiva` y `aceptacion`, y NUNCA una etapa entregada sin
 * evidencia.
 *
 * Contrato que fijan estos tests (el PLAN §2.5 lo describe sin nombrar las claves de cada ítem):
 *  - `GET claude/implementations/{id}/plan` → `{plan_contextual: {activo}, items: [...]}` con 11 ítems; cada ítem lleva
 *    `clave` (`etapa_1` … `etapa_7` o el nombre del hito), `estado` y `declarable_entregado`.
 *  - `POST claude/implementations/{id}/plan {activar, dry_run}` y `POST claude/implementations/{id}/hitos {hito, estado,
 *    evidencia?, motivo?, dry_run}`; los errores traen el código en el cuerpo (`motivo`/`error`).
 *  - Los hitos `prueba`, `validacion` y `migracion_definitiva` viven en `data.hitos.<clave>` de la etapa 4; `aceptacion`, en la 5.
 *  - Con el plan activo, `advance` sin `evidencia` es 422 `sin_evidencia`; cerrar la etapa 4 sin `migracion_definitiva`
 *    resuelto y la 5 sin `aceptacion` es 422 `hito_pendiente`. Sin el plan, `advance` es el de hoy.
 *
 * Hoy fallan: no existen las rutas del plan ni de los hitos (404) y `advance` no acepta `evidencia`.
 */
class PlanPorEtapasConEvidenciaTest extends BaseDelSeguimientoContextual
{
    /** El orden fijo del plan, por clave de ítem. */
    const ORDEN_DEL_PLAN = [
        'etapa_1', 'etapa_2', 'etapa_3', 'prueba', 'validacion', 'migracion_definitiva', 'etapa_4', 'aceptacion', 'etapa_5', 'etapa_6', 'etapa_7',
    ];

    /**
     * GET del plan.
     *
     * @param Implementation $implementation La implementación.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function leer_el_plan(Implementation $implementation)
    {
        return $this->getJson('/api/claude/implementations/' . $implementation->id . '/plan', $this->headers());
    }

    /**
     * Los ítems del plan indexados por su clave.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta La respuesta del GET.
     *
     * @return array<string, array<string, mixed>>
     */
    private function items_por_clave($respuesta): array
    {
        $items = [];
        foreach ((array) $respuesta->json('items') as $item) {
            $items[$item['clave']] = $item;
        }

        return $items;
    }

    /**
     * POST de un hito.
     *
     * @param Implementation       $implementation La implementación.
     * @param array<string, mixed> $cuerpo         El cuerpo (el `dry_run` por defecto lo decide el endpoint).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function marcar_hito(Implementation $implementation, array $cuerpo)
    {
        return $this->postJson('/api/claude/implementations/' . $implementation->id . '/hitos', $cuerpo, $this->headers());
    }

    /**
     * CA9. El plan de una implementación en acompañamiento, en la etapa 3: 11 ítems en el orden fijo; la etapa 1, completada
     * a mano sin evidencia, es `completada_sin_evidencia` (no declarable); la 2, `omitida` (no declarable); la 3, `en_curso`;
     * el resto y los hitos, `pendiente`; y el plan contextual todavía inactivo.
     *
     * @return void
     */
    public function test_plan_de_once_items_en_acompanamiento(): void
    {
        $client         = $this->crear_cliente('Dany Plan');
        $implementation = $this->implementacion_sintetica($client, 3, 'acompanamiento');

        $respuesta = $this->leer_el_plan($implementation)->assertStatus(200);

        $this->assertFalse((bool) $respuesta->json('plan_contextual.activo'));
        $this->assertSame(self::ORDEN_DEL_PLAN, array_column($respuesta->json('items'), 'clave'));

        $items = $this->items_por_clave($respuesta);
        $this->assertSame('completada_sin_evidencia', $items['etapa_1']['estado']);
        $this->assertFalse((bool) $items['etapa_1']['declarable_entregado']);
        $this->assertSame('omitida', $items['etapa_2']['estado']);
        $this->assertFalse((bool) $items['etapa_2']['declarable_entregado']);
        $this->assertSame('en_curso', $items['etapa_3']['estado']);
        foreach (['etapa_4', 'etapa_5', 'etapa_6', 'etapa_7', 'prueba', 'validacion', 'migracion_definitiva', 'aceptacion'] as $clave) {
            $this->assertSame('pendiente', $items[$clave]['estado'], 'El ítem ' . $clave . ' no está pendiente.');
        }
    }

    /**
     * CA10. Los hitos exigen evidencia ENTREGADA: el simulacro (default) no escribe nada; `cumplido` sin evidencia es 422
     * `sin_evidencia`; con un mensaje que WhatsApp devolvió `fallido`, 422 `evidencia_no_entregada`; con un mensaje
     * `entregado`, queda `cumplido` en la etapa 4; `no_aplica` pide motivo; un hito desconocido y un parámetro de más son 422.
     *
     * @return void
     */
    public function test_hitos_exigen_evidencia_entregada(): void
    {
        $client         = $this->crear_cliente('Dany Hitos');
        $implementation = $this->implementacion_sintetica($client, 3, 'acompanamiento');
        $entregado      = $this->mensaje_del_equipo_en_soporte($client, now()->subHour(), 'entregado', 'Probá entrar con tu usuario y decime si ves los artículos.');
        $fallido        = $this->mensaje_del_equipo_en_soporte($client, now()->subHours(2), 'fallido', 'Este no le llegó.');
        $con_evidencia  = ['tipo' => 'mensaje_entregado', 'ref' => (string) $entregado->id];

        /* El simulacro, aun con todo en orden, no escribe nada. */
        $antes = $this->data_de_la_etapa_del_caso($implementation, 4);
        $this->marcar_hito($implementation, ['hito' => 'prueba', 'estado' => 'cumplido', 'evidencia' => $con_evidencia])->assertStatus(200);
        $this->assertSame($antes, $this->data_de_la_etapa_del_caso($implementation, 4), 'El simulacro escribió en la etapa.');

        /* Sin evidencia. */
        $sin = $this->marcar_hito($implementation, ['hito' => 'prueba', 'estado' => 'cumplido', 'dry_run' => false]);
        $sin->assertStatus(422);
        $this->assertCodigoDeError($sin, 'sin_evidencia');

        /* Con un mensaje que no llegó. */
        $no_llego = $this->marcar_hito($implementation, [
            'hito' => 'prueba', 'estado' => 'cumplido', 'dry_run' => false, 'evidencia' => ['tipo' => 'mensaje_entregado', 'ref' => (string) $fallido->id],
        ]);
        $no_llego->assertStatus(422);
        $this->assertCodigoDeError($no_llego, 'evidencia_no_entregada');
        $this->assertArrayNotHasKey('hitos', $this->data_de_la_etapa_del_caso($implementation, 4));

        /* Con un mensaje entregado. */
        $this->marcar_hito($implementation, ['hito' => 'prueba', 'estado' => 'cumplido', 'dry_run' => false, 'evidencia' => $con_evidencia])->assertStatus(200);
        $this->assertSame('cumplido', $this->data_de_la_etapa_del_caso($implementation, 4)['hitos']['prueba']['estado']);

        /* `no_aplica` pide motivo. */
        $sin_motivo = $this->marcar_hito($implementation, ['hito' => 'validacion', 'estado' => 'no_aplica', 'dry_run' => false]);
        $sin_motivo->assertStatus(422);
        $this->assertCodigoDeError($sin_motivo, 'sin_motivo');
        $this->marcar_hito($implementation, ['hito' => 'validacion', 'estado' => 'no_aplica', 'motivo' => 'El cliente ya validó por su cuenta.', 'dry_run' => false])->assertStatus(200);

        /* Hito desconocido y parámetro de más. */
        $desconocido = $this->marcar_hito($implementation, ['hito' => 'pago', 'estado' => 'cumplido', 'dry_run' => false, 'evidencia' => $con_evidencia]);
        $desconocido->assertStatus(422);
        $this->assertCodigoDeError($desconocido, 'hito_desconocido');
        $this->marcar_hito($implementation, ['hito' => 'prueba', 'estado' => 'cumplido', 'dry_run' => false, 'evidencia' => $con_evidencia, 'campo_inventado' => 1])->assertStatus(422);
    }

    /**
     * CA11. Con el plan activo una etapa no se cierra sin evidencia (422 `sin_evidencia`, la etapa sigue en curso); con
     * evidencia avanza, la guarda en `data.evidencia` y el plan la declara entregable. La etapa 4 no cierra sin
     * `migracion_definitiva` resuelta, ni la 5 sin `aceptacion` (422 `hito_pendiente`).
     *
     * @return void
     */
    public function test_avance_con_plan_exige_evidencia_y_hitos(): void
    {
        $client         = $this->crear_cliente('Dany Avance');
        $implementation = $this->implementacion_sintetica($client, 3, 'acompanamiento');
        $this->activar_el_plan($implementation)->assertStatus(200);
        $this->assertTrue((bool) $this->leer_el_plan($implementation)->json('plan_contextual.activo'));
        $evidencia = ['tipo' => 'confirmacion_lucas', 'ref' => 'Lucas confirmó por WhatsApp el 1/12 que los archivos están cargados.'];

        /* Etapa 3 sin evidencia. */
        $sin = $this->avanzar_la_implementacion($implementation, 3);
        $sin->assertStatus(422);
        $this->assertCodigoDeError($sin, 'sin_evidencia');
        $this->assertSame(3, (int) $implementation->refresh()->current_stage);
        $this->assertSame('in_progress', ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', 3)->value('status'));

        /* Etapa 3 con evidencia. */
        $this->avanzar_la_implementacion($implementation, 3, ['evidencia' => $evidencia])->assertStatus(200);
        $this->assertSame(4, (int) $implementation->refresh()->current_stage);
        $this->assertSame('confirmacion_lucas', $this->data_de_la_etapa_del_caso($implementation, 3)['evidencia']['tipo']);
        $this->assertTrue((bool) $this->items_por_clave($this->leer_el_plan($implementation))['etapa_3']['declarable_entregado']);

        /* Etapa 4: con evidencia pero con la migración definitiva sin resolver. */
        $pendiente = $this->avanzar_la_implementacion($implementation, 4, ['evidencia' => $evidencia]);
        $pendiente->assertStatus(422);
        $this->assertCodigoDeError($pendiente, 'hito_pendiente');
        $this->assertCodigoDeError($pendiente, 'migracion_definitiva');
        $this->assertSame(4, (int) $implementation->refresh()->current_stage);

        $this->marcar_hito($implementation, ['hito' => 'migracion_definitiva', 'estado' => 'no_aplica', 'motivo' => 'Es un sistema vivo: no hay migración.', 'dry_run' => false])->assertStatus(200);
        $this->avanzar_la_implementacion($implementation, 4, ['evidencia' => $evidencia])->assertStatus(200);
        $this->assertSame(5, (int) $implementation->refresh()->current_stage);

        /* Etapa 5: sin la aceptación. */
        $sin_aceptacion = $this->avanzar_la_implementacion($implementation, 5, ['evidencia' => $evidencia]);
        $sin_aceptacion->assertStatus(422);
        $this->assertCodigoDeError($sin_aceptacion, 'hito_pendiente');
        $this->assertCodigoDeError($sin_aceptacion, 'aceptacion');
        $this->assertSame(5, (int) $implementation->refresh()->current_stage);
    }

    /**
     * CA11 (sin plan). Sin el plan activo `advance` es el de hoy: avanza sin evidencia; y si viene `evidencia` se guarda sin
     * exigirla (el único cambio visible fuera del plan).
     *
     * @return void
     */
    public function test_avance_sin_plan_sigue_igual(): void
    {
        $client         = $this->crear_cliente('Dany Sin Plan');
        $implementation = $this->implementacion_sintetica($client, 3, 'acompanamiento');

        $this->avanzar_la_implementacion($implementation, 3)->assertStatus(200);
        $this->assertSame(4, (int) $implementation->refresh()->current_stage);

        $evidencia = ['tipo' => 'confirmacion_lucas', 'ref' => 'Lucas lo confirmó.'];
        $this->avanzar_la_implementacion($implementation, 4, ['evidencia' => $evidencia])->assertStatus(200);
        $this->assertSame(5, (int) $implementation->refresh()->current_stage);
        $this->assertSame('confirmacion_lucas', $this->data_de_la_etapa_del_caso($implementation, 4)['evidencia']['tipo'], 'La evidencia que vino no se guardó.');
    }
}
