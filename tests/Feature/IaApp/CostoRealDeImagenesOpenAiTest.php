<?php

namespace Tests\Feature\IaApp;

use App\Jobs\EntregarImagenIaJob;
use App\Jobs\GenerarImagenOpenAiJob;
use App\Models\Admin;
use App\Models\AiImagePlan;
use App\Models\AiPlan;
use App\Models\Client;
use App\Models\ClientAiTokenUsage;
use App\Models\IaImagenPedido;
use App\Services\IaApp\CostoImagenOpenAi;
use App\Services\IaApp\IaImagenesService;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * Misión saldo-mensual-agentes (14/12/2026), plan §2.2, §12 y Addendum de coordinación: las imágenes de
 * OpenAI (`gpt-image-2`) se cobran por su COSTO REAL (tokens × tarifa oficial), una sola vez por uuid, y
 * descuentan del saldo mensual del plan de Agentes.
 *
 * Tarifa documentada (OpenAI, 14/12/2026, por millón de tokens): texto de entrada US$ 5, imagen de entrada
 * US$ 8, imagen de salida US$ 30; sin caché en la API directa. Ejemplo del contrato C1.4: 50 tokens de texto
 * y 1.056 de imagen de salida = US$ 0,031930.
 *
 * Lo que fijan estas pruebas:
 *  1. La tarifa vive en `config/ia_precios_imagenes.php` (sólo admin) y el cálculo es puro (`CostoImagenOpenAi`).
 *  2. Generación y edición cobran lo real; sin desglose de entrada se usa la tarifa superior (explícito);
 *     sin `usage` se cobra el estimado de siempre; un 200 sin imagen válida pero con `usage` queda fallida con
 *     su costo real.
 *  3. La entrega manda el campo `consumo` (string JSON de escalares), idéntico en cada reintento, sólo con
 *     costo real.
 *  4. El alta con contexto `saldo_ia` reserva contra el plan de Agentes (sin plan de imágenes aparte), con el
 *     límite tomado del plan asignado y nunca del request, serializa los pedidos y es idempotente por uuid.
 *  5. El reporte central suma las imágenes una vez y no crea filas de tokens.
 *
 * Nada sale a la red: OpenAI y el sistema del cliente van por `Http::fake()`; las bases son de prueba.
 */
