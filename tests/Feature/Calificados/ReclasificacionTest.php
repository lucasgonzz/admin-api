<?php

namespace Tests\Feature\Calificados;

use App\Models\AdminTask;
use App\Models\PipelineActivity;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * La reclasificación de los leads actuales (misión embudo-prueba-y-reunion-lucas, ronda 2; criterios CA13 y CA14; §2.4).
 *
 * Lucas pidió revisar los leads que están en los estados actuales y reasignar los realmente calificados. La lista de ids la arma el
 * Coordinador leyendo producción; este comando `embudo:reclasificar-calificados --ids=… [--aplicar] [--nota=…]` mueve esas tarjetas
 * (o las crea) a «Calificados» con Lucas de responsable, pasa el lead a `calificado`, cierra sus tareas de Juan y sella la ficha. Sin
 * `--aplicar` es un ensayo. Es idempotente y NO manda ningún mensaje.
 *
 * Hoy están EN ROJO: el comando no existe.
 */
class ReclasificacionTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDeCalificados;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_calificados(true);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    /**
     * Arma los seis casos del plan: A contactado sin tarjeta; B acepto_probar con tarjeta de Juan en Calificados y su tarea abierta; C con
     * tarjeta en Videollamada; D con prueba; E inexistente; F cerrado ganado.
     *
     * @return array<string, mixed> Los leads, la tarea de B y el id inexistente.
     */
    private function armar_los_casos(): array
    {
        $a = $this->crear_lead_del_tablero('contactado');

        $b = $this->crear_lead_del_tablero('acepto_probar');
        $this->dar_de_alta_en($b, 'interesados');
        $this->tarjeta_del_lead($b)->update(['owner_admin_id' => $this->juan_cal->id]);
        $tarea_de_juan = $this->crear_tarea(['lead_id' => $b->id, 'created_via' => 'embudo_acepto_probar'], [$this->juan_cal->id]);

        $c = $this->crear_lead_del_tablero('link_enviado');
        $this->dar_de_alta_en($c, 'esperando_llamada');

        $d = $this->crear_lead_del_tablero('prueba_activa');
        $this->dar_de_alta_en($d, 'interesados');

        $f = $this->crear_lead_del_tablero('cerrado_ganado');

        return ['a' => $a, 'b' => $b, 'c' => $c, 'd' => $d, 'f' => $f, 'tarea_de_juan' => $tarea_de_juan, 'inexistente' => 987654321];
    }

    /**
     * Los ids como los recibe el comando.
     *
     * @param array<string, mixed> $casos
     *
     * @return string
     */
    private function ids_de(array $casos): string
    {
        return implode(',', [$casos['a']->id, $casos['b']->id, $casos['c']->id, $casos['d']->id, $casos['inexistente'], $casos['f']->id]);
    }

    /**
     * CA13. Sin `--aplicar` imprime una línea por lead y no escribe nada: ni leads, ni tarjetas, ni actividades, ni tareas.
     *
     * @return void
     */
    public function test_ensayo_no_escribe(): void
    {
        $casos = $this->armar_los_casos();
        $antes = $this->foto_de_las_tablas();

        list($codigo, $salida) = $this->correr_comando('embudo:reclasificar-calificados', ['--ids' => $this->ids_de($casos)]);

        $this->assertSame(0, $codigo, 'El ensayo termina bien. Salida: ' . $salida);
        foreach (['a', 'b', 'c', 'd', 'f'] as $clave) {
            $this->assertStringContainsString('#' . $casos[$clave]->id, $salida, "El ensayo lista al lead {$clave}.");
        }
        $this->assertSame($antes, $this->foto_de_las_tablas(), 'El ensayo no cambia ninguna tabla.');
    }

    /**
     * CA13. Sin `--ids` el comando falla (código 1) y explica qué falta.
     *
     * @return void
     */
    public function test_sin_ids_falla(): void
    {
        list($codigo, $salida) = $this->correr_comando('embudo:reclasificar-calificados');

        $this->assertSame(1, $codigo, 'Sin ids es un error.');
        $this->assertStringContainsString('--ids', $salida, 'Dice que falta --ids.');
    }

    /**
     * CA14. Con `--aplicar`: A (contactado, sin tarjeta) pasa a calificado con tarjeta nueva en Calificados con Lucas; B (acepto_probar, tarjeta
     * de Juan, tarea de Juan abierta) pasa a calificado, su tarea se cierra sola, la MISMA tarjeta queda con Lucas y la nota de la
     * reclasificación; C (tarjeta en Videollamada) vuelve a Calificados; D (con prueba) va a «En prueba» y su estado no se toca; E no existe
     * y F (cerrado ganado) se saltea. Todos los reclasificados quedan con `calificado_at` en la ficha.
     *
     * @return void
     */
    public function test_aplicar_mueve_crea_y_cierra_tareas_de_juan(): void
    {
        $casos        = $this->armar_los_casos();
        $tarjeta_de_b = $this->tarjeta_del_lead($casos['b']);
        $tarjeta_de_c = $this->tarjeta_del_lead($casos['c']);

        list($codigo, $salida) = $this->correr_comando('embudo:reclasificar-calificados', ['--ids' => $this->ids_de($casos), '--aplicar' => true, '--nota' => 'Lista de Lucas']);

        $this->assertSame(0, $codigo, 'Termina bien. Salida: ' . $salida);

        /* A: estado y tarjeta nueva. */
        $this->assertSame('calificado', (string) $casos['a']->fresh()->status, 'A pasa a calificado.');
        $tarjetas_a = $this->tarjetas_abiertas($casos['a']);
        $this->assertCount(1, $tarjetas_a, 'A tiene una tarjeta nueva.');
        $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas_a[0]), 'En Calificados.');
        $this->assertSame((int) $this->lucas_cal->id, (int) $tarjetas_a[0]->owner_admin_id, 'Con Lucas.');

        /* B: misma tarjeta, responsable Lucas, nota y tarea de Juan cerrada. */
        $this->assertSame('calificado', (string) $casos['b']->fresh()->status, 'B pasa a calificado.');
        $tarjetas_b = $this->tarjetas_abiertas($casos['b']);
        $this->assertCount(1, $tarjetas_b, 'B sigue con una tarjeta.');
        $this->assertSame((int) $tarjeta_de_b->id, (int) $tarjetas_b[0]->id, 'Es la misma tarjeta.');
        $this->assertSame((int) $this->lucas_cal->id, (int) $tarjetas_b[0]->owner_admin_id, 'Ahora con Lucas.');
        $this->assertStringContainsString('Reclasificado como calificado', $this->notas_de($tarjetas_b[0]), 'Con la nota de la reclasificación.');
        $this->assertStringContainsString('Lista de Lucas', $this->notas_de($tarjetas_b[0]), 'Y la nota extra del comando.');
        $tarea = AdminTask::query()->find($casos['tarea_de_juan']->id);
        $this->assertTrue((bool) $tarea->is_done, 'La tarea de Juan se cierra sola.');
        $this->assertStringContainsString('Cerrada sola: el lead pasó a calificado.', (string) $tarea->content);

        /* C: de Videollamada a Calificados. */
        $tarjetas_c = $this->tarjetas_abiertas($casos['c']);
        $this->assertSame((int) $tarjeta_de_c->id, (int) $tarjetas_c[0]->id, 'C conserva su tarjeta.');
        $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas_c[0]), 'Vuelve a Calificados.');
        $this->assertSame((int) $this->lucas_cal->id, (int) $tarjetas_c[0]->owner_admin_id);

        /* D: con prueba va a «En prueba» y el estado no se toca. */
        $this->assertSame('prueba_activa', (string) $casos['d']->fresh()->status, 'D conserva su estado.');
        $this->assertSame('en_prueba_sola', $this->clave_de_la_columna($this->tarjetas_abiertas($casos['d'])[0]), 'D va a «En prueba».');

        /* E y F. */
        $this->assertStringContainsString('no existe', $salida, 'El id inexistente se informa.');
        $this->assertStringContainsString('se saltea', $salida, 'El cerrado ganado se saltea.');
        $this->assertCount(0, $this->tarjetas_del_lead($casos['f']), 'F no recibe tarjeta.');
        $this->assertSame('cerrado_ganado', (string) $casos['f']->fresh()->status, 'F no cambia.');

        foreach (['a', 'b', 'c', 'd'] as $clave) {
            $this->assertNotEmpty($this->ficha_de($casos[$clave])['calificado_at'] ?? null, "El lead {$clave} queda con calificado_at.");
        }
    }

    /**
     * CA14. Una segunda corrida con `--aplicar` dice «sin cambios» por cada lead y no escribe NINGUNA fila nueva (actividades, tarjetas ni
     * tareas) ni cambia los leads.
     *
     * @return void
     */
    public function test_segunda_corrida_sin_cambios(): void
    {
        $casos = $this->armar_los_casos();
        $this->correr_comando('embudo:reclasificar-calificados', ['--ids' => $this->ids_de($casos), '--aplicar' => true]);
        $despues_de_la_primera = $this->foto_de_las_tablas();
        $this->avanzar(3600);

        list($codigo, $salida) = $this->correr_comando('embudo:reclasificar-calificados', ['--ids' => $this->ids_de($casos), '--aplicar' => true]);

        $this->assertSame(0, $codigo);
        $this->assertGreaterThanOrEqual(4, substr_count($salida, 'sin cambios'), 'Dice «sin cambios» por cada uno de los cuatro reclasificados. Salida: ' . $salida);
        $this->assertSame($despues_de_la_primera, $this->foto_de_las_tablas(), 'No cambia ninguna fila.');
        $this->assertSame(0, PipelineActivity::query()->where('occurred_at', '>', \Carbon\Carbon::now()->subMinutes(30))->count(), 'Ninguna actividad nueva en la última media hora.');
    }
}
