<?php

namespace Tests\Feature\SinAnthropic;

use App\Console\Commands\GenerateDemoSummary;
use App\Http\Controllers\LeadController;
use App\Models\AiSystemPrompt;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\RecursosPregunta;
use App\Models\RecursosUsuario;
use App\Models\RecursosVideo;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\SyncedGithubFile;
use App\Services\CallSummaryService;
use App\Services\CloserFollowupService;
use App\Services\DeepSeekClient;
use App\Services\EcommerceImplementationConversationService;
use App\Services\ImplementationAiInterpreter;
use App\Services\ImplementationConversationService;
use App\Services\LeadAiService;
use App\Services\LeadCompromisoIaService;
use App\Services\LeadRecoveryReasonService;
use App\Services\LeadReminderComposer;
use App\Services\ProbadorDeClaves;
use App\Services\RecursosBorradorService;
use App\Services\SistemaQueryService;
use App\Services\SubdomainSuggestionService;
use App\Services\SupportAiSuggestionService;
use App\Services\WhatsappProtocolService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\TestCase;

/**
 * CA2 y CA4c de `producto-sin-anthropic` para admin-api: TODOS los flujos de IA del admin (A1-A16 del
 * inventario) hablan sólo con DeepSeek, con el modelo y el razonamiento que corresponden, y cuando DeepSeek
 * falla de cualquier forma terminan en su estado de error de siempre SIN pedirle nada a Anthropic.
 *
 * 🔴 Qué se mide (por cada flujo):
 *  - `test_cada_flujo_usa_el_modelo_que_corresponde`: con DeepSeek andando, el pedido va a la URL de DeepSeek
 *    con `Authorization: Bearer`, sin los headers de Anthropic, con el modelo del flujo (el resumen de llamada
 *    es Pro, con razonamiento; todo lo demás Flash sin razonamiento).
 *  - `test_resumen_de_llamada_usa_pro`: el caso Pro, mirado en detalle.
 *  - `test_si_deepseek_falla_el_flujo_degrada_y_no_llama_a_anthropic`: flujo × falla (timeout, 429, 500, 503,
 *    cuerpo vacío, JSON inválido, reintentos agotados, sin clave) × configuración (la de hoy y la ANTIGUA, con
 *    `ANTHROPIC_API_KEY` y `LEAD_AI_PROVEEDOR=anthropic` cargados) → cero pedidos a un host de Anthropic.
 *
 * Los hosts de Anthropic se miran de dos maneras: lo que quedó en `Http::recorded()` (un fake lo atendió) y lo
 * que el freno de `HttpFactorySinSalida` anotó como frenado (nadie lo atendía o el freno lo cortó).
 */
class FlujosDelAdminSinAnthropicTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave falsa de DeepSeek de estos tests. */
    const CLAVE_DEEPSEEK = 'sk-deepseek-prueba-0001';

    /** Clave falsa (ANTIGUA) de Anthropic: ya no debería leerse en ninguna parte. */
    const CLAVE_ANTIGUA = 'sk-ant-antigua-0001';

    /** Modelo Flash por defecto (config/ia_precios.php y config de empresa-api: `deepseek-flash`). */
    const FLASH = 'deepseek-flash';

    /** Modelo Pro por defecto (`deepseek-v4-pro`). */
    const PRO = 'deepseek-v4-pro';

    /**
     * Las fallas de DeepSeek que se simulan.
     *
     * @var array<int, string>
     */
    const FALLAS = ['timeout', 'http_429', 'http_500', 'http_503', 'vacio', 'json_invalido', 'agotados', 'sin_clave'];

    /**
     * Cada test arranca con DeepSeek configurado y sin ningún rastro de la configuración de Anthropic.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'  => self::CLAVE_DEEPSEEK,
            'services.deepseek.base_url' => 'https://api.deepseek.com/anthropic',
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Proveedores de datos
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Los flujos del admin (A1-A16), con el modelo que tiene que usar cada uno.
     * El probador de claves (A16) no manda un modelo y va aparte.
     *
     * @return array<string, string>
     */
    public static function flujos_con_modelo(): array
    {
        return [
            'agente_de_leads'             => self::FLASH,
            'compromisos_de_leads'        => self::FLASH,
            'recordatorio_de_demo'        => self::FLASH,
            'resumen_de_llamada'          => self::PRO,
            'seguimiento_del_closer'      => self::FLASH,
            'sugerencia_de_soporte'       => self::FLASH,
            'empleados_de_implementacion' => self::FLASH,
            'clasificacion_de_archivos'   => self::FLASH,
            'interprete_de_respuestas'    => self::FLASH,
            'logo_de_la_tienda'           => self::FLASH,
            'subdominio_sugerido'         => self::FLASH,
            'consulta_al_sistema'         => self::FLASH,
            'motivo_de_recuperacion'      => self::FLASH,
            'borrador_de_recursos'        => self::FLASH,
            'resumen_de_demo_comando'     => self::FLASH,
            'resumen_de_demo_manual'      => self::FLASH,
        ];
    }

    /**
     * Data provider del modelo por flujo.
     *
     * @return array<string, array<int, string>>
     */
    public static function proveedor_de_modelos(): array
    {
        $casos = [];
        foreach (self::flujos_con_modelo() as $flujo => $modelo) {
            $casos[$flujo] = [$flujo, $modelo];
        }

        return $casos;
    }

    /**
     * Data provider flujo × falla × configuración (la de hoy / la antigua).
     *
     * @return array<string, array<int, mixed>>
     */
    public static function proveedor_de_fallas(): array
    {
        $casos = [];

        $flujos = array_keys(self::flujos_con_modelo());
        $flujos[] = 'probador_de_claves';

        foreach ($flujos as $flujo) {
            foreach (self::FALLAS as $falla) {
                /* El probador de claves sólo mira el código HTTP (GET /models): un cuerpo vacío o roto no lo afecta. */
                if ($flujo === 'probador_de_claves' && in_array($falla, ['vacio', 'json_invalido'], true)) {
                    continue;
                }

                foreach ([false, true] as $antigua) {
                    $casos[$flujo . ' · ' . $falla . ($antigua ? ' · config antigua' : '')] = [$flujo, $falla, $antigua];
                }
            }
        }

        return $casos;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // CA2 — el modelo y el razonamiento de cada flujo
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Con DeepSeek andando, cada flujo le pega a DeepSeek (Bearer, sin los headers de Anthropic) con su modelo.
     *
     * @dataProvider proveedor_de_modelos
     *
     * @param string $flujo  Nombre del flujo.
     * @param string $modelo Modelo esperado.
     *
     * @return void
     */
    public function test_cada_flujo_usa_el_modelo_que_corresponde(string $flujo, string $modelo): void
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response($this->respuesta_de_texto('{"value": true}'), 200),
            '*'                  => Http::response(['ok' => true], 200),
        ]);

        try {
            $this->correr($flujo);
            $intentos_a_anthropic = $this->intentos_a_anthropic();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        $this->assertSame([], $intentos_a_anthropic, "El flujo {$flujo} le pegó a Anthropic.");

        $pedidos = $this->pedidos_a_deepseek();
        $this->assertNotEmpty($pedidos, "El flujo {$flujo} no le pegó a DeepSeek.");

        foreach ($pedidos as $pedido) {
            $cuerpo = $pedido->data();

            $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', $pedido->url());
            $this->assertSame(['Bearer ' . self::CLAVE_DEEPSEEK], $pedido->header('Authorization'), 'La clave viaja como Bearer.');
            $this->assertFalse($pedido->hasHeader('x-api-key'), 'No viaja el header de Anthropic x-api-key.');
            $this->assertFalse($pedido->hasHeader('anthropic-version'), 'No viaja anthropic-version.');
            $this->assertFalse($pedido->hasHeader('anthropic-beta'), 'No viaja anthropic-beta.');
            $this->assertSame($modelo, $cuerpo['model'], "Modelo del flujo {$flujo}.");
            $this->assertArrayHasKey('thinking', $cuerpo, 'El razonamiento se manda explícito en todos los pedidos.');
            $this->assertSame($modelo === self::PRO ? 'enabled' : 'disabled', $cuerpo['thinking']['type'], "Razonamiento del flujo {$flujo}.");
        }
    }

    /**
     * A4: el resumen de una llamada del closer es de DeepSeek Pro (análisis de una transcripción larga, sin
     * imágenes, donde un error cuesta caro) con razonamiento prendido y un techo de tokens que lo cubre.
     *
     * @return void
     */
    public function test_resumen_de_llamada_usa_pro(): void
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response($this->respuesta_de_texto('{"resumen_general":"Charlaron del stock","puntos_de_dolor":["stock"]}'), 200),
            '*'                  => Http::response(['ok' => true], 200),
        ]);

        $resumen = $this->invocar(app(CallSummaryService::class), 'extract_summary_from_transcript', [$this->crear_lead(), 'Tommy: hola. Lead: hola, tengo un problema de stock.']);

        $this->assertIsArray($resumen);
        $this->assertSame('Charlaron del stock', $resumen['resumen_general']);

        $pedidos = $this->pedidos_a_deepseek();
        $this->assertCount(1, $pedidos);

        $cuerpo = $pedidos[0]->data();
        $this->assertSame(self::PRO, $cuerpo['model']);
        $this->assertSame('enabled', $cuerpo['thinking']['type']);
        $this->assertGreaterThanOrEqual(8000, $cuerpo['max_tokens'], 'Con razonamiento, los tokens de pensar cuentan contra max_tokens.');
        $this->assertSame([], $this->intentos_a_anthropic());
    }

    // ─────────────────────────────────────────────────────────────────────────
    // CA4c — DeepSeek falla de cada forma: el flujo degrada y Anthropic no se toca
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * El corazón de la prueba negativa: DeepSeek falla de la forma `$falla` y el flujo termina en su estado de
     * error de siempre, con CERO pedidos a Anthropic (con la config de hoy y con la antigua).
     *
     * @dataProvider proveedor_de_fallas
     *
     * @param string $flujo   Nombre del flujo.
     * @param string $falla   Una de self::FALLAS.
     * @param bool   $antigua Si además se carga la configuración ANTIGUA (clave de Anthropic y LEAD_AI_PROVEEDOR=anthropic).
     *
     * @return void
     */
    public function test_si_deepseek_falla_el_flujo_degrada_y_no_llama_a_anthropic(string $flujo, string $falla, bool $antigua): void
    {
        if ($antigua) {
            config([
                'services.anthropic'         => ['api_key' => self::CLAVE_ANTIGUA, 'model' => 'claude-sonnet-4-20250514', 'ca_bundle' => null, 'verify_ssl' => true],
                'services.lead_ai.proveedor' => 'anthropic',
            ]);
        }

        if ($falla === 'sin_clave') {
            config(['services.deepseek.api_key' => '']);
        }

        $this->preparar_http($falla);

        try {
            $resultado            = $this->correr($flujo, $falla);
            $intentos_a_anthropic = $this->intentos_a_anthropic();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        $this->assertSame([], $intentos_a_anthropic, "El flujo {$flujo} con {$falla} le pegó a Anthropic.");

        if ($falla === 'sin_clave') {
            $this->assertSame([], $this->pedidos_a_proveedores_de_ia(), "Sin clave de DeepSeek el flujo {$flujo} no puede pedirle nada a nadie.");
        } else {
            $this->assertNotEmpty($this->pedidos_a_deepseek(), "El flujo {$flujo} tendría que haber intentado con DeepSeek (y sólo con DeepSeek).");
        }

        $this->afirmar_estado_de_error($flujo, $falla, $resultado);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Chat de la demo / respaldo de soporte de la prueba y Robotito (ya eran DeepSeek: ahora con Bearer)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Data provider de los dos flujos que ya hablaban con DeepSeek (A17) × falla × configuración.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function proveedor_de_demo_y_robotito(): array
    {
        $casos = [];
        foreach (['respaldo_de_soporte_de_la_prueba', 'planificador_de_robotito'] as $flujo) {
            foreach (['timeout', 'http_429', 'http_500', 'http_503', 'vacio', 'agotados', 'sin_clave'] as $falla) {
                foreach ([false, true] as $antigua) {
                    $casos[$flujo . ' · ' . $falla . ($antigua ? ' · config antigua' : '')] = [$flujo, $falla, $antigua];
                }
            }
        }

        return $casos;
    }

    /**
     * El respaldo de soporte de la prueba (DemoChatAiService) y el planificador de Robotito
     * (SupportTourPlannerService), con DeepSeek fallando: cero pedidos a Anthropic, DeepSeek intentado (salvo sin clave) y,
     * cuando anda, la clave viaja como Bearer y no con los headers de Anthropic.
     *
     * @dataProvider proveedor_de_demo_y_robotito
     *
     * @param string $flujo   Nombre del flujo.
     * @param string $falla   Falla simulada.
     * @param bool   $antigua Si se carga además la configuración antigua.
     *
     * @return void
     */
    public function test_la_demo_y_robotito_con_deepseek_fallando_no_llaman_a_anthropic(string $flujo, string $falla, bool $antigua): void
    {
        if ($antigua) {
            config([
                'services.anthropic'         => ['api_key' => self::CLAVE_ANTIGUA, 'model' => 'claude-sonnet-4-20250514'],
                'services.lead_ai.proveedor' => 'anthropic',
            ]);
        }

        if ($falla === 'sin_clave') {
            config(['services.deepseek.api_key' => '']);
        }

        $this->preparar_http($falla);

        try {
            $excepcion = null;
            try {
                if ($flujo === 'respaldo_de_soporte_de_la_prueba') {
                    app(\App\Services\DemoChatAiService::class)->responder_soporte_de_prueba([['rol' => 'lead', 'texto' => '¿Cómo cargo un artículo?']]);
                } else {
                    $this->planificar_un_recorrido_de_robotito();
                }
            } catch (\Throwable $e) {
                $excepcion = $e;
            }
            $intentos = $this->intentos_a_anthropic();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        $this->assertSame([], $intentos, "El flujo {$flujo} con {$falla} le pegó a Anthropic.");
        $this->assertFalse($excepcion instanceof \Error, 'Error de PHP: ' . ($excepcion ? $excepcion->getMessage() : ''));

        if ($falla === 'sin_clave') {
            $this->assertSame([], $this->pedidos_a_proveedores_de_ia());
            if ($flujo === 'respaldo_de_soporte_de_la_prueba') {
                $this->assertNotNull($excepcion);
                $this->assertStringContainsString('DEEPSEEK_API_KEY', $excepcion->getMessage());
            }

            return;
        }

        $pedidos = $this->pedidos_a_deepseek();
        $this->assertNotEmpty($pedidos, "El flujo {$flujo} tendría que haber intentado con DeepSeek.");
        foreach ($pedidos as $pedido) {
            $this->assertSame(['Bearer ' . self::CLAVE_DEEPSEEK], $pedido->header('Authorization'));
            $this->assertFalse($pedido->hasHeader('x-api-key'));
            $this->assertFalse($pedido->hasHeader('anthropic-version'));
        }
    }

    /**
     * Arma lo mínimo de un ticket con consulta y llama al planificador de Robotito (con el catálogo de pasos simulado).
     *
     * @return mixed
     */
    private function planificar_un_recorrido_de_robotito()
    {
        $ticket  = $this->crear_ticket();
        $mensaje = SupportMessage::where('support_ticket_id', $ticket->id)->first();

        $this->mock(\App\Services\SupportTourService::class, function ($mock) {
            $mock->shouldReceive('catalogo_dinamico')->andReturn([
                'available' => true,
                'pasos'     => [['clave' => 'indicacion', 'descripcion' => 'Indicación textual en pantalla']],
            ]);
            // El planificador pregunta si el pedido llegó en ráfaga (ticket 168, de master): sin ráfaga, usa el cuerpo del entrante.
            $mock->shouldReceive('pedido_en_rafaga')->andReturn(null);
        });

        return app(\App\Services\SupportTourPlannerService::class)->planificar($ticket, $mensaje, $mensaje);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Lo que cada flujo devuelve cuando DeepSeek falla
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Afirma que el flujo terminó en su estado de error documentado (el de siempre), sin un `\Error` de PHP.
     *
     * @param string               $flujo     Nombre del flujo.
     * @param string               $falla     Una de self::FALLAS.
     * @param array<string, mixed> $resultado ['valor' => mixed, 'excepcion' => ?\Throwable]
     *
     * @return void
     */
    private function afirmar_estado_de_error(string $flujo, string $falla, array $resultado): void
    {
        $valor     = $resultado['valor'];
        $excepcion = $resultado['excepcion'];

        /* Un error de PHP (TypeError, método inexistente...) nunca es "el estado de error del flujo". */
        $this->assertFalse($excepcion instanceof \Error, 'El flujo ' . $flujo . ' rompió con un error de PHP: ' . ($excepcion ? $excepcion->getMessage() : ''));

        /* Falla "dura": DeepSeek no contestó nada útil (la red, el servidor o la clave). */
        $dura = in_array($falla, ['timeout', 'http_429', 'http_500', 'http_503', 'agotados', 'sin_clave'], true);
        $vacia = $falla === 'vacio';

        switch ($flujo) {
            case 'agente_de_leads':
                /* Falla dura: la sugerencia se corta con una excepción controlada (el job la reintenta o la marca fallida). */
                if ($dura) {
                    $this->assertNotNull($excepcion, 'generate_suggestion tiene que cortar con una excepción controlada.');
                    $this->assertTrue($excepcion instanceof \RuntimeException || $excepcion instanceof ConnectionException);
                }
                if ($falla === 'sin_clave') {
                    $this->assertStringContainsString('DEEPSEEK_API_KEY', $excepcion->getMessage());
                }
                break;

            case 'compromisos_de_leads':
                $this->assertNull($excepcion);
                $this->assertIsArray($valor);
                if ($dura || $vacia) {
                    $this->assertTrue($valor['ok'] === false || $valor['texto'] === '', 'La pregunta tiene que quedar sin respuesta.');
                }
                break;

            case 'recordatorio_de_demo':
                $this->assertNull($excepcion, 'El recordatorio nunca lanza.');
                $this->assertIsArray($valor);
                if ($dura || $vacia) {
                    $this->assertFalse($valor['ok'], 'Sin IA el recordatorio cae al texto de siempre.');
                }
                break;

            case 'resumen_de_llamada':
            case 'empleados_de_implementacion':
            case 'logo_de_la_tienda':
                /* Sin resumen / sin lista / sin paleta: el flujo sigue sin IA. */
                $this->assertNull($excepcion);
                $this->assertTrue($valor === null || $valor === [], 'Tiene que devolver null o vacío.');
                break;

            case 'seguimiento_del_closer':
                $this->assertNull($excepcion);
                if ($dura || $vacia) {
                    $this->assertFalse($valor, 'No se crea ningún mensaje de seguimiento.');
                }
                break;

            case 'sugerencia_de_soporte':
                $this->assertNull($excepcion);
                $this->assertSame('', $valor['suggested_message'], 'Sin IA el ticket queda sin sugerencia (lo atiende una persona).');
                $this->assertNotSame('', $valor['reasoning'], 'El motivo queda visible.');
                if ($falla === 'sin_clave') {
                    $this->assertStringContainsString('DEEPSEEK_API_KEY', $valor['reasoning']);
                }
                break;

            case 'clasificacion_de_archivos':
                $this->assertNull($excepcion);
                $this->assertSame(['articles' => [], 'clients' => [], 'suppliers' => []], $valor['classified']);
                $this->assertFalse($valor['all_resolved']);
                break;

            case 'interprete_de_respuestas':
                $this->assertNull($excepcion);
                $this->assertSame(['value' => null], $valor);
                break;

            case 'subdominio_sugerido':
                $this->assertNull($excepcion);
                $this->assertMatchesRegularExpression('/^[a-z0-9\-]{1,20}$/', $valor);
                if ($dura || $vacia) {
                    $this->assertSame(Str::slug('HB Distribuciones'), $valor, 'Sin IA el subdominio sale del nombre de la empresa.');
                }
                break;

            case 'consulta_al_sistema':
                $this->assertNull($excepcion);
                $this->assertIsString($valor);
                if ($dura || $vacia) {
                    $this->assertSame('', $valor, 'Sin IA no hay respuesta redactada.');
                }
                break;

            case 'motivo_de_recuperacion':
                $this->assertNull($excepcion);
                $this->assertIsString($valor);
                if ($dura || $vacia) {
                    $this->assertSame('estos días tuvimos la agenda llena de demos', $valor, 'Sin IA sale el motivo de siempre.');
                }
                break;

            case 'borrador_de_recursos':
                $this->assertNull($excepcion);
                if ($dura || $vacia) {
                    $this->assertFalse($valor['ok'], 'Sin IA no hay borrador.');
                }
                if ($falla === 'sin_clave') {
                    $this->assertSame('sin_clave_ia', $valor['error']);
                    $this->assertStringContainsString('DEEPSEEK_API_KEY', $valor['motivo']);
                }
                break;

            case 'resumen_de_demo_comando':
                $this->assertNotNull($excepcion, 'El comando tira una excepción controlada y el comando la atrapa por lead.');
                $this->assertTrue($excepcion instanceof \RuntimeException || $excepcion instanceof ConnectionException);
                break;

            case 'resumen_de_demo_manual':
                $this->assertNull($excepcion);
                $this->assertContains($valor, $dura || $vacia ? [422, 500] : [200, 422, 500], 'Código HTTP del endpoint manual.');
                break;

            case 'probador_de_claves':
                $this->assertNull($excepcion);
                if ($falla === 'sin_clave') {
                    $this->assertSame(ProbadorDeClaves::SIN_VALOR, $valor['estado']);
                } else {
                    $this->assertSame(ProbadorDeClaves::NO_CONCLUYENTE, $valor['estado'], 'Un fallo del proveedor no prueba nada sobre la clave.');
                }
                break;

            default:
                $this->fail("Flujo desconocido: {$flujo}");
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ejecución de cada flujo
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Corre el flujo y devuelve lo que devolvió y la excepción que lanzó (si lanzó una).
     *
     * @param string      $flujo Nombre del flujo (clave de `flujos_con_modelo()` o `probador_de_claves`).
     * @param string|null $falla Falla simulada (sólo la usa el probador para decidir con qué valor corre).
     *
     * @return array{valor: mixed, excepcion: ?\Throwable}
     */
    private function correr(string $flujo, ?string $falla = null): array
    {
        try {
            return ['valor' => $this->ejecutar($flujo, $falla), 'excepcion' => null];
        } catch (\Throwable $e) {
            return ['valor' => null, 'excepcion' => $e];
        }
    }

    /**
     * El cuerpo de cada flujo: arma lo mínimo que necesita y lo invoca por su camino real.
     *
     * @param string      $flujo Nombre del flujo.
     * @param string|null $falla Falla simulada.
     *
     * @return mixed Lo que devuelve el flujo.
     */
    private function ejecutar(string $flujo, ?string $falla)
    {
        switch ($flujo) {
            case 'agente_de_leads':
                $this->sembrar_protocolo_de_leads();

                return app(LeadAiService::class)->generate_suggestion($this->crear_lead(), false);

            case 'compromisos_de_leads':
                return $this->invocar(app(LeadCompromisoIaService::class), 'preguntar', ['Sos un asistente.', 'Detectá si hay un compromiso.', 300]);

            case 'recordatorio_de_demo':
                return app(LeadReminderComposer::class)->compose($this->crear_lead(), LeadReminderComposer::TIPO_PRE_DEMO);

            case 'resumen_de_llamada':
                return $this->invocar(app(CallSummaryService::class), 'extract_summary_from_transcript', [$this->crear_lead(), 'Tommy: hola. Lead: quiero probar el stock.']);

            case 'seguimiento_del_closer':
                $lead = $this->crear_lead();
                app(CloserFollowupService::class)->generate_followup_from_summary($lead, [
                    'escenario_cierre' => 'A',
                    'proximo_paso'     => 'Mandarle la propuesta',
                    'resumen_general'  => 'Quiere ordenar el stock de la ferretería.',
                ]);

                return LeadMessage::where('lead_id', $lead->id)->where('system_message_kind', 'closer_followup_suggestion')->exists();

            case 'sugerencia_de_soporte':
                return $this->agente_de_soporte()->generate($this->crear_ticket());

            case 'empleados_de_implementacion':
                return $this->invocar(app(ImplementationConversationService::class), 'parse_employees_text_with_claude', ['Juan García DNI 28123456 ventas 1155554444']);

            case 'clasificacion_de_archivos':
                return $this->invocar(app(ImplementationConversationService::class), 'classify_stage4_batch_with_claude', [
                    [['filename' => 'articulos.xlsx', 'type' => 'application/vnd.ms-excel']],
                    [['body' => 'estos son mis artículos']],
                    [],
                ]);

            case 'interprete_de_respuestas':
                return app(ImplementationAiInterpreter::class)->interpret('employees_confirm', '¿Es correcta la lista?', 'sí, dale');

            case 'logo_de_la_tienda':
                return $this->invocar(app(EcommerceImplementationConversationService::class), 'analyze_logo_colors', ['https://logos.ejemplo.test/ferreteria.png']);

            case 'subdominio_sugerido':
                return app(SubdomainSuggestionService::class)->suggest('HB Distribuciones');

            case 'consulta_al_sistema':
                return $this->invocar(app(SistemaQueryService::class), 'ask_claude', ['¿cuánto vendí hoy?', ['ventas_hoy' => 12345.5]]);

            case 'motivo_de_recuperacion':
                return app(LeadRecoveryReasonService::class)->suggest($this->crear_lead_con_mensajes());

            case 'borrador_de_recursos':
                return app(RecursosBorradorService::class)->proponer($this->crear_pregunta_de_recursos());

            case 'resumen_de_demo_comando':
                return $this->invocar(new GenerateDemoSummary(), 'call_claude', ['[LEAD]: Tengo una ferretería con 3 empleados.']);

            case 'resumen_de_demo_manual':
                $lead = $this->crear_lead_con_mensajes();

                return app(LeadController::class)->generate_demo_summary_json($lead->id)->getStatusCode();

            case 'probador_de_claves':
                return app(ProbadorDeClaves::class)->probar('DEEPSEEK_API_KEY', $falla === 'sin_clave' ? '' : self::CLAVE_DEEPSEEK);
        }

        $this->fail("Flujo desconocido: {$flujo}");
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Http y mediciones
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Simula la falla de DeepSeek. Todo lo que no es DeepSeek contesta 200 (incluido Anthropic: el freno de egreso
     * lo corta igual, y ese es justo el hueco que cierra la misión).
     *
     * @param string $falla Una de self::FALLAS.
     *
     * @return void
     */
    private function preparar_http(string $falla): void
    {
        switch ($falla) {
            case 'timeout':
                $respuesta = function () {
                    throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received');
                };
                break;
            case 'http_429':
                $respuesta = Http::response(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'Too Many Requests']], 429);
                break;
            case 'http_500':
                $respuesta = Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal error']], 500);
                break;
            case 'http_503':
                $respuesta = Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Server overloaded']], 503);
                break;
            case 'vacio':
                $respuesta = Http::response(['type' => 'message', 'role' => 'assistant', 'stop_reason' => 'end_turn', 'content' => []], 200);
                break;
            case 'json_invalido':
                /* Sin ninguna llave ni corchete de cierre: ningún extractor de JSON puede rescatar nada. */
                $respuesta = Http::response($this->respuesta_de_texto('Claro, acá va el resultado: {"resumen": "esto se cortó a la mitad'), 200);
                break;
            case 'agotados':
                /* Flash y su respaldo (Pro) fallan los dos, y cualquier reintento también. */
                $respuesta = Http::sequence()
                    ->push(['error' => ['message' => 'overloaded']], 503)
                    ->push(['error' => ['message' => 'rate limit']], 429)
                    ->whenEmpty(Http::response(['error' => ['message' => 'overloaded']], 503));
                break;
            default:
                /* sin_clave: DeepSeek ni siquiera debería recibir el pedido. */
                $respuesta = Http::response(['error' => ['message' => 'no debería llamarse']], 500);
        }

        Http::fake([
            'api.deepseek.com/*' => $respuesta,
            '*'                  => Http::response(['ok' => true], 200),
        ]);
    }

    /**
     * Pedidos a un host de Anthropic: los que un fake atendió (`Http::recorded()`) y los que el freno anotó.
     *
     * @return array<int, string> "METODO url" de cada intento.
     */
    private function intentos_a_anthropic(): array
    {
        $intentos = [];

        foreach (Http::recorded(function (Request $request) {
            return $this->es_host_de_anthropic($request->url());
        }) as $par) {
            $intentos[] = $par[0]->method() . ' ' . $par[0]->url();
        }

        foreach (HttpFactorySinSalida::frenados() as $frenado) {
            $url = substr($frenado, (int) strpos($frenado, ' ') + 1);
            if ($this->es_host_de_anthropic($url)) {
                $intentos[] = $frenado;
            }
        }

        return $intentos;
    }

    /**
     * Pedidos que salieron hacia el host de DeepSeek.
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
     * Pedidos a cualquier proveedor de IA (DeepSeek o Anthropic), registrados o frenados.
     *
     * @return array<int, string>
     */
    private function pedidos_a_proveedores_de_ia(): array
    {
        $pedidos = array_map(function (Request $request) {
            return $request->url();
        }, $this->pedidos_a_deepseek());

        return array_merge($pedidos, $this->intentos_a_anthropic());
    }

    /**
     * ¿La URL apunta a `anthropic.com` o a un subdominio suyo?
     *
     * @param string $url URL completa.
     *
     * @return bool
     */
    private function es_host_de_anthropic(string $url): bool
    {
        /* No se confía en parse_url (con `:80:80` deja el puerto pegado al host): se mira la autoridad entera. */
        $autoridad = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~i', '', trim($url));
        $autoridad = (string) preg_split('~[/?#]~', $autoridad)[0];
        $autoridad = (string) preg_replace('~^.*@~', '', $autoridad);

        return (bool) preg_match('~(^|\.)anthropic\.com\.?(:|$)~i', $autoridad);
    }

    /**
     * Respuesta de texto en el formato de mensajes (el que habla el endpoint compatible de DeepSeek).
     *
     * @param string $texto Texto de la respuesta.
     *
     * @return array<string, mixed>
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

    // ─────────────────────────────────────────────────────────────────────────
    // Datos de prueba
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Invoca un método protegido o privado.
     *
     * @param object            $objeto Instancia.
     * @param string            $metodo Nombre del método.
     * @param array<int, mixed> $args   Argumentos.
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
     * Lead con un par de mensajes (el motivo de recuperación y el resumen manual leen la conversación).
     *
     * @return Lead
     */
    private function crear_lead_con_mensajes(): Lead
    {
        $lead = $this->crear_lead();

        LeadMessage::create(['lead_id' => $lead->id, 'sender' => 'lead', 'content' => 'Hola, tengo una ferretería con 3 empleados.', 'status' => 'recibido']);
        LeadMessage::create(['lead_id' => $lead->id, 'sender' => 'agente', 'content' => 'Hola, ¿qué sistema usás hoy?', 'status' => 'enviado']);

        return $lead->refresh();
    }

    /**
     * Lo mínimo que `LeadAiService::build_system_prompt()` exige en la base.
     *
     * @return void
     */
    private function sembrar_protocolo_de_leads(): void
    {
        AiSystemPrompt::create([
            'contenido'   => 'System prompt de prueba.',
            'descripcion' => 'Fila mínima para que build_system_prompt() no tire.',
            'activa'      => true,
        ]);

        SyncedGithubFile::create([
            'key'       => WhatsappProtocolService::SYSTEM_BASE_KEY,
            'repo_path' => 'agentes/lead/recursos/README.md',
            'content'   => 'System base de prueba.',
            'synced_at' => now(),
        ]);
    }

    /**
     * Ticket de soporte de WhatsApp abierto con un mensaje del cliente.
     *
     * @return SupportTicket
     */
    private function crear_ticket(): SupportTicket
    {
        $client            = new Client();
        $client->name      = 'Distribuidora de prueba';
        $client->phone     = '+5493417770001';
        $client->is_active = true;
        $client->save();

        $ticket = SupportTicket::create([
            'client_id'        => $client->id,
            'client_user_id'   => 0,
            'client_user_name' => 'Contacto',
            'status'           => 'open',
            'source'           => 'whatsapp',
            'whatsapp_phone'   => '+5493417770001',
            'opened_at'        => now()->subHours(2),
        ]);

        SupportMessage::create([
            'support_ticket_id' => $ticket->id,
            'sender_type'       => 'user',
            'kind'              => 'text',
            'body'              => 'Me tira un error al facturar',
            'delivered_at'      => now()->subMinutes(5),
        ]);

        return $ticket;
    }

    /**
     * El agente de soporte con el repositorio de conocimiento "respondiendo" (sin salir a GitHub).
     *
     * @return SupportAiSuggestionService
     */
    private function agente_de_soporte(): SupportAiSuggestionService
    {
        return new class extends SupportAiSuggestionService {
            protected function fetch_manual_file_list(): string
            {
                return "- manual_sistema/README.md\n- manual_sistema/listado/precios.md";
            }

            protected function fetch_escalation_rules(): string
            {
                return "PROTOCOLO DE ESCALADO Y CIERRE:\nProtocolo de prueba.";
            }
        };
    }

    /**
     * Una pregunta del Centro de recursos con su video.
     *
     * @return RecursosPregunta
     */
    private function crear_pregunta_de_recursos(): RecursosPregunta
    {
        $video = RecursosVideo::create([
            'codigo'         => 'T9.1',
            'carpeta'        => 1,
            'carpeta_nombre' => 'Tus artículos (Listado)',
            'seccion'        => 'A · Lo básico',
            'orden'          => 1,
            'titulo'         => 'Video T9.1',
            'para_que'       => 'Para qué sirve',
            'cuando_no'      => 'Cuándo no conviene',
            'relacionados'   => [],
            'transcripcion'  => 'Para cargar un artículo tocá el botón verde.',
            'duracion'       => 60.0,
            'url'            => 'https://videos.test/recursos/T9.1-abc12345.mp4',
            'miniatura_url'  => 'https://videos.test/recursos/T9.1-abc12345.jpg',
            'version'        => 'abc12345',
            'activo'         => true,
        ]);

        /* La pregunta cuelga de un usuario del centro (hay clave foránea en esa tabla). */
        $client = new Client();
        $client->name = 'Cliente del centro';
        $client->is_active = true;
        $client->save();

        $usuario = RecursosUsuario::create([
            'client_id'       => $client->id,
            'empresa_user_id' => random_int(1000, 999999),
            'nombre'          => 'Juan Pérez',
            'email'           => null,
            'es_dueno'        => false,
        ]);

        return RecursosPregunta::create([
            'recursos_video_id'   => $video->id,
            'recursos_usuario_id' => $usuario->id,
            'texto'               => '¿Puedo importar muchos de una?',
        ]);
    }


    // ─────────────────────────────────────────────────────────────────────────
    // RONDA 2 — la URL de la IA es configurable y nadie puede apuntarla a Anthropic
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Formas de escribir un destino de Anthropic en `DEEPSEEK_BASE_URL` / `DEEPSEEK_MODELS_URL`.
     *
     * @return array<int, string>
     */
    public static function urls_de_anthropic(): array
    {
        return [
            'https://api.anthropic.com',
            'https://API.Anthropic.COM/anthropic',
            'https://api.deepseek.com@api.anthropic.com',
            'https://api.anthropic.com:8443/v1',
            /* Ronda 3: sin esquema, con una sola barra y con puntos no ASCII (cURL igual resuelve a Anthropic). */
            'api.anthropic.com',
            'api.anthropic.com/anthropic',
            'https:/api.anthropic.com',
            'http:/api.anthropic.com/anthropic',
            'https://api.anthropic' . "\u{3002}" . 'com',
            'https://api.anthropic' . "\u{FF0E}" . 'com',
            '//api.anthropic.com',
            /* Ronda 4: puertos mal formados y formas que parse_url interpreta distinto de cURL. */
            'http://api.anthropic.com:80:80',
            'https://api.anthropic.com:443:443',
            'http://API.anthropic.com:80:80',
            'http://api.anthropic.com:80:x',
            'https://api.anthropic.com:99999',
            'https://api.anthropic.com:',
            'https://[api.anthropic.com]',
            'https://[::1]',
            'https://api.%61nthropic.com',
            'https://x?@api.anthropic.com',
            'https://api.anthropic.com#@x',
        ];
    }

    /**
     * Data provider de la URL mal configurada: todos los flujos con la base de IA hacia Anthropic.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function proveedor_de_url_hacia_anthropic(): array
    {
        $casos = [];

        foreach (array_keys(self::flujos_con_modelo()) as $flujo) {
            foreach (self::urls_de_anthropic() as $url) {
                $casos[$flujo . ' · ' . $url] = [$flujo, $url];
            }
        }

        return $casos;
    }

    /**
     * Con `DEEPSEEK_BASE_URL` apuntando a Anthropic (con la configuración antigua cargada y un `Http::fake` que
     * atiende ese host), NINGÚN flujo manda un pedido —ni a Anthropic ni a DeepSeek— y cada uno termina en su
     * estado de error de siempre, sin cortar a otro proveedor.
     *
     * @dataProvider proveedor_de_url_hacia_anthropic
     *
     * @param string $flujo Nombre del flujo.
     * @param string $url   Valor de `services.deepseek.base_url`.
     *
     * @return void
     */
    public function test_con_la_base_de_ia_hacia_anthropic_el_flujo_degrada_sin_ningun_pedido(string $flujo, string $url): void
    {
        config([
            'services.deepseek.base_url' => $url,
            'services.anthropic'         => ['api_key' => self::CLAVE_ANTIGUA, 'model' => 'claude-sonnet-4-20250514'],
            'services.lead_ai.proveedor' => 'anthropic',
        ]);

        /* Un fake que atiende a Anthropic (y a todo): igual no tiene que salir nada. */
        Http::fake([
            'api.anthropic.com/*' => Http::response($this->respuesta_de_texto('{"value": true}'), 200),
            '*'                   => Http::response($this->respuesta_de_texto('{"value": true}'), 200),
        ]);

        try {
            $resultado = $this->correr($flujo);
            $intentos  = $this->intentos_a_anthropic();
            $frenados  = HttpFactorySinSalida::frenados();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        $this->assertSame([], $intentos, "El flujo {$flujo} con DEEPSEEK_BASE_URL={$url} le pegó a Anthropic.");
        $this->assertSame([], $frenados, 'Ni un intento frenado: el pedido ni siquiera se arma.');
        $this->assertSame([], $this->pedidos_a_proveedores_de_ia(), "El flujo {$flujo} no puede mandar nada con la URL mal configurada.");
        /* Algunos flujos leen antes el manual de GitHub (no es IA): lo que no puede salir es un pedido de mensajes. */
        Http::assertNotSent(function (Request $request) {
            return substr($request->url(), -12) === '/v1/messages';
        });

        /* Mismo estado de error que cuando DeepSeek responde 500 (el camino "sin IA" de cada flujo). */
        $this->afirmar_estado_de_error($flujo, 'http_500', $resultado);

        /* Donde el error llega a la vista, nombra la variable mal configurada. */
        if ($flujo === 'agente_de_leads') {
            $this->assertStringContainsString('DEEPSEEK_BASE_URL', $resultado['excepcion']->getMessage());
        }
        if ($flujo === 'sugerencia_de_soporte') {
            $this->assertStringContainsString('DEEPSEEK_BASE_URL', $resultado['valor']['reasoning']);
        }
    }

    /**
     * El respaldo de soporte de la prueba, el chat de la demo y el planificador de Robotito (que arman su propia
     * URL) tampoco mandan nada con la base hacia Anthropic, y la falla nombra `DEEPSEEK_BASE_URL`.
     *
     * @return void
     */
    public function test_la_demo_y_robotito_con_la_base_hacia_anthropic_no_mandan_ningun_pedido(): void
    {
        config(['services.deepseek.base_url' => 'https://api.deepseek.com@api.anthropic.com']);
        Http::fake(['*' => Http::response($this->respuesta_de_texto('{"contenido":"hola","videos":[],"fuentes":["prueba"]}'), 200)]);

        try {
            $excepcion = null;
            try {
                app(\App\Services\DemoChatAiService::class)->responder_soporte_de_prueba([['rol' => 'lead', 'texto' => '¿Cómo cargo un artículo?']]);
            } catch (\Throwable $e) {
                $excepcion = $e;
            }

            $robotito = $this->planificar_un_recorrido_de_robotito();

            $intentos = $this->intentos_a_anthropic();
            $frenados = HttpFactorySinSalida::frenados();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        $this->assertNotNull($excepcion, 'El respaldo de soporte falla claro.');
        $this->assertInstanceOf(\RuntimeException::class, $excepcion);
        $this->assertStringContainsString('DEEPSEEK_BASE_URL', $excepcion->getMessage());
        $this->assertNull($robotito, 'Robotito cae a su camino sin IA.');
        $this->assertSame([], $intentos);
        $this->assertSame([], $frenados);
        Http::assertNotSent(function (Request $request) {
            return substr($request->url(), -12) === '/v1/messages';
        });
    }

    /**
     * El probador de claves con `DEEPSEEK_MODELS_URL` hacia Anthropic: no sale ningún pedido (la clave de DeepSeek
     * no viaja a Anthropic) y el resultado es `no_soportada`, nombrando la variable.
     *
     * @return void
     */
    public function test_el_probador_con_models_url_hacia_anthropic_no_manda_ningun_pedido(): void
    {
        foreach (self::urls_de_anthropic() as $url) {
            config(['services.deepseek.models_url' => $url]);
            Http::fake(['*' => Http::response(['data' => []], 200)]);

            try {
                $resultado = app(ProbadorDeClaves::class)->probar('DEEPSEEK_API_KEY', self::CLAVE_DEEPSEEK);
                $intentos  = $this->intentos_a_anthropic();
                $frenados  = HttpFactorySinSalida::frenados();
            } finally {
                HttpFactorySinSalida::vaciar();
            }

            $this->assertSame(ProbadorDeClaves::NO_SOPORTADA, $resultado['estado'], $url);
            $this->assertStringContainsString('DEEPSEEK_MODELS_URL', $resultado['mensaje']);
            $this->assertStringNotContainsString(self::CLAVE_DEEPSEEK, $resultado['mensaje']);
            $this->assertSame([], $intentos, $url);
            $this->assertSame([], $frenados, $url);
            Http::assertNothingSent();
        }
    }

    /**
     * La URL legítima de DeepSeek (cuyo camino contiene `/anthropic`) sigue andando en los flujos y en el probador.
     *
     * @return void
     */
    public function test_la_url_legitima_de_deepseek_sigue_andando(): void
    {
        config(['services.deepseek.base_url' => 'https://api.deepseek.com/anthropic', 'services.deepseek.models_url' => 'https://api.deepseek.com/models']);
        Http::fake([
            'api.deepseek.com/models' => Http::response(['data' => []], 200),
            'api.deepseek.com/*'      => Http::response($this->respuesta_de_texto('{"value": true}'), 200),
            '*'                       => Http::response(['ok' => true], 200),
        ]);

        try {
            $this->correr('subdominio_sugerido');
            $probador = app(ProbadorDeClaves::class)->probar('DEEPSEEK_API_KEY', self::CLAVE_DEEPSEEK);
            $intentos = $this->intentos_a_anthropic();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        $this->assertSame([], $intentos);
        $this->assertSame(ProbadorDeClaves::VALIDA, $probador['estado']);
        $this->assertNotEmpty($this->pedidos_a_deepseek());
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.deepseek.com/anthropic/v1/messages';
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // RONDA 3 — una redirección de DeepSeek hacia Anthropic no se sigue
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Un 307 de DeepSeek con `Location` hacia Anthropic no se sigue: el cliente HTTP de IA corta las redirecciones, así
     * que la clave de DeepSeek no viaja a Anthropic ni siquiera por una redirección del proveedor.
     *
     * @return void
     */
    public function test_una_redireccion_hacia_anthropic_no_se_sigue_en_el_cliente_de_ia(): void
    {
        Http::fake(['*' => Http::response('', 307, ['Location' => 'https://api.anthropic.com/v1/messages'])]);

        try {
            $respuesta = DeepSeekClient::http(10)->post(DeepSeekClient::url_messages(), ['model' => 'x']);
            $intentos  = $this->intentos_a_anthropic();
            $frenados  = HttpFactorySinSalida::frenados();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        $this->assertSame(307, $respuesta->status(), 'La redirección se devuelve tal cual, sin seguirla.');
        $this->assertSame([], $intentos);
        $this->assertSame([], $frenados);
        Http::assertSentCount(1);
    }

    /**
     * Lo mismo para los flujos que arman su propio cliente HTTP hacia la IA (chat de la demo y respaldo de soporte).
     *
     * @return void
     */
    public function test_una_redireccion_hacia_anthropic_no_se_sigue_en_el_chat_de_la_demo(): void
    {
        /* Sólo DeepSeek redirige: el resto (el manual de GitHub, que no es IA) responde vacío. */
        Http::fake([
            'api.deepseek.com/*' => Http::response('', 307, ['Location' => 'https://api.anthropic.com/v1/messages']),
            '*'                  => Http::response([], 200),
        ]);

        try {
            try {
                app(\App\Services\DemoChatAiService::class)->responder_soporte_de_prueba([['rol' => 'lead', 'texto' => '¿Cómo cargo un artículo?']]);
            } catch (\Throwable $e) {
                /* Falla porque la respuesta no es un 2xx: lo que importa es que no se siguió. */
            }
            $intentos = $this->intentos_a_anthropic();
            $frenados = HttpFactorySinSalida::frenados();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        $this->assertSame([], $intentos);
        $this->assertSame([], $frenados);
    }
}
