<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\LeadCuestionario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * U6 de la misión diagnostico-embudo-propio: `GET api/claude/diagnosticos/conversaciones`, la lectura de las charlas de los diagnósticos para que el agente
 * compare lo que la IA propuso con lo que salió y vea qué dijo cada lead (audios transcriptos incluidos). Criterio CA16 del PLAN. Sólo lectura, con la
 * clave `X-Claude-Task-Key`, y SIN teléfono ni mail del lead en la respuesta.
 *
 * Escenario: el diagnóstico A (calificado) con cuatro mensajes (un texto del lead, un audio transcripto, un audio sin transcribir y un texto de Lucas), un
 * envío del programa por WhatsApp Web y una sugerencia enviada con lo que se mandó editado; B (ensayo), C (eliminado), D (descalificado).
 *
 * 🔴 Hoy están EN ROJO: la ruta no existe (404) y no está en el catálogo de `claude/*`.
 */
class ConversacionesDelDiagnosticoParaClaudeTest extends BaseDeLosAudiosDelDiagnostico
{
    /** Clave de ingesta de Claude usada en los pedidos. */
    const CLAVE = 'clave-de-prueba-u6';

    /** Ruta del listado. */
    const RUTA = '/api/claude/diagnosticos/conversaciones';

    /** Teléfono del diagnóstico A (no tiene que aparecer en ninguna respuesta). */
    const TEL_A = '+5493415550101';

    /** Correo del diagnóstico A (no tiene que aparecer en ninguna respuesta). */
    const MAIL_A = 'dueno-de-a@ferreteria-a.test';

    /** @var LeadCuestionario El diagnóstico A. */
    private $a;

    /** @var array<string, int> Ids de los mensajes de A por nombre. */
    private $mensajes = [];

    /**
     * Arma el escenario y la clave de Claude.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.claude_task_ingest.key' => self::CLAVE]);

        $this->a = $this->crear_cuestionario([
            'telefono' => self::TEL_A, 'email' => self::MAIL_A, 'nombre' => 'Julieta María Paz', 'negocio' => 'Ferretería A',
            'reunion_estado' => 'agendada', 'reunion_inicio' => '2026-12-14 15:00:00', 'reunion_texto' => 'lunes 14/12 a las 15:00',
        ]);

        $this->mensajes['texto_lead'] = $this->sembrar_mensaje(['chat_telefono' => self::TEL_A, 'direccion' => 'in', 'cuerpo' => 'Hola, vi el anuncio', 'sent_at' => Carbon::now()->subHours(5)]);
        $this->mensajes['audio_ok']   = $this->audio_sin_texto(['chat_telefono' => self::TEL_A, 'cuerpo' => 'Quiero controlar el stock de mis tornillos', 'sent_at' => Carbon::now()->subHours(4)]);
        $this->mensajes['audio_vacio'] = $this->audio_sin_texto(['chat_telefono' => self::TEL_A, 'sent_at' => Carbon::now()->subHours(3)]);
        $this->mensajes['texto_lucas'] = $this->sembrar_mensaje([
            'chat_telefono' => self::TEL_A, 'direccion' => 'out', 'origen' => 'business_app', 'estado' => 'enviado', 'cuerpo' => 'Dale, te cuento por acá', 'sent_at' => Carbon::now()->subHours(2),
        ]);
        $this->mensajes['texto_programa'] = $this->sembrar_mensaje([
            'chat_telefono' => self::TEL_A, 'direccion' => 'out', 'origen' => 'business_app', 'estado' => 'enviado', 'cuerpo' => 'Hola Julieta! Cómo estás', 'sent_at' => Carbon::now()->subHours(6),
        ]);
        $this->sembrar_envio([
            'lead_cuestionario_id' => $this->a->id, 'chat_telefono' => self::TEL_A, 'origen' => 'primer_contacto', 'estado' => 'enviado',
            'burbujas' => ['Hola Julieta! Cómo estás'], 'burbujas_enviadas' => 1,
        ]);

        $this->sembrar_sugerencia([
            'lead_cuestionario_id' => $this->a->id, 'chat_telefono' => self::TEL_A, 'origen' => 'automatica', 'estado' => 'enviada',
            'burbujas' => ['Buenísimo, contame más del stock', 'Cuántos artículos manejás?'], 'burbujas_enviadas' => ['Dale, te cuento por acá'],
            'decidida_at' => Carbon::now()->subHours(2),
        ]);
    }

    /**
     * Pedido a la ruta con la clave de Claude.
     *
     * @param array<string, mixed> $query     Parámetros.
     * @param bool                 $con_clave false = sin el header de la clave.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function pedir(array $query = [], bool $con_clave = true)
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders($con_clave ? ['X-Claude-Task-Key' => self::CLAVE] : [])
            ->json('GET', self::RUTA . ($query !== [] ? '?' . http_build_query($query) : ''));
    }

    /**
     * Los diagnósticos de la respuesta indexados por id.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta Respuesta.
     *
     * @return array<int, array<string, mixed>>
     */
    private function por_id($respuesta): array
    {
        $mapa = [];
        foreach ((array) $respuesta->json('diagnosticos') as $diagnostico) {
            $mapa[(int) $diagnostico['id']] = $diagnostico;
        }

        return $mapa;
    }

