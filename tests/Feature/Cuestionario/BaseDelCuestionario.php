<?php

namespace Tests\Feature\Cuestionario;

use App\Models\Lead;
use App\Models\PipelineActivity;
use App\Models\PipelineOpportunity;
use App\Services\WhatsappSendService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\PruebaYReunion\BaseDePruebaYReunion;
use Tests\Feature\TableroDeJuan\ArmadoDelTableroDeJuan;
use Tests\TestCase;

/**
 * Entorno común de los tests de aceptación del formulario de calificación de leads (misión formulario-calificacion-leads,
 * 09/12/2026): la página `comerciocity.com/diagnostico`, que manda las respuestas a `POST api/landing/diagnostico`.
 *
 * No es un test (el nombre no termina en `Test`): PHPUnit no lo corre como suite; lo extienden los tests de esta carpeta.
 *
 * Qué deja resuelto:
 *  - Lo de la base de la reunión con Lucas (`BaseDePruebaYReunion`): reloj fijo en un MARTES 1/12/2026 a las 11:00 de Argentina,
 *    Google Calendar simulado (token, freeBusy y alta de evento con Meet), Lucas con o sin calendario conectado y el flujo de
 *    entrada de Martín PRENDIDO (como en producción: un test de «no manda nada» tiene que pasar con el flujo andando).
 *    El modo «prueba y reunión» arranca APAGADO y cada test lo prende con {@see prender_modo_prueba_y_reunion()}.
 *  - El pipeline «Leads» sembrado como en producción (tablero de Juan, columna «Calificados» con clave `interesados`).
 *  - La API de Conversiones de Meta simulada (graph.facebook.com contesta 200) con el conjunto de datos de la web configurado.
 *  - Un espía de WhatsApp que anota cada plantilla CON sus variables y cada texto.
 *  - Helpers para pegarle a los endpoints públicos y leer lo que quedó escrito.
 *
 * 🔴 Todas las clases, tablas, claves y rutas nuevas de la misión van como LITERALES (strings): todavía no existen y un test que
 * muere por una constante o una clase faltante falla por el motivo equivocado. Son las del PLAN §2: si la implementación las
 * nombra distinto, el test lo marca.
 *
 * Nada sale a la red: Google, Meta y WhatsApp van simulados.
 */
abstract class BaseDelCuestionario extends TestCase
{
    use DatabaseTransactions;
    use ArmadoDelTableroDeJuan;
    use BaseDePruebaYReunion {
        /* La base de la reunión simula Google; acá se le suma Meta, así que se le pone un nombre alternativo a la respuesta original. */
        responder_como_google as protected responder_como_google_base;
    }

    /** Conjunto de datos de la web de los tests (el que usa la API de Conversiones para el canal `web`). */
    const WEB_DATASET = '999000111222';

    /** User-Agent que manda el navegador simulado. */
    const USER_AGENT = 'Mozilla/5.0 (prueba del diagnostico)';

    /** Página desde la que se manda el formulario (host de la landing, con una UTM). */
    const URL_PAGINA = 'https://comerciocity.com/diagnostico?utm_source=facebook';

    /** Cookie `_fbp` válida. */
    const FBP = 'fb.1.1761130000000.1234567890';

    /** @var WhatsappSendService Espía de WhatsApp con `$plantillas` y `$textos`. */
    protected $whatsapp;

    /** @var string Último teléfono normalizado (`+549...`) generado por {@see cuerpo()}. */
    protected $telefono_normalizado = '';

    // ------------------------------------------------------------------------------------------
    // Armado del entorno
    // ------------------------------------------------------------------------------------------

