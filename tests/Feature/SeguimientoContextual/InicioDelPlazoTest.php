<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Jobs\ArmarPruebaJob;
use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationStage;
use App\Models\Lead;
use App\Models\SupportMessage;
use App\Models\TrialInstance;
use Carbon\Carbon;

/**
 * Respuesta 4 de Lucas (1/12/2026, decisión comercial APROBADA), CA25 y CA27: cuándo empiezan los 7 días de la prueba (y la llamada de
 * cierre) en el flujo nuevo. Todo derivado de EVENTOS, no de dichos: sin evidencia no se da por empezado el plazo.
 *
 *  - CA25 (con implementación contratada `mitad|completa`): empiezan cuando los datos están CARGADOS Y VALIDADOS. Cargados =
 *    `clients.implementacion_articulos_ok_at` («Artículos importados OK») o `import_status` de la etapa 4 con una categoría `success`.
 *    Validados = hito `validacion` cumplido con evidencia `confirmacion_del_dueno` cuyo `ref` es un mensaje ENTRANTE real del dueño
 *    posterior a la carga. Con las dos, se reanuda la prueba con el MISMO mecanismo de hoy (7 días desde ese momento, C3 al ERP, lead
 *    `prueba_activa`, tarjeta «Para cerrar» con la llamada de cierre a +5 días 10:00), una sola vez. La etapa 6 NO es disparador.
 *  - CA27 (sin implementación `no`): empiezan desde que el sistema está DISPONIBLE (`trial_instances.lista_at`): al terminar el armado,
 *    `trial_ends_at = lista_at + días` si eso lo alarga (nunca acorta); el acompañamiento sin pago no pausa la prueba.
 *
 * Contrato que fijan los tests: `GET claude/implementations/{id}/plan` trae `plazo = {criterio, cargados: {ok, fuente, at}|null,
 * validados: {ok, ref, at}|null, listo_para_empezar, iniciado_at, motivo?}`; `POST claude/implementations/{id}/hitos` con
 * `{hito:'validacion', estado:'cumplido', evidencia:{tipo:'confirmacion_del_dueno', ref:'<support_messages.id>'}, dry_run:false}`.
 *
 * Los controles (e y g de CA25 y los de CA27 que protegen lo existente) NACEN verdes y están marcados.
 */
class InicioDelPlazoTest extends BaseDelEmpujeConContexto
{
    /** Instante de la carga en los casos de CA25. */
    const LA_CARGA = '2026-12-10 09:00:00';

    /** Instante en que el dueño valida. */
    const LA_VALIDACION = '2026-12-10 09:30:00';

    /**
     * Un cliente NUEVO (creado después del corte) que viene de la prueba y pagó la mitad: prueba pausada, implementación con
     * marcador, lead `en_implementacion` y tarjeta «En implementación». El reloj queda en `LA_CARGA`.
     *
     * @return array{0: Client, 1: Lead, 2: Implementation}
     */
    private function cliente_nuevo_con_pago(): array
    {
        $this->fijar_el_corte();
        $this->clavar_el_instante(self::LA_CARGA);
        [$client, $lead] = $this->cliente_que_viene_de_la_prueba('+5493415550631', 'prueba-51', 900431);
        $this->fijar_implementacion($client, 'mitad', ['gestion'])->assertStatus(200);
        $this->assertNotNull($client->fresh()->prueba_pausada_at, 'El fixture no dejó la prueba pausada.');

        return [$client->fresh(), $lead->fresh(), Implementation::where('client_id', $client->id)->firstOrFail()];
    }

    /**
     * Marca «Artículos importados OK» desde el panel.
     *
     * @param Client $client El cliente.
     *
     * @return void
     */
    private function marcar_los_articulos_importados(Client $client): void
    {
        $this->loguear_a($this->lucas);
        $this->postJson('/api/admin/client/' . $client->id . '/implementacion/articulos-importados')->assertStatus(200);
    }

    /**
     * POST del hito `validacion` con evidencia.
     *
     * @param Implementation       $implementation La implementación.
     * @param array<string, mixed> $evidencia      La evidencia.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function validar_los_datos(Implementation $implementation, array $evidencia)
    {
        return $this->postJson('/api/claude/implementations/' . $implementation->id . '/hitos', [
            'hito' => 'validacion', 'estado' => 'cumplido', 'evidencia' => $evidencia, 'dry_run' => false,
        ], $this->headers_de_claude());
    }

    /**
     * La evidencia «el dueño lo confirmó» que apunta a un mensaje.
     *
     * @param SupportMessage $mensaje El mensaje.
     *
     * @return array<string, string>
     */
    private function evidencia_del_dueno(SupportMessage $mensaje): array
    {
        return ['tipo' => 'confirmacion_del_dueno', 'ref' => (string) $mensaje->id];
    }

