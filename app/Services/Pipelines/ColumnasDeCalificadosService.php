<?php

namespace App\Services\Pipelines;

use App\Models\Pipeline;
use App\Models\PipelineStage;
use Database\Seeders\PipelineLeadSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Las columnas del pipeline de leads para el embudo de calificados (misión embudo-prueba-y-reunion-lucas, ronda 2; PLAN §2.3).
 *
 * Lucas pidió (3/12/2026) que los leads calificados que Martín detecta aparezcan en el pipeline de leads y que él los trabaje a mano:
 * Calificados → Demo → En prueba → Videollamada → En seguimiento → Cerrado → No avanza. El pipeline de producción ya tiene las 8 columnas del
 * tablero de Juan (más «2DA CALL» y «Llamada Agenda», que son de Lucas). Este servicio las deja así SIN borrar ninguna etapa y SIN mover
 * ninguna tarjeta (las tarjetas apuntan a la etapa por id y las automatizaciones mueven por `stage_key`, que no cambia):
 *
 *  - renombra por clave, sólo si la etapa conserva el nombre conocido (el sembrado); un nombre que alguien puso a mano no se pisa y se avisa;
 *  - agrega la columna «Demo» (clave `demo`, abierta, sin campos) o adopta una etapa SIN clave que se llame exactamente «Demo»;
 *  - reordena: las columnas de la lista en su orden y las etapas propias (sin clave o con otra clave) al final, en el orden que ya tenían.
 *
 * Es IDEMPOTENTE: una segunda corrida no encuentra nada que hacer y no guarda ninguna fila (no cambia ningún `updated_at`).
 *
 * Lo usan el comando `embudo:columnas-calificados` (producción) y `PipelineLeadCalificadosSeeder` (bases nuevas).
 */
class ColumnasDeCalificadosService
{
    /** Clave de la columna «Demo». */
    const ETAPA_DEMO = 'demo';

    /** Descripción del pipeline que dejó el seeder del tablero de Juan: sólo si sigue así se reemplaza. */
    const DESCRIPCION_VIEJA = 'Tablero de Juan: de los leads que piden probar o implementar, hasta que son clientes.';

    /** Descripción nueva del pipeline. */
    const DESCRIPCION_NUEVA = 'Leads calificados: de la calificación de Martín hasta que son clientes.';

    /**
     * Las columnas en orden: clave => [nombre nuevo (null = no se renombra), nombres conocidos que se pueden renombrar].
     *
     * @var array<string, array<int, mixed>>
     */
    const COLUMNAS = [
        PipelineLeadSeeder::ETAPA_INTERESADOS => ['Calificados', ['Interesados']],
        self::ETAPA_DEMO                      => ['Demo', []],
        'en_prueba_sola'                      => ['En prueba', ['En prueba por su cuenta']],
        PipelineLeadSeeder::ETAPA_ESPERANDO_LLAMADA => ['Videollamada', ['Volver a llamar', 'Esperando la llamada']],
        PipelineLeadSeeder::ETAPA_EN_SEGUIMIENTO    => ['En seguimiento', ['Para cerrar']],
        'implementacion_acordada'             => [null, []],
        'en_implementacion'                   => [null, []],
        PipelineLeadSeeder::ETAPA_CERRADO     => [null, []],
        PipelineLeadSeeder::ETAPA_NO_AVANZA   => [null, []],
    ];

    /**
     * Calcula qué cambiaría, sin escribir nada.
     *
     * @return array{cambios: array<int, string>, avisos: array<int, string>, pipeline: bool}
     *         `cambios`: líneas legibles de lo que se haría (vacío = ya está todo como corresponde); `avisos`: cosas que se dejan como están y
     *         conviene saber (nombres propios, columnas que faltan); `pipeline`: false si no hay pipeline de leads.
     */
    public function plan(): array
    {
        return $this->calcular()['informe'];
    }

    /**
     * Aplica los cambios en una transacción.
     *
     * @return array{cambios: array<int, string>, avisos: array<int, string>, pipeline: bool} Lo mismo que {@see plan()} (lo que se hizo).
     */
    public function aplicar(): array
    {
        $calculo = $this->calcular();

        if (! $calculo['informe']['pipeline'] || $calculo['informe']['cambios'] === []) {
            return $calculo['informe'];
        }

        DB::transaction(function () use ($calculo) {
            $pipeline = $calculo['pipeline'];

            /* Renombres. */
            foreach ($calculo['renombres'] as $id => $nombre) {
                PipelineStage::query()->whereKey($id)->update(['name' => $nombre]);
            }

            /* La columna «Demo»: se adopta una etapa sin clave con ese nombre o se crea. */
            $demo_id = $calculo['demo_a_adoptar'];
            if ($demo_id !== null) {
                PipelineStage::query()->whereKey($demo_id)->update(['stage_key' => self::ETAPA_DEMO]);
            } elseif ($calculo['demo_a_crear']) {
                $demo = new PipelineStage();
                $demo->pipeline_id = $pipeline->id;
                $demo->stage_key   = self::ETAPA_DEMO;
                $demo->name        = 'Demo';
                $demo->color       = '#0dcaf0';
                $demo->type        = PipelineStage::TYPE_OPEN;
                $demo->fields      = app(PipelineFieldsService::class)->normalizar_definicion([], 'fields');
                $demo->sort_order  = 0;
                $demo->save();
                $demo_id = (int) $demo->id;
            }

            /* Orden: la clave `null` del mapa es la columna Demo recién creada. */
            foreach ($calculo['orden'] as $id => $posicion) {
                $id_real = $id === 'demo_nueva' ? $demo_id : (int) $id;
                PipelineStage::query()->whereKey($id_real)->where('sort_order', '!=', $posicion)->update(['sort_order' => $posicion]);
            }

            /* Descripción del pipeline, sólo si sigue siendo la del seeder del tablero de Juan. */
            if ($calculo['cambia_la_descripcion']) {
                $pipeline->description = self::DESCRIPCION_NUEVA;
                $pipeline->save();
            }
        });

        return $calculo['informe'];
    }

