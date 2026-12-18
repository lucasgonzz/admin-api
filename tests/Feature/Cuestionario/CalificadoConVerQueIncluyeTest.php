<?php

namespace Tests\Feature\Cuestionario;

use App\Models\LeadEventoMeta;
use Illuminate\Support\Facades\DB;

/**
 * Adenda 1 de la misión diagnosticos-admin (10/12/2026), criterio CA16: quien marca «Necesito ver qué incluye» con equipo de 2 o más
 * personas y plazo corto (este mes o en 1 o 2 meses) califica igual que quien marca «Sí»: el alta pública (C1) lo trata como calificado
 * de punta a punta con el flujo real del endpoint (lead calificado, tarjeta en «Calificados», evento Lead a Meta y turnos disponibles).
 *
 * Los ejemplos de la matriz del catálogo están en {@see ClasificacionDelCuestionarioTest}; acá se fija el efecto en el lead.
 */
class CalificadoConVerQueIncluyeTest extends BaseDelCuestionario
{
    /**
     * CA16. Envío real con presupuesto `ver_que_incluye`: resultado calificado, lead `calificado`, tarjeta abierta en la columna
     * «Calificados» (clave `interesados`), evento `Lead` devuelto y guardado, y turnos de videollamada disponibles (C2).
     *
     * @return void
     */
    public function test_ver_que_incluye_con_perfil_fuerte_entra_como_calificado(): void
    {
        $this->apagar_embudo_propio();
        $this->crear_a_lucas_para_la_reunion(false);

        $enviado = $this->enviar_y_obtener('calificado', [
            'respuestas' => $this->respuestas_de('calificado', [
                'personas' => 'de_2_a_3', 'plazo' => 'uno_a_dos_meses', 'presupuesto' => 'ver_que_incluye',
            ]),
        ]);

        $respuesta = $enviado['respuesta'];
        $lead      = $enviado['lead'];
        $this->assertSame('calificado', $respuesta->json('resultado'));
        $this->assertNotNull($lead, 'Se creó el lead del teléfono.');

        /* La fila guarda el resultado calificado y sin motivo. */
        $fila = $this->fila_del_cuestionario($enviado['uuid']);
        $this->assertSame('calificado', $fila->resultado);
        $this->assertNull($fila->motivo);
        $this->assertSame((int) $lead->id, (int) $fila->lead_id);

        /* El lead queda calificado, con una sola tarjeta abierta en «Calificados». */
        $this->assertSame('calificado', (string) $lead->fresh()->status);
        $abiertas = $this->tarjetas_del_lead($lead)->filter(function ($tarjeta) {
            return $tarjeta->closed_at === null;
        })->values();
        $this->assertCount(1, $abiertas, 'Una sola tarjeta abierta.');
        $this->assertSame('interesados', $this->clave_de_la_columna($abiertas[0]), 'Entra a la columna «Calificados».');

        /* El evento Lead a Meta, igual que con presupuesto «sí». */
        $this->assertSame(
            [['nombre' => 'Lead', 'event_id' => 'cc-lead-' . $lead->id . '-web-lead']],
            $respuesta->json('meta_eventos')
        );
        $this->assertSame(1, LeadEventoMeta::query()->where('lead_id', $lead->id)->where('evento', 'Lead')->count());

        /* Los turnos de la videollamada se ofrecen (C2): sólo el calificado los ve. */
        $turnos = $this->turnos_de($enviado['uuid']);
        $turnos->assertStatus(200);
        $this->assertNotEmpty($turnos->json('dias'), 'Hay días para elegir.');
        $this->assertSame(1, DB::table('lead_cuestionarios')->where('uuid', $enviado['uuid'])->count());
    }
}