    /**
     * El bloque `plazo` del plan.
     *
     * @param Implementation $implementation La implementación.
     *
     * @return array<string, mixed>|null
     */
    private function plazo_de(Implementation $implementation)
    {
        return $this->getJson('/api/claude/implementations/' . $implementation->id . '/plan', $this->headers_de_claude())->assertStatus(200)->json('plazo');
    }

    /**
     * Afirma que la prueba SIGUE pausada y sin reanudar, y que no salió ningún pedido C3 más.
     *
     * @param Client $client      El cliente.
     * @param int    $c3_antes    Cuántos pedidos C3 había.
     * @param string $contexto    Etiqueta para el mensaje.
     *
     * @return void
     */
    private function assertSigueSinEmpezar(Client $client, int $c3_antes, string $contexto): void
    {
        $client = $client->fresh();
        $this->assertNotNull($client->prueba_pausada_at, 'Se despausó la prueba ' . $contexto . '.');
        $this->assertNull($client->prueba_reanudada_at, 'Se reanudó la prueba ' . $contexto . '.');
        $this->assertCount($c3_antes, $this->pedidos_c3(), 'Salió un pedido C3 de vencimiento ' . $contexto . '.');
    }

    /**
     * CA25 (a). Sólo «Artículos importados OK»: la prueba sigue pausada; el plan dice `cargados.ok = true`, `validados = null` y
     * `listo_para_empezar = false`.
     *
     * @return void
     */
    public function test_solo_cargados_no_empieza(): void
    {
        [$client, , $implementation] = $this->cliente_nuevo_con_pago();
        $c3 = count($this->pedidos_c3());

        $this->marcar_los_articulos_importados($client);

        $this->assertSigueSinEmpezar($client, $c3, 'con sólo la carga');
        $plazo = $this->plazo_de($implementation);
        $this->assertTrue((bool) ($plazo['cargados']['ok'] ?? false), 'El plazo no registra los datos como cargados.');
        $this->assertNull($plazo['validados'] ?? null);
        $this->assertFalse((bool) ($plazo['listo_para_empezar'] ?? true));
    }

    /**
     * CA25 (b). Cargados (09:00) y validados (el dueño confirma a las 09:30): el plazo empieza ahí. Con el mismo mecanismo de hoy:
     * `trial_ends_at = 17/12 09:30`, 7 días, `prueba_reanudada_at` = ahora, lead `prueba_activa`, tarjeta «Para cerrar» con la
     * próxima acción el 15/12 a las 10:00, `plazo.iniciado_at` guardado y UN pedido C3 más.
     *
     * @return void
     */
    public function test_cargados_y_validados_empieza(): void
    {
        [$client, $lead, $implementation] = $this->cliente_nuevo_con_pago();
        $this->marcar_los_articulos_importados($client);
        $c3 = count($this->pedidos_c3());

        $this->clavar_el_instante(self::LA_VALIDACION);
        $mensaje = $this->entrante_del_dueno($client, now());
        $this->validar_los_datos($implementation, $this->evidencia_del_dueno($mensaje))->assertStatus(200);

        $client = $client->fresh();
        $this->assertSame('2026-12-17 09:30:00', $this->fecha($client->trial_ends_at), 'La prueba no empezó a correr 7 días desde la validación.');
        $this->assertSame(7, (int) $client->trial_days);
        $this->assertSame('2026-12-10 09:30:00', $client->prueba_reanudada_at->format('Y-m-d H:i:s'));
        $this->assertSame('prueba_activa', (string) $lead->fresh()->status);

        $tarjeta = $this->tarjeta_del_lead($lead->fresh());
        $this->assertSame('en_seguimiento', $this->clave_de_la_columna($tarjeta), 'La tarjeta tiene que ir a «Para cerrar».');
        $this->assertSame('2026-12-15 10:00:00', $this->proxima_accion_de($tarjeta), 'La llamada de cierre va a los 5 días a las 10:00.');

        $this->assertNotEmpty($this->plazo_de($implementation)['iniciado_at'] ?? null, 'El plazo no guardó cuándo empezó.');
        $this->assertCount($c3 + 1, $this->pedidos_c3(), 'Tenía que salir exactamente un pedido C3 de vencimiento.');
    }