    /**
     * Lee el pipeline y arma todo lo que hay que hacer.
     *
     * @return array<string, mixed> `informe` (el que devuelven plan() y aplicar()) más lo que necesita aplicar(): `pipeline`, `renombres`
     *                              (id => nombre), `demo_a_adoptar` (id|null), `demo_a_crear` (bool), `orden` (id|'demo_nueva' => posición) y
     *                              `cambia_la_descripcion`.
     */
    private function calcular(): array
    {
        $vacio = ['cambios' => [], 'avisos' => [], 'pipeline' => false];

        $pipeline = Pipeline::query()->where('slug', PipelineLeadSeeder::SLUG)->first();
        if ($pipeline === null) {
            return ['informe' => $vacio, 'pipeline' => null, 'renombres' => [], 'demo_a_adoptar' => null, 'demo_a_crear' => false, 'orden' => [], 'cambia_la_descripcion' => false];
        }

        $etapas = PipelineStage::query()->where('pipeline_id', $pipeline->id)->orderBy('sort_order')->orderBy('id')->get();

        $cambios        = [];
        $avisos         = [];
        $renombres      = [];
        $demo_a_adoptar = null;
        $demo_a_crear   = false;

        /* Las etapas que ocupan un lugar de la lista, en orden: id (o 'demo_nueva') de cada una. */
        $lugares = [];

        foreach (self::COLUMNAS as $clave => $definicion) {
            list($nombre_nuevo, $nombres_conocidos) = $definicion;

            $etapa = $etapas->firstWhere('stage_key', $clave);

            if ($etapa === null && $clave === self::ETAPA_DEMO) {
                /* Una etapa SIN clave que se llama exactamente «Demo» se adopta; si no, se crea. */
                $propia = $etapas->first(function ($candidata) {
                    return $candidata->stage_key === null && trim((string) $candidata->name) === 'Demo';
                });
                if ($propia !== null) {
                    $demo_a_adoptar = (int) $propia->id;
                    $lugares[]      = (int) $propia->id;
                    $cambios[]      = 'Adoptar la columna propia «Demo» (se le pone la clave demo).';
                } else {
                    $demo_a_crear = true;
                    $lugares[]    = 'demo_nueva';
                    $cambios[]    = 'Agregar la columna «Demo» (abierta, sin campos).';
                }
                continue;
            }

            if ($etapa === null) {
                $avisos[] = 'No existe la columna con clave «' . $clave . '»: se saltea (la crea el seeder del tablero de Juan).';
                continue;
            }

            $lugares[] = (int) $etapa->id;

            if ($nombre_nuevo === null || (string) $etapa->name === $nombre_nuevo) {
                continue;
            }

            if (in_array((string) $etapa->name, $nombres_conocidos, true)) {
                $renombres[(int) $etapa->id] = $nombre_nuevo;
                $cambios[]                   = 'Renombrar «' . $etapa->name . '» → «' . $nombre_nuevo . '».';
            } else {
                $avisos[] = 'La columna «' . $etapa->name . '» (' . $clave . '): nombre propio, no se toca.';
            }
        }

        /* Las etapas propias (sin clave o con otra clave) van después, en el orden que ya tenían. */
        $ya_ubicadas = array_filter($lugares, 'is_int');
        foreach ($etapas as $etapa) {
            if (! in_array((int) $etapa->id, $ya_ubicadas, true)) {
                $lugares[] = (int) $etapa->id;
            }
        }

        $orden = [];
        foreach ($lugares as $posicion => $id) {
            $orden[$id] = $posicion;
            if (is_int($id)) {
                $etapa = $etapas->firstWhere('id', $id);
                if ((int) $etapa->sort_order !== $posicion) {
                    $cambios[] = 'Mover «' . (isset($renombres[$id]) ? $renombres[$id] : $etapa->name) . '» a la posición ' . ($posicion + 1) . '.';
                }
            }
        }

        $cambia_la_descripcion = (string) $pipeline->description === self::DESCRIPCION_VIEJA;
        if ($cambia_la_descripcion) {
            $cambios[] = 'Cambiar la descripción del pipeline.';
        }

        return [
            'informe'               => ['cambios' => $cambios, 'avisos' => $avisos, 'pipeline' => true],
            'pipeline'              => $pipeline,
            'renombres'             => $renombres,
            'demo_a_adoptar'        => $demo_a_adoptar,
            'demo_a_crear'          => $demo_a_crear,
            'orden'                 => $orden,
            'cambia_la_descripcion' => $cambia_la_descripcion,
        ];
    }
}
