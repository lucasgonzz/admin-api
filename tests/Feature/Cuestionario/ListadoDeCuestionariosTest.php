<?php

namespace Tests\Feature\Cuestionario;

use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Models\PipelineStage;
use App\Services\Pipelines\TableroDeJuanService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Listado general de los cuestionarios del diagnóstico web (misión diagnosticos-admin, criterios CA1 a CA8 y CA10 del PLAN §6;
 * contrato `GET api/admin/cuestionarios`).
 *
 * Lo pedido por Lucas: un módulo del admin que liste a TODOS los que completaron el formulario (sean o no calificados) y muestre sus
 * respuestas. El endpoint devuelve la lista paginada (más nuevo primero), con el ítem de C5 más `lead_id`, `lead` y `motivo_label`, y un
 * `resumen` por resultado que ignora el filtro `resultado`.
 *
 * Datos: el escenario E del PLAN (siete filas con `created_at` explícito en 2031-03-01..07 para que las cifras sean exactas aunque la base
 * tenga otras filas). Las filas se crean directo con `LeadCuestionario::create` (el POST público tiene tope por IP y reloj fijo).
 *
 * 🔴 Hoy están EN ROJO: la ruta `GET api/admin/cuestionarios` no existe (404). Las clases nuevas de la misión no se referencian por
 * constante: sólo por la ruta, para que el rojo sea el 404 y no un error de clase faltante.
 */
class ListadoDeCuestionariosTest extends BaseDelCuestionario
{
    /** @var array<string, LeadCuestionario> Las filas del escenario E por nombre (`R1`..`R7`). */
    private $filas = [];

    /** @var array<string, Lead> Los leads del escenario E por nombre (`L1`..`L5`). */
    private $leads = [];

    /** @var array<string, string> Teléfono normalizado de cada fila (`R1`..`R7`). */
    private $telefonos = [];

    /** @var string|null Etapa esperada de la tarjeta abierta de L1, leída de la base. */
    private $etapa_de_l1 = null;

    // ------------------------------------------------------------------------------------------
    // Armado del escenario
    // ------------------------------------------------------------------------------------------

    /**
     * Loguea a un admin humano y arma el escenario E.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->loguear_a($this->crear_admin_del_tablero('Lucas'));
        $this->armar_escenario();
    }

    /**
     * Crea una fila de `lead_cuestionarios` con los datos del escenario.
     *
     * @param string               $clave     Nombre de la fila (`R1`..`R7`).
     * @param array<string, mixed> $columnas  Columnas que pisan o suman a las de siempre (`created_at` es obligatoria).
     *
     * @return LeadCuestionario
     */
    private function crear_fila(string $clave, array $columnas): LeadCuestionario
    {
        /* Teléfono nuevo salvo que la fila repita uno (R6 repite el de R5). */
        $telefono = isset($columnas['telefono']) ? (string) $columnas['telefono'] : $this->telefono_nuevo()['normalizado'];
        unset($columnas['telefono']);

        $resultado = (string) $columnas['resultado'];

        $fila = LeadCuestionario::create(array_merge([
            'uuid'       => (string) Str::uuid(),
            'version'    => 'v1',
            'respuestas' => $this->respuestas_de($resultado),
            'motivo'     => null,
            'nombre'     => 'Persona ' . $clave,
            /* Sufijo único: la búsqueda por negocio de CA5 encuentra una sola fila. */
            'negocio'    => 'Negocio-' . $clave . '-' . uniqid(),
            'telefono'   => $telefono,
            'email'      => strtolower($clave) . '@diagnostico.test',
            'atribucion' => ['utm_source' => 'facebook', 'utm_campaign' => 'camp-' . $clave, 'ad_id' => '12020000' . $clave],
            'ensayo'     => false,
            'updated_at' => $columnas['created_at'],
        ], $columnas));

        $this->filas[$clave]     = $fila;
        $this->telefonos[$clave] = $telefono;

        return $fila;
    }

