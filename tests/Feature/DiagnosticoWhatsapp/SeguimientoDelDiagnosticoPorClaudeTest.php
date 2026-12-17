<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Services\Cuestionario\CuestionarioCatalogo;
use Database\Seeders\PipelineLeadSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Misión diagnostico-martin-seguimiento (13/12/2026), parte «seguimiento diario»: la tarea programada de Claude Code lee los diagnósticos abiertos
 * (`GET api/claude/diagnosticos/seguimiento`) y deja una sugerencia de seguimiento para Lucas (`POST api/claude/diagnosticos/{id}/sugerencia`).
 * Cubre los CA7 a CA18 del PLAN. Nada se manda: ni Kapso, ni el número personal, ni la cola web.
 *
 * Las aserciones de pertenencia son por id: la base de test es compartida y puede traer otros diagnósticos.
 *
 * 🔴 Hoy están EN ROJO: las rutas no existen (404), la clase del servicio tampoco y el catálogo no las describe.
 */
class SeguimientoDelDiagnosticoPorClaudeTest extends BaseDeDiagnosticoWhatsapp
{
    /** Clave de ingesta de Claude usada en los pedidos. */
    const CLAVE = 'clave-de-prueba';

    /** Ruta del listado. */
    const RUTA_LISTADO = '/api/claude/diagnosticos/seguimiento';

    /** @var int Contador para teléfonos distintos por escenario. */
    private $contador = 0;