    /**
     * CA25 (c). Idempotente: repetir la validación o «Artículos importados OK» no cambia nada ni manda otro C3.
     *
     * @return void
     */
    public function test_idempotente(): void
    {
        [$client, , $implementation] = $this->cliente_nuevo_con_pago();
        $this->marcar_los_articulos_importados($client);
        $this->clavar_el_instante(self::LA_VALIDACION);
        $mensaje = $this->entrante_del_dueno($client, now());
        $this->validar_los_datos($implementation, $this->evidencia_del_dueno($mensaje))->assertStatus(200);

        $despues = $client->fresh();
        $c3      = count($this->pedidos_c3());
        $this->assertNotNull($despues->prueba_reanudada_at, 'No empezó el plazo: no se puede probar la idempotencia.');

        $this->clavar_el_instante('2026-12-10 11:00:00');
        $this->validar_los_datos($implementation, $this->evidencia_del_dueno($mensaje))->assertStatus(200);
        $this->marcar_los_articulos_importados($client);

        $this->assertSame($this->fecha($despues->trial_ends_at), $this->fecha($client->fresh()->trial_ends_at), 'Se movió el vencimiento al repetir.');
        $this->assertSame($despues->prueba_reanudada_at->format('Y-m-d H:i:s'), $client->fresh()->prueba_reanudada_at->format('Y-m-d H:i:s'));
        $this->assertCount($c3, $this->pedidos_c3(), 'Salió otro C3 al repetir.');
    }

    /**
     * Las tres validaciones que NO valen para el plazo.
     *
     * @return array<string, array<int, string>>
     */
    public function validaciones_que_no_valen(): array
    {
        return [
            'mensaje del dueño ANTERIOR a la carga' => ['anterior'],
            'saliente del equipo'                    => ['saliente'],
            'confirmación de Lucas'                  => ['lucas'],
        ];
    }

    /**
     * CA25 (d). Con los datos cargados, una validación con un mensaje del dueño ANTERIOR a la carga no reanuda (el hito puede quedar
     * cumplido, pero `plazo.listo_para_empezar = false` con motivo `validacion_sin_mensaje_del_dueno`); con un saliente del equipo es
     * 422 `evidencia_no_es_del_dueno`; con `confirmacion_lucas` no reanuda.
     *
     * @param string $caso `anterior`, `saliente` o `lucas`.
     *
     * @dataProvider validaciones_que_no_valen
     *
     * @return void
     */
    public function test_validacion_invalida(string $caso): void
    {
        [$client, , $implementation] = $this->cliente_nuevo_con_pago();
        $this->marcar_los_articulos_importados($client);
        $c3 = count($this->pedidos_c3());
        $this->clavar_el_instante(self::LA_VALIDACION);

        if ($caso === 'anterior') {
            $mensaje   = $this->entrante_del_dueno($client, Carbon::parse('2026-12-10 08:30:00', self::$ZONA_DEL_CASO));
            $respuesta = $this->validar_los_datos($implementation, $this->evidencia_del_dueno($mensaje));
            $respuesta->assertStatus(200);
            $this->assertSigueSinEmpezar($client, $c3, 'con un mensaje anterior a la carga');
            $plazo = $this->plazo_de($implementation);
            $this->assertFalse((bool) ($plazo['listo_para_empezar'] ?? true));
            $this->assertStringContainsString('validacion_sin_mensaje_del_dueno', (string) json_encode($plazo, JSON_UNESCAPED_UNICODE));

            return;
        }

        if ($caso === 'saliente') {
            $saliente  = $this->mensaje_del_equipo_en_soporte($client, now(), 'entregado', 'Revisá los precios y avisame.');
            $respuesta = $this->validar_los_datos($implementation, $this->evidencia_del_dueno($saliente));
            $respuesta->assertStatus(422);
            $this->assertCodigoDeError($respuesta, 'evidencia_no_es_del_dueno');
            $this->assertSigueSinEmpezar($client, $c3, 'con un saliente como evidencia');

            return;
        }

        $this->validar_los_datos($implementation, ['tipo' => 'confirmacion_lucas', 'ref' => 'Lucas dice que el dueño ya revisó los precios.'])->assertStatus(200);
        $this->assertSigueSinEmpezar($client, $c3, 'con la confirmación de Lucas');
        $this->assertFalse((bool) ($this->plazo_de($implementation)['listo_para_empezar'] ?? true));
    }

