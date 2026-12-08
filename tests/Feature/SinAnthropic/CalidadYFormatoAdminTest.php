<?php

namespace Tests\Feature\SinAnthropic;

use App\Console\Commands\GenerateDemoSummary;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\SupportMessage;
use App\Models\SupportMessageAttachment;
use App\Models\SupportTicket;
use App\Services\CallSummaryService;
use App\Services\CloserFollowupService;
use App\Services\LeadRecoveryReasonService;
use App\Services\SubdomainSuggestionService;
use App\Services\SupportAiSuggestionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\TestCase;

/**
 * CA5 de `producto-sin-anthropic` para admin-api: CALIDAD Y FORMATO de lo que sale de DeepSeek, con datos
 * FICTICIOS y respuestas simuladas (nada de llamadas reales ni de comparar contra Claude).
 *
 * Lo que se mide es que el código sepa leer lo que habla DeepSeek de verdad: un bloque `thinking` ANTES del texto
 * (Pro razona), prosa antes y después del JSON, cercos de markdown, y que la forma que el resto del sistema
 * espera —las claves del resumen de la llamada, la sugerencia de soporte con imagen y una vuelta de herramienta,
 * el subdominio limpio— llegue intacta.
 */
class CalidadYFormatoAdminTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave falsa de DeepSeek. */
    const CLAVE = 'sk-deepseek-calidad-0001';

    /**
     * Un PNG de 1x1 válido (los bytes se leen de verdad para resolver el tipo de imagen).
     *
     * @var string
     */
    const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /**
     * Cada test arranca con DeepSeek configurado y los adjuntos en un disco de mentira.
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

        Storage::fake('public');
    }

    /**
     * Vacía las listas del freno aunque un test se corte: lo que se frena a propósito no contagia al siguiente.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        HttpFactorySinSalida::vaciar();

        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Resumen de la llamada del closer (DeepSeek Pro)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * La respuesta de Pro trae primero un bloque `thinking` (con llaves adentro) y después prosa + JSON con cerco.
     * El resumen sale con TODAS las claves que consume el panel y la transcripción completa se agrega desde PHP.
     *
     * @return void
     */
    public function test_el_resumen_de_llamada_con_respuesta_de_pro_tiene_la_forma_esperada(): void
    {
        $resumen = [
            'fecha_llamada'            => '2026-12-04',
            'duracion_minutos'         => 25,
            'resumen_general'          => 'Rubén tiene una ferretería con dos sucursales y quiere controlar el stock.',
            'lo_que_planteo_el_lead'   => 'Pierde plata por faltantes y no sabe cuánto vende por sucursal.',
            'puntos_de_dolor'          => ['stock descontrolado', 'dos cajas sin conciliar'],
            'sugerencias_del_closer'   => ['Mostrar el stock por depósito'],
            'precio_acordado'          => ['licencia_usd' => 1200, 'mensualidad_usd' => 40, 'nota' => 'Se mencionó bono por acción rápida'],
            'modificaciones_requeridas' => [],
            'modulos_de_interes'       => ['stock', 'facturacion'],
            'personas_adicionales'     => [['nombre' => 'Marta', 'telefono' => null, 'rol' => 'esposa']],
            'escenario_cierre'         => 'C',
            'proximo_paso'             => 'Mandarle la propuesta el lunes.',
        ];

        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'type'        => 'message',
                'role'        => 'assistant',
                'stop_reason' => 'end_turn',
                'content'     => [
                    ['type' => 'thinking', 'thinking' => 'Armo el JSON { "esto": "es razonamiento, no respuesta" } y reviso las claves.', 'signature' => ''],
                    ['type' => 'text', 'text' => "Acá está el resumen pedido:\n```json\n" . json_encode($resumen, JSON_UNESCAPED_UNICODE) . "\n```\nListo."],
                ],
            ], 200),
        ]);

        $transcripcion = 'Tommy: Hola Rubén. Rubén: Hola, tengo dos ferreterías y no sé qué stock tengo en cada una.';
        $lead          = $this->crear_lead();

        $obtenido = $this->invocar(app(CallSummaryService::class), 'extract_summary_from_transcript', [$lead, $transcripcion]);

        $this->assertIsArray($obtenido);
        foreach (['fecha_llamada', 'duracion_minutos', 'resumen_general', 'lo_que_planteo_el_lead', 'puntos_de_dolor', 'sugerencias_del_closer',
            'precio_acordado', 'modificaciones_requeridas', 'modulos_de_interes', 'personas_adicionales', 'escenario_cierre', 'proximo_paso',
            'transcripcion_completa'] as $clave) {
            $this->assertArrayHasKey($clave, $obtenido, "Falta la clave {$clave} del resumen de la llamada.");
        }

        $this->assertSame($resumen['resumen_general'], $obtenido['resumen_general']);
        $this->assertSame(['licencia_usd' => 1200, 'mensualidad_usd' => 40, 'nota' => 'Se mencionó bono por acción rápida'], $obtenido['precio_acordado']);
        $this->assertSame('C', $obtenido['escenario_cierre']);
        $this->assertSame($transcripcion, $obtenido['transcripcion_completa'], 'La transcripción se agrega desde PHP, no la reproduce el modelo.');
        $this->assertArrayNotHasKey('esto', $obtenido, 'El razonamiento no se mezcla con la respuesta.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Seguimiento del closer y motivo de recuperación (texto corto)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * El seguimiento del closer queda guardado como UN mensaje sugerido, sin el razonamiento, con el texto de DeepSeek.
     *
     * @return void
     */
    public function test_el_seguimiento_del_closer_guarda_un_solo_mensaje_limpio(): void
    {
        $texto = "Hola Rubén, te cuento lo que charlamos: con el control de stock por sucursal vas a ver qué te falta antes de quedarte sin mercadería.\nSi querés lo vemos el lunes 🙂";

        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'stop_reason' => 'end_turn',
                'content'     => [
                    ['type' => 'thinking', 'thinking' => 'Pienso en el tono rioplatense.', 'signature' => ''],
                    ['type' => 'text', 'text' => $texto],
                ],
            ], 200),
        ]);

        $lead = $this->crear_lead();
        app(CloserFollowupService::class)->generate_followup_from_summary($lead, [
            'escenario_cierre' => 'C',
            'proximo_paso'     => 'Mandarle la propuesta',
            'resumen_general'  => 'Quiere ordenar el stock de dos ferreterías.',
        ]);

        $mensajes = LeadMessage::where('lead_id', $lead->id)->where('system_message_kind', 'closer_followup_suggestion')->get();
        $this->assertCount(1, $mensajes);
        $this->assertSame($texto, $mensajes->first()->content);
        $this->assertStringNotContainsString('rioplatense', (string) $mensajes->first()->content, 'El razonamiento no es parte del mensaje.');
    }

    /**
     * El motivo de recuperación sale limpio: sin comillas, sin punto final y con un tope de 120 caracteres.
     *
     * @return void
     */
    public function test_el_motivo_de_recuperacion_sale_limpio(): void
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => '"estos días tuvimos varias instalaciones en curso."']],
            ], 200),
        ]);

        $motivo = app(LeadRecoveryReasonService::class)->suggest($this->crear_lead_con_mensajes());

        $this->assertSame('estos días tuvimos varias instalaciones en curso', $motivo);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Subdominio
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * El subdominio que sugiere DeepSeek se limpia a `[a-z0-9-]` de hasta 20 caracteres, y un bloque `thinking` no se cuela.
     *
     * @return void
     */
    public function test_el_subdominio_sale_limpio_con_datos_ficticios(): void
    {
        $casos = [
            'HB Distribuciones'        => ['hb', 'hb'],
            'La Cava de Don Juan'      => ["  La-Cava!! \n", 'la-cava'],
            'Ferretería El Tornillo'   => ['eltornillo', 'eltornillo'],
            'Un nombre larguísimo S.A.' => ['un-nombre-larguisimo-sociedad-anonima', 'un-nombre-larguisimo'],
        ];

        foreach ($casos as $empresa => $par) {
            list($respuesta, $esperado) = $par;

            Http::fake([
                'api.deepseek.com/*' => Http::response([
                    'stop_reason' => 'end_turn',
                    'content'     => [
                        ['type' => 'thinking', 'thinking' => 'El nombre es corto, elijo uno identificatorio.', 'signature' => ''],
                        ['type' => 'text', 'text' => $respuesta],
                    ],
                ], 200),
            ]);

            $this->assertSame($esperado, app(SubdomainSuggestionService::class)->suggest($empresa), "Subdominio de «{$empresa}».");

            /* Los fakes se acumulan y gana el primero: se arranca cada caso con una fábrica limpia (con el freno puesto). */
            Http::swap(new HttpFactorySinSalida());
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Resumen de demo (JSON de 7 claves)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * El resumen de la demo trae las 7 claves del contrato (resumen_textual, empresa, situacion_actual,
     * funcionalidades, puntos_dolor, precio_sugerido, temperatura) aunque venga con prosa y cerco alrededor.
     *
     * @return void
     */
    public function test_el_resumen_de_demo_tiene_las_siete_claves(): void
    {
        $resumen = [
            'resumen_textual'  => 'Distribuidora de bebidas con 5 empleados que lleva el stock en Excel.',
            'empresa'          => 'Distribuidora de bebidas, 5 empleados.',
            'situacion_actual' => 'Excel',
            'funcionalidades'  => 'Stock, cuentas corrientes',
            'puntos_dolor'     => 'Pierde el control del stock',
            'precio_sugerido'  => ['precio_base' => 1000, 'incluye_ecommerce' => false, 'total' => 1000, 'bono' => null, 'razonamiento' => 'Mayorista con cuenta corriente.'],
            'temperatura'      => ['nivel' => 'alta', 'razonamiento' => 'Dice que lo necesita ya.'],
        ];

        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => "Resultado:\n```json\n" . json_encode($resumen, JSON_UNESCAPED_UNICODE) . "\n```"]],
            ], 200),
        ]);

        $obtenido = $this->invocar(new GenerateDemoSummary(), 'call_claude', ['[LEAD]: Tengo una distribuidora de bebidas.']);

        $this->assertSame(['resumen_textual', 'empresa', 'situacion_actual', 'funcionalidades', 'puntos_dolor', 'precio_sugerido', 'temperatura'], array_keys($obtenido));
        $this->assertSame('alta', $obtenido['temperatura']['nivel']);
        $this->assertSame(1000, $obtenido['precio_sugerido']['total']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Sugerencia de soporte con imagen y una vuelta de herramienta
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Soporte con una captura de pantalla y una vuelta de tool use: el primer pedido lleva la imagen (base64) y la
     * herramienta del manual en DeepSeek Flash; el segundo devuelve el `tool_result` y cierra con el JSON esperado.
     *
     * @return void
     */
    public function test_la_sugerencia_de_soporte_con_imagen_y_una_vuelta_de_herramienta(): void
    {
        $final = [
            'suggested_message' => 'Ya vi el error de la captura: es el punto de venta sin configurar. Revisalo en Configuración.',
            'reasoning'         => 'La imagen muestra el cartel de punto de venta; el manual de precios lo explica.',
            'tipo_respuesta'    => 'afirmacion_del_sistema',
            'fuentes_kb'        => ['manual_sistema/listado/precios.md'],
            'should_close'      => false,
            'should_escalate'   => false,
            'escalation_reason' => null,
        ];

        Http::fake([
            'api.deepseek.com/*' => Http::sequence()
                ->push([
                    'stop_reason' => 'tool_use',
                    'content'     => [['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_manual_file', 'input' => ['path' => 'manual_sistema/listado/precios.md']]],
                ], 200)
                ->push([
                    'stop_reason' => 'end_turn',
                    'content'     => [['type' => 'text', 'text' => json_encode($final, JSON_UNESCAPED_UNICODE)]],
                ], 200),
        ]);

        $ticket = $this->crear_ticket_con_imagen();

        $resultado = $this->agente_con_repositorio()->generate($ticket);

        $this->assertSame($final['suggested_message'], $resultado['suggested_message']);
        $this->assertFalse($resultado['should_escalate']);
        $this->assertSame(['manual_sistema/listado/precios.md'], $resultado['fuentes_kb']);

        $pedidos = [];
        foreach (Http::recorded(function (Request $request) {
            return strpos((string) parse_url($request->url(), PHP_URL_HOST), 'deepseek.com') !== false;
        }) as $par) {
            $pedidos[] = $par[0];
        }

        $this->assertCount(2, $pedidos, 'Una vuelta por el tool_use y otra por la respuesta final.');

        /* Primer pedido: imagen antes del texto, herramienta del manual, Flash y Bearer. */
        $primero = $pedidos[0]->data();
        $this->assertSame('deepseek-flash', $primero['model']);
        $this->assertSame('disabled', $primero['thinking']['type']);
        $this->assertSame(['Bearer ' . self::CLAVE], $pedidos[0]->header('Authorization'));
        $this->assertSame('get_manual_file', $primero['tools'][0]['name']);

        $bloques = $primero['messages'][0]['content'];
        $this->assertIsArray($bloques);
        $this->assertSame(['text', 'image', 'text'], array_map(function ($bloque) {
            return $bloque['type'];
        }, $bloques));
        $this->assertSame('base64', $bloques[1]['source']['type']);
        $this->assertSame('image/png', $bloques[1]['source']['media_type']);
        $this->assertSame(self::PNG_BASE64, $bloques[1]['source']['data']);

        /* Segundo pedido: el tool_result vuelve con el contenido del manual y el mismo modelo (hay imagen: no se cambia a Pro). */
        $segundo  = $pedidos[1]->data();
        $mensajes = $segundo['messages'];
        $ultimo   = end($mensajes);
        $this->assertSame('user', $ultimo['role']);
        $this->assertSame('tool_result', $ultimo['content'][0]['type']);
        $this->assertSame('toolu_01', $ultimo['content'][0]['tool_use_id']);
        $this->assertStringContainsString('Contenido de prueba del manual', (string) $ultimo['content'][0]['content']);
        $this->assertSame('deepseek-flash', $segundo['model']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ayudas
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
        $lead->contact_name = 'Rubén';
        $lead->company_name = 'Ferretería El Tornillo';
        $lead->status       = 'calificado';
        $lead->save();

        return $lead->refresh();
    }

    /**
     * Lead con una conversación corta (el motivo de recuperación la lee).
     *
     * @return Lead
     */
    private function crear_lead_con_mensajes(): Lead
    {
        $lead = $this->crear_lead();

        LeadMessage::create(['lead_id' => $lead->id, 'sender' => 'lead', 'content' => 'Dale, después te aviso.', 'status' => 'recibido']);
        LeadMessage::create(['lead_id' => $lead->id, 'sender' => 'agente', 'content' => '¿Cuándo retomamos?', 'status' => 'enviado']);

        return $lead->refresh();
    }

    /**
     * Ticket de WhatsApp con un mensaje de texto y otro con una captura adjunta.
     *
     * @return SupportTicket
     */
    private function crear_ticket_con_imagen(): SupportTicket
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
            'body'              => 'Me sale este cartel al facturar',
            'delivered_at'      => now()->subMinutes(5),
        ]);

        $mensaje = SupportMessage::create([
            'support_ticket_id' => $ticket->id,
            'sender_type'       => 'user',
            'kind'              => 'image',
            'body'              => '',
            'delivered_at'      => now(),
        ]);

        $path      = 'support_messages/' . $ticket->id . '/captura.png';
        $contenido = base64_decode(self::PNG_BASE64);
        Storage::disk('public')->put($path, $contenido);

        SupportMessageAttachment::create([
            'support_message_id' => $mensaje->id,
            'disk'               => 'public',
            'path'               => $path,
            'mime'               => 'image/png',
            'size'               => strlen($contenido),
        ]);

        return $ticket;
    }

    /**
     * El agente de soporte con el repositorio de conocimiento "respondiendo" y la lectura del manual simulada.
     *
     * @return SupportAiSuggestionService
     */
    private function agente_con_repositorio(): SupportAiSuggestionService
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

            protected function github_get_file(string $path): string
            {
                return 'Contenido de prueba del manual: ' . $path;
            }
        };
    }
}