    /**
     * Deja el entorno: reloj en el martes 11:00, flujo de Martín prendido con el modo «prueba y reunión» apagado, WhatsApp
     * espiado, Google y Meta simulados y el pipeline «Leads» sembrado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_pyr(false);
        $this->sellar_el_flujo_un_dia_atras();
        $this->sembrar_protocolo_de_leads();
        $this->espiar_plantillas();
        $this->fakear_google();

        config([
            'services.meta_capi.token'           => '',
            'services.meta_capi.dataset_id'      => '',
            'services.meta_capi.web_token'       => 'token-web-de-prueba',
            'services.meta_capi.web_dataset_id'  => self::WEB_DATASET,
            'services.meta_capi.graph_version'   => 'v24.0',
            'services.meta_capi.test_event_code' => '',
            'landing_agenda.hosts_de_origen'     => ['comerciocity.com', 'www.comerciocity.com'],
        ]);

        $this->sembrar_el_tablero();
    }

    /**
     * Suelta el reloj fijo.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    /**
     * Respuesta del Google simulado de la base de la reunión, más la API de Conversiones de Meta (que contesta como la real).
     *
     * @param \Illuminate\Http\Client\Request $request
     *
     * @return mixed Una respuesta de `Http::response()`.
     */
    protected function responder_como_google($request)
    {
        if (strpos((string) $request->url(), 'graph.facebook.com') !== false) {
            return Http::response(['events_received' => 1, 'fbtrace_id' => 'traza'], 200);
        }

        return $this->responder_como_google_base($request);
    }

    /**
     * Registra en el contenedor un espía de `WhatsappSendService` que anota cada plantilla (con sus variables) y cada texto.
     *
     * @return WhatsappSendService
     */
    protected function espiar_plantillas()
    {
        $espia = new class extends WhatsappSendService {
            /** @var array<int, array<string, mixed>> Plantillas pedidas: `to`, `template`, `variables`, `language`. */
            public $plantillas = [];

            /** @var array<int, array<string, string>> Textos pedidos: `to`, `body`. */
            public $textos = [];

            public function send_template(string $to, string $template_name, array $variables = [], string $language_code = 'es_AR', ?string $context = null): ?string
            {
                $this->plantillas[] = ['to' => $to, 'template' => $template_name, 'variables' => $variables, 'language' => $language_code];

                return 'wamid.cuestionario.' . count($this->plantillas);
            }

            public function send_text(string $to, string $body, ?string $context = null, bool $skip_failure_notification = false): ?string
            {
                $this->textos[] = ['to' => $to, 'body' => $body];

                return 'wamid.cuestionario.texto.' . count($this->textos);
            }

            public function last_send_was_transient(): bool
            {
                return false;
            }
        };
        $this->app->instance(WhatsappSendService::class, $espia);
        $this->whatsapp = $espia;

        return $espia;
    }

    /**
     * Prende o apaga el modo «prueba y reunión» (cambia a quién va la tarjeta que nace sola: Lucas con el modo prendido).
     *
     * @param bool $prendido
     *
     * @return void
     */
    protected function prender_modo_prueba_y_reunion(bool $prendido): void
    {
        \App\Models\AdminSetting::set(self::$KEY_PYR, $prendido ? '1' : '0');
        \App\Models\AdminSetting::flush_memo();
    }

    /**
     * Apaga el interruptor del embudo propio del diagnóstico (misión diagnostico-embudo-propio, U2): el lead que crea el diagnóstico vuelve a recibir la tarjeta de
     * «Calificados». Es la precondición de los tests que fijan ese camino (el comportamiento de antes de la misión, que sigue siendo la vuelta atrás).
     *
     * @return void
     */
    protected function apagar_embudo_propio(): void
    {
        \App\Models\AdminSetting::set('diagnostico_embudo_propio_activo', '0');
        \App\Models\AdminSetting::flush_memo();
    }

    // ------------------------------------------------------------------------------------------
    // Cuerpos
    // ------------------------------------------------------------------------------------------

    /**
     * Las seis respuestas de cada resultado del contrato (slugs del PLAN §2, C1). Se pueden pisar respuestas sueltas.
     *
     * - `calificado`: 4 a 10 personas, este mes, el monto le cierra.
     * - `tibio`: lo mismo pero sin fecha (queda tibio por el plazo).
     * - `descalificado`: busca algo más barato.
     *
     * @param string               $resultado `calificado`, `tibio` o `descalificado`.
     * @param array<string, string> $cambios  Respuestas que pisan las del resultado.
     *
     * @return array<string, string>
     */
    protected function respuestas_de(string $resultado, array $cambios = []): array
    {
        $base = [
            'tipo_negocio' => 'ferreteria',
            'personas'     => 'de_4_a_10',
            'organizacion' => 'excel',
            'plazo'        => 'este_mes',
            'presupuesto'  => 'si',
            'problema'     => 'stock',
        ];

        if ($resultado === 'tibio') {
            $base['plazo'] = 'sin_fecha';
        }
        if ($resultado === 'descalificado') {
            $base['presupuesto'] = 'mas_barato';
        }

        return array_merge($base, $cambios);
    }

