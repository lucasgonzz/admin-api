<?php

namespace Tests\Feature\Cobranzas;

use App\Models\AdminSetting;
use App\Models\AiPlan;
use App\Models\Client;
use App\Models\ComerciocityAfipConfig;
use App\Models\MensualidadInvoice;
use App\Models\MensualidadPeriodo;
use App\Http\Controllers\Pdf\MensualidadFacturaPdf;
use App\Services\Afip\AfipFacturacionService;
use App\Services\Afip\AfipWsfeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * El paquete de IA asignado se cobra en la mensualidad (misión mensualidad-paquete-ia, 9/12/2026).
 *
 * Pedido de Lucas: «cada paquete de tokens tiene su precio en dólares, y al momento de cobrar la
 * mensualidad aparece pesificado (el usuario desde el admin debería poder editar esa cotización); la
 * cotización debe obtenerse vía API usando el promedio del valor del blue».
 *
 * Lo que fijan estas pruebas (alcance de `.mision/PLAN-CONFIRMADO.md`):
 *
 *  1. Cargo = round(AiPlan.precio_usd × cotización, 2). Con compra 1.400 y venta 1.600 la cotización es
 *     1.500: base 50.000 + USD 40 = 110.000; con USD 60 = 140.000. `clients.total_mensualidad` sigue
 *     siendo la base del ERP (50.000).
 *  2. La cotización sale de DolarApi (`GET https://dolarapi.com/v1/dolares/blue`, promedio compra/venta),
 *     o de un valor manual persistente (`PUT cobranzas/cotizacion-ia`); `null` vuelve a la API. Si no hay
 *     cotización válida no se cobra menos ni se cae a la venta ni a la cotización comercial.
 *  3. Sólo se cobra con paquete asignado Y Agentes de IA confirmada activa por el sistema del cliente.
 *     Un error de red no pisa la última confirmación; una desactivación confirmada o quitar el paquete
 *     sacan el cargo. Un cliente que ya tenía el paquete no se cobra solo: se confirma consultando.
 *  4. Los meses afirmados (pagados, parciales) y facturados conservan su importe al cambiar el paquete;
 *     un mes pasado sin registro no recibe el cargo retroactivo.
 *  5. La Factura C totaliza el importe con el paquete y guarda el desglose en
 *     `mensualidad_invoices.detalle` (JSON, cast array): `detalle.paquete_ia = {nombre, precio_usd,
 *     cotizacion, importe}`. El PDF imprime el renglón del paquete y la base = total − cargo, y no cambia
 *     si después cambia el paquete.
 *
 * Nada sale a la red: DolarApi, la puerta `plan-ia` y la puerta `agentes-ia` del cliente van por
 * `Http::fake()` (`fakear()`), el WSFE por un `AfipWsfeService` falso que sólo reemplaza el transporte
 * SOAP, y el QR del PDF por una subclase con `url_exists()` en false.
 *
 * Costura de WSFE (la única que se pide al código): `AfipFacturacionService` obtiene el cliente WSFE
 * autenticado desde `protected function abrir_wsfe($config)` (WSAA + TA + `AfipWsfeService`), sin tipo de
 * retorno declarado, y su constructor se puede llamar sin argumentos (dependencias opcionales, como
 * `ClientAgentesIaService`). La prueba sobreescribe sólo ese método; la emisión, el cálculo del total y la
 * persistencia son los reales.
 */
class MensualidadPaqueteIaTest extends BaseDeCobranzas
{
    /** Mes anterior al corriente (HOY = 15/9/2026): un mes histórico. */
    const MES_ANTERIOR = '2026-08';

    /** Base ERP de los clientes de estas pruebas. */
    const BASE = 50000;

    /** Promedio de compra 1.400 y venta 1.600. */
    const COTIZACION_PROMEDIO = 1500;

    /** URL del proveedor de la cotización. */
    const URL_DOLAR_BLUE = 'https://dolarapi.com/v1/dolares/blue';

    /**
     * Respuesta actual de la puerta `agentes-ia` del cliente (la que usan GET y PUT). Se cambia con
     * `agentes_ia_responde()`.
     *
     * @var mixed
     */
    protected $puerta_agentes_ia;

    /**
     * Respuesta actual de DolarApi. Se cambia con `dolar_blue_responde()`.
     *
     * @var mixed
     */
    protected $respuesta_dolar_blue;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->admin_logueado('Admin del paquete de IA');

        $this->puerta_agentes_ia    = Http::response(['ok' => true, 'activa' => true], 200);
        $this->respuesta_dolar_blue = Http::response($this->cuerpo_dolar_blue(1400, 1600), 200);