class CostoRealDeImagenesOpenAiTest extends BaseDeLaAppIa
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Queue::fake();
        config(['ia_app.imagenes.openai_enabled' => true, 'ia_app.imagenes.openai_api_key' => 'simulada']);
    }

    /**
     * Vuelve el reloj a la normalidad.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ *
     |  Ayudantes
     * ------------------------------------------------------------------ */

    /**
     * Una imagen PNG válida en base64 (lo que devuelve OpenAI en `b64_json`).
     *
     * @return string
     */
    private function png_base64(): string
    {
        $archivo = UploadedFile::fake()->image('generada.png', 64, 64);

        return base64_encode(file_get_contents($archivo->getRealPath()));
    }

    /**
     * El mes corriente en Argentina, como lo calcula el servicio.
     *
     * @return string
     */
    private function periodo(): string
    {
        return now('America/Argentina/Buenos_Aires')->format('Y-m');
    }

    /**
     * Cliente con el circuito clásico: plan de imágenes con tope mensual (`ai_image_plans`).
     *
     * @param string $slug
     * @param string $tope
     *
     * @return Client
     */
    private function cliente_con_plan_de_imagenes(string $slug, string $tope = '5.00'): Client
    {
        $cliente = $this->crear_cliente($slug);
        $plan    = AiImagePlan::create(['nombre' => $slug, 'precio_ars' => 10000, 'tope_usd_mensual' => $tope, 'activo' => true]);

        $cliente->ai_image_plan_id = $plan->id;
        $cliente->ai_image_quality = 'medium';
        $cliente->save();

        return $cliente->fresh();
    }

    /**
     * Cliente con un plan de Agentes con saldo (`tope_gasto_usd_mensual`) y SIN plan de imágenes aparte.
     *
     * @param string      $slug
     * @param string|null $tope_usd Saldo del mes en dólares (null = sin tope).
     * @param bool        $activo
     *
     * @return Client
     */
    private function cliente_con_plan_de_agentes(string $slug, $tope_usd = '10.00', bool $activo = true): Client
    {
        $cliente = $this->crear_cliente($slug);
        $plan    = AiPlan::create([
            'nombre'                     => 'Agentes ' . $slug . ' ' . Str::random(4),
            'precio_usd'                 => 0,
            'precio_ars'                 => 51000,
            'tope_gasto_usd_mensual'     => $tope_usd,
            'tope_tokens_mensual'        => null,
            'tope_interacciones_diarias' => null,
            'activo'                     => $activo,
            'orden'                      => 99,
        ]);

        $cliente->ai_plan_id       = $plan->id;
        $cliente->ai_image_quality = 'medium';
        $cliente->save();

        return $cliente->fresh();
    }

    /**
     * El cuerpo del alta (contrato C2.1) con o sin el contexto `saldo_ia` del Addendum.
     *
     * @param Client      $client
     * @param int|null    $gasto_sin_imagenes Micro-USD que informa el ERP (null = sin contexto).
     * @param array       $cambios
     *
     * @return array<string, mixed>
     */
    private function alta(Client $client, $gasto_sin_imagenes = null, array $cambios = []): array
    {
        $cuerpo = array_merge([
            'client_uuid'     => $client->uuid,
            'uuid'            => (string) Str::uuid(),
            'prompt'          => 'Una placa para Instagram con la promo de taladros',
            'tamano'          => 'cuadrada',
            'estilo'          => 'fotográfico',
            'ai_message_id'   => 501,
            'requiere_openai' => true,
        ], $cambios);

        if ($gasto_sin_imagenes !== null) {
            $cuerpo['saldo_ia'] = ['periodo' => $this->periodo(), 'gasto_sin_imagenes_microusd' => $gasto_sin_imagenes];
        }

        return $cuerpo;
    }

    /**
     * Manda el alta con la clave del sistema.
     *
     * @param Client               $client
     * @param array<string, mixed> $cuerpo
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar_alta(Client $client, array $cuerpo)
    {
        return $this->postJson('/api/inbound/ia-imagenes', $cuerpo, ['X-Admin-Api-Key' => (string) $client->inbound_api_key]);
    }

    /**
     * Da de alta un pedido y corre la generación con la respuesta de OpenAI indicada.
     *
     * @param Client               $client
     * @param array<string, mixed> $respuesta_openai `usage` y lo que haga falta (data se completa solo).
     * @param array<string, mixed> $cambios_del_alta
     * @param int|null             $gasto_sin_imagenes
     *
     * @return IaImagenPedido
     */
    private function generar(Client $client, array $respuesta_openai, array $cambios_del_alta = [], $gasto_sin_imagenes = null): IaImagenPedido
    {
        $cuerpo = $this->alta($client, $gasto_sin_imagenes, $cambios_del_alta);
        $this->fakear(['api.openai.com/*' => Http::response($respuesta_openai, 200)]);

        $this->enviar_alta($client, $cuerpo)->assertStatus(201);

        $pedido = IaImagenPedido::where('uuid', $cuerpo['uuid'])->firstOrFail();
        (new GenerarImagenOpenAiJob($pedido->id))->handle(app(IaImagenesService::class));

        return $pedido->fresh();
    }

    /**
     * Una respuesta de OpenAI con imagen y el `usage` indicado.
     *
     * @param array<string, mixed>|null $usage
     *
     * @return array<string, mixed>
     */
    private function openai_ok($usage): array
    {
        $cuerpo = ['data' => [['b64_json' => $this->png_base64()]]];

        if ($usage !== null) {
            $cuerpo['usage'] = $usage;
        }

        return $cuerpo;
    }

    /**
     * El usage del ejemplo documentado: 50 tokens de texto y 1.056 de imagen de salida.
     *
     * @return array<string, mixed>
     */
    private function usage_documentado(): array
    {
        return [
            'input_tokens'         => 50,
            'input_tokens_details' => ['text_tokens' => 50, 'image_tokens' => 0],
            'output_tokens'        => 1056,
        ];
    }

    /* ------------------------------------------------------------------ *
     |  1. Tarifa y cálculo
     * ------------------------------------------------------------------ */

    /**
     * La tarifa documentada vive en config, sólo del lado del admin, en USD por millón de tokens.
     *
     * @return void
     */
    public function test_la_tarifa_documentada_de_gpt_image_2_es_5_8_30(): void
    {
        $tarifa = config('ia_precios_imagenes.gpt-image-2');

        $this->assertIsArray($tarifa);
        $this->assertEquals(5, $tarifa['texto_entrada']);
        $this->assertEquals(8, $tarifa['imagen_entrada']);
        $this->assertEquals(30, $tarifa['imagen_salida']);
        $this->assertArrayNotHasKey('gpt-image-2', (array) config('ia_precios'), 'La tabla de texto viaja a empresa: no lleva imágenes.');
    }

    /**
     * El cálculo puro con la tarifa documentada: el ejemplo de C1.4 (US$ 0,031930), una edición con imagen de
     * entrada, el desglose ausente (toda la entrada a la tarifa superior, dicho explícitamente) y los usos
     * inservibles.
     *
     * @return void
     */
    public function test_el_calculo_puro_usa_la_tarifa_documentada(): void
    {
        $ejemplo = CostoImagenOpenAi::desde_uso($this->usage_documentado(), 'gpt-image-2');
        $this->assertSame(31930, $ejemplo['microusd']);
        $this->assertSame(50, $ejemplo['tokens_entrada']);
        $this->assertSame(1056, $ejemplo['tokens_salida']);
        $this->assertFalse($ejemplo['entrada_sin_desglose']);

        // Edición: 100 de texto × 5 + 900 de imagen × 8 + 1.056 de salida × 30 = 500 + 7.200 + 31.680.
        $edicion = CostoImagenOpenAi::desde_uso([
            'input_tokens' => 1000, 'input_tokens_details' => ['text_tokens' => 100, 'image_tokens' => 900], 'output_tokens' => 1056,
        ], 'gpt-image-2');
        $this->assertSame(39380, $edicion['microusd']);

        // Sin desglose: los 50 de entrada van a la tarifa superior (8): 400 + 31.680.
        $sin_desglose = CostoImagenOpenAi::desde_uso(['input_tokens' => 50, 'output_tokens' => 1056], 'gpt-image-2');
        $this->assertSame(32080, $sin_desglose['microusd']);
        $this->assertTrue($sin_desglose['entrada_sin_desglose']);

        $this->assertNull(CostoImagenOpenAi::desde_uso(null, 'gpt-image-2'));
        $this->assertNull(CostoImagenOpenAi::desde_uso(['input_tokens' => 50], 'gpt-image-2'));
        $this->assertNull(CostoImagenOpenAi::desde_uso(['input_tokens' => -1, 'output_tokens' => 10], 'gpt-image-2'));
        $this->assertNull(CostoImagenOpenAi::desde_uso(['input_tokens' => '50', 'output_tokens' => 1.5], 'gpt-image-2'));
        $this->assertNull(CostoImagenOpenAi::desde_uso($this->usage_documentado(), 'otro-modelo-sin-tarifa'), 'Sin tarifa no se inventa costo.');
    }

    /* ------------------------------------------------------------------ *
     |  2. El cobro al finalizar
     * ------------------------------------------------------------------ */

    /**
     * Generación sin referencia: cobra US$ 0,031930, libera la reserva y guarda los tokens.
     *
     * @return void
     */
    public function test_la_generacion_cobra_el_costo_real_y_libera_la_reserva(): void
    {
        $pedido = $this->generar($this->cliente_con_plan_de_imagenes('costo-generacion'), $this->openai_ok($this->usage_documentado()));

        $this->assertSame('lista', $pedido->estado);
        $this->assertSame('uso', $pedido->costo_origen);
        $this->assertSame(31930, $pedido->costo_cobrado_microusd);
        $this->assertNull($pedido->costo_reservado_microusd);
        $this->assertSame(50, (int) $pedido->tokens_entrada);
        $this->assertSame(1056, (int) $pedido->tokens_salida);
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.openai.com/v1/images/generations';
        });
    }

    /**
     * Edición con referencia: la imagen de entrada se cobra a su tarifa.
     *
     * @return void
     */
    public function test_la_edicion_cobra_la_entrada_de_imagen_a_su_tarifa(): void
    {
        $pedido = $this->generar(
            $this->cliente_con_plan_de_imagenes('costo-edicion'),
            $this->openai_ok([
                'input_tokens' => 1000, 'input_tokens_details' => ['text_tokens' => 100, 'image_tokens' => 900], 'output_tokens' => 1056,
            ]),
            ['referencia_base64' => $this->png_base64()]
        );

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.openai.com/v1/images/edits';
        });
        $this->assertSame('uso', $pedido->costo_origen);
        $this->assertSame(39380, $pedido->costo_cobrado_microusd);
    }

    /**
     * Sin `input_tokens_details` toda la entrada va a la tarifa más cara.
     *
     * @return void
     */
    public function test_sin_desglose_de_entrada_se_cobra_con_la_tarifa_superior(): void
    {
        $pedido = $this->generar(
            $this->cliente_con_plan_de_imagenes('costo-sin-desglose'),
            $this->openai_ok(['input_tokens' => 50, 'output_tokens' => 1056])
        );

        $this->assertSame('uso', $pedido->costo_origen);
        $this->assertSame(32080, $pedido->costo_cobrado_microusd);
    }

    /**
     * Sin `usage` se cobra el estimado de siempre y se marca como estimado.
     *
     * @return void
     */
    public function test_sin_usage_cobra_el_estimado_como_hoy(): void
    {
        $pedido = $this->generar($this->cliente_con_plan_de_imagenes('costo-estimado'), $this->openai_ok(null));

        $this->assertSame('lista', $pedido->estado);
        $this->assertSame('estimado', $pedido->costo_origen);
        $this->assertSame(65000, $pedido->costo_cobrado_microusd);
        $this->assertNull($pedido->costo_reservado_microusd);
    }

    /**
     * Un 200 con `usage` pero sin imagen válida: fallida, con el costo real cobrado y sin reserva colgada.
     *
     * @return void
     */
    public function test_un_200_sin_imagen_valida_pero_con_usage_queda_fallida_con_costo_real(): void
    {
        $pedido = $this->generar(
            $this->cliente_con_plan_de_imagenes('costo-fallida'),
            ['data' => [['b64_json' => '']], 'usage' => $this->usage_documentado()]
        );

        $this->assertSame('fallida', $pedido->estado);
        $this->assertSame('uso', $pedido->costo_origen);
        $this->assertSame(31930, $pedido->costo_cobrado_microusd);
        $this->assertNull($pedido->costo_reservado_microusd);
    }

    /**
     * Repetir el job no vuelve a llamar a OpenAI ni a cobrar: una sola vez por uuid.
     *
     * @return void
     */
    public function test_repetir_el_job_no_cobra_dos_veces(): void
    {
        $pedido = $this->generar($this->cliente_con_plan_de_imagenes('costo-una-vez'), $this->openai_ok($this->usage_documentado()));

        (new GenerarImagenOpenAiJob($pedido->id))->handle(app(IaImagenesService::class));
        app(IaImagenesService::class)->finalizar_openai($pedido->id, null, ['input_tokens' => 9, 'output_tokens' => 9999], 'otra vez');

        Http::assertSentCount(1);
        $this->assertSame(31930, $pedido->fresh()->costo_cobrado_microusd);
    }

    /* ------------------------------------------------------------------ *
     |  3. La entrega y el campo `consumo`
     * ------------------------------------------------------------------ */

    /**
     * El `consumo` del multipart, ya decodificado, o null si no viajó.
     *
     * @param Request $pedido_http
     *
     * @return array<string, mixed>|null
     */
    private function consumo_de(Request $pedido_http)
    {
        $campo = collect($pedido_http->data())->firstWhere('name', 'consumo');

        return $campo === null ? null : ['crudo' => $campo['contents'], 'json' => json_decode($campo['contents'], true)];
    }

    /**
     * Con costo real la entrega manda `consumo` (string JSON de escalares, contrato §12.1) y es idéntico
     * en el reintento tras un 500.
     *
     * @return void
     */
    public function test_la_entrega_manda_el_consumo_escalar_igual_en_cada_reintento(): void
    {
        $client = $this->cliente_con_plan_de_imagenes('entrega-consumo');
        $pedido = $this->generar($client, $this->openai_ok($this->usage_documentado()));
        $url    = $this->base($client) . '/api/admin-sync/ia-imagenes/' . $pedido->uuid . '/resultado';

        $this->fakear([$url => Http::sequence()->push('caido', 500)->push(['ok' => true, 'estado' => 'lista'], 200)]);

        app()->call([new EntregarImagenIaJob($pedido->id), 'handle']);
        $this->assertSame('lista', $pedido->fresh()->estado, 'El 500 deja el pedido para reintentar.');
        app()->call([new EntregarImagenIaJob($pedido->id), 'handle']);
        $this->assertSame('entregada', $pedido->fresh()->estado);

        $enviados = collect(Http::recorded())->map(function ($par) {
            return $this->consumo_de($par[0]);
        })->all();

        $this->assertCount(2, $enviados);
        $this->assertNotNull($enviados[0]);
        $this->assertSame($enviados[0]['crudo'], $enviados[1]['crudo'], 'El reintento manda el mismo consumo.');

        $json = $enviados[0]['json'];
        $this->assertSame(1, $json['version']);
        $this->assertSame('gpt-image-2', $json['modelo']);
        $this->assertSame('0.031930', $json['costo_usd']);
        $this->assertSame(50, $json['input_tokens']);
        $this->assertSame(1056, $json['output_tokens']);
        $this->assertSame(50, $json['input_text_tokens']);
        $this->assertSame(0, $json['input_image_tokens']);
        $this->assertSame(1056, $json['output_image_tokens']);
        foreach ($json as $clave => $valor) {
            $this->assertTrue(is_scalar($valor), 'El campo ' . $clave . ' del consumo tiene que ser escalar.');
        }

        // Los campos de siempre no cambian de forma: `consumo` es un campo multipart más, de texto.
        Http::assertSent(function (Request $pedido_http) {
            $consumo = collect($pedido_http->data())->firstWhere('name', 'consumo');

            return $pedido_http->isMultipart() && $pedido_http->hasFile('imagen') && is_string($consumo['contents']);
        });
    }

    /**
     * El `consumo` lleva `periodo` (el mes de reserva) aunque la entrega ocurra en otro mes; sin un YYYY-MM válido no va.
     *
     * @return void
     */
    public function test_el_consumo_trae_el_periodo_de_reserva_si_es_valido(): void
    {
        $client = $this->cliente_con_plan_de_imagenes('entrega-periodo');
        $pedido = $this->generar($client, $this->openai_ok($this->usage_documentado()));
        $pedido->periodo_consumo = '2026-10';
        $pedido->save();
        $url = $this->base($client) . '/api/admin-sync/ia-imagenes/' . $pedido->uuid . '/resultado';
        $this->fakear([$url => Http::response(['ok' => true, 'estado' => 'lista'], 200)]);

        app()->call([new EntregarImagenIaJob($pedido->id), 'handle']);

        Http::assertSent(function (Request $pedido_http) {
            $consumo = $this->consumo_de($pedido_http);

            return $consumo !== null && $consumo['json']['periodo'] === '2026-10';
        });
    }

    /**
     * Con un periodo que no es YYYY-MM válido el `consumo` no lleva `periodo`.
     *
     * @return void
     */
    public function test_el_consumo_no_trae_periodo_si_no_es_un_mes_valido(): void
    {
        $client = $this->cliente_con_plan_de_imagenes('entrega-periodo-malo');
        $pedido = $this->generar($client, $this->openai_ok($this->usage_documentado()));
        $pedido->periodo_consumo = '2026-13';
        $pedido->save();
        $url = $this->base($client) . '/api/admin-sync/ia-imagenes/' . $pedido->uuid . '/resultado';
        $this->fakear([$url => Http::response(['ok' => true, 'estado' => 'lista'], 200)]);

        app()->call([new EntregarImagenIaJob($pedido->id), 'handle']);

        Http::assertSent(function (Request $pedido_http) {
            $consumo = $this->consumo_de($pedido_http);

            return $consumo !== null && !array_key_exists('periodo', $consumo['json']);
        });
    }

    /**
     * Con costo estimado (o sin costo) la entrega NO manda `consumo`: empresa no suma uso ficticio.
     *
     * @return void
     */
    public function test_con_costo_estimado_la_entrega_no_manda_consumo(): void
    {
        $client = $this->cliente_con_plan_de_imagenes('entrega-estimado');
        $pedido = $this->generar($client, $this->openai_ok(null));
        $url    = $this->base($client) . '/api/admin-sync/ia-imagenes/' . $pedido->uuid . '/resultado';
        $this->fakear([$url => Http::response(['ok' => true, 'estado' => 'lista'], 200)]);

        app()->call([new EntregarImagenIaJob($pedido->id), 'handle']);

        Http::assertSent(function (Request $pedido_http) {
            return $this->consumo_de($pedido_http) === null;
        });
        $this->assertSame('entregada', $pedido->fresh()->estado);
    }

    /**
     * Una fallida con costo real también lo informa.
     *
     * @return void
     */
    public function test_la_entrega_de_una_fallida_con_costo_real_manda_consumo(): void
    {
        $client = $this->cliente_con_plan_de_imagenes('entrega-fallida');
        $pedido = $this->generar($client, ['data' => [['b64_json' => '']], 'usage' => $this->usage_documentado()]);
        $url    = $this->base($client) . '/api/admin-sync/ia-imagenes/' . $pedido->uuid . '/resultado';
        $this->fakear([$url => Http::response(['ok' => true, 'estado' => 'fallida'], 200)]);

        app()->call([new EntregarImagenIaJob($pedido->id), 'handle']);

        Http::assertSent(function (Request $pedido_http) {
            $estado  = collect($pedido_http->data())->firstWhere('name', 'estado');
            $consumo = $this->consumo_de($pedido_http);

            return $estado['contents'] === 'fallida' && $consumo !== null && $consumo['json']['costo_usd'] === '0.031930';
        });
    }

    /* ------------------------------------------------------------------ *
     |  4. Reserva contra el saldo del plan de Agentes (Addendum)
     * ------------------------------------------------------------------ */

    /**
     * Con plan de Agentes con saldo y contexto `saldo_ia`, el alta reserva sin plan de imágenes aparte y el
     * saldo queda visible en la respuesta: tope, usado (gasto informado + imágenes + esta) y disponible.
     *
     * @return void
     */
    public function test_el_alta_con_plan_de_agentes_reserva_sin_plan_de_imagenes_y_muestra_el_saldo(): void
    {
        $client = $this->cliente_con_plan_de_agentes('saldo-visible', '10.00');
        $this->assertNull($client->ai_image_plan_id);

        $r = $this->enviar_alta($client, $this->alta($client, 9000000));

        $r->assertStatus(201)->assertJsonPath('proveedor', 'openai');
        $r->assertJsonPath('saldo_ia.periodo', $this->periodo());
        $r->assertJsonPath('saldo_ia.tope_microusd', 10000000);
        $r->assertJsonPath('saldo_ia.usado_microusd', 9065000);
        $r->assertJsonPath('saldo_ia.disponible_microusd', 935000);

        $pedido = IaImagenPedido::where('client_id', $client->id)->firstOrFail();
        $this->assertSame(65000, $pedido->costo_reservado_microusd);
        $this->assertSame($this->periodo(), $pedido->periodo_consumo);
    }

    /**
     * Dos pedidos con saldo para uno: el primero reserva y el segundo corta con 429, sin fila nueva. Con el
     * costo real (menor que el estimado) el saldo liberado alcanza para el segundo.
     *
     * @return void
     */
    public function test_dos_pedidos_con_saldo_para_uno_se_serializan_y_el_costo_real_libera_el_saldo(): void
    {
        $client = $this->cliente_con_plan_de_agentes('saldo-serializado', '10.00');
        $gasto  = 9900000;

        $primero = $this->alta($client, $gasto);
        $this->enviar_alta($client, $primero)->assertStatus(201);

        $segundo = $this->alta($client, $gasto);
        $this->enviar_alta($client, $segundo)->assertStatus(429)->assertJsonPath('code', 'saldo_ia_agotado');
        $this->assertSame(1, IaImagenPedido::where('client_id', $client->id)->count());
        $this->assertDatabaseMissing('ia_imagen_pedidos', ['uuid' => $segundo['uuid']]);

        // El primero termina con su costo real (US$ 0,031930 < 0,065 reservados): ahora el segundo cabe.
        $this->fakear(['api.openai.com/*' => Http::response($this->openai_ok($this->usage_documentado()), 200)]);
        $pedido = IaImagenPedido::where('uuid', $primero['uuid'])->firstOrFail();
        (new GenerarImagenOpenAiJob($pedido->id))->handle(app(IaImagenesService::class));
        $this->assertSame(31930, $pedido->fresh()->costo_cobrado_microusd);

        $this->enviar_alta($client, $segundo)->assertStatus(201);
    }

    /**
     * Lo ya gastado en imágenes del mes cuenta (cobrado o reservado) además del gasto informado por el ERP.
     *
     * @return void
     */
    public function test_las_imagenes_del_mes_ya_cobradas_restan_del_saldo(): void
    {
        $client = $this->cliente_con_plan_de_agentes('saldo-previas', '10.00');

        IaImagenPedido::create([
            'client_id' => $client->id, 'uuid' => (string) Str::uuid(), 'ai_message_id' => 1, 'prompt' => 'p', 'tamano' => 'cuadrada',
            'estado' => 'entregada', 'proveedor' => 'openai', 'calidad' => 'medium', 'periodo_consumo' => $this->periodo(),
            'costo_cobrado_microusd' => 4960000, 'costo_origen' => 'uso',
        ]);

        // 5.000.000 informados + 4.960.000 de imágenes + 65.000 estimados = 10.025.000 > 10.000.000.
        $this->enviar_alta($client, $this->alta($client, 5000000))->assertStatus(429)->assertJsonPath('code', 'saldo_ia_agotado');
        // Con 4.900.000 informados cabe (9.925.000).
        $this->enviar_alta($client, $this->alta($client, 4900000))->assertStatus(201);
    }

    /**
     * La calidad alta estima US$ 0,23 contra el saldo.
     *
     * @return void
     */
    public function test_la_calidad_alta_reserva_su_estimacion_contra_el_saldo(): void
    {
        $client = $this->cliente_con_plan_de_agentes('saldo-alta', '10.00');
        $client->ai_image_quality = 'high';
        $client->save();

        $this->enviar_alta($client, $this->alta($client, 9800000))->assertStatus(429);
        $this->enviar_alta($client, $this->alta($client, 9700000))->assertStatus(201)->assertJsonPath('saldo_ia.usado_microusd', 9930000);
    }

    /**
     * El límite sale del plan asignado, nunca del request: un `tope` o `tope_usd` colado no sirve.
     *
     * @return void
     */
    public function test_el_limite_sale_del_plan_y_no_del_request(): void
    {
        $client = $this->cliente_con_plan_de_agentes('saldo-request', '0.10');

        $cuerpo = $this->alta($client, 50000);
        $cuerpo['saldo_ia']['tope_microusd'] = 999000000;
        $cuerpo['saldo_ia']['tope_usd']      = 999;
        $cuerpo['tope_usd_mensual']          = 999;

        $this->enviar_alta($client, $cuerpo)->assertStatus(429)->assertJsonPath('code', 'saldo_ia_agotado');
    }

    /**
     * Contexto presente y tope positivo habilita SÓLO la reserva del plan de Agentes: el plan de imágenes
     * aparte, si lo hubiera, no pone un segundo límite monetario.
     *
     * @return void
     */
    public function test_con_contexto_no_se_aplica_un_segundo_limite_del_plan_de_imagenes(): void
    {
        $client = $this->cliente_con_plan_de_agentes('saldo-sin-segundo', '10.00');
        $plan   = AiImagePlan::create(['nombre' => 'chico', 'precio_ars' => 1, 'tope_usd_mensual' => '0.01', 'activo' => true]);
        $client->ai_image_plan_id = $plan->id;
        $client->save();

        $this->enviar_alta($client, $this->alta($client, 1000000))->assertStatus(201);
    }

    /**
     * Sin contexto, con plan sin tope, con plan de Agentes dado de baja o sin plan: el circuito del plan de
     * imágenes de siempre (ERP anterior), que sin plan de imágenes responde 422.
     *
     * @return void
     */
    public function test_sin_contexto_o_sin_tope_efectivo_sigue_el_circuito_del_plan_de_imagenes(): void
    {
        $sin_contexto = $this->cliente_con_plan_de_agentes('saldo-sin-contexto', '10.00');
        $this->enviar_alta($sin_contexto, $this->alta($sin_contexto))->assertStatus(422)->assertJsonPath('code', 'sin_plan_imagenes');

        $sin_tope = $this->cliente_con_plan_de_agentes('saldo-sin-tope', null);
        $this->enviar_alta($sin_tope, $this->alta($sin_tope, 0))->assertStatus(422)->assertJsonPath('code', 'sin_plan_imagenes');

        $de_baja = $this->cliente_con_plan_de_agentes('saldo-de-baja', '10.00', false);
        $this->enviar_alta($de_baja, $this->alta($de_baja, 0))->assertStatus(422)->assertJsonPath('code', 'sin_plan_imagenes');

        $sin_plan = $this->crear_cliente('saldo-sin-plan');
        $this->enviar_alta($sin_plan, $this->alta($sin_plan, 0))->assertStatus(422)->assertJsonPath('code', 'sin_plan_imagenes');

        $this->assertSame(0, IaImagenPedido::whereIn('client_id', [$sin_contexto->id, $sin_tope->id, $de_baja->id, $sin_plan->id])->count());
    }

    /**
     * El mismo uuid otra vez es idempotente: 200 y ninguna segunda reserva.
     *
     * @return void
     */
    public function test_el_mismo_uuid_no_reserva_dos_veces(): void
    {
        $client = $this->cliente_con_plan_de_agentes('saldo-idempotente', '10.00');
        $cuerpo = $this->alta($client, 9900000);

        $this->enviar_alta($client, $cuerpo)->assertStatus(201);
        $this->enviar_alta($client, $cuerpo)->assertStatus(200);

        $this->assertSame(1, IaImagenPedido::where('uuid', $cuerpo['uuid'])->count());
        $this->assertSame(65000, (int) IaImagenPedido::where('client_id', $client->id)->sum('costo_reservado_microusd'));
    }

    /**
     * Un contexto mal formado da 422 y no crea nada; un período que no es el mes corriente de Argentina
     * también (no se reserva contra otro mes).
     *
     * @return void
     */
    public function test_un_contexto_invalido_da_422_y_no_reserva(): void
    {
        $client = $this->cliente_con_plan_de_agentes('saldo-invalido', '10.00');

        foreach ([
            ['periodo' => $this->periodo(), 'gasto_sin_imagenes_microusd' => -1],
            ['periodo' => $this->periodo(), 'gasto_sin_imagenes_microusd' => 'mucho'],
            ['periodo' => $this->periodo(), 'gasto_sin_imagenes_microusd' => 1.5],
            ['periodo' => '12/2026', 'gasto_sin_imagenes_microusd' => 0],
            ['gasto_sin_imagenes_microusd' => 0],
        ] as $saldo) {
            $cuerpo = $this->alta($client);
            $cuerpo['saldo_ia'] = $saldo;
            $this->enviar_alta($client, $cuerpo)->assertStatus(422);
        }

        $cuerpo = $this->alta($client);
        $cuerpo['saldo_ia'] = ['periodo' => '2020-01', 'gasto_sin_imagenes_microusd' => 0];
        $this->enviar_alta($client, $cuerpo)->assertStatus(422);

        $this->assertSame(0, IaImagenPedido::where('client_id', $client->id)->count());
    }

    /* ------------------------------------------------------------------ *
     |  5. Reporte central
     * ------------------------------------------------------------------ */

    /**
     * Admin autenticado para los endpoints del panel.
     *
     * @return void
     */
    private function admin_logueado(): void
    {
        $admin           = new Admin();
        $admin->name     = 'Admin de imágenes';
        $admin->email    = 'imagenes-' . Str::random(8) . '@test.local';
        $admin->password = bcrypt('secret');
        $admin->save();

        Sanctum::actingAs($admin);
    }

    /**
     * Inserta un pedido de imagen ya cobrado.
     *
     * @param Client      $client
     * @param int         $microusd
     * @param string      $origen   'uso' | 'estimado'
     * @param string|null $periodo  Mes de consumo (por defecto el corriente).
     *
     * @return void
     */
    private function pedido_cobrado(Client $client, int $microusd, string $origen, $periodo = null): void
    {
        IaImagenPedido::create([
            'client_id' => $client->id, 'uuid' => (string) Str::uuid(), 'ai_message_id' => 1, 'prompt' => 'p', 'tamano' => 'cuadrada',
            'estado' => 'entregada', 'proveedor' => 'openai', 'calidad' => 'medium',
            'periodo_consumo' => $periodo === null ? $this->periodo() : $periodo,
            'costo_cobrado_microusd' => $microusd, 'costo_origen' => $origen,
            'tokens_entrada' => $origen === 'uso' ? 50 : null, 'tokens_salida' => $origen === 'uso' ? 1056 : null,
        ]);
    }

    /**
     * El gasto del mes de la ficha suma las imágenes con costo real una vez, informa las estimadas aparte y
     * no crea ninguna fila de tokens (no hay doble conteo con el espejo del ERP).
     *
     * @return void
     */
    public function test_el_gasto_del_mes_suma_las_imagenes_una_vez_sin_tocar_los_tokens(): void
    {
        $this->admin_logueado();
        $client = $this->cliente_con_plan_de_agentes('reporte-ficha', '10.00');
        $filas_antes = ClientAiTokenUsage::count();

        DB::table('client_ai_token_usages')->insert([
            'client_id' => $client->id, 'fecha' => now('America/Argentina/Buenos_Aires')->format('Y-m-01'), 'proceso' => 'chat_mensaje',
            'proveedor' => 'anthropic', 'modelo' => 'claude-sonnet-5', 'llamadas' => 1, 'input_tokens' => 1000000, 'output_tokens' => 0,
            'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->pedido_cobrado($client, 40000, 'uso');
        $this->pedido_cobrado($client, 60000, 'uso');
        $this->pedido_cobrado($client, 65000, 'estimado');
        $this->pedido_cobrado($client, 999000, 'uso', '2020-01');

        $r = $this->getJson('/api/admin/client/' . $client->id . '/tokens')->assertStatus(200);

        $this->assertSame(2, (int) $r->json('gasto_del_mes.imagenes.cantidad'));
        $this->assertEqualsWithDelta(0.10, $r->json('gasto_del_mes.imagenes.costo_usd'), 0.0000001);
        $this->assertSame(100, (int) $r->json('gasto_del_mes.imagenes.tokens_entrada'));
        $this->assertSame(2112, (int) $r->json('gasto_del_mes.imagenes.tokens_salida'));
        $this->assertSame(1, (int) $r->json('gasto_del_mes.imagenes.sin_uso_informado'));
        $this->assertEqualsWithDelta(2.00, $r->json('gasto_del_mes.costo_tokens_usd'), 0.0000001);
        $this->assertEqualsWithDelta(2.10, $r->json('gasto_del_mes.costo_usd'), 0.0000001, 'Total = tokens + Serper + imágenes con costo real.');
        $this->assertSame($filas_antes + 1, ClientAiTokenUsage::count(), 'Sólo la fila sembrada: las imágenes no crean filas de tokens.');

        // Pedirlo otra vez no duplica nada.
        $de_nuevo = $this->getJson('/api/admin/client/' . $client->id . '/tokens')->assertStatus(200);
        $this->assertEquals($r->json('gasto_del_mes'), $de_nuevo->json('gasto_del_mes'));
    }

    /**
     * El resumen global trae las imágenes por negocio del rango y `totales` de tokens no se mueve.
     *
     * @return void
     */
    public function test_el_resumen_global_trae_las_imagenes_por_cliente_sin_mover_los_totales(): void
    {
        $this->admin_logueado();
        $a = $this->cliente_con_plan_de_agentes('reporte-global-a', '10.00');
        $b = $this->cliente_con_plan_de_agentes('reporte-global-b', '10.00');

        $url = '/api/admin/tokens/resumen?desde=' . now('America/Argentina/Buenos_Aires')->format('Y-m-01')
            . '&hasta=' . now('America/Argentina/Buenos_Aires')->format('Y-m-d');

        $antes = $this->getJson($url)->assertStatus(200);

        $this->pedido_cobrado($a, 40000, 'uso');
        $this->pedido_cobrado($a, 60000, 'uso');
        $this->pedido_cobrado($b, 20000, 'uso');
        $this->pedido_cobrado($b, 65000, 'estimado');

        $r = $this->getJson($url)->assertStatus(200);

        $this->assertSame(3, (int) $r->json('imagenes.cantidad'));
        $this->assertEqualsWithDelta(0.12, $r->json('imagenes.costo_usd'), 0.0000001);
        $this->assertCount(2, $r->json('imagenes.por_cliente'));
        $this->assertSame((int) $a->id, (int) $r->json('imagenes.por_cliente.0.client_id'));
        $this->assertEqualsWithDelta(0.10, $r->json('imagenes.por_cliente.0.costo_usd'), 0.0000001);
        $this->assertSame(2, (int) $r->json('imagenes.por_cliente.0.cantidad'));
        $this->assertArrayHasKey('nombre', $r->json('imagenes.por_cliente.0'));
        $this->assertEquals($antes->json('totales'), $r->json('totales'));
    }
}