    /**
     * Arma el escenario E del PLAN §6 (R1..R7 con sus leads, tarjetas y reuniones).
     *
     * @return void
     */
    private function armar_escenario(): void
    {
        /* L1: calificado, con la tarjeta abierta creada por el servicio real; la etapa esperada se lee de la base. */
        $this->leads['L1'] = $this->crear_lead_del_tablero('calificado');
        app(TableroDeJuanService::class)->entrar_en_calificados($this->leads['L1'], 'Entró por el diagnóstico');
        $tarjeta           = app(TableroDeJuanService::class)->tarjeta_abierta($this->leads['L1']);
        $this->assertNotNull($tarjeta, 'Precondición: L1 tiene una tarjeta abierta en «Leads».');
        $this->etapa_de_l1 = (string) PipelineStage::query()->findOrFail((int) $tarjeta->stage_id)->name;

        $this->leads['L2'] = $this->crear_lead_del_tablero('calificado');
        $this->leads['L3'] = $this->crear_lead_del_tablero('nuevo');
        $this->leads['L4'] = $this->crear_lead_del_tablero('contactado');
        $this->leads['L5'] = $this->crear_lead_del_tablero('calificado');

        $this->crear_fila('R1', [
            'resultado' => 'calificado', 'created_at' => '2031-03-02 10:00:00', 'lead_id' => $this->leads['L1']->id,
            'reunion_estado' => 'a_coordinar', 'reunion_texto' => 'Martes por la tarde',
        ]);
        $this->crear_fila('R2', [
            'resultado' => 'calificado', 'created_at' => '2031-03-03 09:00:00', 'lead_id' => $this->leads['L2']->id,
            'reunion_estado' => 'agendada', 'reunion_texto' => 'Miércoles 11:00',
            'reunion_inicio' => '2031-03-05 11:00:00', 'reunion_meet_url' => 'https://meet.google.com/abc-defg-hij',
        ]);
        $this->crear_fila('R3', [
            'resultado' => 'tibio', 'motivo' => 'plazo', 'created_at' => '2031-03-03 12:00:00', 'lead_id' => $this->leads['L3']->id,
            'respuestas' => $this->respuestas_de('tibio'),
        ]);
        $this->crear_fila('R4', [
            'resultado' => 'tibio', 'motivo' => 'presupuesto', 'created_at' => '2031-03-04 15:00:00', 'lead_id' => $this->leads['L4']->id,
            'respuestas' => $this->respuestas_de('tibio', ['plazo' => 'sin_fecha', 'presupuesto' => 'ver_que_incluye']),
        ]);
        $this->crear_fila('R5', [
            'resultado' => 'descalificado', 'motivo' => 'presupuesto', 'created_at' => '2031-03-05 18:00:00', 'lead_id' => null,
        ]);
        /* R6 es de la misma persona que R5 (mismo teléfono): `personas` cuenta teléfonos distintos. */
        $this->crear_fila('R6', [
            'resultado' => 'descalificado', 'motivo' => 'solo_yo', 'created_at' => '2031-03-06 08:00:00', 'lead_id' => null,
            'telefono' => $this->telefonos['R5'],
            'respuestas' => $this->respuestas_de('descalificado', ['personas' => 'solo_yo', 'presupuesto' => 'si']),
        ]);
        /* R7 es un ensayo: queda fuera salvo que se pida `incluir_ensayos=1`. */
        $this->crear_fila('R7', [
            'resultado' => 'calificado', 'created_at' => '2031-03-04 11:00:00', 'lead_id' => $this->leads['L5']->id, 'ensayo' => true,
        ]);
    }

    // ------------------------------------------------------------------------------------------
    // Pedidos y lecturas
    // ------------------------------------------------------------------------------------------

