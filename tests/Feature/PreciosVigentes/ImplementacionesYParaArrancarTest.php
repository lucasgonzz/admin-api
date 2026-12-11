<?php

namespace Tests\Feature\PreciosVigentes;

use App\Models\Admin;
use App\Models\AdminSetting;
use App\Services\PreciosVigentesSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * La oferta nueva de implementaciones y el «para arrancar» (misión embudo-prueba-y-reunion-lucas, criterios CA14 a CA17 y CA19 del PLAN;
 * §2.4).
 *
 * Lo pedido por Lucas (3/12/2026): el sistema de gestión pasa a USD 1.200 de implementación; la tienda online, el paquete de agentes y el
 * paquete de agentes full (el que incluye al agente que contesta WhatsApp con la migración del número) a USD 400 cada uno; con USD 400 es la
 * inversión mínima (11/12/2026: ya no se dice «ya podemos empezar a trabajar»), y el precio final depende de lo que el negocio necesite. Si un lead pregunta precios, el agente tiene que decir
 * eso, y que las mensualidades están publicadas en comerciocity.com.
 *
 * En la fuente de precios eso es: un cuarto item `agentes_full`, un campo `implementaciones.para_arrancar` (monto fijo en pesos, opcional:
 * vacío = el porcentaje de anticipo de siempre), «los tres juntos» que sigue sumando SÓLO gestión, tienda y agentes, y un bloque y una guía
 * para Martín que dicen «la inversión mínima es de USD 400 (hoy $X)» y no hablan de «la mitad», de combos ni de Juan (en el modo PyR).
 *
 * Los pesos son los de la oferta al dólar de referencia ($1.571): gestión $1.885.200; los otros tres $628.400; para arrancar $628.400.
 * Hoy están EN ROJO los que describen lo nuevo; `test_sin_para_arrancar_igual_que_hoy` es de no-regresión y pasa ya.
 */
class ImplementacionesYParaArrancarTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave del interruptor del modo «prueba y reunión». */
    private const KEY_PYR = 'lead_whatsapp_prueba_y_reunion_activa';

    /**
     * Deja la base sin la fuente guardada y el modo PyR apagado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->delete();
        AdminSetting::set(self::KEY_PYR, '0');
        AdminSetting::flush_memo();
    }

    /**
     * Autentica un admin por Sanctum.
     *
     * @return Admin
     */
    private function admin_autenticado(): Admin
    {
        $admin = Admin::create([
            'name'     => 'Editor de la oferta nueva',
            'email'    => 'oferta-nueva-' . uniqid() . '@test.local',
            'password' => bcrypt('secret'),
        ]);

        $this->actingAs($admin, 'sanctum');

        return $admin;
    }

    /**
     * Guarda la oferta nueva por el servicio real (la misma validación que el PUT): gestión $1.885.200, tienda, agentes y agentes full
     * $628.400, sin descuento por los tres juntos y $628.400 para arrancar.
     *
     * @param array<string, mixed> $cambios Cambios sobre `implementaciones` (se mezclan a nivel de clave).
     *
     * @return void
     */
    private function guardar_la_oferta_nueva(array $cambios = []): void
    {
        $implementaciones = array_merge([
            'items' => [
                ['clave' => 'gestion', 'nombre' => 'Sistema de gestión', 'precio' => 1885200],
                ['clave' => 'tienda', 'nombre' => 'Tienda online', 'precio' => 628400],
                ['clave' => 'agentes', 'nombre' => 'Agentes (sin el agente de WhatsApp)', 'precio' => 628400],
                ['clave' => 'agentes_full', 'nombre' => 'Agentes Full (con el agente que contesta tu WhatsApp)', 'precio' => 628400],
            ],
            'tres_juntos'   => ['descuento_porcentaje' => 0],
            'para_arrancar' => 628400,
        ], $cambios);

        PreciosVigentesSettings::persist_from_request(['implementaciones' => $implementaciones], null);
        AdminSetting::flush_memo();
    }

    /**
     * Afirma que un texto largo contiene la aguja SIN volcar el bloque entero en el mensaje de falla.
     *
     * @param string $aguja Lo que tiene que estar.
     * @param string $texto Texto largo.
     * @param string $mensaje Explicación de la falla.
     *
     * @return void
     */
    private function assertTextoContiene(string $aguja, string $texto, string $mensaje = ''): void
    {
        $this->assertTrue(strpos($texto, $aguja) !== false, $mensaje . ' (falta «' . $aguja . '»)');
    }

    /**
     * Afirma que un texto largo NO contiene la aguja, sin volcarlo en el mensaje de falla.
     *
     * @param string $aguja Lo que no tiene que estar.
     * @param string $texto Texto largo.
     * @param string $mensaje Explicación de la falla.
     *
     * @return void
     */
    private function assertTextoNoContiene(string $aguja, string $texto, string $mensaje = ''): void
    {
        $this->assertTrue(strpos($texto, $aguja) === false, $mensaje . ' (sobra «' . $aguja . '»)');
    }

    /**
     * Como {@see assertTextoContiene()} sin distinguir mayúsculas.
     *
     * @param string $aguja Lo que tiene que estar.
     * @param string $texto Texto largo.
     * @param string $mensaje Explicación de la falla.
     *
     * @return void
     */
    private function assertTextoContieneSinMayusculas(string $aguja, string $texto, string $mensaje = ''): void
    {
        $this->assertTrue(mb_stripos($texto, $aguja) !== false, $mensaje . ' (falta «' . $aguja . '», sin mirar mayúsculas)');
    }

    /**
     * La parte del bloque de Martín que es la guía «CUANDO EL LEAD PREGUNTA PRECIOS».
     *
     * @param string $bloque Bloque completo.
     *
     * @return string
     */
    private function guia_del_bloque(string $bloque): string
    {
        $inicio = strpos($bloque, 'CUANDO EL LEAD PREGUNTA PRECIOS');
        $this->assertNotFalse($inicio, 'El bloque trae la guía de pregunta de precio.');

        return substr($bloque, (int) $inicio);
    }

    /**
     * CA14. Con la oferta nueva guardada, el bloque de Martín lista «$1.885.200» y «Agentes Full», dice «inversión mínima es de USD 400 (hoy $628.400)»
     * y «No hay combos»; NO habla de «la mitad», de «arranca con el 50 %», de los anticipos entre paréntesis ni de «Los tres juntos».
     *
     * @return void
     */
    public function test_bloque_con_la_oferta_nueva(): void
    {
        $this->guardar_la_oferta_nueva();

        $bloque = PreciosVigentesSettings::bloque_para_el_agente();

        $this->assertTextoContiene('$1.885.200', $bloque, 'El sistema de gestión a $1.885.200.');
        $this->assertTextoContiene('Agentes Full', $bloque, 'El cuarto producto está en el bloque.');
        $this->assertTextoContiene('inversión mínima es de USD 400 (hoy $628.400)', $bloque, 'La inversión mínima es USD 400 (hoy $628.400).');
        $this->assertTextoContiene('No hay combos', $bloque, 'Sin descuento por los tres juntos: no hay combos.');
        $this->assertTextoContiene('no reembolsable', $bloque, 'El pago único sigue siendo no reembolsable.');

        $this->assertTextoNoContiene('la mitad', $bloque, 'Con un monto fijo no se habla de «la mitad».');
        $this->assertTextoNoContiene('se arranca con el', $bloque, 'Ni de «se arranca con el 50 %».');
        $this->assertTextoNoContiene('Los tres juntos', $bloque, 'Ni de «Los tres juntos».');
        $this->assertTextoNoContiene('($942.600)', $bloque, 'Sin el anticipo entre paréntesis del sistema de gestión.');
        $this->assertTextoNoContiene('($314.200)', $bloque, 'Sin el anticipo entre paréntesis de los demás.');
    }

    /**
     * CA14 / D2. La guía de «¿cuánto sale?» dice: con $628.400 ya se puede empezar, las mensualidades están publicadas en comerciocity.com, el
     * precio final depende de lo que necesite el negocio y, como siguiente paso, la prueba gratis de 7 días.
     *
     * @return void
     */
    public function test_guia_para_arrancar(): void
    {
        $this->guardar_la_oferta_nueva();

        $guia = $this->guia_del_bloque(PreciosVigentesSettings::bloque_para_el_agente());

        $this->assertTextoContiene('$628.400', $guia, 'La guía dice con cuánto se arranca.');
        $this->assertTextoContiene('comerciocity.com', $guia, 'Y que las mensualidades están publicadas en comerciocity.com.');
        $this->assertTextoContiene('depende de lo que necesite', $guia, 'Y que el precio depende de lo que necesite el negocio.');
        $this->assertTextoContiene('7 días', $guia, 'El siguiente paso es la prueba gratis de 7 días.');
        $this->assertTextoNoContiene('la mitad', $guia, 'Sin «la mitad».');
    }

    /**
     * CA14 (no-regresión). Sin `para_arrancar` el bloque habla del anticipo de siempre («se arranca con el 50 %», «Se puede arrancar con la
     * mitad») y de «Los tres juntos» con su descuento. Pasa ya.
     *
     * @return void
     */
    public function test_sin_para_arrancar_igual_que_hoy(): void
    {
        $bloque = PreciosVigentesSettings::bloque_para_el_agente();

        $this->assertTextoContiene('se arranca con el 50 %', $bloque, 'Sin monto fijo rige el porcentaje de anticipo.');
        $this->assertTextoContiene('Se puede arrancar con la mitad', $bloque);
        $this->assertTextoContiene('Los tres juntos: 30 % de descuento', $bloque, 'Y los tres juntos con su descuento.');
    }

    /**
     * CA15. `GET api/landing/precios` (público) sigue devolviendo las mismas claves de primer nivel, `items[0]` sigue siendo `gestion`,
     * `tres_juntos` está, y suma `implementaciones.para_arrancar` (null por defecto, el monto cuando está guardado) y el item `agentes_full`
     * al final.
     *
     * @return void
     */
    public function test_endpoint_landing_compatible(): void
    {
        $claves_de_primer_nivel = ['actualizado_en', 'agentes', 'costos_meta', 'gestion', 'implementaciones', 'moneda', 'tienda', 'version'];

        /* Por defecto: compatible y con `para_arrancar` en null. */
        $por_defecto = $this->getJson('/api/landing/precios')->assertStatus(200)->json();
        $primer_nivel = array_keys($por_defecto);
        sort($primer_nivel);
        $this->assertSame($claves_de_primer_nivel, $primer_nivel, 'Las claves de primer nivel no cambian.');
        $this->assertSame('gestion', $por_defecto['implementaciones']['items'][0]['clave'], 'items[0] sigue siendo gestion.');
        $this->assertArrayHasKey('tres_juntos', $por_defecto['implementaciones']);
        $this->assertArrayHasKey('para_arrancar', $por_defecto['implementaciones'], 'La landing recibe `para_arrancar` aunque sea null.');
        $this->assertNull($por_defecto['implementaciones']['para_arrancar']);
        $this->assertSame('agentes_full', end($por_defecto['implementaciones']['items'])['clave'], 'El item nuevo va al final.');

        /* Con la oferta nueva guardada. */
        $this->guardar_la_oferta_nueva();
        $nueva = $this->getJson('/api/landing/precios')->assertStatus(200)->json();
        $this->assertSame(628400, (int) $nueva['implementaciones']['para_arrancar']);
        $this->assertSame('gestion', $nueva['implementaciones']['items'][0]['clave']);
        $this->assertSame(1885200, (int) $nueva['implementaciones']['items'][0]['precio']);
        $this->assertArrayNotHasKey('actualizado_por', $nueva, 'Sigue sin exponer quién editó.');
    }

    /**
     * CA16. «Los tres juntos» suma SÓLO gestión, tienda y agentes: con el cuarto item (agentes full) a otro precio, `precio_lista` sigue
     * siendo 1.885.200 (con los tres a 628.400) y el cuarto item se conserva guardado.
     *
     * @return void
     */
    public function test_tres_juntos_solo_tres_claves(): void
    {
        $this->guardar_la_oferta_nueva([
            'items' => [
                ['clave' => 'gestion', 'nombre' => 'Sistema de gestión', 'precio' => 628400],
                ['clave' => 'tienda', 'nombre' => 'Tienda online', 'precio' => 628400],
                ['clave' => 'agentes', 'nombre' => 'Agentes', 'precio' => 628400],
                ['clave' => 'agentes_full', 'nombre' => 'Agentes Full', 'precio' => 900000],
            ],
            'tres_juntos' => ['descuento_porcentaje' => 30],
        ]);

        $contrato = PreciosVigentesSettings::to_array();

        $precios = [];
        foreach ($contrato['implementaciones']['items'] as $item) {
            $precios[$item['clave']] = (float) $item['precio'];
        }
        $this->assertSame(900000.0, $precios['agentes_full'] ?? null, 'El cuarto item existe y conserva su precio.');
        $this->assertEquals(1885200, $contrato['implementaciones']['tres_juntos']['precio_lista'], 'La lista de los tres juntos no suma el cuarto item.');
        $this->assertEquals(1319640, $contrato['implementaciones']['tres_juntos']['precio'], 'Y el precio con 30 % es el de siempre.');
    }

    /**
     * CA17. El PUT con `para_arrancar: 628400` lo persiste (y lo devuelve en el GET); `-1` y `100000000` dan 422 con el error en
     * `implementaciones.para_arrancar` y no guardan; un PUT que no manda `para_arrancar` conserva el guardado.
     *
     * @return void
     */
    public function test_put_para_arrancar_persiste_y_valida(): void
    {
        $this->admin_autenticado();

        $cuerpo = PreciosVigentesSettingsTest::contrato_por_defecto();
        $cuerpo['implementaciones']['para_arrancar'] = 628400;

        $respuesta = $this->putJson(PreciosVigentesSettingsTest::RUTA, $cuerpo)->assertStatus(200);
        $this->assertSame(628400, (int) $respuesta->json('implementaciones.para_arrancar'), 'El PUT devuelve el monto guardado.');

        $guardado = json_decode((string) AdminSetting::query()->where('key', PreciosVigentesSettingsTest::CLAVE)->value('value'), true);
        $this->assertEquals(628400, $guardado['implementaciones']['para_arrancar'], 'Queda en admin_settings.');
        $this->assertEquals(628400, $this->getJson(PreciosVigentesSettingsTest::RUTA)->json('implementaciones.para_arrancar'), 'Y el GET lo devuelve.');

        foreach ([-1, 100000000] as $invalido) {
            $malo = $cuerpo;
            $malo['implementaciones']['para_arrancar'] = $invalido;

            $r = $this->putJson(PreciosVigentesSettingsTest::RUTA, $malo);
            $r->assertStatus(422);
            $this->assertArrayHasKey('implementaciones.para_arrancar', $r->json('errors'), "Con {$invalido} el error va en el campo. Errores: " . json_encode($r->json('errors')));
        }
        $this->assertEquals(628400, $this->getJson(PreciosVigentesSettingsTest::RUTA)->json('implementaciones.para_arrancar'), 'Un PUT inválido no pisa lo guardado.');

        /* Un PUT que no menciona `para_arrancar` (un SPA viejo) conserva el monto. */
        $sin_el_campo = PreciosVigentesSettingsTest::contrato_por_defecto();
        unset($sin_el_campo['implementaciones']['para_arrancar']);
        $sin_el_campo['gestion']['usuario_extra'] = 20000;
        $this->putJson(PreciosVigentesSettingsTest::RUTA, $sin_el_campo)->assertStatus(200);
        $this->assertEquals(628400, $this->getJson(PreciosVigentesSettingsTest::RUTA)->json('implementaciones.para_arrancar'), 'Si no lo manda, conserva el monto guardado.');
    }

    /**
     * CA19. En el modo PyR la línea de WooCommerce y Shopify del bloque no nombra a Juan: «se cotiza aparte; lo ve Lucas, el dueño, en la
     * reunión». Con PyR apagado queda igual que hoy («Juan, del equipo, se la cotiza»).
     *
     * @return void
     */
    public function test_integraciones_sin_juan_en_pyr(): void
    {
        AdminSetting::set(self::KEY_PYR, '1');
        AdminSetting::flush_memo();
        $encendido = PreciosVigentesSettings::bloque_para_el_agente();

        $this->assertTextoNoContiene('Juan', $encendido, 'En PyR el bloque de precios no nombra a Juan.');
        $this->assertTextoContiene('WooCommerce', $encendido, 'La línea de integraciones sigue.');
        $this->assertTextoContiene('Lucas', $encendido, 'Ahora lo cotiza Lucas…');
        $this->assertTextoContieneSinMayusculas('reunión', $encendido, '…en la reunión.');

        AdminSetting::set(self::KEY_PYR, '0');
        AdminSetting::flush_memo();
        $apagado = PreciosVigentesSettings::bloque_para_el_agente();

        $this->assertTextoContiene('Juan, del equipo, se la cotiza', $apagado, 'Apagado: igual que hoy.');
    }
}