    /**
     * CA25 (e, control). Sólo validación, sin carga: no reanuda.
     *
     * @return void
     */
    public function test_solo_validados_no_empieza(): void
    {
        [$client, , $implementation] = $this->cliente_nuevo_con_pago();
        $c3 = count($this->pedidos_c3());
        $this->clavar_el_instante(self::LA_VALIDACION);
        $mensaje = $this->entrante_del_dueno($client, now());

        $this->validar_los_datos($implementation, $this->evidencia_del_dueno($mensaje))->assertStatus(200);

        $this->assertSigueSinEmpezar($client, $c3, 'con sólo la validación');
        $this->assertFalse((bool) ($this->plazo_de($implementation)['listo_para_empezar'] ?? true));
    }

    /**
     * CA25 (f). La carga por la importación de la IA (`import_status` de la etapa 4 con una categoría en `success`) más la validación
     * también reanuda.
     *
     * @return void
     */
    public function test_carga_por_import_status(): void
    {
        [$client, , $implementation] = $this->cliente_nuevo_con_pago();

        $etapa       = ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', 4)->firstOrFail();
        $datos       = is_array($etapa->data) ? $etapa->data : [];
        $datos['import_status'] = ['articulos' => ['status' => 'success']];
        $etapa->data = $datos;
        $etapa->save();

        $this->clavar_el_instante(self::LA_VALIDACION);
        $mensaje = $this->entrante_del_dueno($client, now());
        $this->validar_los_datos($implementation, $this->evidencia_del_dueno($mensaje))->assertStatus(200);

        $client = $client->fresh();
        $this->assertNotNull($client->prueba_reanudada_at, 'La carga por import_status más la validación no reanudó la prueba.');
        $this->assertSame('2026-12-17 09:30:00', $this->fecha($client->trial_ends_at));
    }

    /**
     * CA25 (g, control). Cerrar la etapa 6 NO es disparador: con datos sin validar, `advance` de la 6 no reanuda ni toca el vencimiento.
     *
     * @return void
     */
    public function test_etapa_6_no_dispara(): void
    {
        [$client, , $implementation] = $this->cliente_nuevo_con_pago();
        $vencia = $this->fecha($client->fresh()->trial_ends_at);
        $c3     = count($this->pedidos_c3());

        foreach ([1, 2, 3, 4, 5] as $numero) {
            ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', $numero)
                ->update(['status' => in_array($numero, [1, 2, 5], true) ? 'skipped' : 'completed']);
        }
        ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', 6)->update(['status' => 'in_progress']);
        $implementation->current_stage = 6;
        $implementation->save();

        $this->avanzar_la_implementacion($implementation, 6)->assertStatus(200);

        $this->assertSigueSinEmpezar($client, $c3, 'al cerrar la etapa 6');
        $this->assertSame($vencia, $this->fecha($client->fresh()->trial_ends_at), 'Se movió el vencimiento al cerrar la etapa 6.');
    }

    /**
     * Arma un cliente de prueba `no`, con su instancia SIN `lista_at` y su vencimiento puesto, en el instante pedido.
     *
     * @param string $alta     Cuándo se da el alta (instante de Argentina).
     * @param string $vence    Cuándo vence la prueba (instante de Argentina).
     * @param int    $dias     Días de la prueba.
     * @param string $telefono Teléfono ficticio.
     * @param int    $user     `user_id` en la instancia (único).
     *
     * @return array{0: Client, 1: Lead, 2: TrialInstance}
     */
    private function prueba_sin_pago_recien_dada_de_alta(string $alta, string $vence, int $dias, string $telefono, int $user): array
    {
        $this->clavar_el_instante($alta);
        [$client, $lead, $instancia] = $this->cliente_que_viene_de_la_prueba($telefono, 'prueba-' . $user, $user);

        TrialInstance::query()->whereKey($instancia->id)->update(['lista_at' => null, 'etapa' => 'dns', 'progreso' => 50]);
        Client::query()->whereKey($client->id)->update(['trial_days' => $dias, 'trial_ends_at' => Carbon::parse($vence, self::$ZONA_DEL_CASO)]);

        return [$client->fresh(), $lead->fresh(), $instancia->fresh()];
    }

    /**
     * Corre `ArmarPruebaJob::terminar()` (privado) sobre la instancia, a la hora que marca el reloj.
     *
     * @param TrialInstance $instancia La instancia.
     * @param Lead          $lead      El lead.
     * @param Client        $client    El cliente.
     *
     * @return void
     */
    private function terminar_el_armado(TrialInstance $instancia, Lead $lead, Client $client): void
    {
        $this->plantillas_de_la_prueba(true);
        $metodo = new \ReflectionMethod(ArmarPruebaJob::class, 'terminar');
        $metodo->setAccessible(true);
        $metodo->invoke(new ArmarPruebaJob($instancia->id), $instancia->fresh(), $lead->fresh(), $client->fresh());
    }

