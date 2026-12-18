<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;

/**
 * U1 de la misión diagnostico-embudo-propio: la marca manual del diagnóstico (Bueno / No sirve / sin marca) y su efecto en el seguimiento.
 * Criterios CA1 y CA7 del PLAN.
 *
 * Lucas marca cada diagnóstico a mano con `PUT api/admin/cuestionarios/{id}/marca`; la marca guarda quién y cuándo, `null` la limpia (el
 * diagnóstico vuelve a «Nuevos») y un valor que no es ninguna de las dos marcas es un 422. El seguimiento diario de Claude
 * (`GET api/claude/diagnosticos/seguimiento`) deja de ver los marcados «No sirve».
 *
 * 🔴 Hoy están EN ROJO: la ruta `PUT …/marca` no existe (404), la columna `marca` tampoco y el seguimiento no descarta a nadie.
 */
class MarcaDelDiagnosticoTest extends BaseDelEmbudoPropio
{
    /** Clave de ingesta de Claude usada en el pedido del seguimiento. */
    const CLAVE = 'clave-de-prueba';

    /**
     * CA1. Marcar «bueno» deja la marca, la fecha y el admin; `null` limpia las tres columnas; un valor inválido es 422 con `errores.marca` y no
     * escribe nada; un diagnóstico inexistente o eliminado es 404; el perfil «Sólo Leads» recibe 403 con `code = solo_leads`.
     *
     * @return void
     */
    public function test_marcar_quitar_validar_y_permisos(): void
    {
        $diagnostico = $this->crear_diagnostico_directo('tibio', '2026-11-30 10:00:00');
        $id          = (int) $diagnostico->id;

        /* Bueno: 200, la respuesta trae el diagnóstico presentado con su marca y la fila queda marcada por Lucas, ahora. */
        $respuesta = $this->marcar_como($id, 'bueno');
        $respuesta->assertStatus(200);
        $this->assertSame($id, $respuesta->json('cuestionario.id'), 'La respuesta trae el diagnóstico presentado.');
        $this->assertSame('bueno', $respuesta->json('cuestionario.marca.valor'));
        $this->assertNotNull($respuesta->json('meta'), 'La respuesta trae el aviso a Meta.');

        $columnas = $this->columnas_de_marca($id);
        $this->assertSame('bueno', $columnas->marca);
        $this->assertNotNull($columnas->marca_at, 'Queda la fecha de la marca.');
        $this->assertSame((int) $this->lucas->id, (int) $columnas->marca_por_admin_id, 'Queda quién la puso.');

        /* No sirve: cambia el valor y la fila sigue marcada por Lucas. */
        $this->marcar_como($id, 'no_sirve')->assertStatus(200);
        $this->assertSame('no_sirve', $this->columnas_de_marca($id)->marca);

        /* null: vuelve a Nuevos, las tres columnas quedan vacías. */
        $limpiada = $this->marcar_como($id, null);
        $limpiada->assertStatus(200);
        $this->assertNull($limpiada->json('cuestionario.marca'), 'Sin marca, el presentador devuelve null.');
        $columnas = $this->columnas_de_marca($id);
        $this->assertNull($columnas->marca);
        $this->assertNull($columnas->marca_at);
        $this->assertNull($columnas->marca_por_admin_id);

        /* Un valor que no es ninguna de las dos marcas: 422 con el mismo formato del listado, y no escribe. */
        $invalida = $this->marcar_como($id, 'otra');
        $invalida->assertStatus(422);
        $this->assertNotEmpty($invalida->json('errores.marca'), 'El error viene en errores.marca.');
        $this->assertNull($this->columnas_de_marca($id)->marca, 'Un valor inválido no escribe nada.');

        /* Inexistente: 404. */
        $this->marcar_como(987654321, 'bueno')->assertStatus(404);

        /* Eliminado (borrado lógico): 404 y la marca no se toca. */
        $eliminado = $this->crear_diagnostico_directo('tibio', '2026-11-30 11:00:00');
        $eliminado->delete();
        $this->marcar_como((int) $eliminado->id, 'bueno')->assertStatus(404);
        $this->assertNull($this->columnas_de_marca((int) $eliminado->id)->marca, 'El eliminado no se marca.');

        /* El perfil «Sólo Leads» no entra (mismo candado que el resto del módulo). */
        Auth::forgetGuards();
        Sanctum::actingAs($this->crear_admin_del_tablero('Juan', true));
        $prohibido = $this->marcar_como($id, 'bueno');
        $prohibido->assertStatus(403);
        $this->assertSame('solo_leads', $prohibido->json('code'));
        $this->assertNull($this->columnas_de_marca($id)->marca, 'Un Sólo Leads no marca.');
    }

    /**
     * CA7. El seguimiento diario de Claude no devuelve un diagnóstico marcado «No sirve» (sí el que no tiene marca y el «Bueno») y cada
     * diagnóstico del seguimiento trae su `marca` (aditivo).
     *
     * @return void
     */
    public function test_seguimiento_descarta_no_sirve(): void
    {
        config(['services.claude_task_ingest.key' => self::CLAVE]);

        $creado = Carbon::now()->subDays(2);
        $nuevo  = $this->diagnostico('tibio', $creado)['cuestionario'];
        $bueno  = $this->diagnostico('tibio', $creado)['cuestionario'];
        $malo   = $this->diagnostico('tibio', $creado)['cuestionario'];
        $this->fijar_marca((int) $bueno->id, 'bueno');
        $this->fijar_marca((int) $malo->id, 'no_sirve');

        $ids = [];
        $por_id = [];
        foreach ([$nuevo, $bueno, $malo] as $cuestionario) {
            /* Pedido por id: la base de test es compartida y puede traer otros diagnósticos abiertos. */
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();
            $respuesta = $this->withHeaders(['X-Claude-Task-Key' => self::CLAVE])
                ->getJson('/api/claude/diagnosticos/seguimiento?id=' . (int) $cuestionario->id);
            $respuesta->assertStatus(200);
            foreach ($respuesta->json('diagnosticos') as $diagnostico) {
                $ids[]                          = (int) $diagnostico['id'];
                $por_id[(int) $diagnostico['id']] = $diagnostico;
            }
        }

        $this->assertContains((int) $nuevo->id, $ids, 'El diagnóstico sin marca sigue abierto.');
        $this->assertContains((int) $bueno->id, $ids, 'El marcado Bueno sigue abierto.');
        $this->assertNotContains((int) $malo->id, $ids, 'El marcado «No sirve» queda afuera del seguimiento.');

        /* Aditivo: cada diagnóstico trae su marca (null sin marca). */
        $this->assertArrayHasKey('marca', $por_id[(int) $nuevo->id], 'Cada diagnóstico del seguimiento trae la clave `marca`.');
        $this->assertNull($por_id[(int) $nuevo->id]['marca']);
        $this->assertSame('bueno', $por_id[(int) $bueno->id]['marca']['valor'] ?? $por_id[(int) $bueno->id]['marca']);
    }
}