    /**
     * `GET api/admin/cuestionarios` con los filtros dados, acotado por defecto al rango del escenario E.
     *
     * @param array<string, mixed> $filtros Query string; si no trae `desde` ni `hasta` se agrega el rango 2031-03-01..07.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function listar(array $filtros = [])
    {
        if (! array_key_exists('desde', $filtros) && ! array_key_exists('hasta', $filtros)) {
            $filtros = array_merge(['desde' => '2031-03-01', 'hasta' => '2031-03-07'], $filtros);
        }

        return $this->getJson('/api/admin/cuestionarios?' . http_build_query($filtros));
    }

    /**
     * Los uuids de la lista de una respuesta, traducidos a los nombres del escenario (`R1`..`R7`) para leer mejor los fallos.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     *
     * @return array<int, string>
     */
    private function claves_de(\Illuminate\Testing\TestResponse $respuesta): array
    {
        /* Sin un 200 la lista vacía confundiría el rojo: que falle por el estado HTTP. */
        $respuesta->assertStatus(200);

        $por_uuid = [];
        foreach ($this->filas as $clave => $fila) {
            $por_uuid[(string) $fila->uuid] = $clave;
        }

        $claves = [];
        foreach ((array) $respuesta->json('cuestionarios') as $item) {
            $claves[] = isset($por_uuid[$item['uuid']]) ? $por_uuid[$item['uuid']] : 'DESCONOCIDA:' . $item['uuid'];
        }

        return $claves;
    }

    /**
     * El ítem de la lista que corresponde a una fila del escenario.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param string                           $clave     `R1`..`R7`.
     *
     * @return array<string, mixed>
     */
    private function item_de(\Illuminate\Testing\TestResponse $respuesta, string $clave): array
    {
        foreach ((array) $respuesta->json('cuestionarios') as $item) {
            if ($item['uuid'] === (string) $this->filas[$clave]->uuid) {
                return $item;
            }
        }

        $this->fail('La fila ' . $clave . ' no está en la lista (llegaron: ' . implode(',', $this->claves_de($respuesta)) . ').');
    }

    // ------------------------------------------------------------------------------------------
    // CA1 a CA4
    // ------------------------------------------------------------------------------------------

    /**
     * CA1. Lista los tres resultados con el más nuevo primero, sin el ensayo, con el paginado por defecto.
     *
     * @return void
     */
    public function test_lista_los_tres_resultados_mas_nuevo_primero(): void
    {
        $respuesta = $this->listar();

        $respuesta->assertStatus(200);
        $this->assertSame(['R6', 'R5', 'R4', 'R3', 'R2', 'R1'], $this->claves_de($respuesta));
        $this->assertSame(6, $respuesta->json('total'));
        $this->assertSame(1, $respuesta->json('pagina'));
        $this->assertSame(1, $respuesta->json('ultima_pagina'));
        $this->assertSame(25, $respuesta->json('por_pagina'));
    }