    /**
     * CA27 (a). Prueba nueva `no`: se dio de alta el 2/12 a las 10:00 (vence el 9/12 a las 10:00) y el sistema queda disponible a las
     * 10:40: `trial_ends_at` pasa a `9/12 10:40` (siete días desde que estuvo disponible), con UN pedido C3; terminar otra vez (a las 11:30)
     * no cambia nada.
     *
     * @return void
     */
    public function test_sistema_disponible_sin_pago(): void
    {
        $this->fijar_el_corte();
        [$client, $lead, $instancia] = $this->prueba_sin_pago_recien_dada_de_alta('2026-12-02 10:00:00', '2026-12-09 10:00:00', 7, '+5493415550641', 900441);

        $this->clavar_el_instante('2026-12-02 10:40:00');
        $this->terminar_el_armado($instancia, $lead, $client);

        $this->assertSame('2026-12-09 10:40:00', $this->fecha($client->fresh()->trial_ends_at), 'Los 7 días no empezaron cuando el sistema estuvo disponible.');
        $this->assertCount(1, $this->pedidos_c3(), 'Tenía que salir exactamente un pedido C3 de vencimiento.');

        $this->clavar_el_instante('2026-12-02 11:30:00');
        $this->terminar_el_armado($instancia, $lead, $client);

        $this->assertSame('2026-12-09 10:40:00', $this->fecha($client->fresh()->trial_ends_at), 'Terminar dos veces movió el vencimiento.');
        $this->assertCount(1, $this->pedidos_c3(), 'Salió otro C3 al terminar por segunda vez.');
    }

    /**
     * CA27 (b). Nunca acorta: si `lista_at + 7` es anterior al `trial_ends_at` actual, no se toca ni se manda C3.
     *
     * @return void
     */
    public function test_no_acorta(): void
    {
        $this->fijar_el_corte();
        [$client, $lead, $instancia] = $this->prueba_sin_pago_recien_dada_de_alta('2026-12-02 10:00:00', '2026-12-20 10:00:00', 7, '+5493415550642', 900442);

        $this->clavar_el_instante('2026-12-02 10:40:00');
        $this->terminar_el_armado($instancia, $lead, $client);

        $this->assertSame('2026-12-20 10:00:00', $this->fecha($client->fresh()->trial_ends_at), 'Se acortó el vencimiento.');
        $this->assertCount(0, $this->pedidos_c3());
    }

    /**
     * CA27 (c, control). Un cliente creado ANTES del corte no cambia: `terminar()` es el de hoy.
     *
     * @return void
     */
    public function test_anterior_al_corte_no_cambia(): void
    {
        $this->fijar_el_corte();
        [$client, $lead, $instancia] = $this->prueba_sin_pago_recien_dada_de_alta('2026-12-01 10:00:00', '2026-12-08 10:00:00', 7, '+5493415550643', 900443);

        $this->clavar_el_instante('2026-12-02 10:40:00');
        $this->terminar_el_armado($instancia, $lead, $client);

        $this->assertSame('2026-12-08 10:00:00', $this->fecha($client->fresh()->trial_ends_at), 'Se tocó el vencimiento de un cliente anterior al corte.');
        $this->assertCount(0, $this->pedidos_c3());
    }

    /**
     * CA27 (d, control). Iniciar el acompañamiento para un cliente `no` NO pausa la prueba ni mueve su vencimiento: corre desde que el
     * sistema estuvo disponible.
     *
     * @return void
     */
    public function test_acompanamiento_sin_pago_no_pausa(): void
    {
        $this->fijar_el_corte();
        [$client] = $this->prueba_sin_pago_recien_dada_de_alta('2026-12-02 10:00:00', '2026-12-09 10:00:00', 7, '+5493415550644', 900444);
        $vencia = $this->fecha($client->trial_ends_at);

        $this->dar_de_alta_en_acompanamiento($client)->assertStatus(201);

        $client = $client->fresh();
        $this->assertNull($client->prueba_pausada_at, 'El acompañamiento sin pago pausó la prueba.');
        $this->assertSame($vencia, $this->fecha($client->trial_ends_at), 'El acompañamiento sin pago movió el vencimiento.');
    }
}
