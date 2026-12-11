<?php

namespace Tests\Feature;

use App\Models\Version;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * El número que el admin le pone al borrador de versión que crea solo (Lucas, 11/12/2026).
 *
 * La regla es mensual: la PRIMERA versión de cada mes sube el número del medio (4.3.110 -> 4.4.0)
 * y las demás del mes suman el último (4.4.0 -> 4.4.1). El mes es el de Argentina. Es la gemela de
 * `herramientas/numeracion_versiones.py` del repo de conocimiento.
 *
 * Se prueba por el endpoint real que crea el borrador (la ingesta de ítems de versión).
 */
class NumeroDeBorradorPorMesTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave del endpoint de ingesta durante el test. */
    const CLAVE = 'clave-de-prueba-numeracion';

    /** Zona horaria del proceso antes del test, para restaurarla (CA4 la cambia). */
    private $zona_original;

    /**
     * Cada test arranca sin ninguna versión: el número sale de lo que el propio test carga.
     * El borrado se revierte con la transacción.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->zona_original = date_default_timezone_get();

        config(['services.claude_task_ingest.key' => self::CLAVE]);

        Version::query()->delete();
    }

    /**
     * Devuelve el reloj y la zona horaria a como estaban.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->zona_original);

        parent::tearDown();
    }

    /**
     * CA1: la línea 4.3 empezó en un mes anterior, así que el borrador abre la 4.4.0.
     *
     * @return void
     */
    public function test_la_primera_version_del_mes_sube_el_numero_del_medio()
    {
        $this->ahora('2026-12-11 12:00:00');
        $this->publicada('4.3.0', '2026-11-03 10:00:00');
        $this->publicada('4.3.110', '2026-12-02 10:00:00');

        $this->assertSame('4.4.0', $this->numero_del_borrador_creado());
    }

    /**
     * CA2: la línea 4.4 empezó este mes, así que se suma el último número.
     *
     * @return void
     */
    public function test_las_demas_versiones_del_mes_suman_el_ultimo_numero()
    {
        $this->ahora('2026-12-11 12:00:00');
        $this->publicada('4.3.110', '2026-11-28 10:00:00');
        $this->publicada('4.4.0', '2026-12-02 10:00:00');

        $this->assertSame('4.4.1', $this->numero_del_borrador_creado());
    }

    /**
     * CA3: si el número que toca ya está usado (en cualquier estado), se salta al siguiente.
     *
     * @return void
     */
    public function test_si_el_numero_que_toca_ya_existe_se_salta_al_siguiente()
    {
        $this->ahora('2026-12-11 12:00:00');
        $this->publicada('4.3.110', '2026-11-28 10:00:00');
        $this->version('4.4.0', 'archived', null);

        $this->assertSame('4.4.1', $this->numero_del_borrador_creado());
    }

    /**
     * CA4: 1/12 01:00 UTC todavía es noviembre en Argentina. Una publicada en ese instante, mirada
     * en diciembre, es de un mes anterior (en UTC parecería del mes actual).
     *
     * @return void
     */
    public function test_el_mes_de_la_publicada_es_el_argentino_y_no_el_utc()
    {
        date_default_timezone_set('UTC');
        $this->ahora('2026-12-05 12:00:00');
        $this->publicada('4.4.0', '2026-12-01 01:00:00');

        $this->assertSame('4.5.0', $this->numero_del_borrador_creado());
    }

    /**
     * CA4, la otra punta: si "ahora" es 1/12 01:00 UTC, en Argentina sigue siendo noviembre y una
     * línea empezada en noviembre todavía no cumplió su mes.
     *
     * @return void
     */
    public function test_el_mes_actual_es_el_argentino_y_no_el_utc()
    {
        date_default_timezone_set('UTC');
        $this->ahora('2026-12-01 01:00:00');
        $this->publicada('4.4.0', '2026-11-10 12:00:00');

        $this->assertSame('4.4.1', $this->numero_del_borrador_creado());
    }

    /**
     * Se mantiene el caso sin ninguna publicada.
     *
     * @return void
     */
    public function test_sin_publicadas_el_borrador_es_0_0_1()
    {
        $this->ahora('2026-12-11 12:00:00');

        $this->assertSame('0.0.1', $this->numero_del_borrador_creado());
    }

    /* ------------------------------------------------------------------------ helpers */

    /**
     * Congela el reloj en esa fecha, leída en la zona horaria vigente del proceso.
     *
     * @param  string $fecha
     * @return void
     */
    private function ahora(string $fecha)
    {
        Carbon::setTestNow(Carbon::parse($fecha));
    }

    /**
     * @param  string $numero
     * @param  string $fecha  published_at
     * @return void
     */
    private function publicada(string $numero, string $fecha)
    {
        $this->version($numero, 'published', $fecha);
    }

    /**
     * @param  string      $numero
     * @param  string      $estado
     * @param  string|null $fecha
     * @return void
     */
    private function version(string $numero, string $estado, $fecha)
    {
        Version::create([
            'version'      => $numero,
            'status'       => $estado,
            'published_at' => $fecha,
        ]);
    }

    /**
     * Publica un ítem por la ingesta sin borrador en curso y devuelve el número del que se creó.
     *
     * @return string
     */
    private function numero_del_borrador_creado()
    {
        $respuesta = $this->postJson('/api/claude/version-items', [
            'source_group_id' => 'test-numeracion',
            'notifications'   => [
                ['title' => 'Novedad de prueba', 'body' => 'Cuerpo de prueba'],
            ],
        ], [
            'X-Claude-Task-Key' => self::CLAVE,
            'Accept'            => 'application/json',
        ])->assertOk();

        $this->assertTrue($respuesta->json('version_created'), 'No se creó un borrador nuevo.');

        return $respuesta->json('version.version');
    }
}
