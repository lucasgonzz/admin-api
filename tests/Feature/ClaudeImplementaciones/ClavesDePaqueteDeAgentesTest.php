<?php

namespace Tests\Feature\ClaudeImplementaciones;

use App\Models\AgentImplementation;
use App\Models\AgentImplementationStage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Misión agentes-claves-personal-whatsapp (14/12/2026): las claves del paquete de Agentes de IA pasan de
 * `full|lite` a `whatsapp|personal`. Estos tests fijan:
 *  - el alta con las claves nuevas (CA1, CA2) y los alias de entrada `full`/`lite` (CA3);
 *  - que el PATCH sigue sin aceptar `paquete` (CA4);
 *  - la migración de datos (filas, `data.motivo`, default de la columna) (CA5);
 *  - que la salida sólo usa claves nuevas aunque la fila siga con la clave vieja (CA6);
 *  - el catálogo que lee Claude (CA7).
 */
class ClavesDePaqueteDeAgentesTest extends BaseDeImplementaciones
{
    /** Ruta base del recurso. */
    const RUTA = '/api/claude/agent-implementations';

    /** Ruta del archivo de la migración nueva (todavía no existe cuando los tests están en rojo). */
    const MIGRACION = 'database/migrations/2026_12_14_150000_rename_paquete_keys_in_agent_implementations.php';

    /**
     * Da de alta una implementación y devuelve la respuesta.
     *
     * @param array $extra Parámetros extra del POST (paquete, camino…).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function dar_de_alta(array $extra = [])
    {
        $client = $this->crear_cliente('Claves de paquete ' . uniqid());
        return $this->postJson(self::RUTA, array_merge(['client_id' => $client->id], $extra), $this->headers());
    }

    /**
     * Texto de los eventos de la implementación, en orden.
     *
     * @param int $id Id de la implementación.
     *
     * @return array
     */
    private function textos_de_eventos(int $id): array
    {
        return DB::table('agent_implementation_events')->where('agent_implementation_id', $id)->orderBy('id')->pluck('texto')->all();
    }

    /**
     * Carga la clase de la migración nueva (falla con un mensaje claro si todavía no existe).
     *
     * @return object La migración.
     */
    private function migracion()
    {
        $archivo = base_path(self::MIGRACION);
        if (! file_exists($archivo)) {
            $this->fail('Falta la migración ' . self::MIGRACION);
        }
        require_once $archivo;
        $clase = '\\RenamePaqueteKeysInAgentImplementations';
        return new $clase();
    }

