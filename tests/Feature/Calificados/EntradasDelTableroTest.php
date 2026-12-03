<?php

namespace Tests\Feature\Calificados;

use App\Services\Pipelines\TableroDeJuanService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Qué mete solo al lead en el pipeline de leads, con el modo PyR prendido (misión embudo-prueba-y-reunion-lucas, ronda 2; criterio CA12;
 * §2.3).
 *
 * Lo pedido por Lucas: los calificados entran a «Calificados» (los trabaja él, a mano) y de ahí pasan a «En prueba». Entonces: el alta de la
 * prueba mueve sola la tarjeta a «En prueba» (o la crea ahí con Lucas de responsable); el negocio con muchos empleados y el link enviado YA
 * NO meten al lead al tablero (la regla de entrada es el criterio de tres puntos); y pasar a `calificado` sí.
 *
 * Con el modo apagado todo queda como hoy (los tests de la carpeta TableroDeJuan siguen verdes).
 */
class EntradasDelTableroTest extends TestCase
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
     * CA12 (a). El alta de la prueba de un lead con tarjeta en Calificados la pasa a `en_prueba_sola` («En prueba»); sin tarjeta, la tarjeta
     * nace ahí con Lucas de responsable.
     *
     * @return void
     */
    public function test_alta_de_prueba_va_a_en_prueba(): void
    {
        $this->assertSame('En prueba', $this->etapa_por_clave('en_prueba_sola')->name, 'Precondición: la columna se llama «En prueba».');

        $con_tarjeta = $this->crear_lead_del_tablero('contactado');
        $original    = $this->dar_de_alta_en($con_tarjeta, 'interesados');
        app(TableroDeJuanService::class)->al_crear_la_prueba($con_tarjeta);

        $tarjetas = $this->tarjetas_abiertas($con_tarjeta);
        $this->assertCount(1, $tarjetas, 'Sigue habiendo una sola tarjeta.');
        $this->assertSame((int) $original->id, (int) $tarjetas[0]->id, 'Es la misma tarjeta, movida.');
        $this->assertSame('en_prueba_sola', $this->clave_de_la_columna($tarjetas[0]), 'Pasó a «En prueba».');

        $sin_tarjeta = $this->crear_lead_del_tablero('contactado');
        app(TableroDeJuanService::class)->al_crear_la_prueba($sin_tarjeta);

        $nueva = $this->tarjetas_abiertas($sin_tarjeta);
        $this->assertCount(1, $nueva, 'Nace una tarjeta.');
        $this->assertSame('en_prueba_sola', $this->clave_de_la_columna($nueva[0]), 'Directo en «En prueba».');
        $this->assertSame((int) $this->lucas_cal->id, (int) $nueva[0]->owner_admin_id, 'Con Lucas de responsable, no Juan.');
        $this->assertStringContainsString('Creó su prueba', $this->nota_del_alta($nueva[0]), 'Y la nota dice por qué.');
    }

    /**
     * CA12 (b). Con el modo prendido, un `cantidad_empleados` de 5 en un lead `contactado` ya NO lo mete al tablero (la regla vieja «3 o más
     * empleados entra solo» queda reemplazada por el criterio de tres puntos).
     *
     * @return void
     */
    public function test_negocio_grande_no_entra_con_el_modo(): void
    {
        $lead                     = $this->crear_lead_del_tablero('contactado');
        $lead->cantidad_empleados = 5;
        $lead->save();

        $this->assertCount(0, $this->tarjetas_del_lead($lead), 'Sin tarjeta.');
    }

    /**
     * CA12 (c). Pasar a `link_enviado` o a `acepto_probar` ya no mete al lead al tablero con el modo prendido.
     *
     * @return void
     */
    public function test_link_enviado_no_entra_con_el_modo(): void
    {
        foreach (['link_enviado', 'acepto_probar'] as $estado) {
            $lead         = $this->crear_lead_del_tablero('contactado');
            $lead->status = $estado;
            $lead->save();

            $this->assertCount(0, $this->tarjetas_del_lead($lead), "Pasar a {$estado} no crea tarjeta.");
        }
    }

    /**
     * CA12 (d). Un lead que pasa a `calificado` (a mano o por Martín) entra a Calificados con Lucas de responsable y la nota «Pasó a
     * calificado.».
     *
     * @return void
     */
    public function test_calificado_a_mano_entra_con_lucas(): void
    {
        $lead         = $this->crear_lead_del_tablero('contactado');
        $lead->status = 'calificado';
        $lead->save();

        $tarjetas = $this->tarjetas_abiertas($lead);
        $this->assertCount(1, $tarjetas, 'Entra una tarjeta.');
        $this->assertSame('interesados', $this->clave_de_la_columna($tarjetas[0]), 'En Calificados.');
        $this->assertSame((int) $this->lucas_cal->id, (int) $tarjetas[0]->owner_admin_id, 'Con Lucas.');
        $this->assertStringContainsString('Pasó a calificado.', $this->nota_del_alta($tarjetas[0]), 'Con la nota.');
    }

    /**
     * CA12 (regresión). Con el modo APAGADO el tablero se comporta como hoy: el negocio grande y el link enviado entran a «Interesados» con
     * Juan de responsable.
     *
     * @return void
     */
    public function test_con_el_modo_apagado_entran_como_hoy(): void
    {
        \App\Models\AdminSetting::set(self::$KEY_PYR, '0');
        \App\Models\AdminSetting::flush_memo();

        $grande                     = $this->crear_lead_del_tablero('contactado');
        $grande->cantidad_empleados = 5;
        $grande->save();
        $enviado         = $this->crear_lead_del_tablero('contactado');
        $enviado->status = 'link_enviado';
        $enviado->save();

        foreach ([$grande, $enviado] as $lead) {
            $tarjetas = $this->tarjetas_abiertas($lead);
            $this->assertCount(1, $tarjetas, 'Con el modo apagado entra como hoy.');
            $this->assertSame((int) $this->juan_cal->id, (int) $tarjetas[0]->owner_admin_id, 'Con Juan.');
        }
    }
}