    /**
     * CA2. El ítem tiene la forma de C5 más `lead_id`, `lead` y `motivo_label`; la etapa sale de la tarjeta abierta del lead.
     *
     * @return void
     */
    public function test_forma_del_item_con_lead_etapa_y_motivo(): void
    {
        $respuesta = $this->listar();
        $respuesta->assertStatus(200);

        $r1 = $this->item_de($respuesta, 'R1');
        $this->assertSame('calificado', $r1['resultado']);
        $this->assertSame('Calificado', $r1['resultado_label']);
        $this->assertNull($r1['motivo_label']);
        $this->assertCount(6, $r1['respuestas']);
        $this->assertSame('¿Qué tipo de negocio tenés?', $r1['respuestas'][0]['pregunta']);
        $this->assertSame('Ferretería', $r1['respuestas'][0]['respuesta']);
        $this->assertSame($this->telefonos['R1'], $r1['contacto']['whatsapp']);
        $this->assertSame('camp-R1', $r1['atribucion']['utm_campaign']);
        $this->assertSame('a_coordinar', $r1['reunion']['estado']);
        $this->assertSame((int) $this->leads['L1']->id, $r1['lead_id']);
        $this->assertSame((int) $this->leads['L1']->id, $r1['lead']['id']);
        $this->assertSame((string) $this->leads['L1']->fresh()->status, $r1['lead']['estado']);
        $this->assertNotEmpty($r1['lead']['estado_label']);
        $this->assertSame($this->etapa_de_l1, $r1['lead']['etapa'], 'La etapa es el nombre de la columna de la tarjeta abierta (leído de la base).');

        $r2 = $this->item_de($respuesta, 'R2');
        $this->assertSame('agendada', $r2['reunion']['estado']);
        $this->assertSame('https://meet.google.com/abc-defg-hij', $r2['reunion']['meet_url']);

        /* L3 está en «nuevo» y no tiene tarjeta: no hay etapa. */
        $r3 = $this->item_de($respuesta, 'R3');
        $this->assertSame('nuevo', $r3['lead']['estado']);
        $this->assertNull($r3['lead']['etapa']);

        /* R5 no tiene lead. */
        $r5 = $this->item_de($respuesta, 'R5');
        $this->assertNull($r5['lead_id']);
        $this->assertNull($r5['lead']);

        $this->assertSame('Sin fecha para arrancar', $r3['motivo_label']);
        $this->assertSame('Quiere ver qué incluye', $this->item_de($respuesta, 'R4')['motivo_label']);
        $this->assertSame('Busca algo más barato', $r5['motivo_label']);
        $this->assertSame('Trabaja solo', $this->item_de($respuesta, 'R6')['motivo_label']);
    }

    /**
     * CA2. Un `lead_id` que ya no existe deja `lead` en null pero conserva el `lead_id`.
     *
     * @return void
     */
    public function test_lead_inexistente_deja_lead_null(): void
    {
        $this->filas['R5']->update(['lead_id' => 999999999]);

        $respuesta = $this->listar();
        $respuesta->assertStatus(200);

        $r5 = $this->item_de($respuesta, 'R5');
        $this->assertSame(999999999, $r5['lead_id']);
        $this->assertNull($r5['lead']);
    }

    /**
     * CA3. El resumen cuenta por resultado y NO respeta el filtro `resultado` (las tarjetas siguen mostrando los tres números).
     *
     * @return void
     */
    public function test_resumen_por_resultado_ignora_el_filtro_de_resultado(): void
    {
        $esperado = ['total' => 6, 'calificado' => 2, 'tibio' => 2, 'descalificado' => 2, 'con_reunion' => 2, 'personas' => 5];

        $todos = $this->listar();
        $todos->assertStatus(200);
        $this->assertEquals($esperado, $todos->json('resumen'));

        $calificados = $this->listar(['resultado' => 'calificado']);
        $calificados->assertStatus(200);
        $this->assertSame(['R2', 'R1'], $this->claves_de($calificados));
        $this->assertSame(2, $calificados->json('total'));
        $this->assertEquals($esperado, $calificados->json('resumen'), 'El resumen ignora el filtro de resultado.');
    }

    /**
     * CA4. Los ensayos quedan fuera por defecto y entran con `incluir_ensayos=1` (en la lista y en el resumen).
     *
     * @return void
     */
    public function test_ensayos_fuera_por_defecto_y_dentro_con_el_parametro(): void
    {
        $sin = $this->listar();
        $sin->assertStatus(200);
        $this->assertNotContains('R7', $this->claves_de($sin));
        $this->assertSame(6, $sin->json('total'));

        $con = $this->listar(['incluir_ensayos' => 1]);
        $con->assertStatus(200);
        $this->assertSame(['R6', 'R5', 'R4', 'R7', 'R3', 'R2', 'R1'], $this->claves_de($con));
        $this->assertSame(7, $con->json('total'));
        $this->assertSame(3, $con->json('resumen.calificado'));
        $this->assertSame(6, $con->json('resumen.personas'));
        $this->assertTrue($this->item_de($con, 'R7')['ensayo']);
    }

