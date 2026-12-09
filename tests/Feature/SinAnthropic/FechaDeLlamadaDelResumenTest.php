<?php

namespace Tests\Feature\SinAnthropic;

use App\Models\Lead;
use App\Models\LeadCall;
use App\Services\CallSummaryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\TestCase;

/**
 * Ajuste 4 de `producto-sin-anthropic` (informe de calidad real, fila «Resumen de llamada»): el modelo inventó
 * `fecha_llamada` («2026-05-13») porque la transcripción no trae fecha. Ahora la fecha real de la llamada
 * (la de `LeadCall`) viaja como dato explícito en el contenido del usuario y lo que devuelve el modelo se valida
 * contra ella: si no coincide o no hay fecha real, no se confía en lo que dijo el modelo.
 *
 * Todo con datos FICTICIOS y respuestas simuladas (cero llamadas reales).
 */
class FechaDeLlamadaDelResumenTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave falsa de DeepSeek. */
    const CLAVE = 'sk-deepseek-fecha-0001';

    /** Transcripción ficticia SIN fecha (como la que devuelve Recall). */
    const TRANSCRIPCION = 'Tommy: Hola Marta. Marta: Hola, tengo una ferretería y quiero ordenar el stock.';

    /**
     * Cada test arranca con DeepSeek configurado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'  => self::CLAVE,
            'services.deepseek.base_url' => 'https://api.deepseek.com/anthropic',
        ]);
    }

    /**
     * Vacía las listas del freno aunque un test se corte.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        HttpFactorySinSalida::vaciar();

        parent::tearDown();
    }

    /**
     * El JSON medido (fecha inventada por el modelo, 2026-05-13) se corrige a la fecha real de la llamada,
     * y el resto del resumen queda intacto.
     *
     * @return void
     */
    public function test_la_fecha_inventada_por_el_modelo_se_corrige_con_la_de_la_llamada(): void
    {
        $this->simular_respuesta($this->resumen_con_fecha('2026-05-13'));

        $llamada  = $this->crear_llamada('2026-12-04 15:30:00');
        $obtenido = $this->extraer($llamada);

        $this->assertSame('2026-12-04', $obtenido['fecha_llamada']);
        $this->assertSame(400, $obtenido['precio_acordado']['licencia_usd']);
        $this->assertSame('A', $obtenido['escenario_cierre']);
        $this->assertSame(self::TRANSCRIPCION, $obtenido['transcripcion_completa']);
    }

    /**
     * Si el modelo devuelve la fecha correcta, se respeta tal cual.
     *
     * @return void
     */
    public function test_la_fecha_correcta_del_modelo_se_respeta(): void
    {
        $this->simular_respuesta($this->resumen_con_fecha('2026-12-04'));

        $obtenido = $this->extraer($this->crear_llamada('2026-12-04 15:30:00'));

        $this->assertSame('2026-12-04', $obtenido['fecha_llamada']);
    }

    /**
     * Si la llamada fue agendada pero no tiene `started_at`, vale la fecha agendada.
     *
     * @return void
     */
    public function test_sin_started_at_vale_la_fecha_agendada(): void
    {
        $this->simular_respuesta($this->resumen_con_fecha('2026-05-13'));

        $obtenido = $this->extraer($this->crear_llamada(null, '2026-12-07 10:00:00'));

        $this->assertSame('2026-12-07', $obtenido['fecha_llamada']);
    }

    /**
     * Sin fecha en la llamada (ni iniciada ni agendada), la fecha inventada se descarta: queda null, y la clave
     * sigue estando (el contrato de salida no cambia).
     *
     * @return void
     */
    public function test_sin_fecha_de_llamada_la_fecha_queda_en_null(): void
    {
        $this->simular_respuesta($this->resumen_con_fecha('2026-05-13'));

        $obtenido = $this->extraer($this->crear_llamada(null, null));

        $this->assertArrayHasKey('fecha_llamada', $obtenido);
        $this->assertNull($obtenido['fecha_llamada']);
    }

    /**
     * Sin llamada a mano (quien invoca el método sólo con el lead), tampoco se confía en la fecha del modelo.
     *
     * @return void
     */
    public function test_sin_llamada_la_fecha_queda_en_null(): void
    {
        $this->simular_respuesta($this->resumen_con_fecha('2026-05-13'));

        $obtenido = $this->invocar(app(CallSummaryService::class), 'extract_summary_from_transcript', [$this->crear_lead(), self::TRANSCRIPCION]);

        $this->assertNull($obtenido['fecha_llamada']);
    }

    /**
     * Si el modelo omite la clave, igual sale con la fecha real (el contrato siempre trae `fecha_llamada`).
     *
     * @return void
     */
    public function test_si_el_modelo_omite_la_fecha_se_completa_con_la_real(): void
    {
        $resumen = $this->resumen_con_fecha('2026-05-13');
        unset($resumen['fecha_llamada']);
        $this->simular_respuesta($resumen);

        $obtenido = $this->extraer($this->crear_llamada('2026-12-04 15:30:00'));

        $this->assertSame('2026-12-04', $obtenido['fecha_llamada']);
    }

    /**
     * La fecha real viaja como dato explícito en el contenido del usuario (no en el system prompt), y sin fecha
     * se le dice al modelo que no la invente. El perfil sigue siendo Pro con razonamiento.
     *
     * @return void
     */
    public function test_la_fecha_real_viaja_en_el_contenido_del_usuario(): void
    {
        $this->simular_respuesta($this->resumen_con_fecha('2026-12-04'));
        $this->extraer($this->crear_llamada('2026-12-04 15:30:00'));

        $pedidos = $this->pedidos_a_deepseek();
        $this->assertCount(1, $pedidos);
        $cuerpo = $pedidos[0]->data();

        $contenido = json_encode($cuerpo['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('2026-12-04', $contenido, 'La fecha real tiene que ir en los mensajes del usuario.');
        $this->assertStringContainsString(self::TRANSCRIPCION, $contenido, 'La transcripción sigue yendo completa.');
        $this->assertSame('deepseek-v4-pro', $cuerpo['model'], 'El perfil Pro no cambia.');
        $this->assertSame('enabled', $cuerpo['thinking']['type']);
        $this->assertGreaterThanOrEqual(8000, $cuerpo['max_tokens']);

        /* Sin fecha: el mensaje dice que no la hay y que no se invente. */
        Http::fake(['api.deepseek.com/*' => Http::response($this->respuesta_de_texto(json_encode($this->resumen_con_fecha('2026-05-13'))), 200)]);
        $this->extraer($this->crear_llamada(null, null));

        $ultimo = array_values(array_slice($this->pedidos_a_deepseek(), -1))[0]->data();
        $this->assertStringContainsString('null', json_encode($ultimo['messages'], JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('2026-12-04', json_encode($ultimo['messages'], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Con DeepSeek fallando (500) el resumen sigue siendo null y no sale ningún pedido a Anthropic, aunque venga la
     * llamada con fecha.
     *
     * @return void
     */
    public function test_con_deepseek_fallando_no_sale_ninguna_llamada_a_anthropic(): void
    {
        config([
            'services.anthropic'         => ['api_key' => 'sk-ant-antigua-0001', 'model' => 'claude-sonnet-4-20250514', 'ca_bundle' => null, 'verify_ssl' => true],
            'services.lead_ai.proveedor' => 'anthropic',
        ]);

        Http::fake([
            'api.deepseek.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal error']], 500),
            '*'                  => Http::response(['ok' => true], 200),
        ]);

        $obtenido = $this->extraer($this->crear_llamada('2026-12-04 15:30:00'));

        $this->assertNull($obtenido);
        $this->assertNotEmpty($this->pedidos_a_deepseek());

        $anthropic = [];
        foreach (Http::recorded() as $par) {
            if (stripos($par[0]->url(), 'anthropic.com') !== false) {
                $anthropic[] = $par[0]->url();
            }
        }
        foreach (HttpFactorySinSalida::frenados() as $frenado) {
            if (stripos($frenado, 'anthropic.com') !== false) {
                $anthropic[] = $frenado;
            }
        }
        $this->assertSame([], $anthropic);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ayudas
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * El JSON del resumen tal como lo midió el informe (datos ficticios), con la fecha que se le indique.
     *
     * @param string $fecha Fecha que devuelve el modelo.
     *
     * @return array
     */
    private function resumen_con_fecha(string $fecha): array
    {
        return [
            'fecha_llamada'             => $fecha,
            'duracion_minutos'          => 20,
            'resumen_general'           => 'Marta tiene una ferretería y quiere ordenar el stock.',
            'lo_que_planteo_el_lead'    => 'No sabe cuánto stock tiene.',
            'puntos_de_dolor'           => ['stock descontrolado'],
            'sugerencias_del_closer'    => ['Mostrar el control de stock'],
            'precio_acordado'           => ['licencia_usd' => 400, 'mensualidad_usd' => 45, 'nota' => ''],
            'modificaciones_requeridas' => [],
            'modulos_de_interes'        => ['stock'],
            'personas_adicionales'      => [['nombre' => 'Marta', 'telefono' => '5491100000000', 'rol' => 'socia']],
            'escenario_cierre'          => 'A',
            'proximo_paso'              => 'Enviar la propuesta.',
        ];
    }

    /**
     * Simula la respuesta de DeepSeek con ese resumen (y bloquea cualquier otro host).
     *
     * @param array $resumen Resumen que devuelve el modelo.
     *
     * @return void
     */
    private function simular_respuesta(array $resumen): void
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response($this->respuesta_de_texto(json_encode($resumen, JSON_UNESCAPED_UNICODE)), 200),
            '*'                  => Http::response(['ok' => true], 200),
        ]);
    }

    /**
     * Respuesta de texto en el formato de mensajes de DeepSeek.
     *
     * @param string $texto Texto de la respuesta.
     *
     * @return array
     */
    private function respuesta_de_texto(string $texto): array
    {
        return [
            'type'        => 'message',
            'role'        => 'assistant',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
        ];
    }

    /**
     * Invoca el método protegido del servicio pasándole la llamada.
     *
     * @param LeadCall $llamada Llamada del lead.
     *
     * @return array|null
     */
    private function extraer(LeadCall $llamada): ?array
    {
        return $this->invocar(app(CallSummaryService::class), 'extract_summary_from_transcript', [$llamada->lead, self::TRANSCRIPCION, $llamada]);
    }

    /**
     * Pedidos que salieron hacia DeepSeek.
     *
     * @return array<int, Request>
     */
    private function pedidos_a_deepseek(): array
    {
        $pedidos = [];
        foreach (Http::recorded(function (Request $request) {
            return strpos((string) parse_url($request->url(), PHP_URL_HOST), 'deepseek.com') !== false;
        }) as $par) {
            $pedidos[] = $par[0];
        }

        return $pedidos;
    }

    /**
     * Llama a un método no público.
     *
     * @param object $objeto Objeto.
     * @param string $metodo Método.
     * @param array  $args   Argumentos.
     *
     * @return mixed
     */
    private function invocar($objeto, string $metodo, array $args)
    {
        $reflexion = new ReflectionMethod($objeto, $metodo);
        $reflexion->setAccessible(true);

        return $reflexion->invokeArgs($objeto, $args);
    }

    /**
     * Lead mínimo.
     *
     * @return Lead
     */
    private function crear_lead(): Lead
    {
        $lead               = new Lead();
        $lead->uuid         = (string) Str::uuid();
        $lead->contact_name = 'Lead de prueba';
        $lead->company_name = 'Ferretería de prueba';
        $lead->status       = 'calificado';
        $lead->save();

        return $lead->refresh();
    }

    /**
     * Llamada del lead con las fechas indicadas (hora de Buenos Aires).
     *
     * @param string|null $started_at   Inicio efectivo.
     * @param string|null $scheduled_at Fecha agendada.
     *
     * @return LeadCall
     */
    private function crear_llamada(?string $started_at, ?string $scheduled_at = null): LeadCall
    {
        $lead = $this->crear_lead();

        $llamada = LeadCall::create([
            'lead_id'      => $lead->id,
            'estado'       => 'pendiente',
            'started_at'   => $started_at,
            'scheduled_at' => $scheduled_at,
        ]);

        return $llamada->refresh();
    }
}