    /**
     * Un celular argentino nuevo, en la forma en que lo tipea la gente y normalizado como lo guarda el sistema.
     *
     * @return array{entrada: string, normalizado: string}
     */
    protected function telefono_nuevo(): array
    {
        $numero = (string) random_int(1000000, 9999999);

        return [
            'entrada'     => '341 ' . substr($numero, 0, 3) . '-' . substr($numero, 3),
            'normalizado' => '+549341' . $numero,
        ];
    }

    /**
     * Cuerpo válido de `POST api/landing/diagnostico` (PLAN §2, C1). Guarda el teléfono normalizado en `$this->telefono_normalizado`.
     *
     * @param string               $resultado Qué respuestas lleva: `calificado` (default), `tibio` o `descalificado`.
     * @param array<string, mixed> $cambios   Claves de primer nivel que pisan o suman (con `whatsapp` se fija el teléfono).
     *
     * @return array<string, mixed>
     */
    protected function cuerpo(string $resultado = 'calificado', array $cambios = []): array
    {
        $telefono = $this->telefono_nuevo();

        $cuerpo = array_merge([
            'respuestas'       => $this->respuestas_de($resultado),
            'nombre'           => 'Raúl Benítez',
            'negocio'          => 'Ferretería Benítez',
            'whatsapp'         => $telefono['entrada'],
            'email'            => 'raul-' . strtolower(substr(md5((string) microtime(true)), 0, 8)) . '@ferreteria.test',
            'atribucion'       => [
                'utm_source'   => 'facebook',
                'utm_medium'   => 'cpc',
                'utm_campaign' => 'diagnostico-diciembre',
                'utm_content'  => 'video-1',
                'campaign_id'  => '120200000001',
                'adset_id'     => '120200000002',
                'ad_id'        => '120200000003',
                'fbclid'       => 'IwAR123abcXYZ',
            ],
            'fbp'              => self::FBP,
            'event_source_url' => self::URL_PAGINA,
            'sitio_web'        => '',
            'abierto_hace_ms'  => 41000,
            'version'          => 'v1',
        ], $cambios);

        /* El teléfono normalizado es el de lo que se mande, sea el generado o el que pisó el test. */
        $this->telefono_normalizado = \App\Helpers\WhatsappNormalizer::normalize((string) $cuerpo['whatsapp']);
        if ($this->telefono_normalizado === '' || $this->telefono_normalizado === null) {
            $this->telefono_normalizado = $telefono['normalizado'];
        }

        return $cuerpo;
    }

    // ------------------------------------------------------------------------------------------
    // Pedidos a los endpoints
    // ------------------------------------------------------------------------------------------

    /**
     * `POST api/landing/diagnostico`.
     *
     * @param array<string, mixed> $cuerpo
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function enviar(array $cuerpo)
    {
        return $this->withHeaders(['User-Agent' => self::USER_AGENT])->postJson('/api/landing/diagnostico', $cuerpo);
    }

    /**
     * `GET api/landing/diagnostico/{uuid}/turnos`.
     *
     * @param string $uuid
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function turnos_de(string $uuid)
    {
        return $this->withHeaders(['User-Agent' => self::USER_AGENT])->getJson('/api/landing/diagnostico/' . $uuid . '/turnos');
    }

    /**
     * `POST api/landing/diagnostico/{uuid}/reserva`.
     *
     * @param string               $uuid
     * @param array<string, mixed> $cuerpo `{inicio}` o `{dia, franja}`, más lo opcional del navegador.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function reservar_turno(string $uuid, array $cuerpo)
    {
        return $this->withHeaders(['User-Agent' => self::USER_AGENT])->postJson('/api/landing/diagnostico/' . $uuid . '/reserva', $cuerpo);
    }

    /**
     * Manda un cuestionario que TIENE que dar el resultado pedido y devuelve lo que los tests necesitan después. Falla el test si el
     * envío no es un 201 con ese resultado (es la precondición de todo lo que sigue: reservar, confirmar, mirar la ficha).
     *
     * @param string               $resultado `calificado` (default), `tibio` o `descalificado`.
     * @param array<string, mixed> $cambios   Cambios al cuerpo (ver {@see cuerpo()}).
     *
     * @return array{uuid: string, telefono: string, lead: \App\Models\Lead|null, respuesta: \Illuminate\Testing\TestResponse}
     */
    protected function enviar_y_obtener(string $resultado = 'calificado', array $cambios = []): array
    {
        $cuerpo    = $this->cuerpo($resultado, $cambios);
        $respuesta = $this->enviar($cuerpo);

        $respuesta->assertStatus(201);
        $this->assertSame($resultado, $respuesta->json('resultado'), 'Precondición: el envío tendría que dar «' . $resultado . '».');

        return [
            'uuid'      => (string) $respuesta->json('uuid'),
            'telefono'  => $this->telefono_normalizado,
            'lead'      => Lead::query()->where('phone', $this->telefono_normalizado)->orderBy('id', 'desc')->first(),
            'respuesta' => $respuesta,
        ];
    }