    // ------------------------------------------------------------------------------------------
    // CA5 y CA6
    // ------------------------------------------------------------------------------------------

    /**
     * CA5. Las fechas son por día argentino y el día `hasta` es inclusive.
     *
     * @return void
     */
    public function test_filtros_de_fecha_inclusive(): void
    {
        $this->assertSame(['R3', 'R2'], $this->claves_de($this->listar(['desde' => '2031-03-03', 'hasta' => '2031-03-03'])));
        $this->assertSame(['R6'], $this->claves_de($this->listar(['desde' => '2031-03-06', 'hasta' => '2031-03-06'])));
    }

    /**
     * CA5. La búsqueda encuentra por teléfono tipeado «a lo humano» (con espacios y guiones) y por el negocio.
     *
     * @return void
     */
    public function test_busqueda_por_telefono_con_formato_y_por_negocio(): void
    {
        /* «+5493415550101» se tipea «341 555-0101»: los dígitos sin el prefijo del país. */
        $digitos = substr(preg_replace('/\D/', '', $this->telefonos['R5']), 3);
        $humano  = substr($digitos, 0, 3) . ' ' . substr($digitos, 3, 3) . '-' . substr($digitos, 6);

        $this->assertSame(['R6', 'R5'], $this->claves_de($this->listar(['q' => $humano])));
        $this->assertSame(['R3'], $this->claves_de($this->listar(['q' => (string) $this->filas['R3']->negocio])));
    }

    /**
     * CA5. Los comodines de LIKE (`%`, `_`, `\`) se escapan: no encuentran todo.
     *
     * @return void
     */
    public function test_busqueda_escapa_comodines(): void
    {
        foreach (['%', '_', '\\'] as $comodin) {
            $respuesta = $this->listar(['q' => $comodin]);
            $respuesta->assertStatus(200);
            $this->assertSame(0, $respuesta->json('total'), 'q=' . $comodin . ' no es un comodín: no hay ninguna fila que lo tenga literal.');
        }
    }

    /**
     * CA5. `con_reunion=1` deja sólo a los que tienen reunión y el resumen lo respeta.
     *
     * @return void
     */
    public function test_solo_con_reunion(): void
    {
        $respuesta = $this->listar(['con_reunion' => 1]);

        $respuesta->assertStatus(200);
        $this->assertSame(['R2', 'R1'], $this->claves_de($respuesta));
        $this->assertSame(2, $respuesta->json('resumen.con_reunion'));
    }

    /**
     * CA6. Paginado: página 2 de a 2, tope de 100 por página y página inválida vuelve a 1.
     *
     * @return void
     */
    public function test_paginado_y_limites(): void
    {
        $pagina = $this->listar(['per_page' => 2, 'page' => 2]);
        $pagina->assertStatus(200);
        $this->assertSame(['R4', 'R3'], $this->claves_de($pagina));
        $this->assertSame(6, $pagina->json('total'));
        $this->assertSame(3, $pagina->json('ultima_pagina'));
        $this->assertSame(2, $pagina->json('pagina'));

        $this->assertSame(100, $this->listar(['per_page' => 500])->json('por_pagina'));
        $this->assertSame(1, $this->listar(['page' => 0])->json('pagina'));
    }

    // ------------------------------------------------------------------------------------------
    // CA7
    // ------------------------------------------------------------------------------------------