    /**
     * Inserta una implementación saltando la app (como quedó en producción antes de migrar).
     *
     * @param string $paquete Clave guardada.
     *
     * @return int Id.
     */
    private function insertar_implementacion(string $paquete): int
    {
        $client = $this->crear_cliente('Fila directa ' . uniqid());
        return (int) DB::table('agent_implementations')->insertGetId([
            'client_id' => $client->id,
            'status' => 'in_progress',
            'current_stage' => 1,
            'paquete' => $paquete,
            'flujo_version' => 2,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    /**
     * Inserta una etapa con el JSON crudo indicado.
     *
     * @param int    $implementation_id Implementación.
     * @param int    $numero            Número de etapa.
     * @param string $json_crudo        Contenido de `data` tal cual.
     *
     * @return int Id de la etapa.
     */
    private function insertar_etapa(int $implementation_id, int $numero, string $json_crudo): int
    {
        return (int) DB::table('agent_implementation_stages')->insertGetId([
            'agent_implementation_id' => $implementation_id,
            'stage_number' => $numero,
            'status' => 'skipped',
            'data' => $json_crudo,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    // ------------------------------------------------------------------ CA1 / CA2 / CA3

    public function test_alta_sin_paquete_queda_como_agente_de_whatsapp(): void
    {
        $respuesta = $this->dar_de_alta(['camino' => 'propio'])->assertStatus(201)->assertJsonPath('model.paquete', 'whatsapp');
        $id = (int) $respuesta->json('model.id');
        $this->assertSame('whatsapp', AgentImplementation::find($id)->paquete);
        foreach (array_slice($respuesta->json('model.etapas'), 1) as $etapa) {
            $this->assertSame('pending', $etapa['estado']);
        }
        $textos = $this->textos_de_eventos($id);
        $this->assertContains('Arrancó la implementación del agente de WhatsApp (camino propio).', $textos);
        foreach ($textos as $texto) {
            $this->assertDoesNotMatchRegularExpression('/\b(Full|Lite)\b/', $texto);
        }
    }

    public function test_alta_sin_paquete_ni_camino_dice_exactamente_agente_de_whatsapp(): void
    {
        $id = (int) $this->dar_de_alta()->assertStatus(201)->json('model.id');
        $this->assertContains('Arrancó la implementación del agente de WhatsApp.', $this->textos_de_eventos($id));
    }

    public function test_alta_personal_saltea_dos_a_ocho_con_motivo_paquete_personal(): void
    {
        $respuesta = $this->dar_de_alta(['paquete' => 'personal'])->assertStatus(201)
            ->assertJsonPath('model.paquete', 'personal')
            ->assertJsonPath('model.camino', null)
            ->assertJsonPath('model.current_stage', 1);
        $id = (int) $respuesta->json('model.id');
        $salteadas = array_slice($respuesta->json('model.etapas'), 1);
        $this->assertCount(7, $salteadas);
        foreach ($salteadas as $etapa) {
            $this->assertSame('skipped', $etapa['estado']);
            $this->assertSame('paquete_personal', $etapa['data']['motivo']);
        }
        $avance = $this->postJson(self::RUTA . '/' . $id . '/stages/3', ['status' => 'in_progress'], $this->headers())
            ->assertStatus(422)->assertJsonPath('motivo', 'avance_no_permitido');
        $this->assertStringContainsString('El paquete agente personal no implementa el agente de WhatsApp', $avance->json('error'));
        $this->assertContains('Arrancó la implementación del agente personal.', $this->textos_de_eventos($id));
    }

    public function test_alias_full_se_guarda_y_devuelve_como_whatsapp(): void
    {
        $respuesta = $this->dar_de_alta(['paquete' => 'full'])->assertStatus(201)->assertJsonPath('model.paquete', 'whatsapp');
        $id = (int) $respuesta->json('model.id');
        $this->assertSame('whatsapp', DB::table('agent_implementations')->where('id', $id)->value('paquete'));
        foreach (array_slice($respuesta->json('model.etapas'), 1) as $etapa) {
            $this->assertSame('pending', $etapa['estado']);
        }
    }

    public function test_alias_lite_se_guarda_y_devuelve_como_personal(): void
    {
        $respuesta = $this->dar_de_alta(['paquete' => 'lite'])->assertStatus(201)->assertJsonPath('model.paquete', 'personal');
        $id = (int) $respuesta->json('model.id');
        $this->assertSame('personal', DB::table('agent_implementations')->where('id', $id)->value('paquete'));
        foreach (array_slice($respuesta->json('model.etapas'), 1) as $etapa) {
            $this->assertSame('skipped', $etapa['estado']);
            $this->assertSame('paquete_personal', $etapa['data']['motivo']);
        }
    }

    public function test_un_paquete_desconocido_sigue_dando_422_y_no_crea_fila(): void
    {
        $client = $this->crear_cliente('Paquete raro');
        $this->postJson(self::RUTA, ['client_id' => $client->id, 'paquete' => 'otro'], $this->headers())->assertStatus(422);
        $this->assertFalse(AgentImplementation::where('client_id', $client->id)->exists());
    }

    // ------------------------------------------------------------------ CA4

    public function test_patch_no_cambia_el_paquete_ni_con_clave_nueva_ni_con_alias(): void
    {
        $id = (int) $this->dar_de_alta(['camino' => 'propio'])->assertStatus(201)->json('model.id');
        foreach (['personal', 'whatsapp', 'lite', 'full'] as $valor) {
            $this->patchJson(self::RUTA . '/' . $id, ['paquete' => $valor], $this->headers())->assertStatus(422);
        }
        $this->assertSame('whatsapp', DB::table('agent_implementations')->where('id', $id)->value('paquete'));
    }

    // ------------------------------------------------------------------ CA5

    public function test_la_migracion_convierte_paquetes_y_motivo_sin_tocar_otras_claves(): void
    {
        $migracion = $this->migracion();
        $a = $this->insertar_implementacion('full');
        $b = $this->insertar_implementacion('lite');
        $c = $this->insertar_implementacion('whatsapp');
        $etapas_b = [];
        foreach (range(2, 7) as $numero) {
            $etapas_b[] = $this->insertar_etapa($b, $numero, '{"motivo":"paquete_lite"}');
        }
        $etapa_ocho = $this->insertar_etapa($b, 8, '{"motivo":"paquete_lite","nota":"x","whatsapp_ops":{"k":1}}');
        $etapa_otro = $this->insertar_etapa($c, 2, '{"motivo":"otro"}');
        $etapa_texto = $this->insertar_etapa($c, 3, '{"nota":"paquete_lite en texto"}');
        $crudo_c = DB::table('agent_implementation_stages')->whereIn('id', [$etapa_otro, $etapa_texto])->orderBy('id')->pluck('data')->all();

        $resultado = $migracion->convertir_datos(['full' => 'whatsapp', 'lite' => 'personal'], 'paquete_lite', 'paquete_personal');

        $this->assertSame(['implementaciones' => 2, 'etapas' => 7], $resultado);
        $this->assertSame('whatsapp', DB::table('agent_implementations')->where('id', $a)->value('paquete'));
        $this->assertSame('personal', DB::table('agent_implementations')->where('id', $b)->value('paquete'));
        $this->assertSame('whatsapp', DB::table('agent_implementations')->where('id', $c)->value('paquete'));
        foreach ($etapas_b as $id_etapa) {
            $data = json_decode(DB::table('agent_implementation_stages')->where('id', $id_etapa)->value('data'), true);
            $this->assertSame('paquete_personal', $data['motivo']);
        }
        $data_ocho = json_decode(DB::table('agent_implementation_stages')->where('id', $etapa_ocho)->value('data'), true);
        $this->assertSame('paquete_personal', $data_ocho['motivo']);
        $this->assertSame('x', $data_ocho['nota']);
        $this->assertSame(['k' => 1], $data_ocho['whatsapp_ops']);
        $this->assertSame($crudo_c, DB::table('agent_implementation_stages')->whereIn('id', [$etapa_otro, $etapa_texto])->orderBy('id')->pluck('data')->all());
        // La conversión no toca updated_at (ni de las implementaciones ni de las etapas).
        $this->assertSame(0, DB::table('agent_implementations')->whereIn('id', [$a, $b, $c])->where('updated_at', '!=', '2026-01-01 00:00:00')->count());
        $this->assertSame(0, DB::table('agent_implementation_stages')->whereIn('agent_implementation_id', [$b, $c])->where('updated_at', '!=', '2026-01-01 00:00:00')->count());
    }

    public function test_la_migracion_es_idempotente_y_reversible(): void
    {
        $migracion = $this->migracion();
        $a = $this->insertar_implementacion('full');
        $b = $this->insertar_implementacion('lite');
        $etapa = $this->insertar_etapa($b, 2, '{"motivo":"paquete_lite"}');
        $mapa = ['full' => 'whatsapp', 'lite' => 'personal'];

        $migracion->convertir_datos($mapa, 'paquete_lite', 'paquete_personal');
        $antes = DB::table('agent_implementation_stages')->where('id', $etapa)->value('data');
        $this->assertSame(['implementaciones' => 0, 'etapas' => 0], $migracion->convertir_datos($mapa, 'paquete_lite', 'paquete_personal'));
        $this->assertSame($antes, DB::table('agent_implementation_stages')->where('id', $etapa)->value('data'));

        // El mapa inverso es el que usa down().
        $migracion->convertir_datos(['whatsapp' => 'full', 'personal' => 'lite'], 'paquete_personal', 'paquete_lite');
        $this->assertSame('full', DB::table('agent_implementations')->where('id', $a)->value('paquete'));
        $this->assertSame('lite', DB::table('agent_implementations')->where('id', $b)->value('paquete'));
        $data = json_decode(DB::table('agent_implementation_stages')->where('id', $etapa)->value('data'), true);
        $this->assertSame('paquete_lite', $data['motivo']);
    }

    public function test_el_default_de_la_columna_paquete_es_whatsapp(): void
    {
        $default = DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'agent_implementations')
            ->where('column_name', 'paquete')
            ->value('COLUMN_DEFAULT');
        $this->assertSame('whatsapp', trim((string) $default, "'"));
    }

    // ------------------------------------------------------------------ CA6

    public function test_fila_vieja_lite_sale_como_personal_y_no_avanza(): void
    {
        $id = $this->insertar_implementacion('lite');
        $this->getJson(self::RUTA . '/' . $id, $this->headers())->assertStatus(200)->assertJsonPath('model.paquete', 'personal');
        $this->postJson(self::RUTA . '/' . $id . '/stages/3', ['status' => 'in_progress'], $this->headers())
            ->assertStatus(422)->assertJsonPath('motivo', 'avance_no_permitido');

        $implementation = AgentImplementation::find($id);
        DB::table('agent_implementations')->where('id', $id)->update(['current_stage' => 5]);
        $this->assertSame(1, app(\App\Services\AgentImplementationService::class)->refresh_current_stage($implementation->fresh()));

        DB::table('agent_implementations')->where('id', $id)->update(['current_stage' => 5]);
        Artisan::call('agentes:recalcular-etapa-actual', ['--ver' => true]);
        $this->assertStringContainsString('etapa 1', Artisan::output());
    }

    public function test_el_listado_devuelve_claves_nuevas_aunque_la_fila_tenga_las_viejas(): void
    {
        $lite = $this->insertar_implementacion('lite');
        $full = $this->insertar_implementacion('full');
        $data = $this->getJson(self::RUTA, $this->headers())->assertStatus(200)->json('data');
        $paquetes = [];
        foreach ($data as $fila) {
            $paquetes[(int) $fila['id']] = $fila['paquete'];
        }
        $this->assertSame('personal', $paquetes[$lite] ?? null);
        $this->assertSame('whatsapp', $paquetes[$full] ?? null);
    }

    // ------------------------------------------------------------------ CA7

    public function test_el_catalogo_menciona_los_alias_y_no_las_claves_viejas(): void
    {
        $claves = [
            'GET api/claude/agent-implementations/{id}',
            'POST api/claude/agent-implementations',
            'PATCH api/claude/agent-implementations/{id}',
            'POST api/claude/agent-implementations/{id}/stages/{n}',
        ];
        $alta = config('claude_catalog.endpoints.POST api/claude/agent-implementations');
        $paquete = null;
        foreach ($alta['parametros'] as $parametro) {
            if ($parametro['nombre'] === 'paquete') {
                $paquete = $parametro;
            }
        }
        $this->assertNotNull($paquete);
        $this->assertStringContainsString('default whatsapp', $paquete['validacion']);
        $this->assertStringContainsString('full', $paquete['validacion']);
        $this->assertStringContainsString('lite', $paquete['validacion']);
        $this->assertStringContainsString('paquete_personal', json_encode($alta, JSON_UNESCAPED_UNICODE));
        foreach ($claves as $clave) {
            $texto = json_encode(config('claude_catalog.endpoints.' . $clave), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('paquete_lite', $texto, $clave);
            $this->assertStringNotContainsString('full|lite', $texto, $clave);
        }
    }
}
