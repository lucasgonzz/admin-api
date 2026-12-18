<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\LeadEventoMeta;
use Carbon\Carbon;

/**
 * U1 de la misión diagnostico-embudo-propio: las tres pestañas del módulo Diagnósticos (Nuevos · Buenos · No sirven) en `GET api/admin/cuestionarios`
 * y los datos nuevos de cada ítem. Criterios CA2 y el dato `meta_lead_bueno_vence_at` de CA8.
 *
 * Escenario (días argentinos de 2031 para que las cifras sean exactas aunque la base traiga otras filas; se acota con `desde` / `hasta`):
 *   N1 calificado sin marca · N2 tibio sin marca · B1 tibio Bueno · S1 descalificado No sirve.
 * Pestañas esperadas: nuevos = 2 (N1, N2), buenos = 1 (B1), no_sirven = 1 (S1).
 *
 * 🔴 Hoy están EN ROJO: la columna `marca` no existe (el armado del escenario falla al escribirla) y el listado ignora `pestana`.
 */
class PestanasDelListadoTest extends BaseDelEmbudoPropio
{
    /** Rango que encierra sólo al escenario. */
    const RANGO = 'desde=2031-03-01&hasta=2031-03-07';

    /** @var array<string, \App\Models\LeadCuestionario> Las filas del escenario por nombre (`N1`, `N2`, `B1`, `S1`). */
    private $filas = [];

    /**
     * Arma el escenario de las pestañas.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->filas['N1'] = $this->crear_diagnostico_directo('calificado', '2031-03-02 10:00:00');
        $this->filas['N2'] = $this->crear_diagnostico_directo('tibio', '2031-03-03 10:00:00', ['motivo' => 'plazo']);
        $this->filas['B1'] = $this->crear_diagnostico_directo('tibio', '2031-03-04 10:00:00', ['motivo' => 'plazo']);
        $this->filas['S1'] = $this->crear_diagnostico_directo('descalificado', '2031-03-05 10:00:00', ['motivo' => 'presupuesto']);

        $this->fijar_marca((int) $this->filas['B1']->id, 'bueno');
        $this->fijar_marca((int) $this->filas['S1']->id, 'no_sirve');
    }

    /**
     * Los ids de las filas de la respuesta del listado.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     *
     * @return array<int, int> Ordenados de menor a mayor.
     */
    private function ids_de(\Illuminate\Testing\TestResponse $respuesta): array
    {
        $ids = [];
        foreach ($respuesta->json('cuestionarios') as $fila) {
            $ids[] = (int) $fila['id'];
        }
        sort($ids);

        return $ids;
    }

    /**
     * Los ids del escenario por nombre, ordenados.
     *
     * @param array<int, string> $nombres
     *
     * @return array<int, int>
     */
    private function ids_del_escenario(array $nombres): array
    {
        $ids = [];
        foreach ($nombres as $nombre) {
            $ids[] = (int) $this->filas[$nombre]->id;
        }
        sort($ids);

        return $ids;
    }