    /**
     * Los parámetros inválidos del contrato y el campo que tiene que traer el error.
     *
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public function parametros_invalidos(): array
    {
        return [
            'resultado desconocido'  => [['resultado' => 'foo'], 'resultado'],
            'fecha con formato malo' => [['desde' => '10/03/2031'], 'desde'],
            'fecha imposible'        => [['desde' => '2031-02-30'], 'desde'],
            'desde mayor que hasta'  => [['desde' => '2031-03-07', 'hasta' => '2031-03-01'], 'hasta'],
            'q de 81 caracteres'     => [['q' => str_repeat('a', 81)], 'q'],
        ];
    }

    /**
     * CA7. Un parámetro inválido es un 422 con `errores.<campo>`; no se ignora en silencio.
     *
     * @dataProvider parametros_invalidos
     *
     * @param array<string, string> $filtros Query string inválido.
     * @param string                $campo   Campo que tiene que figurar en `errores`.
     *
     * @return void
     */
    public function test_parametros_invalidos_dan_422(array $filtros, string $campo): void
    {
        $respuesta = $this->getJson('/api/admin/cuestionarios?' . http_build_query($filtros));

        $respuesta->assertStatus(422);
        $this->assertArrayHasKey($campo, (array) $respuesta->json('errores'), 'Falta errores.' . $campo);
    }

    // ------------------------------------------------------------------------------------------
    // CA8
    // ------------------------------------------------------------------------------------------

    /**
     * CA8. La cantidad de consultas no depende de la cantidad de filas: un rango con 1 fila (con lead y tarjeta) y uno con 6 filas
     * (cada una con su lead y su tarjeta) hacen las mismas consultas.
     *
     * @return void
     */
    public function test_cantidad_de_consultas_no_depende_de_las_filas(): void
    {
        /* Seis filas en 2032-04-01..06, cada una con un lead distinto y su tarjeta abierta en «Leads». */
        for ($dia = 1; $dia <= 6; $dia++) {
            $lead = $this->crear_lead_del_tablero('calificado');
            $this->dar_de_alta_en($lead, 'interesados');
            $this->crear_fila('N' . $dia, [
                'resultado' => 'calificado', 'created_at' => '2032-04-0' . $dia . ' 10:00:00', 'lead_id' => $lead->id,
            ]);
        }

        /* Pedido de calentamiento: lo que se cachea la primera vez no cuenta. */
        $this->listar(['desde' => '2032-04-01', 'hasta' => '2032-04-01'])->assertStatus(200);

        $contar = function (array $filtros) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $respuesta = $this->listar($filtros);
            $respuesta->assertStatus(200);
            $cantidad = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$cantidad, (int) $respuesta->json('total')];
        };

        list($consultas_con_una, $filas_una)   = $contar(['desde' => '2032-04-01', 'hasta' => '2032-04-01']);
        list($consultas_con_seis, $filas_seis) = $contar(['desde' => '2032-04-01', 'hasta' => '2032-04-06']);

        $this->assertSame(1, $filas_una);
        $this->assertSame(6, $filas_seis);
        $this->assertSame($consultas_con_una, $consultas_con_seis, 'Las consultas crecen con las filas: hay un N+1.');
    }

    // ------------------------------------------------------------------------------------------
    // CA10
    // ------------------------------------------------------------------------------------------

    /**
     * CA10. Un envío real al formulario aparece en el listado con su lead y la columna de su tarjeta abierta.
     *
     * @return void
     */
    public function test_un_envio_real_aparece_con_su_lead_y_su_columna(): void
    {
        $this->crear_a_lucas_para_la_reunion(false);
        $enviado = $this->enviar_y_obtener('calificado');
        $this->assertNotNull($enviado['lead'], 'Precondición: el envío calificado crea un lead.');

        $respuesta = $this->getJson('/api/admin/cuestionarios?' . http_build_query(['q' => $enviado['telefono']]));
        $respuesta->assertStatus(200);

        $items = (array) $respuesta->json('cuestionarios');
        $this->assertCount(1, $items);
        $this->assertSame($enviado['uuid'], $items[0]['uuid']);
        $this->assertSame((int) $enviado['lead']->id, $items[0]['lead']['id']);

        $tarjeta = app(TableroDeJuanService::class)->tarjeta_abierta($enviado['lead']);
        $this->assertNotNull($tarjeta, 'Precondición: el lead calificado tiene tarjeta abierta.');
        $this->assertSame((string) PipelineStage::query()->findOrFail((int) $tarjeta->stage_id)->name, $items[0]['lead']['etapa']);
    }
}
