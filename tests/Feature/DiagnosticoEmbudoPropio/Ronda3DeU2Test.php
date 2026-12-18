<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use Illuminate\Support\Facades\DB;

/**
 * Ronda 3 de la unidad U2 (misión diagnostico-embudo-propio), hallazgo N+1: la lista de chats (`GET lead/chats`) armaba la marca
 * `es_del_embudo_diagnostico` leyendo el interruptor `diagnostico_embudo_propio_activo` en la base POR CADA FILA (hasta 200 consultas por página).
 *
 * Contrato: el interruptor se lee una sola vez por armado de filas, así que la cantidad de consultas a `admin_settings` con esa clave NO depende
 * de cuántos leads trae la página.
 */
class Ronda3DeU2Test extends BaseDeLaSeparacionDeLeads
{
    /**
     * Pide la lista con `incluir_diagnosticos=1` y cuenta cuántas consultas a `admin_settings` buscaron la clave del interruptor.
     *
     * @return int
     */
    private function consultas_del_interruptor_en_la_lista(): int
    {
        $cantidad = 0;

        DB::listen(function ($consulta) use (&$cantidad) {
            $toca_la_tabla = strpos($consulta->sql, 'admin_settings') !== false;
            $con_la_clave  = in_array(self::CLAVE_INTERRUPTOR, $consulta->bindings, true);

            if ($toca_la_tabla && $con_la_clave) {
                $cantidad++;
            }
        });

        $respuesta = $this->getJson('/api/admin/lead/chats?incluir_diagnosticos=1&per_page=50');
        $respuesta->assertStatus(200);

        return $cantidad;
    }

    /**
     * Crea leads del diagnóstico (marcados) con un mensaje entrante sin leer.
     *
     * @param int    $cuantos
     * @param string $prefijo
     *
     * @return void
     */
    private function crear_leads_del_diagnostico(int $cuantos, string $prefijo): void
    {
        for ($i = 1; $i <= $cuantos; $i++) {
            $lead = $this->crear_lead_del_modulo($prefijo . ' ' . $i, true);
            $this->dejar_entrante_sin_leer($lead);
        }
    }

    /** La lista lee el interruptor una sola vez: con 3 y con 6 leads del diagnóstico da la misma cantidad, y como máximo 1. */
    public function test_la_lista_lee_el_interruptor_una_sola_vez(): void
    {
        $this->fijar_embudo_propio(true);

        $this->crear_leads_del_diagnostico(3, 'Ronda Tres A');
        $con_tres = $this->consultas_del_interruptor_en_la_lista();

        $this->crear_leads_del_diagnostico(3, 'Ronda Tres B');
        $con_seis = $this->consultas_del_interruptor_en_la_lista();

        $this->assertSame($con_tres, $con_seis, 'La cantidad de lecturas del interruptor no depende de las filas.');
        $this->assertLessThanOrEqual(1, $con_seis, 'El interruptor se lee a lo sumo una vez por lista.');
    }
}