    /**
     * CA2. Cada pestaña devuelve sólo lo suyo (`nuevos` = sin marca, `buenos`, `no_sirven`), `pestanas` cuenta las tres aun filtrando por `resultado`
     * o pidiendo otra pestaña, `resumen.total` respeta la pestaña pedida y `pestana=x` es un 422 con `errores.pestana`.
     *
     * @return void
     */
    public function test_pestanas_filtran_y_cuentan(): void
    {
        $nuevos = $this->getJson('/api/admin/cuestionarios?' . self::RANGO . '&pestana=nuevos');
        $nuevos->assertStatus(200);
        $this->assertSame($this->ids_del_escenario(['N1', 'N2']), $this->ids_de($nuevos), 'Nuevos = los que no tienen marca.');
        $this->assertSame(2, $nuevos->json('total'));
        $this->assertSame(2, $nuevos->json('resumen.total'), 'El resumen respeta la pestaña pedida.');

        $buenos = $this->getJson('/api/admin/cuestionarios?' . self::RANGO . '&pestana=buenos');
        $buenos->assertStatus(200);
        $this->assertSame($this->ids_del_escenario(['B1']), $this->ids_de($buenos));
        $this->assertSame(1, $buenos->json('resumen.total'));

        $no_sirven = $this->getJson('/api/admin/cuestionarios?' . self::RANGO . '&pestana=no_sirven');
        $no_sirven->assertStatus(200);
        $this->assertSame($this->ids_del_escenario(['S1']), $this->ids_de($no_sirven));
        $this->assertSame(1, $no_sirven->json('resumen.total'));

        /* Los contadores son los mismos pidamos la pestaña que pidamos y aunque se filtre por resultado (los contadores ignoran resultado y pestaña). */
        $esperadas = ['nuevos' => 2, 'buenos' => 1, 'no_sirven' => 1];
        $this->assertSame($esperadas, $nuevos->json('pestanas'));
        $this->assertSame($esperadas, $buenos->json('pestanas'));
        $this->assertSame($esperadas, $no_sirven->json('pestanas'));

        $filtrado = $this->getJson('/api/admin/cuestionarios?' . self::RANGO . '&pestana=nuevos&resultado=tibio');
        $filtrado->assertStatus(200);
        $this->assertSame($this->ids_del_escenario(['N2']), $this->ids_de($filtrado), 'La pestaña y el resultado se combinan.');
        $this->assertSame($esperadas, $filtrado->json('pestanas'), 'Los contadores no dependen del filtro de resultado.');

        /* Una pestaña que no existe es un error, no «todo» (el módulo mide la campaña). */
        $invalida = $this->getJson('/api/admin/cuestionarios?' . self::RANGO . '&pestana=x');
        $invalida->assertStatus(422);
        $this->assertNotEmpty($invalida->json('errores.pestana'), 'El error viene en errores.pestana.');
    }

    /**
     * CA2 (compatibilidad). Sin `pestana` el listado devuelve las cuatro filas como hoy (el SPA viejo no manda el parámetro), y el resumen
     * cuenta las cuatro; los contadores de pestañas igual vienen.
     *
     * @return void
     */
    public function test_sin_pestana_es_compatible(): void
    {
        $respuesta = $this->getJson('/api/admin/cuestionarios?' . self::RANGO);
        $respuesta->assertStatus(200);

        $this->assertSame($this->ids_del_escenario(['N1', 'N2', 'B1', 'S1']), $this->ids_de($respuesta), 'Sin pestaña no se filtra nada.');
        $this->assertSame(4, $respuesta->json('resumen.total'));
        $this->assertSame(['nuevos' => 2, 'buenos' => 1, 'no_sirven' => 1], $respuesta->json('pestanas'));
    }

    /**
     * Cada ítem trae su `marca` presentada (`{valor, label, at, por_admin_id}` o null sin marca) y la reunión con `inicio` y `realizada_at`.
     *
     * @return void
     */
    public function test_item_trae_marca_y_datos_de_la_reunion(): void
    {
        $con_reunion = $this->crear_diagnostico_directo('calificado', '2031-03-06 10:00:00', [
            'reunion_estado'       => 'agendada',
            'reunion_texto'        => 'Miércoles 11:00',
            'reunion_inicio'       => '2031-03-08 11:00:00',
            'reunion_meet_url'     => 'https://meet.google.com/abc-defg-hij',
            'reunion_realizada_at' => '2031-03-08 12:00:00',
        ]);

        $respuesta = $this->getJson('/api/admin/cuestionarios?' . self::RANGO);
        $respuesta->assertStatus(200);

        $por_id = [];
        foreach ($respuesta->json('cuestionarios') as $fila) {
            $por_id[(int) $fila['id']] = $fila;
        }

        /* Sin marca: null. Con marca: valor, etiqueta, fecha y admin. */
        $this->assertNull($por_id[(int) $this->filas['N1']->id]['marca']);
        $marca = $por_id[(int) $this->filas['B1']->id]['marca'];
        $this->assertSame('bueno', $marca['valor']);
        $this->assertNotEmpty($marca['label']);
        $this->assertNotNull($marca['at']);
        $this->assertSame((int) $this->lucas->id, (int) $marca['por_admin_id']);
        $this->assertSame('no_sirve', $por_id[(int) $this->filas['S1']->id]['marca']['valor']);

        /* La reunión: inicio en ISO (lo edita U3) y cuándo se dio por realizada. */
        $reunion = $por_id[(int) $con_reunion->id]['reunion'];
        $this->assertSame(Carbon::parse('2031-03-08 11:00:00')->toIso8601String(), Carbon::parse($reunion['inicio'])->toIso8601String());
        $this->assertSame(Carbon::parse('2031-03-08 12:00:00')->toIso8601String(), Carbon::parse($reunion['realizada_at'])->toIso8601String());
    }