    /**
     * El primer horario libre que ofrece `GET .../turnos` en modo calendario, como `AAAA-MM-DD HH:MM`.
     *
     * @param string $uuid
     *
     * @return string
     */
    protected function primer_horario_libre(string $uuid): string
    {
        $turnos = $this->turnos_de($uuid);
        $turnos->assertStatus(200);
        $this->assertSame('calendario', $turnos->json('modo'), 'Precondición: hay un calendario conectado.');

        $dias = $turnos->json('dias');
        $this->assertNotEmpty($dias, 'Precondición: hay días con horarios.');
        $this->assertNotEmpty($dias[0]['horarios'], 'Precondición: el primer día tiene horarios.');

        return $dias[0]['fecha'] . ' ' . $dias[0]['horarios'][0]['hora'];
    }

    // ------------------------------------------------------------------------------------------
    // Lo que quedó escrito
    // ------------------------------------------------------------------------------------------

    /**
     * La fila de `lead_cuestionarios` de un uuid (null si la tabla o la fila no existen).
     *
     * @param string $uuid
     *
     * @return \stdClass|null
     */
    protected function fila_del_cuestionario(string $uuid)
    {
        if (! Schema::hasTable('lead_cuestionarios')) {
            return null;
        }

        return DB::table('lead_cuestionarios')->where('uuid', $uuid)->first();
    }

    /**
     * Cuántas filas tiene `lead_cuestionarios` (0 si la tabla todavía no existe, para que el test falle por la respuesta HTTP y no por la tabla).
     *
     * @return int
     */
    protected function cantidad_de_cuestionarios(): int
    {
        return Schema::hasTable('lead_cuestionarios') ? (int) DB::table('lead_cuestionarios')->count() : 0;
    }

    /**
     * Los cuerpos (`data[0]`) de lo que salió hacia la API de Conversiones de Meta del conjunto de datos de la web.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function eventos_enviados_a_meta(): array
    {
        $eventos = [];
        foreach (Http::recorded() as $par) {
            $pedido = $par[0];
            if (strpos((string) $pedido->url(), 'graph.facebook.com') === false || strpos((string) $pedido->url(), self::WEB_DATASET) === false) {
                continue;
            }
            $datos = $pedido->data();
            if (isset($datos['data'][0])) {
                $eventos[] = $datos['data'][0];
            }
        }

        return $eventos;
    }

    /**
     * Cuántos pedidos salieron a Meta (a cualquier conjunto de datos).
     *
     * @return int
     */
    protected function pedidos_a_meta(): int
    {
        $cuenta = 0;
        foreach (Http::recorded() as $par) {
            if (strpos((string) $par[0]->url(), 'graph.facebook.com') !== false) {
                $cuenta++;
            }
        }

        return $cuenta;
    }

    /**
     * Los textos de todas las actividades de una tarjeta (la nota con la que nace y las que se le suman).
     *
     * @param PipelineOpportunity $tarjeta
     *
     * @return array<int, string>
     */
    protected function notas_de_la_tarjeta(PipelineOpportunity $tarjeta): array
    {
        return PipelineActivity::query()
            ->where('opportunity_id', (int) $tarjeta->id)
            ->orderBy('id')
            ->pluck('body')
            ->map(function ($texto) {
                return (string) $texto;
            })
            ->all();
    }
}