    /**
     * Los mensajes de A por id de fila.
     *
     * @return array<int, array<string, mixed>>
     */
    private function mensajes_de_a(): array
    {
        $respuesta = $this->pedir(['id' => $this->a->id]);
        $respuesta->assertStatus(200);
        $mapa = [];
        foreach ((array) $this->por_id($respuesta)[(int) $this->a->id]['mensajes'] as $mensaje) {
            $mapa[(int) $mensaje['id']] = $mensaje;
        }

        return $mapa;
    }

    /**
     * CA16 (a): sin clave 401; con clave 200 con `ahora` y la página.
     *
     * @return void
     */
    public function test_sin_clave_401_y_con_clave_200(): void
    {
        $this->pedir([], false)->assertStatus(401);

        $respuesta = $this->pedir();
        $respuesta->assertStatus(200);
        $this->assertSame('2026-12-12T10:00:00-03:00', $respuesta->json('ahora'));
        $this->assertContains((int) $this->a->id, array_keys($this->por_id($respuesta)));
    }

    /**
     * CA16 (b): el historial trae el texto de cada mensaje, `es_transcripcion` en el audio transcripto, `audio_sin_transcribir` en el vacío, el autor de
     * cada uno (lead, lucas o programa) y los totales.
     *
     * @return void
     */
    public function test_mensajes_con_transcripcion_y_autor(): void
    {
        $mensajes = $this->mensajes_de_a();

        $transcripto = $mensajes[$this->mensajes['audio_ok']];
        $this->assertSame('audio', $transcripto['tipo']);
        $this->assertSame('Quiero controlar el stock de mis tornillos', $transcripto['texto']);
        $this->assertTrue($transcripto['es_transcripcion']);
        $this->assertFalse($transcripto['audio_sin_transcribir']);

        $vacio = $mensajes[$this->mensajes['audio_vacio']];
        $this->assertSame('', $vacio['texto']);
        $this->assertFalse($vacio['es_transcripcion']);
        $this->assertTrue($vacio['audio_sin_transcribir']);

        $texto = $mensajes[$this->mensajes['texto_lead']];
        $this->assertSame('lead', $texto['autor']);
        $this->assertFalse($texto['es_transcripcion']);
        $this->assertFalse($texto['audio_sin_transcribir']);
        $this->assertSame('in', $texto['direccion']);
        $this->assertArrayHasKey('dia', $texto);
        $this->assertArrayHasKey('fecha', $texto);

        $this->assertSame('lucas', $mensajes[$this->mensajes['texto_lucas']]['autor']);
        $this->assertSame('programa', $mensajes[$this->mensajes['texto_programa']]['autor'], 'Lo que salió por el envío del programa lo marca como programa.');

        $diagnostico = $this->por_id($this->pedir(['id' => $this->a->id]))[(int) $this->a->id];
        $this->assertSame(['mensajes' => 5, 'audios' => 2, 'audios_sin_transcribir' => 1], $diagnostico['totales']);
    }

    /**
     * CA16 (c): las sugerencias traen el origen, lo que propuso la IA (`burbujas`), lo que salió (`burbujas_enviadas`), el estado y cuándo se decidió.
     *
     * @return void
     */
    public function test_sugerencias_comparan_lo_propuesto_con_lo_enviado(): void
    {
        $diagnostico = $this->por_id($this->pedir(['id' => $this->a->id]))[(int) $this->a->id];

        $this->assertCount(1, $diagnostico['sugerencias']);
        $sugerencia = $diagnostico['sugerencias'][0];
        $this->assertSame('automatica', $sugerencia['origen']);
        $this->assertSame('enviada', $sugerencia['estado']);
        $this->assertSame(['Buenísimo, contame más del stock', 'Cuántos artículos manejás?'], $sugerencia['burbujas']);
        $this->assertSame(['Dale, te cuento por acá'], $sugerencia['burbujas_enviadas']);
        $this->assertNotNull($sugerencia['decidida_at']);
    }