    /**
     * Clave de Claude, push simulado, Kapso y DeepSeek simulados (nada sale a la red) y el pipeline «Leads» sembrado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.claude_task_ingest.key' => self::CLAVE]);
        $this->espiar_push();
        $this->fakear_http(array_merge(
            $this->stub_de_kapso_ok(),
            $this->stub_de_deepseek(['burbujas' => ['Hola, cómo estás'], 'razonamiento' => 'Saludo.'])
        ));

        /* El pipeline «Leads» como queda en producción (el seeder es idempotente). */
        (new PipelineLeadSeeder())->run();
    }

    // ---------------------------------------------------------------------------------------------
    // Ayudas
    // ---------------------------------------------------------------------------------------------

    /**
     * Pedido a una ruta `claude/*` con la clave de ingesta.
     *
     * @param string               $metodo GET o POST.
     * @param string               $uri    Ruta.
     * @param array<string, mixed> $datos  Query (GET) o cuerpo (POST).
     * @param bool                 $con_clave false = sin el header de la clave.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function pedir_a_claude(string $metodo, string $uri, array $datos = [], bool $con_clave = true)
    {
        $this->app['auth']->forgetGuards();

        /* `withHeaders` acumula entre pedidos del mismo test: se limpian para que «sin clave» sea de verdad sin clave. */
        $this->flushHeaders();
        $cabeceras = $con_clave ? ['X-Claude-Task-Key' => self::CLAVE] : [];

        if (strtoupper($metodo) === 'GET' && $datos !== []) {
            $uri  .= '?' . http_build_query($datos);
            $datos = [];
        }

        return $this->withHeaders($cabeceras)->json($metodo, $uri, $datos);
    }

    /**
     * Un teléfono nuevo con la forma `+549341555XXXX` (distinto en cada llamada).
     *
     * @return string
     */
    private function telefono_distinto(): string
    {
        $this->contador++;

        return '+54934155' . str_pad((string) (6000 + $this->contador), 5, '0', STR_PAD_LEFT);
    }

    /**
     * Crea un lead directo en la base con el estado dado.
     *
     * @param string $status Estado de `leads.status`.
     *
     * @return int Id del lead.
     */
    private function crear_lead_con_estado(string $status): int
    {
        $id = (int) DB::table('leads')->insertGetId([
            'uuid'         => (string) Str::uuid(),
            'contact_name' => 'Lead de prueba',
            'company_name' => 'Negocio de prueba',
            'phone'        => '5493415559999',
            'status'       => $status,
            'created_at'   => Carbon::now()->toDateTimeString(),
            'updated_at'   => Carbon::now()->toDateTimeString(),
        ]);

        return $id;
    }

    /**
     * Pone una tarjeta del lead en la etapa `stage_key` del pipeline «Leads».
     *
     * @param int    $lead_id   Id del lead.
     * @param string $stage_key Clave de la etapa (`interesados`, `cerrado`, `no_avanza`…).
     *
     * @return void
     */
    private function poner_tarjeta(int $lead_id, string $stage_key): void
    {
        $pipeline = Pipeline::query()->where('slug', 'lead')->first();
        $etapa    = PipelineStage::query()->where('pipeline_id', $pipeline->id)->where('stage_key', $stage_key)->first();

        DB::table('pipeline_opportunities')->insert([
            'pipeline_id'      => $pipeline->id,
            'stage_id'         => $etapa->id,
            'lead_id'          => $lead_id,
            'stage_entered_at' => Carbon::now()->toDateTimeString(),
            'created_at'       => Carbon::now()->toDateTimeString(),
            'updated_at'       => Carbon::now()->toDateTimeString(),
        ]);
    }

    /**
     * Un diagnóstico con teléfono propio (y lead opcional).
     *
     * @param array<string, mixed> $campos  Columnas del cuestionario que pisan.
     * @param int|null             $lead_id Lead vinculado.
     *
     * @return \App\Models\LeadCuestionario
     */
    private function diagnostico(array $campos = [], ?int $lead_id = null)
    {
        $cuestionario = $this->crear_cuestionario(array_merge(['telefono' => $this->telefono_distinto()], $campos));
        if ($lead_id !== null) {
            DB::table('lead_cuestionarios')->where('id', $cuestionario->id)->update(['lead_id' => $lead_id]);
        }

        return $cuestionario->fresh();
    }

    /**
     * Los diagnósticos que devolvió el listado, indexados por id.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta Respuesta del GET.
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
     * Ruta del POST de la sugerencia de seguimiento.
     *
     * @param int $id Id del diagnóstico.
     *
     * @return string
     */
    private function ruta_sugerencia(int $id): string
    {
        return '/api/claude/diagnosticos/' . $id . '/sugerencia';
    }

    /**
     * Filas de seguimiento de un diagnóstico.
     *
     * @param int $id Id del diagnóstico.
     *
     * @return \Illuminate\Support\Collection
     */
    private function filas_de_seguimiento(int $id)
    {
        return DB::table('diagnostico_sugerencias')->where('lead_cuestionario_id', $id)->where('origen', 'seguimiento')->orderBy('id')->get();
    }

    /**
     * Un diagnóstico con un entrante de hace 2 horas (para los POST).
     *
     * @return array{cuestionario: \App\Models\LeadCuestionario, entrante: int}
     */
    private function diagnostico_con_entrante(): array
    {
        $cuestionario = $this->diagnostico();
        $entrante     = $this->sembrar_mensaje(['chat_telefono' => $cuestionario->telefono, 'direccion' => 'in', 'cuerpo' => 'Hola, quiero una reunión el miércoles', 'sent_at' => Carbon::now()->subHours(2)]);

        return ['cuestionario' => $cuestionario, 'entrante' => $entrante];
    }

    // ---------------------------------------------------------------------------------------------
    // GET
    // ---------------------------------------------------------------------------------------------

    /**
     * Esperado de CA7: sin clave 401; con clave 200 con la hora de ahora en ART y su día.
     *
     * @return void
     */
    public function test_sin_clave_401_y_ahora_en_hora_argentina(): void
    {
        $this->pedir_a_claude('GET', self::RUTA_LISTADO, [], false)->assertStatus(401);

        $respuesta = $this->pedir_a_claude('GET', self::RUTA_LISTADO);
        $respuesta->assertStatus(200);
        $this->assertSame('2026-12-12T10:00:00-03:00', $respuesta->json('ahora'));
        $this->assertSame('sábado', $respuesta->json('ahora_dia'));
    }

    /**
     * Esperado de CA8: entran A, B, F y J; no C, D, E, G, H ni I (y con `dias=90` entra I).
     *
     * @return void
     */
    public function test_entran_solo_los_abiertos(): void
    {
        $a = $this->diagnostico();
        $b = $this->diagnostico(['resultado' => 'tibio'], $this->crear_lead_con_estado('calificado'));
        $c = $this->diagnostico([], $this->crear_lead_con_estado('cerrado_ganado'));
        $d = $this->diagnostico([], $this->crear_lead_con_estado('cerrado_perdido'));

        $lead_e = $this->crear_lead_con_estado('calificado');
        $this->poner_tarjeta($lead_e, 'cerrado');
        $e = $this->diagnostico([], $lead_e);

        $f = $this->diagnostico([], $this->crear_lead_con_estado('en_pausa'));
        $g = $this->diagnostico(['ensayo' => true]);
        $h = $this->diagnostico(['resultado' => 'descalificado']);
        $i = $this->diagnostico(['created_at' => Carbon::now()->subDays(70)]);

        $lead_j = $this->crear_lead_con_estado('calificado');
        $this->poner_tarjeta($lead_j, 'no_avanza');
        $this->poner_tarjeta($lead_j, 'interesados');
        $j = $this->diagnostico([], $lead_j);

        $respuesta = $this->pedir_a_claude('GET', self::RUTA_LISTADO, ['por_pagina' => 25]);
        $respuesta->assertStatus(200);
        $ids = array_keys($this->por_id($respuesta));

        foreach ([$a, $b, $f, $j] as $abierto) {
            $this->assertContains((int) $abierto->id, $ids, 'Tiene que estar abierto: ' . $abierto->id);
        }
        foreach ([$c, $d, $e, $g, $h, $i] as $cerrado) {
            $this->assertNotContains((int) $cerrado->id, $ids, 'No tiene que aparecer: ' . $cerrado->id);
        }

        $con_90 = $this->pedir_a_claude('GET', self::RUTA_LISTADO, ['dias' => 90, 'por_pagina' => 25]);
        $this->assertContains((int) $i->id, array_keys($this->por_id($con_90)), 'Con dias=90 entra el de 70 días.');
    }

    /**
     * Esperado de CA9: dos diagnósticos del mismo número escrito distinto (+549… y sin prefijo) dejan sólo el de id mayor.
     *
     * @return void
     */
    public function test_uno_por_telefono_el_mas_nuevo(): void
    {
        $viejo = $this->crear_cuestionario(['telefono' => '+5493415550101']);
        $nuevo = $this->crear_cuestionario(['telefono' => '3415550101']);

        $respuesta = $this->pedir_a_claude('GET', self::RUTA_LISTADO, ['por_pagina' => 25]);
        $ids       = array_keys($this->por_id($respuesta));

        $this->assertContains((int) $nuevo->id, $ids);
        $this->assertNotContains((int) $viejo->id, $ids);
    }

    /**
     * Esperado de CA10: el historial viene del más viejo al más nuevo con fecha ART, día, autor y si salió por WhatsApp Web; el último mensaje trae
     * las horas desde que pasó; los envíos `vencido` aparecen y los `cancelado` no.
     *
     * @return void
     */
    public function test_historial_con_fecha_dia_y_via(): void
    {
        $a        = $this->diagnostico();
        $telefono = $a->telefono;

        $primero = $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'in', 'origen' => 'cloud_api', 'cuerpo' => 'Hola, quiero ver el sistema', 'sent_at' => $this->a_las('2026-12-06 18:30:00')]);
        $segundo = $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Hola José! Cómo estás', 'sent_at' => $this->a_las('2026-12-07 09:00:00')]);
        $tercero = $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'out', 'origen' => 'cloud_api', 'cuerpo' => 'Quedamos el miércoles entonces', 'sent_at' => $this->a_las('2026-12-07 09:05:00')]);

        /* Un envío web `enviado` cuya burbuja es el texto del segundo mensaje: ese saliente salió por WhatsApp Web. */
        $this->sembrar_envio(['lead_cuestionario_id' => $a->id, 'chat_telefono' => $telefono, 'estado' => 'enviado', 'origen' => 'primer_contacto', 'burbujas' => ['Hola José! Cómo estás', 'Habla Martín de ComercioCity']]);
        $vencido   = $this->sembrar_envio(['lead_cuestionario_id' => $a->id, 'chat_telefono' => $telefono, 'estado' => 'vencido', 'origen' => 'primer_contacto']);
        $cancelado = $this->sembrar_envio(['lead_cuestionario_id' => $a->id, 'chat_telefono' => $telefono, 'estado' => 'cancelado']);

        $respuesta = $this->pedir_a_claude('GET', self::RUTA_LISTADO, ['id' => $a->id]);
        $respuesta->assertStatus(200);
        $diagnostico = $this->por_id($respuesta)[(int) $a->id];

        $mensajes = $diagnostico['mensajes'];
        $this->assertCount(3, $mensajes);
        $this->assertSame([$primero, $segundo, $tercero], array_map('intval', array_column($mensajes, 'id')));
        $this->assertSame(['2026-12-06T18:30:00-03:00', '2026-12-07T09:00:00-03:00', '2026-12-07T09:05:00-03:00'], array_column($mensajes, 'enviado_at'));
        $this->assertSame(['domingo', 'lunes', 'lunes'], array_column($mensajes, 'dia'));
        $this->assertSame(['contacto', 'martin', 'martin'], array_column($mensajes, 'autor'));
        $this->assertSame([false, true, false], array_column($mensajes, 'por_whatsapp_web'));

        $this->assertSame($tercero, (int) $diagnostico['ultimo_mensaje']['id']);
        $this->assertEqualsWithDelta(120.9, (float) $diagnostico['ultimo_mensaje']['horas_desde'], 0.1);
        $this->assertFalse($diagnostico['historial_truncado']);
        $this->assertSame(3, (int) $diagnostico['mensajes_total']);

        $pendientes = array_column($diagnostico['envios_pendientes'], 'estado', 'id');
        $this->assertSame('vencido', $pendientes[$vencido]);
        $this->assertArrayNotHasKey($cancelado, $pendientes, 'Un envío cancelado no es pendiente.');
    }

    /**
     * Esperado de CA11: con 305 mensajes llegan los 300 más nuevos y `historial_truncado`; el bloque del diagnóstico trae el lead, la reunión, las
     * respuestas legibles y la sugerencia vigente más nueva (o null).
     *
     * @return void
     */
    public function test_tope_de_300_y_bloque_del_diagnostico(): void
    {
        $a = $this->diagnostico();
        for ($i = 1; $i <= 305; $i++) {
            $this->sembrar_mensaje(['chat_telefono' => $a->telefono, 'direccion' => $i % 2 === 0 ? 'out' : 'in', 'cuerpo' => 'm-' . $i, 'sent_at' => Carbon::now()->subMinutes(400 - $i)]);
        }

        $lead_b = $this->crear_lead_con_estado('calificado');
        $b      = $this->diagnostico(['resultado' => 'tibio', 'reunion_estado' => 'a_coordinar', 'reunion_texto' => 'miércoles 16/12 a la mañana'], $lead_b);
        $this->sembrar_sugerencia(['lead_cuestionario_id' => $b->id, 'chat_telefono' => $b->telefono, 'estado' => 'reemplazada', 'burbujas' => ['vieja']]);
        $vigente = $this->sembrar_sugerencia(['lead_cuestionario_id' => $b->id, 'chat_telefono' => $b->telefono, 'estado' => 'lista', 'burbujas' => ['nueva']]);

        $listado = $this->pedir_a_claude('GET', self::RUTA_LISTADO, ['por_pagina' => 25]);
        $listado->assertStatus(200);
        $mapa = $this->por_id($listado);

        $grande = $mapa[(int) $a->id];
        $this->assertCount(300, $grande['mensajes']);
        $this->assertTrue($grande['historial_truncado']);
        $this->assertSame('m-6', $grande['mensajes'][0]['texto']);
        $this->assertSame('m-305', $grande['mensajes'][299]['texto']);
        $this->assertNull($grande['sugerencia_vigente']);

        $bloque = $mapa[(int) $b->id];
        $this->assertSame('calificado', $bloque['lead']['estado']);
        $this->assertNotSame('', (string) $bloque['lead']['estado_label']);
        $this->assertSame('a_coordinar', $bloque['reunion']['estado']);
        $this->assertSame('miércoles 16/12 a la mañana', $bloque['reunion']['texto']);
        $this->assertSame(CuestionarioCatalogo::respuestas_legibles($b->respuestas), $bloque['respuestas']);
        $this->assertSame($vigente, (int) $bloque['sugerencia_vigente']['id']);
    }

    // ---------------------------------------------------------------------------------------------
    // POST
    // ---------------------------------------------------------------------------------------------

    /**
     * Esperado de CA12: el POST deja una sugerencia `seguimiento` `lista` (reemplazando la automática), arma el razonamiento exacto, NO avisa por push (ronda 2) y
     * no manda nada; la conversación del admin la devuelve con origen `seguimiento`.
     *
     * @return void
     */
    public function test_registra_la_sugerencia_de_seguimiento(): void
    {
        $caso         = $this->diagnostico_con_entrante();
        $a            = $caso['cuestionario'];
        $automatica   = $this->sembrar_sugerencia(['lead_cuestionario_id' => $a->id, 'chat_telefono' => $a->telefono, 'origen' => 'automatica', 'estado' => 'lista']);
        $envios_antes = DB::table('whatsapp_web_envios')->count();

        $respuesta = $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $a->id), [
            'burbujas'     => ['Hola José! Cómo estás', 'Te recuerdo la reunión de mañana a las 10 con Lucas'],
            'motivo'       => 'recordar reunión de mañana',
            'razonamiento' => 'Pidió el miércoles y no confirmó.',
            'enviar_desde' => '2026-12-15 18:00',
        ]);

        $respuesta->assertStatus(201);
        $this->assertFalse($respuesta->json('ya_existia'));

        $filas = $this->filas_de_seguimiento((int) $a->id);
        $this->assertCount(1, $filas);
        $fila = $filas[0];
        $this->assertSame('lista', $fila->estado);
        $this->assertSame(['Hola José! Cómo estás', 'Te recuerdo la reunión de mañana a las 10 con Lucas'], json_decode((string) $fila->burbujas, true));
        $this->assertSame('Seguimiento: recordar reunión de mañana. Mandalo el martes 15/12 a las 18:00. Pidió el miércoles y no confirmó.', $fila->razonamiento);
        $this->assertSame($caso['entrante'], (int) $fila->responde_a_mensaje_id);
        $this->assertSame('reemplazada', DB::table('diagnostico_sugerencias')->where('id', $automatica)->value('estado'));
        /* Ronda 2 (R2-2): el seguimiento NO avisa por push: la sugerencia se ve recién cuando Lucas la pide. */
        $this->assertNull($fila->push_enviado_at);
        $this->assertCount(0, $this->push_enviados);

        $this->assertCount(0, $this->pedidos_a_kapso(), 'Nunca envía nada.');
        $this->assertSame($envios_antes, DB::table('whatsapp_web_envios')->count(), 'Ni siquiera encola un envío web.');

        $conversacion = $this->pedir_como_admin($this->lucas, 'GET', $this->ruta_conversacion((int) $a->id));
        $conversacion->assertStatus(200);
        $this->assertNull($conversacion->json('sugerencia'), 'Ronda 2 (R2-2): el seguimiento no es la sugerencia vigente de la conversación.');
    }

    /**
     * Ronda 3: una sugerencia `manual` `lista` (la que Lucas pidió con el botón) sigue vigente cuando Claude registra un seguimiento: sólo la usa,
     * la descarta o pide otra. La `automatica` sí pasa a `reemplazada`.
     *
     * @return void
     */
    public function test_el_seguimiento_no_reemplaza_la_manual_que_pidio_lucas(): void
    {
        $caso   = $this->diagnostico_con_entrante();
        $a      = $caso['cuestionario'];
        $manual = $this->sembrar_sugerencia(['lead_cuestionario_id' => $a->id, 'chat_telefono' => $a->telefono, 'origen' => 'manual', 'estado' => 'lista']);

        $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $a->id), ['burbujas' => ['Hola, te recuerdo la reunión'], 'motivo' => 'recordar reunión'])->assertStatus(201);

        $this->assertSame('lista', DB::table('diagnostico_sugerencias')->where('id', $manual)->value('estado'), 'El seguimiento no puede reemplazar la manual de Lucas.');

        $conversacion = $this->pedir_como_admin($this->lucas, 'GET', $this->ruta_conversacion((int) $a->id));
        $conversacion->assertStatus(200);
        $this->assertSame($manual, (int) $conversacion->json('sugerencia.id'), 'La conversación sigue mostrando la manual.');
        $this->assertSame('lista', $conversacion->json('sugerencia.estado'));
    }

    /**
     * Esperado de CA13: repetir el mismo POST el mismo día es idempotente (200, `ya_existia`, una fila y un push); otras burbujas reemplazan.
     *
     * @return void
     */
    public function test_idempotente_en_el_dia(): void
    {
        $a      = $this->diagnostico_con_entrante()['cuestionario'];
        $cuerpo = ['burbujas' => ['Hola José, cómo estás'], 'motivo' => 'pedir confirmación'];

        $primero = $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $a->id), $cuerpo);
        $primero->assertStatus(201);

        $segundo = $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $a->id), $cuerpo);
        $segundo->assertStatus(200);
        $this->assertTrue($segundo->json('ya_existia'));
        $this->assertSame($primero->json('sugerencia.id'), $segundo->json('sugerencia.id'));
        $this->assertCount(1, $this->filas_de_seguimiento((int) $a->id));
        $this->assertCount(0, $this->push_enviados, 'Ronda 2 (R2-2): el seguimiento no manda push.');

        $otras = $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $a->id), ['burbujas' => ['Otra cosa distinta'], 'motivo' => 'pedir confirmación']);
        $otras->assertStatus(201);
        $this->assertSame('reemplazada', DB::table('diagnostico_sugerencias')->where('id', $primero->json('sugerencia.id'))->value('estado'));
    }

    /**
     * Esperado de CA14: validación (422 `datos_invalidos` con `errores`), 404 `diagnostico_inexistente` (inexistente o ensayo) y 401 sin clave.
     *
     * @return void
     */
    public function test_validacion_404_y_401(): void
    {
        $a    = $this->diagnostico_con_entrante()['cuestionario'];
        $ruta = $this->ruta_sugerencia((int) $a->id);

        $casos = [
            'sin burbujas'     => [['motivo' => 'x'], 'burbujas'],
            'seis burbujas'    => [['burbujas' => ['a', 'b', 'c', 'd', 'e', 'f'], 'motivo' => 'x'], 'burbujas'],
            'burbuja en blanco' => [['burbujas' => ['   '], 'motivo' => 'x'], 'burbujas'],
            'burbuja enorme'   => [['burbujas' => [str_repeat('a', 4097)], 'motivo' => 'x'], 'burbujas'],
            'sin motivo'       => [['burbujas' => ['Hola']], 'motivo'],
        ];
        foreach ($casos as $descripcion => $caso) {
            $respuesta = $this->pedir_a_claude('POST', $ruta, $caso[0]);
            $respuesta->assertStatus(422);
            $this->assertSame('datos_invalidos', $respuesta->json('code'), $descripcion);
            $this->assertArrayHasKey($caso[1], (array) $respuesta->json('errores'), $descripcion);
        }
        $this->assertCount(0, $this->filas_de_seguimiento((int) $a->id), 'Ninguna fila creada.');

        $valido = ['burbujas' => ['Hola'], 'motivo' => 'x'];
        $inexistente = $this->pedir_a_claude('POST', $this->ruta_sugerencia(99999999), $valido);
        $inexistente->assertStatus(404);
        $this->assertSame('diagnostico_inexistente', $inexistente->json('code'));

        $ensayo = $this->diagnostico(['ensayo' => true]);
        $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $ensayo->id), $valido)->assertStatus(404);

        $this->pedir_a_claude('POST', $ruta, $valido, false)->assertStatus(401);
    }

    /**
     * Esperado de CA15: con `ultimo_mensaje_id` viejo es 409 `conversacion_cambio` (sin fila nueva, la `lista` previa sigue); con el correcto, 201.
     *
     * @return void
     */
    public function test_409_si_la_conversacion_cambio(): void
    {
        $caso     = $this->diagnostico_con_entrante();
        $a        = $caso['cuestionario'];
        $ultimo   = $this->sembrar_mensaje(['chat_telefono' => $a->telefono, 'direccion' => 'in', 'cuerpo' => 'Ah, y otra cosa', 'sent_at' => Carbon::now()->subMinutes(20)]);
        $previa   = $this->sembrar_sugerencia(['lead_cuestionario_id' => $a->id, 'chat_telefono' => $a->telefono, 'estado' => 'lista']);
        $cuerpo   = ['burbujas' => ['Hola'], 'motivo' => 'x'];

        $viejo = $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $a->id), array_merge($cuerpo, ['ultimo_mensaje_id' => $caso['entrante']]));
        $viejo->assertStatus(409);
        $this->assertSame('conversacion_cambio', $viejo->json('code'));
        $this->assertSame($ultimo, (int) $viejo->json('ultimo_mensaje_id'));
        $this->assertCount(0, $this->filas_de_seguimiento((int) $a->id));
        $this->assertSame('lista', DB::table('diagnostico_sugerencias')->where('id', $previa)->value('estado'));

        $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $a->id), array_merge($cuerpo, ['ultimo_mensaje_id' => $ultimo]))->assertStatus(201);
    }

    /**
     * Esperado de CA16: las advertencias del servidor (presentarse como Lucas, precio fuera de lista) también valen para el seguimiento.
     *
     * @return void
     */
    public function test_advertencias_del_seguimiento(): void
    {
        $a = $this->diagnostico_con_entrante()['cuestionario'];

        $respuesta = $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $a->id), ['burbujas' => ['Habla Lucas de ComercioCity', 'Sale USD 900 por mes'], 'motivo' => 'x']);
        $respuesta->assertStatus(201);

        $codigos = array_column((array) $respuesta->json('sugerencia.advertencias'), 'codigo');
        $this->assertContains('se_presenta_como_lucas', $codigos);
        $this->assertContains('precio_fuera_de_lista', $codigos);
    }

    /**
     * Esperado de CA17: el comando de cada minuto no pisa la sugerencia de seguimiento (no llama a la IA); un entrante nuevo sí genera una automática
     * que la reemplaza.
     *
     * @return void
     */
    public function test_el_comando_no_pisa_el_seguimiento_y_una_respuesta_nueva_si(): void
    {
        $caso = $this->diagnostico_con_entrante();
        $a    = $caso['cuestionario'];

        $this->pedir_a_claude('POST', $this->ruta_sugerencia((int) $a->id), ['burbujas' => ['Hola'], 'motivo' => 'x'])->assertStatus(201);
        $seguimiento = $this->filas_de_seguimiento((int) $a->id)[0];

        Artisan::call('diagnostico:sugerir-respuestas');
        $this->assertCount(0, $this->pedidos_a_deepseek(), 'El comando no vuelve a sugerir sobre el mismo entrante.');
        $this->assertSame('lista', DB::table('diagnostico_sugerencias')->where('id', $seguimiento->id)->value('estado'));

        /* Entra un mensaje nuevo del lead: ahora sí corresponde una automática. */
        $this->sembrar_mensaje(['chat_telefono' => $a->telefono, 'direccion' => 'in', 'cuerpo' => 'Perdón, ahora sí confirmo', 'sent_at' => Carbon::now()->subMinutes(2)]);
        Artisan::call('diagnostico:sugerir-respuestas');

        $this->assertCount(1, $this->pedidos_a_deepseek());
        $this->assertSame('reemplazada', DB::table('diagnostico_sugerencias')->where('id', $seguimiento->id)->value('estado'));
        $automatica = DB::table('diagnostico_sugerencias')->where('lead_cuestionario_id', $a->id)->where('origen', 'automatica')->where('estado', 'lista')->first();
        $this->assertNotNull($automatica);
    }

    // ---------------------------------------------------------------------------------------------
    // Catálogo
    // ---------------------------------------------------------------------------------------------

    /**
     * Esperado de CA18: el catálogo describe las dos rutas nuevas (el POST escribe, con frenos y parámetros obligatorios).
     *
     * @return void
     */
    public function test_las_rutas_nuevas_estan_en_el_catalogo(): void
    {
        $get  = 'GET api/claude/diagnosticos/seguimiento';
        $post = 'POST api/claude/diagnosticos/{id}/sugerencia';

        $respuesta = $this->pedir_a_claude('GET', '/api/claude/catalog');
        $respuesta->assertStatus(200);

        $sin_describir = (array) $respuesta->json('salud_del_catalogo.sin_descripcion');
        $this->assertNotContains($get, $sin_describir);
        $this->assertNotContains($post, $sin_describir);

        $entradas = (array) config('claude_catalog.endpoints');
        $this->assertArrayHasKey($post, $entradas, 'El POST está en config/claude_catalog.php.');
        $this->assertTrue($entradas[$post]['escribe']);
        $this->assertNotEmpty($entradas[$post]['frenos']);

        $obligatorios = [];
        foreach ((array) $entradas[$post]['parametros'] as $parametro) {
            if (! empty($parametro['obligatorio'])) {
                $obligatorios[] = $parametro['nombre'];
            }
        }
        $this->assertContains('burbujas', $obligatorios);
        $this->assertContains('motivo', $obligatorios);
    }
}
