<?php

namespace Tests\Feature\Calificados;

use App\Models\PipelineStage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Las columnas nuevas del pipeline de leads (misión embudo-prueba-y-reunion-lucas, ronda 2; criterios CA9 a CA11; §2.3).
 *
 * Lo pedido por Lucas (E4): Calificados → Demo → En prueba → Videollamada → En seguimiento → Cerrado → No avanza. El pipeline de producción
 * ya tiene 10 etapas (las 8 del tablero de Juan más «2DA CALL» y «Llamada Agenda» de Lucas). El comando `embudo:columnas-calificados`
 * renombra lo que corresponde, agrega «Demo» y reordena, SIN borrar ninguna etapa ni mover ninguna tarjeta; sin `--aplicar` sólo muestra
 * el plan; y es idempotente. El seeder `PipelineLeadCalificadosSeeder` hace lo mismo en las bases nuevas.
 *
 * Hoy están EN ROJO: ni el servicio, ni el comando, ni el seeder existen.
 */
class ColumnasDeCalificadosTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDeCalificados;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        /* Sin tablero: cada test arma el pipeline que necesita (la foto de producción o una base nueva). */
        $this->preparar_calificados(true, false);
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
     * CA9. En una base nueva (los seeders del pipeline en el orden de `DatabaseSeeder`), las columnas quedan, por orden: Calificados, Demo,
     * En prueba, Videollamada, En seguimiento, Implementación acordada, En implementación, Cliente, No avanza. `demo` es una etapa abierta. Y
     * `DatabaseSeeder` registra el seeder nuevo después del tablero de Juan.
     *
     * @return void
     */
    public function test_base_nueva_queda_con_las_columnas_en_orden(): void
    {
        $this->exigir_la_clase('Database\\Seeders\\PipelineLeadCalificadosSeeder', 'CA9');

        $this->borrar_pipeline_por_slug('lead');
        $this->seed(\Database\Seeders\PipelineLeadSeeder::class);
        $this->seed(\Database\Seeders\PipelineLeadTableroJuanSeeder::class);
        $this->seed('Database\\Seeders\\PipelineLeadCalificadosSeeder');

        $this->assertSame(
            ['Calificados', 'Demo', 'En prueba', 'Videollamada', 'En seguimiento', 'Implementación acordada', 'En implementación', 'Cliente', 'No avanza'],
            $this->nombres_de_las_columnas(),
            'Las columnas de una base nueva, en orden.'
        );
        $this->assertSame('open', $this->etapa_por_clave('demo')->type, 'La columna Demo es abierta.');

        $database_seeder = (string) file_get_contents(base_path('database/seeders/DatabaseSeeder.php'));
        $en_tablero      = strpos($database_seeder, 'PipelineLeadTableroJuanSeeder::class');
        $en_calificados  = strpos($database_seeder, 'PipelineLeadCalificadosSeeder::class');
        $this->assertNotFalse($en_calificados, 'DatabaseSeeder llama al seeder nuevo.');
        $this->assertGreaterThan($en_tablero, $en_calificados, 'Y lo llama después del tablero de Juan.');
    }

    /**
     * CA10. Sobre la foto de producción: `embudo:columnas-calificados --aplicar` deja 11 etapas (ninguna borrada, `demo` nueva), con los
     * nombres y el orden de la tabla del plan; «2DA CALL» y «Llamada Agenda» conservan nombre, campos y clave nula y quedan al final; y cada
     * tarjeta sigue en la misma etapa.
     *
     * @return void
     */
    public function test_foto_de_produccion_renombra_agrega_demo_y_no_borra(): void
    {
        $foto = $this->armar_foto_de_produccion();
        $this->assertCount(10, PipelineStage::query()->where('pipeline_id', $this->pipeline_de_leads()->id)->get(), 'Precondición: la foto de producción tiene 10 etapas.');

        $etapas_de_las_tarjetas = [];
        foreach ($foto['tarjetas'] as $nombre => $tarjeta) {
            $etapas_de_las_tarjetas[$nombre] = (int) $tarjeta->fresh()->stage_id;
        }
        $campos_de_agenda = $foto['stages']['agenda']->fresh()->fields;

        list($codigo, $salida) = $this->correr_comando('embudo:columnas-calificados', ['--aplicar' => true]);

        $this->assertSame(0, $codigo, 'El comando termina bien. Salida: ' . $salida);
        $this->assertCount(11, PipelineStage::query()->where('pipeline_id', $this->pipeline_de_leads()->id)->get(), 'Una etapa nueva y ninguna borrada.');
        $this->assertSame(
            ['Calificados', 'Demo', 'En prueba', 'Videollamada', 'En seguimiento', 'Implementación acordada', 'En implementación', 'Cliente', 'No avanza', '2DA CALL', 'Llamada Agenda'],
            $this->nombres_de_las_columnas(),
            'Nombres y orden de la tabla del plan.'
        );

        $dos_call = $foto['stages']['dos_call']->fresh();
        $agenda   = $foto['stages']['agenda']->fresh();
        $this->assertNull($dos_call->stage_key, '«2DA CALL» sigue sin clave.');
        $this->assertNull($agenda->stage_key, '«Llamada Agenda» sigue sin clave.');
        $this->assertSame($campos_de_agenda, $agenda->fields, '«Llamada Agenda» conserva su campo dia_y_fecha.');
        $this->assertSame(9, (int) $dos_call->sort_order, '«2DA CALL» queda novena.');
        $this->assertSame(10, (int) $agenda->sort_order, '«Llamada Agenda» queda décima.');

        foreach ($foto['tarjetas'] as $nombre => $tarjeta) {
            $this->assertSame($etapas_de_las_tarjetas[$nombre], (int) $tarjeta->fresh()->stage_id, "La tarjeta «{$nombre}» sigue en la misma etapa.");
        }
    }

    /**
     * CA10. Segunda corrida: imprime «sin cambios» y ningún `updated_at` de etapa cambia (aunque pase una hora).
     *
     * @return void
     */
    public function test_segunda_corrida_sin_cambios(): void
    {
        $this->armar_foto_de_produccion();
        $this->correr_comando('embudo:columnas-calificados', ['--aplicar' => true]);

        $antes = PipelineStage::query()->orderBy('id')->pluck('updated_at', 'id')->map(function ($fecha) {
            return (string) $fecha;
        })->all();
        $this->avanzar(3600);

        list($codigo, $salida) = $this->correr_comando('embudo:columnas-calificados', ['--aplicar' => true]);

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('sin cambios', $salida, 'La segunda corrida dice que no hay nada que hacer.');
        $despues = PipelineStage::query()->orderBy('id')->pluck('updated_at', 'id')->map(function ($fecha) {
            return (string) $fecha;
        })->all();
        $this->assertSame($antes, $despues, 'Ninguna etapa se vuelve a guardar.');
    }

    /**
     * CA10. Sin `--aplicar` el comando es un ensayo: imprime el plan (los renombres y la columna Demo) y la base queda igual.
     *
     * @return void
     */
    public function test_ensayo_no_escribe(): void
    {
        $this->armar_foto_de_produccion();
        $antes = $this->foto_de_las_tablas();

        list($codigo, $salida) = $this->correr_comando('embudo:columnas-calificados');

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('Calificados', $salida, 'El plan nombra la columna Calificados.');
        $this->assertStringContainsString('Demo', $salida, 'Y la columna nueva Demo.');
        $this->assertStringNotContainsString('sin cambios', $salida, 'Hay cambios por hacer.');
        $this->assertSame($antes, $this->foto_de_las_tablas(), 'El ensayo no escribe nada.');
    }

    /**
     * CA11. Una columna con nombre propio (`interesados` renombrada a mano «Mis leads») no se renombra y el comando lo informa.
     *
     * @return void
     */
    public function test_nombre_propio_no_se_pisa(): void
    {
        $this->armar_foto_de_produccion();
        $this->etapa_por_clave('interesados')->update(['name' => 'Mis leads']);

        list($codigo, $salida) = $this->correr_comando('embudo:columnas-calificados', ['--aplicar' => true]);

        $this->assertSame(0, $codigo);
        $this->assertSame('Mis leads', $this->etapa_por_clave('interesados')->name, 'El nombre propio queda.');
        $this->assertStringContainsString('nombre propio, no se toca', $salida, 'Y se informa.');
    }

    /**
     * CA11. Una etapa sin clave llamada exactamente «Demo» se adopta: se le pone la clave `demo` y no se crea otra.
     *
     * @return void
     */
    public function test_demo_sin_clave_se_adopta(): void
    {
        $this->armar_foto_de_produccion();
        $propia = PipelineStage::create([
            'pipeline_id' => $this->pipeline_de_leads()->id, 'name' => 'Demo', 'stage_key' => null, 'color' => '#000000', 'type' => 'open', 'sort_order' => 20,
            'fields'      => app(\App\Services\Pipelines\PipelineFieldsService::class)->normalizar_definicion([], 'fields'),
        ]);

        $this->correr_comando('embudo:columnas-calificados', ['--aplicar' => true]);

        $this->assertSame('demo', $propia->fresh()->stage_key, 'La etapa propia recibe la clave demo.');
        $this->assertSame(1, PipelineStage::query()->where('pipeline_id', $this->pipeline_de_leads()->id)->where('name', 'Demo')->count(), 'No se crea otra Demo.');
        $this->assertSame(1, PipelineStage::query()->where('pipeline_id', $this->pipeline_de_leads()->id)->where('stage_key', 'demo')->count(), 'Una sola con la clave.');
    }
}