    /**
     * CA16 (d), privacidad: ni el teléfono ni el mail del lead aparecen en ninguna parte de la respuesta (ni como clave ni como valor), y el nombre sale
     * sólo con el primer nombre.
     *
     * @return void
     */
    public function test_sin_telefono_ni_mail(): void
    {
        $respuesta = $this->pedir(['id' => $this->a->id]);
        $respuesta->assertStatus(200);
        $cuerpo = (string) json_encode($respuesta->json(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('5550101', $cuerpo, 'El teléfono no puede salir.');
        $this->assertStringNotContainsString(self::MAIL_A, $cuerpo);
        $this->assertStringNotContainsString('"telefono"', $cuerpo);
        $this->assertStringNotContainsString('"email"', $cuerpo);

        $diagnostico = $this->por_id($respuesta)[(int) $this->a->id];
        $this->assertSame('Julieta', $diagnostico['nombre']);
        $this->assertSame('Ferretería A', $diagnostico['negocio']);
        $this->assertSame('calificado', $diagnostico['resultado']);
        $this->assertSame('agendada', $diagnostico['reunion']['estado']);
        $this->assertSame([], $diagnostico['grabaciones'], 'Hasta U4 no hay grabaciones.');
        $this->assertArrayHasKey('respuestas', $diagnostico);
        $this->assertArrayHasKey('marca', $diagnostico);
        $this->assertArrayHasKey('lead_id', $diagnostico);
    }

    /**
     * CA16 (e): excluye los ensayos y los eliminados; los descalificados sólo entran con `incluir_descalificados=1`.
     *
     * @return void
     */
    public function test_excluye_ensayos_eliminados_y_descalificados(): void
    {
        $ensayo       = $this->crear_cuestionario(['telefono' => '+5493415550102', 'ensayo' => true]);
        $eliminado    = $this->crear_cuestionario(['telefono' => '+5493415550103']);
        DB::table('lead_cuestionarios')->where('id', $eliminado->id)->update(['eliminado_at' => '2026-12-11 09:00:00']);
        $descalificado = $this->crear_cuestionario(['telefono' => '+5493415550104', 'resultado' => 'descalificado']);

        $ids = array_keys($this->por_id($this->pedir(['por_pagina' => 25])));
        $this->assertContains((int) $this->a->id, $ids);
        $this->assertNotContains((int) $ensayo->id, $ids);
        $this->assertNotContains((int) $eliminado->id, $ids);
        $this->assertNotContains((int) $descalificado->id, $ids);

        $con_descalificados = array_keys($this->por_id($this->pedir(['por_pagina' => 25, 'incluir_descalificados' => 1])));
        $this->assertContains((int) $descalificado->id, $con_descalificados);
        $this->assertNotContains((int) $ensayo->id, $con_descalificados);
        $this->assertNotContains((int) $eliminado->id, $con_descalificados);
    }

    /**
     * CA16 (f): el diagnóstico más viejo que `dias` no entra, y `id` pide uno solo.
     *
     * @return void
     */
    public function test_dias_e_id_filtran(): void
    {
        $viejo = $this->crear_cuestionario(['telefono' => '+5493415550105', 'created_at' => Carbon::now()->subDays(70)]);

        $this->assertNotContains((int) $viejo->id, array_keys($this->por_id($this->pedir(['por_pagina' => 25]))));
        $this->assertContains((int) $viejo->id, array_keys($this->por_id($this->pedir(['por_pagina' => 25, 'dias' => 90]))));
        $this->assertSame([(int) $this->a->id], array_keys($this->por_id($this->pedir(['id' => $this->a->id]))));
    }

    /**
     * CA16 (g): `por_pagina=0` (y `pagina=0`) es 422 con la forma de error del bloque `claude/*`; `por_pagina` por encima del tope también.
     *
     * @return void
     */
    public function test_validacion_422(): void
    {
        foreach ([['por_pagina' => 0], ['pagina' => 0], ['por_pagina' => 99], ['dias' => 0], ['dias' => 'muchos']] as $query) {
            $respuesta = $this->pedir($query);
            $respuesta->assertStatus(422);
            $this->assertNotEmpty($respuesta->json('error'), 'Los 422 del bloque claude/* traen `error`: ' . json_encode($query));
        }
    }

    /**
     * La paginación parte la lista: con `por_pagina=1` la página 1 trae un diagnóstico y avisa el total.
     *
     * @return void
     */
    public function test_pagina(): void
    {
        $this->crear_cuestionario(['telefono' => '+5493415550106']);

        $respuesta = $this->pedir(['por_pagina' => 1, 'pagina' => 1]);
        $respuesta->assertStatus(200);
        $this->assertCount(1, $respuesta->json('diagnosticos'));
        $this->assertGreaterThanOrEqual(2, $respuesta->json('total'));
        $this->assertGreaterThanOrEqual(2, $respuesta->json('ultima_pagina'));
    }

    /**
     * CA16 (h): la ruta está descripta en el catálogo de `claude/*` (el `CatalogoDeEndpointsDeClaudeTest` general la cruza contra las rutas reales).
     *
     * @return void
     */
    public function test_figura_en_el_catalogo(): void
    {
        $descripta = config('claude_catalog.endpoints');
        $clave     = 'GET api/claude/diagnosticos/conversaciones';

        $this->assertIsArray($descripta);
        $this->assertArrayHasKey($clave, $descripta);
        $this->assertFalse($descripta[$clave]['escribe']);
        $this->assertSame('lectura', $descripta[$clave]['peligrosidad']);
        $this->assertNotSame('', trim((string) $descripta[$clave]['para_que']));
    }

    /**
     * Es sólo lectura: pedirlo no escribe nada en las tablas del diagnóstico ni del chat.
     *
     * @return void
     */
    public function test_no_escribe(): void
    {
        $antes = $this->foto_de_la_base();

        $this->pedir(['por_pagina' => 25])->assertStatus(200);

        $this->assertSame($antes, $this->foto_de_la_base());
    }
}