    /**
     * CA8 (API). El ítem trae `meta_lead_bueno_vence_at` = día del diagnóstico + 7 días (ISO) cuando hay lead que no es ensayo y null cuando no hay
     * lead; y `meta_lead_bueno` con el estado y el motivo de la fila `LeadBueno` del lead, o null si todavía no hay.
     *
     * @return void
     */
    public function test_vencimiento_de_la_ventana_y_estado_de_meta(): void
    {
        $lead = $this->crear_lead_del_tablero('nuevo', ['origen' => 'landing']);
        $con_lead = $this->crear_diagnostico_directo('tibio', '2031-03-06 09:00:00', ['lead_id' => $lead->id]);
        $sin_lead = $this->crear_diagnostico_directo('descalificado', '2031-03-06 10:00:00');
        $ensayo   = $this->crear_diagnostico_directo('tibio', '2031-03-06 11:00:00', ['ensayo' => true, 'lead_id' => $this->crear_lead_del_tablero('nuevo')->id]);

        LeadEventoMeta::create([
            'lead_id'      => (int) $lead->id,
            'canal'        => LeadEventoMeta::CANAL_WEB,
            'evento'       => self::EVENTO_LEAD_BUENO,
            'estado'       => LeadEventoMeta::ESTADO_OMITIDO,
            'event_id'     => 'cc-lead-' . $lead->id . '-web-leadbueno',
            'event_time'   => Carbon::now(),
            'intentos'     => 0,
            'ultimo_error' => 'motivo de prueba',
        ]);

        $respuesta = $this->getJson('/api/admin/cuestionarios?' . self::RANGO . '&incluir_ensayos=1');
        $respuesta->assertStatus(200);
        $por_id = [];
        foreach ($respuesta->json('cuestionarios') as $fila) {
            $por_id[(int) $fila['id']] = $fila;
        }

        $this->assertSame(
            Carbon::parse('2031-03-13 09:00:00')->toIso8601String(),
            Carbon::parse($por_id[(int) $con_lead->id]['meta_lead_bueno_vence_at'])->toIso8601String(),
            'La ventana de Meta vence a los 7 días del diagnóstico.'
        );
        $this->assertSame(
            ['estado' => LeadEventoMeta::ESTADO_OMITIDO, 'motivo' => 'motivo de prueba'],
            $por_id[(int) $con_lead->id]['meta_lead_bueno'],
            'Estado y motivo de la fila LeadBueno del lead.'
        );

        $this->assertArrayHasKey('meta_lead_bueno_vence_at', $por_id[(int) $sin_lead->id], 'La clave viene siempre.');
        $this->assertNull($por_id[(int) $sin_lead->id]['meta_lead_bueno_vence_at'], 'Sin lead no hay a quién avisar a Meta.');
        $this->assertNull($por_id[(int) $sin_lead->id]['meta_lead_bueno']);
        $this->assertNull($por_id[(int) $ensayo->id]['meta_lead_bueno_vence_at'], 'Un ensayo no se informa a Meta.');
    }
}