        $this->fakear();
    }

    /* ------------------------------------------------------------------ *
     |  Ayudantes
     * ------------------------------------------------------------------ */

    /**
     * Rearma el fake HTTP con las respuestas vigentes de DolarApi y de la puerta `agentes-ia`.
     *
     * Las rutas de mensualidad del cliente responden 404 (versión vieja) para que «Emitir factura» no
     * sincronice empleados ni toque la base ERP del cliente durante la prueba.
     *
     * @return void
     */
    protected function fakear(): void
    {
        $this->fakear_http([
            'dolarapi.com/*'               => $this->respuesta_dolar_blue,
            '*admin-sync/plan-ia*'         => Http::response(['ok' => true], 200),
            '*admin-sync/agentes-ia*'      => $this->puerta_agentes_ia,
            '*admin-sync/mensualidad-info*'   => Http::response([], 404),
            '*admin-sync/mensualidad-update*' => Http::response([], 404),
        ]);
    }

    /**
     * Cuerpo de DolarApi para el blue.
     *
     * @param mixed $compra
     * @param mixed $venta
     *
     * @return array<string, mixed>
     */
    protected function cuerpo_dolar_blue($compra, $venta): array
    {
        return [
            'moneda'             => 'USD',
            'casa'               => 'blue',
            'nombre'             => 'Blue',
            'compra'             => $compra,
            'venta'              => $venta,
            'fechaActualizacion' => '2026-09-15T12:55:00.000Z',
        ];
    }

    /**
     * Cambia lo que contesta DolarApi y vacía la caché de la cotización.
     *
     * @param mixed $respuesta Una `Http::response()`.
     *
     * @return void
     */
    protected function dolar_blue_responde($respuesta): void
    {
        $this->respuesta_dolar_blue = $respuesta;
        Cache::flush();
        $this->fakear();
    }

    /**
     * Cambia lo que contesta la puerta `agentes-ia` del cliente.
     *
     * @param mixed $respuesta Una `Http::response()`.
     *
     * @return void
     */
    protected function agentes_ia_responde($respuesta): void
    {
        $this->puerta_agentes_ia = $respuesta;
        $this->fakear();
    }

    /**
     * Un paquete de IA con nombre único (el seeder ya tiene «Básico», «Intermedio» y «Pro»).
     *
     * @param float $precio_usd
     * @param bool  $activo
     *
     * @return AiPlan
     */
    protected function sembrar_plan(float $precio_usd, bool $activo = true): AiPlan
    {
        return AiPlan::create([
            'nombre'                     => 'Paquete IA ' . Str::random(8),
            'precio_usd'                 => $precio_usd,
            'tope_tokens_mensual'        => 1000000,
            'tope_interacciones_diarias' => 20,
            'activo'                     => $activo,
            'orden'                      => 99,
        ]);
    }

    /**
     * Cliente con base ERP 50.000, conectado a su empresa-api (para las puertas `plan-ia` y
     * `agentes-ia`) y con CUIT para facturar.
     *
     * @param array<string, mixed> $atributos
     *
     * @return Client
     */
    protected function cliente_base(array $atributos = []): Client
    {
        return $this->crear_cliente(array_merge([
            'precio_plan'        => self::BASE,
            'precio_por_cuenta'  => 0,
            'cantidad_empleados' => 0,
            'total_mensualidad'  => self::BASE,
            'api_url'            => 'https://api-paquete-ia-de-prueba.test',
            'api_key'            => 'clave-del-cliente',
            'afip_cuit'          => '30718863623',
        ], $atributos));
    }

    /**
     * Asigna un paquete por el endpoint real (`POST client/{id}/ai-plan`).
     *
     * @param Client   $client
     * @param int|null $plan_id
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function asignar(Client $client, $plan_id)
    {
        return $this->postJson('/api/admin/client/' . $client->id . '/ai-plan', ['ai_plan_id' => $plan_id]);
    }

    /**
     * Cliente con un paquete asignado y Agentes de IA activada en el acto (la puerta contesta ok).
     *
     * @param float $precio_usd
     *
     * @return array{0: Client, 1: AiPlan}
     */
    protected function cliente_con_paquete_activo(float $precio_usd = 40): array
    {
        $client = $this->cliente_base();
        $plan   = $this->sembrar_plan($precio_usd);

        $respuesta = $this->asignar($client, $plan->id);
        $respuesta->assertStatus(200);
        $this->assertSame('ok', $respuesta->json('agentes_ia.estado'), 'Fixture: la activación al asignar tiene que confirmar.');

        return [$client->fresh(), $plan];
    }

    /**
     * La respuesta de la tabla de Mensualidades.
     *
     * @param array<int, string> $meses
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function tabla(array $meses = [self::MES_ANTERIOR, self::MES_CORRIENTE])
    {
        $respuesta = $this->getJson('/api/admin/cobranzas/mensualidades?meses=' . implode(',', $meses));
        $respuesta->assertStatus(200);

        return $respuesta;
    }

    /**
     * La fila de un cliente en la tabla de Mensualidades.
     *
     * @param Client             $client
     * @param array<int, string> $meses
     *
     * @return array<string, mixed>
     */
    protected function fila(Client $client, array $meses = [self::MES_ANTERIOR, self::MES_CORRIENTE]): array
    {
        foreach ($this->tabla($meses)->json('clientes') as $fila) {
            if ((int) $fila['id'] === (int) $client->id) {
                return $fila;
            }
        }

        $this->fail('El cliente ' . $client->id . ' no aparece en la tabla de Mensualidades.');
    }

    /**
     * El estado de un mes por el endpoint de la ficha (`GET client/{id}/mensualidad/periodos`).
     *
     * @param Client $client
     * @param string $periodo
     *
     * @return array<string, mixed>
     */
    protected function mes(Client $client, string $periodo): array
    {
        $respuesta = $this->getJson('/api/admin/client/' . $client->id . '/mensualidad/periodos?desde=' . $periodo . '&hasta=' . $periodo);
        $respuesta->assertStatus(200);

        $periodos = $respuesta->json('periodos');
        $this->assertCount(1, $periodos);

        return $periodos[0];
    }

    /**
     * Cuántos pedidos salieron a una URL que contiene el fragmento.
     *
     * @param string $fragmento
     *
     * @return int
     */
    protected function pedidos_a(string $fragmento): int
    {
        $cuenta = 0;

        foreach (Http::recorded() as $par) {
            if (Str::contains($par[0]->url(), $fragmento)) {
                $cuenta++;
            }
        }

        return $cuenta;
    }

    /**
     * Config fiscal de homologación con CUIT y punto de venta.
     *
     * @return void
     */
    protected function config_fiscal(): void
    {
        $config = ComerciocityAfipConfig::current();
        $config->cuit            = '20423548984';
        $config->punto_venta     = 4;
        $config->afip_produccion = false;
        $config->save();
    }

    /**
     * WSFE falso: reemplaza SOLO el transporte SOAP (`call_soap`). Anota cada llamada con sus
     * parámetros, contesta el último número autorizado (40) y autoriza todo FECAESolicitar con un CAE.
     *
     * @return AfipWsfeService
     */
    protected function wsfe_falso(): AfipWsfeService
    {
        return new class(true, '20423548984') extends AfipWsfeService {
            /** @var array<int, array{0: string, 1: array}> Llamadas recibidas, en orden. */
            public $llamadas = [];

            /**
             * @param string $method_name
             * @param array  $params
             *
             * @return array
             */
            protected function call_soap($method_name, array $params)
            {
                $this->llamadas[] = [$method_name, $params];

                if ($method_name === 'FECompUltimoAutorizado') {
                    $result = (object) ['FECompUltimoAutorizadoResult' => (object) ['CbteNro' => 40]];
                } else {
                    $result = (object) ['FECAESolicitarResult' => (object) [
                        'FeCabResp' => (object) ['Resultado' => 'A'],
                        'FeDetResp' => (object) ['FECAEDetResponse' => (object) [
                            'CAE'       => '76123456789012',
                            'CAEFchVto' => '20260925',
                        ]],
                    ]];
                }

                return [
                    'hubo_un_error' => false,
                    'result'        => $result,
                    'request'       => '<request falso/>',
                    'response'      => '<response falso/>',
                    'error'         => null,
                ];
            }

            /**
             * Los FeCAEReq que llegaron a pedir CAE.
             *
             * @return array<int, array>
             */
            public function solicitudes_de_cae(): array
            {
                $solicitudes = [];

                foreach ($this->llamadas as $llamada) {
                    if ($llamada[0] === 'FECAESolicitar') {
                        $solicitudes[] = $llamada[1];
                    }
                }

                return $solicitudes;
            }
        };
    }

    /**
     * Deja enlazado en el contenedor un `AfipFacturacionService` real cuya única diferencia es que
     * `abrir_wsfe()` devuelve el WSFE falso (sin WSAA, sin TA, sin red).
     *
     * @return AfipWsfeService El WSFE falso, para mirar qué le llegó.
     */
    protected function emision_con_wsfe_falso(): AfipWsfeService
    {
        $this->assertTrue(
            method_exists(AfipFacturacionService::class, 'abrir_wsfe'),
            'Contrato: AfipFacturacionService tiene que obtener el WSFE autenticado desde abrir_wsfe($config) para poder emitir sin red.'
        );

        $this->config_fiscal();

        $wsfe = $this->wsfe_falso();

        $servicio = new class extends AfipFacturacionService {
            /** @var AfipWsfeService */
            public static $wsfe_falso;

            /**
             * @param ComerciocityAfipConfig $config
             *
             * @return AfipWsfeService
             */
            protected function abrir_wsfe($config)
            {
                return self::$wsfe_falso;
            }
        };
        $clase = get_class($servicio);
        $clase::$wsfe_falso = $wsfe;

        $this->app->instance(AfipFacturacionService::class, $servicio);

        return $wsfe;
    }

    /**
     * Emite la factura de un mes por el endpoint real.
     *
     * @param Client $client
     * @param string $periodo
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function emitir(Client $client, string $periodo = self::MES_CORRIENTE)
    {
        return $this->postJson('/api/admin/client/' . $client->id . '/emitir-factura', ['periodo' => $periodo]);
    }

    /**
     * El desglose guardado en la factura, como array (tolera que venga como string JSON).
     *
     * @param MensualidadInvoice $invoice
     *
     * @return array|null
     */
    protected function detalle_de(MensualidadInvoice $invoice)
    {
        $detalle = $invoice->getAttribute('detalle');

        if (is_string($detalle)) {
            $detalle = json_decode($detalle, true);
        }

        return is_array($detalle) ? $detalle : null;
    }

    /**
     * Texto del PDF de una factura, sin compresión y sin ir a la red por el QR.
     *
     * @param MensualidadInvoice $invoice
     *
     * @return string
     */
    protected function texto_del_pdf(MensualidadInvoice $invoice): string
    {
        $pdf = new class($invoice->fresh(), ComerciocityAfipConfig::current()) extends MensualidadFacturaPdf {
            /**
             * @param string $url
             *
             * @return bool
             */
            protected function url_exists($url)
            {
                return false;
            }
        };
        $pdf->SetCompression(false);

        return $pdf->contenido();
    }

    /* ------------------------------------------------------------------ *
     |  1. Tabla: base + paquete pesificado
     * ------------------------------------------------------------------ */

    /**
     * Aceptación 1: compra 1.400 / venta 1.600 → 1.500; base 50.000 + USD 40 = 110.000 en la tabla, en el
     * mes corriente y en la ficha, sin tocar la base ERP del cliente.
     *
     * @return void
     */
    public function test_la_tabla_suma_el_paquete_pesificado_al_promedio_del_blue(): void
    {
        list($client, $plan) = $this->cliente_con_paquete_activo(40);

        $respuesta = $this->tabla();

        $this->assertSame('api', $respuesta->json('cotizacion_ia.origen'));
        $this->assertEquals(self::COTIZACION_PROMEDIO, $respuesta->json('cotizacion_ia.valor'));
        $this->assertNotNull($respuesta->json('cotizacion_ia.fecha'));

        $fila = $this->fila($client);
        $this->assertSame(['nombre' => $plan->nombre, 'importe' => 60000], [
            'nombre'  => $fila['paquete_ia']['nombre'] ?? null,
            'importe' => isset($fila['paquete_ia']['importe']) ? (int) round($fila['paquete_ia']['importe']) : null,
        ]);
        $this->assertEquals(110000, $fila['total_mensualidad'], 'El total de la fila es base + paquete.');
        $this->assertEquals(110000, $fila['meses'][self::MES_CORRIENTE]['monto_esperado']);

        $this->assertEquals(110000, $this->mes($client, self::MES_CORRIENTE)['monto_esperado'], 'La ficha muestra el mismo importe.');

        $this->assertEquals(self::BASE, (float) $client->fresh()->total_mensualidad, 'clients.total_mensualidad sigue siendo la base ERP.');
        $this->assertSame(0, $this->pedidos_a('mensualidad-update'), 'El paquete no viaja a la mensualidad del ERP del cliente.');
    }

    /**
     * Aceptación 1: cambiar a un paquete de USD 60 actualiza solo el mes abierto a 140.000; quitarlo
     * vuelve a la base.
     *
     * @return void
     */
    public function test_cambiar_o_quitar_el_paquete_actualiza_el_mes_abierto(): void
    {
        list($client) = $this->cliente_con_paquete_activo(40);
        $mas_caro = $this->sembrar_plan(60);

        $this->asignar($client, $mas_caro->id)->assertStatus(200);

        $fila = $this->fila($client);
        $this->assertEquals(90000, $fila['paquete_ia']['importe'] ?? null);
        $this->assertEquals(140000, $fila['total_mensualidad']);
        $this->assertEquals(140000, $fila['meses'][self::MES_CORRIENTE]['monto_esperado']);

        $this->asignar($client, null)->assertStatus(200);

        $fila = $this->fila($client);
        $this->assertArrayHasKey('paquete_ia', $fila);
        $this->assertNull($fila['paquete_ia']);
        $this->assertEquals(self::BASE, $fila['total_mensualidad']);
        $this->assertEquals(self::BASE, $fila['meses'][self::MES_CORRIENTE]['monto_esperado']);
    }

    /**
     * Sin paquete, o con paquete y Agentes de IA sin confirmar (la activación falló), queda la base.
     * Cuando después se activa con éxito desde la ficha, se empieza a cobrar.
     *
     * @return void
     */
    public function test_sin_paquete_o_sin_agentes_activa_queda_la_base(): void
    {
        $sin_paquete = $this->cliente_base();

        $fila = $this->fila($sin_paquete);
        $this->assertArrayHasKey('paquete_ia', $fila);
        $this->assertNull($fila['paquete_ia']);
        $this->assertEquals(self::BASE, $fila['total_mensualidad']);

        // La activación al asignar falla (empresa con versión vieja): el plan queda, el cargo no.
        $this->agentes_ia_responde(Http::response([], 404));
        $client = $this->cliente_base();
        $plan   = $this->sembrar_plan(40);
        $this->asignar($client, $plan->id)->assertStatus(200);
        $this->assertSame((int) $plan->id, (int) $client->fresh()->ai_plan_id);

        $fila = $this->fila($client);
        $this->assertArrayHasKey('paquete_ia', $fila);
        $this->assertNull($fila['paquete_ia'], 'Paquete asignado sin Agentes confirmada: no se cobra.');
        $this->assertEquals(self::BASE, $fila['meses'][self::MES_CORRIENTE]['monto_esperado']);

        // Se activa desde la ficha y el sistema del cliente lo confirma: ahora sí se cobra.
        $this->agentes_ia_responde(Http::response(['ok' => true, 'activa' => true], 200));
        $this->postJson('/api/admin/client/' . $client->id . '/agentes-ia', ['activa' => true])
            ->assertStatus(200)
            ->assertJson(['estado' => 'ok', 'activa' => true]);

        $this->assertEquals(110000, $this->fila($client)['meses'][self::MES_CORRIENTE]['monto_esperado']);
    }

    /**
     * Un cliente que ya tenía el paquete antes de esta misión no se cobra solo: se confirma al consultar
     * la ficha. Después, un error de red no pisa esa confirmación, y una desactivación confirmada saca
     * el cargo.
     *
     * @return void
     */
    public function test_la_activacion_se_confirma_consultando_y_un_error_de_red_no_la_pisa(): void
    {
        $plan   = $this->sembrar_plan(40);
        $client = $this->cliente_base(['ai_plan_id' => $plan->id]);

        $this->assertEquals(self::BASE, $this->fila($client)['meses'][self::MES_CORRIENTE]['monto_esperado'], 'Preexistente sin confirmar: no se autoconfirma.');

        // Abrir la ficha consulta la extensión y el cliente confirma que está activa.
        $this->getJson('/api/admin/client/' . $client->id . '/agentes-ia')->assertJson(['estado' => 'ok', 'activa' => true]);
        $this->assertEquals(110000, $this->fila($client)['meses'][self::MES_CORRIENTE]['monto_esperado']);

        // Error de red al volver a consultar: la última confirmación sigue valiendo.
        $this->agentes_ia_responde(Http::response('error', 500));
        $this->getJson('/api/admin/client/' . $client->id . '/agentes-ia')->assertJson(['estado' => 'sin_conexion']);
        $this->assertEquals(110000, $this->fila($client)['meses'][self::MES_CORRIENTE]['monto_esperado'], 'Un error de red no saca el cargo.');

        // Desactivación explícita confirmada por el cliente: se deja de cobrar.
        $this->agentes_ia_responde(Http::response(['ok' => true, 'activa' => false], 200));
        $this->postJson('/api/admin/client/' . $client->id . '/agentes-ia', ['activa' => false])->assertJson(['estado' => 'ok', 'activa' => false]);
        $this->assertEquals(self::BASE, $this->fila($client)['meses'][self::MES_CORRIENTE]['monto_esperado']);
    }

    /**
     * Dar de baja un paquete en el ABM no saca el cargo a quien ya lo tenía asignado.
     *
     * @return void
     */
    public function test_un_paquete_dado_de_baja_sigue_cobrandose_a_quien_ya_lo_tenia(): void
    {
        list($client, $plan) = $this->cliente_con_paquete_activo(40);

        $plan->activo = false;
        $plan->save();

        $this->assertEquals(110000, $this->fila($client)['meses'][self::MES_CORRIENTE]['monto_esperado']);
    }

    /**
     * La cotización se pide UNA vez por request (no una por cliente) y se cachea 15 minutos.
     *
     * @return void
     */
    public function test_la_cotizacion_se_pide_una_vez_y_se_cachea_quince_minutos(): void
    {
        $this->cliente_con_paquete_activo(40);
        $this->cliente_con_paquete_activo(60);
        $this->cliente_con_paquete_activo(40);
        Cache::flush();
        $this->fakear();

        $this->tabla();
        $this->assertSame(1, $this->pedidos_a('dolarapi.com'), 'Tres clientes con paquete: un solo pedido a la cotización.');

        Carbon::setTestNow(Carbon::now()->addMinutes(10));
        $this->tabla();
        $this->assertSame(1, $this->pedidos_a('dolarapi.com'), 'A los 10 minutos sigue la cotización cacheada.');

        Carbon::setTestNow(Carbon::now()->addMinutes(6));
        $this->tabla();
        $this->assertSame(2, $this->pedidos_a('dolarapi.com'), 'Pasados 15 minutos se vuelve a pedir.');
    }

    /**
     * La tarjeta «falta cobrar» del mes cuenta el paquete del cliente.
     *
     * @return void
     */
    public function test_falta_cobrar_incluye_el_paquete(): void
    {
        $client = $this->cliente_base();
        $plan   = $this->sembrar_plan(40);

        $antes = (float) $this->tabla([self::MES_CORRIENTE])->json('resumen.falta_cobrar.del_mes');

        $this->asignar($client, $plan->id)->assertStatus(200);

        $despues = (float) $this->tabla([self::MES_CORRIENTE])->json('resumen.falta_cobrar.del_mes');

        $this->assertEquals(60000, round($despues - $antes, 2), 'Falta cobrar sube exactamente el paquete pesificado.');
    }

    /* ------------------------------------------------------------------ *
     |  2. Cotización: edición manual y proveedor no disponible
     * ------------------------------------------------------------------ */

    /**
     * Aceptación 2: PUT manual 1.700 tiene prioridad y persiste; null vuelve al promedio de la API.
     *
     * @return void
     */
    public function test_la_cotizacion_manual_persiste_tiene_prioridad_y_null_vuelve_a_la_api(): void
    {
        list($client) = $this->cliente_con_paquete_activo(40);

        $respuesta = $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => 1700]);
        $respuesta->assertStatus(200);
        $this->assertSame('manual', $respuesta->json('cotizacion_ia.origen'));
        $this->assertEquals(1700, $respuesta->json('cotizacion_ia.valor'));

        // Un request nuevo, sin memo ni caché: el valor manual sigue ahí.
        AdminSetting::flush_memo();
        Cache::flush();

        $tabla = $this->tabla();
        $this->assertSame('manual', $tabla->json('cotizacion_ia.origen'));
        $this->assertEquals(1700, $tabla->json('cotizacion_ia.valor'));
        $this->assertEquals(118000, $this->fila($client)['meses'][self::MES_CORRIENTE]['monto_esperado'], '50.000 + 40 × 1.700.');

        $respuesta = $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => null]);
        $respuesta->assertStatus(200);
        $this->assertSame('api', $respuesta->json('cotizacion_ia.origen'));
        $this->assertEquals(self::COTIZACION_PROMEDIO, $respuesta->json('cotizacion_ia.valor'));

        $this->assertEquals(110000, $this->fila($client)['meses'][self::MES_CORRIENTE]['monto_esperado']);
    }

    /**
     * El PUT sólo acepta un número positivo o null, y no es público.
     *
     * @return void
     */
    public function test_la_cotizacion_manual_rechaza_valores_invalidos_y_exige_sesion(): void
    {
        $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => 1700])->assertStatus(200);

        foreach ([0, -10, 'mil'] as $invalido) {
            $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => $invalido])->assertStatus(422);
        }

        $this->assertSame('manual', $this->tabla()->json('cotizacion_ia.origen'));
        $this->assertEquals(1700, $this->tabla()->json('cotizacion_ia.valor'), 'Un valor inválido no pisa el guardado.');

        $this->app['auth']->forgetGuards();
        $this->putJson('/api/admin/cobranzas/cotizacion-ia', ['valor' => 1])->assertStatus(401);
    }

    /**
     * Proveedor caído o con datos inválidos: la cotización queda «no_disponible», sin caer a la venta ni a
     * la cotización comercial; el cliente elegible no se cobra de menos y el resto no se perjudica.
     *
     * @return void
     */
    public function test_sin_cotizacion_valida_se_informa_y_no_se_cobra_de_menos(): void
    {
        list($client, $plan) = $this->cliente_con_paquete_activo(40);
        $sin_paquete = $this->cliente_base();

        $casos = [
            'compra en cero'   => Http::response($this->cuerpo_dolar_blue(0, 1600), 200),
            'venta negativa'   => Http::response($this->cuerpo_dolar_blue(1400, -1), 200),
            'proveedor caído'  => Http::response('error', 500),
            'cuerpo inválido'  => Http::response(['mensaje' => 'otra cosa'], 200),
        ];

        foreach ($casos as $caso => $respuesta_proveedor) {
            $this->dolar_blue_responde($respuesta_proveedor);

            $tabla = $this->tabla();
            $this->assertSame('no_disponible', $tabla->json('cotizacion_ia.origen'), $caso);
            $this->assertNull($tabla->json('cotizacion_ia.valor'), $caso . ': sin fallback a la venta ni a la cotización comercial.');

            $fila = $this->fila($client);
            $this->assertSame($plan->nombre, $fila['paquete_ia']['nombre'] ?? null, $caso . ': el caso se informa en la fila.');
            $this->assertTrue(is_array($fila['paquete_ia'] ?? null) && array_key_exists('importe', $fila['paquete_ia']), $caso . ': paquete_ia trae la clave importe.');
            $this->assertNull($fila['paquete_ia']['importe'], $caso . ': sin cotización no hay importe.');
            $this->assertNotEquals(self::BASE, $fila['total_mensualidad'], $caso . ': no se muestra la base como si fuera el total.');

            $this->assertEquals(self::BASE, $this->fila($sin_paquete)['total_mensualidad'], $caso . ': el resto sigue igual.');
        }
    }

    /* ------------------------------------------------------------------ *
     |  3. Pagos y períodos
     * ------------------------------------------------------------------ */

    /**
     * Aceptación 3: registrar el pago del mes congela 110.000; un mes parcial conserva el importe y el
     * saldo aunque después cambie el paquete.
     *
     * @return void
     */
    public function test_el_pago_congela_el_total_con_el_paquete(): void
    {
        list($pagado) = $this->cliente_con_paquete_activo(40);
        list($parcial) = $this->cliente_con_paquete_activo(40);

        $this->postJson('/api/admin/client/' . $pagado->id . '/mensualidad/pagos', [
            'periodo' => self::MES_CORRIENTE, 'monto' => 110000, 'fecha_pago' => '2026-09-15', 'cerrar_periodo' => true,
        ])->assertStatus(200);

        $this->postJson('/api/admin/client/' . $parcial->id . '/mensualidad/pagos', [
            'periodo' => self::MES_CORRIENTE, 'monto' => 60000, 'fecha_pago' => '2026-09-15', 'cerrar_periodo' => false,
        ])->assertStatus(200);

        $mes = $this->mes($parcial, self::MES_CORRIENTE);
        $this->assertSame(MensualidadPeriodo::ESTADO_PARCIAL, $mes['estado']);
        $this->assertEquals(110000, $mes['monto_esperado']);
        $this->assertEquals(50000, $mes['saldo']);

        $mas_caro = $this->sembrar_plan(60);
        $this->asignar($pagado, $mas_caro->id)->assertStatus(200);
        $this->asignar($parcial, $mas_caro->id)->assertStatus(200);

        $mes = $this->mes($pagado, self::MES_CORRIENTE);
        $this->assertSame(MensualidadPeriodo::ESTADO_PAGADO, $mes['estado']);
        $this->assertEquals(110000, $mes['monto_esperado'], 'Un mes pagado no se reprecia.');

        $mes = $this->mes($parcial, self::MES_CORRIENTE);
        $this->assertEquals(110000, $mes['monto_esperado'], 'Un mes parcial conserva el importe congelado.');
        $this->assertEquals(50000, $mes['saldo']);
    }

    /**
     * Un mes pasado sin registro no recibe el cargo retroactivo, y un mes con Factura C autorizada se
     * cobra por el importe facturado (que gana al cálculo vivo), también al registrar su pago.
     *
     * @return void
     */
    public function test_los_meses_historicos_y_facturados_conservan_su_importe(): void
    {
        list($client) = $this->cliente_con_paquete_activo(40);

        $this->assertEquals(self::BASE, $this->mes($client, self::MES_ANTERIOR)['monto_esperado'], 'Sin cargo retroactivo en un mes pasado sin registro.');

        // Factura emitida antes de esta misión por 52.000 (sin IA): manda su importe.
        $factura = $this->sembrar_factura($client, self::MES_ANTERIOR);
        $factura->importe_total = 52000;
        $factura->imp_neto      = 52000;
        $factura->save();

        $mes = $this->mes($client, self::MES_ANTERIOR);
        $this->assertSame('facturado', $mes['estado']);
        $this->assertEquals(52000, $mes['monto_esperado'], 'El importe de la factura gana al cálculo vivo.');

        $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/pagos', [
            'periodo' => self::MES_ANTERIOR, 'fecha_pago' => '2026-09-15', 'cerrar_periodo' => true,
        ])->assertStatus(200);

        $this->assertEquals(52000, (float) MensualidadPeriodo::where('client_id', $client->id)->where('periodo', self::MES_ANTERIOR)->value('monto_esperado'));
    }

    /* ------------------------------------------------------------------ *
     |  4. Factura C y PDF
     * ------------------------------------------------------------------ */

    /**
     * Aceptación 4: el WSFE recibe ImpTotal = ImpNeto = 110.000 en pesos, la factura guarda el desglose,
     * y el PDF imprime base y paquete; cambiar el paquete después no cambia ni la factura ni el PDF.
     *
     * @return void
     */
    public function test_la_factura_totaliza_el_paquete_y_guarda_el_desglose(): void
    {
        list($client, $plan) = $this->cliente_con_paquete_activo(40);
        $wsfe = $this->emision_con_wsfe_falso();

        $respuesta = $this->emitir($client);
        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('ok'), (string) $respuesta->json('error_message'));
        $this->assertEquals(110000, $respuesta->json('importe_total'));

        $solicitudes = $wsfe->solicitudes_de_cae();
        $this->assertCount(1, $solicitudes);
        $detalle_afip = $solicitudes[0]['FeCAEReq']['FeDetReq']['FECAEDetRequest'];
        $this->assertEquals(110000, $detalle_afip['ImpTotal']);
        $this->assertEquals(110000, $detalle_afip['ImpNeto']);
        $this->assertEquals(0, $detalle_afip['ImpIVA']);
        $this->assertSame('PES', $detalle_afip['MonId']);

        $invoice = MensualidadInvoice::findOrFail($respuesta->json('invoice_id'));
        $this->assertEquals(110000, (float) $invoice->importe_total);

        $detalle = $this->detalle_de($invoice);
        $this->assertNotNull($detalle, 'La factura guarda su desglose en mensualidad_invoices.detalle.');
        $this->assertSame($plan->nombre, $detalle['paquete_ia']['nombre'] ?? null);
        $this->assertEquals(40, $detalle['paquete_ia']['precio_usd'] ?? null);
        $this->assertEquals(self::COTIZACION_PROMEDIO, $detalle['paquete_ia']['cotizacion'] ?? null);
        $this->assertEquals(60000, $detalle['paquete_ia']['importe'] ?? null);

        $pdf = $this->texto_del_pdf($invoice);
        $this->assertStringContainsString('Paquete de IA', $pdf);
        $this->assertStringContainsString($plan->nombre, $pdf);
        $this->assertStringContainsString('$60.000,00', $pdf, 'Renglón del paquete.');
        $this->assertStringContainsString('$50.000,00', $pdf, 'Renglón de la base = total - paquete.');
        $this->assertStringContainsString('$110.000,00', $pdf);

        // Cambiar el paquete después no toca lo emitido.
        $this->asignar($client, $this->sembrar_plan(60)->id)->assertStatus(200);

        $invoice = $invoice->fresh();
        $this->assertEquals(110000, (float) $invoice->importe_total);
        $this->assertEquals(60000, $this->detalle_de($invoice)['paquete_ia']['importe'] ?? null);

        $pdf = $this->texto_del_pdf($invoice);
        $this->assertStringContainsString($plan->nombre, $pdf);
        $this->assertStringContainsString('$60.000,00', $pdf);
        $this->assertStringNotContainsString('$90.000,00', $pdf);

        // Y el mes facturado conserva el importe facturado.
        $this->assertEquals(110000, $this->mes($client, self::MES_CORRIENTE)['monto_esperado']);
    }

    /**
     * Un mes parcial congelado se factura por su importe congelado y con el desglose de ese momento,
     * aunque el paquete haya cambiado entre el pago y la factura.
     *
     * @return void
     */
    public function test_un_mes_parcial_se_factura_con_su_importe_congelado(): void
    {
        list($client, $plan) = $this->cliente_con_paquete_activo(40);

        $this->postJson('/api/admin/client/' . $client->id . '/mensualidad/pagos', [
            'periodo' => self::MES_CORRIENTE, 'monto' => 60000, 'fecha_pago' => '2026-09-15', 'cerrar_periodo' => false,
        ])->assertStatus(200);

        $this->asignar($client, $this->sembrar_plan(60)->id)->assertStatus(200);

        $wsfe = $this->emision_con_wsfe_falso();
        $respuesta = $this->emitir($client);
        $this->assertTrue($respuesta->json('ok'), (string) $respuesta->json('error_message'));

        $this->assertEquals(110000, $wsfe->solicitudes_de_cae()[0]['FeCAEReq']['FeDetReq']['FECAEDetRequest']['ImpTotal'] ?? null);

        $detalle = $this->detalle_de(MensualidadInvoice::findOrFail($respuesta->json('invoice_id')));
        $this->assertSame($plan->nombre, $detalle['paquete_ia']['nombre'] ?? null, 'El desglose es el del momento en que se congeló el mes.');
        $this->assertEquals(60000, $detalle['paquete_ia']['importe'] ?? null);
    }

    /**
     * Sin paquete se factura la base; un cliente elegible sin cotización válida no se factura (ni sin el
     * paquete ni por menos) y no llega nada a AFIP.
     *
     * @return void
     */
    public function test_sin_paquete_factura_la_base_y_sin_cotizacion_no_emite(): void
    {
        $sin_paquete = $this->cliente_base();
        list($con_paquete) = $this->cliente_con_paquete_activo(40);

        $wsfe = $this->emision_con_wsfe_falso();

        $respuesta = $this->emitir($sin_paquete);
        $this->assertTrue($respuesta->json('ok'), (string) $respuesta->json('error_message'));
        $this->assertEquals(self::BASE, $wsfe->solicitudes_de_cae()[0]['FeCAEReq']['FeDetReq']['FECAEDetRequest']['ImpTotal'] ?? null);
        $detalle = $this->detalle_de(MensualidadInvoice::findOrFail($respuesta->json('invoice_id')));
        $this->assertNull($detalle['paquete_ia'] ?? null);

        $this->dolar_blue_responde(Http::response('error', 500));

        $respuesta = $this->emitir($con_paquete);
        $this->assertFalse($respuesta->json('ok'));
        $this->assertStringContainsString('cotización', mb_strtolower((string) $respuesta->json('error_message')));
        $this->assertCount(1, $wsfe->solicitudes_de_cae(), 'Sin cotización no se pide CAE.');
        $this->assertSame(0, MensualidadInvoice::where('client_id', $con_paquete->id)->count(), 'Ni una fila de factura.');
    }

    /**
     * El PDF se arma con el desglose guardado: con paquete imprime base + paquete; una factura histórica
     * sin desglose imprime el renglón único de siempre. Render aislado, sin emitir.
     *
     * @return void
     */
    public function test_el_pdf_lee_el_desglose_guardado_y_respeta_las_facturas_historicas(): void
    {
        $this->assertTrue(Schema::hasColumn('mensualidad_invoices', 'detalle'), 'Contrato: mensualidad_invoices.detalle (JSON nullable) guarda el desglose de la factura.');

        $client = $this->cliente_base();

        $con_paquete = $this->sembrar_factura($client, self::MES_CORRIENTE);
        $con_paquete->importe_total = 118000;
        $con_paquete->imp_neto      = 118000;
        $con_paquete->detalle       = ['paquete_ia' => ['nombre' => 'Paquete IA Guardado', 'precio_usd' => 40, 'cotizacion' => 1700, 'importe' => 68000]];
        $con_paquete->save();

        $pdf = $this->texto_del_pdf($con_paquete);
        $this->assertStringContainsString('Paquete de IA', $pdf);
        $this->assertStringContainsString('Paquete IA Guardado', $pdf);
        $this->assertStringContainsString('$68.000,00', $pdf);
        $this->assertStringContainsString('$50.000,00', $pdf, 'Base = 118.000 - 68.000.');
        $this->assertStringContainsString('$118.000,00', $pdf);

        $historica = $this->sembrar_factura($client, self::MES_ANTERIOR);
        $pdf = $this->texto_del_pdf($historica);
        $this->assertStringNotContainsString('Paquete de IA', $pdf);
        $this->assertStringContainsString('$12.000,00', $pdf, 'El renglón único con su importe_total.');
    }
}
