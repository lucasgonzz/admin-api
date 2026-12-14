<?php

namespace Tests\Feature\ClaudeImplementaciones;

use App\Models\AgentImplementation;
use App\Models\AgentImplementationStage;

class EntregaPersonalDeAgentesTest extends BaseDeImplementaciones
{
    const RUTA = '/api/claude/agent-implementations';

    private function entrega(): array
    {
        return [
            'version_ok' => true,
            'extension_ok' => true,
            'numero_personal_solicitado' => true,
            'numero_personal_cargado' => true,
            'asistente_whatsapp_activo' => true,
            'agente_personal_probado' => true,
            'app_link_enviado' => true,
            'acceso_sistema_verificado' => true,
            'onboarding_completado' => true,
            'pdf_agentes_enviado' => true,
            'pdf_agentes_url' => 'https://admin.ejemplo.test/api/guias/agentes-ia-primeros-pasos.pdf',
        ];
    }

    private function alta(array $extra = []): int
    {
        $client = $this->crear_cliente('Agentes nuevos');
        $response = $this->postJson(self::RUTA, array_merge(['client_id' => $client->id, 'camino' => 'propio'], $extra), $this->headers());
        $response->assertStatus(201);
        return (int) $response->json('model.id');
    }

    public function test_full_por_defecto_tiene_tres_instancias_y_no_avanza_sin_entrega(): void
    {
        $id = $this->alta();
        $this->getJson(self::RUTA . '/' . $id, $this->headers())
            ->assertJsonPath('model.paquete', 'whatsapp')
            ->assertJsonPath('model.flujo_version', 2)
            ->assertJsonPath('model.entrega_personal.requerida', true)
            ->assertJsonPath('model.entrega_personal.completa', false)
            ->assertJsonCount(3, 'model.entrega_personal.instancias');

        foreach ([2, 3, 4, 5, 6, 7, 8] as $etapa) {
            $this->postJson(self::RUTA . '/' . $id . '/stages/' . $etapa, ['status' => 'in_progress'], $this->headers())
                ->assertStatus(422)->assertJsonPath('motivo', 'avance_no_permitido');
        }
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'skipped'], $this->headers())->assertStatus(422);
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'completed'], $this->headers())->assertStatus(422);
        $this->patchJson(self::RUTA . '/' . $id, ['status' => 'completed'], $this->headers())->assertStatus(422);
        $this->assertSame('pending', AgentImplementationStage::where('agent_implementation_id', $id)->where('stage_number', 2)->value('status'));
    }

    public function test_full_avanza_tras_entregar_y_solo_cierra_con_todas_sus_etapas(): void
    {
        $id = $this->alta(['paquete' => 'whatsapp']);
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'completed', 'data' => $this->entrega()], $this->headers())
            ->assertStatus(200)->assertJsonPath('model.entrega_personal.completa', true)->assertJsonPath('model.current_stage', 2);
        $this->postJson(self::RUTA . '/' . $id . '/stages/2', ['status' => 'in_progress'], $this->headers())->assertStatus(200);
        $this->patchJson(self::RUTA . '/' . $id, ['status' => 'completed'], $this->headers())->assertStatus(422);
        foreach (range(2, 8) as $etapa) {
            $this->postJson(self::RUTA . '/' . $id . '/stages/' . $etapa, ['status' => 'completed'], $this->headers())->assertStatus(200);
        }
        $this->patchJson(self::RUTA . '/' . $id, ['status' => 'completed'], $this->headers())
            ->assertStatus(200)->assertJsonPath('model.status', 'completed');
    }

    public function test_lite_se_abre_sin_camino_y_cierra_sin_kapso_ni_meta(): void
    {
        $client = $this->crear_cliente('Agentes Lite');
        $response = $this->postJson(self::RUTA, ['client_id' => $client->id, 'paquete' => 'personal'], $this->headers());
        $response->assertStatus(201)->assertJsonPath('model.camino', null)->assertJsonPath('model.paquete', 'personal');
        $id = (int) $response->json('model.id');
        foreach (array_slice($response->json('model.etapas'), 1) as $etapa) {
            $this->assertSame('skipped', $etapa['estado']);
            $this->assertSame('paquete_personal', $etapa['data']['motivo']);
        }
        $this->postJson(self::RUTA . '/' . $id . '/stages/3', ['status' => 'in_progress'], $this->headers())->assertStatus(422);
        $this->patchJson(self::RUTA . '/' . $id, ['status' => 'completed'], $this->headers())->assertStatus(422);
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'completed', 'data' => $this->entrega()], $this->headers())
            ->assertStatus(200)->assertJsonPath('model.current_stage', 1);
        $this->patchJson(self::RUTA . '/' . $id, ['status' => 'completed'], $this->headers())
            ->assertStatus(200)->assertJsonPath('model.status', 'completed')->assertJsonPath('model.phone_number_id', null);
        $this->assertSame($client->phone, $client->fresh()->phone, 'La implementación no cambia el número del negocio.');
    }

    public function test_full_arranca_sin_elegir_meta_y_pide_camino_solo_despues_de_la_entrega(): void
    {
        $client = $this->crear_cliente('Full sin camino');
        $response = $this->postJson(self::RUTA, ['client_id' => $client->id], $this->headers());
        $response->assertStatus(201)->assertJsonPath('model.paquete', 'whatsapp')->assertJsonPath('model.camino', null);
        $id = (int) $response->json('model.id');
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'completed', 'data' => $this->entrega()], $this->headers())->assertStatus(200);
        $this->postJson(self::RUTA . '/' . $id . '/stages/2', ['status' => 'in_progress'], $this->headers())->assertStatus(422);
        $this->patchJson(self::RUTA . '/' . $id, ['camino' => 'propio'], $this->headers())->assertStatus(200);
        $this->postJson(self::RUTA . '/' . $id . '/stages/2', ['status' => 'in_progress'], $this->headers())->assertStatus(200);
    }

    public function test_un_link_enviado_o_un_valor_con_truthiness_no_acreditan_entrega(): void
    {
        $id = $this->alta();
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'in_progress', 'data' => ['app_link_enviado' => true]], $this->headers())
            ->assertStatus(200)->assertJsonPath('model.entrega_personal.completa', false);
        $data = $this->entrega();
        $data['onboarding_completado'] = 'true';
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'completed', 'data' => $data], $this->headers())->assertStatus(422);
        $guardado = AgentImplementationStage::where('agent_implementation_id', $id)->where('stage_number', 1)->first()->data;
        $this->assertTrue($guardado['app_link_enviado']);
        $this->assertArrayNotHasKey('onboarding_completado', $guardado, 'El rechazo no escribe una entrega que no ocurrió.');
    }

    /** Lee el data guardado de la etapa 1 de una implementación (para comprobar que un rechazo no escribe). */
    private function data_etapa_uno(int $id): ?array
    {
        return AgentImplementationStage::where('agent_implementation_id', $id)->where('stage_number', 1)->first()->data;
    }

    /** URL de guía válida (HTTPS, path terminado en .pdf) para los casos del PDF. */
    private function url_pdf(): string
    {
        return 'https://admin.ejemplo.test/api/guias/agentes-ia-primeros-pasos.pdf';
    }

    public function test_pdf_sin_url_https_pdf_valida_se_rechaza_y_no_escribe_aun_sin_entrega(): void
    {
        $id = $this->alta();
        // Estado previo conocido de la etapa 1: sólo un hito de WhatsApp.
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'in_progress', 'data' => ['version_ok' => true]], $this->headers())->assertStatus(200);
        $antes = $this->data_etapa_uno($id);

        // PDF sin ninguna URL: sigue siendo 422 (ahora por falta de URL, ya no por falta de entrega).
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'in_progress', 'data' => ['pdf_agentes_enviado' => true]], $this->headers())->assertStatus(422);
        $this->assertSame($antes, $this->data_etapa_uno($id));

        $invalidas = [
            null,
            '',
            'no es una url',
            'http://admin.ejemplo.test/guia.pdf',
            'https://admin.ejemplo.test/guia.html',
            'https://admin.ejemplo.test/guia.pdf.html',
            'https://admin.ejemplo.test/x?f=a.pdf',
        ];
        // Con la entrega incompleta (sin onboarding) y con la entrega completa, la URL inválida se rechaza igual.
        foreach ([['pdf_agentes_enviado' => true], $this->entrega()] as $base) {
            foreach ($invalidas as $url) {
                $data = $base;
                $data['pdf_agentes_url'] = $url;
                $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'in_progress', 'data' => $data], $this->headers())->assertStatus(422);
                $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'completed', 'data' => $data], $this->headers())->assertStatus(422);
                $this->assertSame($antes, $this->data_etapa_uno($id), 'El rechazo no escribe nada en la etapa 1: ' . var_export($url, true));
            }
        }
    }

    public function test_pdf_se_registra_sin_whatsapp_ni_onboarding_completos(): void
    {
        $id = $this->alta();
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'in_progress', 'data' => ['pdf_agentes_enviado' => true, 'pdf_agentes_url' => $this->url_pdf()]], $this->headers())
            ->assertStatus(200)
            ->assertJsonPath('model.entrega_personal.completa', false)
            ->assertJsonPath('model.entrega_personal.instancias.2.clave', 'guia')
            ->assertJsonPath('model.entrega_personal.instancias.2.completa', true)
            ->assertJsonPath('model.entrega_personal.instancias.0.completa', false);
        $guardado = $this->data_etapa_uno($id);
        $this->assertTrue($guardado['pdf_agentes_enviado']);
        $this->assertSame($this->url_pdf(), $guardado['pdf_agentes_url']);
        $this->assertArrayNotHasKey('onboarding_completado', $guardado, 'El onboarding no se acredita por registrar el PDF.');
        $pendientes = $this->getJson(self::RUTA . '/' . $id, $this->headers())->json('model.entrega_personal.pendientes');
        $this->assertContains('onboarding_completado', $pendientes);
    }

    public function test_con_pdf_registrado_y_onboarding_pendiente_no_se_completa_ni_se_avanza(): void
    {
        $id = $this->alta();
        $data = $this->entrega();
        $data['onboarding_completado'] = false;
        // Se siembra el estado directo en la base: este test cubre las guardas que ya existen, no el registro del PDF.
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'in_progress', 'data' => $data], $this->headers());
        AgentImplementationStage::where('agent_implementation_id', $id)->where('stage_number', 1)->update(['data' => $data, 'status' => 'in_progress']);
        $antes = $this->data_etapa_uno($id);

        // CA3: completar la etapa 1 sigue exigiendo todos los hitos.
        $respuesta = $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'completed'], $this->headers());
        $respuesta->assertStatus(422);
        $this->assertStringContainsString('onboarding_completado', $respuesta->getContent());
        $this->assertNotSame('completed', AgentImplementationStage::where('agent_implementation_id', $id)->where('stage_number', 1)->value('status'));
        $this->assertSame($antes, $this->data_etapa_uno($id));

        // CA4: ninguna etapa 2..8 avanza mientras la entrega esté incompleta.
        foreach (range(2, 8) as $etapa) {
            $this->postJson(self::RUTA . '/' . $id . '/stages/' . $etapa, ['status' => 'in_progress'], $this->headers())
                ->assertStatus(422)->assertJsonPath('motivo', 'avance_no_permitido');
        }
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'skipped'], $this->headers())->assertStatus(422);
    }

    public function test_lite_registra_el_pdf_sin_entrega_completa_y_no_habilita_etapas_siguientes(): void
    {
        $client = $this->crear_cliente('Lite con PDF');
        $id = (int) $this->postJson(self::RUTA, ['client_id' => $client->id, 'paquete' => 'personal'], $this->headers())->assertStatus(201)->json('model.id');
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'in_progress', 'data' => ['pdf_agentes_enviado' => true, 'pdf_agentes_url' => $this->url_pdf()]], $this->headers())
            ->assertStatus(200)->assertJsonPath('model.entrega_personal.completa', false);
        foreach (range(2, 8) as $etapa) {
            $this->postJson(self::RUTA . '/' . $id . '/stages/' . $etapa, ['status' => 'in_progress'], $this->headers())->assertStatus(422);
        }
    }

    public function test_pdf_enviado_no_booleano_no_acredita_ni_dispara_la_guarda(): void
    {
        $id = $this->alta();
        // "true" como string no es === true: no exige URL, pero tampoco acredita la guía.
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'in_progress', 'data' => ['pdf_agentes_enviado' => 'true']], $this->headers())
            ->assertStatus(200)->assertJsonPath('model.entrega_personal.instancias.2.completa', false);
        $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'in_progress', 'data' => ['pdf_agentes_enviado' => 'true', 'pdf_agentes_url' => $this->url_pdf()]], $this->headers())
            ->assertStatus(200)->assertJsonPath('model.entrega_personal.instancias.2.completa', false);
    }

    public function test_catalogo_ya_no_dice_que_el_pdf_depende_de_whatsapp_y_onboarding(): void
    {
        // Se busca en todo el catálogo serializado para no depender de la posición del parámetro.
        $catalogo = json_encode(config('claude_catalog'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('El PDF se registra después de WhatsApp y onboarding', $catalogo);
        $this->assertStringContainsString('no depende de WhatsApp ni onboarding', $catalogo);
    }

    public function test_flujo_historico_conserva_avances_sin_fingir_entrega(): void
    {
        $id = $this->alta();
        AgentImplementation::where('id', $id)->update(['flujo_version' => 1]);
        $this->postJson(self::RUTA . '/' . $id . '/stages/3', ['status' => 'in_progress'], $this->headers())
            ->assertStatus(200)->assertJsonPath('model.entrega_personal.requerida', false)->assertJsonPath('model.entrega_personal.completa', false);
        $this->patchJson(self::RUTA . '/' . $id, ['status' => 'completed'], $this->headers())->assertStatus(200);
    }

    public function test_paquete_invalido_o_cambio_por_patch_no_escribe(): void
    {
        $client = $this->crear_cliente('Paquete inválido');
        $this->postJson(self::RUTA, ['client_id' => $client->id, 'camino' => 'propio', 'paquete' => 'otro'], $this->headers())->assertStatus(422);
        $this->assertFalse(AgentImplementation::where('client_id', $client->id)->exists());
        $id = $this->alta();
        $this->patchJson(self::RUTA . '/' . $id, ['paquete' => 'personal'], $this->headers())->assertStatus(422);
        $this->assertSame('whatsapp', AgentImplementation::find($id)->paquete);
    }

    /**
     * Los mensajes de error de la entrega usan los nombres nuevos: ni «Lite», ni «Full», ni «asistente personal».
     *
     * @return void
     */
    public function test_los_errores_de_la_entrega_hablan_de_agente_personal_y_de_whatsapp(): void
    {
        $client = $this->crear_cliente('Errores con nombres nuevos');
        $response = $this->postJson(self::RUTA, ['client_id' => $client->id, 'paquete' => 'personal'], $this->headers());
        $id = (int) $response->json('model.id');

        $avance = $this->postJson(self::RUTA . '/' . $id . '/stages/3', ['status' => 'in_progress'], $this->headers())->assertStatus(422);
        $this->assertStringContainsString('El paquete agente personal no implementa el agente de WhatsApp', $avance->json('error'));
        $this->assertStringNotContainsString('Lite', $avance->json('error'));

        $salteo = $this->postJson(self::RUTA . '/' . $id . '/stages/1', ['status' => 'skipped'], $this->headers())->assertStatus(422);
        $this->assertStringContainsString('La entrega del agente personal es obligatoria en los dos paquetes', $salteo->json('error'));

        $cierre = $this->patchJson(self::RUTA . '/' . $id, ['status' => 'completed'], $this->headers())->assertStatus(422);
        $this->assertStringContainsString('Primero hay que entregar el agente personal', $cierre->json('error'));

        $full = (int) $this->postJson(self::RUTA, ['client_id' => $this->crear_cliente('Full con nombres nuevos')->id], $this->headers())->json('model.id');
        $antes = $this->postJson(self::RUTA . '/' . $full . '/stages/2', ['status' => 'in_progress'], $this->headers())->assertStatus(422);
        $this->assertStringContainsString('configuración del agente personal', $antes->json('error'));
        $this->assertStringContainsString('agente de WhatsApp', $antes->json('error'));
        $this->assertStringNotContainsString('asistente personal', $antes->json('error'));
    }
}
